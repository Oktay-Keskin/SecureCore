-- 001: Login sertleştirme
--
-- 1) audit_logs: başarısız girişlerde "kim denedi, nereden" bilgisi.
--    Ayrı kolonlar (details metni yerine) → Logs sayfasında filtrelenebilir/indekslenebilir.
-- 2) login_throttle: kullanıcı adı bazlı kademeli gecikme (brute-force koruması).
--    Tam kilit yerine gecikme: saldırgan admin'i bilerek kilitleyemez (DoS önlemi).

ALTER TABLE audit_logs
    ADD COLUMN IF NOT EXISTS ip_address         VARCHAR(45)  NULL AFTER details,
    ADD COLUMN IF NOT EXISTS username_attempted VARCHAR(100) NULL AFTER ip_address;

CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs (created_at);
CREATE INDEX IF NOT EXISTS idx_audit_action  ON audit_logs (action, created_at);

CREATE TABLE IF NOT EXISTS login_throttle (
    scope           VARCHAR(16)  NOT NULL,          -- 'admin' | 'portal'
    username        VARCHAR(100) NOT NULL,          -- var olmayan kullanıcı adları da sayılır
    fail_count      INT UNSIGNED NOT NULL DEFAULT 0,
    last_fail_at    DATETIME     NOT NULL,
    next_allowed_at DATETIME     NULL,
    PRIMARY KEY (scope, username),
    KEY idx_throttle_last_fail (last_fail_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Uygulamanın yeni tabloya ihtiyacı olan yetkiler (audit_logs hâlâ sadece INSERT).
GRANT SELECT, INSERT, UPDATE, DELETE ON `securecore_db`.`login_throttle` TO `www-data`@`localhost`;
