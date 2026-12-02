<?php

declare(strict_types=1);

echo "\nDatabase::transaction\n";

function txDatabase(): \App\Database\Database
{
    $db = testDatabase();
    $db->execute('DROP TABLE IF EXISTS tx_probe');
    fixtureExec($db, 'CREATE TABLE tx_probe (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20)) ENGINE=InnoDB');

    return $db;
}

function txCount(\App\Database\Database $db): int
{
    return (int) $db->fetch('SELECT COUNT(*) AS total FROM tx_probe')['total'];
}

it('commit grava', function (): void {
    $db = txDatabase();
    $db->transaction(fn () => $db->execute("INSERT INTO tx_probe (name) VALUES ('a')"));

    assertSame(1, txCount($db));
});

it('excecao desfaz e relanca', function (): void {
    $db = txDatabase();

    assertThrows(function () use ($db): void {
        $db->transaction(function () use ($db): void {
            $db->execute("INSERT INTO tx_probe (name) VALUES ('a')");
            throw new RuntimeException('falhou');
        });
    });
    assertSame(0, txCount($db));
});

it('aninhada so faz commit no nivel externo', function (): void {
    $db = txDatabase();

    assertThrows(function () use ($db): void {
        $db->transaction(function () use ($db): void {
            $db->transaction(fn () => $db->execute("INSERT INTO tx_probe (name) VALUES ('interna')"));
            throw new RuntimeException('externa falhou');
        });
    });
    assertSame(0, txCount($db));
});

it('falha interna capturada ainda desfaz tudo', function (): void {
    $db = txDatabase();

    assertThrows(function () use ($db): void {
        $db->transaction(function () use ($db): void {
            $db->execute("INSERT INTO tx_probe (name) VALUES ('externa')");

            try {
                $db->transaction(function (): void {
                    throw new RuntimeException('interna');
                });
            } catch (RuntimeException $ignored) {
            }
        });
    });
    assertSame(0, txCount($db));
});

it('afterCommit sem transacao roda na hora', function (): void {
    $db = txDatabase();
    $ran = 0;
    $db->afterCommit(function () use (&$ran): void {
        $ran++;
    });

    assertSame(1, $ran);
});

it('afterCommit dentro de transacao aninhada roda so depois do commit externo', function (): void {
    $db = txDatabase();
    $log = [];

    $db->transaction(function () use ($db, &$log): void {
        $db->transaction(function () use ($db, &$log): void {
            $db->afterCommit(function () use (&$log): void {
                $log[] = 'callback';
            });
        });
        $log[] = 'fim da interna';
    });

    assertSame(['fim da interna', 'callback'], $log);
});

it('afterCommit e descartado no rollback e nao vaza para a proxima transacao', function (): void {
    $db = txDatabase();
    $ran = 0;

    assertThrows(function () use ($db, &$ran): void {
        $db->transaction(function () use ($db, &$ran): void {
            $db->afterCommit(function () use (&$ran): void {
                $ran++;
            });
            throw new RuntimeException('falhou');
        });
    });
    $db->transaction(fn () => null);

    assertSame(0, $ran);
});
