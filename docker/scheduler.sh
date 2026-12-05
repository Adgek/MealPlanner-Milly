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
set -uo pipefail

trap 'echo "[scheduler] stopping"; exit 0' TERM INT

echo "[scheduler] running the schedule at the top of every minute"

while true; do
    # Sleep to the start of the next minute, in a way the trap can interrupt.
    sleep $((60 - 10#$(date +%S))) &
    wait $!

    php artisan schedule:run --no-interaction &
done
