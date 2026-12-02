<?php

declare(strict_types=1);

use App\Core\AuthenticationException;
use App\Core\Clock;
use App\Core\Jwt\Algorithm;
use App\Core\Jwt\Base64Url;
use App\Core\Jwt\Exception\ExpiredTokenException;
use App\Core\Jwt\Exception\InvalidTokenException;
use App\Core\Jwt\Exception\JwtConfigurationException;
use App\Core\Jwt\JwtConfig;
use App\Core\Jwt\JwtKey;
use App\Core\Jwt\KeySet;
use App\Core\Jwt\TokenType;

echo "\nJWT: Base64Url, chaves, config e relogio (ADR 0001)\n";

/** Espera exatamente esta classe de excecao (assertThrows aceita qualquer uma). */
function assertThrowsClass(string $class, callable $body, string $message = ''): void
{
    try {
        $body();
    } catch (Throwable $error) {
        assertSame($class, $error::class, $message);

        return;
    }

    throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'esperava ' . $class . ', nada foi lancado');
}

function jwtHsEntry(string $kid, int $bytes = 32): string
{
    return $kid . ':HS256:' . Base64Url::encode(random_bytes($bytes));
}

function jwtEdEntry(string $kid, bool $publicOnly = false): string
{
    $pair = sodium_crypto_sign_keypair();
    $material = $publicOnly ? sodium_crypto_sign_publickey($pair) : sodium_crypto_sign_secretkey($pair);

    return $kid . ':EdDSA:' . Base64Url::encode($material);
}

// --- Base64Url --------------------------------------------------------------

it('Base64Url faz ida e volta sem padding e com alfabeto url', function (): void {
    foreach (['', 'a', 'ab', 'abc', "\xfb\xff\xfe", random_bytes(33)] as $bytes) {
        $encoded = Base64Url::encode($bytes);
        assertSame(0, preg_match('/[=+\/]/', $encoded), 'sem =, + ou /');

        if ($bytes !== '') {
            assertSame($bytes, Base64Url::decode($encoded));
        }
    }

    assertSame('-_-_', Base64Url::encode("\xfb\xff\xbf"));
});

it('Base64Url rejeita vazio, padding, alfabeto padrao, espaco e quebra de linha (A03)', function (): void {
    foreach (['', 'YQ==', 'YWI=', 'a+b/', 'YW Jj', "YWJj\n", 'YWJj.', "YW\0Jj", 'YWJj%3D'] as $bad) {
        assertThrowsClass(InvalidArgumentException::class, fn () => Base64Url::decode($bad), var_export($bad, true));
    }
});

it('Base64Url rejeita comprimento impossivel e forma nao canonica (A03)', function (): void {
    assertThrowsClass(InvalidArgumentException::class, fn () => Base64Url::decode('YWJjZ'), 'len % 4 == 1');
    // "YQ" e o canonico de "a"; "YR" decodifica para o mesmo byte com bits sobrando.
    assertSame('a', Base64Url::decode('YQ'));
    assertThrowsClass(InvalidArgumentException::class, fn () => Base64Url::decode('YR'), 'bits de sobra');
});

it('Base64Url nao repete o valor recebido na mensagem de erro', function (): void {
    try {
        Base64Url::decode('segredo==');
    } catch (InvalidArgumentException $error) {
        assertFalse(str_contains($error->getMessage(), 'segredo'));
    }
});

// --- Algorithm / TokenType ----------------------------------------------------

it('Algorithm so conhece HS256 e EdDSA, com grafia exata', function (): void {
    assertSame(Algorithm::HS256, Algorithm::tryFrom('HS256'));
    assertSame(Algorithm::ED_DSA, Algorithm::tryFrom('EdDSA'));

    foreach (['none', 'None', 'NONE', 'hs256', 'RS256', 'ES256', 'HS512', ''] as $alg) {
        assertSame(null, Algorithm::tryFrom($alg), $alg);
    }
});

it('TokenType::ACCESS aceita at+jwt e application/at+jwt, mais nada', function (): void {
    assertTrue(TokenType::ACCESS->matches('at+jwt'));
    assertTrue(TokenType::ACCESS->matches('AT+JWT'));
    assertTrue(TokenType::ACCESS->matches('application/at+jwt'));

    foreach (['JWT', 'jwt', 'at+jwt ', 'refresh+jwt', '', null, 1, ['at+jwt']] as $typ) {
        assertFalse(TokenType::ACCESS->matches($typ), var_export($typ, true));
    }
});

