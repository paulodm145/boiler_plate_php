<?php

namespace App\Core\Middleware;

use App\Core\Config;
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
        // config/app.php ja normaliza ("Production", " production ") e assume producao sem APP_ENV.
        return Config::get('app.env', 'production') === 'production';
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
