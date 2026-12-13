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
# Then the recipe photos (MM-35): the backup's photos file
# (milly-YYYY-MM-DD-HHMMSS.photos.tar, beside the dump) is unpacked into a scratch
# folder, and every recipe the restored database says has a photo must find both of
# its files there, each a JPEG. A recipe whose photo did not come back fails the check.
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

PHOTOS="${BACKUP%.sql.gz}.photos.tar"
UNPACKED="$(mktemp -d /tmp/milly-restore-check-photos.XXXXXX)"

sql -e "DROP DATABASE IF EXISTS \`${SCRATCH}\`; CREATE DATABASE \`${SCRATCH}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
trap 'sql -e "DROP DATABASE IF EXISTS \`${SCRATCH}\`;"; rm -rf "$UNPACKED"' EXIT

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

# --- The recipe photos (MM-35) ---------------------------------------------------

# The photo keys a database names. None for a backup older than photos, which has no
# photo column; any other failure to read them fails the check rather than passing it.
photo_keys() {
    local has_column
    has_column="$(sql -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '$1' AND table_name = 'recipes' AND column_name = 'photo';")"
    if [ "$has_column" = "0" ]; then
        return 0
    fi
    sql -e "SELECT photo FROM \`$1\`.\`recipes\` WHERE photo IS NOT NULL ORDER BY photo;"
}

is_jpeg() {
    [ -s "$1" ] && [ "$(od -An -tx1 -N3 "$1" | tr -d ' \n')" = "ffd8ff" ]
}

keys="$(photo_keys "$SCRATCH")" || { echo "FAILED: the restored database's recipe photos could not be read, so the photos were not checked." >&2; exit 1; }
wanted=0
[ -n "$keys" ] && wanted="$(printf '%s\n' "$keys" | wc -l | tr -d ' ')"
live_keys="$(photo_keys "$LIVE" || true)"
live_wanted=0
[ -n "$live_keys" ] && live_wanted="$(printf '%s\n' "$live_keys" | wc -l | tr -d ' ')"

echo
if [ ! -f "$PHOTOS" ]; then
    if [ "$wanted" -gt 0 ]; then
        echo "FAILED: ${wanted} recipes in this backup have a photo, but there is no $(basename "$PHOTOS") beside it, so their pictures would not come back." >&2
        exit 1
    fi
    echo "Photos: none in this backup, and no recipe in it has one (${live_wanted} have one now)."
else
    echo "Checking the photos in $(basename "$PHOTOS") ($(du -h "$PHOTOS" | cut -f1))..."
    if ! tar -xf "$PHOTOS" -C "$UNPACKED"; then
        echo "FAILED: $(basename "$PHOTOS") could not be unpacked, so the photos would not come back." >&2
        exit 1
    fi
    unpacked="$(find "$UNPACKED" -maxdepth 1 -type f \( -name '*-large.jpg' -o -name '*-small.jpg' \) ! -name '._*' | wc -l | tr -d ' ')"

    missing=0
    for key in $keys; do
        for size in large small; do
            if ! is_jpeg "${UNPACKED}/${key}-${size}.jpg"; then
                echo "  missing or not a picture: ${key}-${size}.jpg" >&2
                missing=$((missing + 1))
            fi
        done
    done

    printf '\n%-28s %10s %10s\n' "recipes with a photo" "$wanted" "$live_wanted"
    printf '%-28s %10s\n' "photo files unpacked" "$unpacked"

    if [ "$missing" -gt 0 ]; then
        echo
        echo "FAILED: ${missing} photo files the restored recipes need are not in $(basename "$PHOTOS"), so those pictures would not come back." >&2
        exit 1
    fi
    echo
    echo "Photos: every one of the ${wanted} recipes with a photo has both sizes in the backup, each a JPEG."
fi

echo
echo "OK: $(basename "$BACKUP") restored ${total} tables into an empty database."
echo "Rows that differ from the live database were added or removed after the backup was taken."
