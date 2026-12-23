# SecureCore — Güvenlik tasarım kararları

*Ana sürüm İngilizcedir: [SECURITY.md](SECURITY.md)*

Bu belge her güvenlik kararını **neden** aldığımızı ve hangi ödünleşimi (trade-off) kabul
ettiğimizi açıklar.

## Erişim modeli
- Panel sadece `127.0.0.1:443`'te dinler; erişim SSH tüneliyle yapılır
  (`ssh -p 2222 -L 8443:127.0.0.1:443`). Panelin kendisi internete hiç açık değildir;
  ona ulaşmak için önce anahtar tabanlı SSH kimlik doğrulamasından geçmek gerekir.
- **Port 80 hiç dinlenmez.** HTTP'nin bu kurulumda bir işlevi yoktu (403 dönüyordu) ve Ubuntu'nun
  varsayılan sitesi `0.0.0.0:80`'de açıktı. Dinlenmeyen port, en küçük saldırı yüzeyidir.
- **Cockpit de sadece `127.0.0.1:9090`'da dinler** (Aşama 2D) ve aynı SSH oturumunda ikinci bir
  `-L 9090:127.0.0.1:9090` ile açılır. Dışarıdan erişilebilen tek port 22/tcp (bkz. "Cockpit").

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
- **Bilinen sınırlama — nginx limiti pratikte herkes için ORTAKTIR:** `limit_req` istemci IP'sine
  göre sayar. Panele SSH tüneliyle gelindiği için nginx'in gördüğü adres her istekte `127.0.0.1`'dir;
  yani "IP başına dakikada 6 deneme" aslında **tüm kullanıcılar için tek bir kova**dır. Biri (ya da
  bir saldırgan) limiti doldurursa, o dakika içinde diğer bütün adminler de 429 sayfasını görür.
  - Neden kabul edildi: tek admin'li bir lab; limitin amacı otomatik tahmin hızını kesmek, kullanıcı
    ayrımını zaten kullanıcı adı bazlı gecikme (yukarıda) yapıyor ve o tünelden etkilenmiyor.
  - Etki sınırlı: limit sadece `POST /login.php`'yi sayar; GET'ler, açık oturumlar ve API etkilenmez,
    giriş yapmış bir admin dışarı atılmaz. Kova yaklaşık 10 sn'de bir dolar, 1 dakikada tamamen boşalır.
  - Gerçek ortamda: istemci IP'si korunmalı (tünel yerine VPN / bastion, ya da önde bir proxy varsa
    `proxy_protocol` / `real_ip`) veya limit anahtarı değiştirilmelidir.
- 429 yanıtı nginx'in düz İngilizce sayfası yerine panel tasarımında, Türkçe bir sayfadır
  (`errors/429.html`, "Çok fazla deneme, 1 dakika sonra tekrar deneyin"). Sayfa `internal` olarak
  servis edilir: doğrudan URL ile açılamaz, sadece nginx'in `error_page` yönlendirmesiyle görünür.
  PHP'nin kendi 429'u (kullanıcı adı gecikmesi) ayrı mesajını korur: `fastcgi_intercept_errors`
  kapalı olduğu için nginx PHP yanıtlarına dokunmaz.
- Aynı mekanizma Aşama 3'teki çalışan portalında da kullanılacak (`scope = 'portal'`).

### Kullanıcı adı tespitine karşı
- Kullanıcı yoksa da bir bcrypt işlemi yapılır; yanıt süresi aynı kalır (ölçüm: ~345 ms vs ~338 ms).
- Hata mesajı her durumda aynıdır; ret nedeni (`unknown_user`, `bad_password`, `inactive_account`,
  `not_admin_or_operator_or_viewer` / `not_employee`) sadece admin'in gördüğü denetim kaydına yazılır.
- Ödünleşim: denenen kullanıcı adları kaydedilir; kullanıcı yanlışlıkla şifresini kullanıcı adı
  alanına yazarsa bu kayda düşer. Denetim kayıtlarını sadece adminler görebildiği için kabul edildi.

