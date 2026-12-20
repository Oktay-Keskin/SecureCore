<?php
/*
 * SecureCore panel: /tickets/ticket.php?id=N — ticket detayı, mesaj geçmişi, personel cevabı,
 * durum değişikliği.
 *
 * Yetki SUNUCUDA, metoda göre: GET → admin/operator/viewer; POST → sadece admin/operator.
 * Viewer'a form gösterilmez, ama elle POST atarsa guard 403 döner ve ACCESS_DENIED_ROLE yazar
 * (arayüzde gizlemek yetki kontrolü değildir).
 */
require_once '/etc/securecore/guard.php';
require_once '/etc/securecore/lib/tickets.php';
require_once '/etc/securecore/tickets/layout.php';

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
sc_require_panel($isPost ? SC_TICKET_WRITE_ROLES : SC_TICKET_VIEW_ROLES);
$staffId = (int) $_SESSION['user_id'];

function sc_staff_not_found(): never {
    http_response_code(404);
    sc_staff_header('Not found');
    echo '<section class="card"><h2>Ticket not found</h2>'
       . '<p><a href="/tickets/">Back to tickets</a></p></section>';
    sc_portal_footer();
    exit;
}

// id: sadece pozitif tam sayı (dizi, negatif, "1abc" vb. → 404)
$rawId    = $_GET['id'] ?? '';
$ticketId = (is_string($rawId) && preg_match('/^[1-9][0-9]{0,9}$/', $rawId)) ? (int) $rawId : 0;
if ($ticketId === 0 || $ticketId > 4294967295) {
    sc_staff_not_found();
}

$error = '';
$draft = '';

try {
    $pdo = sc_db();

    if ($isPost) {
        sc_portal_check_csrf();
        $draft = is_string($_POST['body'] ?? null) ? $_POST['body'] : '';
        try {
            $action = sc_ticket_enum($_POST['action'] ?? null, ['reply', 'status'], 'action');
            if ($action === 'reply') {
                sc_ticket_staff_reply($pdo, $ticketId, $staffId, $_POST['body'] ?? null);
            } else {
                sc_ticket_set_status($pdo, $ticketId, $staffId, $_POST['status'] ?? null);
            }
            header('Location: /tickets/ticket.php?id=' . $ticketId, true, 303);
            exit;
        } catch (ScTicketError $e) {
            if ($e->httpCode === 404) {
                sc_staff_not_found();
            }
            http_response_code($e->httpCode);
            $error = $e->getMessage();
        }
    }

    $ticket = sc_ticket_staff_get($pdo, $ticketId);
    if ($ticket === null) {
        sc_staff_not_found();
    }
    $messages = sc_ticket_messages($pdo, $ticketId, true);   // personel adları sadece panelde
} catch (Throwable $e) {
    sc_staff_unavailable($e);
}

$senderLabels = ['user' => 'Employee', 'bot' => 'Help Desk Assistant', 'staff' => 'IT Support'];
$next = SC_TICKET_TRANSITIONS[$ticket['status']] ?? [];

sc_staff_header('Ticket #' . $ticketId);
sc_portal_alert($error);
?>
<p><a href="/tickets/">&larr; All tickets</a></p>

<section class="card">
    <h2>#<?= h($ticket['id']) ?> &middot; <?= h($ticket['subject']) ?></h2>
    <p class="meta">
        <span class="badge <?= h($ticket['status']) ?>"><?= h(SC_STATUS_LABELS[$ticket['status']] ?? $ticket['status']) ?></span>
        Employee: <?= h($ticket['username']) ?> &middot; Department: <?= h($ticket['department'] ?? '-') ?>
        &middot; Category: <?= h($ticket['category']) ?> &middot; Priority: <?= h($ticket['priority']) ?>
        &middot; Opened: <?= h($ticket['created_at']) ?> &middot; Updated: <?= h($ticket['updated_at']) ?>
    </p>

    <ol class="thread">
    <?php foreach ($messages as $m): ?>
        <li class="msg <?= h($m['sender']) ?>">
            <div class="msg-head">
                <strong><?= h(($senderLabels[$m['sender']] ?? $m['sender']) . ($m['username'] !== null ? ' (' . $m['username'] . ')' : '')) ?></strong>
                <span class="muted"><?= h($m['created_at']) ?></span>
            </div>
            <div class="msg-body"><?= h($m['body']) ?></div>
        </li>
    <?php endforeach; ?>
    </ol>
</section>

<?php if (!sc_staff_can_write()): ?>
<p class="muted">Read-only access (viewer).</p>
<?php else: ?>
    <?php if ($next): ?>
    <section class="card">
        <h2>Change status</h2>
        <form method="POST" action="/tickets/ticket.php?id=<?= h($ticketId) ?>">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="status">
            <label for="status">New status</label>
            <select id="status" name="status">
            <?php foreach ($next as $s): ?>
                <option value="<?= h($s) ?>"><?= h(SC_STATUS_LABELS[$s] ?? $s) ?></option>
            <?php endforeach; ?>
            </select>
            <button type="submit">Update</button>
        </form>
    </section>
    <?php endif; ?>
    <?php if ($ticket['status'] !== 'closed'): ?>
    <section class="card">
        <h2>Reply</h2>
        <form method="POST" action="/tickets/ticket.php?id=<?= h($ticketId) ?>">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="reply">
            <label for="body">Message to employee</label>
            <textarea id="body" name="body" rows="4" required maxlength="<?= SC_TICKET_BODY_MAX ?>"><?= h($draft) ?></textarea>
            <button type="submit">Send reply</button>
        </form>
    </section>
    <?php else: ?>
    <p class="muted">This ticket is closed.</p>
    <?php endif; ?>
<?php endif;
sc_portal_footer();
