<?php

namespace App\Http\Client;

use App\Core\Config;
use App\Helpers\Json;

/**
 * Fachada do cliente HTTP de saida (ADR 0003, docs/http.md):
 *
 *     Http::timeout(3)->acceptJson()->get('https://viacep.com.br/ws/29100000/json/');
 *     Http::baseUrl('https://api.exemplo.com')->withToken($t)->post('/v1/pedidos', ['total' => 1000]);
 *
 * Toda requisicao do processo passa por Http::transport() (CurlTransport com
 * config('http.*')); nos testes, Http::fake() troca esse transporte e
 * Http::reset() desfaz, num finally.
 *
 * @method static PendingRequest baseUrl(string $url)
 * @method static PendingRequest withHeaders(array $headers)
 * @method static PendingRequest withToken(string $token, string $type = 'Bearer')
 * @method static PendingRequest withBasicAuth(string $user, string $password)
 * @method static PendingRequest accept(string $contentType)
 * @method static PendingRequest acceptJson()
 * @method static PendingRequest asJson()
 * @method static PendingRequest asForm()
 * @method static PendingRequest withBody(string $content, string $contentType)
 * @method static PendingRequest timeout(int $seconds)
 * @method static PendingRequest connectTimeout(int $seconds)
 * @method static PendingRequest retry(int $attempts)
 * @method static HttpResponse get(string $url, array $query = [])
 * @method static HttpResponse head(string $url, array $query = [])
 * @method static HttpResponse post(string $url, array $data = [])
 * @method static HttpResponse put(string $url, array $data = [])
 * @method static HttpResponse patch(string $url, array $data = [])
 * @method static HttpResponse delete(string $url, array $data = [])
 * @method static HttpResponse send(string $method, string $url, array $data = [], array $query = [])
 */
final class Http
{
    private static ?Transport $transport = null;

    private function __construct()
    {
    }

    /** @param list<mixed> $arguments */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        return (new PendingRequest())->{$method}(...$arguments);
    }

    public static function transport(): Transport
    {
        return self::$transport ??= new CurlTransport(
            (int) Config::get('http.timeout', 60),
            (int) Config::get('http.connect_timeout', 10),
            (string) Config::get('http.user_agent', '')
        );
    }

    /**
     * Troca o transporte do processo por um FakeTransport: fila, callable ou mapa
     * 'padrao de URL' => resposta (veja FakeTransport).
     *
     * @param list<HttpResponse|\Throwable|callable>|array<string, HttpResponse|\Throwable|callable>|callable $responses
     */
    public static function fake(array|callable $responses = []): FakeTransport
    {
        $fake = new FakeTransport($responses);
        self::$transport = $fake;

        return $fake;
    }

    public static function reset(): void
    {
        self::$transport = null;
    }

    /**
     * Resposta pronta para o fake. Array vira JSON com content-type application/json.
     *
     * @param array<mixed>|string $body
     * @param array<string, string> $headers
     */
    public static function response(array|string $body = '', int $status = 200, array $headers = []): HttpResponse
    {
        if (is_array($body)) {
            $headers = array_change_key_case($headers, CASE_LOWER) + ['content-type' => 'application/json'];
            $body = Json::encode($body);
        }

        return new HttpResponse($status, $headers, $body);
    }
}
