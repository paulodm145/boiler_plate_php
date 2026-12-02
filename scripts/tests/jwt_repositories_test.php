<?php

declare(strict_types=1);

use App\Core\Migrator;
use App\Database\Database;
use App\Helpers\Uuid;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\RevokedAccessTokenRepository;

echo "\nJWT: migrations 006-008 e repositorios de refresh token e denylist (ADR 0001)\n";

const JWT_REPO_NOW = 1_800_000_000;

/**
 * Banco de testes com as migrations REAIS (nao um DDL copiado): assim o teste
 * tambem prova que 006-008 rodam no MySQL e no PostgreSQL.
 */
function jwtRepoDatabase(): Database
{
    $database = testDatabase();
    $results = (new Migrator($database, dirname(__DIR__, 2) . '/database/migrations'))->run();

    foreach ($results as $result) {
        if ($result['status'] === 'error') {
            throw new RuntimeException('migration ' . $result['migration'] . ' falhou: ' . $result['error']);
        }
    }

    return $database;
}

function jwtRepoUser(Database $database, string $email = 'ana@exemplo.com'): int
{
    $database->execute(
        'INSERT INTO users (uuid, name, email, password) VALUES (:uuid, :name, :email, :password)',
        ['uuid' => Uuid::v4(), 'name' => 'Ana', 'email' => $email, 'password' => 'x']
    );

    return (int) $database->fetch('SELECT id FROM users WHERE email = :email', ['email' => $email])['id'];
}

function jwtRepoHash(): string
{
    return hash('sha256', random_bytes(32));
}

it('migrations 006-008 criam as tabelas e o token_version com padrao 0', function (): void {
    $database = jwtRepoDatabase();
    $userId = jwtRepoUser($database);

    assertSame(0, (int) $database->fetch('SELECT token_version FROM users WHERE id = :id', ['id' => $userId])['token_version']);
    assertSame(0, (int) $database->fetch('SELECT COUNT(*) AS total FROM refresh_tokens')['total']);
    assertSame(0, (int) $database->fetch('SELECT COUNT(*) AS total FROM revoked_access_tokens')['total']);
});

it('create grava so o hash e devolve o id; findByHash encontra', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $userId = jwtRepoUser($database);
    $hash = jwtRepoHash();
    $family = Uuid::v4();

    $id = $tokens->create($userId, $hash, $family, 0, JWT_REPO_NOW + 1209600, JWT_REPO_NOW, 'Mozilla/5.0', '203.0.113.7');
    $row = $tokens->findByHash($hash);

    assertTrue($id > 0);
    assertSame($id, (int) $row['id']);
    assertSame($userId, (int) $row['user_id']);
    assertSame($family, $row['family_id']);
    assertSame(null, $row['revoked_at']);
    assertSame(JWT_REPO_NOW + 1209600, RefreshTokenRepository::expiresAt($row));
    assertSame(null, $tokens->findByHash(jwtRepoHash()));

    $stored = $database->fetch('SELECT token_hash, created_at, user_agent, ip_address FROM refresh_tokens WHERE id = :id', ['id' => $id]);
    assertSame($hash, $stored['token_hash']);
    assertSame(gmdate('Y-m-d H:i:s', JWT_REPO_NOW), $stored['created_at'], 'datas em UTC');
    assertSame(['Mozilla/5.0', '203.0.113.7'], [$stored['user_agent'], $stored['ip_address']]);
});

it('token_hash e unico', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $userId = jwtRepoUser($database);
    $hash = jwtRepoHash();

    $tokens->create($userId, $hash, Uuid::v4(), 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);
    assertThrows(fn () => $tokens->create($userId, $hash, Uuid::v4(), 0, JWT_REPO_NOW + 60, JWT_REPO_NOW));
});

it('user agent e limpo e truncado; IP invalido vira null (LGPD: so o necessario)', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $userId = jwtRepoUser($database);

    $id = $tokens->create($userId, jwtRepoHash(), Uuid::v4(), 0, JWT_REPO_NOW + 60, JWT_REPO_NOW, "Navegador\r\nX-Injetado: 1" . str_repeat('á', 400), '999.1.1.1; DROP');
    $row = $database->fetch('SELECT user_agent, ip_address FROM refresh_tokens WHERE id = :id', ['id' => $id]);

    assertSame(255, mb_strlen($row['user_agent'], 'UTF-8'));
    assertFalse(str_contains($row['user_agent'], "\n"));
    assertSame(null, $row['ip_address']);

    $ipv6 = $tokens->create($userId, jwtRepoHash(), Uuid::v4(), 0, JWT_REPO_NOW + 60, JWT_REPO_NOW, null, '2001:db8::1');
    assertSame('2001:db8::1', $database->fetch('SELECT ip_address FROM refresh_tokens WHERE id = :id', ['id' => $ipv6])['ip_address']);
});

it('markRotated revoga e aponta o substituto uma unica vez', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $userId = jwtRepoUser($database);
    $family = Uuid::v4();
    $old = $tokens->create($userId, $oldHash = jwtRepoHash(), $family, 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);
    $new = $tokens->create($userId, jwtRepoHash(), $family, 0, JWT_REPO_NOW + 120, JWT_REPO_NOW);

    assertTrue($tokens->markRotated($old, $new, JWT_REPO_NOW + 5));
    assertFalse($tokens->markRotated($old, $new, JWT_REPO_NOW + 6), 'segunda rotacao do mesmo token nao conta');

    $row = $tokens->findByHash($oldHash);
    assertSame(gmdate('Y-m-d H:i:s', JWT_REPO_NOW + 5), $row['revoked_at']);
    assertSame($new, (int) $row['replaced_by_id']);
});

