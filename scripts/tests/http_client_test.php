<?php

declare(strict_types=1);

use App\Http\Client\CurlTransport;
use App\Http\Client\FakeTransport;
use App\Http\Client\Http;
use App\Http\Client\HttpClient;
use App\Http\Client\HttpException;
use App\Http\Client\HttpRequest;
use App\Http\Client\HttpResponse;

echo "\nCliente HTTP\n";

// Os avisos do HttpClient vao para um log temporario, nao para a saida do runner.
$httpClientLogDir = tempDir();
App\Core\Logger::reset();
App\Core\Logger::configure($httpClientLogDir, 'testing', 'debug');

function httpClientForTest(FakeTransport $transport, array &$sleeps = []): HttpClient
{
    return new HttpClient($transport, 3, 100, static function (int $ms) use (&$sleeps): void {
        $sleeps[] = $ms;
    });
}

it('devolve a resposta e guarda a requisicao no fake', function (): void {
    $fake = new FakeTransport([new HttpResponse(200, ['etag' => '"abc"'], 'ok')]);
    $response = httpClientForTest($fake)->send(new HttpRequest('GET', 'https://exemplo.test/a?b=1', ['Accept' => 'text/plain']));

    assertSame(200, $response->status);
    assertSame('ok', $response->body);
    assertSame('"abc"', $response->header('ETag'));
    assertTrue($response->successful());
    assertSame('https://exemplo.test/a?b=1', $fake->requests[0]->url);
    assertSame('text/plain', $fake->requests[0]->headers['Accept']);
});

it('tenta de novo em 503, 429 e erro de rede, com espera crescente', function (): void {
    $sleeps = [];
    $fake = new FakeTransport([new HttpResponse(503), new HttpException('conexao recusada'), new HttpResponse(200, [], 'ok')]);
    $response = httpClientForTest($fake, $sleeps)->send(new HttpRequest('PUT', 'https://exemplo.test/x', [], 'corpo'));

    assertSame(200, $response->status);
    assertSame(3, count($fake->requests));
    assertSame(2, count($sleeps));
    assertTrue($sleeps[0] >= 100 && $sleeps[0] < 200, 'primeira espera ~ base');
    assertTrue($sleeps[1] >= 200 && $sleeps[1] < 400, 'segunda espera ~ 2x base');
});

it('respeita Retry-After em segundos, com teto', function (): void {
    $sleeps = [];
    $fake = new FakeTransport([new HttpResponse(429, ['retry-after' => '2']), new HttpResponse(429, ['retry-after' => '3600']), new HttpResponse(204)]);
    httpClientForTest($fake, $sleeps)->send(new HttpRequest('GET', 'https://exemplo.test/x'));

    assertSame([2000, HttpClient::MAX_DELAY_MS], $sleeps);
});

it('depois das tentativas devolve a ultima resposta de erro', function (): void {
    $fake = new FakeTransport([new HttpResponse(500), new HttpResponse(502), new HttpResponse(503, [], 'fim')]);
    $response = httpClientForTest($fake)->send(new HttpRequest('GET', 'https://exemplo.test/x'));

    assertSame(503, $response->status);
    assertSame('fim', $response->body);
    assertFalse($response->successful());
});

it('depois das tentativas, erro de rede vira HttpException', function (): void {
    $fake = new FakeTransport([new HttpException('a'), new HttpException('b'), new HttpException('c')]);

    assertThrowsClass(HttpException::class, fn () => httpClientForTest($fake)->send(new HttpRequest('GET', 'https://exemplo.test/x')));
    assertSame(3, count($fake->requests));
});

it('POST nao repete sozinho; com retryable: true repete', function (): void {
    $fake = new FakeTransport([new HttpResponse(503), new HttpResponse(200)]);
    assertSame(503, httpClientForTest($fake)->send(new HttpRequest('POST', 'https://exemplo.test/x', [], 'a'))->status);
    assertSame(1, count($fake->requests));

    $fake = new FakeTransport([new HttpResponse(503), new HttpResponse(200)]);
    assertSame(200, httpClientForTest($fake)->send(new HttpRequest('POST', 'https://exemplo.test/x', [], 'a', retryable: true))->status);
});

