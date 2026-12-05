#!/bin/bash
# The `scheduler` container's loop (MM-10): `php artisan schedule:run` at the top of
# every minute, each one a fresh process.
#
# Why not `artisan schedule:work`, which MM-2 started with: schedule:work loads .env
# once, into its own environment, and every minute's schedule:run inherits that copy.
# A value changed in .env afterwards (a new Slack token, a new database password, a
# ping URL) was not seen until someone restarted the container, and the README said
# "nothing needs restarting". Found while walking MM-10: after a database password
# change the scheduler kept the old one and every run was refused. Here the shell
# never reads .env, so each run reads it as it is now.
#
# Each run goes to the background so a slow job does not push the next minute back;
# withoutOverlapping() in routes/console.php keeps a job from running twice.
#
# On `docker compose stop` (SIGTERM) no new run is started, and the runs already
# going are waited for, so a post half-way to Slack or a dump half-written is
# finished rather than cut off (MM-10 review). compose.yaml gives the container
# stop_grace_period to do it in; a run still going after that is killed, and its
# lock lapses on its own (withoutOverlapping's expiry).
set -uo pipefail

stopping=0
sleeper=

stop() {
    stopping=1
    [ -n "$sleeper" ] && kill "$sleeper" 2>/dev/null
}

trap stop TERM INT

echo "[scheduler] running the schedule at the top of every minute"

while [ "$stopping" -eq 0 ]; do
    # Sleep to the start of the next minute, in a way the trap can interrupt.
    sleep $((60 - 10#$(date +%S))) &
    sleeper=$!
    wait "$sleeper"
    sleeper=

    [ "$stopping" -eq 0 ] || break

    php artisan schedule:run --no-interaction &
done

if [ -n "$(jobs -rp)" ]; then
    echo "[scheduler] stopping: waiting for the runs under way to finish"
    # `wait` returns early if another signal arrives; keep waiting until none are left.
    while [ -n "$(jobs -rp)" ]; do
        wait
    done
fi

echo "[scheduler] stopped"
exit 0
