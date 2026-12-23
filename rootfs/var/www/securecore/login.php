<?php
require_once '/etc/securecore/auth.php';
require_once '/etc/securecore/lib/login.php';

sc_session();

$error = '';
const SC_LOGIN_SCOPE = 'admin';
const SC_GENERIC_ERROR = 'Invalid username or password.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $token = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';

    if (!hash_equals(sc_csrf(), $token)) {
        http_response_code(400);
        $error = 'Invalid session. Please try again.';
    } elseif ($username === '' || $password === '') {
        http_response_code(401);
        $error = SC_GENERIC_ERROR;
    } else {
        try {
            $pdo = sc_db();
            // Gecikme, sabit süreli doğrulama, denetim kaydı ve oturum: lib/login.php (portal ile ortak)
            $result = sc_login($pdo, SC_LOGIN_SCOPE, $username, $password);

            if ($result['status'] === 'ok') {
                // operator/viewer panelde sadece Destek Talepleri'ni görür (dashboard 403)
                header('Location: ' . ($_SESSION['role'] === 'admin' ? '/' : '/tickets/'), true, 303);
                exit;
            }
            if ($result['status'] === 'throttled') {
                http_response_code(429);
                header('Retry-After: ' . $result['wait']);
                $error = "Too many failed attempts. Try again in {$result['wait']} seconds.";
            } else {
                http_response_code(401);
                $error = SC_GENERIC_ERROR;
            }

        } catch (Throwable $e) {
            // Ayrıntı kullanıcıya değil, sunucu loguna (php-fpm) yazılır.
            error_log('SecureCore login error: ' . $e->getMessage());

            http_response_code(503);
            $error = 'Authentication service unavailable.';
        }
    }
}

$csrf = htmlspecialchars(sc_csrf(), ENT_QUOTES, 'UTF-8');

// Oturum süresi dolduğunda guard/panel buraya ?expired=1 ile yönlendirir.
// Sadece bayrak okunur; gösterilen metin sabittir (URL'den metin yansıtılmaz).
$notice = ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['expired'] ?? '') === '1')
    ? 'Oturumunuz sona erdi, lütfen tekrar giriş yapın.'
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>SecureCore | Login</title>

<link rel="stylesheet" href="/css/auth.css">
</head>

<body>
<main class="login-card">

    <div class="logo">SC</div>

    <h1>SecureCore</h1>

    <div class="subtitle">
        ENTERPRISE OPERATIONS CENTER
    </div>

    <h2>Welcome back</h2>

    <p class="subtitle">
        Sign in to your management console
    </p>

    <?php if ($notice !== ''): ?>
        <div class="notice" role="status">
            <?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="error">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="/login.php">

        <input type="hidden" name="csrf" value="<?= $csrf ?>">

        <label for="username">Username</label>
        <input id="username" name="username"
               autocomplete="username"
               maxlength="100" required>

        <label for="password">Password</label>
        <input id="password" type="password"
               name="password"
               autocomplete="current-password"
               maxlength="72" required>

        <button type="submit">Sign In</button>

    </form>

    <footer>
        Encrypted Connection
        <p class="subtitle">
            SecureCore <?= sc_version() ?> | Authorized Personnel Only
        </p>
    </footer>

</main>
</body>
</html>
