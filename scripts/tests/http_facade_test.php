<?php

declare(strict_types=1);

use App\Http\Client\FakeTransport;
use App\Http\Client\Http;
use App\Http\Client\HttpRequest;
use App\Http\Client\HttpResponse;
use App\Http\Client\HttpResponseException;

echo "\nFachada Http\n";

/** Roda $body com um fake que responde 'ok' a tudo e devolve a primeira requisicao. */
function httpFacadeSent(callable $body): HttpRequest
{
    try {
        $fake = Http::fake(fn (HttpRequest $request) => Http::response('ok'));
        $body();

        return $fake->requests[0];
    } finally {
        Http::reset();
    }
}

it('get junta a query na URL que ja tem ? e nao manda corpo', function (): void {
    $request = httpFacadeSent(fn () => Http::get('https://a.test/busca?x=1', ['q' => 'são paulo']));

    assertSame('GET', $request->method);
    assertSame('https://a.test/busca?x=1&q=s%C3%A3o%20paulo', $request->url);
    assertSame(null, $request->body);
});

it('baseUrl + withToken + post manda JSON e nao repete sozinho', function (): void {
    $request = httpFacadeSent(fn () => Http::baseUrl('https://a.test/v1/')->withToken('t')->post('/pedidos', ['total' => 10]));

    assertSame('POST', $request->method);
    assertSame('https://a.test/v1/pedidos', $request->url);
    assertSame('Bearer t', $request->headers['Authorization']);
    assertSame('application/json', $request->headers['Content-Type']);
    assertSame('{"total":10}', $request->body);
    assertFalse($request->retryable);
});

it('asForm manda x-www-form-urlencoded', function (): void {
    $request = httpFacadeSent(fn () => Http::asForm()->post('https://a.test/token', ['a' => 1, 'b' => 'x y']));

    assertSame('a=1&b=x%20y', $request->body);
    assertSame('application/x-www-form-urlencoded', $request->headers['Content-Type']);
});

it('post sem dados vai sem corpo e sem Content-Type', function (): void {
    $request = httpFacadeSent(fn () => Http::post('https://a.test/ping'));

    assertSame(null, $request->body);
    assertFalse(isset($request->headers['Content-Type']));
});

it('withBody vence os dados e leva o proprio Content-Type', function (): void {
    $request = httpFacadeSent(fn () => Http::withBody('<x/>', 'application/xml')->put('https://a.test/doc', ['ignorado' => 1]));

    assertSame('<x/>', $request->body);
    assertSame('application/xml', $request->headers['Content-Type']);
});

it('withBasicAuth, acceptJson, timeout e connectTimeout', function (): void {
    $request = httpFacadeSent(fn () => Http::withBasicAuth('u', 'p')->acceptJson()->timeout(3)->connectTimeout(2)->get('https://a.test/'));

    assertSame('Basic dTpw', $request->headers['Authorization']);
    assertSame('application/json', $request->headers['Accept']);
    assertSame(3, $request->timeout);
    assertSame(2, $request->connectTimeout);
});

it('cada with* devolve uma copia (a base nao muda)', function (): void {
    $request = httpFacadeSent(function (): void {
        $base = Http::withHeaders(['X-A' => '1']);
        $base->withHeaders(['X-B' => '2']);
        $base->get('https://a.test/');
    });

    assertSame('1', $request->headers['X-A']);
    assertFalse(isset($request->headers['X-B']));
});

it('URL relativa sem baseUrl e recusada', function (): void {
    try {
        Http::fake();
        assertThrowsClass(InvalidArgumentException::class, fn () => Http::get('/sem-base'));
    } finally {
        Http::reset();
    }
});

it('retry(2) repete um 503 em GET', function (): void {
    try {
        $fake = Http::fake([Http::response('', 503), Http::response('ok')]);

        assertSame('ok', Http::retry(2)->get('https://a.test/')->body);
        $fake->assertSentCount(2);
    } finally {
        Http::reset();
    }
});

it('HttpResponse: json com chave, failed, clientError, serverError', function (): void {
    $response = Http::response(['data' => [['name' => 'Ana']]]);

    assertSame('Ana', $response->json('data.0.name'));
    assertSame('d', $response->json('x', 'd'));
    assertSame([], (new HttpResponse(200, [], 'lixo'))->json());
    assertTrue((new HttpResponse(404))->failed());
    assertTrue((new HttpResponse(404))->clientError());
    assertFalse((new HttpResponse(404))->serverError());
    assertTrue((new HttpResponse(503))->serverError());
    assertFalse((new HttpResponse(200))->failed());
});

it('throw lanca HttpResponseException em 4xx/5xx e devolve a resposta em 2xx', function (): void {
    $ok = new HttpResponse(200, [], 'ok');
    assertSame($ok, $ok->throw());

    try {
        (new HttpResponse(404, [], 'nao achei'))->throw();
        throw new RuntimeException('deveria ter lancado');
    } catch (HttpResponseException $exception) {
        assertSame(404, $exception->response->status);
        assertSame('Resposta HTTP 404.', $exception->getMessage());
    }
});

it('cabecalho com outra caixa nao duplica: o mais novo vence e o Content-Type do usuario fica', function (): void {
    $request = httpFacadeSent(fn () => Http::withHeaders(['content-type' => 'application/vnd.api+json', 'authorization' => 'velho'])
        ->withToken('novo')
        ->post('https://a.test/x', ['a' => 1]));

    $names = array_map('strtolower', array_keys($request->headers));
    assertSame(count($names), count(array_unique($names)));
    assertSame('Bearer novo', $request->headers['Authorization']);
    assertSame('application/vnd.api+json', $request->headers['content-type']);
});
