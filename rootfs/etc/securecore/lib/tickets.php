<?php
/*
 * SecureCore: destek talepleri (ticket) veri katmanı.
 *
 * Yetkilendirme kuralı (IDOR'a karşı): çalışana ait HER sorgu "id = ? AND user_id = ?" ile
 * yapılır; user_id daima oturumdan gelir (istemciden asla). Başkasının ticket'ı "yok" gibi
 * görünür (404) → ticket numaralarının varlığı da sızmaz; deneme TICKET_ACCESS_DENIED kaydına düşer.
 *
 * Girdi: uzunluk sınırı aşılırsa KESİLMEZ, reddedilir (422) — kullanıcı metninin habersizce
 * kırpılması yerine açık hata. Geçersiz UTF-8 ve kontrol karakterleri temizlenir.
 * Çıktı kaçışı bu katmanın işi değil: sayfalar htmlspecialchars ile basar.
 */

require_once '/etc/securecore/lib/audit.php';

const SC_TICKET_CATEGORIES   = ['account', 'hardware', 'software', 'network', 'access', 'other'];
const SC_TICKET_PRIORITIES   = ['low', 'normal', 'high'];
const SC_TICKET_SUBJECT_MIN  = 3;
const SC_TICKET_SUBJECT_MAX  = 200;
const SC_TICKET_BODY_MAX     = 4000;
const SC_TICKET_RATE_MAX     = 5;     // bir çalışan ...
const SC_TICKET_RATE_WINDOW  = 10;    // ... bu kadar dakikada en fazla bu kadar ticket açar
const SC_TICKET_STATUSES     = ['open', 'in_progress', 'resolved', 'closed'];

/**
 * İzin verilen durum geçişleri (personel). closed son durumdur; listede olmayan her geçiş
 * (aynı duruma "geçiş" dahil) 409. resolved → in_progress = yeniden açma.
 */
const SC_TICKET_TRANSITIONS = [
    'open'        => ['in_progress', 'resolved'],
    'in_progress' => ['resolved'],
    'resolved'    => ['in_progress', 'closed'],
    'closed'      => [],
];

/** /tickets/ rolleri: görüntüleme ve yazma (cevap + durum). Sunucu tarafında guard ile uygulanır. */
const SC_TICKET_VIEW_ROLES  = ['admin', 'operator', 'viewer'];
const SC_TICKET_WRITE_ROLES = ['admin', 'operator'];

/** Kullanıcıya gösterilebilir doğrulama hatası (HTTP kodu ile). */
final class ScTicketError extends RuntimeException {
    public function __construct(string $message, public readonly int $httpCode = 422) {
        parent::__construct($message);
    }
}

/**
 * Metni doğrular: geçersiz UTF-8 → hata, kontrol karakterleri atılır ($multiline ise \n ve \t
 * kalır), baş/son boşluk kırpılır, uzunluk karakter olarak sınanır.
 */
function sc_ticket_text(mixed $raw, string $field, int $min, int $max, bool $multiline): string {
    if (!is_string($raw)) {
        throw new ScTicketError("{$field} is required.");
    }
    if (!preg_match('//u', $raw)) {
        throw new ScTicketError("{$field} contains invalid characters.");
    }
    $text = str_replace("\r\n", "\n", $raw);
    $text = preg_replace($multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $text) ?? '';
    $text = trim($text);
    $len  = iconv_strlen($text, 'UTF-8');

    if ($len < $min) {
        throw new ScTicketError($min <= 1 ? "{$field} is required." : "{$field} must be at least {$min} characters.");
    }
    if ($len > $max) {
        throw new ScTicketError("{$field} must be at most {$max} characters.");
    }
    return $text;
}

/** Enum değeri: beyaz liste dışındaysa hata (sessizce varsayılana düşmez — istemci hatası). */
function sc_ticket_enum(mixed $raw, array $allowed, string $field): string {
    if (!is_string($raw) || !in_array($raw, $allowed, true)) {
        throw new ScTicketError("Invalid {$field}.");
    }
    return $raw;
}

