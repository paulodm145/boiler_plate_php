<?php

namespace App\Core\Middleware\Api;

use App\Core\Middleware\MiddlewareInterface;
use App\Core\Router;
use App\Http\Api\ApiResponse;

/**
 * Encaixe da autenticacao da API. Ainda nao ha autenticacao (o JWT vem numa leva
 * propria), entao este middleware NEGA TUDO com 401: nenhuma rota que exige login
 * fica aberta por esquecimento. A sessao do painel nunca vale aqui (a API nao usa
 * sessao nem cookie).
 *
 * Quando o JWT existir: ler "Authorization: Bearer <token>", validar, guardar o
 * usuario em self::$user e devolver null; token ausente/invalido continua 401.
 */
final class Authenticate implements MiddlewareInterface
{
    private static ?array $user = null;

    public function handle(array $routeParams): ?string
    {
        ApiResponse::error('unauthenticated', 401, '', [], ['WWW-Authenticate' => 'Bearer']);

        return Router::HALT;
    }

    /** Usuario autenticado da requisicao da API (null ate existir autenticacao). */
    public static function user(): ?array
    {
        return self::$user;
    }
}
