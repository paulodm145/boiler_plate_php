<?php

namespace App\Http\Client;

use InvalidArgumentException;

/**
 * Uma requisicao HTTP de saida. Corpo em texto ($body) ou em arquivo local
 * ($bodyFile, enviado sem carregar na memoria), nunca os dois. $sink recebe o
 * corpo de uma resposta 2xx (download direto para arquivo); erro fica em
 * HttpResponse::$body. Sem $retryable, so metodos idempotentes repetem.
 * $timeout/$connectTimeout (segundos) vencem os padroes do transporte.
 */
final readonly class HttpRequest
{
    private const IDEMPOTENT = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];

    public string $method;
    public bool $retryable;

    /**
     * @param array<string, string> $headers
     * @param resource|null $sink
     */
    public function __construct(
        string $method,
        public string $url,
        public array $headers = [],
        public ?string $body = null,
        public ?string $bodyFile = null,
        public mixed $sink = null,
        ?bool $retryable = null,
        public ?int $timeout = null,
        public ?int $connectTimeout = null
    ) {
        $this->method = strtoupper($method);

        if (!preg_match('#^https?://[^/?\#]+#i', $url)) {
            throw new InvalidArgumentException('URL de saida precisa ser http(s).');
        }

        if ($body !== null && $bodyFile !== null) {
            throw new InvalidArgumentException('Corpo em texto ou em arquivo, nao os dois.');
        }

        if ($sink !== null && !is_resource($sink)) {
            throw new InvalidArgumentException('sink precisa ser um stream aberto.');
        }

        $this->retryable = $retryable ?? in_array($this->method, self::IDEMPOTENT, true);
    }

    /** "GET https://host/caminho": para log e erro, sem query (assinaturas) e sem cabecalhos. */
    public function describe(): string
    {
        return $this->method . ' ' . strtok($this->url, '?#');
    }
}
