<?php

/*
|--------------------------------------------------------------------------
| Outside checks: the dead man's switches (MM-10)
|--------------------------------------------------------------------------
|
| A machine at home that is off, asleep or offline cannot say so itself. So the
| app tells an outside service each time something it is responsible for has
| happened, and that service alerts the household when the news stops coming.
| Any "dead man's switch" service with a ping URL works: healthchecks.io,
| Cronitor, Better Stack, Uptime Kuma's push monitors. The README says how to set
| one up.
|
| Each is one URL, kept in .env like the Slack token: whoever has it can report
| a post that never went out. Empty means the check is not set up, and nothing
| is sent; `milly:doctor` says so.
|
*/

return [

    // Pinged once per shop, after the shopping-day post has gone to Slack (MM-9).
    'missed_post_ping_url' => env('MISSED_POST_PING_URL') ?: null,

    // Pinged once a day, after the day's backup has been written (and copied).
    'missed_backup_ping_url' => env('MISSED_BACKUP_PING_URL') ?: null,

    // Seconds to wait for the service. Short: the post has already gone, and a
    // ping that fails is tried again on the next run.
    'timeout' => 10,

];
