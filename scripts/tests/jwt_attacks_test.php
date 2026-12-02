<?php

declare(strict_types=1);

use App\Core\Clock;
use App\Core\Jwt\Algorithm;
use App\Core\Jwt\Base64Url;
use App\Core\Jwt\Claims;
use App\Core\Jwt\Exception\ExpiredTokenException;
use App\Core\Jwt\Exception\InvalidTokenException;
use App\Core\Jwt\JwtConfig;
use App\Core\Jwt\JwtDecoder;
use App\Core\Jwt\JwtEncoder;
use App\Core\Jwt\JwtKey;
use App\Core\Jwt\KeySet;

echo "\nJWT: encoder, decoder e ataques conhecidos (ADR 0001, A01-A15, A21)\n";

const JWT_TEST_NOW = 1_800_000_000;
const JWT_TEST_ISS = 'https://app.test';
const JWT_TEST_AUD = 'https://app.test/api';
const JWT_TEST_SUB = '0f8fad5b-d9cb-469f-a165-70867728950e';

/**
 * Chaves do cenario: hs1 (HS256, ativa), hs-old (HS256, so verifica por
 * rotacao), ed1 (EdDSA secreta) e ed-pub (EdDSA so publica).
 *
 * @return array{config: JwtConfig, clock: Clock, hs: string, hsOld: string, edSecret: string, edPublic: string, edPubOnlySecret: string}
 */
function jwtScenario(string $active = 'hs1', Algorithm $algorithm = Algorithm::HS256): array
{
    static $material = null;

    if ($material === null) {
        $ed = sodium_crypto_sign_keypair();
        $edPubOnly = sodium_crypto_sign_keypair();
        $material = [
            'hs' => random_bytes(32),
            'hsOld' => random_bytes(48),
            'edSecret' => sodium_crypto_sign_secretkey($ed),
            'edPublic' => sodium_crypto_sign_publickey($ed),
            'edPubOnlySecret' => sodium_crypto_sign_secretkey($edPubOnly),
            'edPubOnlyPublic' => sodium_crypto_sign_publickey($edPubOnly),
        ];
    }

    $keys = new KeySet([
        new JwtKey('hs1', Algorithm::HS256, $material['hs']),
        new JwtKey('hs-old', Algorithm::HS256, $material['hsOld']),
        new JwtKey('ed1', Algorithm::ED_DSA, $material['edSecret']),
        new JwtKey('ed-pub', Algorithm::ED_DSA, $material['edPubOnlyPublic']),
    ], $active);

    return $material + [
        'config' => new JwtConfig($algorithm, $keys, JWT_TEST_ISS, JWT_TEST_AUD),
        'clock' => Clock::fixed(JWT_TEST_NOW),
    ];
}

function jwtDecoder(?array $scenario = null): JwtDecoder
{
    $scenario ??= jwtScenario();

    return new JwtDecoder($scenario['config'], $scenario['clock']);
}

/** @return array<string, mixed> payload valido; sobrescreva/remova chaves por teste */
function jwtPayload(array $overrides = [], array $remove = []): array
{
    $payload = $overrides + [
        'iss' => JWT_TEST_ISS,
        'sub' => JWT_TEST_SUB,
        'aud' => JWT_TEST_AUD,
        'exp' => JWT_TEST_NOW + 600,
        'iat' => JWT_TEST_NOW,
        'jti' => str_repeat('ab', 16),
        'ver' => 0,
    ];

    return array_diff_key($payload, array_flip($remove));
}

/**
 * Monta um token a mao: header/payload em array (vira JSON) ou texto JSON cru;
 * $sign recebe o "header.payload" e devolve os bytes da assinatura.
 */
