<?php
/*
 * SecureCore: güvenlik verisi ve kural tabanlı uyarılar.
 *
 * Root gerektiren veriyi (ufw status, sshd -T, ss) PHP toplamaz: root olarak çalışan
 * securecore-security-collect 30 sn'de bir /var/lib/securecore/security.json'a yazar,
 * PHP (www-data) sadece okur. Web süreci ele geçirilse bile root komut çalıştıramaz.
 */

const SC_SECURITY_JSON  = '/var/lib/securecore/security.json';
const SC_SECURITY_STALE = 90;     // saniye; toplayıcı 30 sn'de bir çalışır

/**
 * ss -H -lntu satırından dış arayüzde dinleyen portu çıkarır.
 * Örn. "tcp LISTEN 0 4096 0.0.0.0:22 0.0.0.0:*" → "tcp/22";  127.0.0.1 / ::1 / %lo → null
 */
function sc_external_listener(string $line): ?string {
    $f = preg_split('/\s+/', trim($line));
    if (count($f) < 5) {
        return null;
    }
    [$proto, , , , $local] = $f;
    $pos = strrpos($local, ':');
    if ($pos === false) {
        return null;
    }
    $addr = trim(substr($local, 0, $pos), '[]');
    $port = substr($local, $pos + 1);

    if (str_contains($addr, '%lo')                       // arayüzü lo'ya bağlı
        || str_starts_with($addr, '127.')                // IPv4 loopback
        || $addr === '::1' || $addr === '::ffff:127.0.0.1') {
        return null;
    }
    // DHCP istemcisi (udp/68) gibi istemci soketleri dinleyen servis sayılmaz
    if ($proto === 'udp' && $port === '68') {
        return null;
    }
    return "$proto/$port";
}

function sc_security_snapshot(): array {
    clearstatcache(true, SC_SECURITY_JSON);
    $raw = @file_get_contents(SC_SECURITY_JSON);
    if ($raw === false) {
        return ['status' => 'unavailable'];
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        $ts = new DateTimeImmutable((string) ($data['timestamp'] ?? ''));
    } catch (Throwable $e) {
        return ['status' => 'unavailable'];
    }

    $age = time() - $ts->getTimestamp();
    $external = array_values(array_unique(array_filter(array_map(
        'sc_external_listener', (array) ($data['listening_ports'] ?? [])
    ))));
    sort($external);

    return [
        'status'          => ($age > SC_SECURITY_STALE || $age < -30) ? 'stale' : 'fresh',
        'age_seconds'     => $age,
        'timestamp'       => $data['timestamp'],
        'firewall_active' => $data['firewall_active'] ?? null,
        'ssh'             => (array) ($data['ssh'] ?? []),
        'listening_count' => count((array) ($data['listening_ports'] ?? [])),
        'external_ports'  => $external,
        'failed_units'    => array_values((array) ($data['failed_units'] ?? [])),
        'failed_count'    => count((array) ($data['failed_units'] ?? [])),
    ];
}

