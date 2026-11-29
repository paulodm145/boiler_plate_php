<?php

namespace App\Controllers\Api\V1;

use App\Core\Middleware\Api\Authenticate;
use App\Http\Api\ApiRequest;
use App\Http\Api\ApiResponse;
use App\Http\FormRequest;
use App\Http\ListQuery;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Repositories\UserRepository;
use App\Services\User\UserService;

/**
 * Exemplo de referencia de um recurso REST (rotas em routes.php, grupo /api/v1, atras
 * do Api\Authenticate). Mesmas camadas da web: FormRequest valida, UserService decide,
 * ApiResponse responde. Validacao invalida vira 422 sozinha (Router).
 */
class UserController
{
    /** Codigos do Service com status proprio neste recurso. */
    public const STATUS_BY_CODE = ['email_taken' => 409, 'cannot_delete_self' => 422];

    protected UserService $users;

    public function __construct()
    {
        $this->users = new UserService();
    }

    /** GET /api/v1/users?page=&per_page=&sort=&dir=&q= */
    public function index(): void
    {
        $list = ListQuery::fromRequest(UserRepository::SORTABLE, 'name');

        ApiResponse::paginated($this->users->list($list), $list);
    }

    /** GET /api/v1/users/{userUuid} */
    public function show(string $userUuid): void
    {
        $user = $this->users->find($userUuid);

        if ($user === null) {
            ApiResponse::error('not_found', 404);

            return;
        }

        ApiResponse::ok($user);
    }

    /** POST /api/v1/users -> 201 + Location */
    public function store(): void
    {
        $result = $this->users->create($this->storeRequest()->validated($this->input()));

        if (!$result->isOk()) {
            ApiResponse::fromResult($result, self::STATUS_BY_CODE);

            return;
        }

        ApiResponse::created($result->data(), '/api/v1/users/' . $result->data()['uuid']);
    }

    /**
     * PUT substitui (manda name e email); PATCH altera so o que veio, completado com o
     * registro atual antes de validar. Senha ausente ou vazia mantem a atual; trocar a
     * senha pede password + password_confirmation.
     */
    public function update(string $userUuid): void
    {
        $input = $this->input();

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'PATCH') {
            $current = $this->users->find($userUuid);

            if ($current === null) {
                ApiResponse::error('not_found', 404);

                return;
            }

            $input += ['name' => $current['name'], 'email' => $current['email']];
        }

        $result = $this->users->update($userUuid, $this->updateRequest($userUuid)->validated($input));

        ApiResponse::fromResult($result, self::STATUS_BY_CODE);
    }

    /** DELETE /api/v1/users/{userUuid} -> 204 */
    public function destroy(string $userUuid): void
    {
        $result = $this->users->delete($userUuid, Authenticate::user() ?? []);

        if (!$result->isOk()) {
            ApiResponse::fromResult($result, self::STATUS_BY_CODE);

            return;
        }

        ApiResponse::noContent();
    }

    /** Corpo JSON da requisicao (400/415 tratados pelo Router). */
    protected function input(): array
    {
        return ApiRequest::json();
    }

    protected function storeRequest(): FormRequest
    {
        return new StoreUserRequest();
    }

    protected function updateRequest(string $userUuid): FormRequest
    {
        return new UpdateUserRequest($userUuid);
    }
}
