<?php

use App\Core\Env;

// Conexoes com nome. A principal (`default`) usa sempre as variaveis DB_*,
// as que o instalador grava: os blocos mysql e pgsql leem as mesmas DB_* e o
// DB_CONNECTION escolhe qual vale. Use Database::connection('apelido') para
// uma conexao extra.
return [
    'default' => Env::get('DB_CONNECTION', 'mysql'),

    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => Env::get('DB_HOST', '127.0.0.1'),
            'port' => Env::get('DB_PORT', '3306'),
            'database' => Env::get('DB_DATABASE', 'app'),
            'username' => Env::get('DB_USERNAME', 'root'),
            'password' => Env::get('DB_PASSWORD', ''),
            'charset' => Env::get('DB_CHARSET', 'utf8mb4'),
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'host' => Env::get('DB_HOST', '127.0.0.1'),
            'port' => Env::get('DB_PORT', '5432'),
            'database' => Env::get('DB_DATABASE', 'app'),
            'username' => Env::get('DB_USERNAME', 'root'),
            'password' => Env::get('DB_PASSWORD', ''),
            'schema' => Env::get('DB_SCHEMA', 'public'),
        ],

        // Conexao extra: copie um bloco, de um apelido e um prefixo proprio no
        // .env (<APELIDO>_DB_*), ex.:
        // 'legado' => [
        //     'driver' => 'pgsql',
        //     'host' => Env::get('LEGADO_DB_HOST', '127.0.0.1'),
        //     'port' => Env::get('LEGADO_DB_PORT', '5432'),
        //     'database' => Env::get('LEGADO_DB_DATABASE', ''),
        //     'username' => Env::get('LEGADO_DB_USERNAME', ''),
        //     'password' => Env::get('LEGADO_DB_PASSWORD', ''),
        //     'schema' => Env::get('LEGADO_DB_SCHEMA', 'public'),
        // ],
    ],
];
