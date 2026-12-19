<?php

require_once '/etc/securecore/auth.php';

function sc_require_admin(bool $api = false): void {
    sc_session();

    $now = time();

    $valid =
        !empty($_SESSION['user_id']) &&
        ($_SESSION['role'] ?? '') === 'admin' &&
        ($now - ($_SESSION['created_at'] ?? 0)) < 3600 &&
        ($now - ($_SESSION['last_activity'] ?? 0)) < 900;

    if (!$valid) {
        $_SESSION = [];
        session_destroy();

        if ($api) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Unauthorized']);
        } else {
            header('Location: /login.php', true, 302);
        }

        exit;
    }

    $_SESSION['last_activity'] = $now;
    session_write_close();
}
