<?php

declare(strict_types=1);

use App\Http\Menu\Menu;

echo "\nMenu da sidebar\n";

/** Rotulos por bloco: [['titulo ou -', ['Rotulo', ...]], ...]. */
function menuLabels(array $blocks): array
{
    return array_map(static fn (array $block): array => [$block['title'] ?? '-', array_column($block['items'], 'label')], $blocks);
}

function menuActive(array $blocks): ?string
{
    foreach ($blocks as $block) {
        foreach ($block['items'] as $item) {
            if ($item['active']) {
                return $item['label'];
            }
        }
    }

    return null;
}

function sampleMenu(): Menu
{
    $menu = new Menu();
    $menu->item('Painel', '/admin', 'gauge');
    $menu->item('Usuários', '/admin/users', 'users');
    $menu->item('Relatórios', '/admin/reports')->activeOn('/admin/exports');

    return $menu;
}

it('mantem a ordem da declaracao e agrupa itens soltos e secoes em blocos', function (): void {
    $menu = sampleMenu();
    $menu->section('Cadastros', function (Menu $menu): void {
        $menu->item('Clientes', '/admin/clients', 'users');
    });
    $menu->item('Sair do modo X', '/admin/x');

    assertSame([
        ['-', ['Painel', 'Usuários', 'Relatórios']],
        ['Cadastros', ['Clientes']],
        ['-', ['Sair do modo X']],
    ], menuLabels($menu->build('/admin')));
});

it('acende o item de caminho mais longo, so em fronteira de segmento', function (): void {
    $menu = sampleMenu();

    assertSame('Painel', menuActive($menu->build('/admin')));
    assertSame('Painel', menuActive($menu->build('/admin/')));
    assertSame('Usuários', menuActive($menu->build('/admin/users')));
    assertSame('Usuários', menuActive($menu->build('/admin/users/abc/edit?page=2')));
    assertSame('Painel', menuActive($menu->build('/admin/users-old')), '"/admin/users-old" nao e filho de "/admin/users"');
    assertSame('Relatórios', menuActive($menu->build('/admin/exports/csv')), 'activeOn');
    assertSame(null, menuActive($menu->build('/')));
});

it('when() esconde item e secao; secao sem item visivel some', function (): void {
    $menu = new Menu();
    $menu->item('Visivel', '/admin/a');
    $menu->item('Oculto', '/admin/b')->when(false);
    $menu->section('Fechada', function (Menu $menu): void {
        $menu->item('C', '/admin/c');
    })->when(static fn (): bool => false);
    $menu->section('Vazia', function (Menu $menu): void {
        $menu->item('D', '/admin/d')->when(static fn (): bool => false);
    });

    assertSame([['-', ['Visivel']]], menuLabels($menu->build('/admin/b')));
    assertSame(null, menuActive($menu->build('/admin/b')), 'item oculto nunca fica ativo');
});

it('badge so aparece com inteiro positivo e as funcoes so rodam ao montar', function (): void {
    $calls = 0;
    $menu = new Menu();
    $menu->item('Fila', '/admin/fila')->badge(static function () use (&$calls): int {
        $calls++;

        return 3;
    });
    $menu->item('Zero', '/admin/zero')->badge(static fn (): int => 0);
    $menu->item('Nulo', '/admin/nulo')->badge(static fn () => null);

    assertSame(0, $calls, 'declarar nao roda o badge');
    $items = $menu->build('/admin')[0]['items'];
    assertSame(1, $calls);
    assertSame([3, null, null], array_column($items, 'badge'));
});

it('recusa icone desconhecido, link relativo e secao dentro de secao', function (): void {
    assertThrows(static fn () => (new Menu())->item('X', '/admin/x', 'nao-existe'));
    assertThrows(static fn () => (new Menu())->item('X', 'admin/x'));
    assertThrows(static fn () => (new Menu())->section('A', static function (Menu $menu): void {
        $menu->section('B', static function (): void {
        });
    }));
});

it('app/menu.php carrega e o painel fica ativo em /admin', function (): void {
    Menu::reset();

    try {
        $blocks = Menu::admin()->build('/admin');
        assertSame('Painel', menuActive($blocks));
        assertTrue(count($blocks) >= 1);
    } finally {
        Menu::reset();
    }
});