// --- JwtKey ------------------------------------------------------------------

it('JwtKey HS256 exige 32 bytes reais (A16)', function (): void {
    assertThrowsClass(JwtConfigurationException::class, fn () => new JwtKey('k1', Algorithm::HS256, str_repeat('x', 31)));
    assertThrowsClass(JwtConfigurationException::class, fn () => new JwtKey('k1', Algorithm::HS256, ''));

    $key = new JwtKey('k1', Algorithm::HS256, str_repeat('x', 32));
    assertTrue($key->canSign());
    assertSame(32, strlen($key->hmacSecret()));
});

it('JwtKey EdDSA aceita secreta (assina) ou publica (so verifica) e rejeita o resto', function (): void {
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $public = sodium_crypto_sign_publickey($pair);

    $signer = new JwtKey('ed', Algorithm::ED_DSA, $secret);
    assertTrue($signer->canSign());
    assertSame($public, $signer->publicKey());

    $verifier = new JwtKey('ed', Algorithm::ED_DSA, $public);
    assertFalse($verifier->canSign());
    assertSame($public, $verifier->publicKey());
    assertThrows(fn () => $verifier->signingKey());

    assertThrowsClass(JwtConfigurationException::class, fn () => new JwtKey('ed', Algorithm::ED_DSA, random_bytes(48)));
});

it('JwtKey EdDSA rejeita chave secreta corrompida (publica nao bate com a semente)', function (): void {
    $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    $corrupted = substr($secret, 0, 32) . random_bytes(32);

    assertThrowsClass(JwtConfigurationException::class, fn () => new JwtKey('ed', Algorithm::ED_DSA, $corrupted));
});

it('JwtKey nao entrega material de um algoritmo para o outro', function (): void {
    $hs = new JwtKey('hs', Algorithm::HS256, random_bytes(32));
    $ed = new JwtKey('ed', Algorithm::ED_DSA, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));

    assertThrows(fn () => $hs->publicKey(), 'HS256 nao tem chave publica');
    assertThrows(fn () => $hs->signingKey(), 'HS256 nao assina EdDSA');
    assertThrows(fn () => $ed->hmacSecret(), 'chave EdDSA nunca vira segredo HMAC (A09)');
});

it('JwtKey valida o kid e esconde o material em dump e serialize (A07)', function (): void {
    foreach (['', '../etc/passwd', "k1' OR 1=1", 'k 1', 'k/1', str_repeat('a', 65), "k1\n", 'kíd'] as $kid) {
        assertThrowsClass(JwtConfigurationException::class, fn () => new JwtKey($kid, Algorithm::HS256, random_bytes(32)), var_export($kid, true));
    }

    $secret = str_repeat('S', 32);
    $key = new JwtKey('k1', Algorithm::HS256, $secret);

    assertFalse(str_contains(print_r($key, true), $secret), 'print_r');
    ob_start();
    var_dump($key);
    assertFalse(str_contains((string) ob_get_clean(), $secret), 'var_dump');
    assertThrows(fn () => serialize($key), 'serialize');
});

// --- KeySet ------------------------------------------------------------------

it('KeySet::parse le varias chaves e usa a ativa para assinar', function (): void {
    $set = KeySet::parse(jwtHsEntry('2026-12') . ', ' . jwtHsEntry('2026-06') . ',' . jwtEdEntry('ed-old', true), '2026-12');

    assertSame('2026-12', $set->active()->kid);
    assertSame('2026-06', $set->find('2026-06')?->kid);
    assertSame(Algorithm::ED_DSA, $set->find('ed-old')?->algorithm);
    assertSame(null, $set->find('desconhecido'));
});

it('KeySet::find nao busca kid fora do formato (A07)', function (): void {
    $set = KeySet::parse(jwtHsEntry('k1'), 'k1');

    foreach (['../k1', 'k1/../k1', "k1\0", 'k1 ', '', null, 1, ['k1'], str_repeat('k', 65)] as $kid) {
        assertSame(null, $set->find($kid), var_export($kid, true));
    }
});

