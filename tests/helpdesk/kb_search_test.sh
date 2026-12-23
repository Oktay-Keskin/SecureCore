#!/usr/bin/env bash
#
# KB araması ve kb_min_score eşiği testi. root GEREKMEZ, sistem veritabanına DOKUNMAZ:
# geçici dizinde kendi MariaDB'sini açar (ağ kapalı, sadece unix soketi), repodaki şema +
# migration'ları uygular, kb_search_test.php'yi çalıştırır, sonra kapatıp siler.
#
#   tests/helpdesk/kb_search_test.sh

set -Eeuo pipefail
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
W="$(mktemp -d)"
pid=""
cleanup() { [[ -z $pid ]] || { kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; }; rm -rf "$W"; }
trap cleanup EXIT

mariadb-install-db --no-defaults --datadir="$W/db" --auth-root-authentication-method=normal \
    --skip-test-db > "$W/install.log" 2>&1 || { cat "$W/install.log" >&2; exit 1; }
mariadbd --no-defaults --datadir="$W/db" --socket="$W/s.sock" --skip-networking > "$W/db.log" 2>&1 &
pid=$!
sql() { mariadb --no-defaults --default-character-set=utf8mb4 -S "$W/s.sock" -uroot "$@"; }
for _ in {1..60}; do sql -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.5; done
sql -e "CREATE DATABASE securecore_db; CREATE USER 'www-data'@'localhost'" || { cat "$W/db.log" >&2; exit 1; }
for f in "$REPO"/database/schema.sql "$REPO"/database/seed.sql "$REPO"/database/migrations/[0-9]*.sql; do
    sql securecore_db < "$f"
done
php "$REPO/tests/helpdesk/kb_search_test.php" "$W/s.sock"
