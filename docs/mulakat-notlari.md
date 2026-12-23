# SecureCore — Mülakat notları

Her aşama için: **ne yaptık**, **neden**, **karşılaşılan sorun ve çözümü**, **olası mülakat soruları**.
Kaynaklar: git geçmişi, `SECURITY.md`, `CLAUDE.md`. Ayrıntılı gerekçeler için `SECURITY.md`'ye bakın.

> Tek cümlelik özet: SecureCore, VirtualBox'taki bir Ubuntu sunucusunda çalışan, sadece SSH tüneliyle
> ulaşılan bir izleme/güvenlik paneli. Asıl odak panelin özellikleri değil, **her güvenlik kararının
> gerekçesi, ödünleşimi ve sunucuyu kilitlemeden uygulanması**.

---

## Aşama 0 — Dağıtım altyapısı (deploy, provision, migration)

**Ne yaptık**
- `rootfs/`: sistemdeki gerçek yolların repodaki aynası (`rootfs/etc/x` → `/etc/x`).
- `deploy/manifest`: her dosyanın sahip/grup/izin/aksiyonu. Listede olmayan dosya kurulmaz.
- `deploy/install.sh`: idempotent, atomik, yedekli kurulum. `--dry-run` ile fark gösterir. `nginx -t` /
  `sshd -t` başarısız olursa o çalıştırmadaki tüm değişiklikleri geri alır. sshd'yi asla yeniden başlatmaz.
- `deploy/provision.sh`: gruplar/kullanıcılar, `/srv/securecore` setgid klasörleri, DB ve en az yetkili
  GRANT'ler, self-signed TLS. `deploy/migrate.sh`: numaralı şema değişiklikleri, her çalıştırmadan önce DB yedeği.
- `deploy/create-admin.sh`: admin şifresi komut satırına/repoya girmeden admin hesabı oluşturur.

**Neden**
- Sunucuda elle yapılan değişiklik izlenemez ve tekrarlanamaz. Repo tek doğru kaynak olunca her
  değişiklik kod incelemesinden geçer. İzinler de buna dahil (manifest).
- Tek yönetim kanalı SSH olduğu için kurulum aracının yarım iş bırakmaması gerekir. Bu yüzden atomik
  yazma ve hata durumunda geri alma var.

**Sorun → çözüm**
- `migrate.sh --status` salt okunur olmalıyken takip tablosunu oluşturuyordu → düzeltildi.
- `provision.sh --dry-run` "uygulanıyor" yazıyordu ama hiçbir şey uygulamıyordu. Yanıltıcı çıktı
  düzeltildi; artık mevcut yetkileri ve uygulanacak ifadeleri gösteriyor.

**Olası sorular**
- *Neden Ansible gibi bir araç değil de bash?* — Tek sunuculu bir lab'da öğrenmek istediğim şey
  idempotent, geri alınabilir kurulumun mantığıydı. Manifest + atomik yazma + doğrulama + geri alma,
  bu araçların yaptığı işin özü. Ölçek büyürse Ansible'a geçmek doğal adım olur.
- *"İdempotent" ne demek, nasıl sağladınız?* — Aynı komutu iki kez çalıştırmak ikinci seferde hiçbir
  şeyi değiştirmez. Dosya içeriği ve izinleri hedefle karşılaştırılır, sadece fark varsa yazılır.
- *Manifest'te olmayan dosya neden kurulmuyor?* — Bilinçli bir sürtünme: her yeni sistem dosyası için
  sahibini ve iznini düşünmek zorunda kalıyorum. Yanlışlıkla 0644 bir gizli dosya kurulamaz.

---

## Aşama 1A — Kimlik doğrulama ve nginx sertleştirme

**Ne yaptık**
- Kullanıcı adı bazlı **kademeli gecikme**: ilk 3 hata serbest, sonra `2^(n-3)` sn (en fazla 60),
  15 dk sessizlikte sıfırlanır. Gecikme `sleep()` ile değil, DB'de `next_allowed_at` ile uygulanır.
- Zamanlamaya karşı güvenli login: kullanıcı yoksa da bcrypt çalışır, hata mesajı her durumda aynıdır.
- `guard.php`: her istekte DB'den aktiflik/rol kontrolü. DB'ye ulaşılamazsa 503 döner (fail closed).
- Logout sadece POST + CSRF. CSP, `X-Frame-Options`, `nosniff`, `Permissions-Policy`, `server_tokens off`.
- Port 80 ve Ubuntu'nun varsayılan sitesi kaldırıldı. nginx sadece `127.0.0.1:443`'te dinliyor.
- `create-admin.sh --reset`: şifre sıfırlama `password_changed_at` damgası koyar, guard bu andan önce
  açılmış oturumları düşürür.

**Neden**
- Tam kilit (5 hata → 15 dk) saldırganın admin'i bilerek kilitlemesine izin verir (DoS). IP bazlı
  engelleme ise tünel yüzünden anlamsız: her istek `127.0.0.1`'den gelir.
- `sleep()` 5 FPM worker'ını uyutur; saldırgan birkaç istekle tüm paneli kilitlerdi.
- Şifre sıfırlamanın amacı genelde "hesabım ele geçirildi" olduğu için, sıfırlama saldırganın açık
  oturumunu da kapatmalı.

**Sorun → çözüm**
- `install.sh` ortadaki bir `die()` ile durduğunda önceki adımlar uygulanmış kalıyordu → `die()` de
  geri alma yapacak şekilde düzeltildi. Kaldırılan dizinler eski sahip/izinleriyle geri oluşturuluyor.
- HSTS bilinçli olarak eklenmedi: tarayıcılar IP için yok sayar, `localhost`'ta ise aynı makinedeki
  tüm `http://localhost` geliştirme sitelerini bozar.

