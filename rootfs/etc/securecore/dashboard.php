<?php
require_once '/etc/securecore/guard.php';

sc_require_admin();

header('Content-Type: text/html; charset=UTF-8');

// index.html statik bir şablondur; sadece sunucu tarafında bilinen değerler
// (çıkış formu için CSRF token'ı) HTML'e kaçışlanarak yerleştirilir.
$html = file_get_contents('/var/www/securecore/index.html');

if ($html === false) {
    http_response_code(503);
    exit('Dashboard unavailable.');
}

echo str_replace(
    '{{CSRF_TOKEN}}',
    htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8'),
    $html
);
