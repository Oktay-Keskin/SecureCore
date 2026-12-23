<?php
/*
 * SecureCore portal: ortak sayfa iskeleti.
 *
 * Sayfalar sunucuda üretilir, JavaScript yok: kullanıcı verisi DOM'a hiç innerHTML ile girmez,
 * tek kaçış noktası h() (htmlspecialchars, ENT_QUOTES). CSP 'script-src self' + inline yok.
 * Bu dosya nginx'te bir yola bağlı değildir, sadece include edilir.
 */

function h(mixed $v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

const SC_STATUS_LABELS = [
    'open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'closed' => 'Closed',
];

function sc_portal_header(string $title): void {
    $user = h($_SESSION['username'] ?? '');
    $csrf = h($_SESSION['csrf'] ?? '');
    $t    = h($title);
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$t} | SecureCore Help Desk</title>
<link rel="stylesheet" href="/css/portal.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="/portal/">SC <span>IT Help Desk</span></a>
    <nav class="nav">
        <a href="/portal/">My tickets</a>
        <a href="/portal/assistant.php">IT assistant</a>
    </nav>
    <div class="who">
        <span>{$user}</span>
        <form method="POST" action="/portal/logout.php">
            <input type="hidden" name="csrf" value="{$csrf}">
            <button type="submit" class="link">Sign out</button>
        </form>
    </div>
</header>
<main class="page">

HTML;
}

function sc_portal_footer(): void {
    echo "</main>\n</body>\n</html>\n";
}

/** Hata/bilgi kutusu (metin her zaman kaçışlanır). */
function sc_portal_alert(string $text, string $kind = 'error'): void {
    if ($text !== '') {
        echo '<div class="alert ' . h($kind) . '" role="status">' . h($text) . "</div>\n";
    }
}

/** CSRF doğrulaması (POST formları). Başarısızsa 400 ve sayfa üretilmez. */
function sc_portal_check_csrf(): void {
    $token = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';
    $csrf  = $_SESSION['csrf'] ?? '';
    if ($csrf === '' || !hash_equals($csrf, $token)) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Invalid or missing CSRF token.';
        exit;
    }
}
