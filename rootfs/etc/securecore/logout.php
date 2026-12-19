<?php
/*
 * SecureCore: çıkış.
 *
 * Sadece POST + CSRF token: GET ile çıkış olsaydı, başka bir sitedeki
 * <img src="https://.../logout.php"> kullanıcıyı habersizce çıkarabilirdi.
 * (nginx de POST dışındaki metotları reddeder; burada ikinci kez kontrol edilir.)
 */
require_once '/etc/securecore/auth.php';
require_once '/etc/securecore/lib/audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

sc_session();

$token = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';
$csrf  = $_SESSION['csrf'] ?? '';

if ($csrf === '' || !hash_equals($csrf, $token)) {
    // Geçersiz token: oturuma dokunma (saldırgan kullanıcıyı çıkaramasın), login'e gönder.
    http_response_code(400);
    header('Location: /login.php', true, 303);
    exit;
}

$userId   = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
$username = (string) ($_SESSION['username'] ?? '');

if ($userId !== null) {
    try {
        sc_audit(sc_db(), 'LOGOUT', $userId, 'User logged out');
    } catch (Throwable $e) {
        // Kayıt yazılamasa bile çıkış engellenmez.
        error_log('SecureCore logout audit error: ' . $e->getMessage());
    }
}

// Oturum verisini sil, sunucu tarafında yok et, tarayıcıdaki çerezi de geçersiz kıl.
$_SESSION = [];
$params = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires'  => time() - 3600,
    'path'     => $params['path'],
    'secure'   => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_destroy();

header('Location: /login.php', true, 303);
exit;