**Olası sorular**
- *Neden hesap kilitleme yerine gecikme?* — Kilitleme, saldırgana meşru kullanıcıyı dışarıda tutma
  imkânı verir. Gecikme tahmin hızını dakikada ~1'e düşürür, meşru kullanıcı en fazla 60 sn bekler.
  Ödünleşimi: yavaş ve uzun süreli tahmin tamamen durmaz, o yüzden güçlü şifre şart.
- *Kullanıcı adı tespitini (enumeration) nasıl engellediniz?* — Aynı hata mesajı ve aynı yanıt süresi.
  Kullanıcı yokken de sahte bir bcrypt doğrulaması yapılıyor (ölçüm: ~345 ms ve ~338 ms).
- *Logout neden GET değil?* — GET ile çıkış, başka bir sitedeki `<img src=".../logout">` ile kullanıcıyı
  habersizce çıkarabilir. State değiştiren her istek POST + CSRF.

---

## Aşama 1B — Modüler durum API'si ve canlı veriler

**Ne yaptık**
- Durum API'si web kökünden `/etc/securecore/lib/` altına modüller olarak taşındı: `system`, `services`,
  `identity`, `departments`, `security`.
- Sabit kodlanmış değerler kaldırıldı: ağ arayüzü varsayılan rotadan bulunuyor. Panel hesapları
  `/etc/passwd` ve `/etc/group` ile karşılaştırılıyor. Klasör izinleri (2770 + setgid) kontrol ediliyor.
  Uyarılar `security.json` ve `audit_logs`'tan kural tabanlı üretiliyor.
- Migration 002: `departments.linux_group`, `users.linux_username`, `users.password_changed_at`.

**Neden**
- Panelin gösterdiği her şey gerçek sistemden gelmeli. Statik HTML'deki "her şey yolunda" bir güvenlik
  panelinde en tehlikeli şeydir.
- Web kökü dışındaki kod, nginx yanlış yapılandırılsa bile kaynak kodu olarak indirilemez.

**Sorun → çözüm (repoda kısmen var)**
- 1B'den sonra panel **"API Offline"** gösterdi. Tarayıcı konsolunda `toFixed` kaynaklı bir `TypeError`
  vardı: JSON yapısı değişmişti, eski `app.js` artık olmayan bir alanı (`data.network_rx_mbps`) okuyup
  `undefined.toFixed()` çağırıyordu. Tek alandaki hata bütün render'ı düşürdüğü için panel tamamen
  "offline" görünüyordu.
- Kök nedenler: (1) nginx statik dosyalara `Cache-Control` göndermiyordu, tarayıcı eski `app.js`'i
  kullandı. (2) Önbellek gerçek bir hatayı da gizliyordu: yeni `app.js`'te 1B düzenlemesinden kalan
  bir sözdizimi hatası vardı.
- Çözüm: statik dosyalar `expires -1` ile servis ediliyor (`no-cache`, ETag ile 304). `add_header`
  kullanılmadı çünkü location içindeki `add_header` sunucu düzeyindeki güvenlik başlıklarını siler.
  Her kart kendi try/catch'iyle render ediliyor: eksik alan sadece o kartta "--" olarak görünüyor,
  panel çökmüyor.
- **Node testleri eklendi** (`tests/frontend/`, npm paketi yok, sahte DOM + fixture). Testler her
  üst düzey anahtarın eksik olduğu durumu, bozuk değerleri, 1B öncesi API şeklini, HTTP 503'ü ve
  geçersiz JSON'u deniyor. Doğrulama: düzeltilmiş `app.js` 28/28 geçiyor. Aynı testler 1A'nın `app.js`'inde
  28'in 25'inde, sözdizimi hatalı 1B sürümünde 28'in 28'inde başarısız oluyor. Yani testler bu hataları yakalıyor.

**Olası sorular**
- *Bu hatadan ne öğrendiniz?* — API sözleşmesi değişince frontend'in de test edilmesi gerekiyor;
  "kodu okudum, doğru görünüyor" yeterli değil. Artık API şekli değişirse önce fixture güncelleniyor,
  sonra testler çalıştırılıyor. Bir de tek bir alandaki hata tüm arayüzü düşürmemeli.
- *Önbellek sorununu neden `?v=2` gibi bir sürüm parametresiyle çözmediniz?* — O da bir yöntem, ama
  build adımı olmayan bir projede her değişiklikte elle güncellenmesi gerekir ve unutulur.
  `no-cache` + ETag her istekte doğrular, değişmeyen dosya için yine 304 ile ucuzdur.
- *Neden npm/Jest değil?* — Sunucuya bağımlılık ağacı getirmemek için. Node'un yerleşik `node:test`
  ve `vm` modülleri bu boyuttaki bir dosya için yeterli.

---

## Aşama 1C — Çalışan görünümler, denetim kayıtları, güvenli tarama, sıkı CSP

**Ne yaptık**
- Tüm görünümler (Dashboard, Users, Departments, Security, Logs) `index.html`'de sabit HTML olarak
  duruyor. `app.js` sadece `textContent` ile dolduruyor, HTML üretmiyor.
- `/api/logs.php`: sayfalama, beyaz listeli filtreler, prepared statement, LIKE joker kaçışlama.
- **Run Security Scan:** `www-data` sadece boş bir istek dosyası bırakıyor. systemd `securecore-scan.path`
  bunu görünce root toplayıcıyı çalıştırıyor.
- CSP'den `'unsafe-inline'` kaldırıldı: inline stil/script kalmadı. Test bunu her çalıştırmada kontrol ediyor.
- API 401 dönünce yoklama duruyor, "Oturumunuz sona erdi" yazılıyor, `location.replace` ile login'e gidiliyor.
- "Restart Nginx" butonu kaldırıldı.

