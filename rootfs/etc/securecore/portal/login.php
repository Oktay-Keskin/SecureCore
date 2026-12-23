<?php
/*
 * SecureCore: çalışan portalı girişi (/portal/login.php).
 *
 * Panel girişiyle AYNI koruma (lib/login.php → sc_login): kullanıcı adı bazlı kademeli gecikme
 * (scope 'portal', panelden ayrı sayaç), sabit süreli doğrulama, CSRF, PORTAL_LOGIN_* kayıtları.
 * nginx'te ayrı bir limit_req bölgesi (securecore_portal_login) de vardır.
 * Sadece 'employee' rolü girebilir; admin hesabı burada "not_employee" ile reddedilir.
 * Kod web kökü dışındadır; nginx bu dosyayı SCRIPT_FILENAME ile çağırır.
 */
require_once '/etc/securecore/auth.php';
require_once '/etc/securecore/lib/login.php';

sc_session('portal');

const SC_PORTAL_GENERIC_ERROR = 'Invalid username or password.';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $token    = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';

    if (!hash_equals(sc_csrf(), $token)) {
        http_response_code(400);
        $error = 'Invalid session. Please try again.';
    } elseif ($username === '' || $password === '') {
        http_response_code(401);
        $error = SC_PORTAL_GENERIC_ERROR;
    } else {
        try {
            $result = sc_login(sc_db(), 'portal', $username, $password);

            if ($result['status'] === 'ok') {
                header('Location: /portal/', true, 303);
                exit;
            }
            if ($result['status'] === 'throttled') {
                http_response_code(429);
                header('Retry-After: ' . $result['wait']);
                $error = "Too many failed attempts. Try again in {$result['wait']} seconds.";
            } else {
                http_response_code(401);
                $error = SC_PORTAL_GENERIC_ERROR;
            }
        } catch (Throwable $e) {
            error_log('SecureCore portal login error: ' . $e->getMessage());
            http_response_code(503);
            $error = 'Authentication service unavailable.';
        }
    }
}

$csrf = htmlspecialchars(sc_csrf(), ENT_QUOTES, 'UTF-8');

// Sadece bayrak okunur; metin sunucuda sabittir (URL'den metin yansıtılmaz).
$notice = ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['expired'] ?? '') === '1')
    ? 'Your session has expired. Please sign in again.'
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>SecureCore | IT Help Desk</title>
<link rel="stylesheet" href="/css/auth.css">
</head>
<body>
<main class="login-card">
    <div class="logo">SC</div>
    <h1>IT Help Desk</h1>
    <div class="subtitle">SECURECORE EMPLOYEE PORTAL</div>
    <h2>Sign in</h2>
    <p class="subtitle">Use your employee account to open and follow support tickets</p>

    <?php if ($notice !== ''): ?>
        <div class="notice" role="status"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <form method="POST" action="/portal/login.php">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">

        <label for="username">Username</label>
        <input id="username" name="username" autocomplete="username" maxlength="100" required>

        <label for="password">Password</label>
        <input id="password" type="password" name="password"
               autocomplete="current-password" maxlength="72" required>

        <button type="submit">Sign In</button>
    </form>

    <footer>
        Encrypted Connection
        <p class="subtitle">SecureCore <?= sc_version() ?> | Employees Only</p>
    </footer>
</main>
</body>
</html>
