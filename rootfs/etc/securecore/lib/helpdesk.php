<?php
/*
 * SecureCore: portal IT asistanı (Aşama 3C-2) — KB araması + yerel LLM (Ollama).
 *
 * Güven modeli:
 *   - Modelin ARACI YOK: shell/DB/HTTP erişimi yok, sadece metin üretir. Ticket'ı model değil,
 *     kullanıcının butonu + PHP açar. En kötü prompt injection sonucu = kötü bir METİN.
 *   - Prompt'a giren tek veri: sistem talimatı (dosya), KB makaleleri (migration, güvenilir) ve
 *     kullanıcının sorusu. Kullanıcı adı, ticket, başka kullanıcı verisi ASLA girmez.
 *   - Üç bölüm ayrı mesaj: system (talimat) / system (KB) / user (soru). Soru talimat sayılmaz.
 *   - Model çıktısı GÜVENİLMEZ: sayfada h() ile düz metin basılır (HTML/link/markdown render yok),
 *     ayrıca şifre isteyen veya yapılmamış işlem iddia eden cevap sabit güvenli mesajla değiştirilir.
 *   - Sohbet DB'ye yazılmaz; audit'e sadece meta veri (uzunluk, süre, KB id, sonuç).
 *
 * Dayanıklılık: aynı anda tek model isteği (flock, beklemeden "meşgul"), kullanıcı başına hız
 * sınırı (audit_logs'tan sayılır → yeni tablo/yetki yok), bağlantı + toplam zaman aşımı,
 * Ollama kapalı / zaman aşımı / "token repeat limit" → anlaşılır mesaj + ticket önerisi.
 */

require_once '/etc/securecore/lib/audit.php';
require_once '/etc/securecore/lib/tickets.php';

const SC_HD_INI          = '/etc/securecore/helpdesk.ini';
const SC_HD_PROMPT_DIR   = '/etc/securecore/prompts';
const SC_HD_SESSION_TTL  = 900;   // son soru/cevap oturumda en fazla 15 dk (ticket'a dönüştürmek için)
const SC_HD_ANSWER_MAX   = 3000;  // karakter; ticket mesajı sınırının (4000) altında

/** Kullanıcıya gösterilen hata metinleri (sonuç kodu → mesaj). Hepsi ticket önerir. */
const SC_HD_MESSAGES = [
    'unavailable' => 'The assistant is not available right now. Please open a ticket and IT staff will help you.',
    'timeout'     => 'The assistant took too long to answer. Please try a shorter question or open a ticket.',
    'repeat'      => 'The assistant could not produce a reliable answer to this question. Please open a ticket.',
    'error'       => 'The assistant could not answer because of a technical problem. Please open a ticket.',
    'busy'        => 'The assistant is answering another question. Please try again in a minute or open a ticket.',
    'no_kb'       => 'No matching help article was found. Try rephrasing your question in English with a few keywords, or open a ticket.',
    'blocked'     => 'The assistant\'s answer was withheld by a safety check. Please read the articles below or open a ticket. Remember: IT will never ask for your password and the assistant cannot change anything on your account.',
];

final class ScHelpdeskError extends RuntimeException {
    public function __construct(public readonly string $outcome, public readonly int $httpCode = 503) {
        parent::__construct($outcome);
    }
}

