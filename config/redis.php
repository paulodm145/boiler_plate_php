<?php

use App\Core\Env;

// Redis para cache, fila e locks (CACHE_DRIVER/QUEUE_DRIVER/LOCK_DRIVER=redis).
// Cliente: extensao phpredis. Cada uso fica num banco logico proprio, para um
// FLUSHDB de cache nunca apagar jobs.
return [
    'host' => (string) (Env::get('REDIS_HOST', '127.0.0.1') ?: '127.0.0.1'),
    'port' => (int) (Env::get('REDIS_PORT', '6379') ?: 6379),
    'password' => (string) Env::get('REDIS_PASSWORD', ''),
    // Segundos para conectar; leitura sem limite (o worker bloqueia em BLPOP).
    'timeout' => (float) (Env::get('REDIS_TIMEOUT', '2') ?: 2),
    // Prefixo de todas as chaves, para duas aplicacoes dividirem um Redis.
    'prefix' => (string) Env::get('REDIS_PREFIX', 'app:'),
    'databases' => [
        'cache' => (int) Env::get('REDIS_CACHE_DB', '1'),
        'queue' => (int) Env::get('REDIS_QUEUE_DB', '0'),
        'lock' => (int) Env::get('REDIS_LOCK_DB', '0'),
    ],
];
