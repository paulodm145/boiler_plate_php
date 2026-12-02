<?php

use App\Core\Env;

// Dados gerais da aplicacao. O .env so e lido aqui (e nos outros config/*.php);
// o codigo usa config('app.url'), ja no tipo certo.
return [
    'name' => Env::get('APP_NAME', '') ?: 'App',
    // "Production", " production " (editado a mao) tambem contam como producao.
    'env' => strtolower(trim((string) Env::get('APP_ENV', 'production'))) ?: 'production',
    'debug' => Env::get('APP_DEBUG', 'false') === 'true',
    'url' => rtrim((string) Env::get('APP_URL', ''), '/'),
];
