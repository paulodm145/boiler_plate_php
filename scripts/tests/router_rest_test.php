<?php

declare(strict_types=1);

use App\Core\Middleware\MiddlewareInterface;
use App\Core\Router;

echo "\nRouter (REST)\n";

class TestOrderMiddleware implements MiddlewareInterface
{
    public static array $calls = [];

    public function __construct(private readonly string $name = 'x')
    {
    }

    public function handle(array $routeParams): ?string
    {
        self::$calls[] = $this->name;

        return null;
    }
}

function restRouter(): Router
{
    $router = new Router();
    $router->get('/items', [TestDummyController::class, 'show']);
    $router->post('/items', [TestDummyController::class, 'show']);
    $router->get('/items/{uuid}', [TestDummyController::class, 'show']);
    $router->put('/items/{uuid}', [TestDummyController::class, 'show']);
    $router->patch('/items/{uuid}', [TestDummyController::class, 'show']);
    $router->delete('/items/{uuid}', [TestDummyController::class, 'show']);
    $router->get('/only-get', [TestDummyController::class, 'show']);

    return $router;
}

it('put, patch e delete resolvem para dispatch com os parametros', function (): void {
    foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
        $result = restRouter()->resolve($method, '/items/abc');

        assertSame('dispatch', $result['action'], $method);
        assertSame(['abc'], $result['params']);
    }
});

it('HEAD cai no GET', function (): void {
    assertSame('dispatch', restRouter()->resolve('HEAD', '/only-get')['action']);
});

it('metodo errado em caminho existente da 405 com os metodos permitidos', function (): void {
    $result = restRouter()->resolve('DELETE', '/only-get');

    assertSame('method_not_allowed', $result['action']);
    assertSame(['GET', 'HEAD', 'OPTIONS'], $result['allowed']);
});

it('Allow de rota com parametro lista os metodos daquele padrao em ordem estavel', function (): void {
    $result = restRouter()->resolve('POST', '/items/abc');

    assertSame(['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], $result['allowed']);
});

it('caminho inexistente continua not_found', function (): void {
    assertSame('not_found', restRouter()->resolve('GET', '/nada')['action']);
});

it('OPTIONS sem rota propria responde options com Allow; com rota propria, dispatch', function (): void {
    $router = restRouter();
    $result = $router->resolve('OPTIONS', '/items');

    assertSame('options', $result['action']);
    assertSame(['GET', 'HEAD', 'POST', 'OPTIONS'], $result['allowed']);

    $router->options('/only-get', [TestDummyController::class, 'show']);
    assertSame('dispatch', $router->resolve('OPTIONS', '/only-get')['action']);
});

it('match e any registram varios metodos', function (): void {
    $router = new Router();
    $router->match(['PUT', 'patch'], '/m', [TestDummyController::class, 'show']);
    $router->any('/a', [TestDummyController::class, 'show']);

    assertSame('dispatch', $router->resolve('PATCH', '/m')['action']);
    assertSame('method_not_allowed', $router->resolve('GET', '/m')['action']);
    assertSame('dispatch', $router->resolve('DELETE', '/a')['action']);
});

it('group aplica prefixo, aninha e roda os middlewares do grupo antes dos da rota', function (): void {
    TestOrderMiddleware::$calls = [];
    $router = new Router();
    $router->group('/api', function (Router $api): void {
        $api->group('/v2', function (Router $v2): void {
            $v2->get('/x', [TestDummyController::class, 'show'], [new TestOrderMiddleware('rota')]);
        }, [new TestOrderMiddleware('v2')]);
    }, [new TestOrderMiddleware('api')]);

    assertSame('dispatch', $router->resolve('GET', '/api/v2/x')['action']);
    assertSame(['api', 'v2', 'rota'], TestOrderMiddleware::$calls);
    assertSame('not_found', $router->resolve('GET', '/x')['action']);
});

it('_method so vale num POST e so para PUT, PATCH e DELETE', function (): void {
    assertSame('DELETE', Router::effectiveMethod('POST', ['_method' => 'delete']));
    assertSame('PUT', Router::effectiveMethod('POST', ['_method' => 'PUT']));
    assertSame('GET', Router::effectiveMethod('GET', ['_method' => 'DELETE']));
    assertSame('POST', Router::effectiveMethod('POST', ['_method' => 'GET']));
    assertSame('POST', Router::effectiveMethod('POST', ['_method' => ['x']]));
    assertSame('POST', Router::effectiveMethod('POST', []));
});

class TestThrowingApiMiddleware implements MiddlewareInterface
{
    public function handle(array $routeParams): ?string
    {
        throw new \App\Http\Api\ApiException('unauthenticated', 401);
    }
}

it('ApiException lancada por middleware vira a resposta de erro, nao 500', function (): void {
    $router = new Router();
    $router->get('/api/v1/x', [TestDummyController::class, 'show'], [TestThrowingApiMiddleware::class]);

    ob_start();
    $router->dispatch('GET', '/api/v1/x');
    $body = json_decode((string) ob_get_clean(), true);

    assertSame(401, http_response_code());
    assertSame('unauthenticated', $body['error']['code']);
});

it('_method nao vale na API (ela usa o verbo real)', function (): void {
    assertSame('POST', Router::effectiveMethod('POST', ['_method' => 'DELETE'], '/api/v1/users/x'));
    assertSame('DELETE', Router::effectiveMethod('POST', ['_method' => 'DELETE'], '/admin/users/x'));
});
