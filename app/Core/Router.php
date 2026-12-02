<?php

namespace App\Core;

use App\Http\Api\ApiException;
use App\Http\Api\ApiRequest;
use App\Http\Api\ApiResponse;
use App\Http\ValidationResponder;
use App\Validation\ValidationException;

class Router
{
    // Sentinela que uma middleware devolve quando ja tratou a resposta
    // (ex: ErrorPage::forbidden()) — nao despachar pro controller nem
    // redirecionar. Nunca colide com uma Location de verdade.
    const HALT = "\0__ROUTER_HALT__\0";

    /** Ordem estavel do cabecalho Allow. */
    private const METHOD_ORDER = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /** Metodos que um <form method="post"> pode pedir com o campo _method. */
    private const FORM_OVERRIDABLE = ['PUT', 'PATCH', 'DELETE'];

    private $routes = [];

    /** Prefixo e middlewares dos group() abertos (o mais externo primeiro). */
    private string $groupPrefix = '';
    private array $groupMiddleware = [];

    /** Cria controllers e middlewares (com injecao no construtor); null = Container::getInstance(). */
    private ?Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container;
    }

    public function get(string $path, array $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    public function post(string $path, array $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    public function put(string $path, array $handler, array $middleware = []): void
    {
        $this->add('PUT', $path, $handler, $middleware);
    }

    public function patch(string $path, array $handler, array $middleware = []): void
    {
        $this->add('PATCH', $path, $handler, $middleware);
    }

    public function delete(string $path, array $handler, array $middleware = []): void
    {
        $this->add('DELETE', $path, $handler, $middleware);
    }

    public function options(string $path, array $handler, array $middleware = []): void
    {
        $this->add('OPTIONS', $path, $handler, $middleware);
    }

    /** Mesma acao para varios metodos: match(['PUT', 'PATCH'], '/users/{userUuid}', ...). */
    public function match(array $methods, string $path, array $handler, array $middleware = []): void
    {
        foreach ($methods as $method) {
            $this->add(strtoupper((string) $method), $path, $handler, $middleware);
        }
    }

    /** GET, POST, PUT, PATCH e DELETE. */
    public function any(string $path, array $handler, array $middleware = []): void
    {
        $this->match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $path, $handler, $middleware);
    }

    /**
     * Rotas com prefixo e middlewares em comum (aninhavel). Os middlewares do grupo rodam
     * antes dos da rota. Versionar a API e abrir outro grupo:
     *
     *     $router->group('/api/v1', function (Router $api): void { $api->get('/status', ...); });
     */
    public function group(string $prefix, callable $routes, array $middleware = []): void
    {
        $previousPrefix = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;
        $this->groupPrefix = rtrim($previousPrefix . '/' . trim($prefix, '/'), '/');
        $this->groupMiddleware = array_merge($previousMiddleware, $middleware);

        try {
            $routes($this);
        } finally {
            $this->groupPrefix = $previousPrefix;
            $this->groupMiddleware = $previousMiddleware;
        }
    }

    /**
     * POST com _method=PUT|PATCH|DELETE (formulario HTML) vira esse metodo; nada mais muda o
     * metodo. Na API (/api/*) nunca: ela usa o verbo real.
     */
    public static function effectiveMethod(string $method, array $post, string $path = ''): string
    {
        $method = strtoupper($method);
        $override = $post['_method'] ?? null;

        if ($method === 'POST' && !ApiRequest::isApiPath($path) && is_string($override) && in_array(strtoupper($override), self::FORM_OVERRIDABLE, true)) {
            return strtoupper($override);
        }

        return $method;
    }

    private function add(string $method, string $path, array $handler, array $middleware): void
    {
        $path = $this->normalizePath($this->groupPrefix . '/' . ltrim($path, '/'));
        $middleware = array_merge($this->groupMiddleware, $middleware);

        $this->routes[$method][] = [
            'path' => $path,
            'pattern' => $this->buildPattern($path),
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        try {
            $this->respond($this->resolve(self::effectiveMethod($method, $_POST, $path), $uri));
        } catch (ValidationException $exception) {
            // FormRequest::validate() ou ValidationException::withMessages(), no controller ou middleware.
            ValidationResponder::respond($exception);
        } catch (ApiException $exception) {
            // ApiRequest::json() (400/415), um endpoint ou um middleware (ex.: autenticacao) que lanca o proprio erro.
            ApiResponse::error($exception->code(), $exception->status(), $exception->getMessage(), $exception->fields(), $exception->headers());
        }
    }

    private function respond(array $result): void
    {
        if ($result['action'] === 'not_found') {
            ErrorPage::notFound();
            return;
        }

        if ($result['action'] === 'method_not_allowed') {
            header('Allow: ' . implode(', ', $result['allowed']));
            ErrorPage::methodNotAllowed();
            return;
        }

        if ($result['action'] === 'options') {
            http_response_code(204);
            header('Allow: ' . implode(', ', $result['allowed']));
            return;
        }

        if ($result['action'] === 'halt') {
            return;
        }

        if ($result['action'] === 'redirect') {
            header('Location: ' . $result['location']);
            return;
        }

        [$controllerClass, $action] = $result['handler'];
        $controller = $this->container()->make($controllerClass);
        $controller->$action(...$result['params']);
    }

    /**
     * Resolve a rota e roda a cadeia de middleware, sem efeitos colaterais
     * (nem header(), nem instancia o controller) — usado pelo dispatch()
     * de verdade e pelos testes, que inspecionam o resultado direto.
     */
    public function resolve(string $method, string $uri): array
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = $this->normalizePath($path);
        $method = strtoupper($method);
        $matchedRoute = $this->findRoute($method === 'HEAD' ? 'GET' : $method, $path);

        if ($matchedRoute === null) {
            $allowed = $this->allowedMethods($path);

            if ($allowed === []) {
                return $this->result('not_found');
            }

            return $this->result($method === 'OPTIONS' ? 'options' : 'method_not_allowed') + ['allowed' => $allowed];
        }

        foreach ($matchedRoute['middleware'] as $middlewareEntry) {
            $middleware = is_string($middlewareEntry) ? $this->container()->make($middlewareEntry) : $middlewareEntry;
            $outcome = $middleware->handle($matchedRoute['namedParams']);

            if ($outcome === self::HALT) {
                return $this->result('halt');
            }

            if ($outcome !== null) {
                return $this->result('redirect', null, [], [], $outcome);
            }
        }

        return $this->result('dispatch', $matchedRoute['handler'], $matchedRoute['params'], $matchedRoute['namedParams']);
    }

    private function container(): Container
    {
        return $this->container ?? Container::getInstance();
    }

    private function result(string $action, ?array $handler = null, array $params = [], array $namedParams = [], ?string $location = null): array
    {
        return [
            'action' => $action,
            'handler' => $handler,
            'params' => $params,
            'namedParams' => $namedParams,
            'location' => $location,
        ];
    }

    private function normalizePath(string $path): string
    {
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private function buildPattern(string $path): string
    {
        $pattern = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $path);

        return '#^' . $pattern . '$#';
    }

    /** Metodos registrados para o caminho (+ HEAD se houver GET, + OPTIONS), na ordem de METHOD_ORDER. */
    private function allowedMethods(string $path): array
    {
        $found = [];

        foreach ($this->routes as $method => $routes) {
            foreach ($routes as $route) {
                if (preg_match($route['pattern'], $path)) {
                    $found[$method] = true;
                    break;
                }
            }
        }

        if ($found === []) {
            return [];
        }

        if (isset($found['GET'])) {
            $found['HEAD'] = true;
        }

        $found['OPTIONS'] = true;

        return array_values(array_filter(self::METHOD_ORDER, static fn (string $method): bool => isset($found[$method])));
    }

    private function findRoute(string $method, string $path): ?array
    {
        foreach ($this->routes[$method] ?? [] as $route) {
            if (!preg_match($route['pattern'], $path, $matches)) {
                continue;
            }

            $params = [];
            $namedParams = [];

            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[] = $value;
                    $namedParams[$key] = $value;
                }
            }

            return [
                'handler' => $route['handler'],
                'middleware' => $route['middleware'],
                'params' => $params,
                'namedParams' => $namedParams,
            ];
        }

        return null;
    }
}
