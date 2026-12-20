<?php
/*
 * SecureCore: ortak giriş doğrulaması (yönetim paneli + çalışan portalı).
 *
 * İki login sayfası AYNI fonksiyonu çağırır; böylece "portal da panel kadar korumalı" iddiası
 * kopyalanmış koda değil, tek bir koda dayanır:
 *   1) kullanıcı adı bazlı kademeli gecikme (süre dolmadan şifreye hiç bakılmaz, 429)
 *   2) sabit süreli doğrulama (kullanıcı yoksa da bir bcrypt işlemi; >72 bayt şifre reddedilir)
 *   3) ret nedeni sadece denetim kaydına; kullanıcıya her zaman aynı genel mesaj
 *   4) başarılı girişte session_regenerate_id (session fixation) + realm'li yeni oturum
 *
 * Denetim kayıtları scope'a göre ayrılır: admin → LOGIN_*, portal → PORTAL_LOGIN_*.
 */

require_once '/etc/securecore/lib/audit.php';
require_once '/etc/securecore/lib/throttle.php';
require_once '/etc/securecore/guard.php';          // SC_REALM_ROLES

/**
 * @param string $scope  'admin' | 'portal' (login_throttle.scope ve oturum realm'i)
 * Girebilecek roller guard.php'deki SC_REALM_ROLES[$scope] listesidir (guard ile aynı kaynak).
 * @return array{status:'ok'|'throttled'|'failed', wait:int}
 * Hata (DB vb.) durumunda exception fırlatır; çağıran 503 döner.
 */
function sc_login(PDO $pdo, string $scope, string $username, string $password): array {
    $roles  = SC_REALM_ROLES[$scope];
    $prefix = $scope === 'portal' ? 'PORTAL_' : '';

    $wait = sc_throttle_wait($pdo, $scope, $username);
    if ($wait > 0) {
        return ['status' => 'throttled', 'wait' => $wait];
    }

    $stmt = $pdo->prepare("
        SELECT users.id, users.username, users.password_hash, users.is_active, roles.role_name
        FROM users
        JOIN roles ON users.role_id = roles.id
        WHERE users.username = ?
        LIMIT 1
    ");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    $passwordOk = false;
    if (strlen($password) <= 72) {
        if ($user) {
            $passwordOk = password_verify($password, $user['password_hash']);
        } else {
            password_hash($password, PASSWORD_DEFAULT);
        }
    }

    // Şifre doğrulaması her durumda çalıştıktan SONRA hesap durumu kontrol edilir.
    $reason = match (true) {
        !$user                          => 'unknown_user',
        !$passwordOk                    => 'bad_password',
        (int) $user['is_active'] !== 1  => 'inactive_account',
        !in_array($user['role_name'], $roles, true)
                                        => 'not_' . implode('_or_', $roles),
        default                         => null,
    };

    if ($reason !== null) {
        sc_audit($pdo, $prefix . 'LOGIN_FAILED', null, "Authentication rejected: {$reason}", $username);
        sc_throttle_fail($pdo, $scope, $username);
        return ['status' => 'failed', 'wait' => 0];
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session error');
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
        sc_throttle_reset($pdo, $scope, $username);
        sc_audit($pdo, $prefix . 'LOGIN_SUCCESS', (int) $user['id'],
            $scope === 'portal' ? 'Employee portal login' : 'Admin panel login');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $_SESSION = [
        'user_id'       => (int) $user['id'],
        'username'      => $user['username'],
        'role'          => $user['role_name'],
        'realm'         => $scope,
        'created_at'    => time(),
        'last_activity' => time(),
    ];

    return ['status' => 'ok', 'wait' => 0];
}

/**
 * Çıkış (panel ve portal ortak). Sadece POST + CSRF token: GET ile çıkış olsaydı, başka bir
 * sitedeki <img src=".../logout.php"> kullanıcıyı habersizce çıkarabilirdi.
 * (nginx de POST dışındaki metotları reddeder; burada ikinci kez kontrol edilir.)
 */
function sc_logout(string $realm, string $loginPath): never {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }

    sc_session($realm);

    $token = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';
    $csrf  = $_SESSION['csrf'] ?? '';

    if ($csrf === '' || !hash_equals($csrf, $token)) {
        // Geçersiz token: oturuma dokunma (saldırgan kullanıcıyı çıkaramasın), 400 döndür.
        // Yönlendirme YOK: Location başlığı PHP'de durum kodunu 3xx'e çevirir ve 400 kaybolurdu
        // (önceki sürümde böyleydi: 303 dönüyordu). Meşru kullanıcının formunda token hep vardır.
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Invalid or missing CSRF token.';
        exit;
    }

    // Kayıt sadece bu realm'in geçerli oturumu için yazılır.
    $userId = ($_SESSION['realm'] ?? '') === $realm && isset($_SESSION['user_id'])
        ? (int) $_SESSION['user_id'] : null;

    if ($userId !== null) {
        try {
            sc_audit(sc_db(), $realm === 'portal' ? 'PORTAL_LOGOUT' : 'LOGOUT', $userId, 'User logged out');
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

    header('Location: ' . $loginPath, true, 303);
    exit;
}
