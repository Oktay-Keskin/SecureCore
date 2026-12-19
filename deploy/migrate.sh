#!/usr/bin/env bash
#
# SecureCore: database/migrations/NNN_*.sql dosyalarını sırayla, sadece bir kez uygular.
#
#   sudo deploy/migrate.sh --status   # hangileri uygulandı / bekliyor
#   sudo deploy/migrate.sh            # bekleyenleri uygula
#
# Uygulanan sürümler securecore_db.schema_migrations tablosunda tutulur.
# Her migration'dan önce veritabanının yedeği alınır (/var/backups/securecore/db/).
# Not: MariaDB'de DDL (ALTER/CREATE) otomatik commit eder; bu yüzden geri alma
# yedekten yapılır, transaction'a güvenilmez.

set -Eeuo pipefail
umask 077

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MIG_DIR="$REPO_DIR/database/migrations"
DB=securecore_db
BACKUP_DIR=/var/backups/securecore/db

die() { printf 'HATA: %s\n' "$*" >&2; exit 1; }
log() { printf '%s\n' "$*"; }

[[ $EUID -eq 0 ]] || die "root gerekir: sudo $0 ${1:-}"
STATUS_ONLY=0
case "${1:-}" in
    --status) STATUS_ONLY=1 ;;
    "") ;;
    *) die "bilinmeyen seçenek: $1" ;;
esac

sql() { mariadb --batch --skip-column-names "$DB" "$@"; }

has_table="$(sql -e "SELECT COUNT(*) FROM information_schema.tables
                      WHERE table_schema='$DB' AND table_name='schema_migrations'")"
# --status salt-okunurdur: takip tablosu yoksa oluşturmaz, "hiçbiri uygulanmadı" sayar
if [[ $has_table -eq 0 && $STATUS_ONLY -eq 0 ]]; then
    sql -e "CREATE TABLE schema_migrations (
              version    VARCHAR(100) NOT NULL PRIMARY KEY,
              applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    has_table=1
fi

declare -A APPLIED=()
if [[ $has_table -gt 0 ]]; then
    while read -r v; do [[ -n $v ]] && APPLIED[$v]=1; done < <(sql -e "SELECT version FROM schema_migrations")
fi

shopt -s nullglob
files=("$MIG_DIR"/[0-9][0-9][0-9]_*.sql)
pending=()
for f in "${files[@]}"; do
    v="$(basename "$f" .sql)"
    if [[ -n ${APPLIED[$v]:-} ]]; then log "  uygulandı: $v"
    else log "  BEKLİYOR:  $v"; pending+=("$f"); fi
done
[[ ${#files[@]} -gt 0 ]] || log "  (migration dosyası yok)"

[[ $STATUS_ONLY -eq 1 || ${#pending[@]} -eq 0 ]] && exit 0

install -d -o root -g root -m 0700 "$BACKUP_DIR"
backup="$BACKUP_DIR/pre-migrate-$(date +%Y%m%d-%H%M%S).sql.gz"
mariadb-dump --single-transaction --routines --triggers "$DB" | gzip > "$backup"
log "Yedek: $backup"

for f in "${pending[@]}"; do
    v="$(basename "$f" .sql)"
    log "-> $v"
    if ! sql < "$f"; then
        die "$v BAŞARISIZ. Kısmen uygulanmış olabilir; geri dönmek için: zcat $backup | sudo mariadb $DB"
    fi
    sql -e "INSERT INTO schema_migrations (version) VALUES ('$v')"
done
log "Tamam: ${#pending[@]} migration uygulandı."
