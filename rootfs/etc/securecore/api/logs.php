<?php
/*
 * GET /api/logs.php — denetim kayıtları (sadece admin).
 *
 * Parametreler (hepsi isteğe bağlı, hepsi doğrulanır):
 *   page      1..        sayfa numarası
 *   per_page  10..100    sayfa boyutu (varsayılan 25)
 *   action    A-Z_       tam eşleşme (örn. LOGIN_FAILED)
 *   q         ≤100 kar.  kullanıcı adı / denenen kullanıcı adı / IP / ayrıntı içinde arama
 *   from, to  YYYY-MM-DD tarih aralığı (dahil)
 *
 * Tüm sorgu prepared statement'tır; LIKE joker karakterleri (% _ \) kaçışlanır.
 * www-data'nın audit_logs üzerinde sadece SELECT + INSERT yetkisi var: bu uç kayıtları
 * okuyabilir ama asla değiştiremez/silemez.
 */
require_once '/etc/securecore/guard.php';

sc_require_admin(true);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

function sc_bad_request(string $msg): never {
    http_response_code(400);
    echo json_encode(['error' => $msg]);
    exit;
}

function sc_param(string $name): string {
    $v = $_GET[$name] ?? '';
    return is_string($v) ? trim($v) : '';
}

$page    = sc_param('page') === '' ? 1 : filter_var(sc_param('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
$perPage = sc_param('per_page') === '' ? 25 : filter_var(sc_param('per_page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => 100]]);
$action  = sc_param('action');
$q       = sc_param('q');
$from    = sc_param('from');
$to      = sc_param('to');

if ($page === false)    sc_bad_request('Invalid page');
if ($perPage === false) sc_bad_request('Invalid per_page (10-100)');
if ($action !== '' && !preg_match('/^[A-Z_]{1,50}$/', $action)) sc_bad_request('Invalid action');
if (strlen($q) > 100)   sc_bad_request('Search text too long');

$validDate = static function (string $d): bool {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
};
if ($from !== '' && !$validDate($from)) sc_bad_request('Invalid from date (YYYY-MM-DD)');
if ($to !== '' && !$validDate($to))     sc_bad_request('Invalid to date (YYYY-MM-DD)');

$where = [];
$args  = [];

if ($action !== '') {
    $where[] = 'a.action = ?';
    $args[] = $action;
}
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(u.username LIKE ? OR a.username_attempted LIKE ? OR a.ip_address LIKE ? OR a.details LIKE ?)';
    array_push($args, $like, $like, $like, $like);
}
if ($from !== '') {
    $where[] = 'a.created_at >= ?';
    $args[] = "$from 00:00:00";
}
if ($to !== '') {
    $where[] = 'a.created_at < ? + INTERVAL 1 DAY';
    $args[] = "$to 00:00:00";
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

try {
    $pdo = sc_db();

    $count = $pdo->prepare("SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id $whereSql");
    $count->execute($args);
    $total = (int) $count->fetchColumn();

    // LIMIT/OFFSET doğrulanmış tamsayılardır; yine de parametre olarak bağlanır
    $stmt = $pdo->prepare("
        SELECT a.id, a.created_at, a.action, u.username, a.username_attempted, a.ip_address, a.details
        FROM audit_logs a
        LEFT JOIN users u ON u.id = a.user_id
        $whereSql
        ORDER BY a.id DESC
        LIMIT ? OFFSET ?
    ");
    $i = 1;
    foreach ($args as $a) {
        $stmt->bindValue($i++, $a);
    }
    $stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
    $stmt->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    $actions = $pdo->query("SELECT DISTINCT action FROM audit_logs ORDER BY action")->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode([
        'items' => array_map(static fn($r) => [
            'id'                 => (int) $r['id'],
            'created_at'         => $r['created_at'],
            'action'             => $r['action'],
            'username'           => $r['username'],
            'username_attempted' => $r['username_attempted'],
            'ip_address'         => $r['ip_address'],
            'details'            => $r['details'],
        ], $stmt->fetchAll()),
        'page'     => $page,
        'per_page' => $perPage,
        'total'    => $total,
        'pages'    => max(1, (int) ceil($total / $perPage)),
        'actions'  => $actions,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

} catch (Throwable $e) {
    error_log('SecureCore logs error: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Logs unavailable']);
}
