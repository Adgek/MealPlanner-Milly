#!/bin/bash
# Watch the missed-post alert fire, without signing up for anything (MM-10 demo).
#
#   bash docs/demos/MM-10-alert-walk.sh          # start it
#   bash docs/demos/MM-10-alert-walk.sh stop     # take it away again
#
# Runs a throwaway healthchecks.io (the open-source server) and a tiny "phone" that
# prints every alert it is sent, both on the stack's own Docker network. Creates one
# check with the schedule `milly:doctor` prints, a one-minute grace, and a webhook
# to the "phone", then prints the MISSED_POST_PING_URL to put in .env.
#
# Nothing here is the household's setup: their check lives at healthchecks.io (or
# similar) and alerts their phones. See the README, "The missed-post alert".
set -euo pipefail

if [ "${1:-}" = "stop" ]; then
    docker rm -f milly-demo-hc milly-demo-phone >/dev/null 2>&1 || true
    echo "Removed the demo check and the demo phone."
    exit 0
fi

network="$(docker inspect -f '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{end}}' "$(docker compose ps -q app)")"
# milly:doctor exits 1 while anything is left to set up, which is fine here.
cron="$( (docker compose exec -T app php artisan milly:doctor || true) | sed -n 's/.*as cron \.* *\([0-9].*[0-9]\) *$/\1/p')"
zone="$(docker compose exec -T app php artisan tinker --execute 'echo App\Settings\HouseholdSettings::timeZone();')"

docker rm -f milly-demo-hc milly-demo-phone >/dev/null 2>&1 || true

docker run -d --name milly-demo-phone --network "$network" --network-alias phone python:3-alpine \
    python -u -c '
import http.server, datetime
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", 0))).decode()
        print(datetime.datetime.now().strftime("%H:%M:%S UTC"), "ALERT:", body, flush=True)
        self.send_response(200); self.end_headers()
    def log_message(self, *a): pass
http.server.HTTPServer(("0.0.0.0", 9000), H).serve_forever()
' >/dev/null

docker run -d --name milly-demo-hc --network "$network" --network-alias hc \
    -e DB=sqlite -e DB_NAME=/tmp/hc.sqlite -e SECRET_KEY=milly-demo-only -e DEBUG=False \
    -e ALLOWED_HOSTS='*' -e SITE_ROOT=http://hc:8000 -e PING_ENDPOINT=http://hc:8000/ping/ \
    -e INTEGRATIONS_ALLOW_PRIVATE_IPS=True healthchecks/healthchecks:latest >/dev/null

echo "Starting healthchecks..."
until docker exec milly-demo-hc sh -c 'wget -q -O- http://127.0.0.1:8000/api/v3/status/ >/dev/null 2>&1 || curl -sf http://127.0.0.1:8000/ >/dev/null 2>&1 || python3 -c "import urllib.request;urllib.request.urlopen(\"http://127.0.0.1:8000/\")" >/dev/null 2>&1'; do sleep 2; done

code="$(docker exec -i milly-demo-hc sh -c 'cd /opt/healthchecks && ./manage.py shell 2>/dev/null' <<PY | tail -n1
import json
from datetime import timedelta
from django.contrib.auth.models import User
from hc.accounts.models import Project, Profile
from hc.api.models import Check, Channel
user = User.objects.create_user("household", "household@example.com", "demo")
Profile.objects.for_user(user)
project = Project.objects.create(owner=user, name="Milly")
check = Check.objects.create(project=project, name="Milly shopping-day post", kind="cron",
    schedule="${cron}", tz="${zone}", grace=timedelta(minutes=1))
phone = Channel.objects.create(project=project, kind="webhook", value=json.dumps({
    "method_down": "POST", "url_down": "http://phone:9000/", "body_down": "\$NAME is DOWN: the plan did not go out", "headers_down": {},
    "method_up": "POST", "url_up": "http://phone:9000/", "body_up": "\$NAME is back UP", "headers_up": {}}))
phone.checks.add(check)
print(check.code)
PY
)"

echo
echo "A check expecting a ping at: ${cron} (${zone}), with one minute's grace."
echo "Put this in .env:"
echo
echo "  MISSED_POST_PING_URL=http://hc:8000/ping/${code}"
echo
echo "then send its first ping, which is when a check starts watching:"
echo
echo "  docker compose exec app php -r 'echo file_get_contents(\"http://hc:8000/ping/${code}\");'"
echo
echo "and watch the phone:  docker logs -f milly-demo-phone"
