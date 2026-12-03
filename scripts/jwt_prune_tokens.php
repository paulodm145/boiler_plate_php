<?php

declare(strict_types=1);

/*
 * Apaga refresh tokens e entradas da denylist ja vencidos (apagamento fisico,
 * ADR 0001), na hora. A limpeza de rotina e a tarefa agendada jwt:prune
 * (schedule.php, todo dia as 3h20); este script e para rodar a mao. Nao
 * depende da config do JWT: so do banco.
 */

use App\Core\Autoloader;
use App\Core\Env;
use App\Core\ErrorHandler;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\RevokedAccessTokenRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$rootPath = dirname(__DIR__);

require_once $rootPath . '/app/Core/Autoloader.php';
(new Autoloader($rootPath . '/app'))->register();
require_once $rootPath . '/app/functions.php';

Env::load($rootPath . '/.env');
ErrorHandler::register($rootPath);

$now = time();
$refreshTokens = (new RefreshTokenRepository())->pruneExpired($now);
$revoked = (new RevokedAccessTokenRepository())->pruneExpired($now);

echo "Refresh tokens vencidos apagados: {$refreshTokens}\n";
echo "Entradas vencidas da denylist apagadas: {$revoked}\n";
