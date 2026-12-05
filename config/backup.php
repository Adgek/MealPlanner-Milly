<?php

/*
|--------------------------------------------------------------------------
| The nightly database backup (MM-10)
|--------------------------------------------------------------------------
|
| `php artisan milly:backup` dumps MySQL with mysqldump, gzips it and writes it
| outside the container. The scheduler runs it with --if-due, which makes one
| backup a day at BACKUP_AT, or as soon as the machine is next up after that.
|
| These are machine settings, not household ones, so they live in .env rather
| than on the Settings page: they describe this machine's disks, and a value that
| decides how many backups to keep must not live in the database it protects, nor
| on a page anyone on the wifi can open with no login. docs/decisions.md has the
| reasoning ("What MM-10 added").
|
*/

return [

    // Where backups are written, inside the container. compose.yaml mounts the
    // host's BACKUP_DIR here and says so with BACKUP_PATH. Outside compose (the
    // tests) it falls back to a folder under storage/.
    'path' => env('BACKUP_PATH') ?: storage_path('app/backups'),

    // Where each backup is copied, inside the container, so it also exists off the
    // machine. compose.yaml sets BACKUP_COPY_PATH only when BACKUP_COPY_DIR names a
    // folder on the host. Empty means "not copied anywhere", and `milly:doctor`
    // says so.
    'copy_path' => env('BACKUP_COPY_PATH') ?: null,

    // How many backups to keep, in each folder: the newest ones. A count rather
    // than an age, so a machine that was off for a fortnight comes back to the same
    // number of backups rather than to one.
    'keep' => env('BACKUP_KEEP', 7),

    // When the daily backup is made, on the kitchen clock, as HH:MM.
    'at' => env('BACKUP_AT', '03:30'),

    // The dump tool. The image copies MySQL's own from mysql:8.4 (Dockerfile).
    'mysqldump' => env('MYSQLDUMP_BINARY', 'mysqldump'),

    // How long one dump may take before it is given up, in seconds.
    'timeout' => 600,

];
