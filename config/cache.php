<?php

use App\Core\Env;

return [
    // database (tabela cache: UNLOGGED no Postgres, InnoDB no MySQL) ou redis (ainda nao implementado).
    'driver' => strtolower(trim((string) Env::get('CACHE_DRIVER', 'database'))) ?: 'database',
    // Prefixo das chaves, para duas aplicacoes no mesmo banco.
    'prefix' => (string) Env::get('CACHE_PREFIX', ''),
];
