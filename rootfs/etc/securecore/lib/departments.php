<?php
/*
 * SecureCore: /srv/securecore departman klasörlerinin uyumluluk kontrolü.
 *
 * Beklenen: /srv/securecore           root:root 0755
 *           /srv/securecore/<grup>    root:<grup> 2770
 *   2 (setgid): içeride oluşturulan dosyalar departman grubuna ait olur
 *   770: sadece root ve grup üyeleri; diğer kullanıcılar (www-data dahil) içeriği göremez.
 * www-data sadece stat() yapar (üst dizin 0755); klasör İÇERİĞİNİ okuyamaz ve okumaz.
 */

const SC_SRV_ROOT = '/srv/securecore';
const SC_DEPT_DIR_MODE = 02770;

/** Sekizlik izin, setgid dahil: 2770 */
function sc_mode_str(int $mode): string {
    return sprintf('%04o', $mode & 07777);
}

function sc_dir_check(string $path, string $wantOwner, string $wantGroup, int $wantMode): array {
    clearstatcache(true, $path);
    if (!is_dir($path)) {
        return ['path' => $path, 'exists' => false, 'issues' => ['missing']];
    }

    $st = stat($path);
    $owner = posix_getpwuid($st['uid'])['name'] ?? (string) $st['uid'];
    $group = posix_getgrgid($st['gid'])['name'] ?? (string) $st['gid'];
    $mode  = $st['mode'] & 07777;

    $issues = [];
    if ($owner !== $wantOwner)                          $issues[] = 'wrong_owner';
    if ($group !== $wantGroup)                          $issues[] = 'wrong_group';
    if (($wantMode & 02000) && !($mode & 02000))        $issues[] = 'setgid_missing';
    if (($mode & 0777) !== ($wantMode & 0777))          $issues[] = 'wrong_mode';
    // "diğerleri" izni beklenmiyorken açıksa ayrıca işaretle: herkes erişebiliyor demektir
    if (($mode & 0007) && !($wantMode & 0007))          $issues[] = 'world_accessible';

    return [
        'path'     => $path,
        'exists'   => true,
        'owner'    => $owner,
        'group'    => $group,
        'mode'     => sc_mode_str($mode),
        'expected' => "$wantOwner:$wantGroup " . sc_mode_str($wantMode),
        'setgid'   => (bool) ($mode & 02000),
        'issues'   => $issues,
    ];
}

/** @param list<array{name:string, linux_group:?string}> $departments */
function sc_department_folders(array $departments): array {
    $root = sc_dir_check(SC_SRV_ROOT, 'root', 'root', 0755);

    $folders = [];
    foreach ($departments as $d) {
        if ($d['linux_group'] === null) {
            continue;
        }
        $check = sc_dir_check(SC_SRV_ROOT . '/' . $d['linux_group'], 'root', $d['linux_group'], SC_DEPT_DIR_MODE);
        $folders[] = ['department' => $d['name']] + $check;
    }

    return [
        'root'      => $root,
        'folders'   => $folders,
        'compliant' => count(array_filter($folders, static fn($f) => !$f['issues'])),
        'total'     => count($folders),
        'issues'    => count($root['issues'])
                       + array_sum(array_map(static fn($f) => count($f['issues']), $folders)),
    ];
}
