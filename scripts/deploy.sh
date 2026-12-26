#!/usr/bin/env bash
# Deploy a git ref to the home server. Usage: scripts/deploy.sh [ref]
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
[[ -f deploy.local.env ]] || {
  echo "Missing deploy.local.env (copy deploy.example.env)"
  exit 1
}
# shellcheck source=/dev/null
source deploy.local.env

REF="${1:-$DEPLOY_REF}"
git fetch -q origin
# Branch names resolve to origin's copy; anything else (sha, tag, HEAD) resolves locally.
if [[ $REF != HEAD ]] && git show-ref --verify -q "refs/remotes/origin/$REF"; then
  SHA="$(git rev-parse "origin/$REF^{commit}")"
else
  SHA="$(git rev-parse --verify "$REF^{commit}")"
fi
# Process substitution, not a pipe: `grep -q` exiting early must not trip pipefail.
grep -q "origin/" < <(git branch -r --contains "$SHA") || {
  echo "$REF ($SHA) is not pushed to origin"
  exit 1
}
SHORT="${SHA:0:7}"

echo "Deploying $REF ($SHORT) to $DEPLOY_SSH"
# Unquoted heredoc on purpose: config values expand locally, \$-escaped ones remotely.
# The { } </dev/null makes bash read the whole script before running it; otherwise a
# command that reads stdin (docker compose exec -T) eats the remaining lines.
# The backup runs in ( ) so that pipefail also catches a failure early in an && chain.
RESULT=ok
# shellcheck disable=SC2087
ssh "$DEPLOY_SSH" bash -s <<REMOTE || RESULT=FAILED
{
set -euo pipefail
cd ~/$DEPLOY_APP_DIR
[[ -z "\$(git status --porcelain)" ]] || {
  echo "~/$DEPLOY_APP_DIR on the server has uncommitted changes. Commit and push them, or remove them, first:"
  git status --short
  exit 1
}
git fetch -q origin && git checkout -q --detach $SHA
cd ~/$DEPLOY_STACK_DIR && mkdir -p -m 700 backups
${DEPLOY_DB_SERVICE:+docker compose up -d --wait --no-recreate $DEPLOY_DB_SERVICE}
${DEPLOY_BACKUP_CMD:+( $DEPLOY_BACKUP_CMD ) | gzip > backups/\$(date +%Y%m%d-%H%M%S)-$SHORT.sql.gz}
docker compose up -d --build
${DEPLOY_POST_CMD}
} </dev/null
REMOTE

if [[ $RESULT == ok ]]; then
  curl -fsS -o /dev/null --retry 5 --retry-delay 3 --retry-all-errors "$DEPLOY_HEALTH_URL" || RESULT=FAILED
fi
# shellcheck disable=SC2029 # the timestamp is meant to be taken locally
ssh "$DEPLOY_SSH" "echo '$(date +%Y-%m-%dT%H:%M:%S%z) $SHORT $REF $RESULT' >> ~/$DEPLOY_STACK_DIR/DEPLOYS.log"
[[ $RESULT == ok ]] || {
  echo "Deploy failed, see above. Roll back: scripts/deploy.sh <last-good-sha> (see DEPLOYS.log)"
  exit 1
}
echo "Deployed $SHORT OK"
