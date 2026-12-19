#!/usr/bin/env bash
#
# SecureCore: panel için admin kullanıcısı oluşturur.
#
#   sudo deploy/create-admin.sh <kullanıcı_adı>
#
# Şifre terminalden gizli okunur (komut satırına yazılmaz → ps/geçmişte görünmez),
# PHP'nin password_hash() fonksiyonuyla hash'lenir (login.php'deki
# password_verify() ile uyumlu). Hash repoya hiçbir zaman girmez.
# Var olan kullanıcının üzerine YAZMAZ.

set -Eeuo pipefail

die() { printf 'HATA: %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "root gerekir: sudo $0 <kullanıcı_adı>"
[[ $# -eq 1 ]]    || die "kullanım: sudo $0 <kullanıcı_adı>"
username="$1"
[[ $username =~ ^[a-z][a-z0-9._-]{2,31}$ ]] || die "geçersiz kullanıcı adı (küçük harf/rakam/._-, 3-32 karakter)"

DB=securecore_db
exists="$(mariadb -N -B "$DB" -e "SELECT COUNT(*) FROM users WHERE username='$username'")"
[[ $exists -eq 0 ]] || die "'$username' zaten var; üzerine yazılmadı"

read -rsp "Şifre (12-72 karakter): " pw1; echo
read -rsp "Şifre (tekrar): " pw2; echo
[[ $pw1 == "$pw2" ]] || die "şifreler eşleşmiyor"
# bcrypt 72 baytı aşan kısmı yok sayar; login.php de >72'yi reddeder
(( ${#pw1} >= 12 && $(printf '%s' "$pw1" | wc -c) <= 72 )) || die "şifre 12-72 karakter olmalı"

# Şifre stdin ile aktarılır (argüman olarak değil)
hash="$(printf '%s' "$pw1" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')"
unset pw1 pw2
[[ $hash =~ ^\$2y\$[0-9]{2}\$[./A-Za-z0-9]{53}$ ]] || die "beklenmeyen hash biçimi"

mariadb "$DB" <<SQL
INSERT INTO users (username, password_hash, role_id, is_active)
SELECT '$username', '$hash', id, 1 FROM roles WHERE role_name = 'admin';
INSERT INTO audit_logs (action, details)
VALUES ('USER_CREATED', CONCAT('admin created via CLI: ', '$username'));
SQL

printf "Admin '%s' oluşturuldu.\n" "$username"
