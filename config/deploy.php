<?php

/*
|--------------------------------------------------------------------------
| The machine at home (MM-10)
|--------------------------------------------------------------------------
|
| Read only by `milly:doctor`, which checks the home deploy against what
| docs/decisions.md asks of it. Nothing else in the app depends on these.
|
*/

return [

    // The address the web port is published on. compose.yaml passes it in;
    // 0.0.0.0 means every interface.
    'bind_address' => env('APP_BIND_ADDRESS', '0.0.0.0'),

    'port' => env('APP_PORT', '8000'),

    // Only to say whether it is still the development one. The app never connects
    // as root.
    'db_root_password' => env('DB_ROOT_PASSWORD'),

];