function jwtForge(array|string $header, array|string $payload, callable $sign): string
{
    $json = static fn (array|string $part): string => is_string($part) ? $part : json_encode($part, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    $input = Base64Url::encode($json($header)) . '.' . Base64Url::encode($json($payload));
    $signature = $sign($input);

    return $input . '.' . ($signature === '' ? '' : Base64Url::encode($signature));
}

function jwtHs(string $secret): callable
{
    return static fn (string $input): string => hash_hmac('sha256', $input, $secret, true);
}

function jwtEd(string $secretKey): callable
{
    return static fn (string $input): string => sodium_crypto_sign_detached($input, $secretKey);
}

function jwtHeader(array $overrides = [], array $remove = []): array
{
    return array_diff_key($overrides + ['alg' => 'HS256', 'typ' => 'at+jwt', 'kid' => 'hs1'], array_flip($remove));
}

/** Token HS256 valido com a chave hs1, com header/payload ajustaveis. */
function jwtValid(array $payload = [], array $header = []): string
{
    return jwtForge(jwtHeader($header), jwtPayload($payload), jwtHs(jwtScenario()['hs']));
}

function assertRejected(string $token, string $reason, string $class = InvalidTokenException::class, ?JwtDecoder $decoder = null): InvalidTokenException
{
    try {
        ($decoder ?? jwtDecoder())->decode($token);
    } catch (InvalidTokenException $error) {
        assertSame($class, $error::class, 'classe da excecao (' . $reason . ')');
        assertSame($reason, $error->reason());

        return $error;
    }

    throw new RuntimeException('token aceito, esperava rejeicao: ' . $reason);
}

// --- Caminho feliz ----------------------------------------------------------------

it('encode/decode HS256 devolve as mesmas claims', function (): void {
    $scenario = jwtScenario();
    $claims = Claims::issue($scenario['config'], JWT_TEST_NOW, JWT_TEST_SUB, 3, ['users:read']);
    $decoded = jwtDecoder($scenario)->decode((new JwtEncoder($scenario['config']))->encode($claims));

    assertSame(JWT_TEST_SUB, $decoded->subject);
    assertSame([JWT_TEST_AUD], $decoded->audience);
    assertSame(JWT_TEST_NOW + 600, $decoded->expiresAt);
    assertSame($claims->id, $decoded->id);
    assertSame(3, $decoded->tokenVersion);
    assertTrue($decoded->hasScope('users:read'));
    assertSame(1, preg_match('/^[a-f0-9]{32}$/', $decoded->id), 'jti de 128 bits em hex (A14)');
});

it('encode/decode EdDSA usa a chave ativa EdDSA', function (): void {
    $scenario = jwtScenario('ed1', Algorithm::ED_DSA);
    $token = (new JwtEncoder($scenario['config']))->encode(Claims::issue($scenario['config'], JWT_TEST_NOW, JWT_TEST_SUB, 0));
    $header = json_decode(Base64Url::decode(explode('.', $token)[0]), true);

    assertSame(['alg' => 'EdDSA', 'typ' => 'at+jwt', 'kid' => 'ed1'], $header);
    assertSame(JWT_TEST_SUB, jwtDecoder($scenario)->decode($token)->subject);
});

it('rotacao: token assinado por chave que so verifica continua valido', function (): void {
    $token = jwtForge(jwtHeader(['kid' => 'hs-old']), jwtPayload(), jwtHs(jwtScenario()['hsOld']));
    assertSame(JWT_TEST_SUB, jwtDecoder()->decode($token)->subject);

    $edToken = jwtForge(jwtHeader(['alg' => 'EdDSA', 'kid' => 'ed-pub']), jwtPayload(), jwtEd(jwtScenario()['edPubOnlySecret']));
    assertSame(JWT_TEST_SUB, jwtDecoder()->decode($edToken)->subject);
});

it('aud em lista e nbf no passado sao aceitos; typ application/at+jwt tambem', function (): void {
    $claims = jwtDecoder()->decode(jwtValid(['aud' => ['outra', JWT_TEST_AUD], 'nbf' => JWT_TEST_NOW - 10], ['typ' => 'application/at+jwt']));

    assertSame(['outra', JWT_TEST_AUD], $claims->audience);
    assertSame(JWT_TEST_NOW - 10, $claims->notBefore);
});

// --- A01 tamanho, A02 segmentos, A03 base64url, A04 JSON --------------------------

it('A01: token acima de 8 KB e rejeitado antes de qualquer parsing', function (): void {
    assertRejected(str_repeat('a', JwtDecoder::MAX_TOKEN_BYTES + 1), 'token_too_large');

    $big = jwtValid(['pad' => str_repeat('x', 9000)]);
    assertRejected($big, 'token_too_large');
});

it('A02: exige exatamente 3 segmentos, nenhum vazio', function (): void {
    [$h, $p, $s] = explode('.', jwtValid());

    foreach (["$h.$p", "$h.$p.$s.$s", "$h.$p.", ".$p.$s", "$h..$s", '..', '', $h] as $token) {
        assertRejected($token, 'malformed_segments');
    }
});

it('A03: segmento com padding, alfabeto padrao ou espaco e rejeitado', function (): void {
    [$h, $p, $s] = explode('.', jwtValid());

    assertRejected("$h=.$p.$s", 'malformed_header');
    assertRejected('eyJ+' . "$h.$p.$s", 'malformed_header');
    assertRejected("$h.$p.$s==", 'malformed_signature');
    assertRejected("$h.$p. $s", 'malformed_signature');
});

it('A04: header e payload precisam ser objetos JSON validos e rasos', function (): void {
    $hs = jwtHs(jwtScenario()['hs']);

    foreach (['[]', '"at+jwt"', 'null', '123', '{"alg":"HS256"', "{'alg':'HS256'}", '{}x'] as $header) {
        assertRejected(jwtForge($header, jwtPayload(), $hs), 'malformed_header');
    }

    foreach (['[]', '[1,2]', '"x"', 'null', '{"sub":'] as $payload) {
        assertRejected(jwtForge(jwtHeader(), $payload, $hs), 'malformed_payload');
    }

    $deep = jwtPayload(['x' => [[[[[[[[['fundo']]]]]]]]]]);
    assertRejected(jwtForge(jwtHeader(), $deep, $hs), 'malformed_payload');
});

// --- A05 headers proibidos, A06 typ ------------------------------------------------

it('A05: jku, x5u, jwk, x5c, crit, enc, zip e qualquer header extra sao rejeitados', function (): void {
    $scenario = jwtScenario();
    $extras = [
        'jku' => 'https://atacante.test/jwks.json',
        'x5u' => 'https://atacante.test/cert.pem',
        'jwk' => ['kty' => 'oct', 'k' => Base64Url::encode('segredo-do-atacante-com-32-bytes!')],
        'x5c' => ['MIIB...'],
        'crit' => ['exp'],
        'enc' => 'A256GCM',
        'zip' => 'DEF',
        'cty' => 'JWT',
        'b64' => false,
    ];

    foreach ($extras as $name => $value) {
        // Assinatura valida com a chave real: so o header extra ja basta para recusar.
        $token = jwtForge(jwtHeader([$name => $value]), jwtPayload(), jwtHs($scenario['hs']));
        assertRejected($token, 'forbidden_header');
    }
});

it('A05: jwk embutido com o segredo do atacante nunca e usado', function (): void {
    $attacker = random_bytes(32);
    $token = jwtForge(jwtHeader(['jwk' => ['kty' => 'oct', 'k' => Base64Url::encode($attacker)]]), jwtPayload(), jwtHs($attacker));

    assertRejected($token, 'forbidden_header');
});

it('A06: typ ausente ou diferente de at+jwt e rejeitado', function (): void {
    assertRejected(jwtValid([], ['typ' => 'JWT']), 'wrong_typ');
    assertRejected(jwtValid([], ['typ' => 'refresh+jwt']), 'wrong_typ');
    assertRejected(jwtValid([], ['typ' => 1]), 'wrong_typ');
    assertRejected(jwtForge(jwtHeader([], ['typ']), jwtPayload(), jwtHs(jwtScenario()['hs'])), 'wrong_typ');
});

// --- A07 kid, A08 none, A09 confusao de algoritmo, A10 assinatura -----------------

it('A07: kid fora do formato, ausente ou desconhecido e rejeitado sem tocar no KeySet', function (): void {
    $hs = jwtHs(jwtScenario()['hs']);

    foreach (['../../etc/passwd', "hs1' OR '1'='1", 'hs1; rm -rf /', 'https://x.test/k', "hs1\0", '', str_repeat('a', 65)] as $kid) {
        $error = assertRejected(jwtForge(jwtHeader(['kid' => $kid]), jwtPayload(), $hs), 'invalid_kid');
        assertSame(null, $error->kid(), 'kid invalido nao vai para o log');
    }

    assertRejected(jwtForge(jwtHeader(['kid' => 1]), jwtPayload(), $hs), 'invalid_kid');
    assertRejected(jwtForge(jwtHeader(['kid' => ['hs1']]), jwtPayload(), $hs), 'invalid_kid');
    assertRejected(jwtForge(jwtHeader([], ['kid']), jwtPayload(), $hs), 'invalid_kid');

    $error = assertRejected(jwtForge(jwtHeader(['kid' => 'nao-existe']), jwtPayload(), $hs), 'unknown_kid');
    assertSame('nao-existe', $error->kid());
});

it('A08: alg none e rejeitado em qualquer grafia, com ou sem assinatura', function (): void {
    foreach (['none', 'None', 'NONE', 'nOnE'] as $alg) {
        $unsigned = jwtForge(jwtHeader(['alg' => $alg]), jwtPayload(), static fn (): string => '');
        assertRejected($unsigned . 'AA', 'alg_none');
        assertRejected(jwtForge(jwtHeader(['alg' => $alg]), jwtPayload(), jwtHs(jwtScenario()['hs'])), 'alg_none');
    }

    assertRejected(jwtForge(jwtHeader(['alg' => 'none']), jwtPayload(), static fn (): string => ''), 'malformed_segments');
    assertRejected(jwtForge(jwtHeader([], ['alg']), jwtPayload(), jwtHs(jwtScenario()['hs'])), 'missing_alg');
});

it('A09: HS256 assinado com a chave PUBLICA EdDSA como segredo e rejeitado', function (): void {
    $scenario = jwtScenario();
    // Ataque classico: o atacante conhece a chave publica e a usa como segredo HMAC.
    $token = jwtForge(jwtHeader(['alg' => 'HS256', 'kid' => 'ed1']), jwtPayload(), jwtHs($scenario['edPublic']));

    assertRejected($token, 'alg_mismatch');
});

it('A09: alg do header diferente do algoritmo da chave e rejeitado nos dois sentidos', function (): void {
    $scenario = jwtScenario();

    assertRejected(jwtForge(jwtHeader(['alg' => 'EdDSA', 'kid' => 'hs1']), jwtPayload(), jwtEd($scenario['edSecret'])), 'alg_mismatch');
    assertRejected(jwtForge(jwtHeader(['alg' => 'RS256']), jwtPayload(), jwtHs($scenario['hs'])), 'alg_mismatch');
    assertRejected(jwtForge(jwtHeader(['alg' => 'hs256']), jwtPayload(), jwtHs($scenario['hs'])), 'alg_mismatch');
});

it('A10: assinatura adulterada, de outra chave ou de outro conteudo e rejeitada', function (): void {
    $scenario = jwtScenario();
    [$h, $p, $s] = explode('.', jwtValid());

    $flipped = Base64Url::decode($s);
    $flipped[0] = chr(ord($flipped[0]) ^ 1);
    assertRejected("$h.$p." . Base64Url::encode($flipped), 'bad_signature');

    $forgedPayload = Base64Url::encode(json_encode(jwtPayload(['sub' => 'admin'])));
    assertRejected("$h.$forgedPayload.$s", 'bad_signature');

    assertRejected(jwtForge(jwtHeader(), jwtPayload(), jwtHs(random_bytes(32))), 'bad_signature');
    assertRejected("$h.$p." . Base64Url::encode(substr(Base64Url::decode($s), 0, 16)), 'bad_signature');

    $ed = jwtForge(jwtHeader(['alg' => 'EdDSA', 'kid' => 'ed1']), jwtPayload(), jwtEd(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
    assertRejected($ed, 'bad_signature');
    [$eh, $ep] = explode('.', $ed);
    assertRejected("$eh.$ep." . Base64Url::encode(random_bytes(63)), 'bad_signature');
});

it('A10: a assinatura cobre os bytes recebidos (JSON equivalente re-codificado nao passa)', function (): void {
    $scenario = jwtScenario();
    $token = jwtForge(jwtHeader(), jwtPayload(), jwtHs($scenario['hs']));
    [$h, $p, $s] = explode('.', $token);

    $sameJsonWithSpaces = Base64Url::encode(json_encode(jwtPayload(), JSON_PRETTY_PRINT));
    assertRejected("$h.$sameJsonWithSpaces.$s", 'bad_signature');
});

it('A10: HMAC comparado com hash_equals, nunca === ou strcmp', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Core/Jwt/JwtDecoder.php');

    assertContains("hash_equals(hash_hmac('sha256'", $source);
    assertSame(0, preg_match('/strcmp|===\s*\$signature|\$signature\s*===/', $source));
});

it('A11: nao existe caminho publico para ler claims sem verificar', function (): void {
    $methods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(JwtDecoder::class))->getMethods(ReflectionMethod::IS_PUBLIC)
    );
    sort($methods);

    assertSame(['__construct', 'decode'], $methods);
});

