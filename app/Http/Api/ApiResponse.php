<?php

namespace App\Http\Api;

use App\Core\Logger;
use App\Database\Page;
use App\Http\ListQuery;
use App\Services\ServiceResult;

/**
 * Respostas da API num formato so (docs/api.md):
 *
 *     sucesso: {"data": {...}}
 *     lista:   {"data": [...], "meta": {total, page, per_page, pages, from, to}, "links": {self, first, prev, next, last}}
 *     erro:    {"error": {"code": "not_found", "message": "...", "fields": {...}}, "request_id": "a1b2c3d4"}
 *
 * O formato de erro e o mesmo de todo JSON do app (ErrorPage, ValidationResponder, JsonResponse).
 */
final class ApiResponse
{
    private const MESSAGES = [
        'not_found' => 'Recurso não encontrado.',
        'forbidden' => 'Acesso negado.',
        'unauthenticated' => 'Autenticação necessária.',
        'method_not_allowed' => 'Método não permitido para este recurso.',
        'invalid_json' => 'O corpo da requisição não é um JSON válido.',
        'unsupported_media_type' => 'Envie o corpo como application/json.',
        'validation_failed' => 'Os dados informados são inválidos.',
        'too_many_requests' => 'Muitas requisições. Tente novamente mais tarde.',
        'server_error' => 'Erro interno.',
        'session_expired' => 'A sessão expirou. Faça login novamente.',
    ];

    private const STATUS_BY_CODE = ['not_found' => 404, 'forbidden' => 403, 'unauthenticated' => 401];

    private function __construct()
    {
    }

    public static function ok(mixed $data, int $status = 200): void
    {
        self::send(['data' => $data], $status);
    }

    /** 201 Created com Location do recurso novo. */
    public static function created(mixed $data, string $location): void
    {
        self::send(['data' => $data], 201, ['Location' => $location]);
    }

    /** 204 No Content (DELETE, acao sem corpo). */
    public static function noContent(): void
    {
        http_response_code(204);
    }

    /** Lista paginada; $map transforma cada item (ex.: tirar campos). */
    public static function paginated(Page $page, ListQuery $list, ?callable $map = null): void
    {
        self::send(self::paginatedBody($page, $list, $map));
    }

    public static function error(string $code, int $status, string $message = '', array $fields = [], array $headers = []): void
    {
        self::send(self::errorBody($code, $message, $fields), $status, $headers);
    }

    /** Sucesso: {"data": ...} com $okStatus; falha: error() com statusFor(). */
    public static function fromResult(ServiceResult $result, array $statusByCode = [], int $okStatus = 200): void
    {
        if ($result->isOk()) {
            self::ok($result->data(), $okStatus);

            return;
        }

        self::error((string) $result->code(), self::statusFor($result, $statusByCode), (string) $result->message());
    }

    /** Mapa do endpoint, depois not_found 404 / forbidden 403 / unauthenticated 401; o resto 422. */
    public static function statusFor(ServiceResult $result, array $statusByCode = []): int
    {
        $code = (string) $result->code();

        return $statusByCode[$code] ?? self::STATUS_BY_CODE[$code] ?? 422;
    }

    public static function defaultMessage(string $code): string
    {
        return self::MESSAGES[$code] ?? 'Não foi possível concluir a operação.';
    }

    /** O corpo de erro unico do app. */
    public static function errorBody(string $code, string $message = '', array $fields = []): array
    {
        $error = ['code' => $code, 'message' => $message !== '' ? $message : self::defaultMessage($code)];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return ['error' => $error, 'request_id' => Logger::requestId()];
    }

    public static function paginatedBody(Page $page, ListQuery $list, ?callable $map = null, ?string $path = null): array
    {
        $link = static fn (int $number): string => $list->url(['page' => $number], $path);

        return [
            'data' => $map === null ? $page->items : array_map($map, $page->items),
            'meta' => $page->meta(),
            'links' => [
                'self' => $link($page->page),
                'first' => $link(1),
                'prev' => $page->page > 1 ? $link($page->page - 1) : null,
                'next' => $page->page < $page->pages ? $link($page->page + 1) : null,
                'last' => $link($page->pages),
            ],
        ];
    }

    public static function send(array $body, int $status = 200, array $headers = []): void
    {
        http_response_code($status);

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');

            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