it('4xx que nao e 429 nao repete', function (): void {
    $fake = new FakeTransport([new HttpResponse(403), new HttpResponse(200)]);

    assertSame(403, httpClientForTest($fake)->send(new HttpRequest('GET', 'https://exemplo.test/x'))->status);
    assertSame(1, count($fake->requests));
});

it('resposta para stream que ja gravou bytes nao repete', function (): void {
    $sink = fopen('php://memory', 'w+b');
    $fake = new FakeTransport([static function (HttpRequest $request): HttpResponse {
        fwrite($request->sink, 'metade');

        return new HttpResponse(200, [], '', 6);
    }]);
    $response = httpClientForTest($fake)->send(new HttpRequest('GET', 'https://exemplo.test/x', sink: $sink));
    rewind($sink);

    assertSame(6, $response->sinkBytes);
    assertSame('metade', stream_get_contents($sink));
});

it('erro de rede depois de gravar parte no stream nao repete (nao duplica bytes)', function (): void {
    $sink = fopen('php://memory', 'w+b');
    $fake = new FakeTransport([
        static function (HttpRequest $request): HttpResponse {
            fwrite($request->sink, 'metade');
            throw new HttpException('conexao caiu');
        },
        new HttpResponse(200, [], '', 0),
    ]);

    assertThrowsClass(HttpException::class, fn () => httpClientForTest($fake)->send(new HttpRequest('GET', 'https://exemplo.test/x', sink: $sink)));
    assertSame(1, count($fake->requests));
    rewind($sink);
    assertSame('metade', stream_get_contents($sink));
});

it('HttpRequest recusa corpo em texto e em arquivo juntos, e esquema que nao e http(s)', function (): void {
    assertThrowsClass(InvalidArgumentException::class, fn () => new HttpRequest('PUT', 'https://exemplo.test/x', [], 'a', bodyFile: __FILE__));
    assertThrowsClass(InvalidArgumentException::class, fn () => new HttpRequest('GET', 'file:///etc/passwd'));
    assertThrowsClass(InvalidArgumentException::class, fn () => new HttpRequest('GET', 'ftp://exemplo.test/x'));
});

it('descricao para log nao leva query string nem cabecalhos', function (): void {
    $request = new HttpRequest('GET', 'https://bucket.s3.test/a/b.pdf?X-Amz-Signature=segredo', ['Authorization' => 'Bearer segredo']);

    assertSame('GET https://bucket.s3.test/a/b.pdf', $request->describe());
});

it('CurlTransport: corpo em arquivo vai inteiro e resposta 2xx vai ao stream', function (): void {
    if (!curlTestServerAvailable()) {
        echo "    (pulado: servidor HTTP local de teste indisponivel)\n";

        return;
    }

    $file = tempnam(sys_get_temp_dir(), 'body');
    file_put_contents($file, str_repeat('x', 300000));
    $transport = new CurlTransport(10);

    $echo = $transport->send(new HttpRequest('PUT', curlTestServerUrl('/echo'), ['Content-Type' => 'application/octet-stream'], bodyFile: $file));
    assertSame(200, $echo->status);
    assertSame('300000', $echo->body);

    $sink = fopen('php://memory', 'w+b');
    $download = $transport->send(new HttpRequest('GET', curlTestServerUrl('/bytes'), sink: $sink));
    rewind($sink);
    assertSame(200, $download->status);
    assertSame('', $download->body);
    assertSame(5, $download->sinkBytes);
    assertSame('12345', stream_get_contents($sink));

    $sink = fopen('php://memory', 'w+b');
    $missing = $transport->send(new HttpRequest('GET', curlTestServerUrl('/missing'), sink: $sink));
    assertSame(404, $missing->status);
    assertSame('nao achei', $missing->body, 'erro nao vai ao stream');
    assertSame(0, $missing->sinkBytes);
    assertSame('teste', $missing->header('X-Server'));

    $head = $transport->send(new HttpRequest('HEAD', curlTestServerUrl('/bytes')));
    assertSame(200, $head->status);
    assertSame('5', $head->header('content-length'));
});

