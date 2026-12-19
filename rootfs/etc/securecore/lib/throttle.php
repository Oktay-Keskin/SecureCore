<?php
/*
 * SecureCore: kullanıcı adı bazlı kademeli gecikme (brute-force koruması).
 *
 * Neden tam kilit değil?  Tam kilit (örn. 5 hatada 15 dk kilit), saldırganın
 * admin hesabını bilerek kilitlemesine izin verir (hizmet engelleme). Kademeli
 * gecikmede tahmin hızı dakikada ~1'e düşer ama meşru kullanıcı en fazla
 * SC_THROTTLE_MAX_DELAY saniye bekler.
 *
 * Neden IP değil de kullanıcı adı?  Panel SSH tüneliyle kullanılır; nginx'in
 * gördüğü IP her zaman 127.0.0.1'dir. IP bazlı sınırlama (nginx limit_req)
 * genel hız sınırı olarak yine durur; bu katman onun üzerine eklenir.
 *
 * Gecikme sleep() ile UYGULANMAZ: PHP-FPM'in 5 worker'ı uyutulursa saldırgan
 * paneli kilitleyebilir. Bunun yerine "next_allowed_at" zamanına kadar gelen
 * denemeler şifreye bakılmadan 429 ile reddedilir.
 *
 * Var olmayan kullanıcı adları da aynı şekilde sayılır: yanıt farkından hangi
 * hesabın var olduğu anlaşılmasın.
 */

require_once __DIR__ . '/audit.php';

const SC_THROTTLE_FREE_ATTEMPTS = 3;    // ilk 3 hata gecikmesiz
const SC_THROTTLE_MAX_DELAY     = 60;   // saniye
const SC_THROTTLE_WINDOW_MIN    = 15;   // bu kadar dakika hata olmazsa sayaç sıfırlanır

function sc_throttle_key(string $username): string {
    return sc_clean_text(strtolower(trim($username)), 100);
}

/** 2^(n-3) saniye, en fazla 60: 4. hata → 2 sn, 5 → 4, 6 → 8 ... 9+ → 60 */
function sc_throttle_delay(int $failCount): int {
    if ($failCount <= SC_THROTTLE_FREE_ATTEMPTS) {
        return 0;
    }
    $exp = min($failCount - SC_THROTTLE_FREE_ATTEMPTS, 6);
    return min(SC_THROTTLE_MAX_DELAY, 2 ** $exp);
}

/** Bu kullanıcı adı için kaç saniye beklenmeli? 0 = deneme kabul edilir. */
function sc_throttle_wait(PDO $pdo, string $scope, string $username): int {
    $stmt = $pdo->prepare("
        SELECT TIMESTAMPDIFF(SECOND, NOW(), next_allowed_at)
        FROM login_throttle
        WHERE scope = ? AND username = ? AND next_allowed_at > NOW()
    ");
    $stmt->execute([$scope, sc_throttle_key($username)]);
    $wait = $stmt->fetchColumn();

    return $wait === false ? 0 : max(1, (int) $wait);
}

/**
 * Başarısız denemeyi kaydeder ve yeni gecikmeyi uygular.
 * İlk kez eşik aşıldığında LOGIN_THROTTLED denetim kaydı yazılır (her denemede değil,
 * log taşmasın diye).
 *
 * @return array{count:int, delay:int}
 */
function sc_throttle_fail(PDO $pdo, string $scope, string $username): array {
    $key = sc_throttle_key($username);

    // fail_count ifadesi, last_fail_at güncellenmeden ÖNCEKİ değeri kullanır (soldan sağa).
    $pdo->prepare("
        INSERT INTO login_throttle (scope, username, fail_count, last_fail_at)
        VALUES (?, ?, 1, NOW())
        ON DUPLICATE KEY UPDATE
            fail_count = IF(last_fail_at < NOW() - INTERVAL " . SC_THROTTLE_WINDOW_MIN . " MINUTE,
                            1, fail_count + 1),
            last_fail_at = NOW()
    ")->execute([$scope, $key]);

    $stmt = $pdo->prepare("SELECT fail_count FROM login_throttle WHERE scope = ? AND username = ?");
    $stmt->execute([$scope, $key]);
    $count = (int) $stmt->fetchColumn();
    $delay = sc_throttle_delay($count);

    $pdo->prepare("
        UPDATE login_throttle
        SET next_allowed_at = IF(? > 0, NOW() + INTERVAL ? SECOND, NULL)
        WHERE scope = ? AND username = ?
    ")->execute([$delay, $delay, $scope, $key]);

    if ($count === SC_THROTTLE_FREE_ATTEMPTS + 1) {
        sc_audit($pdo, $scope === 'portal' ? 'PORTAL_LOGIN_THROTTLED' : 'LOGIN_THROTTLED',
            null, "Progressive delay started after {$count} failed attempts", $username);
    }

    // Ara sıra eski kayıtları temizle (tablo sınırsız büyümesin)
    if (random_int(1, 100) === 1) {
        $pdo->exec("DELETE FROM login_throttle WHERE last_fail_at < NOW() - INTERVAL 1 DAY");
    }

    return ['count' => $count, 'delay' => $delay];
}

/** Başarılı girişte sayaç sıfırlanır. */
function sc_throttle_reset(PDO $pdo, string $scope, string $username): void {
    $pdo->prepare("DELETE FROM login_throttle WHERE scope = ? AND username = ?")
        ->execute([$scope, sc_throttle_key($username)]);
}
