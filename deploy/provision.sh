#!/usr/bin/env bash
#
# SecureCore provision: rootfs/ dışında kalan sistem parçalarını kurar.
# Sıfır bir Ubuntu Server'da install.sh'tan ÖNCE çalıştırılır; mevcut
# sistemde çalıştırmak güvenlidir (idempotent: var olana dokunmaz, sadece
# eksik olanı oluşturur ve sapan izinleri düzeltir).
#
#   sudo deploy/provision.sh --dry-run   # ne yapılacağını göster
#   sudo deploy/provision.sh             # uygula
#
# Yaptıkları:
#   1. Gerekli paketleri KONTROL eder (kurmaz, eksikleri listeler)
#   2. Departman grupları + simülasyon kullanıcıları (şifresiz = giriş kilitli)
#   3. /srv/securecore/<departman> klasörleri: root:<grup> 2770 (setgid)
#   4. MariaDB: securecore_db, şema + seed (sadece tablolar yoksa), www-data yetkileri
#   5. nginx için self-signed TLS sertifikası (sadece yoksa; anahtar repoya GİRMEZ)
#
# Dokunmadıkları: SSH, UFW, ağ ayarları, mevcut kullanıcıların şifreleri.

set -Eeuo pipefail
umask 022

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DRY_RUN=0

die()  { printf 'HATA: %s\n' "$*" >&2; exit 1; }
log()  { printf '%s\n' "$*"; }
warn() { printf 'UYARI: %s\n' "$*" >&2; }

case "${1:-}" in
    -n|--dry-run) DRY_RUN=1 ;;
    "") ;;
    -h|--help) sed -n '3,19p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "bilinmeyen seçenek: $1" ;;
esac
[[ $EUID -eq 0 ]] || die "root gerekir: sudo $0 ${1:-}"

# run: dry-run'da sadece yazdır, değilse çalıştır
run() {
    if [[ $DRY_RUN -eq 1 ]]; then log "  [önizleme] $*"; else "$@"; fi
}

# ------------------------------------------------------------------ ayarlar
# departman grubu : simülasyon kullanıcısı
DEPARTMENTS=(
    "it:ituser"
    "hr:hruser"
    "finance:financeuser"
    "management:manager"
)
SRV_ROOT=/srv/securecore
DB_NAME=securecore_db
TLS_DIR=/etc/nginx/securecore-tls

PACKAGES=(nginx php8.5-fpm php8.5-mysql php8.5-curl mariadb-server python3 ufw cockpit openssl zstd)

# ------------------------------------------------------------------ 1. paketler
log "== 1. Paket kontrolü"
missing=()
for p in "${PACKAGES[@]}"; do
    dpkg-query -W -f='${Status}' "$p" 2>/dev/null | grep -q 'install ok installed' || missing+=("$p")
