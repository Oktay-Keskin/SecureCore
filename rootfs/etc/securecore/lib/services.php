<?php
/*
 * SecureCore: izlenen systemd birimlerinin durumu.
 *
 * PHP artık komut ÇALIŞTIRMAZ (securecore FPM havuzunda exec/proc_open/... kapalı). Durumları
 * root olarak çalışan toplayıcı `systemctl show` ile okuyup security.json'a yazar; PHP okur.
 * Birim listesi /etc/securecore/monitored-units.conf'tadır — toplayıcı ile ORTAK tek kaynak.
 *
 * Bedeli: durumlar en fazla ~30 sn eski olabilir ("Run Security Scan" anında tazeler).
 * Toplayıcı verisi bayatsa/yoksa durum "unknown" gösterilir (eski veriyle "aktif" denmez).
 */
require_once '/etc/securecore/lib/security.php';

const SC_UNITS_FILE = '/etc/securecore/monitored-units.conf';

/** @return array<string, array{0:string, 1:string}>  anahtar => [birim, açıklama] */
function sc_monitored_units(): array {
    $units = [];
    foreach (@file(SC_UNITS_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $f = preg_split('/\s+/', $line, 3);
        if (count($f) >= 2 && preg_match('/^[a-z0-9_]{1,32}$/', $f[0])) {
            $units[$f[0]] = [$f[1], $f[2] ?? $f[1]];
        }
    }
    return $units;
}

/** @return array<string, array{unit:string, description:string, active:string, substate:string}> */
function sc_service_status(): array {
    $raw   = sc_collector_raw();
    $fresh = sc_security_snapshot()['status'] === 'fresh';
    $known = ($fresh && is_array($raw['services'] ?? null)) ? $raw['services'] : [];

    $result = [];
    foreach (sc_monitored_units() as $key => [$unit, $desc]) {
        $s = is_array($known[$unit] ?? null) ? $known[$unit] : [];
        $result[$key] = [
            'unit'        => $unit,
            'description' => $desc,
            'active'      => (string) ($s['active'] ?? 'unknown'),
            'substate'    => (string) ($s['substate'] ?? 'unknown'),
        ];
    }
    return $result;
}
