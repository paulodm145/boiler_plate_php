<?php

declare(strict_types=1);

use App\Core\Clock;
use App\Core\Jwt\Algorithm;
use App\Core\Jwt\Base64Url;
use App\Core\Jwt\Claims;
use App\Core\Jwt\Exception\JwtConfigurationException;
use App\Core\Jwt\JwtConfig;
use App\Core\Jwt\JwtDecoder;
use App\Core\Jwt\JwtEncoder;
use App\Core\Jwt\KeyGenerator;
use App\Core\Jwt\KeySet;

echo "\nJWT: gerador de chaves e scripts de console (ADR 0001)\n";

/** Config a partir de JWT_KEYS + kid ativo, como o servidor faria. */
function generatedConfig(string $keys, string $activeKid, Algorithm $algorithm): JwtConfig
{
    return new JwtConfig($algorithm, KeySet::parse($keys, $activeKid), 'https://app.test', 'https://app.test/api');
}

it('HS256: 32 bytes aleatorios, entrada aceita por KeySet::parse e chaves sempre diferentes', function (): void {
    $key = KeyGenerator::generate(Algorithm::HS256, 'k1');
    [$kid, $alg, $material] = explode(':', $key['entry']);

    assertSame(['k1', 'HS256'], [$kid, $alg]);
    assertSame(32, strlen(Base64Url::decode($material)));
    assertSame(null, $key['public_entry']);
    assertSame('k1', KeySet::parse($key['entry'], 'k1')->active()->kid);
    assertTrue(KeyGenerator::generate(Algorithm::HS256, 'k1')['entry'] !== $key['entry']);
});

it('EdDSA: secreta assina, publica so verifica, e um token passa de uma para a outra', function (): void {
    $key = KeyGenerator::generate(Algorithm::ED_DSA, 'ed1');

    assertSame(64, strlen(Base64Url::decode(explode(':', $key['entry'])[2])));
    assertSame(32, strlen(Base64Url::decode(explode(':', $key['public_entry'])[2])));

    $signer = generatedConfig($key['entry'], 'ed1', Algorithm::ED_DSA);
    $token = (new JwtEncoder($signer))->encode(Claims::issue($signer, time(), 'uuid-1', 0));

    // Servico que so verifica: a entrada publica fica como chave nao ativa ao lado de uma HS256 qualquer.
    $hs = KeyGenerator::generate(Algorithm::HS256, 'hs-local');
    $verifier = generatedConfig($hs['entry'] . ',' . $key['public_entry'], 'hs-local', Algorithm::HS256);

    assertSame('uuid-1', (new JwtDecoder($verifier, Clock::system()))->decode($token)->subject);
    assertThrows(fn () => KeySet::parse($key['public_entry'], 'ed1'), 'a publica nao pode ser a chave ativa');
});

it('kid padrao e valido e unico; kid invalido e recusado', function (): void {
    $kid = KeyGenerator::generate(Algorithm::HS256)['kid'];

    assertSame(1, preg_match('/^\d{8}-[a-f0-9]{6}$/', $kid));
    assertTrue(KeyGenerator::defaultKid() !== KeyGenerator::defaultKid());

    foreach (['', '../x', 'a:b', 'a,b', str_repeat('a', 65)] as $bad) {
        try {
            KeyGenerator::generate(Algorithm::HS256, $bad);
            throw new RuntimeException('esperava recusa: ' . $bad);
        } catch (JwtConfigurationException) {
        }
    }
});

it('script jwt_generate_key.php imprime linhas de .env que a config aceita', function (): void {
    $script = escapeshellarg(dirname(__DIR__) . '/jwt_generate_key.php');

    foreach (['HS256' => '', 'EdDSA' => ' EdDSA'] as $expected => $argument) {
        $output = (string) shell_exec(PHP_BINARY . ' ' . $script . $argument . ' --kid=teste-1 2>&1');
        preg_match_all('/^(JWT_[A-Z_]+)=(.*)$/m', $output, $lines, PREG_SET_ORDER);
        $env = array_column($lines, 2, 1);

        assertSame(['JWT_ALGORITHM', 'JWT_ACTIVE_KID', 'JWT_KEYS'], array_keys($env), $expected);
        assertSame([$expected, 'teste-1'], [$env['JWT_ALGORITHM'], $env['JWT_ACTIVE_KID']]);

        $config = JwtConfig::fromArray([
            'algorithm' => $env['JWT_ALGORITHM'],
            'active_kid' => $env['JWT_ACTIVE_KID'],
            'keys' => $env['JWT_KEYS'],
            'issuer' => 'https://app.test',
            'audience' => 'https://app.test/api',
        ]);
        assertSame('teste-1', $config->keys->active()->kid);
    }
});

it('script jwt_generate_key.php recusa algoritmo desconhecido e kid invalido com codigo 1', function (): void {
    $script = escapeshellarg(dirname(__DIR__) . '/jwt_generate_key.php');

    foreach ([' none', ' RS256', ' --kid=../etc'] as $arguments) {
        exec(PHP_BINARY . ' ' . $script . $arguments . ' 2>&1', $output, $code);
        assertSame(1, $code, $arguments);
    }
});

it('scripts de console nao rodam fora do CLI (404 se alguem chegar pela web)', function (): void {
    foreach (['jwt_generate_key.php', 'jwt_prune_tokens.php'] as $file) {
        assertContains("if (PHP_SAPI !== 'cli') {", (string) file_get_contents(dirname(__DIR__) . '/' . $file), $file);
    }
});

it('.env.example traz as variaveis do JWT sem nenhum segredo de exemplo (A16)', function (): void {
    $example = (string) file_get_contents(dirname(__DIR__, 2) . '/.env.example');

    foreach (['JWT_ALGORITHM', 'JWT_ACTIVE_KID', 'JWT_KEYS', 'JWT_ISSUER', 'JWT_AUDIENCE', 'JWT_ACCESS_TTL', 'JWT_REFRESH_TTL', 'JWT_LEEWAY'] as $name) {
        assertSame(1, preg_match('/^' . $name . '=/m', $example), $name);
    }

    assertSame(1, preg_match('/^JWT_KEYS=$/m', $example), 'JWT_KEYS vazio');
    assertSame(1, preg_match('/^JWT_ACTIVE_KID=$/m', $example), 'JWT_ACTIVE_KID vazio');
});

it('config/jwt.php: JWT_ISSUER e JWT_AUDIENCE vazios caem para APP_URL e APP_URL/api', function (): void {
    $names = ['APP_URL', 'JWT_ISSUER', 'JWT_AUDIENCE', 'JWT_ALGORITHM'];
    $previous = array_map(static fn (string $name) => $_ENV[$name] ?? null, array_combine($names, $names));

    try {
        $_ENV['APP_URL'] = 'https://app.test/';
        $_ENV['JWT_ISSUER'] = '';
        $_ENV['JWT_AUDIENCE'] = '';
        $_ENV['JWT_ALGORITHM'] = '';
        $config = require dirname(__DIR__, 2) . '/config/jwt.php';

        assertSame(['https://app.test', 'https://app.test/api', 'HS256'], [$config['issuer'], $config['audience'], $config['algorithm']]);

        $_ENV['JWT_ISSUER'] = 'https://emissor.test';
        $_ENV['JWT_AUDIENCE'] = 'minha-api';
        $config = require dirname(__DIR__, 2) . '/config/jwt.php';
        assertSame(['https://emissor.test', 'minha-api'], [$config['issuer'], $config['audience']]);
    } finally {
        foreach ($previous as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
    }
});
