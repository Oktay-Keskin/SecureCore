<?php
/*
 * SecureCore panel: "Destek Talepleri" (/tickets/) sayfa iskeleti. Sadece include edilir.
 * Kaçış (h), durum etiketleri, uyarı kutusu ve CSRF kontrolü portalla ORTAK (portal/layout.php):
 * tek kaçış noktası, kopya kod yok. JavaScript yok; CSP inline script'e izin vermez.
 */
require_once '/etc/securecore/portal/layout.php';

const SC_PRIORITY_LABELS = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High'];

function sc_staff_can_write(): bool {
    return in_array($_SESSION['role'] ?? '', SC_TICKET_WRITE_ROLES, true);
}

function sc_staff_header(string $title): void {
    $user = h($_SESSION['username'] ?? '');
    $role = h($_SESSION['role'] ?? '');
    $csrf = h($_SESSION['csrf'] ?? '');
    $t    = h($title);
    // Dashboard linki sadece admin'e (operator/viewer için 403 olurdu)
    $dash = ($_SESSION['role'] ?? '') === 'admin' ? '<a href="/">Dashboard</a>' : '';
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$t} | SecureCore Support Tickets</title>
<link rel="stylesheet" href="/css/portal.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="/tickets/">SC <span>Support Tickets</span></a>
    <div class="who">
        {$dash}
        <span>{$user} ({$role})</span>
        <form method="POST" action="/logout.php">
            <input type="hidden" name="csrf" value="{$csrf}">
            <button type="submit" class="link">Sign out</button>
        </form>
    </div>
</header>
<main class="page">

HTML;
}

/** Hata durumunda tüm sayfayı kesen düz yanıt (DB hatası vb.). */
function sc_staff_unavailable(Throwable $e): never {
    error_log('SecureCore tickets error: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Service temporarily unavailable.';
    exit;
}
