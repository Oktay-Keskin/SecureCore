<?php
/*
 * SecureCore panel: /tickets/ — tüm destek talepleri (durum/öncelik filtresi).
 * Roller: admin, operator, viewer (görüntüleme). Sadece GET (nginx + burada).
 */
require_once '/etc/securecore/guard.php';
require_once '/etc/securecore/lib/tickets.php';
require_once '/etc/securecore/tickets/layout.php';

sc_require_panel(SC_TICKET_VIEW_ROLES);

$error   = '';
$tickets = [];
$status  = $priority = null;

try {
    $pdo = sc_db();
    try {
        $status   = sc_ticket_filter($_GET['status'] ?? null, SC_TICKET_STATUSES, 'status filter');
        $priority = sc_ticket_filter($_GET['priority'] ?? null, SC_TICKET_PRIORITIES, 'priority filter');
        $tickets  = sc_tickets_staff_list($pdo, $status, $priority);
    } catch (ScTicketError $e) {
        http_response_code($e->httpCode);
        $error = $e->getMessage();
    }
} catch (Throwable $e) {
    sc_staff_unavailable($e);
}

/** <option> listesi; seçili değer sadece doğrulanmış filtreden gelir. */
function sc_options(array $labels, ?string $selected): string {
    $out = '<option value="">All</option>';
    foreach ($labels as $value => $label) {
        $sel  = $value === $selected ? ' selected' : '';
        $out .= '<option value="' . h($value) . '"' . $sel . '>' . h($label) . '</option>';
    }
    return $out;
}

sc_staff_header('Support tickets');
sc_portal_alert($error);
?>
<section class="card">
    <h2>Support tickets</h2>
    <?php if (!sc_staff_can_write()): ?>
        <p class="muted">Read-only access (viewer).</p>
    <?php endif; ?>
    <form method="GET" action="/tickets/" class="row">
        <div>
            <label for="status">Status</label>
            <select id="status" name="status"><?= sc_options(SC_STATUS_LABELS, $status) ?></select>
        </div>
        <div>
            <label for="priority">Priority</label>
            <select id="priority" name="priority"><?= sc_options(SC_PRIORITY_LABELS, $priority) ?></select>
        </div>
        <button type="submit">Filter</button>
    </form>
</section>

<section class="card">
    <?php if (!$tickets): ?>
        <p class="muted">No tickets match.</p>
    <?php else: ?>
    <table>
        <thead><tr><th>#</th><th>Subject</th><th>Employee</th><th>Department</th><th>Priority</th><th>Status</th><th>Last activity</th></tr></thead>
        <tbody>
        <?php foreach ($tickets as $t): ?>
            <tr>
                <td><?= h($t['id']) ?></td>
                <td><a href="/tickets/ticket.php?id=<?= h($t['id']) ?>"><?= h($t['subject']) ?></a></td>
                <td><?= h($t['username']) ?></td>
                <td><?= h($t['department'] ?? '-') ?></td>
                <td><?= h(SC_PRIORITY_LABELS[$t['priority']] ?? $t['priority']) ?></td>
                <td><span class="badge <?= h($t['status']) ?>"><?= h(SC_STATUS_LABELS[$t['status']] ?? $t['status']) ?></span></td>
                <td><?= h($t['last_activity'] ?? $t['created_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>
<?php
sc_portal_footer();