/** Son 24 saatin kimlik doğrulama olayları (audit_logs; www-data'nın SELECT yetkisi 002 ile). */
function sc_login_stats(PDO $pdo): array {
    $rows = $pdo->query("
        SELECT action, COUNT(*) AS n
        FROM audit_logs
        WHERE created_at >= NOW() - INTERVAL 24 HOUR
          AND action IN ('LOGIN_FAILED', 'LOGIN_THROTTLED', 'SESSION_REVOKED', 'LOGIN_SUCCESS')
        GROUP BY action
    ")->fetchAll(PDO::FETCH_KEY_PAIR);

    return [
        'failed_24h'    => (int) ($rows['LOGIN_FAILED'] ?? 0),
        'throttled_24h' => (int) ($rows['LOGIN_THROTTLED'] ?? 0),
        'revoked_24h'   => (int) ($rows['SESSION_REVOKED'] ?? 0),
        'success_24h'   => (int) ($rows['LOGIN_SUCCESS'] ?? 0),
    ];
}

/**
 * Kural tabanlı uyarılar. Her uyarı: severity (critical|warning|info|ok), code, message.
 * Sabit HTML yerine canlı veriden üretilir; "her şey yolunda" da açıkça raporlanır.
 */
function sc_security_alerts(array $sec, array $logins, array $folders, array $identity): array {
    $a = [];
    $add = static function (string $sev, string $code, string $msg) use (&$a): void {
        $a[] = ['severity' => $sev, 'code' => $code, 'message' => $msg];
    };

    if ($sec['status'] !== 'fresh') {
        $add('warning', 'collector_' . $sec['status'],
            $sec['status'] === 'stale'
                ? 'Security collector data is stale (' . (int) $sec['age_seconds'] . 's old) — check securecore-security.timer'
                : 'Security collector data unavailable — check securecore-security.timer');
    } else {
        $ssh = $sec['ssh'];

        if ($sec['firewall_active'] === true)  $add('ok', 'firewall_active', 'UFW firewall active (default deny incoming)');
        else                                   $add('critical', 'firewall_inactive', 'UFW firewall is NOT active');

        match ($ssh['passwordauthentication'] ?? null) {
            'no'    => $add('ok', 'ssh_password_off', 'SSH password login disabled'),
            null    => $add('warning', 'ssh_password_unknown', 'SSH password setting unknown'),
            default => $add('critical', 'ssh_password_on', 'SSH password login is ENABLED'),
        };
        match ($ssh['permitrootlogin'] ?? null) {
            'no'                => $add('ok', 'ssh_root_off', 'Root SSH login disabled'),
            'prohibit-password',
            'without-password'  => $add('warning', 'ssh_root_key', 'Root SSH login allowed with keys'),
            null                => $add('warning', 'ssh_root_unknown', 'Root SSH login setting unknown'),
            default             => $add('critical', 'ssh_root_on', 'Root SSH login is ENABLED'),
        };
        if (($ssh['pubkeyauthentication'] ?? null) === 'yes') {
            $add('ok', 'ssh_pubkey_on', 'SSH public-key authentication active');
        }

        if ($sec['failed_count'] > 0) {
            $add('warning', 'failed_units', $sec['failed_count'] . ' failed systemd unit(s): '
                . implode(', ', array_map(static fn($l) => strtok(trim($l), ' '), $sec['failed_units'])));
        }

        // Dış arayüzde dinleyen portlar: 22 bilinçli (tek yönetim kanalı); diğerleri bilgi
        $extra = array_values(array_diff($sec['external_ports'], ['tcp/22']));
        if ($extra) {
            $add('info', 'external_ports', 'Listening on external interfaces: ' . implode(', ', $extra));
        } else {
            $add('ok', 'external_ports', 'Only SSH (tcp/22) listens on external interfaces');
        }
    }

    if ($logins['failed_24h'] >= 5)      $add('warning', 'failed_logins', $logins['failed_24h'] . ' failed panel logins in the last 24h');
    elseif ($logins['failed_24h'] > 0)   $add('info', 'failed_logins', $logins['failed_24h'] . ' failed panel login(s) in the last 24h');
    if ($logins['throttled_24h'] > 0)    $add('warning', 'login_throttled', $logins['throttled_24h'] . ' brute-force delay activation(s) in the last 24h');
    if ($logins['revoked_24h'] > 0)      $add('info', 'sessions_revoked', $logins['revoked_24h'] . ' session(s) revoked in the last 24h');

    if ($folders['issues'] > 0)          $add('warning', 'folder_permissions', $folders['issues'] . ' department folder permission issue(s)');
    else                                 $add('ok', 'folder_permissions', 'Department folders compliant (setgid, 2770)');

    if ($identity['summary']['issues'] > 0) {
        $add('warning', 'identity_issues', $identity['summary']['issues'] . ' account mapping issue(s)');
    }

    // Önce en ciddi olanlar
    $rank = ['critical' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3];
    usort($a, static fn($x, $y) => $rank[$x['severity']] <=> $rank[$y['severity']]);
    return $a;
}