it('KeySet::parse falha alto com config ruim, sem expor a chave', function (): void {
    $weak = 'k1:HS256:' . Base64Url::encode('curta-demais');
    $cases = [
        '' => 'vazio',
        'k1:HS256' => 'formato',
        'k1:HS256:abc:def' => 'formato',
        'k1:none:' . Base64Url::encode(random_bytes(32)) => 'alg none',
        'k1:RS256:' . Base64Url::encode(random_bytes(32)) => 'alg nao suportado',
        'k1:HS256:nao=base64' => 'base64',
        $weak => 'chave fraca (A16)',
        jwtHsEntry('k1') . ',' . jwtHsEntry('k1') => 'kid repetido',
    ];

    foreach ($cases as $keys => $label) {
        try {
            KeySet::parse($keys, 'k1');
            throw new RuntimeException('esperava JwtConfigurationException: ' . $label);
        } catch (JwtConfigurationException $error) {
            assertFalse(str_contains($error->getMessage(), 'curta-demais'), $label);
            assertFalse(str_contains($error->getMessage(), Base64Url::encode('curta-demais')), $label);
        }
    }
});

it('KeySet exige kid ativo existente e capaz de assinar', function (): void {
    assertThrowsClass(JwtConfigurationException::class, fn () => KeySet::parse(jwtHsEntry('k1'), 'k2'));
    assertThrowsClass(JwtConfigurationException::class, fn () => KeySet::parse(jwtEdEntry('ed', true), 'ed'));
    assertSame('ed', KeySet::parse(jwtEdEntry('ed'), 'ed')->active()->kid);
});

// --- JwtConfig ---------------------------------------------------------------

function jwtConfigArray(array $overrides = []): array
{
    return $overrides + [
        'algorithm' => 'HS256',
        'active_kid' => 'k1',
        'keys' => jwtHsEntry('k1'),
        'issuer' => 'https://app.test',
        'audience' => 'https://app.test/api',
        'access_ttl' => '',
        'refresh_ttl' => '',
        'leeway' => '',
    ];
}

it('JwtConfig usa os padroes do ADR (600 s, 14 dias, 30 s)', function (): void {
    $config = JwtConfig::fromArray(jwtConfigArray());

    assertSame(600, $config->accessTtl);
    assertSame(1209600, $config->refreshTtl);
    assertSame(30, $config->leeway);
    assertSame('https://app.test', $config->issuer);

    $custom = JwtConfig::fromArray(jwtConfigArray(['access_ttl' => '300', 'refresh_ttl' => '86400', 'leeway' => '0']));
    assertSame([300, 86400, 0], [$custom->accessTtl, $custom->refreshTtl, $custom->leeway]);
});

it('JwtConfig recusa algoritmo, iss/aud, TTL e leeway invalidos', function (): void {
    $cases = [
        ['algorithm' => 'none'],
        ['algorithm' => 'EdDSA'],             // a chave ativa e HS256
        ['issuer' => ''],
        ['audience' => '  '],
        ['access_ttl' => '-1'],
        ['access_ttl' => '10.5'],
        ['access_ttl' => '0'],
        ['refresh_ttl' => '60', 'access_ttl' => '600'],
        ['leeway' => '301'],
        ['leeway' => 'abc'],
        ['keys' => ''],
    ];

    foreach ($cases as $override) {
        assertThrowsClass(JwtConfigurationException::class, fn () => JwtConfig::fromArray(jwtConfigArray($override)), json_encode($override));
    }
});

it('config/jwt.php devolve as chaves que JwtConfig espera', function (): void {
    $config = require dirname(__DIR__, 2) . '/config/jwt.php';

    assertSame(['algorithm', 'active_kid', 'keys', 'issuer', 'audience', 'access_ttl', 'refresh_ttl', 'leeway'], array_keys($config));
});

// --- Excecoes e Clock --------------------------------------------------------

it('excecoes de token sao de autenticacao; a de config nao', function (): void {
    assertTrue(new InvalidTokenException('x') instanceof AuthenticationException);
    assertTrue(new ExpiredTokenException('x') instanceof InvalidTokenException);
    assertFalse(new JwtConfigurationException('x') instanceof AuthenticationException);

    assertSame('warning', (new InvalidTokenException('bad_signature'))->logLevel());
    assertSame('info', (new ExpiredTokenException('expired'))->logLevel());
    assertSame(['reason' => 'expired', 'kid' => 'k1'], (new ExpiredTokenException('expired', 'k1'))->logContext());
});

it('Clock fixo avanca sem sleep; o do sistema nao avanca', function (): void {
    $clock = Clock::fixed(1_800_000_000);
    assertSame(1_800_000_000, $clock->now());
    $clock->advance(601);
    assertSame(1_800_000_601, $clock->now());

    $system = Clock::system();
    assertTrue(abs($system->now() - time()) <= 1);
    assertThrows(fn () => $system->advance(1));
});