done
if [[ ${#missing[@]} -gt 0 ]]; then
    warn "eksik paketler: ${missing[*]}"
    warn "kurmak için: sudo apt install ${missing[*]}"
    [[ $DRY_RUN -eq 1 ]] || die "önce eksik paketleri kurun"
else
    log "  tüm paketler kurulu"
fi

# ------------------------------------------------------------------ 2. gruplar/kullanıcılar
log "== 2. Departman grupları ve kullanıcıları"
for entry in "${DEPARTMENTS[@]}"; do
    group="${entry%%:*}"; user="${entry##*:}"

    if getent group "$group" >/dev/null; then
        log "  grup var: $group"
    else
        log "+ grup: $group"
        run groupadd "$group"
    fi

    if getent passwd "$user" >/dev/null; then
        primary="$(id -gn "$user")"
        if [[ $primary == "$group" ]] || id -nG "$user" | tr ' ' '\n' | grep -qx "$group"; then
            log "  kullanıcı var: $user ($group üyesi)"
        else
            warn "$user var ama $group üyesi değil — elle kontrol edin (otomatik değiştirilmedi)"
        fi
    else
        # Şifre verilmez → hesap kilitli ('!'); simülasyon kullanıcısıdır.
        log "+ kullanıcı: $user (birincil grup: $group, şifre yok/kilitli)"
        run useradd --create-home --gid "$group" --shell /bin/bash "$user"
    fi

    home="$(getent passwd "$user" | cut -d: -f6 || true)"
    if [[ -n $home && -d $home && "$(stat -c '%a' "$home")" != 750 ]]; then
        log "~ ev dizini izni: $home -> 0750"
        run chmod 0750 "$home"
    fi
done

# ------------------------------------------------------------------ 3. departman klasörleri
log "== 3. Departman klasörleri ($SRV_ROOT)"
ensure_dir() {                                    # yol sahip grup izin
    local path=$1 owner=$2 group=$3 mode=$4 cur want
    want="$owner:$group $(printf '%o' "$((8#$mode))")"
    if [[ -d $path ]]; then
        cur="$(stat -c '%U:%G %a' "$path")"
        if [[ $cur == "$want" ]]; then
            log "  doğru: $path ($cur)"; return
        fi
        log "~ düzelt: $path ($cur -> $want)"
    else
        log "+ dizin: $path ($want)"
        run mkdir -p "$path"
    fi
    run chown "$owner:$group" "$path"
    run chmod "$mode" "$path"
}

ensure_dir "$SRV_ROOT" root root 0755
for entry in "${DEPARTMENTS[@]}"; do
    group="${entry%%:*}"
    # 2770: sahibi root, grup üyeleri okur/yazar, diğerleri hiç göremez.
    # setgid (2): içeride oluşturulan dosyalar otomatik olarak departman
    # grubuna ait olur, böylece ekip arkadaşları birbirinin dosyasını açabilir.
    ensure_dir "$SRV_ROOT/$group" root "$group" 2770
done

# ------------------------------------------------------------------ 4. MariaDB
log "== 4. MariaDB ($DB_NAME)"
if ! systemctl is-active --quiet mariadb; then
    warn "mariadb çalışmıyor; veritabanı adımı atlandı"
else
    sql() { mariadb --batch --skip-column-names "$@"; }

    if [[ -z "$(sql -e "SHOW DATABASES LIKE '$DB_NAME'")" ]]; then
        log "+ veritabanı: $DB_NAME"
        run sql -e "CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    else
        log "  veritabanı var"
    fi

    tables="$(sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'")"
    if [[ $tables -eq 0 ]]; then
        # schema.sql DROP TABLE içerir: SADECE boş veritabanına uygulanır.
        if [[ $DRY_RUN -eq 1 ]]; then
            log "  [önizleme] veritabanı boş: database/schema.sql + seed.sql yüklenecek"
        else
            log "+ şema + seed yükleniyor (veritabanı boş)"
            sql "$DB_NAME" < "$REPO_DIR/database/schema.sql"
            sql "$DB_NAME" < "$REPO_DIR/database/seed.sql"
        fi
    else
        log "  şema var ($tables tablo) — dokunulmadı (değişiklikler: deploy/migrate.sh)"
    fi

    if [[ $DRY_RUN -eq 1 ]]; then
        # Önizlemede grants.sql ÇALIŞTIRILMAZ; sadece mevcut durum ve uygulanacaklar gösterilir.
        log "  [önizleme] mevcut www-data yetkileri:"
        if [[ -n "$(sql -e "SELECT 1 FROM mysql.global_priv WHERE user='www-data' AND host='localhost'")" ]]; then
            sql -e "SHOW GRANTS FOR \`www-data\`@\`localhost\`" | sed 's/^/      /'
        else
            log "      (www-data kullanıcısı yok)"
        fi
        log "  [önizleme] gerçek çalıştırmada uygulanacak (deploy/sql/grants.sql, idempotent):"
        grep -vE '^[[:space:]]*(--|$)' "$REPO_DIR/deploy/sql/grants.sql" | sed 's/^/      /'
    else
        log "  www-data yetkileri uygulanıyor (deploy/sql/grants.sql)"
        sql < "$REPO_DIR/deploy/sql/grants.sql"
    fi

    if [[ $tables -gt 0 && "$(sql -e "SELECT COUNT(*) FROM \`$DB_NAME\`.users u JOIN \`$DB_NAME\`.roles r ON r.id=u.role_id WHERE r.role_name='admin' AND u.is_active=1")" -eq 0 ]]; then
        warn "aktif admin kullanıcısı yok — oluşturmak için: sudo deploy/create-admin.sh <kullanıcı_adı>"
    fi
fi

# ------------------------------------------------------------------ 5. TLS
log "== 5. TLS sertifikası ($TLS_DIR)"
if [[ -f $TLS_DIR/server.key && -f $TLS_DIR/server.crt ]]; then
    log "  sertifika var — dokunulmadı"
    key_mode="$(stat -c '%U %a' "$TLS_DIR/server.key")"
    if [[ $key_mode != "root 600" ]]; then
        log "~ anahtar izni düzeltiliyor ($key_mode -> root 600)"
        run chown root:root "$TLS_DIR/server.key"
        run chmod 0600 "$TLS_DIR/server.key"
    fi
else
    # Panel sadece 127.0.0.1'de dinlediği için localhost adına self-signed yeterli.
    # Özel anahtar sadece bu sunucuda üretilir ve 0600 root'tur; repoya girmez.
    log "+ self-signed sertifika üretiliyor (RSA 3072, 825 gün, CN=localhost)"
    run install -d -o root -g root -m 0755 "$TLS_DIR"
    run openssl req -x509 -newkey rsa:3072 -sha256 -nodes -days 825 \
        -subj "/CN=localhost" \
        -addext "subjectAltName=DNS:localhost,IP:127.0.0.1" \
        -keyout "$TLS_DIR/server.key" -out "$TLS_DIR/server.crt"
    run chmod 0600 "$TLS_DIR/server.key"
    run chmod 0644 "$TLS_DIR/server.crt"
fi

log "== Bitti$([[ $DRY_RUN -eq 1 ]] && echo ' (önizleme — hiçbir şey değişmedi)'). Sonraki adım: sudo deploy/install.sh"
