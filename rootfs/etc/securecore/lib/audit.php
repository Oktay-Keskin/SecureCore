<?php
/*
 * SecureCore: denetim kaydı (audit log) yardımcıları.
 *
 * audit_logs tablosuna www-data sadece INSERT yapabilir (bkz. grants.sql):
 * panel ele geçirilse bile geçmiş kayıtlar silinemez/değiştirilemez.
 */

/** İstemci IP'si. Not: panel SSH tüneliyle kullanıldığı için pratikte hep 127.0.0.1'dir. */
function sc_client_ip(): string {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
}

/**
 * Kullanıcıdan gelen metni kayda uygun hale getirir:
 * geçersiz UTF-8 ve kontrol karakterleri (satır sonu dahil → log enjeksiyonu) atılır,
 * uzunluk sınırlanır.
 */
function sc_clean_text(string $text, int $max): string {
    $text = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
    if ($text === false) {
        return '';
    }
    $text = preg_replace('/[\x00-\x1F\x7F]/u', '', $text) ?? '';
    $cut = iconv_substr($text, 0, $max, 'UTF-8');
    return $cut === false ? '' : $cut;
}

function sc_audit(
    PDO $pdo,
    string $action,
    ?int $userId = null,
    ?string $details = null,
    ?string $usernameAttempted = null
): void {
    $pdo->prepare("
        INSERT INTO audit_logs (user_id, action, details, ip_address, username_attempted)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([
        $userId,
        $action,
        $details === null ? null : sc_clean_text($details, 1000),
        sc_client_ip() ?: null,
        $usernameAttempted === null ? null : sc_clean_text($usernameAttempted, 100),
    ]);
}