it('A11: payload invalido so e avaliado depois da assinatura', function (): void {
    // Payload lixo com assinatura errada: o motivo e a assinatura, nao o payload.
    $token = jwtForge(jwtHeader(), '{"sub":', jwtHs(random_bytes(32)));
    assertRejected($token, 'bad_signature');
});

// --- A12 tempo, A13 iss/aud, A14 sub/jti ------------------------------------------

it('A12: exp e iat obrigatorios e inteiros nao negativos', function (): void {
    foreach (['exp', 'iat'] as $claim) {
        assertRejected(jwtForge(jwtHeader(), jwtPayload([], [$claim]), jwtHs(jwtScenario()['hs'])), 'invalid_' . $claim);

        foreach ([(string) (JWT_TEST_NOW + 600), (float) (JWT_TEST_NOW + 600), -1, true, null, [JWT_TEST_NOW]] as $value) {
            assertRejected(jwtValid([$claim => $value]), 'invalid_' . $claim, InvalidTokenException::class);
        }
    }

    assertRejected(jwtValid(['exp' => 1e20]), 'invalid_exp');
    assertRejected(jwtValid(['nbf' => 'agora']), 'invalid_nbf');
});

it('A12: expirado alem do leeway lanca ExpiredTokenException; dentro do leeway passa', function (): void {
    $scenario = jwtScenario();
    $token = jwtValid();

    $scenario['clock']->advance(600 + 30);
    assertSame(JWT_TEST_SUB, jwtDecoder($scenario)->decode($token)->subject, 'no limite do leeway');

    $scenario['clock']->advance(1);
    $error = assertRejected($token, 'expired', ExpiredTokenException::class, jwtDecoder($scenario));
    assertSame('info', $error->logLevel());
    assertSame(str_repeat('ab', 16), $error->jti(), 'jti vai para o log');
});

