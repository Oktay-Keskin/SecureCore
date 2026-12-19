<?php
/*
 * SecureCore: systemd servis durumları.
 *
 * "systemctl show" salt-okunurdur ve root gerektirmez. Birim adları sabit bir
 * listeden gelir (kullanıcı girdisi yok) ve yine de escapeshellarg ile kaçışlanır.
 * Tüm birimler tek bir komutla sorgulanır.
 */

const SC_MONITORED_UNITS = [
    // anahtar     => [birim,                      açıklama]
    'nginx'        => ['nginx.service',             'Web server'],
    'php'          => ['php8.5-fpm.service',        'PHP FastCGI'],
    'mariadb'      => ['mariadb.service',           'Database'],
    'ssh'          => ['ssh.socket',                'Remote management'],
    'ufw'          => ['ufw.service',               'Firewall'],
    'cockpit'      => ['cockpit.socket',            'Management console'],
    'collector'    => ['securecore-security.timer', 'Security collector'],
    'scan'         => ['securecore-scan.path',      'On-demand scan trigger'],
];

/** @return array<string, array{unit:string, description:string, active:string, substate:string}> */
function sc_service_status(): array {
    $result = [];
    foreach (SC_MONITORED_UNITS as $key => [$unit, $desc]) {
        $result[$key] = ['unit' => $unit, 'description' => $desc,
                         'active' => 'unknown', 'substate' => 'unknown'];
    }

    $units = array_map(static fn($u) => escapeshellarg($u[0]), SC_MONITORED_UNITS);
    $lines = [];
    $exit = 0;
    exec('/usr/bin/systemctl show --property=Id,ActiveState,SubState -- '
        . implode(' ', $units) . ' 2>/dev/null', $lines, $exit);

    if ($exit !== 0) {
        return $result;
    }

    // Çıktı: her birim için "Id=.. / ActiveState=.. / SubState=.." blokları, boş satırla ayrılmış
    // (özelliklerin sırası garanti değil → Id ile eşleştirilir).
    $byUnit = [];
    $current = [];
    foreach (array_merge($lines, ['']) as $line) {
        if ($line === '') {
            if (isset($current['Id'])) {
                $byUnit[$current['Id']] = $current;
            }
            $current = [];
            continue;
        }
        [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
        $current[$k] = $v;
    }

    foreach (SC_MONITORED_UNITS as $key => [$unit]) {
        if (isset($byUnit[$unit])) {
            $result[$key]['active']   = $byUnit[$unit]['ActiveState'] ?? 'unknown';
            $result[$key]['substate'] = $byUnit[$unit]['SubState'] ?? 'unknown';
        }
    }

    return $result;
}
