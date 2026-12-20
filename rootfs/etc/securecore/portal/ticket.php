<?php
/*
 * SecureCore portal: /portal/ticket.php?id=N — ticket detayı + mesaj ekleme.
 *
 * IDOR: ticket sadece "id = ? AND user_id = <oturum>" ile okunur. Başkasının ya da olmayan
 * ticket → aynı 404 (varlık sızmaz) + TICKET_ACCESS_DENIED denetim kaydı.
 */
require_once '/etc/securecore/guard.php';
require_once '/etc/securecore/lib/tickets.php';
require_once '/etc/securecore/portal/layout.php';

sc_require_employee();
$userId = (int) $_SESSION['user_id'];

function sc_portal_not_found(): never {
    http_response_code(404);
    sc_portal_header('Not found');
    echo '<section class="card"><h2>Ticket not found</h2>'
       . '<p class="muted">This ticket does not exist or you do not have access to it.</p>'
       . '<p><a href="/portal/">Back to my tickets</a></p></section>';
    sc_portal_footer();
    exit;
}

// id: sadece pozitif tam sayı (dizi, negatif, "1abc" vb. → 404)
$rawId    = $_GET['id'] ?? '';
$ticketId = (is_string($rawId) && preg_match('/^[1-9][0-9]{0,9}$/', $rawId)) ? (int) $rawId : 0;
if ($ticketId === 0 || $ticketId > 4294967295) {
    sc_portal_not_found();
}

$error = '';
$draft = '';

try {
    $pdo = sc_db();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        sc_portal_check_csrf();
        $draft = is_string($_POST['body'] ?? null) ? $_POST['body'] : '';
        try {
            sc_ticket_add_message($pdo, $ticketId, $userId, $_POST['body'] ?? null);
            header('Location: /portal/ticket.php?id=' . $ticketId, true, 303);
            exit;
        } catch (ScTicketError $e) {
            if ($e->httpCode === 404) {
                sc_portal_not_found();
            }
            http_response_code($e->httpCode);
            $error = $e->getMessage();
        }
    }

    $ticket = sc_ticket_for_user($pdo, $ticketId, $userId);
    if ($ticket === null) {
        sc_ticket_denied($pdo, $userId, $ticketId, 'view');
        sc_portal_not_found();
    }
    $messages = sc_ticket_messages($pdo, $ticketId);
} catch (Throwable $e) {
    error_log('SecureCore portal error: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Service temporarily unavailable.';
    exit;
}

// Personel her zaman sadece "IT Support": panel giriş adı çalışanlara gösterilmez (sorgu da NULL döner).
$senderLabels = ['user' => 'You', 'bot' => 'Help Desk Assistant', 'staff' => 'IT Support'];

sc_portal_header('Ticket #' . $ticketId);
// Sadece bayrak okunur; metin sabittir (URL'den metin yansıtılmaz).
if (($_GET['created'] ?? '') === '1' && $error === '') {
    sc_portal_alert('Your ticket has been created. IT support will reply here.', 'success');
}
sc_portal_alert($error);
?>
<p><a href="/portal/">&larr; My tickets</a></p>

<section class="card">
    <h2>#<?= h($ticket['id']) ?> &middot; <?= h($ticket['subject']) ?></h2>
    <p class="meta">
        <span class="badge <?= h($ticket['status']) ?>"><?= h(SC_STATUS_LABELS[$ticket['status']] ?? $ticket['status']) ?></span>
        Category: <?= h($ticket['category']) ?> &middot; Priority: <?= h($ticket['priority']) ?>
        &middot; Opened: <?= h($ticket['created_at']) ?>
    </p>

    <ol class="thread">
    <?php foreach ($messages as $m): ?>
        <li class="msg <?= h($m['sender']) ?>">
            <div class="msg-head">
                <strong><?= h($senderLabels[$m['sender']] ?? $m['sender']) ?></strong>
                <span class="muted"><?= h($m['created_at']) ?></span>
            </div>
            <div class="msg-body"><?= h($m['body']) ?></div>
        </li>
    <?php endforeach; ?>
    </ol>
</section>

<?php if ($ticket['status'] !== 'closed'): ?>
<section class="card">
    <h2>Add a message</h2>
    <form method="POST" action="/portal/ticket.php?id=<?= h($ticketId) ?>">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <label for="body">Message</label>
        <textarea id="body" name="body" rows="4" required maxlength="<?= SC_TICKET_BODY_MAX ?>"><?= h($draft) ?></textarea>
        <button type="submit">Send</button>
    </form>
</section>
<?php else: ?>
<p class="muted">This ticket is closed. Please open a new ticket if you need more help.</p>
<?php endif;
sc_portal_footer();
