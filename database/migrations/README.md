# Veritabanı migration'ları

`database/schema.sql` ve `seed.sql`, projenin **başlangıç** halidir (sadece boş veritabanına
`deploy/provision.sh` tarafından yüklenir). Bundan sonraki her şema değişikliği burada
numaralı bir dosya olarak eklenir:

```
001_login_hardening.sql
002_department_linux_groups.sql
...
```

Kurallar:
- Dosya adı `NNN_açıklama.sql`; numaralar artan sırada, bir kez uygulanan dosya **değiştirilmez**
  (düzeltme gerekirse yeni bir migration yazılır).
- Mümkünse idempotent yazın (`CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`).
- Uygulamanın (`www-data`) yeni bir yetkiye ihtiyacı varsa, `GRANT` aynı migration dosyasına
  yazılır (`deploy/sql/grants.sql` sadece başlangıç şemasının tablolarını kapsar).
- Gizli veri (şifre hash'i vb.) migration'a **yazılmaz**.

Uygulama: `sudo deploy/migrate.sh --status`, ardından `sudo deploy/migrate.sh`.
Her çalıştırmadan önce `/var/backups/securecore/db/` altına otomatik yedek alınır.
