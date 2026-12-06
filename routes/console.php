<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console commands and scheduled work
|--------------------------------------------------------------------------
|
| The `scheduler` container runs `php artisan schedule:run` every minute
| (docker/scheduler.sh), which reads this file each time. It evaluates the
| schedule against app.schedule_timezone — the household's 'time_zone' setting,
| falling back to HOUSEHOLD_TIMEZONE before the database can be read — so a time
| written here is the time on the kitchen wall.
|
| The jobs that belong here:
|
|   - MM-9  post the plan and the grocery list the evening before each shop
|           (milly:post-plan). It runs every minute and decides for itself
|           whether a post is due, from the plan_post_time setting, so a change
|           on the Settings page takes effect without touching this file, and a
|           scheduler that was off at 7:00 pm posts when it is next up. Each shop
|           is posted once, whatever the number of runs (ShoppingDayPost).
|   - MM-10 ping the outside missed-post check once each shop is posted. Part of
|           milly:post-plan's scheduled run, not a job of its own (MissedPostAlert).
|   - MM-10 the daily mysqldump backup (milly:backup --if-due).
|   - MM-13 the Slack reminders (milly:remind): what to start ahead, the shop, the
|           prep block and tonight's dinner. Every minute, deciding for itself from
|           Settings, like the post; each reminder is sent once (ReminderPost).
|
| Read the times from Settings (MM-4) rather than hard-coding them, and prefer
| Schedule::command(...) over closures so each job can be tested on its own.
|
*/

// Its output goes to a log, because schedule:run would otherwise discard it: the
// one sentence that says why a post did not go out. A quiet run prints nothing, so the
// file only grows when something has been said.
//
// withoutOverlapping: a run still waiting on Slack is not joined by the next minute's.
// The claim already stops a double post; this stops the second run from spending a
// minute being refused. The lock expires after 5 minutes, not Laravel's default of a
// day, so a run killed halfway (a restart, out of memory) does not hold it overnight.
Schedule::command('milly:post-plan')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->appendOutputTo(storage_path('logs/post-plan.log'));

// The daily backup (MM-10). It runs every fifteen minutes and decides for itself, like
// the post: today's backup is made once the kitchen clock passes BACKUP_AT, or as soon
// as the machine is next up after that, and every other run only copies what the
// off-machine folder is missing and keeps the newest BACKUP_KEEP. A quiet run prints
// nothing, so the log only grows when something happened.
//
// withoutOverlapping(30): a dump of a household's database takes seconds, but one
// stuck on a sleeping NAS should not be joined by the next; the lock lapses after half
// an hour, so a run killed halfway does not stop tomorrow's.
Schedule::command('milly:backup --if-due')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/backup.log'));

// The Slack reminders (MM-13): the prep to start ahead, the shop, the prep block and
// tonight's dinner. Every minute, and it decides for itself what is due, from the
// times on the Settings page, as milly:post-plan does: a change there takes effect on
// the next minute, and a reminder the machine was off for goes out late, never early.
// Each is sent once (reminder_posts). Its own command and its own lock, so a post
// waiting on Slack does not hold a reminder up, nor the other way round.
Schedule::command('milly:remind')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->appendOutputTo(storage_path('logs/remind.log'));
