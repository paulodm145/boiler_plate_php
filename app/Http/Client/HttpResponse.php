<?php

namespace App\Http\Client;

use App\Helpers\Arr;

/** Resposta HTTP. Cabecalhos com nome em minusculas; $sinkBytes = quanto foi para o stream da requisicao. */
final readonly class HttpResponse
{
    /** @var array<string, string> */
    public array $headers;

    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        array $headers = [],
        public string $body = '',
        public int $sinkBytes = 0
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function failed(): bool
    {
        return $this->status >= 400;
    }

    public function clientError(): bool
    {
        return $this->status >= 400 && $this->status < 500;
    }

    public function serverError(): bool
    {
        return $this->status >= 500;
    }

    /**
     * Corpo JSON decodificado. Sem chave: array ([] se vazio ou invalido).
     * Com chave em notacao de ponto ('data.0.name'): o valor, ou $default.
     */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        $data = json_decode($this->body, true);
        $data = is_array($data) ? $data : [];

        return $key === null ? $data : Arr::get($data, $key, $default);
    }

    /** @throws HttpResponseException em 4xx/5xx */
    public function throw(): static
    {
        if ($this->failed()) {
            throw new HttpResponseException($this);
        }

        return $this;
    }
}
