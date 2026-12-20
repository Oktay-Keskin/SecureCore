<?php
/*
 * SecureCore: sistem metrikleri (CPU, RAM, disk, ağ, uptime).
 * Sadece /proc ve /sys okunur; komut çalıştırılmaz.
 */

const SC_DISK_PROBE = '/var/lib/securecore';   // kök (/) ile aynı dosya sisteminde

function sc_read_file(string $path): string {
    $data = @file_get_contents($path);
    if ($data === false) {
        throw new RuntimeException("System data unavailable: $path");
    }
    return trim($data);
}

/** @return array{total:int, idle:int} */
function sc_cpu_sample(): array {
    $line = strtok(sc_read_file('/proc/stat'), "\n");
    $values = array_map('intval', array_slice(preg_split('/\s+/', $line), 1, 8));

    return [
        'total' => array_sum($values),
        'idle'  => $values[3] + $values[4],      // idle + iowait
    ];
}

/** "0202000A" (little-endian hex, /proc/net/route) → "10.0.2.2" */
function sc_hex_to_ipv4(string $hex): string {
    $packed = pack('V', hexdec($hex));
    return inet_ntop($packed) ?: '';
}

/**
 * Varsayılan rotanın arayüzü ve ağ geçidi (/proc/net/route).
 * Sabit kodlanmış "enp0s3" yerine: VM başka bir sanallaştırıcıya/ağ kartına taşınsa da çalışır.
 * Varsayılan rota yoksa: loopback dışındaki ilk "up" arayüz.
 *
 * @return array{interface:?string, gateway:?string}
 */
function sc_default_route(): array {
    $lines = @file('/proc/net/route', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

    foreach (array_slice($lines, 1) as $line) {
        $f = preg_split('/\s+/', trim($line));
        // Iface Destination Gateway Flags ... ; Flags & 0x2 = RTF_GATEWAY
        if (count($f) >= 4 && $f[1] === '00000000' && (hexdec($f[3]) & 0x2)) {
            return ['interface' => $f[0], 'gateway' => sc_hex_to_ipv4($f[2])];
        }
    }

    foreach (glob('/sys/class/net/*') ?: [] as $dir) {
        $name = basename($dir);
        if ($name !== 'lo' && trim((string) @file_get_contents("$dir/operstate")) === 'up') {
            return ['interface' => $name, 'gateway' => null];
        }
    }

    return ['interface' => null, 'gateway' => null];
}

/**
 * Sunucunun birincil IP'si: UDP soketi "bağlanır" (UDP'de paket gönderilmez),
 * çekirdeğin seçtiği kaynak adres okunur.
 */
function sc_primary_ip(): ?string {
    if (!function_exists('socket_create')) {
        return null;
    }
    $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if ($sock === false) {
        return null;
    }
    $ip = null;
    if (@socket_connect($sock, '192.0.2.1', 9) && @socket_getsockname($sock, $addr)) {
        $ip = $addr;                               // 192.0.2.0/24 = TEST-NET, hiçbir yere gitmez
    }
    socket_close($sock);
    return $ip;
}

/** @return array{rx:int, tx:int}|null */
function sc_net_sample(?string $iface): ?array {
    if ($iface === null || !preg_match('/^[A-Za-z0-9._-]{1,15}$/', $iface)) {
        return null;
    }
    $base = "/sys/class/net/$iface/statistics/";
    return [
        'rx' => (int) sc_read_file($base . 'rx_bytes'),
        'tx' => (int) sc_read_file($base . 'tx_bytes'),
    ];
}

/** CPU ve ağ hızını iki örnek arasındaki farktan hesaplar (500 ms). */
function sc_system_metrics(): array {
    $route = sc_default_route();
    $iface = $route['interface'];

    $cpu1 = sc_cpu_sample();
    $net1 = sc_net_sample($iface);
    $start = hrtime(true);

    usleep(500000);

    $cpu2 = sc_cpu_sample();
    $net2 = sc_net_sample($iface);
    $elapsed = (hrtime(true) - $start) / 1e9;

    $total = $cpu2['total'] - $cpu1['total'];
    $idle  = $cpu2['idle'] - $cpu1['idle'];
    $cpu = $total > 0 ? round(100 * (1 - $idle / $total), 1) : 0.0;

    $mem = sc_read_file('/proc/meminfo');
    preg_match('/^MemTotal:\s+(\d+)/m', $mem, $mt);
    preg_match('/^MemAvailable:\s+(\d+)/m', $mem, $ma);
    $ramTotal = (int) ($mt[1] ?? 0);
    $ramUsed  = $ramTotal - (int) ($ma[1] ?? 0);

    // Kök dosya sistemi. open_basedir "/" yolunu yasakladığı için, kök dosya sistemindeki
    // izinli bir dizin sorgulanır (statvfs dosya sistemi başınadır; sonuç aynıdır).
    $diskTotal = disk_total_space(SC_DISK_PROBE);
    $diskFree  = disk_free_space(SC_DISK_PROBE);
    if (!$diskTotal || $diskFree === false || $ramTotal === 0) {
        throw new RuntimeException('Disk/memory data unavailable');
    }
    $diskUsed = $diskTotal - $diskFree;

    $rate = static fn(string $k): ?float => ($net1 && $net2)
        ? round(max(0, $net2[$k] - $net1[$k]) * 8 / $elapsed / 1e6, 3)
        : null;

    return [
        'hostname'        => gethostname(),
        'cpu'             => $cpu,
        'ram'             => round($ramUsed / $ramTotal * 100, 1),
        'ram_used_gb'     => round($ramUsed / 1048576, 2),
        'ram_total_gb'    => round($ramTotal / 1048576, 2),
        'disk'            => round($diskUsed / $diskTotal * 100, 1),
        'disk_used_gb'    => round($diskUsed / 1073741824, 2),
        'disk_total_gb'   => round($diskTotal / 1073741824, 2),
        'network' => [
            'interface' => $iface,
            'ip'        => sc_primary_ip(),
            'gateway'   => $route['gateway'],
            'rx_mbps'   => $rate('rx'),
            'tx_mbps'   => $rate('tx'),
        ],
        'uptime'          => (int) sc_read_file('/proc/uptime'),
    ];
}
