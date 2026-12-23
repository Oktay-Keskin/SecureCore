#!/usr/bin/env bash
#
# SecureCore: TÜM ticket'ları ve mesajlarını siler, yerine demo ticket'larını (database/demo_tickets.sql) koyar.
#
#   sudo deploy/demo-reset.sh --dry-run   # ne silinecek? (salt okunur)
#   sudo deploy/demo-reset.sh             # yedek al, onay iste, sıfırla
#
# - audit_logs SİLİNMEZ/DEĞİŞTİRİLMEZ (append-only). Sadece bir DEMO_RESET satırı EKLENİR: toplu silme iz bırakır.
# - Ticket numaraları (AUTO_INCREMENT) sıfırlanmaz: eski audit kayıtlarındaki "Ticket #10" yeni bir
#   demo ticket'ına işaret etmesin.
# - Silme + ekleme + audit tek transaction: hata olursa hiçbir şey değişmez.
# - Hesap açmaz, şifreye dokunmaz. www-data'nın DELETE yetkisi yoktur; bu yüzden root/CLI işidir.

set -Eeuo pipefail
umask 077

DB=securecore_db
BACKUP_DIR=/var/backups/securecore/db
EMPLOYEE_A=alice EMPLOYEE_B=bob STAFF=itsupport
DEMO_SQL="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/database/demo_tickets.sql"

die() { printf 'HATA: %s\n' "$*" >&2; exit 1; }

DRY_RUN=0
case "${1:-}" in
    --dry-run) DRY_RUN=1 ;;
    "") ;;
    *) die "bilinmeyen seçenek: $1 (kullanım: demo-reset.sh [--dry-run])" ;;
esac
[[ $EUID -eq 0 ]] || die "root gerekir: sudo $0 ${1:-}"
[[ -r $DEMO_SQL ]] || die "bulunamadı: $DEMO_SQL"

sql() { mariadb --default-character-set=utf8mb4 --batch --skip-column-names "$DB" "$@"; }

# user_id <kullanıcı> <SQL rol listesi> <oluşturma komutu> → aktif hesabın id'si, yoksa durur
user_id() {
    local id
    id="$(sql -e "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
                  WHERE u.username = '$1' AND u.is_active = 1 AND r.role_name IN ($2)")"
    [[ $id =~ ^[0-9]+$ ]] || die "aktif '$1' hesabı yok (rol: $2). Hiçbir şey silinmedi. Oluşturmak için: sudo $3"
    printf '%s' "$id"
}
alice_id="$(user_id "$EMPLOYEE_A" "'employee'" "deploy/create-employee.sh $EMPLOYEE_A it")"
bob_id="$(user_id "$EMPLOYEE_B" "'employee'" "deploy/create-employee.sh $EMPLOYEE_B hr")"
staff_id="$(user_id "$STAFF" "'operator','admin'" "deploy/create-admin.sh --role operator $STAFF")"

n_tickets="$(sql -e "SELECT COUNT(*) FROM tickets")"
n_messages="$(sql -e "SELECT COUNT(*) FROM ticket_messages")"
printf 'Silinecek: %s ticket, %s mesaj (test/gerçek ayrımı YOK, hepsi)\n' "$n_tickets" "$n_messages"
printf 'Eklenecek: demo ticketları; açan: %s, %s; cevaplayan: %s\n' "$EMPLOYEE_A" "$EMPLOYEE_B" "$STAFF"
printf 'audit_logs: silinmez, tek bir DEMO_RESET satırı eklenir\n'
if [[ $DRY_RUN -eq 1 ]]; then echo "(önizleme: hiçbir şey değiştirilmedi)"; exit 0; fi

install -d -o root -g root -m 0700 "$BACKUP_DIR"
backup="$BACKUP_DIR/pre-demo-reset-$(date +%Y%m%d-%H%M%S).sql.gz"
mariadb-dump --single-transaction --routines --triggers --default-character-set=utf8mb4 "$DB" | gzip > "$backup"
gzip -t "$backup"
printf 'Yedek: %s\n' "$backup"

read -rp "Devam etmek için RESET yazın: " answer || true
[[ ${answer:-} == RESET ]] || die "onaylanmadı; hiçbir şey silinmedi (yedek duruyor)"

# İstemci ilk hatada durur; COMMIT gönderilmediği için bağlantı kapanınca sunucu her şeyi geri alır.
{
    printf 'SET @alice = %s, @bob = %s, @staff = %s;\n' "$alice_id" "$bob_id" "$staff_id"
    cat <<'SQL'
START TRANSACTION;
DELETE FROM ticket_messages;
DELETE FROM tickets;
SET @deleted = ROW_COUNT();
SQL
    cat "$DEMO_SQL"
    cat <<'SQL'
INSERT INTO audit_logs (action, details)
SELECT 'DEMO_RESET', CONCAT('Tickets reset via CLI (deploy/demo-reset.sh): ', @deleted, ' deleted, ',
                            COUNT(*), ' demo tickets created') FROM tickets;
COMMIT;
SQL
} | sql || die "sıfırlama başarısız; transaction geri alındı, eski ticketlar duruyor"

echo "Tamam. Yeni ticketlar:"
mariadb --default-character-set=utf8mb4 --table "$DB" -e "
    SELECT t.id, u.username, d.name AS department, t.status, t.priority, COUNT(m.id) AS msgs, t.subject
    FROM tickets t JOIN users u ON u.id = t.user_id LEFT JOIN departments d ON d.id = t.department_id
    LEFT JOIN ticket_messages m ON m.ticket_id = t.id GROUP BY t.id ORDER BY t.id"
echo "Geri dönmek için: zcat $backup | sudo mariadb $DB"
echo "  (DİKKAT: TÜM veritabanını yedek anına döndürür; sonradan yazılan audit kayıtları da kaybolur)"
