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
 */
final class Http
{
    private static ?Transport $transport = null;

    private function __construct()
    {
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
