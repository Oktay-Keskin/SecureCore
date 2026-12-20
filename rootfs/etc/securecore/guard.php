<?php

require_once '/etc/securecore/auth.php';
require_once '/etc/securecore/lib/audit.php';

const SC_SESSION_MAX_AGE  = 3600;   // oturum en fazla 1 saat
const SC_SESSION_IDLE_MAX = 900;    // 15 dk hareketsizlikte biter

/**
 * Hangi rol hangi realm'de oturum açabilir. Panel (admin realm'i) 3C-1'den beri admin/operator/viewer
 * kabul eder; ama her uç ayrıca kendi rol listesini ister (dashboard/API sadece admin, /tickets/ üçü).
 * Girişte de aynı liste kullanılır (lib/login.php) → iki yerde ayrışamaz.
 */
const SC_REALM_ROLES = [
    'admin'  => ['admin', 'operator', 'viewer'],
    'portal' => ['employee'],
];

/**
 * Erişimi reddet. Sayfa isteğinde login'e yönlendirir; $expired=true ise (önceden geçerli bir
 * oturum vardı) login sayfası "oturumunuz sona erdi" mesajını gösterir. Mesaj metni sunucuda
 * sabittir — URL'den metin yansıtılmaz (XSS / sahte mesaj enjeksiyonu yok).
 */
function sc_deny(bool $api, int $code = 401, bool $expired = false,
                 string $loginPath = '/login.php'): never {
    if ($api) {
        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode(['error' => $code === 503 ? 'Service unavailable' : 'Unauthorized']);
    } elseif ($code === 503) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Service temporarily unavailable.';
    } else {
        header('Location: ' . $loginPath . ($expired ? '?expired=1' : ''), true, 302);
    }
    exit;
}

function sc_end_session(): void {
    $_SESSION = [];
    session_destroy();
}

/** Oturum geçerli ama rol bu uç için yetmiyor: 403. Oturum SİLİNMEZ (operator dashboard'a
 *  yanlışlıkla gidince dışarı atılmasın); deneme denetim kaydına yazılır. */
function sc_forbidden(bool $api): never {
    http_response_code(403);
    if ($api) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Forbidden']);
    } else {
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Forbidden: your role does not have access to this page.';
    }
    exit;
}

/**
 * Ortak oturum kontrolü (panel ve portal AYNI kodu kullanır).
 *   $realm    oturumun ait olduğu alan ('admin' | 'portal'), bkz. sc_session()
 *   $allowed  bu uca erişebilecek roller (realm'in rollerinin alt kümesi)
 * Realm/rol oturumla uyuşmazsa ya da süre dolduysa oturum yok edilir (401/302); oturum geçerli
 * ama rol bu uca yetmiyorsa 403 (oturum korunur).
 */
function sc_guard(string $realm, array $allowed, bool $api, string $loginPath): void {
    sc_session($realm);

    $now = time();

    $valid =
        !empty($_SESSION['user_id']) &&
        ($_SESSION['realm'] ?? '') === $realm &&
        in_array($_SESSION['role'] ?? '', SC_REALM_ROLES[$realm] ?? [], true) &&
        ($now - ($_SESSION['created_at'] ?? 0)) < SC_SESSION_MAX_AGE &&
        ($now - ($_SESSION['last_activity'] ?? 0)) < SC_SESSION_IDLE_MAX;

    if (!$valid) {
        $hadSession = !empty($_SESSION['user_id']);
        sc_end_session();
        sc_deny($api, 401, $hadSession, $loginPath);
    }

    // Oturumdaki bilgiye körü körüne güvenme: kullanıcı bu arada pasifleştirilmiş
    // ya da rolü değiştirilmiş olabilir. Her istekte veritabanından doğrula.
    try {
        $pdo = sc_db();
        $stmt = $pdo->prepare("
            SELECT users.is_active, roles.role_name,
                   UNIX_TIMESTAMP(users.password_changed_at) AS password_changed_ts
            FROM users
            JOIN roles ON users.role_id = roles.id
            WHERE users.id = ?
        ");
        $stmt->execute([$_SESSION['user_id']]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        // Veritabanına ulaşılamıyorsa erişim VERİLMEZ (fail closed), oturum da silinmez.
        error_log('SecureCore guard error: ' . $e->getMessage());
        session_write_close();
        sc_deny($api, 503, false, $loginPath);
    }

    // Şifre bu oturum açıldıktan SONRA değiştiyse (örn. ele geçirilme şüphesiyle sıfırlandıysa)
    // eski oturum geçersizdir.
    $passwordChangedAfterLogin = $row && $row['password_changed_ts'] !== null
        && (int) $row['password_changed_ts'] >= (int) $_SESSION['created_at'];

    $revokeReason = match (true) {
        !$row                              => 'account removed',
        (int) $row['is_active'] !== 1      => 'account inactive',
        $row['role_name'] !== $_SESSION['role'] => "role is no longer {$_SESSION['role']}",
        $passwordChangedAfterLogin         => 'password changed after login',
        default                            => null,
    };

    if ($revokeReason !== null) {
        try {
            sc_audit($pdo, $realm === 'portal' ? 'PORTAL_SESSION_REVOKED' : 'SESSION_REVOKED',
                $row ? (int) $_SESSION['user_id'] : null,
                "Session rejected: {$revokeReason}",
                (string) ($_SESSION['username'] ?? ''));
        } catch (Throwable $e) {
            error_log('SecureCore audit error: ' . $e->getMessage());
        }
        sc_end_session();
        sc_deny($api, 401, true, $loginPath);
    }

    $_SESSION['last_activity'] = $now;
    sc_csrf();               // sayfadaki formlar (örn. çıkış) için token oturumda hazır olsun
    session_write_close();

    if (!in_array($_SESSION['role'], $allowed, true)) {
        try {
            sc_audit($pdo, 'ACCESS_DENIED_ROLE', (int) $_SESSION['user_id'],
                "Role {$_SESSION['role']} denied: " . ($_SERVER['REQUEST_METHOD'] ?? '') . ' '
                . parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
        } catch (Throwable $e) {
            error_log('SecureCore audit error: ' . $e->getMessage());
        }
        sc_forbidden($api);
    }
}

/** Yönetim paneli (dashboard, API'ler, tarama): sadece admin rolü, sadece admin realm'i. */
function sc_require_admin(bool $api = false): void {
    sc_guard('admin', ['admin'], $api, '/login.php');
}

/** Panelin belirli rollere açık uçları (örn. /tickets/: görüntüleme 3 rol, yazma admin+operator). */
function sc_require_panel(array $roles, bool $api = false): void {
    sc_guard('admin', $roles, $api, '/login.php');
}

/** Çalışan portalı: sadece employee rolü, sadece portal realm'i (admin oturumu burada geçersiz). */
function sc_require_employee(bool $api = false): void {
    sc_guard('portal', ['employee'], $api, '/portal/login.php');
}
