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

/** Bir ticket'ın mesajları. Çağıran, ticket'ın sahipliğini sc_ticket_for_user ile doğrulamış olmalı. */
function sc_ticket_messages(PDO $pdo, int $ticketId): array {
    $stmt = $pdo->prepare("
        SELECT m.sender, m.body, m.created_at, u.username
        FROM ticket_messages m
        LEFT JOIN users u ON u.id = m.user_id
        WHERE m.ticket_id = ?
        ORDER BY m.id
    ");
    $stmt->execute([$ticketId]);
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
 */
function sc_ticket_create(PDO $pdo, int $userId, array $input): int {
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

        sc_audit($pdo, 'TICKET_CREATED', $userId,
            "Ticket #{$ticketId} created (category={$category}, priority={$priority})");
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