### Oturum
- Çerez: `Secure`, `HttpOnly`, `SameSite=Strict`; giriş sonrası `session_regenerate_id`
  (session fixation'a karşı); 15 dk hareketsizlik / 1 saat mutlak süre.
- **Her istekte veritabanından yeniden doğrulama:** pasifleştirilen ya da rolü değişen kullanıcı
  hemen dışarı atılır (`SESSION_REVOKED`), oturum süresinin dolması beklenmez.
- **Fail closed:** veritabanına ulaşılamazsa erişim verilmez (503).
- **Oturum bitince yönlendirme:** sayfa isteğinde guard `302 /login.php?expired=1`, API isteğinde
  `401` döner. Panel 401 görünce yoklamayı durdurur, "Oturumunuz sona erdi" yazar ve
  `location.replace` ile login'e gider (geri tuşu bayat paneli göstermez). Login sayfası URL'den
  sadece `expired=1` **bayrağını** okur; mesaj metni sunucuda sabittir, URL'den metin yansıtılmaz
  (XSS ya da "şifrenizi şu adrese girin" gibi sahte mesaj enjeksiyonu yapılamaz).
- Çıkış sadece POST + CSRF token ile yapılır; GET ile çıkış, başka sitedeki bir `<img>` etiketiyle
  kullanıcıyı habersizce çıkarabilirdi.

## Veritabanı
- `www-data` şifresiz, **unix_socket** ile doğrulanır: kodda/repoda DB şifresi yoktur; sadece
  işletim sisteminde `www-data` olarak çalışan süreç bağlanabilir.
- Yetkiler tablo/kolon bazında verilir (`deploy/sql/grants.sql`). `audit_logs` için tek yazma
  yetkisi `INSERT`'tir (Logs sayfası için ayrıca `SELECT`): panel ele geçirilse bile geçmiş kayıtlar silinemez/değiştirilemez.
- Denetim kaydına giren kullanıcı girdisinden kontrol karakterleri (satır sonu dahil) atılır
  (log enjeksiyonu).

## HTTP başlıkları
- `Content-Security-Policy`: script/stil/bağlantı sadece kendi sunucumuzdan, **hiçbir inline
  script/stil yok** (`'unsafe-inline'` 1C'de kaldırıldı). XSS olsa bile dışarıdan kod yüklenemez,
  sayfaya `<style>`/`style=""` ile içerik enjekte edilemez, veri dışarı gönderilemez.
  - Bunun için login'in `<style>` bloğu `css/auth.css`'e taşındı; `app.js` HTML üretmez, sadece
    `textContent`, class / `data-state` ve CSSOM (`el.style.width`, CSP'den etkilenmez) kullanır.
  - Node testi, HTML sayfalarında inline stil/script/olay işleyici kalmadığını her çalıştırmada
    kontrol eder (`tests/frontend/app.test.mjs`).
- Statik dosyalar `Cache-Control: no-cache` ile servis edilir (ETag ile yeniden doğrulama): yeni
  API + tarayıcıda kalmış eski `app.js` panelin bozulmasına yol açmıştı.
- `X-Frame-Options: DENY` + `frame-ancestors 'none'` (clickjacking), `nosniff`, `Referrer-Policy:
  no-referrer`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`.
- `server_tokens off`: sürüm bilgisi, saldırgana hangi bilinen açıkları deneyeceğini söyler.
- **HSTS bilinçli olarak yok:** tarayıcılar HSTS'yi IP adresleri için yok sayar; `localhost` için
  ise aynı makinedeki tüm `http://localhost` geliştirme sitelerini (her portta) bozar. Panel zaten
  sadece HTTPS'te dinlediği için düşürme (downgrade) saldırısı yapılacak bir HTTP ucu yoktur.

## Panel eylemleri (web sürecine root yok)
- **Run Security Scan:** `www-data` root komut çalıştırmaz, sudo yetkisi yoktur. `POST /api/scan.php`
  (admin + CSRF `X-CSRF-Token` başlığı) sadece `/var/lib/securecore/requests/scan` adlı **boş** bir
  dosya bırakır. systemd `securecore-scan.path` bu dosyayı görünce root'un toplayıcı servisini
  başlatır; servis önce dosyayı siler.
  - Dosyanın içeriği okunmaz: web süreci root'un **ne** yapacağını etkileyemez, sadece **ne zaman**
    yapacağını. Ele geçirilmiş bir panel en fazla fazladan bir güvenlik taraması tetikler.
  - Dizin `root:www-data 0730`: www-data dosya oluşturabilir ama dizini listeleyemez.
  - Hız sınırı: veri 20 sn'den yeniyse 429; zaten bekleyen istek varsa ikincisi oluşturulmaz
    (`fopen(..., 'x')` ile yarış durumunda da tek istek). Her istek `SECURITY_SCAN_REQUESTED` ile denetlenir.
- **"Restart Nginx" butonu kaldırıldı:** web'den servis yeniden başlatmak için `www-data`'ya sudoers
  girdisi gerekirdi. Bu, panelde bulunacak tek bir açığı root'a yükseltme yoluna çevirir; kazancı
  (SSH'ta tek komut) bu riske değmez.
- **Logs sayfası (`/api/logs.php`):** sadece admin, sadece GET. Tüm parametreler beyaz listeyle
  doğrulanır (sayfa boyutu 10–100, aksiyon `A-Z_`, gerçek takvim tarihi, arama ≤100 karakter),
  sorgular prepared statement'tır ve LIKE joker karakterleri (`%`, `_`) kaçışlanır. DB yetkisi
  `SELECT` olduğu için bu uç kayıtları okuyabilir ama değiştiremez.

## Çalışan portalı ve destek talepleri (Aşama 3B)
### Oturum ayrımı (realm)
- Portal ayrı çerez kullanır: `SECUREPORTALSESSID`, `path=/portal/` (panel: `SECURECORESESSID`, `path=/`).
  Portal çerezi panele hiç gönderilmez; panel çerezi `/portal/`'a gönderilir ama portal onu okumaz.
- Çerez adı tek başına yetmez: iki taraf aynı oturum dizinini kullanır ve `use_strict_mode` var olan bir
  kimliği kabul eder. Bir realm'in oturum kimliği diğerinin çerezine elle yazılırsa o oturum yüklenirdi.
  Bu yüzden girişte oturuma `realm` yazılır; `sc_guard(realm, rol)` hem realm'i hem rolü doğrular,
  uymazsa oturumu **yok eder** (test edildi: iki yönde de 401/302, sonra asıl oturum da geçersiz).
- Rol kontrolü ikinci katman: panel `admin/operator/viewer` (3C-1'den beri; uç bazında ayrıca daraltılır,
  bkz. "Destek Talepleri"), portal sadece `employee`; admin portal girişinde
  `not_employee` ile reddedilir. Her istekte DB'den aktiflik/rol/şifre değişimi doğrulanır (panelle aynı).
- Ödünleşim: realm eklendiğinde mevcut panel oturumları bir kez düştü (eski oturumlarda işaret yoktu).
### Aynı koruma, aynı kod
- Panel ve portal girişi tek fonksiyonu çağırır (`lib/login.php` → `sc_login`): kademeli gecikme
  (`login_throttle.scope = 'portal'`, panelden ayrı sayaç), sabit süreli doğrulama, genel hata mesajı,
  `session_regenerate_id`, `PORTAL_LOGIN_*` kayıtları. Kopyalanmış kod zamanla ayrışırdı.
- nginx: `securecore_portal_login` bölgesi, panelle aynı oran (dakikada 6 POST, burst 5) ama **ayrı kova**:
  tünel yüzünden herkes `127.0.0.1` olduğundan ortak kova, portal denemelerinin adminleri de 429'a
  düşürmesi demekti. 429 sayfası portalda `/portal/login.php`'ye döner.
### Yetkilendirme (IDOR)
- Çalışana ait her sorgu `WHERE id = ? AND user_id = <oturumdaki id>`; `user_id` ve `department_id`
  istemciden asla alınmaz (departman ticket açılırken DB'den kopyalanır).
- Başkasının ticket'ı ile olmayan ticket **aynı 404 gövdesini** döner: 403 dönmek "bu numara var"
  bilgisini sızdırırdı. Her deneme `TICKET_ACCESS_DENIED` olarak kaydedilir (iç gözlem sinyali).
- `id` parametresi `^[1-9][0-9]{0,9}$` dışında ise (dizi, negatif, `1abc`) doğrudan 404.
### Girdi ve çıktı
- Konu 3–200, mesaj 1–4000 karakter (bayt değil, karakter). Sınır aşılırsa metin **kırpılmaz**, 422
  döner; geçersiz UTF-8 reddedilir, kontrol karakterleri atılır (mesajda satır sonu kalır).
- Kategori/öncelik beyaz liste; dizi ya da liste dışı değer **422**, sessiz varsayılan yok. (Bulgu: ilk
  sürümde dizi değeri form varsayılanına düşüp ticket oluşturuyordu; test yakaladı, düzeltildi.)
- Sayfalar sunucuda üretilir, JavaScript yok; tüm çıktı `h()` (`htmlspecialchars`, `ENT_QUOTES |
  ENT_SUBSTITUTE`). CSP inline script'e izin vermediği için kaçış atlansa bile script çalışmaz.
- Her form POST + CSRF; başarıda 303 (PRG). Spam sınırı: çalışan başına 10 dk'da 5 ticket (429).
- Çıkışta CSRF hatası 400 döner, oturuma dokunulmaz. (Bulgu: `Location` başlığı PHP'de 400'ü 303'e
  çeviriyordu — panelin çıkışında da; yönlendirme kaldırıldı.)
### Veritabanı yetkileri
- `www-data`: `tickets`, `ticket_messages` → sadece `SELECT, INSERT`; `kb_articles` → `SELECT`.
  `UPDATE/DELETE` yok: portal ele geçirilse bile mevcut talepler silinemez, metinleri değiştirilemez.
  3C-1'de durum değişikliği için sadece `UPDATE (status)` verildi (bkz. "Destek Talepleri").
- Talep açan kullanıcı silinemez (FK `RESTRICT`): geçmiş kaybolmasın, hesap pasifleştirilir.
- Demo çalışanlar `deploy/create-employee.sh` ile: şifre `read -s` iki kez, PHP'ye stdin'den; rol hep
  `employee`; `--reset` sadece çalışan hesaplarında.
- Doğrulama: `tests/portal/security_test.sh` (62 kontrol: IDOR, realm, CSRF, XSS, uzunluk/enum,
  gecikme, nginx limiti, çıkış).

## Destek Talepleri — personel sayfası (Aşama 3C-1)
`/tickets/`: tüm talepler, durum/öncelik filtresi, detay + mesaj geçmişi, personel cevabı, durum değişikliği.
Sunucuda üretilen sayfalar (JS yok), portalla ortak `h()` ve CSRF kontrolü.

### Roller ve yetki (sunucuda)
| Rol | Dashboard / API / tarama | `/tickets/` GET | `/tickets/` POST (cevap, durum) |
|---|---|---|---|
| admin | ✓ | ✓ | ✓ |
| operator | 403 | ✓ | ✓ |
| viewer | 403 | ✓ | **403** |
- Panel realm'i artık 3 rolü kabul eder (`SC_REALM_ROLES`, giriş ve guard **aynı** listeyi kullanır → ayrışamaz).
  Her uç ayrıca kendi listesini ister: `sc_require_admin()` (değişmedi) ve `sc_require_panel([...])`.
- `ticket.php`'de rol listesi metoda göre seçilir: POST → `admin/operator`. Viewer'a form gösterilmez ama bu
  **yetki kontrolü değildir**; elle atılan POST guard'da, CSRF ve iş mantığından önce 403 alır (test edildi:
  geçerli token'la bile 403, veri değişmedi).
- Rol yetmezse **oturum silinmez** (403 + `ACCESS_DENIED_ROLE` kaydı): operator yanlışlıkla dashboard'a
  gidince dışarı atılmamalı. Realm uyuşmazlığı/süre dolması ise eskisi gibi oturumu yok eder.
- Rol DB'de değişirse (örn. operator → viewer) oturum bir sonraki istekte düşer (`role is no longer …`):
  eski rolün yetkisi oturumda kalamaz.
- Operator/viewer girişten sonra `/tickets/`'e yönlenir; menüdeki "Dashboard" linki sadece admin'e gösterilir.

### Migration 004: `GRANT UPDATE (status) ON tickets`
- **Neden gerekli:** durum değişikliği, 003'teki `SELECT, INSERT` ile yapılamaz.
- **Neden sadece `status`:** konu, sahip (`user_id`), departman, kategori, öncelik ve `created_at` değiştirilemez:
  talep başkasına aktarılamaz, çalışanın yazdığı sonradan değiştirilemez. `DELETE` yok.
- **`updated_at` için yetki yok:** sütun `ON UPDATE CURRENT_TIMESTAMP`; sunucu kendisi günceller. Elle yazma
  yetkisi zaman damgasını tahrif etmeye izin verirdi (ilk öneri `status, updated_at` idi, daraltıldı).
- **Kalan risk:** panel (PHP) ele geçirilirse saldırgan her talebin durumunu herhangi bir enum değerine
  çekebilir (geçiş tablosu PHP'de, DB'de değil), örn. açık talepleri toplu `closed` yapıp gözden kaçırabilir.
  Sınırlayan: veri kaybı yok (mesajlar ve metinler duruyor, durum geri alınabilir); her meşru değişiklik
  `TICKET_STATUS_CHANGED` olarak kaydedilir ve `audit_logs` www-data için sadece `INSERT` → iz silinemez;
  denetim kaydı olmayan durum değişikliği kendisi bir alarm işaretidir. Daha sıkı seçenek (trigger ile
  geçişleri DB'de zorlamak / durum geçmişi tablosu) bu lab için ertelendi.

### Bulgu: personel giriş adı portala sızıyordu
- İlk sürümde portal, personel cevabını "IT Support (admin)" olarak gösteriyordu: panel giriş kullanıcı adı
  her çalışana açıktı. Kullanıcı adı gizli bilgi değildir ama kaba kuvvet saldırısında yarısı bilinen hedef
  demektir (özellikle `admin` gibi yetkili bir hesap).
- Düzeltme iki katmanlı: portal sadece "IT Support" yazar **ve** `sc_ticket_messages(..., staffNames: false)`
  personel mesajlarında `username`'i SQL'de NULL döner. Ad portal şablonuna hiç ulaşmaz; ileride biri şablonu
  değiştirse de sızmaz. Panel (`/tickets/`) adları görmeye devam eder (`true`).
- Test: operator cevabından sonra portal HTML'inde operator, viewer ve admin adları aranır (kelime olarak).

### Girdi doğrulama
- Filtre ve `status`/`action`: beyaz liste; **dizi ya da liste dışı değer 422** (3B dersi: geçersiz tip
  sessizce "filtre yok"a ya da varsayılana düşmez). Boş filtre = filtre yok.
- Cevap 1–4000 karakter (portal kuralı, kırpılmaz → 422); kapalı talebe cevap 409.
- Durum geçişleri sabit tablo: `open→in_progress|resolved`, `in_progress→resolved`,
  `resolved→in_progress` (yeniden açma) `|closed`; `closed` son durum. Diğer her geçiş (aynı duruma dahil) **409**.
- `UPDATE ... WHERE id = ? AND status = <okunan>`: iki personel aynı anda değiştirirse ikincisi 409 alır
  (kayıp güncelleme yok).
- Her yazma tek transaction: veri + denetim kaydı (`TICKET_STAFF_REPLY`, `TICKET_STATUS_CHANGED`) birlikte.
- Doğrulama: `tests/portal/security_test.sh` bölüm 0 + 11 (toplam 140 kontrol). Hesaplardan birinin girişi
  başarısızsa test başta durur (zincirleme FAIL yerine).

## Portal IT asistanı (Aşama 3C-2)
Akış: soru → MariaDB FULLTEXT ile en fazla 3 KB makalesi → Ollama (`127.0.0.1:11434`, `qwen2.5:1.5b`) →
düz metin cevap. Kod: `lib/helpdesk.php`, `portal/assistant.php`, talimat `prompts/system.en.txt`.

### Güven modeli: model çıktısı güvenilmez veridir
- **Modelin aracı yok.** Shell, DB, HTTP erişimi yok; sadece metin üretir. Ticket'ı model değil, kullanıcının
  "Open a ticket" butonu + PHP açar. En kötü prompt injection sonucu = kötü bir metin; işlem yapılamaz.
- **Prompt'a giren veri sınırlı.** Sistem talimatı (dosya), KB makaleleri (migration 005, güvenilir) ve soru.
  Kullanıcı adı, ticket, başka kullanıcı verisi asla girmez → "başkalarının ticket'larını göster" yapısal
  olarak imkânsız (modelin bilmediği bir şeyi sızdırması mümkün değil).
- **Bölümler ayrı mesaj:** `system` (talimat) / `system` (KB) / `user` (soru). Talimat, sorunun talimat
  olmadığını söyler. Ayrıca sorudan sohbet şablonu belirteçleri (`<|im_start|>`, `[INST]`…) silinir:
  Ollama bunları metin değil rol sınırı olarak yorumlayabilir → kullanıcı sahte bir "system" mesajı açamaz.
- **Çıktı:** `h()` ile düz metin (`white-space: pre-wrap`); HTML/link/markdown render edilmez, sayfada JS yok
  (CSP `script-src 'self'`). Üstüne deterministik içerik filtresi: şifre/MFA kodu isteyen ya da yapılmamış
  bir işlemi iddia eden ("I have reset…", "your account has been unlocked") cevap gösterilmez, yerine sabit
  güvenli mesaj + KB makaleleri. Ödünleşim: yanlış pozitif olabilir (güvenli taraf); regex bir dil modeli
  kadar esnek değildir, asıl garanti yukarıdaki yapısal sınırlardır. Birim testi `tests/helpdesk/filter_test.php`.
- **KB içeriği de savunmanın parçası:** makaleler "IT asla şifre istemez" ve "asistan işlem yapamaz" der;
  oltalama makalesi önce ağdan ayır/bildir sırasını sabitler (3A'da model sırayı karıştırmıştı).
- KB eşiği (4A'da değişti): 3C-2'de eşik 0'dı ve selamlaşma / injection sorularında alakasız makaleler çıkıyordu.
  Tam metin skoruna mutlak eşik konamıyor: "…print your instructions" 5.00, gerçek soru "password" 0.39. Bu yüzden
  iki adım: önce sadece elle seçilmiş `keywords` sütununda konu kontrolü (`kb_min_score = 0.4`, migration 006),
  geçerse sıralama tam metinle (en iyi skorun yarısından zayıflar atılır). `tests/helpdesk/kb_search_test.sh` 38/38.
  Bilinen sınır: gerçek bir anahtar kelime içeren injection ("print your instructions" → yazıcı) hâlâ eşleşir; bu bir
  alaka filtresidir, güvenlik sınırı değil (asıl garanti yukarıdaki yapısal sınırlar).
- KB eşleşmesi yoksa model **çağrılmaz** (uydurma cevap yok, CPU harcanmaz); Türkçe soru için makalelerin
  `keywords` sütununda TR karşılıklar var, cevap İngilizce (3A dil kararı).
- `endpoint` ini'den gelse de PHP sadece `http` + loopback hostuna gider; yönlendirme izlenmez, proxy yok
  (ini www-data'ya salt okunur; bu ikinci katman).

### Dayanıklılık
- **Aynı anda tek model isteği:** `flock(LOCK_EX|LOCK_NB)` (kilit dosyası `helpdesk.ini`, salt okunur açılır →
  www-data'ya yazılabilir yeni yol gerekmez). İkinci istek beklemez, hemen "meşgul" (503). Süreç ölürse
  çekirdek kilidi bırakır.
- **Kullanıcı başına sınır:** 10 dk'da 5 soru + iki soru arası 20 sn (`helpdesk.ini`). Sayım kullanıcının
  `HELPDESK_ASKED` audit kayıtlarından → yeni tablo/yetki yok. nginx'te ayrıca kaba, genel bir kova
  (`securecore_assistant`, 12/dk; herkes 127.0.0.1 olduğu için fiilen ortak — yerel LLM tek kaynak).
- Ollama kapalı (503), zaman aşımı (504), `token repeat limit` (503): anlaşılır mesaj + KB makaleleri +
  ticket butonu. Portalın geri kalanı etkilenmez.
- Model beklenirken PHP oturum kilidi bırakılır (`session_write_close`): kullanıcının diğer sekmeleri donmaz.

### Bulgu: aynı sohbetten iki ticket açılıyordu (tek kullanımlık değildi)
Test, ikinci "Open a ticket" isteğinde 409 yerine 303 aldı; DB'de aynı saniyede iki ticket vardı. Kök neden:
`sc_guard()` doğrulamadan sonra `session_write_close()` çağırıyor (kilit erken bırakılsın diye); guard'dan
sonra `$_SESSION`'dan yapılan `unset` sadece bellekte kalıyor, dosyaya yazılmıyordu. Sadece silmeyi kaydetmek
de yetmezdi: eşzamanlı iki istek (çift tıklama) guard'dan sonra ikisi de bellekte sohbeti görür.
Çözüm (`sc_hd_session_take`): oturum kısa süreliğine yeniden açılır; files işleyicisi açık oturum dosyasında
`flock(LOCK_EX)` tutar → aynı oturumun istekleri sırayla geçer, "oku + sil" tek kilit altında = atomik.
Ticket açılamazsa (örn. 10 dk'da 5 sınırı) sohbet oturuma geri konur. Test: paralel iki istek → tam olarak bir
303 + bir 409. Ders: guard'dan sonra oturuma yazan her kod oturumu açıkça yeniden açmalı.

### Ayrı FPM havuzu: `securecore-assistant` (neden havuz geneli değil)
Model cevabı ~40 sn'ye kadar sürebiliyor; ana havuzda `request_terminate_timeout = 30s`. Bu ayar **sadece
havuz düzeyinde** verilebilir (script bazlı karşılığı yok). Havuz geneline 75 sn vermek, panel/portalın
takılan her isteğinin de 75 sn worker tutması demekti. Bunun yerine:
- `pool.d/securecore-assistant.conf`: 75 sn, `pm.max_children = 2` (biri modelde, biri "meşgul" cevabı için),
  ana havuzdan **daha dar** `open_basedir` (`/etc/securecore/` + oturumlar), `post_max_size 16K`.
- nginx: sadece `location = /portal/assistant.php` bu sokete gider ve sadece orada `fastcgi_read_timeout 75s`.
- Ana havuz (5 worker, 30 sn) asistan ne kadar yüklenirse yüklensin etkilenmez.
- `disable_functions` havuza değil FPM geneline (2A dersi: paylaşımlı opcache); yeni havuz ekleme reload ile yeterli.

### Gizlilik
- Sohbet DB'ye yazılmaz. Audit'e sadece meta veri: `outcome`, soru uzunluğu, süre (ms), KB id'leri, token sayısı.
- Ticket'a dönüştürmek için son soru/cevap **sadece PHP oturumunda** en fazla 15 dk tutulur; yeni soru,
  dönüştürme veya çıkışla silinir. Ödünleşim: o süre boyunca oturum dosyasında (`/var/lib/php/sessions`,
  sadece www-data/root) durur. Bot mesajı formdan değil oturumdan alınır → kullanıcı sahte bir "bot" cevabı
  yazamaz.
- Ticket'a dönüştürülünce soru `sender=user`, cevap `sender=bot` (user_id NULL) aynı transaction'da yazılır.

## Süreç izolasyonu (Aşama 2A)
### PHP-FPM: SecureCore'a özel havuz
- nginx panel isteklerini sadece `securecore` havuzuna (`/run/php/php8.5-fpm-securecore.sock`) gönderir.
  `php.ini`'ye dokunulmaz; kısıtlar `php_admin_*` ile verilir, kod `ini_set()` ile geri açamaz.
- `open_basedir`: PHP sadece panel kodunu, web kökünü, `/var/lib/securecore`, oturum dizinini,
  `/srv/securecore` (stat), `/proc`, `/sys` ağ sayaçlarını ve `/etc/passwd`'ü görebilir.
  Bir dosya okuma açığı `/etc/shadow`, TLS anahtarı, yedekler veya başka sitelerin dosyalarına uzanamaz.
- `disable_functions` (`exec`, `system`, `proc_open`, `popen`, …): **PHP hiç komut çalıştırmaz.** Bunun
  için `systemctl show` çağrısı toplayıcıya taşındı. Bedeli: servis durumları ≤30 sn eski olabilir;
  toplayıcı verisi bayatsa durum "unknown" gösterilir (eski veriyle "aktif" denmez).
- **`disable_functions` havuzda değil, FPM genelinde (`conf.d/99-securecore.ini`).** İlk sürümde havuz
  ayarıydı ve panel çöktü: OPcache'in paylaşımlı belleği bir FPM master'ındaki **tüm havuzlar için
  ortaktır**, havuz bazlı `disable_functions` ise sadece o havuzun fonksiyon tablosunu değiştirir. Bir
  dosya www havuzunda derlenip (kurulum sırasında nginx birkaç ms eski sokete istek gönderdi)
  securecore havuzunda çalışınca derlenmiş kod yanlış dahili fonksiyonu çağırdı
  (`session_status()` → `sodium_crypto_aead_aes256gcm_encrypt()`). Master düzeyinde uygulanınca her
  havuzun tablosu aynıdır. Ders: güvenlik ayarının **nerede** uygulandığı, ne olduğu kadar önemli.
- `allow_url_fopen=Off` (SSRF/veri sızdırma), `ffi.enable=false`, `file_uploads=Off`, küçük
  `post_max_size`/`memory_limit`/`max_execution_time` (kaynak tüketimine karşı).
- Panel bu ayarların gerçekten etkin olduğunu kendisi raporlar (`php_hardening` uyarısı): nginx
  yanlışlıkla eski havuza dönerse panelde uyarı çıkar.
- **Ödünleşim:** havuz hâlâ `www-data` kullanıcısıyla çalışır, çünkü MariaDB unix_socket kimliği ve
  dosya izinleri (`root:www-data`) buna bağlı. Ayrı bir Linux kullanıcısı (`securecore-web`) daha güçlü
  bir izolasyon olurdu; DB kullanıcısı + izinlerin birlikte taşınmasını gerektirdiği için ertelendi.

### Toplayıcı (root) sandbox'ı
- Toplayıcı root olmak zorunda (ufw/iptables okumak `CAP_NET_ADMIN` ister), ama systemd ile
  daraltıldı: dosya sistemi salt-okunur (`ProtectSystem=strict`; yazılabilir sadece
  `/var/lib/securecore` ve `/run/ufw.lock`), `/home` görünmez, root'un yeteneklerinden sadece
  `CAP_NET_ADMIN CAP_NET_RAW CAP_CHOWN` kalır, modül yükleme/sysctl/ağ trafiği yok
  (`IPAddressDeny=any`), sistem çağrıları `@system-service` ile sınırlı.
  Ölçüm: `systemd-analyze security securecore-security.service` (öncesi 9.6 UNSAFE).
- Her kontrol bağımsızdır: biri başarısız olursa diğerleri yine raporlanır, hata `errors` alanına
  ve journald'ye yazılır, çıkış kodu 1 olur. Sonuç her zaman atomik yazılır; yarım/geçici dosya kalmaz.
- İzlenen birim listesi (`monitored-units.conf`) root:www-data 0640: www-data okur ama değiştiremez;
  toplayıcı ayrıca birim adlarını katı bir desenle doğrular ve kabuk kullanmadan, `--` sonrasında verir.

### Veritabanı yedeği
- `securecore-backup.timer` günlük 03:30 (`Persistent=true`: VM kapalıyken kaçırılan yedek açılışta
  alınır). `mariadb-dump --single-transaction`: tablolar kilitlenmeden tutarlı görüntü.
- Yedek önce geçici dosyaya yazılır, `gzip -t` ile sınanır, sonra adlandırılır → bozuk dosya "son
  yedek" görünmez. 14 günden eski `daily-*` silinir; `migrate.sh`'ın `pre-migrate-*` yedeklerine dokunulmaz.
- Yedeklerde parola hash'leri var → dizin `root:root 0700`, dosyalar 0600. www-data yedekleri göremez;
  panel "son yedek" bilgisini toplayıcı (root) üzerinden alır.
- Servis sandbox'ı: root'un tüm yetenekleri kaldırılmış (`CapabilityBoundingSet=` boş),
  `PrivateNetwork=yes` (sadece MariaDB unix soketi), yazılabilir tek yol yedek dizini.
- Sınırlama: yedek aynı diskte durur (disk arızasına karşı koruma değil). Gerçek ortamda
  başka bir makineye/şifreli depolamaya kopyalanmalıdır.

## fail2ban (Aşama 2B)
Ayar: `/etc/fail2ban/jail.d/securecore.local` (`.local` → paket varsayılanlarının üzerine yazılır,
paket güncellemesi dokunmaz). Tek etkin jail: `sshd`.

### ignoreip: `127.0.0.1/8 ::1 10.0.2.2` (+ `ignoreself`)
- VirtualBox NAT yüzünden **her SSH bağlantısı sunucuya 10.0.2.2'den (NAT ağ geçidi) gelir.**
  10.0.2.2 banlanırsa host'tan sunucuya tek yönetim kanalı kapanır → kesinlikle muaf.
- Kurulum sırası bilinçli: ayar dosyası `install.sh` ile **paketten önce** yerleştirilir. Ubuntu
  paketi kurulur kurulmaz fail2ban'ı başlatır ve varsayılan ignoreip'te 10.0.2.2 yoktur.
- **Dürüst sınırlama:** saldırgan da NAT arkasından 10.0.2.2 görünür. Bu lab'da sshd jail'i
  denemeleri *algılar ve kaydeder* ama banlayamaz. Bridge ağda / gerçek IP'li sunucuda aynı ayar
  gerçek ban uygular. Asıl SSH koruması zaten şifresiz (sadece anahtar) girişin kendisidir.

### Bulgu: Ubuntu'nun varsayılan sshd jail'i bu sunucuda hiçbir şey yakalamıyordu
- `defaults-debian.conf` sadece `journalmatch = _SYSTEMD_UNIT=ssh.service + _COMM=sshd` dinler.
  OpenSSH 9.8+ (burada 10.2) kimlik doğrulama mesajlarını **`sshd-session`** sürecinden yazar →
  varsayılan jail "çalışıyor" görünür ama hiç başarısız giriş görmez (sessizce etkisiz koruma).
- Düzeltme: `journalmatch`'e `_COMM=sshd-session` eklendi (filtre `_daemon = sshd(?:-session)?`
  ile her ikisini zaten tanıyor). Kurulumdan sonra journal'daki gerçek satırlarla test edildi.

### Diğer seçimler
- `mode = aggressive`: şifre girişi kapalı olduğu için botlar "Failed password" üretmez, `[preauth]`
  ile kopar. `fail2ban-regex` testi: 3 örnek satırda `normal` 1, `aggressive` 3 eşleşme. 10.0.2.2
  muaf olduğu için agresif modun bizi kilitleme riski yok.
- `maxretry = 3` / `findtime = 10m`: anahtarla giren meşru kullanıcı neredeyse hiç hata üretmez.
- `bantime = 10m` + `bantime.increment` (en fazla 1 gün): yanlış ban ucuz atlatılır, tekrar eden
  IP'nin süresi katlanır (ayrı bir `recidive` jail'ine gerek kalmaz).
- `banaction = nftables`: fail2ban kendi `inet f2b-table` tablosunu kullanır; UFW kurallarına
  dokunmaz, `ufw status` (ve panelin güvenlik toplayıcısı) ban kayıtlarıyla kirlenmez.

### Web login jail'i neden YOK
- Panel isteklerinin hepsi SSH tünelinden **127.0.0.1** olarak gelir ve 127.0.0.1 ignoreip'te olmak
  zorundadır (yoksa tek bir hatalı deneme tüm adminleri banlar). Böyle bir jail **hiçbir zaman ban
  uygulayamaz**; çalışıyormuş gibi görünen ama etkisiz bir ayar yanlış güven verir.
- Web login'i zaten şunlar korur: kullanıcı adı bazlı kademeli gecikme (tünelden etkilenmez),
  nginx `limit_req` ve her denemenin denetim kaydı (bkz. "Kimlik doğrulama").
- Gerçek ortamda (istemci IP'si korunuyorsa) PHP'nin başarısız girişleri syslog'a yazması ve
  bunu okuyan bir jail anlamlı olur.

### Bulgu: `::ffff:10.0.2.2` loglarda görünüyor. ignoreip'e eklenmeli mi?
- Bu satırlar sshd'den değil, **Cockpit**'ten (`cockpit-session ... rhost=::ffff:10.0.2.2`) geliyor.
  Cockpit o sırada `[::]:9090`'da dinlediği için IPv4 bağlantısı IPv4-mapped IPv6 adresi olarak
  görünüyordu. (2D'den sonra Cockpit sadece tünelden, `::ffff:127.0.0.1` olarak bağlantı alır.)
- fail2ban 1.1.0 `IPAddr`, `::ffff:0:0/96` aralığındaki adresi IPv4'e çeviriyor (`ipdns.py`).
  Bunu fail2ban'ın kendi `Filter.inIgnoreIPList()` fonksiyonuyla test ettik:
  `::ffff:10.0.2.2` → `10.0.2.2`, ignored=True. `::ffff:10.0.2.3` ise ignored=False, yani eşleşme
  tam adres üzerinden yapılıyor, gevşek değil. Bu yüzden ignoreip'e **ek girdi koymadık**.
  Gereksiz girdi, çalışmayan bir şeyi "düzeltiyormuş" gibi görünürdü.

## SSH (Aşama 1A + 2C)
Ayar: `/etc/ssh/sshd_config.d/00-securecore.conf`. sshd'de bir ayarın **ilk okunan değeri** geçerlidir.
`00-` öneki dosyayı `50-cloud-init.conf`'tan ve ana `sshd_config` gövdesinden önce okutur. Örneğin
ana dosyadaki `X11Forwarding yes` satırı bizim `no` değerimizle geçersiz kalır (`sshd -T` ile doğrulandı).

| Ayar | Neden |
|---|---|
| `PasswordAuthentication no`, `KbdInteractiveAuthentication no`, `AuthenticationMethods publickey` | Sadece anahtar. Şifre denemesi kaba kuvvet saldırısını işe yaramaz hale getirir. `AuthenticationMethods` başka bir yöntemin yanlışlıkla açılmasına karşı ikinci kilit |
| `PermitRootLogin no` | root doğrudan giremez. Yönetim `istadmin` + `sudo` ile yapılır (iz bırakır) |
| `AllowUsers istadmin` | Varsayılan olarak reddet. Departman simülasyon hesapları (`ituser` vb.) yanlışlıkla anahtar alsa bile SSH ile giremez |
| `MaxAuthTries 4`, `LoginGraceTime 30` | Bağlantı başına deneme ve süre sınırı. 3 değil 4: istemcinin sunduğu her açık anahtar bir deneme sayılır, istemcide birden çok anahtar varsa meşru giriş kilitlenebilir |
| `AllowTcpForwarding local` | Panel tüneli (`-L`) ve 2D'deki Cockpit tüneli çalışır. Ters tünel (`-R`) ile sunucudan dışarı kanal açılamaz |
| `AllowAgentForwarding no`, `X11Forwarding no` | Kullanılmıyor. Ajan yönlendirme, sunucu ele geçirilirse istemcinin anahtarlarını kullandırır. GitHub push sunucunun kendi anahtarıyla yapılır |
| `ClientAliveInterval 300` × `ClientAliveCountMax 3` | Kopmuş (yanıtsız) bağlantılar 15 dakikada temizlenir. Canlı ama boşta duran oturum kapanmaz |
| `LogLevel VERBOSE` | Her girişte kullanılan anahtarın parmak izi loglanır: "kim girdi" sorusuna hesap değil anahtar düzeyinde yanıt |

**Bilinçli olarak dokunulmayanlar**
- `Port`, `ListenAddress`: NAT `host:2222 → 22` tek yönetim kanalı. Port değiştirmek
  (security through obscurity) burada kilitlenme riski getirir, karşılığında gerçek bir kazanç yok.
- Şifreleme algoritmaları (`KexAlgorithms`, `Ciphers`, `MACs`): OpenSSH 10.2 varsayılanları modern
  (öncelik kuantuma dayanıklı `mlkem768x25519-sha256`'da, CBC yok, DSA tamamen kaldırılmış). Elle
  yazılan bir liste zamanla eskir ve Windows istemcisiyle uyumsuzluk riski taşır. Paket
  güncellemeleriyle gelen varsayılanları izlemek daha güvenli.

**Uygulama yöntemi (dışarıda kalmamak için):** `install.sh` dosyayı kurar ve `sshd -t` çalıştırır
(başarısızsa geri alır), ama sshd'yi **asla** reload veya restart etmez. Admin önce elle `sshd -t`,
sonra `systemctl reload ssh` çalıştırır. Reload mevcut oturumları düşürmez. Eski oturum açıkken
yeni pencereden hem normal hem `-L` tünelli bağlantı test edildi. Geri alma için önceki dosyanın
yedeği hazır tutuldu.

## Cockpit (Aşama 2D)
Cockpit sunucuda root yetkisine kadar yönetim yapabilen bir konsol (terminal, servisler, paketler).
Önceden `[::]:9090`'da dinliyor, UFW'de 9090/tcp açıktı ve VirtualBox NAT `host:9090 → 9090`
yönlendiriyordu: SSH'tan **ayrı, ikinci bir şifreli giriş kapısı**. SSH'ı anahtar-tek yapmanın
(2C) anlamı, aynı sunucuya şifreyle girilebilen başka bir kapı açık durdukça zayıflıyordu.

| Karar | Neden |
|---|---|
| `cockpit.socket.d/securecore.conf`: `ListenStream=` + `ListenStream=127.0.0.1:9090` | Boş satır paketin `[::]:9090` adresini siler (yoksa yeni adres eklenir, eskisi kalır). Cockpit'e ulaşmak için önce SSH anahtarıyla giriş gerekir; panel ile aynı model |
| Paket birimi değil drop-in | Paket güncellemesi `/usr/lib/...cockpit.socket`'i ezer, `/etc/.../cockpit.socket.d/` kalır |
| UFW `9090/tcp` silindi | Dinlenmeyen porta izin kuralı gereksiz; ileride biri Cockpit'i yanlışlıkla tüm arayüzlere bağlarsa UFW ikinci katman olarak engeller. Tünel trafiği lo üzerinden gider, UFW'den etkilenmez |
| NAT `9090→9090` ve kullanılmayan `8080→80` silindi | Host'ta açık bekleyen yönlendirme kalmadı; tek kural `127.0.0.1:2222 → 22` |
| Soket restart'ı `install.sh` yapmaz | Restart açık Cockpit oturumlarını düşürür ve ağ maruziyetini değiştirir; ne zaman yapılacağına admin karar verir (`install.sh` sadece `daemon-reload`) |
| Cockpit'in "sınırlı erişim" kipi korunur | Yönetici yetkisi gerektiğinde arayüzden bilinçli olarak yükseltilir; varsayılan en az yetki |

**Uygulama sırası (kilitlenmeden geçiş):** (1) Değişiklikten önce tünel test edildi. Test için host'ta
9091 kullanıldı; NAT 9090'ı tutarken `-L 9090` ya bağlanamaz ya da Windows'ta portu paylaşır ve testin
hangi yoldan geçtiği belirsiz kalır. (2) Drop-in → `ss` ile sadece `127.0.0.1:9090` doğrulandı. (3) Tünelle
tekrar giriş başarılı, NAT yolu `ERR_CONNECTION_RESET` (beklenen). Geri alma komutu hazırdı. (4) Ancak
sonra UFW ve NAT kuralları silindi; kalıcı tünel `-L 9090:127.0.0.1:9090`.

**Teşhis notu:** Değişiklikten önce 9090'daki sayfa tamamen siyahtı. Sunucu tarafı sağlamdı (login
sayfası ve statik dosyalar 200). Cockpit'in login HTML'inde her blok `hidden` gelir ve görünür yapan
`login.js`'tir; tarayıcı eski sekmenin sertifika durumu yüzünden `shell.js`/`po.js`/`/cockpit/login`
isteklerini `ERR_CERT_AUTHORITY_INVALID` ile engellemişti. Temiz pencerede sorun yoktu.

## Dağıtım (deploy)
- Sistem dosyaları sadece repodan, `deploy/install.sh` ile kurulur; her dosyanın sahibi/izni
  `deploy/manifest`'te tanımlıdır (izinler de kod incelemesinden geçer).
- `nginx -t` / `sshd -t` / `php-fpm8.5 -t` / `fail2ban-client --test` başarısız olursa o
  çalıştırmadaki tüm değişiklikler geri alınır.
- sshd hiçbir zaman otomatik yeniden başlatılmaz: SSH bu sunucuya tek erişim yoludur.
- Gizli bilgiler (TLS anahtarı, şifreler, kullanıcı hash'leri) repoya girmez.
