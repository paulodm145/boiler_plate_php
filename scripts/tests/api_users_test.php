<?php

declare(strict_types=1);

use App\Controllers\Api\V1\UserController as ApiUserController;
use App\Core\Middleware\Api\Authenticate;
use App\Repositories\UserRepository;
use App\Services\User\UserService;
use App\Validation\ValidationException;

echo "\nAPI v1: usuarios\n";

/** Controller da API com o corpo da requisicao simulado e o Service ligado ao banco de teste. */
class TestApiUserController extends ApiUserController
{
    public static array $body = [];
    public static ?\App\Database\Database $database = null;

    public function __construct(UserService $users)
    {
        $this->users = $users;
    }

    protected function input(): array
    {
        return self::$body;
    }

    protected function storeRequest(): \App\Http\FormRequest
    {
        return parent::storeRequest()->withDatabase(self::$database);
    }

    protected function updateRequest(string $userUuid): \App\Http\FormRequest
    {
        return parent::updateRequest($userUuid)->withDatabase(self::$database);
    }
}

/** @return array{0: TestApiUserController, 1: UserService} */
function apiUsers(): array
{
    TestApiUserController::$database = usersTable();
    $service = new UserService(new UserRepository(TestApiUserController::$database));
    TestApiUserController::$body = [];

    return [new TestApiUserController($service), $service];
}

/** Roda a acao e devolve [status, corpo decodificado, cabecalhos de resposta ignorados no CLI]. */
function apiCall(callable $action): array
{
    http_response_code(200);
    ob_start();
    $action();
    $raw = (string) ob_get_clean();

    return [http_response_code(), $raw === '' ? null : json_decode($raw, true)];
}

it('Authenticate sem Authorization responde 401 unauthenticated', function (): void {
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

    try {
        (new Authenticate())->handle([]);
        throw new RuntimeException('esperava ApiException');
    } catch (\App\Http\Api\ApiException $error) {
        assertSame([401, 'unauthenticated'], [$error->status(), $error->code()]);
    }
});

it('sessao de admin logado nao autentica a API', function (): void {
    $_SESSION['user'] = ['uuid' => 'admin', 'name' => 'Admin'];
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

    try {
        assertThrows(fn () => (new Authenticate())->handle([]));
        assertSame(null, Authenticate::user());
    } finally {
        unset($_SESSION['user']);
    }
});

it('index devolve lista paginada com meta, sem id nem senha', function (): void {
    [$controller, $service] = apiUsers();
    $service->create(['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'segredo123']);
    $_GET = ['per_page' => '10'];

    try {
        [$status, $body] = apiCall(fn () => $controller->index());
    } finally {
        $_GET = [];
    }

    assertSame(200, $status);
    assertSame(1, $body['meta']['total']);
    assertSame('Ana', $body['data'][0]['name']);
    assertFalse(isset($body['data'][0]['id']));
    assertFalse(isset($body['data'][0]['password']));
});

it('show devolve 200 ou 404', function (): void {
    [$controller, $service] = apiUsers();
    $ana = $service->create(['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'segredo123'])->data();

    [$status, $body] = apiCall(fn () => $controller->show($ana['uuid']));
    assertSame(200, $status);
    assertSame('ana@exemplo.com', $body['data']['email']);

    [$status, $body] = apiCall(fn () => $controller->show('00000000-0000-4000-8000-000000000000'));
    assertSame(404, $status);
    assertSame('not_found', $body['error']['code']);
});

it('store cria com 201 e devolve o recurso sem id nem senha', function (): void {
    [$controller] = apiUsers();
    TestApiUserController::$body = ['name' => 'Bia', 'email' => 'bia@exemplo.com', 'password' => 'segredo123', 'password_confirmation' => 'segredo123'];

    [$status, $body] = apiCall(fn () => $controller->store());

    assertSame(201, $status);
    assertSame('bia@exemplo.com', $body['data']['email']);
    assertFalse(isset($body['data']['id']));
    assertFalse(isset($body['data']['password']));
});

it('store invalido lanca ValidationException (o Router devolve 422 com fields)', function (): void {
    [$controller] = apiUsers();
    TestApiUserController::$body = ['email' => 'nao-e-email'];

    assertThrows(fn () => apiCall(fn () => $controller->store()));
});

it('store com e-mail ja usado: 422 pelo unique, 409 quando o Service recusa', function (): void {
    [$controller, $service] = apiUsers();
    $service->create(['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'segredo123']);
    TestApiUserController::$body = ['name' => 'Ana 2', 'email' => 'ana@exemplo.com', 'password' => 'segredo123', 'password_confirmation' => 'segredo123'];

    // A regra unique do request ja recusa (422); o 409 vem do Service quando o e-mail
    // aparece entre a validacao e a gravacao. Aqui o request passa e o Service decide.
    try {
        apiCall(fn () => $controller->store());
        throw new RuntimeException('o unique devia recusar');
    } catch (ValidationException $exception) {
        assertSame('Este e-mail já está em uso.', $exception->errors()->first('email'));
    }

    [$status, $body] = apiCall(fn () => \App\Http\Api\ApiResponse::fromResult(
        $service->create(['name' => 'Ana 2', 'email' => 'ana@exemplo.com', 'password' => 'segredo123']),
        ApiUserController::STATUS_BY_CODE
    ));
    assertSame(409, $status);
    assertSame('email_taken', $body['error']['code']);
});

it('update responde 200 e destroy 204 sem corpo', function (): void {
    [$controller, $service] = apiUsers();
    $ana = $service->create(['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'segredo123'])->data();

    TestApiUserController::$body = ['name' => 'Ana Maria', 'email' => 'ana@exemplo.com'];
    [$status, $body] = apiCall(fn () => $controller->update($ana['uuid']));
    assertSame(200, $status);
    assertSame('Ana Maria', $body['data']['name']);

    [$status, $body] = apiCall(fn () => $controller->destroy($ana['uuid']));
    assertSame(204, $status);
    assertSame(null, $body);
    assertSame(null, $service->find($ana['uuid']));
});

it('PATCH altera so os campos enviados', function (): void {
    [$controller, $service] = apiUsers();
    $ana = $service->create(['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'segredo123'])->data();
    TestApiUserController::$body = ['name' => 'Ana Paula'];
    $_SERVER['REQUEST_METHOD'] = 'PATCH';

    try {
        [$status, $body] = apiCall(fn () => $controller->update($ana['uuid']));
    } finally {
        unset($_SERVER['REQUEST_METHOD']);
    }

    assertSame(200, $status);
    assertSame('Ana Paula', $body['data']['name']);
    assertSame('ana@exemplo.com', $body['data']['email']);
});