it('A12: iat no futuro e nbf ainda nao alcancado respeitam o leeway', function (): void {
    assertRejected(jwtValid(['iat' => JWT_TEST_NOW + 31, 'exp' => JWT_TEST_NOW + 900]), 'iat_in_future');
    jwtDecoder()->decode(jwtValid(['iat' => JWT_TEST_NOW + 30]));

    assertRejected(jwtValid(['nbf' => JWT_TEST_NOW + 31]), 'not_yet_valid');
    jwtDecoder()->decode(jwtValid(['nbf' => JWT_TEST_NOW + 30]));

    assertRejected(jwtValid(['exp' => JWT_TEST_NOW]), 'invalid_lifetime');
});

it('A13: iss e aud obrigatorios e iguais a config; aud aceita texto ou lista', function (): void {
    assertRejected(jwtValid(['iss' => 'https://atacante.test']), 'wrong_issuer');
    assertRejected(jwtForge(jwtHeader(), jwtPayload([], ['iss']), jwtHs(jwtScenario()['hs'])), 'wrong_issuer');
    assertRejected(jwtValid(['iss' => [JWT_TEST_ISS]]), 'wrong_issuer');

    assertRejected(jwtValid(['aud' => 'https://outra.test/api']), 'wrong_audience');
    assertRejected(jwtValid(['aud' => ['a', 'b']]), 'wrong_audience');
    assertRejected(jwtForge(jwtHeader(), jwtPayload([], ['aud']), jwtHs(jwtScenario()['hs'])), 'invalid_aud');

    foreach ([[], [JWT_TEST_AUD, 1], ['x' => JWT_TEST_AUD], '', 7] as $aud) {
        assertRejected(jwtValid(['aud' => $aud]), 'invalid_aud');
    }
});

