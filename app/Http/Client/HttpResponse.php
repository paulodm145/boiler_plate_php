<?php

namespace App\Http\Client;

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

    /** @return array<mixed> corpo JSON decodificado ([] se vazio ou invalido) */
    public function json(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }
}
