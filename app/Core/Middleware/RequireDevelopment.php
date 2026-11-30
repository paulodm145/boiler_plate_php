<?php

namespace App\Core\Middleware;

use App\Core\Env;
use App\Core\ErrorPage;
use App\Core\Router;

/**
 * Rotas so de desenvolvimento (ex.: /admin/design-system): 404 com
 * APP_ENV=production (o que o instalador grava); fora disso, passam.
 */
final class RequireDevelopment implements MiddlewareInterface
{
    public static function isProduction(): bool
    {
        // "Production", " production " (editado a mao) tambem contam: na duvida, esconde.
        return strtolower(trim((string) Env::get('APP_ENV', ''))) === 'production';
    }

    public function handle(array $routeParams): ?string
    {
        if (!self::isProduction()) {
            return null;
        }

        ErrorPage::notFound();

        return Router::HALT;
    }
}
