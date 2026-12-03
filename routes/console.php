<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console commands and scheduled work
|--------------------------------------------------------------------------
|
| The `scheduler` container runs `php artisan schedule:work`, which reads this
| file every minute. It evaluates the schedule against app.schedule_timezone —
| the household's 'time_zone' setting, falling back to HOUSEHOLD_TIMEZONE before
| the database can be read — so a time written here is the time on the kitchen
| wall.
|
| The jobs that belong here:
|
|   - MM-9  post the plan and the grocery list the evening before each shop
|           (milly:post-plan). It runs every minute and decides for itself
|           whether a post is due, from the plan_post_time setting, so a change
|           on the Settings page takes effect without touching this file, and a
|           scheduler that was off at 7:00 pm posts when it is next up. Each shop
|           is posted once, whatever the number of runs (ShoppingDayPost).
|   - MM-13 the reminder times themselves
|   - MM-10 the nightly mysqldump backup
|
| Read the times from Settings (MM-4) rather than hard-coding them, and prefer
| Schedule::command(...) over closures so each job can be tested on its own.
|
*/

// Its output goes to a log, because schedule:work would otherwise discard it: the
// one sentence that says why a post did not go out. A quiet run prints nothing, so the
// file only grows when something has been said.
Schedule::command('milly:post-plan')
    ->everyMinute()
    ->appendOutputTo(storage_path('logs/post-plan.log'));
