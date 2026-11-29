<?php

namespace App\Http\Api;

use RuntimeException;

/**
 * Erro de API com status e codigo proprios (400 invalid_json, 415...). Lancada
 * em qualquer ponto da requisicao e entregue pelo Router::dispatch() como
 * ApiResponse::error() -- o controller nao monta a resposta de erro a mao.
 */
final class ApiException extends RuntimeException
{
    public function __construct(
        private readonly string $errorCode,
        private readonly int $status,
        string $message = '',
        private readonly array $fields = [],
        private readonly array $headers = []
    ) {
        parent::__construct($message !== '' ? $message : ApiResponse::defaultMessage($errorCode));
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function fields(): array
    {
        return $this->fields;
    }

    public function headers(): array
    {
        return $this->headers;
    }
}