it('revokeFamily e revokeAllForUser so atingem o alvo e devolvem a contagem', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $ana = jwtRepoUser($database);
    $bia = jwtRepoUser($database, 'bia@exemplo.com');
    [$familyA, $familyB] = [Uuid::v4(), Uuid::v4()];

    $tokens->create($ana, jwtRepoHash(), $familyA, 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);
    $tokens->create($ana, jwtRepoHash(), $familyA, 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);
    $tokens->create($ana, jwtRepoHash(), $familyB, 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);
    $tokens->create($bia, $biaHash = jwtRepoHash(), Uuid::v4(), 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);

    assertSame(2, $tokens->revokeFamily($familyA, JWT_REPO_NOW));
    assertSame(0, $tokens->revokeFamily($familyA, JWT_REPO_NOW), 'ja revogados nao contam de novo');
    assertSame(1, $tokens->revokeAllForUser($ana, JWT_REPO_NOW));
    assertSame(null, $tokens->findByHash($biaHash)['revoked_at'], 'outro usuario intacto');
});

it('pruneExpired apaga fisicamente so os vencidos, inclusive os que substituiram outros', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $userId = jwtRepoUser($database);
    $family = Uuid::v4();

    $old = $tokens->create($userId, jwtRepoHash(), $family, 0, JWT_REPO_NOW - 10, JWT_REPO_NOW - 100);
    $new = $tokens->create($userId, $keptHash = jwtRepoHash(), $family, 0, JWT_REPO_NOW + 60, JWT_REPO_NOW - 100);
    $tokens->markRotated($old, $new, JWT_REPO_NOW - 50);
    // Substituto vencido apontado por um token ainda valido: FK ON DELETE SET NULL.
    $expiredReplacement = $tokens->create($userId, jwtRepoHash(), $family, 0, JWT_REPO_NOW - 1, JWT_REPO_NOW - 100);
    $database->execute('UPDATE refresh_tokens SET replaced_by_id = :r WHERE id = :id', ['r' => $expiredReplacement, 'id' => $new]);

    assertSame(2, $tokens->pruneExpired(JWT_REPO_NOW));
    assertSame(1, (int) $database->fetch('SELECT COUNT(*) AS total FROM refresh_tokens')['total']);
    assertSame(null, $tokens->findByHash($keptHash)['replaced_by_id']);
});

it('excluir o usuario apaga os refresh tokens dele (ON DELETE CASCADE)', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $userId = jwtRepoUser($database);
    $tokens->create($userId, $hash = jwtRepoHash(), Uuid::v4(), 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);

    $database->execute('DELETE FROM users WHERE id = :id', ['id' => $userId]);

    assertSame(null, $tokens->findByHash($hash));
});

it('findByHashForUpdate trava a linha contra uma segunda sessao ate o fim da transacao', function (): void {
    $database = jwtRepoDatabase();
    $tokens = new RefreshTokenRepository($database);
    $userId = jwtRepoUser($database);
    $tokens->create($userId, $hash = jwtRepoHash(), Uuid::v4(), 0, JWT_REPO_NOW + 60, JWT_REPO_NOW);

    $other = testConnection();
    $other->pdo()->exec($other->driver() === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');

    $database->pdo()->beginTransaction();

    try {
        assertSame($userId, (int) $tokens->findByHashForUpdate($hash)['user_id']);

        $other->pdo()->beginTransaction();
        $blocked = false;

        try {
            (new RefreshTokenRepository($other))->findByHashForUpdate($hash);
        } catch (PDOException) {
            $blocked = true;                          // lock wait timeout: a linha estava travada
        } finally {
            $other->pdo()->rollBack();
        }

        assertTrue($blocked, 'a segunda sessao deveria esperar o lock');
    } finally {
        $database->pdo()->rollBack();
    }

    // Depois do rollback da primeira sessao, a segunda consegue.
    $other->pdo()->beginTransaction();
    assertSame($userId, (int) (new RefreshTokenRepository($other))->findByHashForUpdate($hash)['user_id']);
    $other->pdo()->rollBack();
});

it('denylist: add e contains por jti, idempotente, com limpeza dos vencidos', function (): void {
    $database = jwtRepoDatabase();
    $denylist = new RevokedAccessTokenRepository($database);
    $jti = str_repeat('a1', 16);
    $expired = str_repeat('b2', 16);

    assertFalse($denylist->contains($jti));

    $denylist->add($jti, JWT_REPO_NOW + 600);
    $denylist->add($jti, JWT_REPO_NOW + 600);
    $denylist->add($expired, JWT_REPO_NOW - 1);

    assertTrue($denylist->contains($jti));
    assertSame(1, $denylist->pruneExpired(JWT_REPO_NOW));
    assertTrue($denylist->contains($jti));
    assertFalse($denylist->contains($expired));
});

it('denylist recusa jti fora do formato antes de ir ao banco', function (): void {
    $denylist = new RevokedAccessTokenRepository(jwtRepoDatabase());

    foreach (["' OR '1'='1", '', str_repeat('A', 32), str_repeat('a', 33)] as $jti) {
        assertThrows(fn () => $denylist->contains($jti), var_export($jti, true));
        assertThrows(fn () => $denylist->add($jti, JWT_REPO_NOW), var_export($jti, true));
    }
});
