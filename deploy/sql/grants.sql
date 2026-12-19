-- SecureCore: web uygulamasının veritabanı kullanıcısı (en az yetki ilkesi)
--
-- www-data, şifre yerine unix_socket ile doğrulanır: sadece işletim sisteminde
-- www-data olarak çalışan süreç (php-fpm) bu kullanıcıyla bağlanabilir.
-- Böylece kodda/repoda saklanacak bir DB şifresi yoktur.
--
-- Yetkiler tablo/kolon bazında verilir; uygulama ihtiyaç duymadığı hiçbir
-- işlemi yapamaz (örn. audit_logs'u silemez/değiştiremez, şifre hash'ini
-- güncelleyemez). Yeni bir özellik yeni yetki gerektirirse, ilgili migration
-- dosyasında ayrıca GRANT edilir.
--
-- İdempotenttir: tekrar çalıştırmak güvenlidir.

CREATE USER IF NOT EXISTS `www-data`@`localhost` IDENTIFIED VIA unix_socket;

GRANT SELECT                    ON `securecore_db`.`roles`       TO `www-data`@`localhost`;
GRANT SELECT                    ON `securecore_db`.`departments` TO `www-data`@`localhost`;
GRANT SELECT, UPDATE (`last_login`)
                                ON `securecore_db`.`users`       TO `www-data`@`localhost`;
-- Denetim kaydı: sadece ekleme (append-only). Silme/güncelleme yok.
GRANT INSERT                    ON `securecore_db`.`audit_logs`  TO `www-data`@`localhost`;

-- Not: Bu dosya sadece başlangıç şemasındaki tabloları kapsar. Migration ile gelen
-- tabloların yetkileri, o migration dosyasının içinde verilir (tablo oluşmadan
-- GRANT verilemeyeceği için). Örn. login_throttle → 001_login_hardening.sql
