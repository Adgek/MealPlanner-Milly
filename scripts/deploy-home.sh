#!/usr/bin/env bash
# Rebuild and restart the stack at home from this checkout.
#
# The stack lives in its own folder (by default ~/docker/mealplanner-milly) with its
# own docker-compose.yml, Dockerfile and app.env. Its image is built from this repo
# (`build.context: ${PROJECT_DIR}`) and the code is baked in, so nothing is copied:
# a deploy is a rebuild. The image migrates the database itself when it starts.
#
# The post-merge hook runs this after a `git pull` on main (`make hooks` installs it).
# By hand: `make deploy`, or `scripts/deploy-home.sh`.
#
# Where the docker folder is, the first one that is set:
#   MILLY_DOCKER_DIR=/path scripts/deploy-home.sh
#   git config milly.dockerDir /path        (remembered for this clone only)
#   ~/docker/mealplanner-milly
set -euo pipefail

say()  { printf '\033[36m[deploy]\033[0m %s\n' "$*"; }
warn() { printf '\033[33m[deploy]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[31m[deploy]\033[0m %s\n' "$*" >&2; exit 1; }

project_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
docker_dir="${MILLY_DOCKER_DIR:-$(git -C "$project_dir" config --get milly.dockerDir || true)}"
docker_dir="${docker_dir:-$HOME/docker/mealplanner-milly}"
docker_dir="${docker_dir%/}"

[ -f "$docker_dir/docker-compose.yml" ] \
    || die "There is no docker-compose.yml in $docker_dir. Point at the right folder with: git config milly.dockerDir /path/to/it"
[ -f "$docker_dir/app.env" ] || die "There is no app.env in $docker_dir."
command -v docker >/dev/null || die "docker is not installed, or not on PATH."

# The last value of KEY in app.env, exactly as written (quotes included: compose reads
# quotes the same way in both files).
app_env() { sed -n "s/^[[:space:]]*$1[[:space:]]*=//p" "$docker_dir/app.env" | tail -n 1; }

random_secret() { LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c 32 || true; }

# --- The compose .env -------------------------------------------------------
# docker-compose.yml fills ${PROJECT_DIR}, ${DOCKER_DIR}, ${PORT} and ${DB_*} from a
# file called .env beside it. app.env does not count: it only reaches the app
# container. So the .env is written once, from app.env, and never overwritten.
env_file="$docker_dir/.env"

if [ ! -f "$env_file" ]; then
    say "There is no $env_file yet: writing one from app.env."

    db_database="$(app_env DB_DATABASE)"
    db_username="$(app_env DB_USERNAME)"
    db_password="$(app_env DB_PASSWORD)"
    [ -n "$db_database" ] && [ -n "$db_username" ] && [ -n "$db_password" ] \
        || die "app.env needs DB_DATABASE, DB_USERNAME and DB_PASSWORD set before a .env can be written. Nothing was changed."

    db_root_password="$(app_env DB_ROOT_PASSWORD)"
    [ -n "$db_root_password" ] || db_root_password="$(random_secret)"

    # Written private from the start: it holds the database passwords.
    (
        umask 077
        cat >"$env_file" <<EOF
# Read by docker compose for the \${...} values in docker-compose.yml.
# Written by scripts/deploy-home.sh on $(date +%F). The script never overwrites it.
# The DB_* values must match app.env, or the app cannot log in to MySQL.
PROJECT_DIR=$project_dir
DOCKER_DIR=$docker_dir
PORT=8000
DB_DATABASE=$db_database
DB_USERNAME=$db_username
DB_PASSWORD=$db_password
DB_ROOT_PASSWORD=$db_root_password
EOF
    )
    say "Wrote $env_file (port 8000). Edit it to change the port."
fi

# Every value docker-compose.yml needs, present and not empty.
for key in PROJECT_DIR DOCKER_DIR PORT DB_DATABASE DB_USERNAME DB_PASSWORD DB_ROOT_PASSWORD; do
    grep -qE "^${key}=.+" "$env_file" || die "$env_file has no value for $key. Add it, then run make deploy."
done

env_project_dir="$(sed -n 's/^PROJECT_DIR=//p' "$env_file" | tail -n 1)"
[ "${env_project_dir%/}" = "$project_dir" ] \
    || warn "$env_file builds from $env_project_dir, not from this checkout ($project_dir)."

app_db_host="$(app_env DB_HOST)"
[ -z "$app_db_host" ] || [ "$app_db_host" = db ] \
    || warn "app.env has DB_HOST=$app_db_host; in this stack MySQL is the service called db."

# --- Rebuild and restart ----------------------------------------------------
cd "$docker_dir"
say "Building the image from $project_dir and restarting (the first build takes a few minutes)..."
docker compose up -d --build

# The app migrates and then serves; a failed migration stops the container.
sleep 5
if docker compose ps --status running --services | grep -qx app; then
    say "Done: the app is running on port $(sed -n 's/^PORT=//p' "$env_file" | tail -n 1)."
else
    warn "The app container is not running. Its last lines:"
    docker compose logs --tail 30 app >&2 || true
    exit 1
fi
