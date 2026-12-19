<?php
/*
 * POST /api/scan.php — "Run Security Scan" (sadece admin, CSRF korumalı).
 *
 * Web süreci (www-data) root komut ÇALIŞTIRMAZ ve sudo yetkisi yoktur. Bunun yerine:
 *   1) www-data, /var/lib/securecore/requests/ dizinine boş bir "scan" dosyası bırakır
 *      (dizin root:www-data 0730 → www-data dosya oluşturabilir ama dizini listeleyemez).
 *   2) systemd'nin securecore-scan.path birimi dosyayı görünce, root olarak çalışan
 *      securecore-security.service'i (toplayıcı) başlatır; servis önce dosyayı siler.
 * Dosyanın İÇERİĞİ okunmaz: www-data root'un ne yapacağını etkileyemez, sadece zamanlamasını
 * (ve o da hız sınırlıyla) değiştirebilir. Ele geçirilmiş bir web süreci en fazla fazladan bir
 * güvenlik taraması tetikler.
 */
require_once '/etc/securecore/guard.php';
require_once '/etc/securecore/lib/audit.php';
require_once '/etc/securecore/lib/security.php';

sc_require_admin(true);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const SC_SCAN_REQUEST  = '/var/lib/securecore/requests/scan';
const SC_SCAN_MIN_GAP  = 20;   // saniye: son taramadan bu kadar süre geçmeden yenisi istenemez

function sc_json(int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sc_json(405, ['error' => 'Method not allowed']);
}

// CSRF: token, sayfadaki <meta name="csrf-token"> değerinden X-CSRF-Token başlığıyla gelir
$token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$csrf  = (string) ($_SESSION['csrf'] ?? '');
if ($csrf === '' || !hash_equals($csrf, $token)) {
    sc_json(403, ['error' => 'Invalid CSRF token']);
}

clearstatcache(true, SC_SCAN_REQUEST);
if (file_exists(SC_SCAN_REQUEST)) {
    sc_json(202, ['status' => 'queued', 'message' => 'A scan is already queued']);
}

$snapshot = sc_security_snapshot();
if (($snapshot['age_seconds'] ?? PHP_INT_MAX) < SC_SCAN_MIN_GAP && $snapshot['status'] === 'fresh') {
    sc_json(429, ['status' => 'recent', 'message' => 'Security data is only '
        . (int) $snapshot['age_seconds'] . 's old; try again shortly']);
}

// 'x' kipi: dosya varsa başarısız olur (yarış durumunda iki istek tek tarama üretir)
$fh = @fopen(SC_SCAN_REQUEST, 'x');
if ($fh === false) {
    if (file_exists(SC_SCAN_REQUEST)) {
        sc_json(202, ['status' => 'queued', 'message' => 'A scan is already queued']);
    }
    error_log('SecureCore scan: cannot create request file');
    sc_json(503, ['error' => 'Scan service unavailable']);
}
fclose($fh);

try {
    sc_audit(sc_db(), 'SECURITY_SCAN_REQUESTED', (int) $_SESSION['user_id'], 'On-demand scan from dashboard');
} catch (Throwable $e) {
    error_log('SecureCore scan audit error: ' . $e->getMessage());
}

sc_json(202, ['status' => 'queued', 'message' => 'Security scan queued']);
