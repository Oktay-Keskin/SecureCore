<?php
require_once '/etc/securecore/auth.php';

sc_session();

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $token = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';

    if (!hash_equals(sc_csrf(), $token)) {
        http_response_code(400);
        $error = 'Invalid session. Please try again.';
    } else {
        try {
            $pdo = sc_db();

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

            if (
                $user &&
                (int) $user['is_active'] === 1 &&
                $user['role_name'] === 'admin' &&
                strlen($password) <= 72 &&
                password_verify($password, $user['password_hash'])
            ) {
                if (!session_regenerate_id(true)) {
                    throw new RuntimeException('Session error');
                }

                $pdo->beginTransaction();

                $pdo->prepare("
                    UPDATE users SET last_login = NOW()
                    WHERE id = ?
                ")->execute([$user['id']]);

                $pdo->prepare("
                    INSERT INTO audit_logs
                    (user_id, action, details)
                    VALUES (?, 'LOGIN_SUCCESS', 'Portal login')
                ")->execute([$user['id']]);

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

            $pdo->exec("
                INSERT INTO audit_logs (action, details)
                VALUES ('LOGIN_FAILED', 'Authentication rejected')
            ");

            $error = 'Invalid username or password.';

        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            http_response_code(503);
            $error = 'Authentication service unavailable.';
        }
    }
}

$csrf = htmlspecialchars(sc_csrf(), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>SecureCore | Login</title>

<style>
* { box-sizing: border-box; }

body {
    margin: 0;
    min-height: 100vh;
    display: grid;
    place-items: center;
    font-family: Arial, sans-serif;
    color: #f1f5ff;
    background:
        radial-gradient(circle at 15% 20%, #123653, transparent 40%),
        radial-gradient(circle at 85% 80%, #321957, transparent 40%),
        #090e1b;
}

.login-card {
    width: min(440px, 92%);
    padding: 42px;
    border-radius: 26px;
    border: 1px solid #ffffff20;
    background: #131c30;
    box-shadow: 0 25px 100px #0008;
}

.logo {
    width: 70px;
    height: 70px;
    display: grid;
    place-items: center;
    margin: 0 auto;
    border-radius: 20px;
    background: linear-gradient(135deg, #00c6ff, #7638fa);
    box-shadow: 0 0 35px #38bdf844;
    font-size: 26px;
    font-weight: bold;
}

h1, h2, .subtitle, footer {
    text-align: center;
}

h1 { margin-bottom: 8px; }
h2 { margin-top: 35px; }

.subtitle {
    color: #94a3b8;
    font-size: 13px;
    line-height: 1.6;
}

label {
    display: block;
    margin: 20px 0 8px;
    color: #cbd5e1;
    font-size: 14px;
}

input {
    width: 100%;
    padding: 15px;
    color: white;
    background: #0b1425;
    border: 1px solid #334155;
    border-radius: 12px;
    outline: none;
    font-size: 15px;
}

input:focus {
    border-color: #38bdf8;
    box-shadow: 0 0 15px #38bdf833;
}

button {
    width: 100%;
    margin-top: 26px;
    padding: 16px;
    border: none;
    border-radius: 12px;
    color: white;
    background: linear-gradient(90deg, #06b6d4, #7c3aed);
    font-size: 16px;
    font-weight: bold;
    cursor: pointer;
}

button:hover {
    filter: brightness(1.15);
}

.error {
    padding: 13px;
    margin-top: 20px;
    background: #ef444418;
    border: 1px solid #ef444455;
    color: #fca5a5;
    border-radius: 10px;
    font-size: 13px;
}

footer {
    margin-top: 28px;
    padding-top: 20px;
    border-top: 1px solid #ffffff15;
    color: #34d399;
    font-size: 12px;
}
</style>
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