it('CurlTransport: corpo em texto sem Content-Type nao vira formulario', function (): void {
    if (!curlTestServerAvailable()) {
        echo "    (pulado: servidor HTTP local de teste indisponivel)\n";

        return;
    }

    $response = (new CurlTransport(10))->send(new HttpRequest('PUT', curlTestServerUrl('/content-type'), [], 'a=1&b=2'));

    assertSame('application/octet-stream|7', $response->body);
});

it('CurlTransport: conexao recusada vira HttpException sem a URL completa', function (): void {
    try {
        (new CurlTransport(2))->send(new HttpRequest('GET', 'http://127.0.0.1:1/x?token=segredo'));
        throw new RuntimeException('deveria ter lancado');
    } catch (HttpException $exception) {
        assertFalse(str_contains($exception->getMessage(), 'segredo'));
    }
});

it('log de falha nao leva assinatura da query', function () use ($httpClientLogDir): void {
    $fake = new FakeTransport([new HttpResponse(500), new HttpResponse(500), new HttpResponse(500)]);
    httpClientForTest($fake)->send(new HttpRequest('GET', 'https://exemplo.test/x?X-Amz-Signature=segredo123', ['Authorization' => 'segredo456']));
    $log = implode('', array_map('file_get_contents', glob($httpClientLogDir . '/*.log') ?: []));

    assertContains('GET https://exemplo.test/x', $log);
    assertFalse(str_contains($log, 'segredo123') || str_contains($log, 'segredo456'));
});

it('Http::fake intercepta um HttpClient criado antes do fake', function (): void {
    $client = new HttpClient(null, 1);

    try {
        Http::fake([Http::response('ok')]);
        assertSame('ok', $client->send(new HttpRequest('GET', 'https://a.test/x'))->body);
    } finally {
        Http::reset();
    }
});

it('fake com mapa escolhe a resposta pelo padrao da URL', function (): void {
    try {
        Http::fake([
            'viacep.com.br/ws/*' => Http::response(['cep' => '29100-000']),
            'https://brasilapi.com.br/*' => Http::response([], 404),
        ]);
        $client = new HttpClient(null, 1);

        $viacep = $client->send(new HttpRequest('GET', 'https://viacep.com.br/ws/29100000/json/'));
        assertSame('29100-000', $viacep->json()['cep']);
        assertSame('application/json', $viacep->header('Content-Type'));
        assertSame(404, $client->send(new HttpRequest('GET', 'https://brasilapi.com.br/api/cep/v2/1'))->status);
        assertThrowsClass(RuntimeException::class, fn () => $client->send(new HttpRequest('GET', 'https://outro.test/')));
    } finally {
        Http::reset();
    }
});

it('assertSent, assertSentCount e assertNothingSent', function (): void {
    try {
        $fake = Http::fake(fn (HttpRequest $request) => Http::response('ok'));
        $fake->assertNothingSent();
        (new HttpClient(null, 1))->send(new HttpRequest('GET', 'https://a.test/x'));

        $fake->assertSent(fn (HttpRequest $request) => $request->method === 'GET');
        $fake->assertSentCount(1);
        assertThrowsClass(RuntimeException::class, fn () => $fake->assertSent(fn (HttpRequest $request) => $request->method === 'POST'));
        assertThrowsClass(RuntimeException::class, fn () => $fake->assertSentCount(2));
        assertThrowsClass(RuntimeException::class, fn () => $fake->assertNothingSent());
    } finally {
        Http::reset();
    }
});

it('CurlTransport: User-Agent padrao e timeout da requisicao', function (): void {
    if (!curlTestServerAvailable()) {
        echo "    (pulado: servidor HTTP local de teste indisponivel)\n";

        return;
    }

    $transport = new CurlTransport(60, 10, 'Teste/1.0');

    assertSame('Teste/1.0', $transport->send(new HttpRequest('GET', curlTestServerUrl('/agent')))->body);
    assertSame('Outro/2.0', $transport->send(new HttpRequest('GET', curlTestServerUrl('/agent'), ['User-Agent' => 'Outro/2.0']))->body);
    assertThrowsClass(HttpException::class, fn () => $transport->send(new HttpRequest('GET', curlTestServerUrl('/slow'), timeout: 1)));
});
