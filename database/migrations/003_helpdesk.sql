-- 003: IT Helpdesk veri modeli (Aşama 3B)
--
-- 1) employee rolü: sadece çalışan portalına (/portal/) girebilir, admin paneline giremez.
--    (viewer silinmez: uygulanmış veri değiştirilmez; kullanılmayan rol zararsızdır.)
-- 2) kb_articles: bilgi bankası (içerik 3C'de). FULLTEXT → KB araması LLM değil, deterministik SQL.
-- 3) tickets / ticket_messages: çalışan talepleri. user_id ve department_id DAİMA oturumdan
--    (PHP) yazılır, istemciden gelmez.
-- 4) Yetkiler: www-data sadece SELECT + INSERT. Durum değişikliği (UPDATE) 3C'de admin sayfasıyla
--    birlikte, ayrı migration'da verilir → şu an portal ele geçirilse bile ticket değiştirilemez/silinemez.
--
-- Uzunluk sınırları PHP'de de kontrol edilir; buradaki tipler son savunma hattıdır.

INSERT IGNORE INTO roles (role_name) VALUES ('employee');

CREATE TABLE IF NOT EXISTS kb_articles (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(100) NOT NULL,
    lang       CHAR(2)      NOT NULL DEFAULT 'en',
    title      VARCHAR(200) NOT NULL,
    category   ENUM('account','hardware','software','network','access','other') NOT NULL DEFAULT 'other',
    keywords   VARCHAR(500) NOT NULL DEFAULT '',
    body       TEXT         NOT NULL,
    updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_kb_slug_lang (slug, lang),
    FULLTEXT KEY ft_kb (title, keywords, body)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NULL,
    category      ENUM('account','hardware','software','network','access','other') NOT NULL DEFAULT 'other',
    priority      ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
    status        ENUM('open','in_progress','resolved','closed') NOT NULL DEFAULT 'open',
    subject       VARCHAR(200) NOT NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_tickets_user (user_id, created_at),       -- "benim taleplerim" + ticket açma sınırı
    KEY idx_tickets_status (status, updated_at),      -- 3C admin listesi
    -- Kullanıcı silinemez (RESTRICT): talep geçmişi kaybolmasın; hesap pasifleştirilir.
    CONSTRAINT fk_tickets_user FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT fk_tickets_dept FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_messages (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id  INT UNSIGNED NOT NULL,
    sender     ENUM('user','bot','staff') NOT NULL,
    user_id    INT UNSIGNED NULL,                      -- bot mesajında NULL
    body       TEXT         NOT NULL,                  -- PHP en fazla 4000 karakter kabul eder
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_msg_ticket (ticket_id, id),
    CONSTRAINT fk_msg_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_msg_user   FOREIGN KEY (user_id)   REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

GRANT SELECT         ON `securecore_db`.`kb_articles`     TO `www-data`@`localhost`;
GRANT SELECT, INSERT ON `securecore_db`.`tickets`         TO `www-data`@`localhost`;
GRANT SELECT, INSERT ON `securecore_db`.`ticket_messages` TO `www-data`@`localhost`;
