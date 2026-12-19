<?php
/*
 * SecureCore: panel hesapları (MariaDB) ↔ Linux hesapları/grupları eşleştirmesi.
 *
 * Eskiden kullanıcı listesi koda sabit yazılmıştı. Artık:
 *   - departmanlar ve Linux grupları  → departments.linux_group
 *   - panel hesabı ↔ Linux hesabı     → users.linux_username (NULL = sadece web hesabı)
 * Linux tarafı /etc/passwd ve /etc/group'tan (herkesin okuyabildiği dosyalar) okunur;
 * şifre hash'leri (/etc/shadow) okunmaz, sorguda password_hash kolonu SEÇİLMEZ.
 */

/** @return list<array{id:int, name:string, linux_group:?string}> */
function sc_departments(PDO $pdo): array {
    $rows = $pdo->query("SELECT id, name, linux_group FROM departments ORDER BY name")->fetchAll();
    return array_map(static fn($r) => [
        'id' => (int) $r['id'], 'name' => $r['name'], 'linux_group' => $r['linux_group'],
    ], $rows);
}

/**
 * Normal (UID 1000-65533) Linux hesapları, /etc/passwd'den.
 * @return array<string, array{uid:int, gid:int, shell:string}>
 */
function sc_linux_accounts(): array {
    $accounts = [];
    foreach (@file('/etc/passwd', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $f = explode(':', $line);
        if (count($f) < 7) {
            continue;
        }
        $uid = (int) $f[2];
        if ($uid >= 1000 && $uid < 65534) {
            $accounts[$f[0]] = ['uid' => $uid, 'gid' => (int) $f[3], 'shell' => $f[6]];
        }
    }
    return $accounts;
}

/** Kullanıcı gruba birincil grup (gid) ya da ek üye olarak bağlı mı? */
function sc_in_group(string $user, array $group, ?array $account): bool {
    return ($account !== null && $account['gid'] === (int) $group['gid'])
        || in_array($user, $group['members'] ?? [], true);
}

function sc_identity(PDO $pdo, array $departments): array {
    $linux = sc_linux_accounts();

    $groups = [];                                  // linux_group → posix grup bilgisi|false
    foreach ($departments as $d) {
        if ($d['linux_group'] !== null) {
            $groups[$d['linux_group']] = posix_getgrnam($d['linux_group']);
        }
    }

    // --- Panel hesapları
    $rows = $pdo->query("
        SELECT users.id, users.username, roles.role_name, users.is_active, users.last_login,
               users.linux_username, departments.name AS department, departments.linux_group
        FROM users
        JOIN roles ON roles.id = users.role_id
        LEFT JOIN departments ON departments.id = users.department_id
        ORDER BY users.username
    ")->fetchAll();

    $panel = [];
    $linked = [];
    foreach ($rows as $r) {
        $issues = [];
        $lu = $r['linux_username'];
        if ($lu !== null) {
            $linked[$lu] = $r['username'];
            if (!isset($linux[$lu])) {
                $issues[] = 'linux_account_missing';
            } elseif ($r['linux_group'] !== null) {
                $g = $groups[$r['linux_group']] ?? false;
                if ($g === false) {
                    $issues[] = 'department_group_missing';
                } elseif (!sc_in_group($lu, $g, $linux[$lu])) {
                    $issues[] = 'not_in_department_group';
                }
            }
        }
        $panel[] = [
            'username'       => $r['username'],
            'role'           => $r['role_name'],
            'department'     => $r['department'],
            'active'         => (int) $r['is_active'] === 1,
            'last_login'     => $r['last_login'],
            'linux_username' => $lu,
            'issues'         => $issues,
        ];
    }

    // --- Departman gruplarındaki Linux hesapları
    $linuxMembers = [];
    $groupIssues = [];
    foreach ($departments as $d) {
        $gname = $d['linux_group'];
        if ($gname === null) {
            continue;
        }
        $g = $groups[$gname];
        if ($g === false) {
            $groupIssues[] = ['department' => $d['name'], 'group' => $gname, 'issue' => 'group_missing'];
            continue;
        }
        foreach ($linux as $user => $acc) {
            if (sc_in_group($user, $g, $acc)) {
                $linuxMembers[] = [
                    'username'     => $user,
                    'department'   => $d['name'],
                    'group'        => $gname,
                    'login_shell'  => !preg_match('#/(nologin|false)$#', $acc['shell']),
                    'panel_account'=> $linked[$user] ?? null,
                ];
            }
        }
    }

    $issueCount = count($groupIssues)
        + array_sum(array_map(static fn($u) => count($u['issues']), $panel));

    return [
        'panel_users'   => $panel,
        'linux_members' => $linuxMembers,
        'group_issues'  => $groupIssues,
        'summary' => [
            'panel_users'   => count($panel),
            'panel_active'  => count(array_filter($panel, static fn($u) => $u['active'])),
            'linux_members' => count($linuxMembers),
            'groups_ok'     => count(array_filter($groups)),
            'issues'        => $issueCount,
        ],
    ];
}