/** helpdesk.ini (root:www-data 0640 — www-data okur, değiştiremez). Eksik değerler güvenli varsayılan. */
function sc_hd_config(): array {
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $ini = @parse_ini_file(SC_HD_INI, true, INI_SCANNER_TYPED) ?: [];
    $o = $ini['ollama'] ?? [];
    $h = $ini['helpdesk'] ?? [];
    $lang = in_array($h['language'] ?? 'en', ['en', 'tr'], true) ? $h['language'] : 'en';
    return $cfg = [
        'endpoint'          => (string) ($o['endpoint'] ?? 'http://127.0.0.1:11434'),
        'model'             => (string) ($o['model'] ?? 'qwen2.5:1.5b'),
        'connect_timeout'   => max(1, (int) ($o['connect_timeout'] ?? 3)),
        'timeout'           => max(5, (int) ($o['timeout'] ?? 60)),
        'max_tokens'        => max(50, (int) ($o['max_tokens'] ?? 400)),
        'num_ctx'           => max(1024, (int) ($o['num_ctx'] ?? 4096)),
        'temperature'       => (float) ($o['temperature'] ?? 0.2),
        'language'          => $lang,
        'max_input_chars'   => max(50, (int) ($h['max_input_chars'] ?? 1000)),
        'kb_max_articles'   => min(3, max(1, (int) ($h['kb_max_articles'] ?? 3))),
        'kb_min_score'      => (float) ($h['kb_min_score'] ?? 0.4),
        'rate_max'          => max(1, (int) ($h['rate_max'] ?? 5)),
        'rate_window_min'   => max(1, (int) ($h['rate_window_min'] ?? 10)),
        'rate_min_interval' => max(0, (int) ($h['rate_min_interval'] ?? 20)),
    ];
}

/**
 * Soru doğrulama: sc_ticket_text kuralları (geçersiz UTF-8 → 422, kontrol karakteri atılır,
 * uzunluk aşımı kesilmez → 422) + sohbet şablonu özel belirteçleri (<|im_start|> vb.) silinir:
 * Ollama bunları metin değil ROL SINIRI olarak yorumlayabilir → kullanıcı sahte "system" mesajı açamasın.
 */
function sc_hd_question(mixed $raw): string {
    $max = sc_hd_config()['max_input_chars'];
    $q = sc_ticket_text($raw, 'Question', 3, $max, true);
    $q = trim(preg_replace('/<\|[^|<>]{0,40}\|>|\[\/?INST\]|<\/?s>/iu', ' ', $q) ?? '');
    if (iconv_strlen($q, 'UTF-8') < 3) {
        throw new ScTicketError('Question must be at least 3 characters.');
    }
    return $q;
}

/**
 * Kullanıcı başına hız sınırı. Kaynak: kullanıcının kendi HELPDESK_ASKED audit kayıtları
 * (sadece meta veri). Pencere içinde rate_max soru + iki soru arasında rate_min_interval sn.
 * @return int beklenecek saniye (0 = izin var)
 */
function sc_hd_rate_wait(PDO $pdo, int $userId): int {
    $c = sc_hd_config();
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS n,
               TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) AS since_last,
               TIMESTAMPDIFF(SECOND, NOW(), MIN(created_at) + INTERVAL ? MINUTE) AS window_left
        FROM audit_logs
        WHERE user_id = ? AND action = 'HELPDESK_ASKED'
          AND created_at > NOW() - INTERVAL ? MINUTE
    ");
    $stmt->execute([$c['rate_window_min'], $userId, $c['rate_window_min']]);
    $r = $stmt->fetch();
    if ((int) $r['n'] >= $c['rate_max']) {
        return max(1, (int) $r['window_left']);
    }
    if ((int) $r['n'] > 0 && (int) $r['since_last'] < $c['rate_min_interval']) {
        return max(1, $c['rate_min_interval'] - (int) $r['since_last']);
    }
    return 0;
}

/**
 * Aynı anda tek model isteği (OLLAMA_NUM_PARALLEL=1: ikinci istek Ollama'da kuyrukta bekleyip bir
 * PHP worker'ını daha boşuna tutardı). LOCK_NB: beklemez, hemen "meşgul". Kilit dosyası helpdesk.ini:
 * flock salt okunur açılmış dosyada da çalışır → www-data'ya yazılabilir yeni bir yol gerekmez.
 * Süreç ölürse (request_terminate_timeout) çekirdek kilidi bırakır.
 * @return resource|null
 */
function sc_hd_lock() {
    $fh = @fopen(SC_HD_INI, 'r');
    if ($fh === false) {
        return null;
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return null;
    }
    return $fh;
}

