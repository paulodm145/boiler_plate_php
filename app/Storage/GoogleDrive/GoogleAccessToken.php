<?php

namespace App\Storage\GoogleDrive;

use App\Cache\Cache;
use App\Http\Client\HttpClient;
use App\Http\Client\HttpRequest;
use App\Storage\StorageException;

/**
 * Access token do Google para o Drive, de dois jeitos (config 'auth'):
 *
 * - service_account: JWT RS256 assinado com a chave do JSON da conta de servico
 *   (grant jwt-bearer). O ADR 0001 proibe RS256 nos tokens da nossa API; aqui e o
 *   Google que exige, para provar a identidade da conta (ADR 0002).
 * - oauth: refresh token de uma conta Google (scripts/drive-authorize.php).
 *
 * O token vai para o Cache:: com 5 minutos de folga (ADR 0002, regra 5); a
 * chave do cache nao leva segredo. Credencial nunca vai para log ou excecao.
 */
final class GoogleAccessToken
{
    public const TOKEN_URI = 'https://oauth2.googleapis.com/token';
    private const SCOPE_PREFIX = 'https://www.googleapis.com/auth/';
    private const MARGIN_SECONDS = 300;

    private ?string $token = null;
    private int $expiresAt = 0;
    /** @var callable(string): mixed */
    private $cacheGet;
    /** @var callable(string, string, int): void */
    private $cachePut;
    /** @var callable(): int */
    private $clock;

    /** @param array<string, mixed> $config de config('filesystems.disks.<nome>') */
    public function __construct(
        private readonly array $config,
        private readonly HttpClient $http = new HttpClient(),
        ?callable $cacheGet = null,
        ?callable $cachePut = null,
        ?callable $clock = null
    ) {
        $this->cacheGet = $cacheGet ?? static fn (string $key): mixed => Cache::get($key);
        $this->cachePut = $cachePut ?? static fn (string $key, string $value, int $seconds) => Cache::put($key, $value, $seconds);
        $this->clock = $clock ?? 'time';
    }

    /** Escopo pedido: config 'scope', senao "drive" para conta de servico e "drive.file" para OAuth. */
    public static function scopeFor(array $config): string
    {
        $scope = trim((string) ($config['scope'] ?? ''));

        if ($scope === '') {
            $scope = ($config['auth'] ?? '') === 'service_account' ? 'drive' : 'drive.file';
        }

        return str_contains($scope, '://') ? $scope : self::SCOPE_PREFIX . $scope;
    }

    public function get(): string
    {
        $now = ($this->clock)();

        if ($this->token !== null && $now < $this->expiresAt) {
            return $this->token;
        }

        $cached = ($this->cacheGet)($this->cacheKey());

        if (is_string($cached) && $cached !== '') {
            $this->token = $cached;
            $this->expiresAt = $now + 60; // nao sabemos quanto resta; relemos do cache logo

            return $cached;
        }

        $data = $this->fetch($now);
        $lifetime = max(60, (int) ($data['expires_in'] ?? 3600) - self::MARGIN_SECONDS);
        $this->token = (string) $data['access_token'];
        $this->expiresAt = $now + $lifetime;
        ($this->cachePut)($this->cacheKey(), $this->token, $lifetime);

        return $this->token;
    }

    /** Descarta o token (o Google respondeu 401): o proximo get() pede outro. */
    public function forget(): void
    {
        $this->token = null;
        $this->expiresAt = 0;
        ($this->cachePut)($this->cacheKey(), '', 1);
    }

    /** @return array<string, mixed> */
    private function fetch(int $now): array
    {
        if (($this->config['auth'] ?? '') === 'service_account') {
            $account = $this->serviceAccount();
            $uri = (string) ($account['token_uri'] ?? self::TOKEN_URI);
            $form = [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->assertion($account, $uri, $now),
            ];
        } else {
            $uri = self::TOKEN_URI;
            $form = [
                'grant_type' => 'refresh_token',
                'client_id' => (string) $this->config['client_id'],
                'client_secret' => (string) $this->config['client_secret'],
                'refresh_token' => (string) $this->config['refresh_token'],
            ];
        }

        return self::postForm($this->http, $uri, $form, 'access_token');
    }

    /**
     * POST de formulario ao endpoint de token; exige $field na resposta.
     *
     * @param array<string, string> $form
     * @return array<string, mixed>
     */
    public static function postForm(HttpClient $http, string $uri, array $form, string $field): array
    {
        $response = $http->send(new HttpRequest('POST', $uri, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($form), retryable: true));
        $data = $response->json();

        if (!$response->successful() || !is_string($data[$field] ?? null) || $data[$field] === '') {
            $reason = is_string($data['error'] ?? null) ? $data['error'] : 'sem ' . $field;

            throw new StorageException('Google OAuth falhou: HTTP ' . $response->status . ' (' . preg_replace('/[^a-z_]/i', '', $reason) . ').');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function serviceAccount(): array
    {
        $file = (string) $this->config['credentials'];

        if ($file !== '' && $file[0] !== '/') {
            $file = dirname(__DIR__, 3) . '/' . $file;
        }

        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (!is_array($data) || empty($data['client_email']) || empty($data['private_key'])) {
            throw new StorageException('JSON da conta de servico do Google ausente ou invalido (GOOGLE_DRIVE_CREDENTIALS).');
        }

        return $data;
    }

    /** @param array<string, mixed> $account */
    private function assertion(array $account, string $audience, int $now): string
    {
        $encode = static fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $input = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            . '.' . $encode((string) json_encode([
                'iss' => (string) $account['client_email'],
                'scope' => self::scopeFor($this->config),
                'aud' => $audience,
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_UNESCAPED_SLASHES));

        $key = openssl_pkey_get_private((string) $account['private_key']);

        if ($key === false || !openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new StorageException('Chave privada da conta de servico do Google invalida.');
        }

        return $input . '.' . $encode($signature);
    }

    private function cacheKey(): string
    {
        $identity = ($this->config['auth'] ?? '') === 'service_account'
            ? 'sa|' . (string) $this->config['credentials']
            : 'oauth|' . (string) $this->config['client_id'];

        return 'storage:google-token:' . sha1($identity . '|' . self::scopeFor($this->config));
    }
}
