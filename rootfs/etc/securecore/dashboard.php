<?php
require_once '/etc/securecore/guard.php';

sc_require_admin();

header('Content-Type: text/html; charset=UTF-8');

// index.html statik bir şablondur; sadece sunucu tarafında bilinen değerler
// (çıkış formu için CSRF token'ı, oturumdaki kullanıcı adı) HTML'e KAÇIŞLANARAK yerleştirilir.
$html = file_get_contents('/var/www/securecore/index.html');

if ($html === false) {
    http_response_code(503);
    exit('Dashboard unavailable.');
}

$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

echo strtr($html, [
    '{{CSRF_TOKEN}}' => $e((string) ($_SESSION['csrf'] ?? '')),
    '{{VERSION}}'    => $e(sc_version()),
    '{{USERNAME}}'   => $e((string) ($_SESSION['username'] ?? '')),
]);
