# SecureCore — Güvenlik tasarım kararları

Bu belge her güvenlik kararını **neden** aldığımızı ve hangi ödünleşimi (trade-off) kabul
ettiğimizi açıklar. (Aşama 4'te tehdit modeli ve mimari şemayla genişletilecek.)

## Erişim modeli
- Panel sadece `127.0.0.1:443`'te dinler; erişim SSH tüneliyle yapılır
  (`ssh -p 2222 -L 8443:127.0.0.1:443`). Panelin kendisi internete hiç açık değildir;
  ona ulaşmak için önce anahtar tabanlı SSH kimlik doğrulamasından geçmek gerekir.
- **Port 80 hiç dinlenmez.** HTTP'nin bu kurulumda bir işlevi yoktu (403 dönüyordu) ve Ubuntu'nun
  varsayılan sitesi `0.0.0.0:80`'de açıktı. Dinlenmeyen port, en küçük saldırı yüzeyidir.

## Kimlik doğrulama
### Kademeli gecikme (tam kilit yerine)
| Seçenek | Artı | Eksi |
|---|---|---|
| Tam kilit (örn. 5 hata → 15 dk) | Basit, tahmini tamamen durdurur | **Saldırgan admin'i bilerek kilitleyebilir (DoS)** |
| IP bazlı engelleme | Saldırganı hedefler | Tünel nedeniyle tüm istekler `127.0.0.1` → işe yaramaz |
| **Kademeli gecikme (seçilen)** | Tahmin hızı dakikada ~1'e düşer; meşru kullanıcı en fazla 60 sn bekler | Yavaş, uzun süreli tahmin tamamen durmaz → güçlü şifre şart |

Ayrıntılar: ilk 3 hata serbest, sonra `2^(n-3)` sn (en fazla 60), 15 dk sessizlikte sıfırlanır.
- Gecikme süresince gelen deneme **şifreye bakılmadan** reddedilir (429 + `Retry-After`).
- Gecikme `sleep()` ile uygulanmaz: PHP-FPM'de 5 worker var; uyutulurlarsa saldırgan tüm paneli
  kilitler. Bunun yerine veritabanında `next_allowed_at` tutulur.
- Var olmayan kullanıcı adları da sayılır, böylece yanıt farkından hesap varlığı anlaşılamaz.
- nginx `limit_req` (dakikada 6 POST) genel hız sınırı olarak ayrıca durur (derinlemesine savunma).
- **Bilinen sınırlama:** nginx `limit_req` IP'ye göre sayar; tünel nedeniyle bütün istemciler
  `127.0.0.1` olarak göründüğü için bu limit pratikte **herkes için ortak tek bir kovadır**. Biri
  limiti doldurursa, o dakika içinde diğer adminler de 429 alır. Tek admin'li bir lab için kabul
  edildi. Çok kullanıcılı bir kurulumda istemci IP'si korunmalı (örn. tünel yerine VPN veya
  `proxy_protocol`) ya da limit anahtarı değiştirilmelidir. Kullanıcı adı bazlı gecikme bu
  sorundan etkilenmez.
- Aynı mekanizma Aşama 3'teki çalışan portalında da kullanılacak (`scope = 'portal'`).

### Kullanıcı adı tespitine karşı
- Kullanıcı yoksa da bir bcrypt işlemi yapılır; yanıt süresi aynı kalır (ölçüm: ~345 ms vs ~338 ms).
- Hata mesajı her durumda aynıdır; ret nedeni (`unknown_user`, `bad_password`, `inactive_account`,
  `not_admin`) sadece admin'in gördüğü denetim kaydına yazılır.
- Ödünleşim: denenen kullanıcı adları kaydedilir; kullanıcı yanlışlıkla şifresini kullanıcı adı
  alanına yazarsa bu kayda düşer. Denetim kayıtlarını sadece adminler görebildiği için kabul edildi.

### Oturum
- Çerez: `Secure`, `HttpOnly`, `SameSite=Strict`; giriş sonrası `session_regenerate_id`
  (session fixation'a karşı); 15 dk hareketsizlik / 1 saat mutlak süre.
- **Her istekte veritabanından yeniden doğrulama:** pasifleştirilen ya da rolü değişen kullanıcı
  hemen dışarı atılır (`SESSION_REVOKED`), oturum süresinin dolması beklenmez.
- **Fail closed:** veritabanına ulaşılamazsa erişim verilmez (503).
- Çıkış sadece POST + CSRF token ile yapılır; GET ile çıkış, başka sitedeki bir `<img>` etiketiyle
  kullanıcıyı habersizce çıkarabilirdi.

## Veritabanı
- `www-data` şifresiz, **unix_socket** ile doğrulanır: kodda/repoda DB şifresi yoktur; sadece
  işletim sisteminde `www-data` olarak çalışan süreç bağlanabilir.
- Yetkiler tablo/kolon bazında verilir (`deploy/sql/grants.sql`). `audit_logs` için sadece
  `INSERT` vardır: panel ele geçirilse bile geçmiş kayıtlar silinemez/değiştirilemez.
- Denetim kaydına giren kullanıcı girdisinden kontrol karakterleri (satır sonu dahil) atılır
  (log enjeksiyonu).

## HTTP başlıkları
- `Content-Security-Policy`: script/stil/bağlantı sadece kendi sunucumuzdan; XSS olsa bile dışarıdan
  kod yüklenemez, veri dışarı gönderilemez. `style-src 'unsafe-inline'` **geçicidir** (Aşama 1C'de
  inline stiller temizlenince kaldırılacak).
- `X-Frame-Options: DENY` + `frame-ancestors 'none'` (clickjacking), `nosniff`, `Referrer-Policy:
  no-referrer`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`.
- `server_tokens off`: sürüm bilgisi, saldırgana hangi bilinen açıkları deneyeceğini söyler.
- **HSTS bilinçli olarak yok:** tarayıcılar HSTS'yi IP adresleri için yok sayar; `localhost` için
  ise aynı makinedeki tüm `http://localhost` geliştirme sitelerini (her portta) bozar. Panel zaten
  sadece HTTPS'te dinlediği için düşürme (downgrade) saldırısı yapılacak bir HTTP ucu yoktur.

## Dağıtım (deploy)
- Sistem dosyaları sadece repodan, `deploy/install.sh` ile kurulur; her dosyanın sahibi/izni
  `deploy/manifest`'te tanımlıdır (izinler de kod incelemesinden geçer).
- `nginx -t` / `sshd -t` başarısız olursa o çalıştırmadaki tüm değişiklikler geri alınır.
- sshd hiçbir zaman otomatik yeniden başlatılmaz: SSH bu sunucuya tek erişim yoludur.
- Gizli bilgiler (TLS anahtarı, şifreler, kullanıcı hash'leri) repoya girmez.
