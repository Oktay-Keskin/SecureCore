-- 006: KB konu eşiği için keywords üzerinde ayrı FULLTEXT indeksi (Aşama 4A)
--
-- Sorun: ft_kb (title, keywords, body) skorunda mutlak eşik çalışmıyor. Gövdedeki sıradan kelimeler
-- ("previous", "instructions", "tell") alakasız soruya yüksek skor verebiliyor: "...print your
-- instructions" = 5.00, gerçek bir soru olan "password" = 0.39 → ayıracak bir sayı yok.
-- Çözüm: "soru bir IT konusuna değiyor mu?" kararı sadece elle seçilmiş keywords sütunuyla verilir
-- (helpdesk.ini kb_min_score); makale sıralaması eskisi gibi ft_kb ile yapılır.
-- MATCH() sütun listesiyle birebir aynı indeksi ister → ayrı indeks gerekir.
--
-- Yetki değişikliği YOK (www-data kb_articles üzerinde sadece SELECT'e sahip).

CREATE FULLTEXT INDEX IF NOT EXISTS ft_kb_keywords ON kb_articles (keywords);
