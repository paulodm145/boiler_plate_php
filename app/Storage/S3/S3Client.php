<?php

namespace App\Storage\S3;

use App\Http\Client\HttpClient;
use App\Http\Client\HttpRequest;
use App\Http\Client\HttpResponse;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Requisicoes assinadas a um bucket S3 (AWS ou compativel: MinIO, R2, Wasabi,
 * DigitalOcean Spaces). Monta a URL no estilo de caminho ou de host virtual,
 * prefixa a pasta raiz e assina. Nao interpreta respostas: isso e do S3Disk.
 */
final class S3Client
{
    private readonly S3Signer $signer;
    /** @var callable(): DateTimeImmutable */
    private $clock;

    /** @param array<string, mixed> $config de config('filesystems.disks.<nome>') */
    public function __construct(private readonly array $config, private readonly HttpClient $http = new HttpClient(), ?callable $clock = null)
    {
        $this->signer = new S3Signer(
            (string) $config['key'],
            (string) $config['secret'],
            (string) $config['region'],
            (string) ($config['token'] ?? '')
        );
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * @param string $key chave ja com a raiz ("" = o proprio bucket)
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param resource|null $sink
     */
    public function request(
        string $method,
        string $key,
        array $query = [],
        array $headers = [],
        ?string $body = null,
        ?string $bodyFile = null,
        mixed $sink = null,
        ?bool $retryable = null
    ): HttpResponse {
        $url = $this->url($key, $query);
        $hash = match (true) {
            $body !== null => hash('sha256', $body),
            $bodyFile !== null => (string) hash_file('sha256', $bodyFile),
            default => S3Signer::EMPTY_PAYLOAD,
        };
        $signed = $this->signer->sign($method, $url, $headers, $hash, $this->now());

        return $this->http->send(new HttpRequest($method, $url, $signed, $body, $bodyFile, $sink, $retryable));
    }

    /** @param array<string, string> $query */
    public function presignedUrl(string $key, int $seconds, array $query = []): string
    {
        return $this->signer->presign('GET', $this->url($key), $seconds, $this->now(), $query);
    }

    /** Caminho do disco -> chave no bucket (com a raiz configurada). */
    public function key(string $path): string
    {
        $root = trim((string) ($this->config['root'] ?? ''), '/');

        return $root === '' ? $path : $root . '/' . $path;
    }

    /** Chave no bucket -> caminho do disco. */
    public function path(string $key): string
    {
        $root = trim((string) ($this->config['root'] ?? ''), '/');

        return $root === '' ? $key : (string) substr($key, strlen($root) + 1);
    }

    public function bucket(): string
    {
        return (string) $this->config['bucket'];
    }

    public function option(string $name, mixed $default = null): mixed
    {
        return $this->config[$name] ?? $default;
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    /** "/bucket/chave codificada", para x-amz-copy-source. */
    public function copySource(string $key): string
    {
        return '/' . $this->bucket() . '/' . self::encodeKey($key);
    }

    public static function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    /** @param array<string, string> $query */
    private function url(string $key, array $query = []): string
    {
        $endpoint = rtrim((string) ($this->config['endpoint'] ?? ''), '/');
        $region = (string) $this->config['region'];
        $pathStyle = (bool) ($this->config['use_path_style_endpoint'] ?? false);

        if ($endpoint === '') {
            $endpoint = 'https://s3.' . $region . '.amazonaws.com';
        }

        if ($pathStyle) {
            $base = $endpoint . '/' . rawurlencode($this->bucket());
        } else {
            $parts = parse_url($endpoint);
            $base = $parts['scheme'] . '://' . $this->bucket() . '.' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }

        $url = $base . '/' . self::encodeKey($key);

        if ($key === '' && $pathStyle) {
            $url = $base;
        }

        return $query === [] ? $url : $url . '?' . S3Signer::canonicalQuery($query);
    }
}
