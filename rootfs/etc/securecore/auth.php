<?php

function sc_db(): PDO {
    return new PDO(
        "mysql:host=localhost;dbname=securecore_db;charset=utf8mb4",
        "www-data",
        "",
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
}

/**
 * Oturumu başlatır. İki ayrı "realm" vardır:
 *   admin  → çerez SECURECORESESSID, path=/          (yönetim paneli)
 *   portal → çerez SECUREPORTALSESSID, path=/portal/ (çalışan portalı)
 * Portal çerezi panele hiç gönderilmez; panel çerezi /portal/'a gönderilse de portal onu okumaz
 * (farklı çerez adı). Oturum dosyaları aynı dizinde olduğu için ayrıca oturuma 'realm' yazılır ve
 * guard bunu doğrular: bir realm'in oturum kimliği diğerinin çerezine elle yazılsa bile reddedilir.
 */
function sc_session(string $realm = 'admin'): void {
    if (($_SERVER['HTTPS'] ?? '') !== 'on') {
        http_response_code(403);
        exit;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    $portal = $realm === 'portal';
    session_name($portal ? 'SECUREPORTALSESSID' : 'SECURECORESESSID');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $portal ? '/portal/' : '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    session_start();

    header('Cache-Control: no-store');
}

function sc_csrf(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}
