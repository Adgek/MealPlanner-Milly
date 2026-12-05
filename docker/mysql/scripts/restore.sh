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
# The live database is never emptied on a guess (MM-10 review). The backup is loaded
# into an empty scratch database first; only once every statement in it has gone in
# are its tables swapped in, all of them in one RENAME TABLE, which MySQL does
# atomically. A backup that fails to load leaves the database exactly as it was. The
# tables it replaces are dropped afterwards, along with any table newer than the
# backup, which the app's migrations put back when it starts. The app's user keeps
# its access: its grant is on the database's name, not on the tables.
set -euo pipefail

LIVE="${MYSQL_DATABASE:?MYSQL_DATABASE is not set}"
INCOMING="${LIVE}_restore_incoming"
OUTGOING="${LIVE}_before_restore"
export MYSQL_PWD="${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD is not set}"

sql() { mysql --user=root --batch --skip-column-names "$@"; }

if [ $# -lt 1 ] || [ -z "$1" ]; then
    echo "Name the backup to restore, like: make restore BACKUP=milly-2026-01-11-033000.sql.gz" >&2
    echo "The backups are:" >&2
    ls -1 /backups/milly-*.sql.gz 2>/dev/null | xargs -n1 basename >&2 || echo "  (none)" >&2
    exit 1
fi

BACKUP="/backups/$(basename "$1")"

if [ ! -f "$BACKUP" ]; then
    echo "There is no backup called $(basename "$1") in the backup folder. Nothing was changed." >&2
    exit 1
fi

if [ "${2:-}" != "--yes" ]; then
    echo "This replaces everything in the database ${LIVE} with $(basename "$BACKUP")." >&2
    echo "Run it again with --yes as the last word to go ahead." >&2
    exit 1
fi

gzip --test "$BACKUP"

sql -e "DROP DATABASE IF EXISTS \`${INCOMING}\`; DROP DATABASE IF EXISTS \`${OUTGOING}\`;
        CREATE DATABASE \`${INCOMING}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
        CREATE DATABASE \`${OUTGOING}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
trap 'sql -e "DROP DATABASE IF EXISTS \`${INCOMING}\`; DROP DATABASE IF EXISTS \`${OUTGOING}\`;"' EXIT

echo "Loading $(basename "$BACKUP") into an empty database first..."
if ! gunzip -c "$BACKUP" | mysql --user=root "$INCOMING"; then
    echo "The backup did not load, so ${LIVE} was not touched." >&2
    exit 1
fi

tables() {
    sql -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '$1' AND table_type = 'BASE TABLE' ORDER BY table_name;"
}

incoming="$(tables "$INCOMING")"

if [ -z "$incoming" ]; then
    echo "The backup loaded no tables at all, so ${LIVE} was not touched." >&2
    exit 1
fi

# One statement: the live tables out, the backup's in. Either all of it happens or none.
renames=()
for table in $(tables "$LIVE"); do
    renames+=("\`${LIVE}\`.\`${table}\` TO \`${OUTGOING}\`.\`${table}\`")
done
for table in $incoming; do
    renames+=("\`${INCOMING}\`.\`${table}\` TO \`${LIVE}\`.\`${table}\`")
done

echo "Swapping it in..."
sql -e "RENAME TABLE $(IFS=,; echo "${renames[*]}");"

echo "Restored $(echo "$incoming" | wc -l | tr -d ' ') tables into ${LIVE} from $(basename "$BACKUP")."
