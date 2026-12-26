#!/usr/bin/env bats
# Tests for scripts/deploy.sh. Copy to tests/deploy.bats. Runs fully offline:
# a local bare repo stands in for GitHub, fake ssh/docker/curl for the server.

setup() {
  W="$BATS_TEST_TMPDIR"
  export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t
  mkdir -p "$W/bin" "$W/srv/docker/app"
  echo 0 >"$W/curl_exit"

  # Fake server: "ssh host cmd" runs cmd locally with HOME pointed at $W/srv.
  cat >"$W/bin/ssh" <<FAKE
#!/usr/bin/env bash
shift
export HOME="$W/srv"
if [[ \$# -gt 0 ]]; then bash -c "\$*"; else bash -s; fi
FAKE
  # shellcheck disable=SC2016 # $* and $(...) must expand inside the fakes, not here
  printf '#!/usr/bin/env bash\necho "docker $*" >>"%s/docker.log"\n' "$W" >"$W/bin/docker"
  # shellcheck disable=SC2016
  printf '#!/usr/bin/env bash\nexit "$(cat "%s/curl_exit")"\n' "$W" >"$W/bin/curl"
  chmod +x "$W/bin/"*
  export PATH="$W/bin:$PATH"

  git init -q --bare "$W/origin.git"
  git init -q -b main "$W/proj"
  cd "$W/proj" || return
  git commit -q --allow-empty -m v1
  git remote add origin "$W/origin.git"
  git push -q origin main
  git clone -q "$W/origin.git" "$W/srv/apps/app"

  mkdir scripts
  cp "$BATS_TEST_DIRNAME/../scripts/deploy.sh" scripts/
  cat >deploy.local.env <<ENV
DEPLOY_SSH=fakehost
DEPLOY_APP_DIR=apps/app
DEPLOY_STACK_DIR=docker/app
DEPLOY_REF=main
DEPLOY_HEALTH_URL=http://fakehost/up
DEPLOY_BACKUP_CMD="echo dump"
DEPLOY_POST_CMD="echo migrated"
ENV
}

server_sha() { git -C "$W/srv/apps/app" rev-parse HEAD; }

@test "deploys origin/main, backs up, runs post cmd and logs ok" {
  run scripts/deploy.sh
  [ "$status" -eq 0 ]
  [[ $output == *"Deployed"*"OK"* ]]
  [[ $output == *"migrated"* ]]
  [ "$(server_sha)" = "$(git rev-parse origin/main)" ]
  grep -q "compose up -d --build" "$W/docker.log"
  [ "$(gzip -dc "$W"/srv/docker/app/backups/*.sql.gz)" = "dump" ]
  grep -q " main ok$" "$W/srv/docker/app/DEPLOYS.log"
}

@test "works with empty optional commands" {
  sed -i.bak -e 's/^DEPLOY_BACKUP_CMD=.*/DEPLOY_BACKUP_CMD=/' -e 's/^DEPLOY_POST_CMD=.*/DEPLOY_POST_CMD=/' deploy.local.env
  run scripts/deploy.sh
  [ "$status" -eq 0 ]
  [ -z "$(ls "$W/srv/docker/app/backups")" ]
}

@test "commands that read stdin don't swallow the rest of the remote script" {
  # `docker compose exec -T` forwards stdin; `cat` stands in for that here.
  sed -i.bak -e 's/^DEPLOY_BACKUP_CMD=.*/DEPLOY_BACKUP_CMD="cat \&\& echo dump"/' \
    -e 's/^DEPLOY_POST_CMD=.*/DEPLOY_POST_CMD="cat \&\& echo migrated"/' deploy.local.env
  run scripts/deploy.sh
  [ "$status" -eq 0 ]
  grep -q "compose up -d --build" "$W/docker.log"
  [[ $output == *"migrated"* ]]
  [ "$(gzip -dc "$W"/srv/docker/app/backups/*.sql.gz)" = "dump" ]
}

@test "starts the database, without recreating it, before the backup" {
  # Otherwise the first deploy aborts: there is no running database to dump yet.
  echo 'DEPLOY_DB_SERVICE=db' >>deploy.local.env
  sed -i.bak 's/^DEPLOY_BACKUP_CMD=.*/DEPLOY_BACKUP_CMD="docker compose exec -T db dump"/' deploy.local.env
  run scripts/deploy.sh
  [ "$status" -eq 0 ]
  [ "$(sed -n 1p "$W/docker.log")" = "docker compose up -d --wait --no-recreate db" ]
  [ "$(sed -n 2p "$W/docker.log")" = "docker compose exec -T db dump" ]
}

@test "a failing backup stops the deploy before the app is touched, and logs FAILED" {
  sed -i.bak 's/^DEPLOY_BACKUP_CMD=.*/DEPLOY_BACKUP_CMD="false \&\& echo dump"/' deploy.local.env
  run scripts/deploy.sh
  [ "$status" -eq 1 ]
  [ ! -f "$W/docker.log" ]
  grep -q " main FAILED$" "$W/srv/docker/app/DEPLOYS.log"
}

@test "a failing post command exits 1 and logs FAILED" {
  sed -i.bak 's/^DEPLOY_POST_CMD=.*/DEPLOY_POST_CMD=false/' deploy.local.env
  run scripts/deploy.sh
  [ "$status" -eq 1 ]
  [[ $output == *"Roll back"* ]]
  grep -q " main FAILED$" "$W/srv/docker/app/DEPLOYS.log"
}

@test "refuses a commit that is not pushed to origin" {
  git commit -q --allow-empty -m local-only
  run scripts/deploy.sh HEAD
  [ "$status" -eq 1 ]
  [[ $output == *"not pushed to origin"* ]]
  [ ! -f "$W/docker.log" ]
}

@test "refuses when the server's checkout has uncommitted changes, and keeps them" {
  # They would end up in the image without being in git.
  echo edited >"$W/srv/apps/app/work.txt"
  run scripts/deploy.sh
  [ "$status" -eq 1 ]
  [[ $output == *"uncommitted changes"* ]]
  [ ! -f "$W/docker.log" ]
  [ "$(cat "$W/srv/apps/app/work.txt")" = "edited" ]
}

@test "a branch name deploys origin's copy, not local unpushed commits" {
  git commit -q --allow-empty -m local-only
  run scripts/deploy.sh main
  [ "$status" -eq 0 ]
  [ "$(server_sha)" = "$(git rev-parse origin/main)" ]
}

@test "rolls back to an older pushed sha" {
  old="$(git rev-parse HEAD)"
  git commit -q --allow-empty -m v2
  git push -q origin main
  scripts/deploy.sh
  run scripts/deploy.sh "$old"
  [ "$status" -eq 0 ]
  [ "$(server_sha)" = "$old" ]
}

@test "failing health check exits 1 and logs FAILED" {
  echo 22 >"$W/curl_exit"
  run scripts/deploy.sh
  [ "$status" -eq 1 ]
  [[ $output == *"Roll back"* ]]
  grep -q " main FAILED$" "$W/srv/docker/app/DEPLOYS.log"
}

@test "fails clearly without deploy.local.env" {
  rm deploy.local.env
  run scripts/deploy.sh
  [ "$status" -eq 1 ]
  [[ $output == *"Missing deploy.local.env"* ]]
}
