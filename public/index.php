<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Autoloader;
use App\Core\ErrorPage;
use App\Core\Config;
use App\Core\Container;
use App\Core\Env;
use App\Core\ErrorHandler;
use App\Core\InstallState;
use App\Core\InstallRoutes;
use App\Core\Logger;
use App\Core\Router;
use App\Http\Api\ApiRequest;
use App\Http\SecurityHeaders;

$rootPath = dirname(__DIR__);

require_once $rootPath . '/app/Core/Autoloader.php';

$autoloader = new Autoloader($rootPath . '/app');
$autoloader->register();
require_once $rootPath . '/app/functions.php';

// Cedo, antes do .env: excecao, erro PHP e fatal vao para o log e para a
// pagina 500 com request_id (nada de tela em branco nem caminho de arquivo
// vazando com display_errors ligado na hospedagem).
ErrorHandler::register($rootPath);

Env::load($rootPath . '/.env');
Logger::configureFromConfig($rootPath);
ErrorHandler::showErrorsOnScreen(Config::get('app.debug', false) === true);
// N+1 vira erro fora de producao (relacao sem with() num model de uma lista).
\App\Core\Model::preventLazyLoading(Config::get('app.env') !== 'production');

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// A API nao usa sessao nem cookie (nada de CSRF por tabela): o estado vem so do token,
// quando a autenticacao existir. Para o resto, a sessao precisa iniciar cedo, antes de
// qualquer output.
if (!ApiRequest::isApiPath($requestPath)) {
    Auth::start();
    flash_validation_state();
}

SecurityHeaders::send();

if (!(new InstallState($rootPath))->isInstalled()) {
    InstallRoutes::handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');

    return;
}

if ($requestPath === '/install' || strpos($requestPath, '/install/') === 0) {
    ErrorPage::forbidden();

    return;
}

// Container de injecao de dependencia: registros em app/bindings.php. O Router
// cria controllers e middlewares por ele.
$container = Container::getInstance();
(require $rootPath . '/app/bindings.php')($container);

$router = new Router($container);
(require $rootPath . '/routes.php')($router);

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
