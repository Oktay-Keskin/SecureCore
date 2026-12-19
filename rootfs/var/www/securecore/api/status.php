<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function readSystemFile($path) {
    $data = @file_get_contents($path);
    if ($data === false) {
        throw new RuntimeException('System data unavailable');
    }
    return trim($data);
}

function cpuSample() {
    $line = explode("\n", readSystemFile('/proc/stat'))[0];
    $values = preg_split('/\s+/', $line);
    $values = array_map('intval', array_slice($values, 1, 8));

    return [
        'total' => array_sum($values),
        'idle' => $values[3] + $values[4]
    ];
}

function networkSample() {
    $path = '/sys/class/net/enp0s3/statistics/';

    return [
        'rx' => (int) readSystemFile($path . 'rx_bytes'),
        'tx' => (int) readSystemFile($path . 'tx_bytes')
    ];
}

try {
function userManagement() {
    $accounts = [
        'ituser' => 'it',
        'hruser' => 'hr',
        'financeuser' => 'finance',
        'manager' => 'management'
    ];

    $users = [];

    foreach ($accounts as $username => $department) {
        $user = posix_getpwnam($username);
        $group = posix_getgrnam($department);

        $exists = $user !== false;

        $member = $exists && $group !== false
            ? ($user['gid'] === $group['gid']
                || in_array($username, $group['members'], true))
            : false;

        $users[] = [
            'username' => $username,
            'department' => $department,
            'exists' => $exists,
            'group_exists' => $group !== false,
            'group_member' => $member
        ];
    }

    return $users;
}
function securityStatus() {
    try {
        $raw = readSystemFile('/var/lib/securecore/security.json');
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $timestamp = new DateTimeImmutable($data['timestamp']);
        $age = time() - $timestamp->getTimestamp();

        if ($age > 90 || $age < 0) {
            return ['status' => 'stale'];
        }

        return [
            'status' => 'fresh',
            'firewall_active' => $data['firewall_active'],
            'ssh' => $data['ssh'],
            'listening_count' => count($data['listening_ports']),
            'failed_count' => count($data['failed_units']),
            'timestamp' => $data['timestamp']
        ];

    } catch (Throwable $e) {
        return ['status' => 'unavailable'];
    }
}
function serviceStatus() {
    $units = [
        'nginx' => 'nginx.service',
        'cockpit' => 'cockpit.socket',
        'ssh' => 'ssh.socket',
        'php' => 'php8.5-fpm.service',
        'ufw' => 'ufw.service'
    ];

    $result = [];

    foreach ($units as $name => $unit) {
        $lines = [];
        $exit = 0;

        exec(
            '/usr/bin/systemctl show --property=ActiveState,SubState '
            . escapeshellarg($unit) . ' 2>/dev/null',
            $lines,
            $exit
        );

        $state = [
            'active' => 'unknown',
            'substate' => 'unknown'
        ];

        if ($exit === 0) {
            foreach ($lines as $line) {
                if (str_starts_with($line, 'ActiveState=')) {
                    $state['active'] = substr($line, 12);
                }
                if (str_starts_with($line, 'SubState=')) {
                    $state['substate'] = substr($line, 9);
                }
            }
        }

        $result[$name] = $state;
    }

    return $result;
}
    $cpu1 = cpuSample();
    $net1 = networkSample();
    $start = hrtime(true);

    usleep(500000);

    $cpu2 = cpuSample();
    $net2 = networkSample();
    $elapsed = (hrtime(true) - $start) / 1e9;

    $total = $cpu2['total'] - $cpu1['total'];
    $idle = $cpu2['idle'] - $cpu1['idle'];

    $cpu = $total > 0
        ? round(100 * (1 - $idle / $total), 1)
        : 0;

    $mem = readSystemFile('/proc/meminfo');

    preg_match('/^MemTotal:\s+(\d+)/m', $mem, $mt);
    preg_match('/^MemAvailable:\s+(\d+)/m', $mem, $ma);

    $ramTotal = (int) $mt[1];
    $ramUsed = $ramTotal - (int) $ma[1];

    $diskTotal = disk_total_space('/');
    $diskFree = disk_free_space('/');

    if (!$diskTotal || $diskFree === false) {
        throw new RuntimeException('Disk data unavailable');
    }

    $diskUsed = $diskTotal - $diskFree;

    $uptime = (int) readSystemFile('/proc/uptime');

    echo json_encode([
        'hostname' => gethostname(),
        'services' => serviceStatus(),
        'security' => securityStatus(),
        'users' => userManagement(),
        'cpu' => $cpu,
        'ram' => round($ramUsed / $ramTotal * 100, 1),
        'ram_used_gb' => round($ramUsed / 1048576, 2),
        'ram_total_gb' => round($ramTotal / 1048576, 2),
        'disk' => round($diskUsed / $diskTotal * 100, 1),
        'disk_used_gb' => round($diskUsed / 1073741824, 2),
        'disk_total_gb' => round($diskTotal / 1073741824, 2),
        'network_rx_mbps' => round(max(0, $net2['rx'] - $net1['rx']) * 8 / $elapsed / 1000000, 3),
        'network_tx_mbps' => round(max(0, $net2['tx'] - $net1['tx']) * 8 / $elapsed / 1000000, 3),
        'uptime' => $uptime,
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['error' => 'System metrics unavailable']);
}
