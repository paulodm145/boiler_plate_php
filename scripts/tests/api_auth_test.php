<?php

declare(strict_types=1);

use App\Controllers\Api\V1\AuthController;
use App\Core\Clock;
use App\Core\Jwt\Algorithm;
use App\Core\Jwt\Base64Url;
use App\Core\Jwt\Claims;
use App\Core\Jwt\JwtConfig;
use App\Core\Jwt\JwtDecoder;
use App\Core\Jwt\JwtEncoder;
use App\Core\Jwt\JwtKey;
use App\Core\Jwt\KeySet;
use App\Core\Logger;
use App\Core\Middleware\Api\Authenticate;
use App\Core\RateLimiter;
use App\Core\Router;
use App\Http\Api\ApiException;
use App\Http\Api\ApiResponse;
use App\Repositories\UserRepository;
use App\Services\Auth\ApiTokenService;
use App\Validation\ValidationException;

echo "\nJWT: middleware Authenticate, AuthController e rate limit (ADR 0001)\n";

/** Rota protegida de teste: devolve o usuario autenticado. */
final class TestAuthProbeController
{
    public function show(): void
    {
        ApiResponse::ok(['user' => Authenticate::user(), 'jti' => Authenticate::claims()?->id]);
    }
}

/** AuthController com requisicao simulada e cookies capturados. */
final class TestAuthController extends AuthController
{
    public static array $body = [];
    public static array $headers = [];
    public static ?string $cookie = null;
    public static array $setCookies = [];
    public static string $ip = '203.0.113.7';

    protected function input(): array
    {
        return self::$body;
    }

    protected function header(string $name): ?string
    {
        return self::$headers[strtolower($name)] ?? null;
    }

    protected function cookie(): ?string
    {
        return self::$cookie;
    }

    protected function clientIp(): string
    {
        return self::$ip;
    }

    protected function setCookie(string $value, array $options): void
    {
        self::$setCookies[] = ['value' => $value] + $options;
    }

    protected function appUrl(): string
    {
        return 'https://app.test';
    }
}

/**
 * Cenario completo: migrations reais, Ana logavel, config HS256, relogio fixo,
 * log temporario e o RateLimiter no banco de testes.
 */
