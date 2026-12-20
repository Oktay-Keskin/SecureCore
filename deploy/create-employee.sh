#!/usr/bin/env bash
#
# SecureCore: çalışan portalı (/portal/) hesabı oluşturur ya da şifresini sıfırlar.
#
#   sudo deploy/create-employee.sh <kullanıcı_adı> <it|hr|finance|management>
#   sudo deploy/create-employee.sh --reset <kullanıcı_adı>
#
# create-admin.sh ile aynı kurallar: şifre terminalden gizli (read -s) ve iki kez okunur,
# komut satırına/ortam değişkenine/loga yazılmaz; en az 12 karakter, en fazla 72 bayt;
# PHP password_hash(PASSWORD_DEFAULT) ile hash'lenir (şifre PHP'ye stdin ile verilir, argümanla
# değil → ps çıktısında görünmez). Hash repoya hiçbir zaman girmez.
# Rol her zaman 'employee': bu hesap admin paneline giremez. Sıfırlama sadece employee
# hesaplarında çalışır (admin şifresi için create-admin.sh --reset).

set -Eeuo pipefail

die() { printf 'HATA: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '5,6p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }

MIN_LEN=12
DB=securecore_db

MODE=create
if [[ ${1:-} == --reset ]]; then MODE=reset; shift; fi
if [[ $MODE == create ]]; then
    [[ $# -eq 2 && ${1:-} != -* ]] || { usage >&2; exit 2; }
    dept="$2"
    # Departman SQL'e girdiği için sabit beyaz liste
    [[ $dept =~ ^(it|hr|finance|management)$ ]] || die "departman it|hr|finance|management olmalı"
else
    [[ $# -eq 1 && ${1:-} != -* ]] || { usage >&2; exit 2; }
fi
[[ $EUID -eq 0 ]] || die "root gerekir (sudo)"

username="$1"
# Kullanıcı adı SQL'e girdiği için katı beyaz liste (enjeksiyon mümkün değil)
[[ $username =~ ^[a-z][a-z0-9._-]{2,31}$ ]] || die "geçersiz kullanıcı adı (küçük harf/rakam/._-, 3-32 karakter)"

role="$(mariadb -N -B "$DB" -e "SELECT r.role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.username='$username'")"
if [[ $MODE == create ]]; then
    [[ -z $role ]] || die "'$username' zaten var; üzerine yazılmadı (şifre sıfırlamak için: --reset)"
    dept_id="$(mariadb -N -B "$DB" -e "SELECT id FROM departments WHERE linux_group='$dept'")"
    [[ $dept_id =~ ^[0-9]+$ ]] || die "departman '$dept' veritabanında yok (migration 002 uygulandı mı?)"
    [[ "$(mariadb -N -B "$DB" -e "SELECT COUNT(*) FROM roles WHERE role_name='employee'")" -eq 1 ]] \
        || die "'employee' rolü yok (migration 003 uygulandı mı?)"
else
    [[ -n $role ]] || die "'$username' bulunamadı"
    [[ $role == employee ]] || die "'$username' bir çalışan hesabı değil (rol: $role); admin için create-admin.sh --reset"
fi

read -rsp "Şifre ($MIN_LEN-72 karakter): " pw1; echo
read -rsp "Şifre (tekrar): " pw2; echo
[[ $pw1 == "$pw2" ]] || die "şifreler eşleşmiyor"
bytes="$(printf '%s' "$pw1" | wc -c)"
(( ${#pw1} >= MIN_LEN )) || die "şifre en az $MIN_LEN karakter olmalı"
(( bytes <= 72 ))        || die "şifre en fazla 72 bayt olabilir (şu an $bytes)"

# printf bash yerleşiğidir (ayrı süreç değil) → şifre hiçbir sürecin argümanında görünmez.
hash="$(printf '%s' "$pw1" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')"
unset pw1 pw2
[[ $hash =~ ^\$2y\$[0-9]{2}\$[./A-Za-z0-9]{53}$ ]] || die "beklenmeyen hash biçimi"

# SQL (hash dahil) mariadb'ye stdin/heredoc ile gider, argümanla değil.
if [[ $MODE == create ]]; then
    mariadb "$DB" <<SQL
INSERT INTO users (username, password_hash, role_id, department_id, is_active)
SELECT '$username', '$hash', id, $dept_id, 1 FROM roles WHERE role_name = 'employee';
INSERT INTO audit_logs (action, details, username_attempted)
VALUES ('USER_CREATED', 'Employee ($dept) created via CLI (deploy/create-employee.sh)', '$username');
SQL
    printf "Çalışan '%s' (%s) oluşturuldu. Giriş: https://127.0.0.1:8443/portal/\n" "$username" "$dept"
else
    mariadb "$DB" <<SQL
START TRANSACTION;
UPDATE users SET password_hash = '$hash', password_changed_at = NOW() WHERE username = '$username';
DELETE FROM login_throttle WHERE username = '$username';
INSERT INTO audit_logs (user_id, action, details, username_attempted)
SELECT id, 'PASSWORD_RESET', 'Password reset via CLI (deploy/create-employee.sh --reset)', username
FROM users WHERE username = '$username';
COMMIT;
SQL
    printf "'%s' şifresi sıfırlandı; login gecikmesi temizlendi, açık portal oturumları düşürülür.\n" "$username"
fi