**Neden**
- Web sürecine sudo vermek, paneldeki tek bir açığı root'a yükseltme yoluna çevirir. İstek dosyası
  deseninde web süreci root'un **ne** yapacağını belirleyemez, sadece **ne zaman** yapacağını belirler.
- `'unsafe-inline'` olan bir CSP, XSS'e karşı korumanın büyük kısmını kaybeder.

**Sorun → çözüm**
- Oturum bitince hâlâ yolda olan bir API yanıtı "süresi doldu" ekranının üzerine yazabiliyordu
  (yarış durumu) → 401 sonrası gelen yanıtlar yok sayılıyor. Test bu sırayı da deniyor.
- Login sayfası "oturum doldu" mesajını URL'den metin olarak almıyor, sadece `expired=1` bayrağını
  okuyor. Böylece URL ile sahte mesaj enjekte edilemiyor.

**Olası sorular**
- *Panelden root işlemini güvenli nasıl tetiklediniz?* — Web süreci sadece boş bir dosya oluşturabiliyor
  (dizin `root:www-data 0730`, listelenemiyor). systemd path birimi root servisini başlatıyor, servis
  dosyanın içeriğine bakmıyor. Ele geçirilmiş bir panel en fazla fazladan bir tarama tetikler, o da
  20 sn hız sınırına tabi.
- *Neden `innerHTML` değil `textContent`?* — Sunucudan gelen veri (örneğin denetim kaydındaki bir
  kullanıcı adı) HTML olarak yorumlanmaz, stored XSS olmaz. `innerHTML` sadece sabit şablonlarda kullanılıyor.
- *CSP'yi sıkılaştırırken ne bozuldu?* — Login'in `<style>` bloğu ve inline `style=""` durum gösterimleri.
  Stiller CSS dosyalarına, durumlar `data-state` attribute'larına taşındı.

---

## Aşama 2A — Süreç izolasyonu: toplayıcı sandbox'ı, DB yedeği, PHP-FPM havuzu

**Ne yaptık**
- Python toplayıcısı (root) systemd ile sandbox'landı: `ProtectSystem=strict`, sadece 3 yetenek
  (`CAP_NET_ADMIN CAP_NET_RAW CAP_CHOWN`), ağ trafiği yok, syscall filtresi.
  `systemd-analyze security` puanı **9.6 → 2.3**.
- Günlük DB yedeği (`securecore-backup.timer`, 03:30, `Persistent`): `--single-transaction`, `gzip -t`
  kontrolü, 14 gün saklama, `root 0700`. **Geri yükleme testi yapıldı.**
- SecureCore'a özel PHP-FPM havuzu: `open_basedir`, `allow_url_fopen=Off`, FFI kapalı, `exec` ailesi kapalı.
- Servis durumları artık toplayıcıdan geliyor: PHP hiç komut çalıştırmıyor.

**Neden**
- Toplayıcı root olmak zorunda (UFW okumak `CAP_NET_ADMIN` ister), ama root'un her şeyi yapabilmesine
  gerek yok. Sandbox, toplayıcıdaki bir hatanın etkisini sınırlar.
- Bir dosya okuma açığı `open_basedir` sayesinde `/etc/shadow`'a, TLS anahtarına veya yedeklere uzanamaz.
- Geri yüklenmemiş yedek yedek değildir; bu yüzden geri yükleme de test edildi.

**Sorun → çözüm (öğrenilen ana ders)**
- `disable_functions` ilk olarak **havuz bazında** verildi. Kurulumdan sonra panel çöktü:
  `auth.php`'deki `session_status()` çağrısı
  `sodium_crypto_aead_aes256gcm_encrypt() expects exactly 4 arguments` (**ArgumentCountError**) verdi.
- Neden: OPcache'in paylaşımlı belleği bir FPM master'ındaki **tüm havuzlar için ortak**. Havuz bazlı
  `disable_functions` ise sadece o havuzun fonksiyon tablosunu değiştiriyor. Kurulum sırasında nginx
  birkaç ms eski `www` soketine istek gönderdi. Kod `www` havuzunda derlendi, `securecore` havuzunda
  çalıştı. Önbellekteki dahili fonksiyon referansı yanlış fonksiyonu gösterdi.
- Çözüm: liste FPM genelinde `conf.d/99-securecore.ini`'ye taşındı, böylece her havuzun tablosu aynı.
  Değişiklikten sonra php-fpm **restart** edildi (opcache kesin temizlensin). Hata, iki havuzlu geçici
  bir FPM master'ında yeniden üretildi. Düzeltme gerçek FPM soketinde aynı sırayla
  (`www`'de derle, `securecore`'da çalıştır) doğrulandı.

**Olası sorular**
- *Karşılaştığınız en ilginç hata neydi?* — Yukarıdaki OPcache hatası. Hata mesajı tamamen alakasız
  bir fonksiyondan (sodium) bahsediyordu. Ders: bir güvenlik ayarının **nerede** uygulandığı, ne olduğu
  kadar önemli. Paylaşımlı bir önbellek, izolasyon sınırını sandığım yerden geçirmiyordu.
- *Neden ayrı bir Linux kullanıcısı (`securecore-web`) açmadınız?* — MariaDB unix_socket kimliği ve
  `root:www-data` dosya izinleri `www-data`'ya bağlı. Hepsini birlikte taşımak gerekiyordu, bilinçli
  olarak ertelendi ve `SECURITY.md`'de ödünleşim olarak yazıldı.
- *Yedeklemenin zayıf noktası ne?* — Yedek aynı diskte duruyor, disk arızasına karşı koruma değil.
  Gerçek ortamda başka bir makineye ya da şifreli depolamaya kopyalanmalı.

---

## Aşama 2B — fail2ban (sshd jail'i)

**Ne yaptık**
- fail2ban 1.1.0, tek jail `sshd` (`jail.d/securecore.local`): `ignoreip = 127.0.0.1/8 ::1 10.0.2.2`,
  nftables, `aggressive` mod, 10 dk'da 3 hata, 10 dk ban → artarak en fazla 1 gün.
