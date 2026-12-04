<?php

namespace App\Http\Client;

use RuntimeException;
use Throwable;

/**
 * Transporte dos testes. Respostas em fila (lista de HttpResponse, Throwable
 * para lancar, ou callable(HttpRequest): HttpResponse), um unico callable para
 * todas, ou um mapa 'padrao de URL' => resposta ('*' casa qualquer trecho; o
 * padrao e comparado com a URL inteira e com ela sem o esquema). Guarda as
 * requisicoes em $requests.
 */
final class FakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|Throwable|callable> */
    private array $queue = [];

    /** @var array<string, HttpResponse|Throwable|callable> */
    private array $routes = [];

    /** @var callable|null */
    private $handler = null;

    /** @param list<HttpResponse|Throwable|callable>|array<string, HttpResponse|Throwable|callable>|callable $responses */
    public function __construct(array|callable $responses = [])
    {
        if (is_callable($responses)) {
            $this->handler = $responses;
        } elseif ($responses !== [] && !array_is_list($responses)) {
            $this->routes = $responses;
        } else {
            $this->queue = $responses;
        }
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $next = $this->handler ?? ($this->routes !== [] ? $this->route($request->url) : array_shift($this->queue));

        if ($next === null) {
            throw new RuntimeException('FakeTransport sem resposta para ' . $request->describe());
        }

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next instanceof HttpResponse ? $next : $next($request);
    }

    /** @param callable(HttpRequest): bool $matches */
    public function assertSent(callable $matches): void
    {
        foreach ($this->requests as $request) {
            if ($matches($request)) {
                return;
            }
        }

        throw new RuntimeException('Nenhuma requisicao enviada casou com o esperado. Enviadas: ' . $this->sentList());
    }

    public function assertSentCount(int $count): void
    {
        if (count($this->requests) !== $count) {
            throw new RuntimeException(sprintf('Esperava %d requisicoes, foram %d: %s', $count, count($this->requests), $this->sentList()));
        }
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    private function route(string $url): HttpResponse|Throwable|callable|null
    {
        $withoutScheme = (string) preg_replace('#^https?://#i', '', $url);

        foreach ($this->routes as $pattern => $response) {
            $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#i';

            if (preg_match($regex, $url) === 1 || preg_match($regex, $withoutScheme) === 1) {
                return $response;
            }
        }

        return null;
    }

    private function sentList(): string
    {
        return $this->requests === [] ? '(nenhuma)' : implode(', ', array_map(static fn (HttpRequest $r) => $r->describe(), $this->requests));
    }
}
