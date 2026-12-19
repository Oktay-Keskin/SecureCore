<?php
require_once '/etc/securecore/auth.php';
require_once '/etc/securecore/lib/audit.php';
require_once '/etc/securecore/lib/throttle.php';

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

            // 1) Kademeli gecikme: süre dolmadan şifreye hiç bakılmaz.
            $wait = sc_throttle_wait($pdo, SC_LOGIN_SCOPE, $username);

            if ($wait > 0) {
                http_response_code(429);
                header('Retry-After: ' . $wait);
                $error = "Too many failed attempts. Try again in {$wait} seconds.";
            } else {
                $stmt = $pdo->prepare("
                    SELECT users.id, users.username,
                    users.password_hash, users.is_active,
                    roles.role_name
                    FROM users
                    JOIN roles ON users.role_id = roles.id
                    WHERE users.username = ?
                    LIMIT 1
                ");

                $stmt->execute([$username]);
                $user = $stmt->fetch();

                // 2) Sabit süre: kullanıcı yoksa da bir bcrypt işlemi yapılır, böylece
                //    yanıt süresinden "bu kullanıcı adı var mı" anlaşılamaz.
                //    (bcrypt 72 bayttan sonrasını yok sayar; daha uzun şifre reddedilir.)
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
                    !$user                              => 'unknown_user',
                    !$passwordOk                        => 'bad_password',
                    (int) $user['is_active'] !== 1      => 'inactive_account',
                    $user['role_name'] !== 'admin'      => 'not_admin',
                    default                             => null,
                };

                if ($reason === null) {
                    if (!session_regenerate_id(true)) {
                        throw new RuntimeException('Session error');
                    }

                    $pdo->beginTransaction();

                    $pdo->prepare("
                        UPDATE users SET last_login = NOW()
                        WHERE id = ?
                    ")->execute([$user['id']]);

                    sc_throttle_reset($pdo, SC_LOGIN_SCOPE, $username);
                    sc_audit($pdo, 'LOGIN_SUCCESS', (int) $user['id'], 'Admin panel login');

                    $pdo->commit();

                    $_SESSION = [
                        'user_id' => (int) $user['id'],
                        'username' => $user['username'],
                        'role' => $user['role_name'],
                        'created_at' => time(),
                        'last_activity' => time()
                    ];

                    header('Location: /', true, 303);
                    exit;
                }

                // 3) Başarısız: kim, nereden, neden (neden sadece admin'in gördüğü kayıtta;
                //    kullanıcıya her zaman aynı genel mesaj gösterilir).
                sc_audit($pdo, 'LOGIN_FAILED', null, "Authentication rejected: {$reason}", $username);
                sc_throttle_fail($pdo, SC_LOGIN_SCOPE, $username);

                http_response_code(401);
                $error = SC_GENERIC_ERROR;
            }

        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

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
            SecureCore V3.0 | Authorized Personnel Only
        </p>
    </footer>

</main>
</body>
</html>
