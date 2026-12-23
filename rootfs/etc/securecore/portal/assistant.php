<?php
/*
 * SecureCore portal: /portal/assistant.php — IT asistanı (Aşama 3C-2).
 *
 * POST action=ask    : soru → KB (FULLTEXT) → Ollama → cevap (aynı yanıtta, HTTP koduyla:
 *                      422 girdi, 429 hız sınırı, 503 kapalı/meşgul/hata, 504 zaman aşımı).
 * POST action=ticket : son soru + bot cevabı ticket'a dönüşür (metin OTURUMDAN, formdan değil) → 303.
 * Ayrı FPM havuzunda çalışır (securecore-assistant, 75 sn): ana havuzun 30 sn sınırı değişmez.
 *
 * Gizlilik: sohbet DB'ye yazılmaz. Son soru/cevap sadece PHP oturumunda, ticket'a dönüştürmek için
 * en fazla SC_HD_SESSION_TTL saniye tutulur; yeni soru, ticket veya çıkış ile silinir.
 */
require_once '/etc/securecore/guard.php';
require_once '/etc/securecore/lib/helpdesk.php';
require_once '/etc/securecore/portal/layout.php';

sc_require_employee();
$userId = (int) $_SESSION['user_id'];
$cfg    = sc_hd_config();

$error    = '';
$question = '';
$result   = null;
$waitSec  = 0;

// Süresi geçmiş son sohbet oturumdan silinir
if (isset($_SESSION['hd_last']) && time() - (int) $_SESSION['hd_last']['ts'] > SC_HD_SESSION_TTL) {
    unset($_SESSION['hd_last']);
}

try {
    $pdo = sc_db();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        sc_portal_check_csrf();
        $action = $_POST['action'] ?? '';

        if ($action === 'ticket') {
            $last = $_SESSION['hd_last'] ?? null;
            if (!is_array($last)) {
                http_response_code(409);
                $error = 'There is no recent assistant conversation to convert. Ask a question first, or use the ticket form on My tickets.';
            } else {
                try {
                    $id = sc_hd_to_ticket($pdo, $userId, $last);
                    unset($_SESSION['hd_last']);
                    sc_audit($pdo, 'HELPDESK_TICKET_CREATED', $userId, "Ticket #{$id} from assistant (outcome={$last['outcome']})");
                    header('Location: /portal/ticket.php?id=' . $id . '&created=1', true, 303);
                    exit;
                } catch (ScTicketError $e) {
                    http_response_code($e->httpCode);
                    $error = $e->getMessage();
                }
            }
        } elseif ($action === 'ask') {
            unset($_SESSION['hd_last']);   // önceki sohbet bırakılmaz
            try {
                $question = sc_hd_question($_POST['question'] ?? null);
                $waitSec  = sc_hd_rate_wait($pdo, $userId);
                if ($waitSec > 0) {
                    http_response_code(429);
                    sc_audit($pdo, 'HELPDESK_RATE_LIMITED', $userId, "wait={$waitSec}s");
                    $error = "You are asking questions too quickly. Please wait {$waitSec} seconds, or open a ticket on My tickets.";
                } else {
                    // Model 60 sn'ye kadar sürebilir: oturum kilidi bırakılır, kullanıcının diğer
                    // portal sekmeleri beklemesin. Sonuç yazmak için oturum sonra yeniden açılır.
                    session_write_close();
                    $result = sc_hd_ask($pdo, $userId, $question);
                    session_start();

                    http_response_code(match ($result['outcome']) {
                        'ok', 'no_kb', 'blocked' => 200,
                        'timeout' => 504,
                        default => 503,
                    });
                    $_SESSION['hd_last'] = [
                        'ts'       => time(),
                        'question' => $question,
                        'answer'   => $result['answer'],
                        'outcome'  => $result['outcome'],
                        'category' => $result['articles'][0]['category'] ?? 'other',
                    ];
                }
            } catch (ScTicketError $e) {
                http_response_code($e->httpCode);
                $error = $e->getMessage();
                $question = is_string($_POST['question'] ?? null) ? $_POST['question'] : '';
            }
        } else {
            http_response_code(422);
            $error = 'Invalid action.';
        }
    }
} catch (Throwable $e) {
    error_log('SecureCore assistant error: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Service temporarily unavailable.';
    exit;
}

sc_portal_header('IT assistant');
sc_portal_alert($error);
?>
<section class="card">
    <h2>IT assistant</h2>
    <p class="muted">
        Answers come from our help articles and a local AI model. The assistant cannot change anything on
        your account and will never ask for your password. Your question is not stored unless you open a ticket.
    </p>
    <form method="POST" action="/portal/assistant.php">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="ask">
        <label for="question">Your question (English works best)</label>
        <textarea id="question" name="question" rows="4" required minlength="3"
                  maxlength="<?= (int) $cfg['max_input_chars'] ?>"><?= h($result === null ? $question : '') ?></textarea>
        <button type="submit">Ask</button>
    </form>
</section>

<?php if ($result !== null): ?>
<section class="card">
    <p class="meta">You asked:</p>
    <p class="plain"><?= h($question) ?></p>

    <?php if ($result['answer'] !== null): ?>
        <p class="meta">Assistant (AI-generated, may be wrong):</p>
        <div class="answer plain"><?= h($result['answer']) ?></div>
        <?php if ($result['truncated']): ?><p class="meta">The answer was cut short.</p><?php endif; ?>
    <?php else: ?>
        <?php sc_portal_alert($result['message'], 'info'); ?>
    <?php endif; ?>

    <?php if ($result['articles']): ?>
        <p class="meta">Related help articles:</p>
        <?php foreach ($result['articles'] as $a): ?>
            <details class="kb">
                <summary><?= h($a['title']) ?></summary>
                <div class="plain"><?= h($a['body']) ?></div>
            </details>
        <?php endforeach; ?>
    <?php endif; ?>

    <form method="POST" action="/portal/assistant.php">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="ticket">
        <p class="meta">Not solved? Your question and the assistant's answer will be sent to IT staff.</p>
        <button type="submit">Open a ticket</button>
    </form>
</section>
<?php endif; ?>
<?php sc_portal_footer();
