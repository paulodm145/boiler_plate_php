<?php

declare(strict_types=1);

/*
 * Inicio comum dos scripts CLI: autoloader, funcoes globais, .env, handler de
 * erros (stderr + codigo de saida 1) e os registros de app/bindings.php no
 * container. Uso: `$rootPath = require __DIR__ . '/bootstrap.php';`
 */

use App\Core\Autoloader;
use App\Core\Container;
use App\Core\Env;
use App\Core\ErrorHandler;

$rootPath = dirname(__DIR__);

require_once $rootPath . '/app/Core/Autoloader.php';

(new Autoloader($rootPath . '/app'))->register();
require_once $rootPath . '/app/functions.php';

Env::load($rootPath . '/.env');
ErrorHandler::register($rootPath);

(require $rootPath . '/app/bindings.php')(Container::getInstance());

return $rootPath;
