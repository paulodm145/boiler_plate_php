<?php

namespace App\Http\Api;

/** Leitura da requisicao da API: o caminho e o corpo JSON (400 malformado, 415 tipo errado). */
final class ApiRequest
{
    /** Metodos que mandam corpo; neles, corpo nao vazio precisa ser application/json. */
    private const BODY_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private function __construct()
    {
    }

    /** /api e tudo abaixo dele (/api/v1/...). */
    public static function isApiPath(string $path): bool
    {
        return $path === '/api' || str_starts_with($path, '/api/');
    }

    /**
     * Corpo JSON como array associativo. Os argumentos nulos vem da requisicao atual
     * (php://input, CONTENT_TYPE, REQUEST_METHOD). Corpo vazio -> [].
     *
     * @throws ApiException 415 unsupported_media_type | 400 invalid_json
     */
    public static function json(?string $raw = null, ?string $contentType = null, ?string $method = null): array
    {
        $raw ??= (string) file_get_contents('php://input');
        $contentType ??= (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        $method = strtoupper($method ?? (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (trim($raw) === '') {
            return [];
        }

        if (in_array($method, self::BODY_METHODS, true) && stripos($contentType, 'application/json') === false) {
            throw new ApiException('unsupported_media_type', 415);
        }

        $decoded = json_decode($raw, true);

        // So objeto JSON: escalar ("abc", 123) ou lista nao sao um recurso.
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ApiException('invalid_json', 400);
        }

        return $decoded;
    }
}
