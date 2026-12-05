#!/bin/bash
# Put a backup back as the household's database (MM-10). DESTRUCTIVE.
#
#   make restore BACKUP=milly-YYYY-MM-DD-HHMMSS.sql.gz
#
# which stops `app` and `scheduler` first, so nothing writes or posts halfway, runs
#
#   docker compose exec db bash /milly/restore.sh milly-YYYY-MM-DD-HHMMSS.sql.gz --yes
#
# and starts them again, which migrates anything newer than the backup. Everything
# in the database since the backup was taken is lost.
#
# The database is dropped and made again, empty, before the backup goes in, so no
# table from after the backup is left behind. The app's user keeps its access: its
# grant is on the database's name, not on the database.
set -euo pipefail

LIVE="${MYSQL_DATABASE:?MYSQL_DATABASE is not set}"
export MYSQL_PWD="${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD is not set}"

if [ $# -lt 1 ] || [ -z "$1" ]; then
    echo "Name the backup to restore, like: make restore BACKUP=milly-2026-01-11-033000.sql.gz" >&2
    echo "The backups are:" >&2
    ls -1 /backups/milly-*.sql.gz 2>/dev/null | xargs -n1 basename >&2 || echo "  (none)" >&2
    exit 1
fi

BACKUP="/backups/$(basename "$1")"

if [ ! -f "$BACKUP" ]; then
    echo "There is no backup called $(basename "$1") in the backup folder." >&2
    exit 1
fi

if [ "${2:-}" != "--yes" ]; then
    echo "This replaces everything in the database ${LIVE} with $(basename "$BACKUP")." >&2
    echo "Run it again with --yes as the last word to go ahead." >&2
    exit 1
fi

gzip --test "$BACKUP"

echo "Replacing the database ${LIVE} with $(basename "$BACKUP")..."
mysql --user=root -e "DROP DATABASE IF EXISTS \`${LIVE}\`; CREATE DATABASE \`${LIVE}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "$BACKUP" | mysql --user=root "$LIVE"

tables="$(mysql --user=root --batch --skip-column-names -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${LIVE}';")"
echo "Restored ${tables} tables into ${LIVE}."
