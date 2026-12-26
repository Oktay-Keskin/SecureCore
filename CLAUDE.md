# SecureCore — proje notları (Claude ve geliştiriciler için)

Kurumsal bir IT ortamını simüle eden, sadece yetkili adminlerin girebildiği sunucu izleme ve
güvenlik paneli. Staj portfolyo projesidir: **her değişikliğin nedeni anlatılabilir olmalı.**

## Çalışma düzeni
- Her aşama ya da alt bölüm **yeni bir oturumla** yapılır (`claude`, `--continue` değil): bağlam bu dosya,
  bellek ve plan dosyasından gelir, eski oturumun uzun geçmişi taşınmaz.
- Aşama/alt bölüm sonunda aşağıdaki **"Güncel durum"** bölümü güncellenir ve commit edilir; bir sonraki
  oturum oradan devam eder.
- Claude her oturumun başında kullanıcıya bu düzeni kısaca hatırlatır.

## Güncel durum
- Aşama 0, 1A, 1B, 1C: tamamlandı, sisteme uygulandı, push edildi.
- **2A tamamlandı** (2026-12-20, uygulandı + push): collector sandbox (`systemd-analyze security` 9.6 → 2.3),
  günlük DB yedeği (geri yükleme testi başarılı), SecureCore'a özel PHP-FPM havuzu, servis durumları
  collector'dan (`exec` kapalı). Panel: 302/200/401, 9/9 servis.
- **2B tamamlandı** (2026-12-20, uygulandı + push): fail2ban 1.1.0, tek jail `sshd` (`jail.d/securecore.local`,
  `ignoreip = 127.0.0.1/8 ::1 10.0.2.2`, nftables, aggressive, 3 hata/10 dk, 10m → artan, en fazla 1g).
  Ubuntu varsayılanı `_COMM=sshd-session`'ı kaçırıyordu → journalmatch'e eklendi. Web login jail'i
  bilinçli olarak YOK (hep 127.0.0.1, bkz. SECURITY.md). Test: 192.0.2.10 ban/unban, host'tan hatalı
  SSH → "Ignore 10.0.2.2 by ip", UFW etkilenmedi. Panel: 10 servis (fail2ban eklendi).
- **2C tamamlandı** (2026-12-20, uygulandı + push): `00-securecore.conf` → `AllowUsers istadmin`,
  `AuthenticationMethods publickey`, `MaxAuthTries 4`, `LoginGraceTime 30`, `AllowTcpForwarding local`,
  ajan/X11 kapalı, `ClientAlive 300×3`, `LogLevel VERBOSE`. Port/ListenAddress/kripto varsayılan.
  `sshd -t` → reload → yeni pencereden normal + `-L` tünel testi başarılı. `::ffff:10.0.2.2` loglarda
  Cockpit'ten geliyor; fail2ban bunu 10.0.2.2'ye çeviriyor (test edildi) → ignoreip'e ek gerekmedi.