/** Çalışanın kendi ticket'ları (son etkinliğe göre). */
function sc_tickets_for_user(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare("
        SELECT t.id, t.subject, t.category, t.priority, t.status, t.created_at,
               MAX(m.created_at) AS last_activity, COUNT(m.id) AS message_count
        FROM tickets t
        LEFT JOIN ticket_messages m ON m.ticket_id = t.id
        WHERE t.user_id = ?
        GROUP BY t.id
        ORDER BY last_activity DESC, t.id DESC
        LIMIT 200
    ");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/** Tek ticket — SADECE sahibi için. Başkasınınki/olmayan → null. */
function sc_ticket_for_user(PDO $pdo, int $ticketId, int $userId): ?array {
    $stmt = $pdo->prepare("
        SELECT id, subject, category, priority, status, created_at, updated_at
        FROM tickets
        WHERE id = ? AND user_id = ?
    ");
    $stmt->execute([$ticketId, $userId]);
    return $stmt->fetch() ?: null;
}

/**
 * Bir ticket'ın mesajları. Çağıran, ticket'ın erişimini doğrulamış olmalı (portal: sc_ticket_for_user).
 * $staffNames=false (portal): personel mesajlarında kullanıcı adı SQL'de NULL'lanır → panel giriş adı
 * çalışana hiç ulaşmaz (kaba kuvvet için hedef listesi olmasın). Sadece panel true geçer.
 */
function sc_ticket_messages(PDO $pdo, int $ticketId, bool $staffNames = false): array {
    $stmt = $pdo->prepare("
        SELECT m.sender, m.body, m.created_at,
               CASE WHEN m.sender = 'staff' AND ? = 0 THEN NULL ELSE u.username END AS username
        FROM ticket_messages m
        LEFT JOIN users u ON u.id = m.user_id
        WHERE m.ticket_id = ?
        ORDER BY m.id
    ");
    $stmt->execute([$staffNames ? 1 : 0, $ticketId]);
    return $stmt->fetchAll();
}

/** IDOR denemesi ya da olmayan ticket: kaydı yaz (kullanıcıya sadece 404 gösterilir). */
function sc_ticket_denied(PDO $pdo, int $userId, int $ticketId, string $what): void {
    sc_audit($pdo, 'TICKET_ACCESS_DENIED', $userId,
        "Ticket #{$ticketId} not found or not owned ({$what})");
}

/**
 * Yeni ticket + ilk mesaj + denetim kaydı (tek transaction).
 * department_id kullanıcının DB kaydından alınır (formdan değil).
 * $botBody (3C-2): asistan sohbetinden açılan ticket'ta bot cevabı (sender=bot, user_id NULL);
 * metin istemciden değil sunucu oturumundan gelir (lib/helpdesk.php).
 */
function sc_ticket_create(PDO $pdo, int $userId, array $input, ?string $botBody = null): int {
    $subject  = sc_ticket_text($input['subject'] ?? null, 'Subject', SC_TICKET_SUBJECT_MIN, SC_TICKET_SUBJECT_MAX, false);
    $body     = sc_ticket_text($input['body'] ?? null, 'Description', 1, SC_TICKET_BODY_MAX, true);
    $category = sc_ticket_enum($input['category'] ?? null, SC_TICKET_CATEGORIES, 'category');
    $priority = sc_ticket_enum($input['priority'] ?? null, SC_TICKET_PRIORITIES, 'priority');

    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM tickets
        WHERE user_id = ? AND created_at > NOW() - INTERVAL " . SC_TICKET_RATE_WINDOW . " MINUTE
    ");
    $stmt->execute([$userId]);
    if ((int) $stmt->fetchColumn() >= SC_TICKET_RATE_MAX) {
        throw new ScTicketError('You have opened too many tickets recently. Please try again later.', 429);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO tickets (user_id, department_id, category, priority, subject)
            SELECT id, department_id, ?, ?, ? FROM users WHERE id = ?
        ")->execute([$category, $priority, $subject, $userId]);
        $ticketId = (int) $pdo->lastInsertId();
        if ($ticketId === 0) {
            throw new RuntimeException('Ticket insert failed');
        }

        $pdo->prepare("
            INSERT INTO ticket_messages (ticket_id, sender, user_id, body) VALUES (?, 'user', ?, ?)
        ")->execute([$ticketId, $userId, $body]);

        if ($botBody !== null) {
            $bot = sc_ticket_text($botBody, 'Assistant answer', 1, SC_TICKET_BODY_MAX, true);
            $pdo->prepare("
                INSERT INTO ticket_messages (ticket_id, sender, user_id, body) VALUES (?, 'bot', NULL, ?)
            ")->execute([$ticketId, $bot]);
        }

        sc_audit($pdo, 'TICKET_CREATED', $userId,
            "Ticket #{$ticketId} created (category={$category}, priority={$priority}"
            . ($botBody !== null ? ', source=assistant' : '') . ')');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $ticketId;
}

/** Ticket'a mesaj ekler — sahiplik sorgunun içinde doğrulanır. Kapalı ticket'a mesaj eklenmez. */
function sc_ticket_add_message(PDO $pdo, int $ticketId, int $userId, mixed $rawBody): void {
    $body = sc_ticket_text($rawBody, 'Message', 1, SC_TICKET_BODY_MAX, true);

    $ticket = sc_ticket_for_user($pdo, $ticketId, $userId);
    if ($ticket === null) {
        sc_ticket_denied($pdo, $userId, $ticketId, 'add message');
        throw new ScTicketError('Ticket not found.', 404);
    }
    if ($ticket['status'] === 'closed') {
        throw new ScTicketError('This ticket is closed. Please open a new ticket.', 409);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO ticket_messages (ticket_id, sender, user_id, body) VALUES (?, 'user', ?, ?)
        ")->execute([$ticketId, $userId, $body]);
        sc_audit($pdo, 'TICKET_MESSAGE_ADDED', $userId, "Message added to ticket #{$ticketId}");
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* ---------------------------------------------------------------------------------------------
 * Personel tarafı (panel /tickets/, Aşama 3C-1). Yetki (rol) kontrolü çağıran sayfada guard ile
 * yapılır; bu fonksiyonlar tüm ticket'lara erişir. Yazma işlemleri tek transaction + denetim kaydı.
 * ------------------------------------------------------------------------------------------- */

/**
 * Liste filtresi: yok/boş → null (filtre yok); beyaz listede → değer; dizi ya da liste dışı → 422
 * (3B dersi: geçersiz tip sessizce "filtre yok"a düşmez).
 */
function sc_ticket_filter(mixed $raw, array $allowed, string $field): ?string {
    if ($raw === null || $raw === '') {
        return null;
    }
    return sc_ticket_enum($raw, $allowed, $field);
}

/** Tüm ticket'lar (filtreli), son etkinliğe göre. */
function sc_tickets_staff_list(PDO $pdo, ?string $status, ?string $priority): array {
    $where = [];
    $args  = [];
    if ($status !== null)   { $where[] = 't.status = ?';   $args[] = $status; }
    if ($priority !== null) { $where[] = 't.priority = ?'; $args[] = $priority; }

    $stmt = $pdo->prepare("
        SELECT t.id, t.subject, t.category, t.priority, t.status, t.created_at, t.updated_at,
               u.username, d.name AS department,
               MAX(m.created_at) AS last_activity, COUNT(m.id) AS message_count
        FROM tickets t
        JOIN users u            ON u.id = t.user_id
        LEFT JOIN departments d ON d.id = t.department_id
        LEFT JOIN ticket_messages m ON m.ticket_id = t.id
        " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
        GROUP BY t.id
        ORDER BY last_activity DESC, t.id DESC
        LIMIT 200
    ");
    $stmt->execute($args);
    return $stmt->fetchAll();
}

/** Tek ticket (herhangi bir kullanıcının) — sadece personel sayfaları için. Yoksa null. */
function sc_ticket_staff_get(PDO $pdo, int $ticketId): ?array {
    $stmt = $pdo->prepare("
        SELECT t.id, t.subject, t.category, t.priority, t.status, t.created_at, t.updated_at,
               u.username, d.name AS department
        FROM tickets t
        JOIN users u            ON u.id = t.user_id
        LEFT JOIN departments d ON d.id = t.department_id
        WHERE t.id = ?
    ");
    $stmt->execute([$ticketId]);
    return $stmt->fetch() ?: null;
}

/** Personel cevabı (sender=staff). Kapalı ticket'a cevap yazılmaz (409). */
function sc_ticket_staff_reply(PDO $pdo, int $ticketId, int $staffId, mixed $rawBody): void {
    $body = sc_ticket_text($rawBody, 'Reply', 1, SC_TICKET_BODY_MAX, true);

    $ticket = sc_ticket_staff_get($pdo, $ticketId);
    if ($ticket === null) {
        throw new ScTicketError('Ticket not found.', 404);
    }
    if ($ticket['status'] === 'closed') {
        throw new ScTicketError('This ticket is closed; replies are not allowed.', 409);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO ticket_messages (ticket_id, sender, user_id, body) VALUES (?, 'staff', ?, ?)
        ")->execute([$ticketId, $staffId, $body]);
        sc_audit($pdo, 'TICKET_STAFF_REPLY', $staffId, "Staff reply added to ticket #{$ticketId}");
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Durum değişikliği: enum (422) → geçiş tablosu (409) → koşullu UPDATE.
 * "WHERE id = ? AND status = <okunan>": iki personel aynı anda değiştirirse ikincisi eski duruma
 * göre karar vermiş olur; satır etkilenmez → 409 (sessizce ezmek yerine).
 */
function sc_ticket_set_status(PDO $pdo, int $ticketId, int $staffId, mixed $rawStatus): void {
    $new = sc_ticket_enum($rawStatus, SC_TICKET_STATUSES, 'status');

    $ticket = sc_ticket_staff_get($pdo, $ticketId);
    if ($ticket === null) {
        throw new ScTicketError('Ticket not found.', 404);
    }
    $old = $ticket['status'];
    if (!in_array($new, SC_TICKET_TRANSITIONS[$old] ?? [], true)) {
        throw new ScTicketError("Status change {$old} → {$new} is not allowed.", 409);
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE tickets SET status = ? WHERE id = ? AND status = ?");
        $stmt->execute([$new, $ticketId, $old]);
        if ($stmt->rowCount() !== 1) {
            throw new ScTicketError('The ticket was changed by someone else. Reload and try again.', 409);
        }
        sc_audit($pdo, 'TICKET_STATUS_CHANGED', $staffId, "Ticket #{$ticketId} status {$old} -> {$new}");
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
