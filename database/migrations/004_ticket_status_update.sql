-- 004: Admin "Destek Talepleri" (Aşama 3C-1) — ticket durumunu değiştirme yetkisi
--
-- www-data'ya tickets üzerinde SADECE status sütununda UPDATE verilir:
--   - subject, user_id, department_id, category, priority, created_at değiştirilemez
--     (talebi başkasına aktarma, metni sonradan değiştirme mümkün değil).
--   - updated_at için yetki GEREKMEZ: sütun "ON UPDATE CURRENT_TIMESTAMP"; status değişince
--     sunucu kendisi günceller. Elle zaman damgası yazma (geçmişi tahrif) yetkisi verilmez.
--   - DELETE yok: talepler silinemez.
-- Personel cevabı için yeni yetki gerekmez: ticket_messages'ta INSERT 003'te verildi.
-- Kim/ne zaman/hangi geçiş: audit_logs (TICKET_STATUS_CHANGED), www-data orada sadece INSERT'e sahip.

GRANT UPDATE (`status`) ON `securecore_db`.`tickets` TO `www-data`@`localhost`;