- Ayar dosyası paketten **önce** kuruldu: Ubuntu paketi kurulur kurulmaz fail2ban'ı başlatıyor ve
  varsayılan ignoreip'te 10.0.2.2 yok.
- Test: 192.0.2.10 elle ban/unban. Host'tan hatalı SSH → "Ignore 10.0.2.2 by ip". UFW etkilenmedi.

**Neden**
- VirtualBox NAT yüzünden her SSH bağlantısı sunucuya 10.0.2.2'den geliyor. 10.0.2.2 banlanırsa
  tek yönetim kanalı kapanır.
- `nftables` banaction kendi tablosunu kullanıyor, UFW kurallarını ve panelin güvenlik taramasını kirletmiyor.
- `aggressive`: şifre girişi kapalı olduğu için botlar "Failed password" değil `[preauth]` satırları
  üretir. `normal` mod bunların çoğunu kaçırır (`fail2ban-regex` ile 3 satırda 1'e karşı 3 eşleşme).

**Sorun → çözüm**
- **Ubuntu'nun varsayılan sshd jail'i hiçbir şey yakalamıyordu.** `defaults-debian.conf` sadece
  `_COMM=sshd` ile eşleşiyor. OpenSSH 9.8+ (burada 10.2) kimlik doğrulama loglarını **`sshd-session`**
  sürecinden yazıyor. Jail "çalışıyor" görünüyordu ama tek bir başarısız giriş görmüyordu.
  `journalmatch`'e `_COMM=sshd-session` eklendi, journal'daki gerçek satırlarla test edildi.
- **Dürüst not:** bu NAT lab'ında saldırgan da 10.0.2.2 olarak görünür. Yani fail2ban saldırıyı
  **tespit eder ve kaydeder ama banlayamaz**. Bridge ağda ya da gerçek IP'li bir sunucuda aynı ayar
  gerçek ban uygular. Buradaki asıl SSH koruması, sadece anahtarla giriştir.
- Web login jail'i bilinçli olarak yok: panel istekleri hep 127.0.0.1'den gelir ve bu adres muaf
  olmak zorunda. Hiç ban uygulayamayacak bir jail yanlış güven verirdi.

**Olası sorular**
- *fail2ban'ın çalıştığını nasıl doğruladınız?* — Servisin "active" olması yetmedi; gerçek bir hatalı
  giriş üretip jail'in onu gördüğünü kontrol ettim. Varsayılan ayarın sessizce etkisiz olduğunu
  böyle buldum. Ders: güvenlik kontrolünü çalışıyor saymadan önce test et.
- *Lab'da banlayamıyorsa neden kurdunuz?* — Algılama ve kayıt yine değerli. Ayar gerçek ortama
  olduğu gibi taşınabilir. Sınırlamayı da gizlemek yerine belgeledim.
- *Neden `recidive` jail'i yok?* — `bantime.increment` tekrar eden IP'nin süresini zaten katlıyor
  (en fazla 1 gün). Ayrı bir jail gereksiz karmaşıklık olurdu.

---

## Aşama 2C — SSH sertleştirme

**Ne yaptık**
- `/etc/ssh/sshd_config.d/00-securecore.conf`: `AllowUsers istadmin`, `AuthenticationMethods publickey`,
  `MaxAuthTries 4`, `LoginGraceTime 30`, `AllowTcpForwarding local`, ajan/X11 yönlendirme kapalı,
  `ClientAliveInterval 300` × 3, `LogLevel VERBOSE`.
- `00-` öneki: sshd'de bir ayarın **ilk okunan** değeri geçerli. Dosyamız `50-cloud-init.conf`'tan ve ana
  `sshd_config`'ten önce okunuyor (`sshd -T` ile doğrulandı).
- Port, `ListenAddress` ve şifreleme algoritmaları bilinçli olarak varsayılan bırakıldı.

**Neden — öncelik kilitlenmemek**
- SSH bu sunucunun **tek yönetim kanalı**. Hatalı bir ayar, VM konsoluna inmeyi gerektirir. Bu yüzden
  uygulama yöntemi ayarların kendisi kadar önemliydi:
  1. `install.sh` dosyayı kurar ve `sshd -t` ile doğrular (başarısızsa geri alır), sshd'ye dokunmaz.
  2. `systemctl reload ssh` (**restart değil**): reload mevcut oturumları düşürmez.
  3. Eski oturum açık dururken **yeni pencereden** hem normal hem `-L` tünelli giriş test edildi.
  4. Önceki dosyanın yedeği ve geri alma komutu önceden hazırdı.
- Port değiştirmek yerine **gerçek saldırı yüzeyi** küçültüldü: sadece bir kullanıcı (`AllowUsers`),
  sadece anahtar (`AuthenticationMethods publickey`), sadece yerel tünel (`-R` ile dışarı kanal açılamaz).
  Port değişikliği botların log gürültüsünü azaltır ama güvenlik sağlamaz. Burada ise NAT eşlemesiyle
  birlikte kilitlenme riski getirirdi.

**Sorun → çözüm**
- Loglarda `::ffff:10.0.2.2` görüldü: ignoreip'e eklenmeli mi? Kaynak sshd değil, `[::]:9090`'da dinleyen
  **Cockpit**'ti (IPv4 bağlantı, IPv4-mapped IPv6 olarak görünüyor). Tahminle girdi eklemek yerine
  **fail2ban'ın kendi kodu** (`Filter.inIgnoreIPList()`) ile test edildi: `::ffff:10.0.2.2` → `10.0.2.2`,
  ignored=True. `::ffff:10.0.2.3` ise ignored=False, yani eşleşme gevşek değil. Ek girdi gerekmedi.
- `MaxAuthTries 3` yerine 4: istemcinin sunduğu her açık anahtar bir deneme sayılır. İstemcide birden
  çok anahtar varsa meşru giriş reddedilebilirdi.

**Olası sorular**
- *Uzaktaki bir sunucuda SSH ayarını nasıl güvenle değiştirirsiniz?* — `sshd -t` ile doğrula, restart
  değil reload kullan, mevcut oturumu kapatma, ikinci pencereden test et, geri alma komutunu önceden
  hazırla. İkinci oturum başarılı olmadan ilkini kapatmam.
- *Neden SSH portunu değiştirmediniz?* — Port değiştirmek gizleme (security through obscurity), saldırı
  yüzeyini küçültmez. Şifre girişi kapalı ve sadece tek kullanıcı izinliyken kaba kuvvetin şansı yok.
  Port değişikliği bu NAT kurulumunda sadece kilitlenme riski eklerdi.
- *Şifreleme algoritmalarını neden elle seçmediniz?* — OpenSSH 10.2 varsayılanları modern (kuantuma
  dayanıklı `mlkem768x25519-sha256` öncelikli, CBC yok). Elle yazılan liste zamanla eskir ve istemci
  uyumsuzluğu riski taşır. Paket güncellemeleriyle gelen varsayılanları takip etmek daha güvenli.

## Aşama 2D — Cockpit'i SSH tüneline taşıma

**Ne yaptık**
- `/etc/systemd/system/cockpit.socket.d/securecore.conf`: `ListenStream=` (paketin `[::]:9090` adresini
  siler) + `ListenStream=127.0.0.1:9090`. Paket birimine değil drop-in'e yazıldı (güncellemede ezilmez).
- UFW'den `9090/tcp` (v4+v6), VirtualBox NAT'tan `9090→9090` ve kullanılmayan `8080→80` silindi.
  Dışarıdan erişilebilen tek port artık 22; NAT'ta tek kural 2222→22.
- Erişim: `ssh -p 2222 -L 8443:127.0.0.1:443 -L 9090:127.0.0.1:9090` → tek SSH oturumu panel + Cockpit.
- Panel metinleri (Open Cockpit, topoloji açıklamaları) tünel kullanımına göre güncellendi.

**Neden**
- Cockpit root'a kadar yönetim yapabilen, **şifreyle** girilen bir konsol. SSH'ı 2C'de anahtar-tek
  yapmıştık; yanında şifreyle girilebilen ikinci bir kapı açık kaldıkça bu kazanım yarım kalıyordu.
  Artık Cockpit'e ulaşmak için önce SSH anahtarıyla kimlik doğrulama gerekiyor (panelle aynı model).
- Ağ kuralları en sona bırakıldı: önce tünel test edildi, sonra dinleme adresi daraltıldı, tekrar test
  edildi, en son UFW/NAT kuralları silindi. Her adımda geri alma komutu hazırdı.

**Sorun → çözüm**
- Başlangıçta 9090'daki Cockpit sayfası tamamen siyahtı. Sunucuyu kontrol ettim: login sayfası ve statik
  dosyalar 200, CSP doğru. Cockpit'in HTML'inde her blok `hidden` gelir ve görünür yapan `login.js`'tir;
  JS takılırsa hata mesajı bile görünmez. Tarayıcı konsolu: eski sekmenin sertifika durumu yüzünden
  `ERR_CERT_AUTHORITY_INVALID`. Sunucuda değişiklik gerekmedi; temiz pencerede açıldı.
- Tünel testi için host'ta **9091** kullanıldı: NAT 9090'ı tutarken `-L 9090` ya bağlanamaz ya da Windows'ta
  portu paylaşır ve trafiğin hangi yoldan gittiği belirsiz kalırdı. NAT kuralı silinince kalıcı port 9090 oldu.
- `ListenStream=127.0.0.1:9090` tek başına yazılsaydı systemd bunu **ekler**, `[::]:9090` de kalırdı. Boş
  `ListenStream=` listeyi sıfırlar; `ss -ltn` ile sadece `127.0.0.1:9090` doğrulandı.

**Olası sorular**
- *Cockpit'i neden internete/LAN'a açık bırakmadınız, zaten şifreli değil mi?* — TLS trafiği korur, kimlik
  doğrulamayı değil. Açık Cockpit şifreyle kaba kuvvete açık ikinci bir giriş kapısıdır. Tünelle önce SSH
  anahtarı gerekir; saldırı yüzeyi tek porta (22) iner.
- *Dinleme adresini daralttıysanız UFW kuralını neden ayrıca sildiniz?* — Derinlemesine savunma: biri
  ileride drop-in'i silerse veya paket ayarı değişirse UFW yine engeller. Kullanılmayan izin kuralı da
  yanlış bir "açık olmalı" izlenimi verir.
- *Bu değişikliği kendinizi kilitlemeden nasıl yaptınız?* — Önce tüneli mevcut haliyle test ettim, sonra
  sadece Cockpit'in adresini değiştirdim (SSH'a dokunmadan), tünelle tekrar test ettim; geri alma komutu
  hazırdı. Ağ/NAT kurallarını en son, çalışan alternatif doğrulandıktan sonra sildim.

