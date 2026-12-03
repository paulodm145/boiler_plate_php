<?php

namespace App\Storage\S3;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Assinatura AWS Signature Version 4 para o S3, feita a mao (ADR 0002, regra 7).
 * Conferida com os exemplos publicados pela AWS (scripts/tests/s3_test.php).
 * A URL ja vem com o caminho codificado; a query e normalizada aqui.
 */
final class S3Signer
{
    public const EMPTY_PAYLOAD = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    public const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    public function __construct(
        private readonly string $key,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly string $region,
        #[\SensitiveParameter] private readonly string $token = '',
        private readonly string $service = 's3'
    ) {
    }

    /**
     * Cabecalhos a enviar: os de $headers + x-amz-date, x-amz-content-sha256,
     * x-amz-security-token (se houver) e Authorization. Host e assinado, nao devolvido.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function sign(string $method, string $url, array $headers, string $payloadHash, DateTimeImmutable $now): array
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $headers['x-amz-date'] = $amzDate;
        $headers['x-amz-content-sha256'] = $payloadHash;

        if ($this->token !== '') {
            $headers['x-amz-security-token'] = $this->token;
        }

        $canonical = ['host' => $this->host($url)];

        foreach ($headers as $name => $value) {
            $canonical[strtolower($name)] = preg_replace('/\s+/', ' ', trim($value));
        }

        ksort($canonical, SORT_STRING);
        $signedHeaders = implode(';', array_keys($canonical));
        $canonicalHeaders = '';

        foreach ($canonical as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }

        $request = implode("\n", [
            strtoupper($method),
            $this->path($url),
            self::canonicalQuery($this->query($url)),
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $headers['Authorization'] = sprintf(
            '%s Credential=%s/%s,SignedHeaders=%s,Signature=%s',
            self::ALGORITHM,
            $this->key,
            $this->scope($now),
            $signedHeaders,
            $this->signature($request, $now)
        );

        return $headers;
    }

    /**
     * URL pre-assinada (so o host assinado, corpo UNSIGNED-PAYLOAD).
     *
     * @param array<string, string> $query parametros extras (ex.: response-content-type)
     */
    public function presign(string $method, string $url, int $seconds, DateTimeImmutable $now, array $query = []): string
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $params = $this->query($url) + $query + [
            'X-Amz-Algorithm' => self::ALGORITHM,
            'X-Amz-Credential' => $this->key . '/' . $this->scope($now),
            'X-Amz-Date' => $now->format('Ymd\THis\Z'),
            'X-Amz-Expires' => (string) $seconds,
            'X-Amz-SignedHeaders' => 'host',
        ];

        if ($this->token !== '') {
            $params['X-Amz-Security-Token'] = $this->token;
        }

        $canonicalQuery = self::canonicalQuery($params);
        $request = implode("\n", [
            strtoupper($method),
            $this->path($url),
            $canonicalQuery,
            'host:' . $this->host($url) . "\n",
            'host',
            self::UNSIGNED_PAYLOAD,
        ]);

        return strtok($url, '?') . '?' . $canonicalQuery . '&X-Amz-Signature=' . $this->signature($request, $now);
    }

    /** @param array<string, string> $params */
    public static function canonicalQuery(array $params): string
    {
        $pairs = [];

        foreach ($params as $name => $value) {
            $pairs[] = [rawurlencode((string) $name), rawurlencode((string) $value)];
        }

        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $pairs));
    }

    private function signature(string $canonicalRequest, DateTimeImmutable $now): string
    {
        $toSign = implode("\n", [self::ALGORITHM, $now->format('Ymd\THis\Z'), $this->scope($now), hash('sha256', $canonicalRequest)]);
        $key = hash_hmac('sha256', $now->format('Ymd'), 'AWS4' . $this->secret, true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', $this->service, $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);

        return hash_hmac('sha256', $toSign, $key);
    }

    private function scope(DateTimeImmutable $now): string
    {
        return $now->format('Ymd') . '/' . $this->region . '/' . $this->service . '/aws4_request';
    }

    private function host(string $url): string
    {
        $parts = parse_url($url);

        return strtolower((string) $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private function path(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return $path === '' ? '/' : $path;
    }

    /** Query da URL sem parse_str (que troca "." e " " por "_"). @return array<string, string> */
    private function query(string $url): array
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $params = [];

        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[rawurldecode($name)] = rawurldecode($value);
        }

        return $params;
    }
}