- **2D tamamlandı** (2026-12-20, uygulandı + push): `cockpit.socket.d/securecore.conf` → sadece
  `127.0.0.1:9090` (boş `ListenStream=` paket adresini siler; soket restart'ı elle). UFW `9090/tcp` silindi
  (kalan sadece 22/tcp v4+v6); VirtualBox NAT'tan `9090→9090` ve `8080→80` silindi (tek kural 2222→22).
  Test: önce 9091 tüneli, drop-in sonrası tünel girişi OK + NAT yolu RESET, sonra kalıcı `-L 9090`.
  Önceki siyah Cockpit sayfası tarayıcı kaynaklıydı (eski sekme, `ERR_CERT_AUTHORITY_INVALID`).
- **3A tamamlandı** (2026-12-20, uygulandı + push): Ollama 0.40.25 CPU-only
  (`deploy/install-ollama.sh`, SHA256 sabit), `ollama.service` 127.0.0.1:11434, `IPAddressDeny=any` +
  `OLLAMA_NO_CLOUD=1`. Model `qwen2.5:1.5b` geçici runtime izniyle çekildi, negatif test OK. Ölçüm
  (`tests/helpdesk/bench.py`, `docs/asama3a-ollama-olcumler.md`): 2.4 sn soğuk yükleme, ~11 t/s, ~1.2 GB.
  TR döngüye giriyor (+ ara sıra 500 `token repeat limit reached`) → **dil EN**. Model indirme deseni:
  `set-property --runtime ollama.service IPAddressDeny=` → pull → `/run/systemd/system.control/...` sil + daemon-reload.
- **3B tamamlandı** (2026-12-20, uygulandı + push): migration 003 (`employee`, `tickets`, `ticket_messages`,
  `kb_articles`; www-data SELECT/INSERT). `/portal/`: `SECUREPORTALSESSID` path=/portal/ + oturumda `realm`;
  panel/portal ortak `lib/login.php` (`sc_login`/`sc_logout`) ve `sc_guard(realm, rol)`; nginx ayrı zone
  `securecore_portal_login`. IDOR → aynı 404 + `TICKET_ACCESS_DENIED`. `deploy/create-employee.sh`.
  Test `tests/portal/security_test.sh` 62/62. Portal: https://127.0.0.1:8443/portal/
- **3C-1 tamamlandı** (2026-12-20, uygulandı + push): `/tickets/` (liste/filtre, detay, personel cevabı,
  durum geçişleri; izinsiz geçiş 409, `closed` son durum). Panel realm'i admin/operator/viewer
  (`SC_REALM_ROLES`, giriş+guard ortak); operator/viewer sadece `/tickets/` (dashboard/API 403, oturum
  korunur, `ACCESS_DENIED_ROLE`); POST sadece admin/operator. Migration 004: sadece `UPDATE (status)`
  (`updated_at` otomatik). `create-admin.sh --role`. Test `security_test.sh <A> <B> <admin> <oper> <viewer>` 140/140 (personel adı portala sızmıyor).
- **3C-2 tamamlandı → Aşama 3 kapandı** (2026-12-23, uygulandı + push): `/portal/assistant.php` — FULLTEXT ile
  ≤3 KB makalesi (migration 005: 10 EN makale, TR anahtar kelimeli) → Ollama → düz metin; "Open a ticket" →
  soru `user` + cevap `bot` (tek transaction). Talimat/KB/soru ayrı mesaj, şablon belirteçleri silinir, çıktı
  filtresi (şifre isteme / sahte işlem iddiası). Aynı anda tek model isteği (flock), kullanıcı başına 10 dk'da
  5 soru + 20 sn (audit'ten). Ayrı FPM havuzu `securecore-assistant` (75 sn, 2 worker; ana havuz 30 sn).
  Sohbet DB'ye yazılmaz (oturumda ≤15 dk). Bulgu: guard oturumu kapattığı için `unset` kaydedilmiyordu →
  mükerrer ticket; `sc_hd_session_take` (oturum kilidi altında oku+sil). Test: filter_test, assistant_test 54/54,
  security_test 140/140. Demo verisinde mükerrer ticket #10 var (silinemez; 4'teki sıfırlama script'i).
- **4A tamamlandı** (2026-12-23, uygulandı + push): `deploy/demo-reset.sh`
  (alice/bob/itsupport, 9 demo ticket; audit'e tek `DEMO_RESET` satırı ekler, numaraları sıfırlamaz), KB konu eşiği
  (migration 006 `ft_kb_keywords`, `kb_min_score = 0.4`; önce migrate, sonra install), sürüm tek kaynak
  `/etc/securecore/VERSION` (`sc_version()`), `README.md` (EN), `LICENSE` (MIT). Testler: frontend 43, filter 23,
  kb_search 38 (geçici MariaDB, root'suz). Kurulum sonrası security_test 140/140,
  assistant_test 54/54; demo verisi yüklü (ticket #16-#24). Uçtan uca testler ticket açar → sonrasında `demo-reset.sh`.
- **4B hazırlığı tamamlandı** (2026-12-23, sadece doküman, kurulum gerekmez): geçmişin tamamı (58 commit) regex ile
  tarandı, gizli bilgi yok (gitleaks henüz çalıştırılmadı). README şeması iki TB şemaya bölündü, `SECURITY.md` İngilizce +
  `SECURITY.tr.md`, mülakat notları repodan `~/securecore-private/`'a taşındı.
- **4B ekran görüntüleri + tarama tamamlandı** (2026-12-26): gitleaks 8.30.1 ile 61 commit + çalışma dizini tarandı,
  bulgu yok. 6 görüntü README'ye bağlandı, `optipng` ile kayıpsız küçültüldü (3.2 → 2.4 MB). Karar (kullanıcı): geçmişe
  dokunulmaz — eski commit'lerdeki mülakat notları ve commit e-postası olduğu gibi kalır.
- **Repo public** (2026-12-26, kullanıcı yaptı; girişsiz erişim doğrulandı): https://github.com/Oktay-Keskin/SecureCore
  Bundan sonra her push herkese açıktır → push öncesi `gitleaks git --log-opts=--all --redact .` çalıştırılır.
- **4B tamamlandı → Aşama 4 ve plan kapandı** (2026-12-26): hesap şifreleri yayın sonrası değiştirildi (kullanıcı teyit etti).
  Planda açık iş yok; olası sonraki adımlar `README.md` → "Lab limitations & next steps".

**Öğrenilen ders (2A): PHP-FPM'de havuz bazlı `disable_functions` KULLANILMAZ.** OPcache belleği bir
master'daki tüm havuzlarda ortaktır; havuz bazlı `disable_functions` sadece o havuzun fonksiyon
tablosunu değiştirir. Kod bir havuzda derlenip diğerinde çalışınca yanlış dahili fonksiyon çağrılır
(`session_status()` → `sodium_…` ArgumentCountError, panel çöktü). Fonksiyon tablosunu etkileyen
ayarlar FPM genelinde (`conf.d/99-securecore.ini`) verilir; değişiklikten sonra php8.5-fpm **restart**
(opcache kesin temizlensin). Bu tür hatalar tek havuzda değil, gerçek FPM soketi üzerinden ve
havuzlar arası sırayla test edilir (`cgi-fcgi`, scratch FPM master).

## Ortam
- Ubuntu Server VM (VirtualBox), 2 vCPU, 5.3 GB RAM, GPU yok. Hostname: `secorecore-srv01`.
- **Host gereksinimi:** Windows'ta VBS/Hyper-V kapalı olmalı (System Guard Secure Launch, Windows Hello ESS,
  Memory Integrity). Açıksa VirtualBox AMD-V yerine NEM'e düşer → yük altında `soft lockup`/donma (3A'da yaşandı).
  Kontrol: VM log'unda `NEM` geçmemeli / durum çubuğunda yeşil kaplumbağa olmamalı.
- nginx (HTTPS, sadece `127.0.0.1:443`; port 80 dinlenmez, default site kapalı) → PHP 8.5-FPM, SecureCore'a özel havuz (`/run/php/php8.5-fpm-securecore.sock`, `www-data`;
  `open_basedir`, `allow_url_fopen=Off`; `exec` ailesi FPM genelinde `conf.d/99-securecore.ini` ile kapalı —
  havuz bazlı `disable_functions` KULLANILMAZ: paylaşımlı opcache yanlış fonksiyon çağırır, bkz. SECURITY.md)
  → MariaDB `securecore_db` (`www-data`, unix_socket kimlik doğrulama, şifresiz). Sadece `/portal/assistant.php`
  ayrı havuzda (`php8.5-fpm-securecore-assistant.sock`, 75 sn, 2 worker, daha dar `open_basedir`).
- Python güvenlik toplayıcısı (`securecore-security.timer`, 30 sn) → `/var/lib/securecore/security.json`
  (`root:www-data 0640`); PHP bu JSON'u okur, root komut çalıştırmaz. Servis durumları da buradan
  gelir (izlenen birimler: `/etc/securecore/monitored-units.conf`, toplayıcı ve PHP için ortak liste).
- fail2ban: `/etc/fail2ban/jail.d/securecore.local` (repoda, `install.sh` aksiyonu `fail2ban`:
  `fail2ban-client --test` → reload). Ayar dosyası paketten ÖNCE kurulur (paket hemen başlar).
- Günlük DB yedeği: `securecore-backup.timer` (03:30, `Persistent`) → `/var/backups/securecore/db/daily-*.sql.gz`
  (root 0700, 14 gün saklama).
- Departmanlar: Linux grupları `it hr finance management`, simülasyon kullanıcıları
  `ituser hruser financeuser manager`, klasörler `/srv/securecore/<dept>` (`root:<dept> 2770`, setgid).

## Erişim topolojisi — DIŞARIDA KALMA RİSKİ
```
Windows host ──VirtualBox NAT──► VM enp0s3 10.0.2.15
  host 127.0.0.1:2222 → 22    SSH (TEK yönetim kanalı, NAT'taki TEK kural)
ssh -p 2222 -L 8443:127.0.0.1:443 -L 9090:127.0.0.1:9090 istadmin@127.0.0.1
  Panel   → https://127.0.0.1:8443   (nginx 127.0.0.1:443)
  Cockpit → https://127.0.0.1:9090   (cockpit.socket 127.0.0.1:9090)
```
- SSH bağlantıları sunucuya **10.0.2.2**'den, panel ve Cockpit istekleri **127.0.0.1**'den gelir.
- UFW'de sadece 22/tcp açık; dışarıya dinleyen tek port 22.
- 22/tcp (sshd + UFW) hiçbir koşulda daraltılmaz; `ListenAddress` değiştirilmez.
- fail2ban `ignoreip` içinde `127.0.0.1/8 ::1 10.0.2.2` olmak zorunda.
- IP tabanlı web login engelleme anlamsız (hep 127.0.0.1) → kullanıcı adı bazlı kademeli gecikme.

## Repo yapısı
| Yol | Ne |
|---|---|
| `rootfs/` | Sistemdeki gerçek yolların birebir aynası (`rootfs/etc/x` → `/etc/x`) |
| `deploy/manifest` | rootfs'teki **her** dosyanın sahip/grup/izin/aksiyonu (listede yoksa kurulmaz); `x` = sistemde olmaması gereken yol |
| `deploy/install.sh` | rootfs → sistem (idempotent, atomik, yedekli, doğrulamalı) |
| `deploy/provision.sh` | rootfs dışı parçalar: gruplar/kullanıcılar, /srv klasörleri, DB+yetkiler, TLS |
| `deploy/create-employee.sh` | Portal çalışanı oluşturur (`<user> <it\|hr\|finance\|management>`) / `--reset`; rol hep `employee` |
| `deploy/create-admin.sh` | Panel kullanıcısı oluşturur (`--role admin\|operator\|viewer`, varsayılan admin) / `--reset` ile şifre sıfırlar (gizli okunur, eski oturumları düşürür) |
| `deploy/demo-reset.sh` | TÜM ticket'ları siler, `database/demo_tickets.sql`'i yükler (`--dry-run`; yedek + `RESET` onayı; audit_logs'a sadece ekler) |
| `deploy/migrate.sh` | `database/migrations/NNN_*.sql` uygular (önce DB yedeği) |
| `deploy/sql/grants.sql` | `www-data` için en az yetkili GRANT'ler |
| `database/schema.sql`, `seed.sql` | Başlangıç şeması + roller/departmanlar (kullanıcı/hash YOK) |
| `tests/portal/security_test.sh` | Portal + `/tickets/` güvenlik testi (curl; IDOR, realm, roller, CSRF, XSS, limitler); `<A> <B> [admin\|-] [operator viewer]`, şifreler gizli sorulur, giriş başarısızsa durur |
| `tests/helpdesk/` | Ollama ölçüm script'i (`bench.py`), TR/EN soru seti, 3A sonuçları; `filter_test.php` (asistan birim testi, DB'siz), `kb_search_test.sh` (KB eşiği, geçici MariaDB; KB/eşik değişince zorunlu), `assistant_test.sh <A> <B>` (uçtan uca; kullanıcı başına sınır yüzünden 10 dk arayla) |

Panel kodu (web kökü **dışında**, `/etc/securecore/`):
| Dosya | Görev |
|---|---|
| `auth.php` | PDO bağlantısı, oturum ayarları, CSRF, `sc_version()` |
| `VERSION` | Sürümün tek kaynağı (giriş sayfaları + panel) |
| `guard.php` | `sc_guard(realm, [roller])` → `sc_require_admin()` / `sc_require_panel([...])` / `sc_require_employee()`: `SC_REALM_ROLES`, oturum süresi + her istekte DB'den aktiflik/rol/şifre değişimi; rol yetmezse 403 |
| `dashboard.php` | `/` → `index.html` şablonu (`{{CSRF_TOKEN}}`, `{{USERNAME}}` kaçışlanarak) |
| `api/status.php` | `GET /api/status.php` → modülleri birleştirip JSON döner |
| `api/logs.php` | `GET /api/logs.php` → denetim kayıtları (sayfalama, filtre) |
| `api/scan.php` | `POST /api/scan.php` (CSRF başlığı) → tarama isteği dosyası; `securecore-scan.path` toplayıcıyı root olarak çalıştırır |
| `logout.php` | `POST /logout.php` (CSRF) |
| `lib/login.php` | `sc_login()` / `sc_logout()`: panel ve portal için ortak giriş/çıkış |
| `lib/tickets.php` | ticket doğrulama + sahibe göre sorgular (IDOR'a karşı `id AND user_id`) |
| `lib/helpdesk.php` | asistan: KB FULLTEXT, prompt (`prompts/system.<lang>.txt`), Ollama (loopback), çıktı filtresi, hız sınırı, flock, oturumda tek kullanımlık sohbet (`helpdesk.ini`) |
| `tickets/*.php` | `/tickets/` personel sayfası (index, ticket; `layout.php` include) — GET admin/operator/viewer, POST admin/operator |
| `portal/*.php` | `/portal/` (index, ticket, assistant, login, logout; `layout.php` sadece include) — `sc_require_employee()`; `assistant.php` ayrı FPM havuzunda |
| `lib/audit.php`, `lib/throttle.php` | denetim kaydı, kullanıcı adı bazlı kademeli gecikme |
| `lib/system.php` | CPU/RAM/disk/ağ (varsayılan rota arayüzü otomatik bulunur) |
| `lib/services.php` | izlenen birimlerin durumu (`monitored-units.conf` + `security.json`; `exec` yok) |
| `lib/identity.php` | panel hesapları ↔ Linux hesapları/grupları (`departments.linux_group`, `users.linux_username`) |
| `lib/departments.php` | `/srv/securecore/<grup>` izin/setgid uyumu |
| `lib/security.php` | `security.json` okuma + kural tabanlı uyarılar |

Web kökü `/var/www/securecore/` sadece `login.php` ve statik dosyaları (`index.html` şablonu, `css/`, `js/`, `errors/429.html`) içerir. nginx sadece açıkça
listelenen yolları servis eder, diğer her şey 404.

**Dağıtım sırası:** kod yeni bir kolona/tabloya bağlıysa önce `sudo deploy/migrate.sh`, sonra
`sudo deploy/install.sh` (tersi sırada login/guard hata verir).

## Komutlar
```bash
sudo deploy/provision.sh --dry-run && sudo deploy/provision.sh   # sıfır kurulumda önce
sudo deploy/install.sh --dry-run                                   # farkları gör
sudo deploy/install.sh                                             # kur (+ gerekli reload)
sudo deploy/migrate.sh --status && sudo deploy/migrate.sh
deploy/install.sh --prefix /tmp/sc-test                            # root'suz test kurulumu
```
Hızlı sağlık kontrolü:
```bash
curl -sk -o /dev/null -w '%{http_code}\n' https://127.0.0.1/            # 302 (login'e)
curl -sk -o /dev/null -w '%{http_code}\n' https://127.0.0.1/api/status.php  # 401 (oturumsuz)
systemctl --failed --no-legend; sudo nginx -t
```

## Kurallar
- **sshd asla restart edilmez.** SSH/UFW/ağ değişiklikleri önce kullanıcıya açıklanır ve onay alınır;
  SSH değişikliği: `sshd -t` → mevcut oturum açıkken `reload` → ikinci oturumla test.
- **Gizli bilgi repoya girmez:** TLS anahtarı (`*.key`), şifreler, `users` tablosu/hash'ler, `.env`.
  Commit öncesi `git diff --cached` kontrol edilir.
- sudo gerektiren her adım uygulanmadan önce açıklanır (Claude'un şifresiz sudo'su yoktur; komutları
  kullanıcı çalıştırır).
- Sistem dosyası değişikliği **önce repoda** yapılır, sonra `install.sh` ile kurulur — sunucuda elle
  düzenleme yapılmaz (yapılırsa hemen repoya alınır).
- Yeni rootfs dosyası → `deploy/manifest`'e satır eklenmeden install.sh çalışmaz (bilinçli).
- Şema değişikliği → yeni migration dosyası; uygulanmış migration düzenlenmez.
- Her tamamlanan adımdan sonra anlamlı commit; **push için kullanıcıya sorulur.**
- Plan aşamalarının (0, 1A, 1B, 1C, 2, 3, 4) her birinin sonunda durulur: yapılanların özeti,
  test adımları, 2–3 cümlelik mülakat notu (Türkçe); onay olmadan sonraki bölüme geçilmez.
- Her aşamanın sonunda `~/securecore-private/mulakat-notlari.md`'ye (repo **dışında**, commit edilmez) o aşamanın bölümünü ekle (ne yaptık, neden,
  sorun → çözüm, 2–3 olası mülakat sorusu + kısa cevap).

## Kod kuralları
- PHP: tüm DB erişimi PDO prepared statement; çıktı `htmlspecialchars`;
  state değiştiren her istek POST + CSRF (`sc_csrf()`); yetki kontrolü `guard.php` üzerinden.
- JS: sunucudan gelen veri DOM'a **`textContent`** ile yazılır (`innerHTML` sadece sabit şablonlar için).
- Web süreci (`www-data`) root yetkisi gerektiren hiçbir işlem yapmaz (sudoers girdisi yok);
  gerekiyorsa systemd path/timer + root'un okuduğu istek dosyası deseni kullanılır.
- Her güvenlik kararı gerekçesi ve ödünleşimiyle `SECURITY.md`'de (İngilizce, ana sürüm) belgelenir; aynı commit'te
  Türkçe `SECURITY.tr.md` de güncellenir (bölüm sırası iki dosyada aynı).
- **Guard oturumu kapatır** (`session_write_close`): guard'dan sonra `$_SESSION`'a yazan kod oturumu yeniden
  açmalı (örnek: `sc_hd_session_update`), yoksa değişiklik kaybolur (3C-2 mükerrer ticket bulgusu).
- **Frontend değişikliği → node testi zorunlu:** `node --test tests/frontend/*.test.mjs` (npm paketi yok; sahte DOM +
  `tests/frontend/fixtures/status.json`). API yanıtının şekli değişirse önce fixture güncellenir.
  Her kart kendi try/catch'iyle render edilir; eksik alan = o kartta "--", panel çökmez.
- Statik dosyalar `Cache-Control: no-cache` ile servis edilir (nginx `expires -1`); location içinde
  `add_header` kullanılmaz (server düzeyindeki güvenlik başlıklarını siler).
