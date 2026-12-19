-- 002: Kimlik eşleştirme ve izleme verisi
--
-- 1) departments.linux_group: panel departmanı ↔ Linux grubu eşlemesi.
--    Sabit kodlanmış kullanıcı listesi yerine panel bu eşlemeden çalışır.
-- 2) users.linux_username: panel hesabı ↔ Linux hesabı eşlemesi (NULL = sadece web hesabı).
-- 3) users.password_changed_at: bu zamandan önce açılmış oturumlar geçersizdir
--    (şifre sıfırlama, ele geçirilmiş oturumları da sonlandırır).
-- 4) audit_logs SELECT: Logs sayfası ve "son 24 saatte başarısız giriş" istatistiği için.
--    Hâlâ UPDATE/DELETE yok → kayıtlar değiştirilemez (append-only korunur).

ALTER TABLE departments
    ADD COLUMN IF NOT EXISTS linux_group VARCHAR(32) NULL AFTER name;

-- Mevcut departmanlar için eşleme (sadece boşsa doldurulur; elle değiştirilmişse dokunulmaz)
UPDATE departments SET linux_group = 'it'         WHERE name = 'IT'         AND linux_group IS NULL;
UPDATE departments SET linux_group = 'hr'         WHERE name = 'HR'         AND linux_group IS NULL;
UPDATE departments SET linux_group = 'finance'    WHERE name = 'Finance'    AND linux_group IS NULL;
UPDATE departments SET linux_group = 'management' WHERE name = 'Management' AND linux_group IS NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_departments_linux_group ON departments (linux_group);

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS linux_username      VARCHAR(32) NULL AFTER department_id,
    ADD COLUMN IF NOT EXISTS password_changed_at DATETIME    NULL AFTER last_login;

GRANT SELECT ON `securecore_db`.`audit_logs` TO `www-data`@`localhost`;
