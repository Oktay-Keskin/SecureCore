#!/usr/bin/env bash
#
# SecureCore: panel kullanıcısı oluşturur ya da bir kullanıcının şifresini sıfırlar.
#
#   sudo deploy/create-admin.sh [--role admin|operator|viewer] <kullanıcı_adı>  # yeni (varsayılan admin)
#   sudo deploy/create-admin.sh --reset <kullanıcı_adı>   # mevcut kullanıcının şifresini sıfırla
#
# Roller (3C-1): admin = tüm panel; operator = sadece Destek Talepleri (görür + cevap/durum);
# viewer = sadece Destek Talepleri (salt okunur). Çalışanlar için: deploy/create-employee.sh
#
# Şifre terminalden gizli ve iki kez okunur (komut satırına yazılmaz → ps/geçmişte
# görünmez), PHP'nin password_hash(PASSWORD_DEFAULT) fonksiyonuyla hash'lenir
# (login.php'deki password_verify() ile uyumlu). Hash repoya hiçbir zaman girmez.
# Oluşturma modu var olan kullanıcının üzerine YAZMAZ; sıfırlama modu sadece var olanı değiştirir.
# Sıfırlamada kullanıcının login gecikme kaydı (login_throttle) temizlenir ve
# password_changed_at güncellenir: eski oturumlar guard.php tarafından düşürülür.

set -Eeuo pipefail

die() { printf 'HATA: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '5,6p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }

MIN_LEN=12
DB=securecore_db

MODE=create
ROLE=admin
if [[ ${1:-} == --reset ]]; then MODE=reset; shift
elif [[ ${1:-} == --role ]]; then
    [[ ${2:-} =~ ^(admin|operator|viewer)$ ]] || { usage >&2; exit 2; }
    ROLE=$2; shift 2
fi
[[ $# -eq 1 && ${1:-} != -* ]] || { usage >&2; exit 2; }
[[ $EUID -eq 0 ]] || die "root gerekir: sudo $0 $([[ $MODE == reset ]] && echo '--reset ')$1"

username="$1"
# Kullanıcı adı SQL'e girdiği için katı beyaz liste (enjeksiyon mümkün değil)
[[ $username =~ ^[a-z][a-z0-9._-]{2,31}$ ]] || die "geçersiz kullanıcı adı (küçük harf/rakam/._-, 3-32 karakter)"

exists="$(mariadb -N -B "$DB" -e "SELECT COUNT(*) FROM users WHERE username='$username'")"
if [[ $MODE == create && $exists -ne 0 ]]; then
    die "'$username' zaten var; üzerine yazılmadı (şifre sıfırlamak için: --reset)"
fi
if [[ $MODE == reset && $exists -eq 0 ]]; then
    die "'$username' bulunamadı"
fi

read -rsp "Yeni şifre ($MIN_LEN-72 karakter): " pw1; echo
read -rsp "Yeni şifre (tekrar): " pw2; echo
[[ $pw1 == "$pw2" ]] || die "şifreler eşleşmiyor"
# Karakter sayısı (en az) ve bayt sayısı (en fazla 72): bcrypt 72 bayttan sonrasını yok sayar
# ve login.php de >72 baytı reddeder. Türkçe karakterler 2 bayt sayılır.
bytes="$(printf '%s' "$pw1" | wc -c)"
(( ${#pw1} >= MIN_LEN )) || die "şifre en az $MIN_LEN karakter olmalı"
(( bytes <= 72 ))        || die "şifre en fazla 72 bayt olabilir (şu an $bytes)"

# Şifre stdin ile aktarılır (argüman olarak değil)
hash="$(printf '%s' "$pw1" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')"
unset pw1 pw2
[[ $hash =~ ^\$2y\$[0-9]{2}\$[./A-Za-z0-9]{53}$ ]] || die "beklenmeyen hash biçimi"

if [[ $MODE == create ]]; then
    mariadb "$DB" <<SQL
INSERT INTO users (username, password_hash, role_id, is_active)
SELECT '$username', '$hash', id, 1 FROM roles WHERE role_name = '$ROLE';
INSERT INTO audit_logs (action, details, username_attempted)
VALUES ('USER_CREATED', 'Panel user ($ROLE) created via CLI (deploy/create-admin.sh)', '$username');
SQL
    printf "'%s' (%s) oluşturuldu.\n" "$username" "$ROLE"
else
    # Tek transaction: şifre, gecikme kaydı ve denetim kaydı birlikte ya hep ya hiç.
    mariadb "$DB" <<SQL
START TRANSACTION;
UPDATE users SET password_hash = '$hash', password_changed_at = NOW() WHERE username = '$username';
DELETE FROM login_throttle WHERE username = '$username';
INSERT INTO audit_logs (user_id, action, details, username_attempted)
SELECT id, 'PASSWORD_RESET', 'Password reset via CLI (deploy/create-admin.sh --reset)', username
FROM users WHERE username = '$username';
COMMIT;
SQL
    printf "'%s' kullanıcısının şifresi sıfırlandı; login gecikmesi temizlendi.\n" "$username"
    printf "Bu kullanıcının açık oturumları bir sonraki istekte sonlandırılır.\n"
fi