function authScenario(): array
{
    $db = jwtRepoDatabase();
    (new UserRepository($db))->create(['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'segredo123']);
    RateLimiter::setConnection($db);

    $logDir = tempDir();
    Logger::reset();
    Logger::configure($logDir, 'testing', 'debug');

    $config = new JwtConfig(
        Algorithm::HS256,
        new KeySet([new JwtKey('k1', Algorithm::HS256, random_bytes(32))], 'k1'),
        'https://app.test',
        'https://app.test/api',
    );
    $clock = Clock::fixed(time());
    $service = new ApiTokenService($config, $db, $clock);

    TestAuthController::$body = [];
    TestAuthController::$headers = [];
    TestAuthController::$cookie = null;
    TestAuthController::$setCookies = [];
    TestAuthController::$ip = '203.0.113.' . random_int(1, 254);
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

    return [
        'db' => $db,
        'config' => $config,
        'clock' => $clock,
        'service' => $service,
        'decoder' => new JwtDecoder($config, $clock),
        'controller' => new TestAuthController($service),
        'log' => $logDir . '/app-' . gmdate('Y-m-d') . '.log',
    ];
}

function authMiddleware(array $s, array $scopes = []): Authenticate
{
    return new Authenticate($scopes, $s['decoder'], $s['service']);
}

/** Roda uma rota protegida pelo Router e devolve [status, corpo]. */
function authRequest(array $s, ?string $authorization, array $scopes = []): array
{
    if ($authorization === null) {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    } else {
        $_SERVER['HTTP_AUTHORIZATION'] = $authorization;
    }

    $router = new Router();
    $router->get('/api/v1/probe', [TestAuthProbeController::class, 'show'], [authMiddleware($s, $scopes)]);
    $_SERVER['REQUEST_URI'] = '/api/v1/probe';

    try {
        return apiCall(fn () => $router->dispatch('GET', '/api/v1/probe'));
    } finally {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }
}

/** ApiException lancada pelo middleware (para ler status e cabecalhos). */
function authFailure(array $s, ?string $authorization, array $scopes = []): ApiException
{
    if ($authorization === null) {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    } else {
        $_SERVER['HTTP_AUTHORIZATION'] = $authorization;
    }

    try {
        authMiddleware($s, $scopes)->handle([]);
    } catch (ApiException $error) {
        return $error;
    } finally {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    throw new RuntimeException('esperava ApiException');
}

function authLoginPair(array $s, string $client = 'native'): array
{
    TestAuthController::$body = ['email' => 'ana@exemplo.com', 'password' => 'segredo123', 'client' => $client];
    [$status, $body] = apiCall(fn () => $s['controller']->login());
    assertSame(200, $status, 'login');

    return $body['data'];
}

function authLog(array $s): string
{
    return is_file($s['log']) ? (string) file_get_contents($s['log']) : '';
}

/** Corpo sem o request_id (que muda por requisicao), para comparar respostas. */
function authWithoutRequestId(?array $body): ?array
{
    unset($body['request_id']);

    return $body;
}

// --- Middleware -----------------------------------------------------------------

it('token valido passa e expoe o usuario (sem id interno) e as claims', function (): void {
    $s = authScenario();
    $pair = authLoginPair($s);

    [$status, $body] = authRequest($s, 'Bearer ' . $pair['access_token']);

    assertSame(200, $status);
    assertSame(['uuid', 'name', 'email'], array_keys($body['data']['user']));
    assertSame('ana@exemplo.com', $body['data']['user']['email']);
    assertSame(1, preg_match('/^[a-f0-9]{32}$/', $body['data']['jti']));
});

it('esquema Bearer sem diferenciar maiusculas; Authorization repassado pelo .htaccess (REDIRECT_) tambem vale', function (): void {
    $s = authScenario();
    $pair = authLoginPair($s);

    assertSame(200, authRequest($s, 'bearer ' . $pair['access_token'])[0]);

    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $pair['access_token'];

    try {
        assertSame(200, authRequest($s, null)[0]);
    } finally {
        unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    }
});

it('A21: toda falha responde o mesmo 401, sem dizer o motivo', function (): void {
    $s = authScenario();
    $pair = authLoginPair($s);
    $valid = $pair['access_token'];
    [$h, $p, $sig] = explode('.', $valid);
    $tampered = $h . '.' . $p . '.' . Base64Url::encode(random_bytes(32));
    $expired = (new JwtEncoder($s['config']))->encode(Claims::issue($s['config'], $s['clock']->now() - 3600, 'uuid-qualquer', 0));

    $cases = [
        'sem header' => null,
        'header vazio' => '',
        'Bearer vazio' => 'Bearer ',
        'outro esquema' => 'Basic YW5hOnNlZ3JlZG8=',
        'token com espaco' => 'Bearer ' . $h . ' ' . $p,
        'lixo' => 'Bearer nao-e-jwt',
        'assinatura adulterada' => 'Bearer ' . $tampered,
        'expirado' => 'Bearer ' . $expired,
    ];

    $reference = null;

    foreach ($cases as $label => $authorization) {
        [$status, $body] = authRequest($s, $authorization);
        assertSame(401, $status, $label);
        assertSame('unauthenticated', $body['error']['code'], $label);
        $reference ??= authWithoutRequestId($body);
        assertSame($reference, authWithoutRequestId($body), $label . ': corpo identico');
    }

    // Revogado no logout, usuario excluido e versao antiga: mesmo 401.
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $valid;
    authMiddleware($s)->handle([]);
    $s['service']->revoke(Authenticate::claims());
    assertSame($reference, authWithoutRequestId(authRequest($s, 'Bearer ' . $valid)[1]), 'denylist');

    $other = authLoginPair($s);
    $s['db']->execute('UPDATE users SET token_version = token_version + 1');
    assertSame($reference, authWithoutRequestId(authRequest($s, 'Bearer ' . $other['access_token'])[1]), 'token_version');

    $third = authLoginPair($s);
    $s['db']->execute('DELETE FROM users');
    assertSame($reference, authWithoutRequestId(authRequest($s, 'Bearer ' . $third['access_token'])[1]), 'usuario excluido');
});

it('A21: WWW-Authenticate segue a RFC 6750 (sem credencial so "Bearer")', function (): void {
    $s = authScenario();

    assertSame(['WWW-Authenticate' => 'Bearer'], authFailure($s, null)->headers());
    assertSame(['WWW-Authenticate' => 'Bearer error="invalid_token"'], authFailure($s, 'Bearer abc.def.ghi')->headers());
    assertSame(['WWW-Authenticate' => 'Bearer error="invalid_token"'], authFailure($s, 'Token xyz')->headers());
});

it('o motivo real vai para o log com o nivel do ADR, sem o token', function (): void {
    $s = authScenario();
    $pair = authLoginPair($s);
    [$h, $p] = explode('.', $pair['access_token']);
    $forged = $h . '.' . $p . '.' . Base64Url::encode(random_bytes(32));

    authRequest($s, 'Bearer ' . $forged);
    $s['clock']->advance(3600);
    authRequest($s, 'Bearer ' . $pair['access_token']);
    $log = authLog($s);

    assertSame(1, preg_match('/WARNING: api_token_rejected \{[^}]*"reason":"bad_signature","kid":"k1"\}/', $log), 'assinatura: warning');
    assertSame(1, preg_match('/INFO: api_token_rejected \{[^}]*"reason":"expired","kid":"k1","jti":"[a-f0-9]{32}"\}/', $log), 'expirado: info com jti');
    assertFalse(str_contains($log, $pair['access_token']));
    assertFalse(str_contains($log, $forged));
});

it('escopo exigido e ausente responde 403 insufficient_scope (o token e valido)', function (): void {
    $s = authScenario();
    $pair = authLoginPair($s);

    $error = authFailure($s, 'Bearer ' . $pair['access_token'], ['users:write']);
    assertSame([403, 'forbidden'], [$error->status(), $error->code()]);
    assertSame(['WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="users:write"'], $error->headers());

    $scoped = (new JwtEncoder($s['config']))->encode(
        Claims::issue($s['config'], $s['clock']->now(), (new UserRepository($s['db']))->findByEmail('ana@exemplo.com')['uuid'], 0, ['users:write'])
    );
    assertSame(200, authRequest($s, 'Bearer ' . $scoped, ['users:write'])[0]);
});

it('config do JWT ausente vira 500 com log critical, nunca 401 nem token aceito', function (): void {
    $s = authScenario();
    JwtConfig::setCurrent(null);
    $previous = $_ENV['JWT_KEYS'] ?? null;
    $_ENV['JWT_KEYS'] = '';
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc.def.ghi';

    try {
        (new Authenticate())->handle([]);
        throw new RuntimeException('esperava ApiException');
    } catch (ApiException $error) {
        assertSame([500, 'server_error'], [$error->status(), $error->code()]);
        assertContains('CRITICAL: jwt_configuration_invalid', authLog($s));
    } finally {
        if ($previous === null) {
            unset($_ENV['JWT_KEYS']);
        } else {
            $_ENV['JWT_KEYS'] = $previous;
        }

        unset($_SERVER['HTTP_AUTHORIZATION']);
        JwtConfig::setCurrent(null);
    }
});

it('token maior que 8 KB no header e rejeitado com o mesmo 401', function (): void {
    $s = authScenario();

    [$status, $body] = authRequest($s, 'Bearer ' . str_repeat('a', 9000));

    assertSame([401, 'unauthenticated'], [$status, $body['error']['code']]);
    assertContains('"reason":"token_too_large"', authLog($s));
});

// --- Login --------------------------------------------------------------------

it('login native devolve access e refresh no corpo, sem cookie', function (): void {
    $s = authScenario();
    $data = authLoginPair($s);

    assertSame(['token_type', 'access_token', 'expires_in', 'refresh_token', 'refresh_expires_in'], array_keys($data));
    assertSame(['Bearer', 600, 1209600], [$data['token_type'], $data['expires_in'], $data['refresh_expires_in']]);
    assertSame([], TestAuthController::$setCookies);
});

it('login web poe o refresh so no cookie HttpOnly/Secure/SameSite=Strict de /api/v1/auth', function (): void {
    $s = authScenario();
    $data = authLoginPair($s, 'web');

    assertFalse(isset($data['refresh_token']), 'refresh fora do corpo');
    $cookie = TestAuthController::$setCookies[0];
    assertSame(1, preg_match('/^[A-Za-z0-9_-]{43}$/', $cookie['value']));
    assertSame(['/api/v1/auth', true, true, 'Strict'], [$cookie['path'], $cookie['secure'], $cookie['httponly'], $cookie['samesite']]);
    assertTrue($cookie['expires'] > time() + 1209000);
});

it('login com credencial errada: 401 invalid_credentials generico', function (): void {
    $s = authScenario();
    TestAuthController::$body = ['email' => 'ana@exemplo.com', 'password' => 'errada'];
    [$status, $body] = apiCall(fn () => $s['controller']->login());

    TestAuthController::$body = ['email' => 'ninguem@exemplo.com', 'password' => 'errada'];
    [$status2, $body2] = apiCall(fn () => $s['controller']->login());

    assertSame([401, 401], [$status, $status2]);
    assertSame(authWithoutRequestId($body), authWithoutRequestId($body2));
    assertSame('invalid_credentials', $body['error']['code']);
});

it('login valida o formato (422) antes de consultar credenciais', function (): void {
    $s = authScenario();

    foreach ([[], ['email' => 'nao-e-email', 'password' => 'x'], ['email' => 'ana@exemplo.com', 'password' => 'x', 'client' => 'desktop'], ['email' => ['a'], 'password' => 'x']] as $body) {
        TestAuthController::$body = $body;
        assertThrows(fn () => $s['controller']->login(), json_encode($body));
    }

    try {
        TestAuthController::$body = ['email' => 'ana@exemplo.com'];
        $s['controller']->login();
    } catch (ValidationException $error) {
        assertTrue($error->errors()->has('password'));
    }
});

it('rate limit do login: 5 por IP + e-mail, depois 429 com Retry-After (mesmo com a senha certa)', function (): void {
    $s = authScenario();

    for ($i = 0; $i < 5; $i++) {
        TestAuthController::$body = ['email' => 'ana@exemplo.com', 'password' => 'errada'];
        assertSame(401, apiCall(fn () => $s['controller']->login())[0]);
    }

    TestAuthController::$body = ['email' => 'ANA@exemplo.com', 'password' => 'segredo123'];

    try {
        $s['controller']->login();
        throw new RuntimeException('esperava 429');
    } catch (ApiException $error) {
        assertSame([429, 'too_many_requests'], [$error->status(), $error->code()]);
        assertTrue((int) $error->headers()['Retry-After'] > 0);
    }

    // Outro e-mail do mesmo IP ainda pode tentar; o e-mail nao vai em claro para rate_limits.
    TestAuthController::$body = ['email' => 'outra@exemplo.com', 'password' => 'x'];
    assertSame(401, apiCall(fn () => $s['controller']->login())[0]);
    assertSame(0, (int) $s['db']->fetch("SELECT COUNT(*) AS total FROM rate_limits WHERE rate_key LIKE '%exemplo.com%'")['total']);
});

it('rate limit do login: 30 por IP, contando tambem pedidos invalidos', function (): void {
    $s = authScenario();

    for ($i = 0; $i < 30; $i++) {
        TestAuthController::$body = ['email' => 'nao-e-email'];

        try {
            $s['controller']->login();
        } catch (ValidationException) {
        }
    }

    TestAuthController::$body = ['email' => 'ana@exemplo.com', 'password' => 'segredo123'];
    assertThrows(fn () => $s['controller']->login());

    TestAuthController::$ip = '198.51.100.1';
    assertSame(200, apiCall(fn () => $s['controller']->login())[0], 'outro IP passa');
});

it('login com sucesso zera o contador de IP + e-mail', function (): void {
    $s = authScenario();

    for ($i = 0; $i < 4; $i++) {
        TestAuthController::$body = ['email' => 'ana@exemplo.com', 'password' => 'errada'];
        apiCall(fn () => $s['controller']->login());
    }

    authLoginPair($s);

    for ($i = 0; $i < 4; $i++) {
        TestAuthController::$body = ['email' => 'ana@exemplo.com', 'password' => 'errada'];
        assertSame(401, apiCall(fn () => $s['controller']->login())[0]);
    }
});

// --- Refresh ------------------------------------------------------------------

it('refresh native: token do corpo gira e o anterior para de valer', function (): void {
    $s = authScenario();
    $first = authLoginPair($s);

    TestAuthController::$body = ['refresh_token' => $first['refresh_token']];
    [$status, $body] = apiCall(fn () => $s['controller']->refresh());
    assertSame(200, $status);
    assertTrue($body['data']['refresh_token'] !== $first['refresh_token']);

    [$status] = apiCall(fn () => $s['controller']->refresh());
    assertSame(401, $status, 'reuso');
});

it('refresh web exige Origin do APP_URL e X-Requested-With: fetch (CSRF do cookie)', function (): void {
    $s = authScenario();
    authLoginPair($s, 'web');
    TestAuthController::$cookie = TestAuthController::$setCookies[0]['value'];

    $headerSets = [
        'sem nada' => [],
        'so origin' => ['origin' => 'https://app.test'],
        'so x-requested-with' => ['x-requested-with' => 'fetch'],
        'origin de outro site' => ['origin' => 'https://atacante.test', 'x-requested-with' => 'fetch'],
        'origin com porta' => ['origin' => 'https://app.test:8443', 'x-requested-with' => 'fetch'],
        'origin null' => ['origin' => 'null', 'x-requested-with' => 'fetch'],
        'valor errado' => ['origin' => 'https://app.test', 'x-requested-with' => 'XMLHttpRequest'],
    ];

    foreach ($headerSets as $label => $headers) {
        TestAuthController::$headers = $headers;

        try {
            $s['controller']->refresh();
            throw new RuntimeException('esperava 403: ' . $label);
        } catch (ApiException $error) {
            assertSame(403, $error->status(), $label);
        }
    }

    TestAuthController::$headers = ['origin' => 'https://app.test', 'x-requested-with' => 'fetch'];
    TestAuthController::$setCookies = [];
    [$status, $body] = apiCall(fn () => $s['controller']->refresh());

    assertSame(200, $status);
    assertFalse(isset($body['data']['refresh_token']), 'web nao recebe refresh no corpo');
    assertTrue(TestAuthController::$setCookies[0]['value'] !== TestAuthController::$cookie, 'cookie novo');
});

it('refresh web com cookie invalido apaga o cookie e responde 401', function (): void {
    $s = authScenario();
    TestAuthController::$cookie = Base64Url::encode(random_bytes(32));
    TestAuthController::$headers = ['origin' => 'https://app.test', 'x-requested-with' => 'fetch'];

    [$status] = apiCall(fn () => $s['controller']->refresh());

    assertSame(401, $status);
    assertSame('', TestAuthController::$setCookies[0]['value']);
    assertSame(1, TestAuthController::$setCookies[0]['expires']);
});

it('refresh recusa token no corpo e no cookie ao mesmo tempo, ausente ou nao-texto', function (): void {
    $s = authScenario();

    TestAuthController::$cookie = 'abc';
    TestAuthController::$body = ['refresh_token' => 'abc'];
    try {
        $s['controller']->refresh();
        throw new RuntimeException('esperava 400');
    } catch (ApiException $error) {
        assertSame(400, $error->status());
    }

    TestAuthController::$cookie = null;
    foreach ([[], ['refresh_token' => ['x']], ['refresh_token' => 123]] as $body) {
        TestAuthController::$body = $body;
        try {
            $s['controller']->refresh();
            throw new RuntimeException('esperava 422');
        } catch (ApiException $error) {
            assertSame(422, $error->status(), json_encode($body));
        }
    }
});

it('rate limit do refresh: 30 por IP', function (): void {
    $s = authScenario();
    TestAuthController::$body = ['refresh_token' => Base64Url::encode(random_bytes(32))];

    for ($i = 0; $i < 30; $i++) {
        assertSame(401, apiCall(fn () => $s['controller']->refresh())[0]);
    }

    try {
        $s['controller']->refresh();
        throw new RuntimeException('esperava 429');
    } catch (ApiException $error) {
        assertSame(429, $error->status());
    }
});

// --- Logout -------------------------------------------------------------------

it('logout: 204, access token cai na hora e a familia do refresh tambem', function (): void {
    $s = authScenario();
    $pair = authLoginPair($s);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $pair['access_token'];
    authMiddleware($s)->handle([]);
    unset($_SERVER['HTTP_AUTHORIZATION']);

    TestAuthController::$body = ['refresh_token' => $pair['refresh_token']];
    [$status, $body] = apiCall(fn () => $s['controller']->logout());

    assertSame([204, null], [$status, $body]);
    assertSame(401, authRequest($s, 'Bearer ' . $pair['access_token'])[0]);
    TestAuthController::$body = ['refresh_token' => $pair['refresh_token']];
    assertSame(401, apiCall(fn () => $s['controller']->refresh())[0]);
});

it('logout web usa o cookie (com a checagem de origem) e o apaga', function (): void {
    $s = authScenario();
    $data = authLoginPair($s, 'web');
    TestAuthController::$cookie = TestAuthController::$setCookies[0]['value'];
    TestAuthController::$setCookies = [];
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $data['access_token'];
    authMiddleware($s)->handle([]);
    unset($_SERVER['HTTP_AUTHORIZATION']);

    assertThrows(fn () => $s['controller']->logout(), 'sem Origin: 403');

    TestAuthController::$headers = ['origin' => 'https://app.test', 'x-requested-with' => 'fetch'];
    assertSame(204, apiCall(fn () => $s['controller']->logout())[0]);
    assertSame('', TestAuthController::$setCookies[0]['value']);
});

it('logout-all: todas as sessoes caem (access e refresh) e responde 204', function (): void {
    $s = authScenario();
    $phone = authLoginPair($s);
    $laptop = authLoginPair($s);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $phone['access_token'];
    authMiddleware($s)->handle([]);
    unset($_SERVER['HTTP_AUTHORIZATION']);

    assertSame(204, apiCall(fn () => $s['controller']->logoutAll())[0]);

    assertSame(401, authRequest($s, 'Bearer ' . $laptop['access_token'])[0]);
    TestAuthController::$body = ['refresh_token' => $laptop['refresh_token']];
    assertSame(401, apiCall(fn () => $s['controller']->refresh())[0]);
});

it('rotas: login/refresh publicos, logout atras do Authenticate', function (): void {
    $router = new Router();
    (require dirname(__DIR__, 2) . '/routes.php')($router);
    $routes = (new ReflectionProperty(Router::class, 'routes'))->getValue($router)['POST'];
    $byPath = [];

    foreach ($routes as $route) {
        $byPath[$route['path']] = $route['middleware'];
    }

    assertSame([], $byPath['/api/v1/auth/login']);
    assertSame([], $byPath['/api/v1/auth/refresh']);
    assertSame([Authenticate::class], $byPath['/api/v1/auth/logout']);
    assertSame([Authenticate::class], $byPath['/api/v1/auth/logout-all']);

    Logger::reset();
});
