<?php

declare(strict_types=1);

namespace App\Core\Jwt;

use App\Core\Clock;
use App\Core\Jwt\Exception\ExpiredTokenException;
use App\Core\Jwt\Exception\InvalidTokenException;
use InvalidArgumentException;
use JsonException;
use SodiumException;
use stdClass;

/**
 * Valida um access token e devolve as Claims. E o UNICO jeito de ler um token:
 * nao existe decode sem verificacao. Ordem fixa (ADR 0001): tamanho, segmentos,
 * header (lista fechada, typ, kid, alg da CHAVE), assinatura sobre os bytes
 * recebidos e, so depois, o payload e as claims.
 *
 * Toda falha lanca InvalidTokenException (ou ExpiredTokenException) com um
 * motivo curto para o log; o token e a assinatura nunca entram na excecao.
 */
final class JwtDecoder
{
    public const MAX_TOKEN_BYTES = 8192;
    private const JSON_MAX_DEPTH = 8;
    private const ALLOWED_HEADERS = ['alg', 'typ', 'kid'];

    public function __construct(
        private readonly JwtConfig $config,
        private readonly Clock $clock,
    ) {
    }

    /** @throws InvalidTokenException */
    public function decode(#[\SensitiveParameter] string $token): Claims
    {
        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            self::fail('token_too_large');
        }

        $segments = explode('.', $token);

        if (count($segments) !== 3 || in_array('', $segments, true)) {
            self::fail('malformed_segments');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $segments;

        $key = $this->keyFor(self::object($encodedHeader, 'malformed_header'));
        $signature = self::bytes($encodedSignature, 'malformed_signature', $key->kid);

        if (!self::verify($key, $encodedHeader . '.' . $encodedPayload, $signature)) {
            self::fail('bad_signature', $key->kid);
        }

        return $this->claims(self::object($encodedPayload, 'malformed_payload', $key->kid), $key->kid);
    }

    /** Header: so alg/typ/kid; o algoritmo vem da chave, o alg do header so confere. */
    private function keyFor(array $header): JwtKey
    {
        if (array_diff(array_keys($header), self::ALLOWED_HEADERS) !== []) {
            self::fail('forbidden_header');                     // jku, x5u, jwk, x5c, crit, enc, zip...
        }

        $alg = $header['alg'] ?? null;

        if (!is_string($alg)) {
            self::fail('missing_alg');
        }

        if (strtolower($alg) === 'none') {
            self::fail('alg_none');
        }

        if (!TokenType::ACCESS->matches($header['typ'] ?? null)) {
            self::fail('wrong_typ');
        }

        $kid = $header['kid'] ?? null;

        if (!JwtKey::isValidKid($kid)) {
            self::fail('invalid_kid');                          // nao vai para o log: formato livre
        }

        $key = $this->config->keys->find($kid);

        if ($key === null) {
            self::fail('unknown_kid', $kid);
        }

        if ($alg !== $key->algorithm->value) {
            self::fail('alg_mismatch', $kid);
        }

        return $key;
    }

    /** A funcao de verificacao e escolhida pela chave, com match sem default. */
    private static function verify(JwtKey $key, string $signingInput, string $signature): bool
    {
        return match ($key->algorithm) {
            Algorithm::HS256 => hash_equals(hash_hmac('sha256', $signingInput, $key->hmacSecret(), true), $signature),
            Algorithm::ED_DSA => self::verifyEd25519($key, $signingInput, $signature),
        };
    }

    private static function verifyEd25519(JwtKey $key, string $signingInput, string $signature): bool
    {
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $signingInput, $key->publicKey());
        } catch (SodiumException) {
            return false;
        }
    }

    /** @param array<string, mixed> $payload */
    private function claims(array $payload, string $kid): Claims
    {
        $jti = $payload['jti'] ?? null;

        if (!is_string($jti) || preg_match(Claims::JTI_PATTERN, $jti) !== 1) {
            self::fail('invalid_jti', $kid);
        }

        $fail = static fn (string $reason): never => self::fail($reason, $kid, $jti);

        $exp = self::timestamp($payload, 'exp') ?? $fail('invalid_exp');
        $iat = self::timestamp($payload, 'iat') ?? $fail('invalid_iat');
        $nbf = array_key_exists('nbf', $payload) ? (self::timestamp($payload, 'nbf') ?? $fail('invalid_nbf')) : null;

        $now = $this->clock->now();
        $leeway = $this->config->leeway;

        if ($exp <= $iat) {
            $fail('invalid_lifetime');
        }

        if ($iat > $now + $leeway) {
            $fail('iat_in_future');
        }

        if ($nbf !== null && $nbf > $now + $leeway) {
            $fail('not_yet_valid');
        }

        if ($now > $exp + $leeway) {
            throw new ExpiredTokenException('expired', $kid, $jti);
        }

        if (($payload['iss'] ?? null) !== $this->config->issuer) {
            $fail('wrong_issuer');
        }

        $audience = self::audience($payload['aud'] ?? null) ?? $fail('invalid_aud');

        if (!in_array($this->config->audience, $audience, true)) {
            $fail('wrong_audience');
        }

        $sub = $payload['sub'] ?? null;

        if (!is_string($sub) || $sub === '' || strlen($sub) > 128) {
            $fail('invalid_sub');
        }

        $version = $payload['ver'] ?? null;

        if (!is_int($version) || $version < 0) {
            $fail('invalid_ver');
        }

        $scopes = self::scopes($payload['scope'] ?? '') ?? $fail('invalid_scope');

        try {
            return new Claims($payload['iss'], $sub, $audience, $exp, $iat, $nbf, $jti, $version, $scopes);
        } catch (InvalidArgumentException) {
            $fail('invalid_claims');
        }
    }

    /** Inteiro nao negativo; string, float, bool ou ausente devolvem null. */
    private static function timestamp(array $payload, string $name): ?int
    {
        $value = $payload[$name] ?? null;

        return is_int($value) && $value >= 0 ? $value : null;
    }

    /** @return list<string>|null "aud" em texto ou lista de textos */
    private static function audience(mixed $aud): ?array
    {
        if (is_string($aud) && $aud !== '') {
            return [$aud];
        }

        if (!is_array($aud) || $aud === [] || !array_is_list($aud)) {
            return null;
        }

        foreach ($aud as $item) {
            if (!is_string($item) || $item === '') {
                return null;
            }
        }

        return $aud;
    }

    /** @return list<string>|null "scope" e texto separado por espaco simples */
    private static function scopes(mixed $scope): ?array
    {
        if (!is_string($scope)) {
            return null;
        }

        if ($scope === '') {
            return [];
        }

        $scopes = explode(' ', $scope);

        return in_array('', $scopes, true) ? null : $scopes;
    }

    /** @return array<string, mixed> segmento que precisa ser um objeto JSON */
    private static function object(string $segment, string $reason, ?string $kid = null): array
    {
        try {
            $decoded = json_decode(self::bytes($segment, $reason, $kid), false, self::JSON_MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::fail($reason, $kid);
        }

        if (!$decoded instanceof stdClass) {
            self::fail($reason, $kid);
        }

        // Objetos aninhados (ex.: num header "jwk") continuam stdClass: so o
        // primeiro nivel vira array, o suficiente para as checagens daqui.
        return get_object_vars($decoded);
    }

    private static function bytes(string $segment, string $reason, ?string $kid = null): string
    {
        try {
            return Base64Url::decode($segment);
        } catch (InvalidArgumentException) {
            self::fail($reason, $kid);
        }
    }

    private static function fail(string $reason, ?string $kid = null, ?string $jti = null): never
    {
        throw new InvalidTokenException($reason, $kid, $jti);
    }
}