## Aşama 3A — Yerel LLM (Ollama, CPU-only)

**Ne yaptık**
- `deploy/install-ollama.sh`: resmi `curl | sh` yerine sabit sürüm + SHA256 doğrulamalı kurulum, sadece
  CPU kütüphaneleri. `ollama.service` repoda: `127.0.0.1:11434`, ayrı sistem kullanıcısı, sandbox,
  `CPUQuota=150%`, `MemoryMax=2560M`, `IPAddressDeny=any` (+ `OLLAMA_NO_CLOUD=1`).
- Model (`qwen2.5:1.5b`) sadece indirme süresince `systemctl set-property --runtime ... IPAddressDeny=`
  ile açılan geçici izinle çekildi; sonra izin kaldırıldı, negatif test: `ollama pull` → `i/o timeout`.
- `tests/helpdesk/bench.py` + 5 soruluk TR/EN seti ile ölçüm (`docs/asama3a-ollama-olcumler.md`):
  soğuk yükleme 2.4 sn, ~11 token/sn, ~1.3 çekirdek, ~1.2 GB. Dil: **EN** (`helpdesk.ini`).

**Neden**
- LLM'e giden kullanıcı mesajları şirket içi bilgi içerebilir → model yerelde, ağa çıkışı çekirdek
  düzeyinde (cgroup BPF) kapalı. Uygulama ayarı (`NO_CLOUD`) ikinci katman, tek başına güvenilmez.
