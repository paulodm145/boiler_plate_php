<?php

namespace App\Http\Client;

use RuntimeException;
use Throwable;

/**
 * Transporte dos testes. Respostas em fila (HttpResponse, Throwable para lancar,
 * ou callable(HttpRequest): HttpResponse) ou um unico callable para todas.
 * Guarda as requisicoes em $requests.
 */
final class FakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|Throwable|callable> */
    private array $queue;

    /** @var callable|null */
    private $handler;

    /** @param list<HttpResponse|Throwable|callable>|callable $responses */
    public function __construct(array|callable $responses = [])
    {
        if (is_callable($responses)) {
            $this->handler = $responses;
            $this->queue = [];
        } else {
            $this->handler = null;
            $this->queue = $responses;
        }
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $next = $this->handler ?? array_shift($this->queue);

        if ($next === null) {
            throw new RuntimeException('FakeTransport sem resposta para ' . $request->describe());
        }

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next instanceof HttpResponse ? $next : $next($request);
    }
}
