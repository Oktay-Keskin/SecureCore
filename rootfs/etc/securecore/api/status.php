<?php
/*
 * GET /api/status.php — panelin canlı verisi (nginx bu yolu buraya yönlendirir).
 * Kod web kökü dışında; önce yetki kontrolü, sonra modüller.
 */
require_once '/etc/securecore/guard.php';

sc_require_admin(true);

require_once '/etc/securecore/lib/system.php';
require_once '/etc/securecore/lib/services.php';
require_once '/etc/securecore/lib/identity.php';
require_once '/etc/securecore/lib/departments.php';
require_once '/etc/securecore/lib/security.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $pdo         = sc_db();
    $metrics     = sc_system_metrics();
    $services    = sc_service_status();
    $departments = sc_departments($pdo);
    $identity    = sc_identity($pdo, $departments);
    $folders     = sc_department_folders($departments);
    $security    = sc_security_snapshot();
    $logins      = sc_login_stats($pdo);
    $alerts      = sc_security_alerts($security, $logins, $folders, $identity, sc_php_hardening());

    $activeServices = count(array_filter($services, static fn($s) => $s['active'] === 'active'));

    echo json_encode($metrics + [
        'services'    => $services,
        'security'    => $security,
        'alerts'      => $alerts,
        'logins'      => $logins,
        'identity'    => $identity,
        'departments' => array_map(static fn($d) => ['name' => $d['name'], 'linux_group' => $d['linux_group']], $departments),
        'folders'     => $folders,
        'stats' => [
            'departments'     => count($departments),
            'services_active' => $activeServices,
            'services_total'  => count($services),
            'failed_logins'   => $logins['failed_24h'],
        ],
        'timestamp' => date('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

} catch (Throwable $e) {
    error_log('SecureCore status error: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'System metrics unavailable']);
}