it('A14: sub, jti e ver obrigatorios e no formato', function (): void {
    $hs = jwtHs(jwtScenario()['hs']);

    assertRejected(jwtForge(jwtHeader(), jwtPayload([], ['sub']), $hs), 'invalid_sub');
    assertRejected(jwtValid(['sub' => '']), 'invalid_sub');
    assertRejected(jwtValid(['sub' => 42]), 'invalid_sub');

    assertRejected(jwtForge(jwtHeader(), jwtPayload([], ['jti']), $hs), 'invalid_jti');
    foreach (['abc', str_repeat('AB', 16), str_repeat('g', 32), 12345] as $jti) {
        assertRejected(jwtValid(['jti' => $jti]), 'invalid_jti');
    }

    assertRejected(jwtForge(jwtHeader(), jwtPayload([], ['ver']), $hs), 'invalid_ver');
    assertRejected(jwtValid(['ver' => '1']), 'invalid_ver');
    assertRejected(jwtValid(['scope' => 'a  b']), 'invalid_scope');
    assertRejected(jwtValid(['scope' => ['a']]), 'invalid_scope');
});

// --- A15 payload minimo, A21 nada sensivel na excecao -----------------------------

it('A15: o encoder so coloca as claims do ADR no payload', function (): void {
    $scenario = jwtScenario();
    $token = (new JwtEncoder($scenario['config']))->encode(Claims::issue($scenario['config'], JWT_TEST_NOW, JWT_TEST_SUB, 1));
    $payload = json_decode(Base64Url::decode(explode('.', $token)[1]), true);

    assertSame([], array_diff(array_keys($payload), ['iss', 'sub', 'aud', 'exp', 'iat', 'nbf', 'jti', 'ver', 'scope']));
    assertSame(JWT_TEST_SUB, $payload['sub'], 'sub e o uuid, nunca id interno ou e-mail');
});

it('A21: a excecao nunca carrega o token, a assinatura nem a chave', function (): void {
    $scenario = jwtScenario();
    $token = jwtForge(jwtHeader(), jwtPayload(), jwtHs(random_bytes(32)));
    [, , $signature] = explode('.', $token);
    $error = assertRejected($token, 'bad_signature');
    $dump = $error->getMessage() . json_encode($error->logContext());

    assertFalse(str_contains($dump, $token));
    assertFalse(str_contains($dump, $signature));
    assertFalse(str_contains($dump, Base64Url::encode($scenario['hs'])));
    assertSame(['reason' => 'bad_signature', 'kid' => 'hs1'], $error->logContext());
});

it('A21: o token nao aparece no stack trace (#[SensitiveParameter])', function (): void {
    $token = jwtValid(['iss' => 'x']);

    try {
        jwtDecoder()->decode($token);
    } catch (InvalidTokenException $error) {
        assertFalse(str_contains(print_r($error->getTrace(), true), $token));
    }
});