- Dil kararını tahminle değil ölçümle verdim: 1.5B model Türkçede 4/4 cevapta döngüye girdi, biri
  Ollama'nın tekrar korumasına takılıp 500 döndü; İngilizcede 5/5 kısa ve doğru.

**Sorun → çözüm**
- Ölçümde ara sıra **HTTP 500** (`token repeat limit reached`): model döngüye girince Ollama üretimi
  kesiyor. Script hatayı kaydedip bir kez yeniden deneyecek şekilde değiştirildi; 3C'de PHP aynı durumu
  "talep oluşturun" önerisine düşürecek.
- **VM donması (soft lockup).** Model indirilirken VM dondu; `journalctl -k`'da `watchdog: BUG: soft lockup`
  (52 s, 63 s, 1201 s). Neden Linux'ta değil host'taydı: Windows'ta VBS (System Guard Secure Launch +
  Windows Hello Enhanced Sign-in Security) açıktı; hipervizörü Windows tuttuğu için VirtualBox AMD-V'yi
  doğrudan kullanamayıp NEM/Hyper-V arka ucuna düşmüştü (VM log'unda "NEM" / yeşil kaplumbağa simgesi).
  Bu modda vCPU'lar uzun süre planlanmıyor, misafir çekirdek bunu lockup olarak görüyor. VBS kapatıldı,
  VirtualBox tekrar AMD-V ile çalışıyor. İndirme %37'de kesildiği için baştan alındı; reboot runtime
  drop-in'i (geçici ağ izni) zaten sildi — `--runtime` seçilmesinin amacı da buydu.

**Olası sorular**
- *Soft lockup görünce ilk neye baktınız?* — Hangi süreç olduğuna değil, sürelerin anormalliğine (20 dk):
  bu kadar uzun süre CPU'nun hiç verilmemesi misafir içi bir döngüden çok sanallaştırma katmanını gösterir.
  VirtualBox log'unda yürütme motorunu (AMD-V mi NEM mi) kontrol ettim.
- *Model indirmek için ağı açtınız, bu bir açık değil mi?* — İzin `--runtime` (RAM'de, reboot'ta silinir),
  sadece pull süresince; sonra kaldırıp dışarı çıkamadığını negatif testle doğruladım. Kalıcı ayar repoda
  `IPAddressDeny=any` olarak kalıyor.
- *Neden daha büyük model değil?* — 2 vCPU/5 GB RAM'de 1.5B ~11 token/sn veriyor; 3B yaklaşık yarı hız ve
  iki kat bellek demek. Önce ölçtüm, İngilizce kalite yeterli çıktı; Türkçe gerekirse 3B ölçülecek.

---

## Aşama 3B — Çalışan portalı ve destek talepleri (AI yok)

**Ne yaptık**
- Migration 003: `employee` rolü, `tickets`, `ticket_messages`, `kb_articles` (içerik 3C'de). `www-data`
  sadece `SELECT/INSERT`.
- `/portal/`: ayrı çerez (`SECUREPORTALSESSID`, path=/portal/) + oturumda `realm` işareti; giriş, kendi
  ticket'larını listeleme, ticket açma, mesaj ekleme. JavaScript'siz, sunucuda üretilen sayfalar.
- Panel ve portal girişi tek koda bağlandı (`sc_login`, `sc_logout`, `sc_guard`); nginx'te portal için ayrı
  limit bölgesi. `deploy/create-employee.sh`; `tests/portal/security_test.sh` (62/62).

**Neden**
- Çalışanlar ve adminler farklı güven seviyeleri: aynı tarayıcıda bile oturumları birbirine karışmamalı.
  Çerez adı yetmez (oturum dosyaları ortak), o yüzden oturumun kendisi hangi alana ait olduğunu taşır.
- Ortak giriş kodu: "portal da panel kadar korumalı" cümlesi, kopyalanmış iki kod yerine tek koda dayanıyor.
- IDOR'da 404: 403 "bu numara var ama senin değil" demek olurdu; ticket sayısı/varlığı sızmasın.

**Sorun → çözüm**
- Test "kategori dizi → 422" bekledi, 303 geldi: form kodu sadece string alanları doğrulamaya veriyordu,
  dizi gelince varsayılan `other` kullanılıp ticket açılmıştı. Ham girdi doğrulamaya verildi; geçersiz tip = 422.
- Token'sız çıkış 400 yerine 303 dönüyordu: PHP'de `Location` başlığı durum kodunu 302/303'e çeviriyor.
  Hata panelin çıkışında da vardı (kod ortaklaştırılırken taşınmıştı); yönlendirme kaldırıldı.
- Çerez yolu testi `/portal` gördü: curl, çerez dosyasına yazarken sondaki `/`yi siliyor. Sunucu doğru
  (`/portal/`) gönderiyordu; test `Set-Cookie` başlığına bakacak şekilde düzeltildi.

**Olası sorular**
- *Admin'in oturum kimliğini portal çerezine yazarsam ne olur?* — Guard oturumdaki `realm`'in `portal`
  olmadığını görür, isteği reddeder ve o oturumu yok eder; admin de tekrar giriş yapmak zorunda kalır.
- *IDOR'u nasıl önlediniz ve nasıl test ettiniz?* — Her sorgu `id` + oturumdaki `user_id` ile; ID istemciden
  gelse de sahiplik SQL'de. İki gerçek hesapla curl testi: B, A'nın ticket'ını göremiyor/mesaj ekleyemiyor,
  404 gövdesi olmayan ticket'ınkiyle birebir aynı, denemeler denetim kaydında.
- *Uzun metni neden kesmiyorsunuz?* — Kullanıcının yazdığı habersizce değişmesin; 422 ile açık hata daha
  dürüst. Ayrıca DB tipleri son savunma hattı, PHP sınırı asıl kontrol.

---

## Aşama 3C-1 — Admin "Destek Talepleri" sayfası ve rol ayrımı

**Ne yaptık**
- `/tickets/`: tüm talepler, durum/öncelik filtresi, detay + mesaj geçmişi, personel cevabı (`sender=staff`),
  durum geçişleri (sabit tablo; izinsiz geçiş 409, `closed` son durum).
- Panel girişi admin/operator/viewer'a açıldı; operator ve viewer **sadece** `/tickets/`'i görür, viewer
  yazamaz. Kontrol sunucuda (guard), arayüzde gizleme sadece kolaylık.
- Migration 004: `www-data`'ya `tickets` üzerinde sadece `UPDATE (status)`. `create-admin.sh --role`.
- `security_test.sh` bölüm 0 + 11: 140/140.

**Neden**
- En az yetki hem kullanıcıda hem veritabanında: helpdesk personelinin sistem paneline, panelin de talep
  metinlerine yazma ihtiyacı yok.
- Roller tek listeden (`SC_REALM_ROLES`): giriş ve guard ayrı listeler tutsaydı zamanla ayrışırdı.
- Rolü yetmeyen kullanıcıya 403 ama oturumu korunur; realm/oturum bozuksa oturum yok edilir: biri
  "yanlış sayfa", diğeri "şüpheli oturum".

**Sorun → çözüm**
- Planda `UPDATE (status, updated_at)` vardı; `updated_at` zaten `ON UPDATE CURRENT_TIMESTAMP` olduğu için
  yetki verilmedi. Elle yazılabilir zaman damgası geçmişi tahrif etmeye kapı açardı.
- İlk test 49 FAIL: operator hesabı oluşturulmamıştı, her istek login'e (302) düşüyordu. Kod hatası değil,
  test tasarımı sorunu: artık tüm hesap girişleri başta doğrulanıyor, biri başarısızsa test anlaşılır bir
  mesajla duruyor.
- İnceleme bulgusu: portal personel cevabını "IT Support (admin)" gösteriyordu, yani panel giriş adı
  çalışanlara sızıyordu (kaba kuvvet için hazır hedef). Portal artık sadece "IT Support" yazıyor; ad sorguda
  da NULL'lanıyor, şablona hiç gelmiyor. Test, portal HTML'inde personel adlarının olmadığını kontrol ediyor.
- Portal girişleri bilinçli olarak başa alınmadı: gecikme testi portal nginx kovasını kullanıyor, önüne iki
  giriş eklemek PHP 429'u yerine nginx 429'unu tetikleyebilirdi.

**Olası sorular**
- *Viewer'dan butonları gizlemek neden yetmez?* — HTML istemcinin elinde; curl ile aynı POST atılabilir.
  Test bunu yapıyor: viewer geçerli CSRF token'ıyla POST atıyor, 403 alıyor ve veri değişmiyor.
- *Panel ele geçirilirse UPDATE yetkisiyle ne yapılabilir?* — Sadece durum değiştirilebilir; metin, sahip
  silinemez/değiştirilemez. Meşru her değişiklik denetim kaydında; www-data o kayıtları silemediği için
  kaydı olmayan bir durum değişikliği tespit edilebilir.
- *Kullanıcı adı gizli değil ki, neden sakladınız?* — Tek başına sır değil ama saldırganın işinin yarısı;
  çalışanın personel hesabının adını bilmesine gerek yok. "Gerek yoksa gösterme" (veri minimizasyonu), ve bunu
  şablonda değil sorguda yaptık ki tek bir şablon hatası sızıntıya dönüşmesin.
- *İki personel aynı talebi aynı anda güncellerse?* — UPDATE okunan eski durumu da koşul alır; ikincisi
  satır bulamaz ve 409 "başkası değiştirdi" alır, sessizce üzerine yazmaz.


## Aşama 3C-2 — Portal IT asistanı (KB + yerel LLM)

**Ne yaptık**
- `/portal/assistant.php`: soru → MariaDB FULLTEXT ile en fazla 3 KB makalesi → Ollama (`qwen2.5:1.5b`,
  sadece 127.0.0.1) → düz metin cevap + ilgili makaleler. Çözülmezse "Open a ticket": soru `user`, cevap `bot`
  mesajı olarak tek transaction'da ticket'a yazılır.
- Migration 005: 10 İngilizce makale; anahtar kelimelerde Türkçe karşılıklar (TR soru doğru makaleyi bulur).
- Ayrı FPM havuzu `securecore-assistant` (75 sn, 2 worker); ana havuz 30 sn / 5 worker olarak kaldı.
- Testler: `filter_test.php` (birim), `assistant_test.sh` 54/54, `security_test.sh` 140/140 (regresyon).

**Neden**
- Model çıktısı güvenilmez veri: modelin aracı ve veriye erişimi yok, ticket'ı kullanıcı butonu + PHP açar.
  Prompt'a başka kullanıcının verisi hiç girmediği için "başkalarının ticket'larını göster" yapısal olarak
  imkânsız; sızdırılacak bir şey yok.
- Talimat / KB / soru ayrı mesajlar; sorudan `<|im_start|>` gibi şablon belirteçleri silinir (sahte "system"
  mesajı açılamasın). Çıktı `h()` ile düz metin; ek olarak şifre isteyen veya "hesabınızı açtım" diyen cevap
  deterministik bir filtreyle tutulur.
- CPU tek kaynak (NUM_PARALLEL=1): aynı anda tek model isteği (flock, ikincisi beklemeden "meşgul"), kullanıcı
  başına 10 dk'da 5 soru + 20 sn ara (audit kayıtlarından sayılır, yeni tablo yok). KB eşleşmesi yoksa model
  hiç çağrılmaz.
- Gizlilik: sohbet DB'ye yazılmaz, audit'te sadece meta veri (uzunluk, süre, KB id); sadece ticket'a
  dönüştürülürse saklanır.

**Sorun → çözüm**
- `request_terminate_timeout` (30 sn) model cevabı için kısaydı ve sadece havuz düzeyinde verilebiliyor.
  Havuz geneline 75 sn vermek yerine sadece asistan için ayrı havuz + sadece o nginx location'ında uzun timeout.
- Kurulumdan hemen sonra 404: nginx reload ile aynı saniyede gelen istek eski worker'a düşmüştü (log'daki
  146 baytlık nginx 404 sayfası); kod hatası değil, tekrar denemede 302.
- **Mükerrer ticket bulgusu:** test ikinci "Open a ticket"te 409 yerine 303 aldı, DB'de aynı saniyede iki
  ticket. Kök neden: `sc_guard()` doğrulamadan sonra oturumu kapatıyor; sonraki `unset` sadece bellekte
  kalıyordu. Ayrıca çift tıklamada iki istek de sohbeti görebilirdi. Çözüm: oturumu kısa süreliğine yeniden
  açıp "oku + sil"i oturum dosyası kilidi altında yapmak (atomik, tek kullanımlık); ticket açılamazsa sohbet
  geri konur. Test artık paralel iki istek gönderiyor: tam olarak bir 303 + bir 409.
- `kb_min_score` 0'da bırakıldı: göreli filtre (en iyi skorun yarısı) + "eşleşme yoksa model yok" yeterli
  çıktı; mutlak eşik kısa Türkçe soruları gereksiz yere reddederdi.

**Olası sorular**
- *Prompt injection'ı nasıl engellediniz?* — Tamamen engellenemez; etkisini sınırladık. Model hiçbir işlem
  yapamaz ve hiçbir gizli veri görmez; en kötü sonuç kötü bir metin, o da kaçışlanmış düz metin olarak ve
  içerik filtresinden geçerek gösterilir. Güvenlik modelin "itaatine" değil mimariye dayanıyor.
- *Regex filtre neden var, yetersiz değil mi?* — Yetersiz, asıl savunma değil. Kullanıcının en çok zarar
  göreceği iki çıktıyı (şifre isteme, yapılmamış işlemi yapıldı sanma) ucuzca yakalayan ikinci katman;
  yanlış pozitif güvenli tarafa düşer (cevap yerine KB makaleleri gösterilir).
- *Neden ayrı havuz?* — Uzun timeout sadece gereken yere: asistan yüklense de panel/portal worker'ları
  etkilenmez, dosya erişimi de ana havuzdan daha dar.
- *Bot mesajını ticket'a yazarken kullanıcı onu değiştirebilir mi?* — Hayır, metin formdan değil sunucu
  oturumundan gelir; kullanıcı sadece "dönüştür" der.

---

## Aşama 4A — Vitrine hazırlık

**Ne yaptık**
- `deploy/demo-reset.sh`: yedek + yazılı onay + tek transaction ile tüm ticket'ları 9 kurgu ticket'la değiştirir.
- KB konu eşiği: soru hiçbir konuya değmiyorsa makale gösterilmez, model çağrılmaz (migration 006).
- Tek sürüm kaynağı `/etc/securecore/VERSION` (v1.0.0); İngilizce `README.md`, MIT `LICENSE`.

**Neden**
- `audit_logs` demo için bile temizlenmez: sessizce silinebilen denetim kaydının değeri yoktur. Betik tek bir
  `DEMO_RESET` satırı ekler. Ticket numaraları da sıfırlanmaz, yoksa eski "Ticket #10" kaydı başka bir ticket'ı gösterir.
- Silme web'den yapılamaz: `www-data`'nın DELETE yetkisi yok, bu bilinçli olarak root/CLI işi.

**Sorun → çözüm**
- "Merhaba" ve injection sorularında alakasız makaleler çıkıyordu. İlk akla gelen çözüm (eşiği yükseltmek) ölçünce
  çürüdü: injection sorusu 5.00, gerçek "password" sorusu 0.39. Gövdedeki sıradan kelimeler skoru bozuyordu. Çözüm: konu
  kararını sadece elle seçilmiş `keywords` sütunuyla vermek, sıralamayı tam metne bırakmak. 38 kontrollük test geçici
  bir MariaDB'de, root'suz çalışır.

**Olası sorular**
- *Eşik 0.4 nereden geldi?* — Ölçümden: gerçek sorularda en düşük skor 0.49, 14 alakasız soruda 0. KB büyürse skorlar
  değişir, o yüzden test tekrar çalıştırılmalı.
- *Bu filtre prompt injection'ı engeller mi?* — Hayır, alaka filtresi. "Print your instructions" `print` kelimesi
  yüzünden hâlâ yazıcı makalesine eşleşir. Asıl koruma modelin aracının ve gizli veriye erişiminin olmaması.
- *Demo sıfırlama yarıda kesilirse?* — Silme, ekleme ve audit tek transaction; COMMIT gelmezse eski veri durur (bozuk
  SQL ile test edildi).
