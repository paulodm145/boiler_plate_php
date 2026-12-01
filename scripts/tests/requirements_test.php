<?php

declare(strict_types=1);

use App\Core\Requirements;

echo "\nRequirements\n";

function requirementsRoot(): string
{
    $root = tempDir();
    mkdir($root . '/storage/uploads', 0777, true);

    return $root;
}

function requirementByLabel(array $items, string $needle, bool $exact = false): array
{
    foreach ($items as $item) {
        if ($exact ? $item['label'] === $needle : strpos($item['label'], $needle) !== false) {
            return $item;
        }
    }

    throw new RuntimeException('requisito nao encontrado: ' . $needle);
}

it('aprova um diretorio bem configurado', function (): void {
    $requirements = new Requirements(requirementsRoot());

    assertTrue($requirements->passes());
});

it('reporta a versao do PHP como aprovada', function (): void {
    $items = (new Requirements(requirementsRoot()))->check();

    assertTrue(requirementByLabel($items, 'PHP')['ok']);
});

it('exige PHP 8.2.0 ou superior', function (): void {
    $items = (new Requirements(requirementsRoot()))->check();

    assertSame('PHP 8.2.0 ou superior', requirementByLabel($items, 'PHP ')['label']);
});

it('exige pelo menos um driver de banco', function (): void {
    $item = requirementByLabel((new Requirements(requirementsRoot()))->check(), 'Extensao pdo_mysql ou pdo_pgsql', exact: true);

    assertTrue($item['fatal']);
    assertSame(extension_loaded('pdo_mysql') || extension_loaded('pdo_pgsql'), $item['ok']);
});

it('lista cada driver como opcional', function (): void {
    $items = (new Requirements(requirementsRoot()))->check();

    foreach (['pdo_mysql', 'pdo_pgsql'] as $extension) {
        $item = requirementByLabel($items, 'Extensao ' . $extension, exact: true);

        assertFalse($item['fatal'], $extension);
        assertSame(extension_loaded($extension), $item['ok'], $extension);
    }
});

it('reporta mbstring', function (): void {
    $items = (new Requirements(requirementsRoot()))->check();

    assertSame(extension_loaded('mbstring'), requirementByLabel($items, 'mbstring')['ok']);
});

it('reporta dom', function (): void {
    $items = (new Requirements(requirementsRoot()))->check();

    assertSame(extension_loaded('dom'), requirementByLabel($items, 'dom')['ok']);
});

it('reprova quando a raiz nao e gravavel', function (): void {
    $root = requirementsRoot();
    chmod($root, 0555);

    $requirements = new Requirements($root);
    $passes = $requirements->passes();

    chmod($root, 0777);

    assertFalse($passes);
});

it('avisa quando storage/uploads nao existe, sem reprovar', function (): void {
    $root = requirementsRoot();
    rmdir($root . '/storage/uploads');

    $requirements = new Requirements($root);

    assertFalse(requirementByLabel($requirements->check(), 'uploads')['ok']);
    assertTrue($requirements->passes(), 'storage/uploads e aviso, nao deve reprovar');
});

it('reporta a extensao zip (exportacao em Excel)', function (): void {
    $items = (new Requirements(requirementsRoot()))->check();

    assertSame(class_exists('ZipArchive'), requirementByLabel($items, 'zip')['ok']);
});
