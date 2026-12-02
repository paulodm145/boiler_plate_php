<?php

use App\Core\Env;

return [
    // database (advisory lock no Postgres, GET_LOCK no MySQL) ou redis (ainda nao implementado).
    'driver' => strtolower(trim((string) Env::get('LOCK_DRIVER', 'database'))) ?: 'database',
];
