#!/bin/bash
# Change a database password on a database that already has data (MM-10).
#
#   docker compose exec db bash /milly/change-password.sh app     # the app's user, DB_PASSWORD
#   docker compose exec db bash /milly/change-password.sh root    # MySQL's root, DB_ROOT_PASSWORD
#
# MySQL reads DB_PASSWORD and DB_ROOT_PASSWORD from .env only when its volume is
# new, so changing .env alone locks the app out. This changes the password inside
# MySQL; then put the same one in .env and run `docker compose up -d`. It asks for
# the new password, so it never lands in the shell's history.
set -euo pipefail

export MYSQL_PWD="${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD is not set}"

case "${1:-}" in
app)
    accounts=("'${MYSQL_USER:?MYSQL_USER is not set}'@'%'")
    setting=DB_PASSWORD
    ;;
root)
    accounts=("'root'@'%'" "'root'@'localhost'")
    setting=DB_ROOT_PASSWORD
    ;;
*)
    echo "Say whose password: 'app' (DB_PASSWORD) or 'root' (DB_ROOT_PASSWORD)." >&2
    exit 1
    ;;
esac

read -r -s -p "New ${setting}: " password
echo
read -r -s -p "The same again: " again
echo

if [ -z "$password" ] || [ "$password" != "$again" ]; then
    echo "The two did not match, or were empty. Nothing was changed." >&2
    exit 1
fi

if [[ "$password" == *"'"* || "$password" == *'\'* || "$password" == *'"'* || "$password" == *'#'* || "$password" == *' '* || "$password" == *'$'* ]]; then
    echo "Leave out quotes, backslashes, spaces, # and \$: each means something in .env or the shell. Nothing was changed." >&2
    exit 1
fi

for account in "${accounts[@]}"; do
    # 'root'@'localhost' may not exist on every install; only change what is there.
    user="${account%%@*}"
    host="${account##*@}"
    exists="$(mysql --user=root --batch --skip-column-names -e "SELECT COUNT(*) FROM mysql.user WHERE user = ${user} AND host = ${host};")"
    if [ "$exists" = "1" ]; then
        # On stdin, from a shell builtin: on the command line (`mysql -e`) the new
        # password would be visible to anyone running `ps` (MM-10 review).
        printf "ALTER USER %s IDENTIFIED BY '%s';\n" "$account" "$password" | mysql --user=root
    fi
done

echo "Changed in MySQL. Now set ${setting}=<the new password> in .env, then run: docker compose up -d"
echo "Until .env says the same, the app (or the db healthcheck, for root) cannot log in."
