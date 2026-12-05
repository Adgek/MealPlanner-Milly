#!/bin/bash
# Does a backup actually restore? (MM-10)
#
#   docker compose exec db bash /milly/restore-check.sh [milly-YYYY-MM-DD-HHMMSS.sql.gz]
#   make restore-check [BACKUP=milly-...sql.gz]
#
# Restores the backup (the newest one if none is named) into a scratch database that
# starts empty, counts the rows in every table, sets the counts beside the live
# database's, and drops the scratch database again. The household's own data is only
# read, never written.
#
# Runs in the `db` container, with MySQL's own client and the root account, because
# the app's user cannot create a database. compose.yaml mounts the backups at
# /backups, read-only.
set -euo pipefail

LIVE="${MYSQL_DATABASE:?MYSQL_DATABASE is not set}"
SCRATCH="${LIVE}_restore_check"
export MYSQL_PWD="${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD is not set}"

sql() { mysql --user=root --batch --skip-column-names "$@"; }

if [ $# -ge 1 ] && [ -n "$1" ]; then
    BACKUP="/backups/$(basename "$1")"
else
    BACKUP="$(ls -1 /backups/milly-*.sql.gz 2>/dev/null | sort | tail -n1 || true)"
fi

if [ -z "$BACKUP" ] || [ ! -f "$BACKUP" ]; then
    echo "No backup to check: ${BACKUP:-the backup folder has none}. Run 'make backup' first." >&2
    exit 1
fi

echo "Checking $(basename "$BACKUP") ($(du -h "$BACKUP" | cut -f1))"

gzip --test "$BACKUP"

sql -e "DROP DATABASE IF EXISTS \`${SCRATCH}\`; CREATE DATABASE \`${SCRATCH}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
trap 'sql -e "DROP DATABASE IF EXISTS \`${SCRATCH}\`;"' EXIT

echo "Restoring it into the empty database ${SCRATCH}..."
gunzip -c "$BACKUP" | mysql --user=root "$SCRATCH"

tables="$(sql -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '${SCRATCH}' AND table_type = 'BASE TABLE' ORDER BY table_name;")"

if [ -z "$tables" ]; then
    echo "The backup restored no tables at all. It is not a usable backup." >&2
    exit 1
fi

count() {
    sql -e "SELECT COUNT(*) FROM \`$1\`.\`$2\`;" 2>/dev/null || echo "-"
}

printf '\n%-28s %10s %10s\n' "table" "backup" "live now"
printf '%-28s %10s %10s\n' "-----" "------" "--------"
total=0
for table in $tables; do
    restored="$(count "$SCRATCH" "$table")"
    live="$(count "$LIVE" "$table")"
    mark=""
    [ "$restored" != "$live" ] && mark="  (changed since the backup)"
    printf '%-28s %10s %10s%s\n' "$table" "$restored" "$live" "$mark"
    total=$((total + 1))
done

echo
echo "OK: $(basename "$BACKUP") restored ${total} tables into an empty database."
echo "Rows that differ from the live database were added or removed after the backup was taken."
