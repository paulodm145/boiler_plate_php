<?php

declare(strict_types=1);

use App\Core\ErrorPage;
use App\Database\Page;
use App\Http\Api\ApiException;
use App\Http\Api\ApiRequest;
use App\Http\Api\ApiResponse;
use App\Http\ListQuery;
use App\Services\ServiceResult;

echo "\nAPI: requisicao e resposta\n";

function apiError(callable $body): ?ApiException
{
    try {
        $body();
    } catch (ApiException $exception) {
        return $exception;
    }

    return null;
}

it('isApiPath reconhece /api e o que esta abaixo dele', function (): void {
    assertTrue(ApiRequest::isApiPath('/api'));
    assertTrue(ApiRequest::isApiPath('/api/v1/users'));
    assertFalse(ApiRequest::isApiPath('/apix'));
    assertFalse(ApiRequest::isApiPath('/admin/api'));
});

it('json le objeto, e corpo vazio vira lista vazia', function (): void {
    assertSame(['name' => 'Ana'], ApiRequest::json('{"name":"Ana"}', 'application/json; charset=utf-8', 'POST'));
    assertSame([], ApiRequest::json('', null, 'POST'));
    assertSame([], ApiRequest::json('', null, 'GET'));
});

it('json malformado, escalar ou lista da 400 invalid_json', function (): void {
    foreach (['{nome', '"abc"', '123', '[1,2]'] as $raw) {
        $error = apiError(fn () => ApiRequest::json($raw, 'application/json', 'POST'));

        assertSame('invalid_json', $error?->code(), $raw);
        assertSame(400, $error->status());
    }
});

it('POST com Content-Type que nao e JSON da 415', function (): void {
    $error = apiError(fn () => ApiRequest::json('name=Ana', 'application/x-www-form-urlencoded', 'POST'));

    assertSame('unsupported_media_type', $error?->code());
    assertSame(415, $error->status());
});

it('errorBody tem code, message, request_id e fields so quando ha', function (): void {
    $plain = ApiResponse::errorBody('not_found', '');
    assertSame('not_found', $plain['error']['code']);
    assertSame('Recurso não encontrado.', $plain['error']['message']);
    assertFalse(isset($plain['error']['fields']));
    assertSame(1, preg_match('/^[0-9a-f]{8}$/', $plain['request_id']));

    $withFields = ApiResponse::errorBody('validation_failed', '', ['email' => ['Informe um e-mail válido.']]);
    assertSame(['email' => ['Informe um e-mail válido.']], $withFields['error']['fields']);
});

it('paginatedBody tem data, meta e links com prev e next nulos nas pontas', function (): void {
    $list = ListQuery::fromRequest(['name' => 'name'], 'name', 'asc', 10, ['page' => '1']);
    $first = ApiResponse::paginatedBody(new Page([['uuid' => 'a']], 23, 1, 10), $list, null, '/api/v1/users');

    assertSame([['uuid' => 'a']], $first['data']);
    assertSame(23, $first['meta']['total']);
    assertSame(null, $first['links']['prev']);
    assertSame('/api/v1/users?page=2', $first['links']['next']);
    assertSame('/api/v1/users?page=3', $first['links']['last']);

    $last = ApiResponse::paginatedBody(new Page([], 23, 3, 10), $list, fn (array $row): array => $row, '/api/v1/users');
    assertSame(null, $last['links']['next']);
    assertSame('/api/v1/users?page=2', $last['links']['prev']);
});

it('statusFor usa o mapa do endpoint antes do padrao', function (): void {
    assertSame(409, ApiResponse::statusFor(ServiceResult::fail('email_taken'), ['email_taken' => 409]));
    assertSame(404, ApiResponse::statusFor(ServiceResult::fail('not_found')));
    assertSame(422, ApiResponse::statusFor(ServiceResult::fail('qualquer_coisa')));
});

it('rota /api sempre responde JSON, mesmo sem Accept', function (): void {
    assertTrue(ErrorPage::wantsJson(['REQUEST_URI' => '/api/v1/x'], []));
    assertFalse(ErrorPage::wantsJson(['REQUEST_URI' => '/admin/users'], []));
});

it('ErrorPage em JSON usa o formato unico de erro', function (): void {
    $_SERVER['REQUEST_URI'] = '/api/v1/nada';

    try {
        ob_start();
        ErrorPage::notFound();
        $body = json_decode((string) ob_get_clean(), true);
    } finally {
        unset($_SERVER['REQUEST_URI']);
    }

    assertSame('not_found', $body['error']['code']);
    assertTrue(isset($body['request_id']));
});
