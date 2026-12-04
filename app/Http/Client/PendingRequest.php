<?php

namespace App\Http\Client;

use App\Core\Config;
use App\Helpers\Json;
use InvalidArgumentException;

/**
 * Requisicao em montagem, criada por Http::<metodo>(). Imutavel: cada with*
 * devolve uma copia, entao uma base configurada pode ser reaproveitada.
 *
 * Corpo: $data vira JSON (padrao) ou formulario (asForm()); withBody() vence
 * $data; sem dados, sem corpo. Tentativas: config('http.attempts') ou retry();
 * so repetem 429, 5xx e erro de rede em metodo idempotente (HttpClient).
 */
final class PendingRequest
{
    private string $baseUrl = '';

    /** @var array<string, string> */
    private array $headers = [];

    private string $format = 'json';
    private ?string $rawBody = null;
    private ?int $timeout = null;
    private ?int $connectTimeout = null;
    private ?int $attempts = null;

    public function baseUrl(string $url): self
    {
        return $this->with('baseUrl', rtrim($url, '/'));
    }

    /** Nome sem diferenca de maiusculas: o novo substitui o antigo, sem duplicar. @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        $merged = $this->headers;

        foreach ($headers as $name => $value) {
            $merged = array_filter($merged, static fn (string $old) => strcasecmp($old, $name) !== 0, ARRAY_FILTER_USE_KEY);
            $merged[$name] = $value;
        }

        return $this->with('headers', $merged);
    }

    public function withToken(string $token, string $type = 'Bearer'): self
    {
        return $this->withHeaders(['Authorization' => trim($type . ' ' . $token)]);
    }

    public function withBasicAuth(string $user, string $password): self
    {
        return $this->withHeaders(['Authorization' => 'Basic ' . base64_encode($user . ':' . $password)]);
    }

    public function accept(string $contentType): self
    {
        return $this->withHeaders(['Accept' => $contentType]);
    }

    public function acceptJson(): self
    {
        return $this->accept('application/json');
    }

    public function asJson(): self
    {
        return $this->with('format', 'json');
    }

    public function asForm(): self
    {
        return $this->with('format', 'form');
    }

    public function withBody(string $content, string $contentType): self
    {
        return $this->with('rawBody', $content)->withHeaders(['Content-Type' => $contentType]);
    }

    public function timeout(int $seconds): self
    {
        return $this->with('timeout', max(1, $seconds));
    }

    public function connectTimeout(int $seconds): self
    {
        return $this->with('connectTimeout', max(1, $seconds));
    }

    /** Numero total de tentativas (1 = sem nova tentativa). */
    public function retry(int $attempts): self
    {
        return $this->with('attempts', max(1, $attempts));
    }

    /** @param array<string, mixed> $query */
    public function get(string $url, array $query = []): HttpResponse
    {
        return $this->send('GET', $url, [], $query);
    }

    /** @param array<string, mixed> $query */
    public function head(string $url, array $query = []): HttpResponse
    {
        return $this->send('HEAD', $url, [], $query);
    }

    /** @param array<string, mixed> $data */
    public function post(string $url, array $data = []): HttpResponse
    {
        return $this->send('POST', $url, $data);
    }

    /** @param array<string, mixed> $data */
    public function put(string $url, array $data = []): HttpResponse
    {
        return $this->send('PUT', $url, $data);
    }

    /** @param array<string, mixed> $data */
    public function patch(string $url, array $data = []): HttpResponse
    {
        return $this->send('PATCH', $url, $data);
    }

    /** @param array<string, mixed> $data */
    public function delete(string $url, array $data = []): HttpResponse
    {
        return $this->send('DELETE', $url, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $query
     */
    public function send(string $method, string $url, array $data = [], array $query = []): HttpResponse
    {
        $headers = $this->headers;
        $body = $this->rawBody;

        if ($body === null && $data !== []) {
            $form = $this->format === 'form';
            $body = $form ? http_build_query($data, '', '&', PHP_QUERY_RFC3986) : Json::encode($data);

            if (!in_array('content-type', array_map('strtolower', array_keys($headers)), true)) {
                $headers['Content-Type'] = $form ? 'application/x-www-form-urlencoded' : 'application/json';
            }
        }

        $request = new HttpRequest(
            $method,
            $this->url($url, $query),
            $headers,
            $body,
            timeout: $this->timeout,
            connectTimeout: $this->connectTimeout
        );

        return (new HttpClient(null, $this->attempts ?? max(1, (int) Config::get('http.attempts', 3))))->send($request);
    }

    /** @param array<string, mixed> $query */
    private function url(string $url, array $query): string
    {
        if (preg_match('#^https?://#i', $url) !== 1) {
            if ($this->baseUrl === '') {
                throw new InvalidArgumentException('URL relativa precisa de baseUrl().');
            }

            $url = $this->baseUrl . '/' . ltrim($url, '/');
        }

        if ($query === []) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function with(string $property, mixed $value): self
    {
        $copy = clone $this;
        $copy->{$property} = $value;

        return $copy;
    }
}
