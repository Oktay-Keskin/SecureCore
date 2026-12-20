<?php
/*
 * SecureCore portal: /portal/ — çalışanın kendi ticket'ları + yeni ticket formu.
 * POST → ticket oluşturur (CSRF), başarıda ticket sayfasına 303 (PRG: yenile = tekrar gönderme yok).
 */
require_once '/etc/securecore/guard.php';
require_once '/etc/securecore/lib/tickets.php';
require_once '/etc/securecore/portal/layout.php';

sc_require_employee();
$userId = (int) $_SESSION['user_id'];

$error = '';
$form  = ['subject' => '', 'body' => '', 'category' => 'other', 'priority' => 'normal'];

try {
    $pdo = sc_db();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        sc_portal_check_csrf();
        // Doğrulamaya HAM girdi gider: dizi/eksik/enum dışı değer → 422 (varsayılana sessizce düşmez).
        // $form sadece hata sonrası formu yeniden doldurmak içindir (orada da sadece string'ler).
        $raw = [];
        foreach (array_keys($form) as $k) {
            $raw[$k] = $_POST[$k] ?? null;
            if (is_string($raw[$k])) {
                $form[$k] = $raw[$k];
            }
        }
        try {
            $id = sc_ticket_create($pdo, $userId, $raw);
            header('Location: /portal/ticket.php?id=' . $id . '&created=1', true, 303);
            exit;
        } catch (ScTicketError $e) {
            http_response_code($e->httpCode);
            $error = $e->getMessage();
        }
    }

    $tickets = sc_tickets_for_user($pdo, $userId);
} catch (Throwable $e) {
    error_log('SecureCore portal error: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Service temporarily unavailable.';
    exit;
}

sc_portal_header('My tickets');
sc_portal_alert($error);
?>
<section class="card">
    <h2>My tickets</h2>
    <?php if (!$tickets): ?>
        <p class="muted">You have no tickets yet.</p>
    <?php else: ?>
    <table>
        <thead><tr><th>#</th><th>Subject</th><th>Category</th><th>Priority</th><th>Status</th><th>Last activity</th></tr></thead>
        <tbody>
        <?php foreach ($tickets as $t): ?>
            <tr>
                <td><?= h($t['id']) ?></td>
                <td><a href="/portal/ticket.php?id=<?= h($t['id']) ?>"><?= h($t['subject']) ?></a></td>
                <td><?= h($t['category']) ?></td>
                <td><?= h($t['priority']) ?></td>
                <td><span class="badge <?= h($t['status']) ?>"><?= h(SC_STATUS_LABELS[$t['status']] ?? $t['status']) ?></span></td>
                <td><?= h($t['last_activity'] ?? $t['created_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Open a new ticket</h2>
    <form method="POST" action="/portal/">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">

        <label for="subject">Subject</label>
        <input id="subject" name="subject" required
               minlength="<?= SC_TICKET_SUBJECT_MIN ?>" maxlength="<?= SC_TICKET_SUBJECT_MAX ?>"
               value="<?= h($form['subject']) ?>">

        <div class="row">
            <div>
                <label for="category">Category</label>
                <select id="category" name="category">
                <?php foreach (SC_TICKET_CATEGORIES as $c): ?>
                    <option value="<?= h($c) ?>"<?= $form['category'] === $c ? ' selected' : '' ?>><?= h(ucfirst($c)) ?></option>
                <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="priority">Priority</label>
                <select id="priority" name="priority">
                <?php foreach (SC_TICKET_PRIORITIES as $p): ?>
                    <option value="<?= h($p) ?>"<?= $form['priority'] === $p ? ' selected' : '' ?>><?= h(ucfirst($p)) ?></option>
                <?php endforeach; ?>
                </select>
            </div>
        </div>

        <label for="body">Description</label>
        <textarea id="body" name="body" rows="6" required
                  maxlength="<?= SC_TICKET_BODY_MAX ?>"><?= h($form['body']) ?></textarea>

        <button type="submit">Submit ticket</button>
    </form>
</section>
<?php sc_portal_footer();
