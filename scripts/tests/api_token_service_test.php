<?php

declare(strict_types=1);

use App\Core\Clock;
use App\Core\Jwt\Algorithm;
use App\Core\Jwt\Claims;
use App\Core\Jwt\JwtConfig;
use App\Core\Jwt\JwtDecoder;
use App\Core\Jwt\JwtKey;
use App\Core\Jwt\KeySet;
use App\Core\Logger;
use App\Database\Database;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\UserRepository;
use App\Services\Auth\ApiTokenService;
use App\Services\Auth\TokenPair;

echo "\nJWT: ApiTokenService — emissao, rotacao, reuso, logout e troca de senha (ADR 0001)\n";

/**
 * Cenario: banco com as migrations reais, usuaria Ana (senha "segredo123"),
 * relogio fixo e log num diretorio temporario.
 *
 * @return array{service: ApiTokenService, db: Database, clock: Clock, config: JwtConfig, users: UserRepository, log: string}
 */
function tokenScenario(): array
{
    $db = jwtRepoDatabase();
    $users = new UserRepository($db);
    $users->create(['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'segredo123']);

    $logDir = tempDir();
    Logger::reset();
    Logger::configure($logDir, 'testing', 'debug');

    $config = new JwtConfig(
        Algorithm::HS256,
        new KeySet([new JwtKey('k1', Algorithm::HS256, random_bytes(32))], 'k1'),
        'https://app.test',
        'https://app.test/api',
    );
    $clock = Clock::fixed(JWT_REPO_NOW);

    return [
        'service' => new ApiTokenService($config, $db, $clock),
        'db' => $db,
        'clock' => $clock,
        'config' => $config,
        'users' => $users,
        'log' => $logDir . '/app-' . gmdate('Y-m-d') . '.log',
    ];
}

function tokenLogin(array $s, string $password = 'segredo123'): TokenPair
{
    $result = $s['service']->issue('ana@exemplo.com', $password, 'Teste/1.0', '203.0.113.7');
    assertTrue($result->isOk(), 'login deveria passar');

    return $result->data();
}

function tokenClaims(array $s, TokenPair $pair): Claims
{
    return (new JwtDecoder($s['config'], $s['clock']))->decode($pair->accessToken);
}

function tokenLog(array $s): string
{
    return is_file($s['log']) ? (string) file_get_contents($s['log']) : '';
}

function tokenRow(array $s, string $refreshToken): ?array
{
    return (new RefreshTokenRepository($s['db']))->findByHash(hash('sha256', $refreshToken));
}

function tokenRefreshCount(array $s): int
{
    return (int) $s['db']->fetch('SELECT COUNT(*) AS total FROM refresh_tokens')['total'];
}

// --- Login ----------------------------------------------------------------------

it('issue emite access token com sub = uuid e refresh token opaco gravado so como hash', function (): void {
    $s = tokenScenario();
    $pair = tokenLogin($s);
    $claims = tokenClaims($s, $pair);
    $user = $s['users']->findByEmail('ana@exemplo.com');

    assertSame($user['uuid'], $claims->subject);
    assertSame(0, $claims->tokenVersion);
    assertSame(600, $pair->accessExpiresIn);
    assertSame(1209600, $pair->refreshExpiresIn);
    assertSame(1, preg_match('/^[A-Za-z0-9_-]{43}$/', $pair->refreshToken), '32 bytes em base64url');

    $stored = $s['db']->fetch('SELECT token_hash, user_agent, ip_address FROM refresh_tokens');
    assertSame(hash('sha256', $pair->refreshToken), $stored['token_hash']);
    assertSame(0, (int) $s['db']->fetch('SELECT COUNT(*) AS total FROM refresh_tokens WHERE token_hash = :raw', ['raw' => $pair->refreshToken])['total']);
    assertSame(['Teste/1.0', '203.0.113.7'], [$stored['user_agent'], $stored['ip_address']]);
});

it('issue: senha errada e e-mail inexistente respondem igual e nao criam token', function (): void {
    $s = tokenScenario();
    $wrong = $s['service']->issue('ana@exemplo.com', 'errada');
    $unknown = $s['service']->issue('ninguem@exemplo.com', 'segredo123');

    assertSame([false, 'invalid_credentials'], [$wrong->isOk(), $wrong->code()]);
    assertSame([$wrong->code(), $wrong->message()], [$unknown->code(), $unknown->message()]);
    assertSame(0, tokenRefreshCount($s));
    assertContains('"reason":"wrong_password"', tokenLog($s));
    assertContains('"reason":"unknown_email"', tokenLog($s));
});

it('issue: e-mail inexistente tambem paga o custo do bcrypt (sem atalho de tempo)', function (): void {
    $s = tokenScenario();
    $time = static function (callable $fn): float {
        $start = hrtime(true);
        $fn();

        return (hrtime(true) - $start) / 1e6;
    };

    $existing = $time(fn () => $s['service']->issue('ana@exemplo.com', 'errada'));
    $unknown = $time(fn () => $s['service']->issue('ninguem@exemplo.com', 'errada'));

    assertTrue($unknown > $existing * 0.5, sprintf('inexistente %.1f ms vs existente %.1f ms', $unknown, $existing));
});

// --- Refresh e rotacao ------------------------------------------------------------

it('refresh rotaciona: token antigo revogado e apontando o novo, mesma familia', function (): void {
    $s = tokenScenario();
    $first = tokenLogin($s);
    $s['clock']->advance(60);

    $result = $s['service']->refresh($first->refreshToken, 'Teste/1.0', '203.0.113.7');
    assertTrue($result->isOk());
    $second = $result->data();

    $old = tokenRow($s, $first->refreshToken);
    $new = tokenRow($s, $second->refreshToken);
    assertTrue($first->refreshToken !== $second->refreshToken);
    assertTrue($old['revoked_at'] !== null);
    assertSame((int) $new['id'], (int) $old['replaced_by_id']);
    assertSame($old['family_id'], $new['family_id']);
    assertSame(JWT_REPO_NOW + 60 + 1209600, RefreshTokenRepository::expiresAt($new), 'janela deslizante');
    assertSame(JWT_REPO_NOW + 60, tokenClaims($s, $second)->issuedAt);

    assertTrue($s['service']->refresh($second->refreshToken)->isOk(), 'o novo continua rotacionando');
});

it('A19: reuso de refresh token ja rotacionado revoga a familia inteira e loga warning', function (): void {
    $s = tokenScenario();
    $stolen = tokenLogin($s);
    $legit = $s['service']->refresh($stolen->refreshToken)->data();

    $reuse = $s['service']->refresh($stolen->refreshToken);

    assertSame('invalid_refresh', $reuse->code());
    assertTrue(tokenRow($s, $legit->refreshToken)['revoked_at'] !== null, 'o token legitimo da familia tambem cai');
    assertSame('invalid_refresh', $s['service']->refresh($legit->refreshToken)->code());
    assertContains('WARNING: refresh_token_reuse', tokenLog($s));
});

it('token revogado por logout ou pela queda da familia nao e reuso (log info, sem warning)', function (): void {
    $s = tokenScenario();
    $stolen = tokenLogin($s);
    $legit = $s['service']->refresh($stolen->refreshToken)->data();
    $s['service']->refresh($stolen->refreshToken);                 // reuso: 1 warning e a familia cai

    assertSame('invalid_refresh', $s['service']->refresh($legit->refreshToken)->code());

    $loggedOut = tokenLogin($s);
    $s['service']->revokeAll(tokenClaims($s, $loggedOut));
    assertSame('invalid_refresh', $s['service']->refresh($loggedOut->refreshToken)->code());

    assertSame(1, substr_count(tokenLog($s), 'refresh_token_reuse'), 'so o reuso de verdade vira warning');
    assertSame(2, substr_count(tokenLog($s), '"reason":"revoked"'));
});

it('reuso so derruba a propria familia (outro dispositivo segue valido)', function (): void {
    $s = tokenScenario();
    $phone = tokenLogin($s);
    $laptop = tokenLogin($s);
    $s['service']->refresh($phone->refreshToken);
    $s['service']->refresh($phone->refreshToken);

    assertTrue($s['service']->refresh($laptop->refreshToken)->isOk());
});

it('refresh vencido e recusado sem revogar a familia (inclusive se ja rotacionado)', function (): void {
    $s = tokenScenario();
    $pair = tokenLogin($s);
    $next = $s['service']->refresh($pair->refreshToken)->data();

    $s['clock']->advance(1209600);
    assertSame('invalid_refresh', $s['service']->refresh($pair->refreshToken)->code());
    assertFalse(str_contains(tokenLog($s), 'refresh_token_reuse'), 'vencido nao e reuso');
    assertSame(null, tokenRow($s, $next->refreshToken)['revoked_at']);
});

it('refresh com token malformado ou desconhecido falha com o mesmo codigo', function (): void {
    $s = tokenScenario();

    foreach (['', 'curto', str_repeat('a', 44), str_repeat('+', 43), str_repeat('A', 43)] as $token) {
        assertSame('invalid_refresh', $s['service']->refresh($token)->code(), var_export($token, true));
    }
});

it('A18: refresh espera o lock da linha (SELECT ... FOR UPDATE dentro da transacao)', function (): void {
    $s = tokenScenario();
    $pair = tokenLogin($s);

    $holder = testConnection();
    $holder->pdo()->beginTransaction();
    (new RefreshTokenRepository($holder))->findByHashForUpdate(hash('sha256', $pair->refreshToken));

    $s['db']->pdo()->exec($s['db']->driver() === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    $waited = false;

    try {
        $s['service']->refresh($pair->refreshToken);
    } catch (PDOException) {
        $waited = true;
    } finally {
        $holder->pdo()->rollBack();
    }

    assertTrue($waited, 'a rotacao deveria esperar a outra sessao');
    assertTrue($s['service']->refresh($pair->refreshToken)->isOk(), 'depois do lock, rotaciona normalmente');
});

// --- Access token: denylist, versao, usuario --------------------------------------

it('userFor aceita token valido e recusa usuario excluido', function (): void {
    $s = tokenScenario();
    $claims = tokenClaims($s, tokenLogin($s));

    assertSame('ana@exemplo.com', $s['service']->userFor($claims)['email']);

    $s['db']->execute('DELETE FROM users');
    assertSame(null, $s['service']->userFor($claims));
    assertContains('"reason":"unknown_user"', tokenLog($s));
});

it('A20: logout poe o jti na denylist e revoga a familia do refresh enviado', function (): void {
    $s = tokenScenario();
    $pair = tokenLogin($s);
    $other = tokenLogin($s);
    $claims = tokenClaims($s, $pair);

    assertTrue($s['service']->revoke($claims, $pair->refreshToken)->isOk());

    assertSame(null, $s['service']->userFor($claims));
    assertContains('"reason":"revoked"', tokenLog($s));
    assertSame('invalid_refresh', $s['service']->refresh($pair->refreshToken)->code());
    assertSame('ana@exemplo.com', $s['service']->userFor(tokenClaims($s, $other))['email'], 'outro dispositivo segue logado');
    assertTrue($s['service']->refresh($other->refreshToken)->isOk());
});

it('logout com refresh token de outro usuario nao o revoga e loga warning', function (): void {
    $s = tokenScenario();
    $s['users']->create(['name' => 'Bia', 'email' => 'bia@exemplo.com', 'password' => 'segredo456']);
    $bia = $s['service']->issue('bia@exemplo.com', 'segredo456')->data();
    $ana = tokenLogin($s);

    $s['service']->revoke(tokenClaims($s, $ana), $bia->refreshToken);

    assertSame(null, tokenRow($s, $bia->refreshToken)['revoked_at']);
    assertContains('WARNING: api_logout_foreign_refresh_token', tokenLog($s));
});

it('logout geral sobe token_version: todos os access e refresh tokens caem; novo login funciona', function (): void {
    $s = tokenScenario();
    $phone = tokenLogin($s);
    $laptop = tokenLogin($s);

    assertTrue($s['service']->revokeAll(tokenClaims($s, $phone))->isOk());

    assertSame(null, $s['service']->userFor(tokenClaims($s, $laptop)));
    assertSame('invalid_refresh', $s['service']->refresh($laptop->refreshToken)->code());
    assertSame(0, (int) $s['db']->fetch('SELECT COUNT(*) AS total FROM refresh_tokens WHERE revoked_at IS NULL')['total']);

    $fresh = tokenLogin($s);
    assertSame(1, tokenClaims($s, $fresh)->tokenVersion);
    assertSame('ana@exemplo.com', $s['service']->userFor(tokenClaims($s, $fresh))['email']);
});

it('troca de senha (reset ou admin) invalida access e refresh tokens antigos', function (): void {
    foreach (['updatePassword', 'update'] as $method) {
        $s = tokenScenario();
        $pair = tokenLogin($s);
        $user = $s['users']->findByEmail('ana@exemplo.com');

        $method === 'updatePassword'
            ? $s['users']->updatePassword((int) $user['id'], 'novaSenha123')
            : $s['users']->update((int) $user['id'], ['name' => 'Ana', 'email' => 'ana@exemplo.com', 'password' => 'novaSenha123']);

        assertSame(null, $s['service']->userFor(tokenClaims($s, $pair)), $method . ': access token');
        assertSame('invalid_refresh', $s['service']->refresh($pair->refreshToken)->code(), $method . ': refresh token');
        assertContains('stale_token_version', tokenLog($s));
        assertTrue($s['service']->issue('ana@exemplo.com', 'novaSenha123')->isOk(), $method . ': login com a senha nova');
    }
});

it('editar o usuario sem trocar a senha nao derruba as sessoes da API', function (): void {
    $s = tokenScenario();
    $pair = tokenLogin($s);
    $user = $s['users']->findByEmail('ana@exemplo.com');

    $s['users']->update((int) $user['id'], ['name' => 'Ana Maria', 'email' => 'ana@exemplo.com', 'password' => '']);

    assertSame('Ana Maria', $s['service']->userFor(tokenClaims($s, $pair))['name']);
    assertTrue($s['service']->refresh($pair->refreshToken)->isOk());
});

it('pruneExpired apaga refresh tokens e entradas da denylist vencidos', function (): void {
    $s = tokenScenario();
    $pair = tokenLogin($s);
    $s['service']->revoke(tokenClaims($s, $pair));

    $s['clock']->advance(600 + 1);
    $kept = tokenLogin($s);                       // ainda valido depois da limpeza
    $s['clock']->advance(1209600 - 600);

    assertSame(['refresh_tokens' => 1, 'revoked_access_tokens' => 1], $s['service']->pruneExpired());
    assertSame(1, tokenRefreshCount($s));
    assertTrue(tokenRow($s, $kept->refreshToken) !== null);
});

it('nenhum token, refresh token ou senha vai para o log', function (): void {
    $s = tokenScenario();
    $pair = tokenLogin($s);
    $s['service']->issue('ana@exemplo.com', 'senhaErradaSecreta');
    $next = $s['service']->refresh($pair->refreshToken)->data();
    $s['service']->refresh($pair->refreshToken);
    $s['service']->revoke(tokenClaims($s, $next), $next->refreshToken);
    $log = tokenLog($s);

    assertTrue($log !== '');

    foreach ([$pair->accessToken, $pair->refreshToken, $next->accessToken, $next->refreshToken, 'senhaErradaSecreta', 'segredo123'] as $secret) {
        assertFalse(str_contains($log, $secret));
    }

    assertFalse(str_contains(print_r($pair, true), $pair->refreshToken), 'TokenPair esconde os tokens no dump');
    Logger::reset();
});
