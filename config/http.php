<?php

use App\Core\Env;

return [
    // Segundos para a requisicao inteira e para conectar; ajustavel por requisicao (Http::timeout()).
    'timeout' => max(1, (int) Env::get('HTTP_TIMEOUT', '60')),
    'connect_timeout' => max(1, (int) Env::get('HTTP_CONNECT_TIMEOUT', '10')),
    // Tentativas de Http:: (1 = sem nova tentativa); so repete 429, 5xx e erro de rede em metodo idempotente.
    'attempts' => max(1, (int) Env::get('HTTP_ATTEMPTS', '3')),
    'user_agent' => trim((string) Env::get('HTTP_USER_AGENT', '')) ?: (trim((string) Env::get('APP_NAME', '')) ?: 'App'),
];
