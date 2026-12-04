<?php

namespace App\Http\Client;

use RuntimeException;

/** HttpResponse::throw() em resposta 4xx/5xx. A mensagem so traz o status; o corpo fica em $response. */
final class HttpResponseException extends RuntimeException
{
    public function __construct(public readonly HttpResponse $response)
    {
        parent::__construct('Resposta HTTP ' . $response->status . '.');
    }
}