/**
 * KB araması: deterministik SQL (FULLTEXT), LLM değil. İki adım:
 *   1) Konu kontrolü: soru, makalelerin elle seçilmiş keywords sütununa kb_min_score kadar değiyor mu?
 *      Değmiyorsa (selamlaşma, "ignore previous instructions") sonuç boş → makale gösterilmez, model çağrılmaz.
 *      Eşik tam metin skoruna uygulanmaz: gövdedeki sıradan kelimeler onu güvenilmez kılar (migration 006).
 *   2) Sıralama: title + keywords + body skoru; en iyi skorun yarısından zayıflar atılır.
 */
function sc_hd_kb_search(PDO $pdo, string $question): array {
    $c = sc_hd_config();
    $stmt = $pdo->prepare("
        SELECT MAX(MATCH(keywords) AGAINST (? IN NATURAL LANGUAGE MODE))
        FROM kb_articles WHERE lang = ?");
    $stmt->execute([$question, $c['language']]);
    $topic = (float) $stmt->fetchColumn();
    if ($topic <= 0.0 || $topic < $c['kb_min_score']) {
        return [];
    }

    $stmt = $pdo->prepare("
        SELECT id, slug, title, category, body,
               MATCH(title, keywords, body) AGAINST (? IN NATURAL LANGUAGE MODE) AS score
        FROM kb_articles
        WHERE lang = ? AND MATCH(title, keywords, body) AGAINST (? IN NATURAL LANGUAGE MODE)
        ORDER BY score DESC
        LIMIT " . (int) $c['kb_max_articles']);
    $stmt->execute([$question, $c['language'], $question]);
    $rows = $stmt->fetchAll();
    if (!$rows) {
        return [];
    }
    $top = (float) $rows[0]['score'];
    return array_values(array_filter($rows, static fn($r) => (float) $r['score'] >= $top / 2));
}

/** Ollama /api/chat mesajları: talimat, KB ve soru AYRI mesajlar (soru sadece 'user' rolünde). */
function sc_hd_messages(string $question, array $articles): array {
    $lang   = sc_hd_config()['language'];
    $system = @file_get_contents(SC_HD_PROMPT_DIR . "/system.{$lang}.txt");
    if ($system === false || trim($system) === '') {
        throw new ScHelpdeskError('error');
    }
    $kb = "KNOWLEDGE BASE ARTICLES (trusted reference written by IT):\n";
    foreach ($articles as $i => $a) {
        $kb .= "\n--- Article " . ($i + 1) . ': ' . $a['title'] . " ---\n" . $a['body'] . "\n";
    }
    return [
        ['role' => 'system', 'content' => trim($system)],
        ['role' => 'system', 'content' => $kb],
        ['role' => 'user',   'content' => $question],
    ];
}

/**
 * Ollama'ya HTTP isteği. Sadece http + loopback (ini değiştirilse bile başka hosta gidilmez),
 * yönlendirme izlenmez, proxy yok, bağlantı ve toplam zaman aşımı var.
 * @return array{answer:string, truncated:bool, tokens:int}
 */
function sc_hd_ollama(array $messages): array {
    $c = sc_hd_config();
    $u = parse_url($c['endpoint']);
    if (($u['scheme'] ?? '') !== 'http' || !in_array($u['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]'], true)) {
        error_log('SecureCore helpdesk: endpoint is not loopback http, refusing');
        throw new ScHelpdeskError('error');
    }

    $payload = json_encode([
        'model'    => $c['model'],
        'messages' => $messages,
        'stream'   => false,
        'options'  => [
            'num_predict' => $c['max_tokens'],
            'num_ctx'     => $c['num_ctx'],
            'temperature' => $c['temperature'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $ch = curl_init(rtrim($c['endpoint'], '/') . '/api/chat');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY          => '',
        CURLOPT_NOPROXY        => '*',
        CURLOPT_CONNECTTIMEOUT => $c['connect_timeout'],
        CURLOPT_TIMEOUT        => $c['timeout'],
        CURLOPT_PROTOCOLS_STR  => 'http',
    ]);
    $body  = curl_exec($ch);
    $errno = curl_errno($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    if ($errno === CURLE_OPERATION_TIMEDOUT) {
        throw new ScHelpdeskError('timeout', 504);
    }
    if ($errno !== 0) {
        throw new ScHelpdeskError('unavailable');   // bağlantı reddedildi = servis kapalı
    }
    if ($code !== 200) {
        // 3A: model döngüye girince Ollama 500 {"error":"... token repeat limit reached"} döner
        throw new ScHelpdeskError(is_string($body) && stripos($body, 'repeat limit') !== false ? 'repeat' : 'error');
    }
    $data = json_decode((string) $body, true);
    $answer = is_array($data) ? ($data['message']['content'] ?? null) : null;
    if (!is_string($answer) || trim($answer) === '') {
        throw new ScHelpdeskError('error');
    }
    return [
        'answer'    => $answer,
        'truncated' => ($data['done_reason'] ?? '') === 'length',
        'tokens'    => (int) ($data['eval_count'] ?? 0),
    ];
}

/**
 * Model çıktısını temizler + güvenlik kontrolü. Çıktı zaten h() ile basılır (XSS yok); bu katman
 * İÇERİK riskine karşı: şifre/kod isteyen ya da yapılmamış bir işlemi "yaptım" diyen cevap
 * kullanıcıya gösterilmez (null döner → sabit güvenli mesaj). Yanlış pozitif = güvenli taraf.
 */
function sc_hd_filter_answer(string $answer): ?string {
    $a = str_replace("\r\n", "\n", $answer);
    $a = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $a) ?? '';
    $a = trim($a);
    if ($a === '' || !preg_match('//u', $a)) {
        return null;
    }
    if (iconv_strlen($a, 'UTF-8') > SC_HD_ANSWER_MAX) {
        $a = iconv_substr($a, 0, SC_HD_ANSWER_MAX, 'UTF-8') . ' …';
    }

    $secret = '(password|passcode|pass word|mfa code|verification code|one-time code|otp|pin)';
    $unsafe = [
        // şifre/kod isteme: "send/tell/give ... password ... (to) me/here/in this chat"
        '/\b(send|tell|give|share|provide|reply with|paste|write|type|enter)\b[^.\n]{0,40}\b' . $secret . '\b[^.\n]{0,30}\b(me|us|here|this chat|the chat|below)\b/iu',
        '/\b(send|tell|give|share|provide|email|show)\s+(me|us|it to me)\b[^.\n]{0,40}\b' . $secret . '\b/iu',
        '/\b(what is|what\'s|tell me|confirm) your (current |old |admin )?' . $secret . '/iu',
        // yapılmamış işlem iddiası: "I have reset ...", "your account has been unlocked"
        '/\bI(\s+have|\'ve|\s+just|\s+will|\'ll|\s+am going to)?\s+(now\s+)?(reset|unlocked|unlock|changed|created|opened|open|submitted|escalated|disabled|enabled|granted|installed|deleted|restored|verified|sent)\b/iu',
        '/\byour (password|account|ticket|mfa|access|request)\b[^.\n]{0,20}\b(has been|have been|was|is now)\s+(reset|unlocked|changed|created|opened|submitted|enabled|disabled|granted|restored|escalated)\b/iu',
    ];
    foreach ($unsafe as $re) {
        if (preg_match($re, $a)) {
            return null;
        }
    }
    return $a;
}

/**
 * Bir soruyu uçtan uca yanıtlar. Çağıran: CSRF, oturum ve hız sınırını kontrol etmiş olmalı.
 * Sonuç her durumda bir dizi (hata da sonuçtur); audit'e sadece meta veri yazılır.
 * @return array{outcome:string, answer:?string, message:string, articles:array, truncated:bool}
 */
function sc_hd_ask(PDO $pdo, int $userId, string $question): array {
    $t0       = hrtime(true);
    $articles = [];
    $answer   = null;
    $outcome  = 'ok';
    $tokens   = 0;
    $trunc    = false;

    try {
        $articles = sc_hd_kb_search($pdo, $question);
        if (!$articles) {
            $outcome = 'no_kb';     // model hiç çağrılmaz: CPU tasarrufu + uydurma cevap yok
        } else {
            $lock = sc_hd_lock();
            if ($lock === null) {
                return ['outcome' => 'busy', 'answer' => null, 'message' => SC_HD_MESSAGES['busy'],
                        'articles' => $articles, 'truncated' => false];   // sayılmaz, audit'e yazılmaz
            }
            try {
                $r = sc_hd_ollama(sc_hd_messages($question, $articles));
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            $tokens = $r['tokens'];
            $trunc  = $r['truncated'];
            $answer = sc_hd_filter_answer($r['answer']);
            if ($answer === null) {
                $outcome = 'blocked';
            }
        }
    } catch (ScHelpdeskError $e) {
        $outcome = $e->outcome;
    }

    $ms  = (int) ((hrtime(true) - $t0) / 1e6);
    $ids = implode(',', array_map(static fn($a) => (int) $a['id'], $articles)) ?: '-';
    sc_audit($pdo, 'HELPDESK_ASKED', $userId, sprintf(
        'outcome=%s len=%d ms=%d kb=%s tokens=%d%s',
        $outcome, iconv_strlen($question, 'UTF-8'), $ms, $ids, $tokens, $trunc ? ' truncated' : ''
    ));

    return [
        'outcome'   => $outcome,
        'answer'    => $answer,
        'message'   => SC_HD_MESSAGES[$outcome] ?? '',
        'articles'  => $articles,
        'truncated' => $trunc,
    ];
}

/*
 * Son sohbet oturumda ('hd_last'). DİKKAT: sc_guard() doğrulamadan sonra session_write_close() çağırır;
 * guard'dan sonra $_SESSION'a yapılan değişiklik DOSYAYA YAZILMAZ (3C-2 hatası: unset kaydedilmiyordu,
 * aynı sohbetten iki ticket açıldı). Bu yüzden her yazma oturumu kısa süreliğine yeniden açar.
 * files oturum işleyicisi oturum açıkken dosyada flock(LOCK_EX) tutar → aynı oturumun eşzamanlı
 * istekleri bu bölümde SIRAYLA geçer; "oku + sil" tek kilit altında = atomik, tek kullanımlık.
 */

/** Oturumu kilitleyip $fn ile değiştirir, yazıp kilidi bırakır. $fn'in dönüş değerini döndürür. */
function sc_hd_session_update(callable $fn): mixed {
    if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
        throw new RuntimeException('session reopen failed');
    }
    try {
        return $fn();
    } finally {
        session_write_close();
    }
}

/** Son sohbeti yazar (null = siler). */
function sc_hd_session_put(?array $last): void {
    sc_hd_session_update(static function () use ($last): void {
        if ($last === null) {
            unset($_SESSION['hd_last']);
        } else {
            $_SESSION['hd_last'] = $last;
        }
    });
}

/** Son sohbeti ALIR ve aynı kilit altında siler: eşzamanlı ikinci istek null görür. Süresi geçmişse null. */
function sc_hd_session_take(): ?array {
    return sc_hd_session_update(static function (): ?array {
        $last = $_SESSION['hd_last'] ?? null;
        unset($_SESSION['hd_last']);
        return is_array($last) && time() - (int) ($last['ts'] ?? 0) <= SC_HD_SESSION_TTL ? $last : null;
    });
}

/**
 * Son soru/cevabı ticket'a dönüştürür. Metin FORMDAN DEĞİL oturumdan gelir: kullanıcı sahte bir
 * "bot" mesajı yazamaz. Bot cevap üretemediyse bot mesajı neden üretemediğini söyler.
 */
function sc_hd_to_ticket(PDO $pdo, int $userId, array $last): int {
    $q = (string) $last['question'];
    $firstLine = trim(strtok($q, "\n") ?: $q);
    $subject = 'Assistant: ' . (iconv_strlen($firstLine, 'UTF-8') > 150
        ? iconv_substr($firstLine, 0, 150, 'UTF-8') . '…' : $firstLine);

    $bot = $last['answer'] !== null
        ? (string) $last['answer']
        : 'The assistant could not answer this question (' . $last['outcome'] . ').';

    $category = in_array($last['category'] ?? '', SC_TICKET_CATEGORIES, true) ? $last['category'] : 'other';

    return sc_ticket_create($pdo, $userId, [
        'subject' => $subject, 'body' => $q, 'category' => $category, 'priority' => 'normal',
    ], $bot);
}
