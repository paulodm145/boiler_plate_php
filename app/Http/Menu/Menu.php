<?php

namespace App\Http\Menu;

use InvalidArgumentException;

/**
 * A sidebar do admin, declarada em app/menu.php (sem mexer em HTML):
 *
 *     return function (Menu $menu): void {
 *         $menu->item('Painel', '/admin', 'gauge');
 *         $menu->item('Clientes', '/admin/clients', 'address-book');
 *         $menu->section('Desenvolvimento', function (Menu $menu): void {
 *             $menu->item('Design system', '/admin/design-system', 'palette');
 *         })->when(fn () => !RequireDevelopment::isProduction());
 *     };
 *
 * A ordem e a da declaracao. O item ativo e o de caminho mais longo que casa
 * com a URL atual, entao "/admin" so acende no painel, nunca junto com
 * "/admin/clients". Secao sem nenhum item visivel nao aparece.
 */
final class Menu
{
    /** @var list<MenuItem|Menu> */
    private array $entries = [];
    /** @var callable|bool */
    private $visible = true;

    private static ?Menu $admin = null;

    public function __construct(public readonly ?string $title = null)
    {
    }

    public function item(string $label, string $href, ?string $icon = null): MenuItem
    {
        $item = new MenuItem($label, $href, $icon);
        $this->entries[] = $item;

        return $item;
    }

    /** Grupo com titulo; so um nivel (secao dentro de secao e erro). */
    public function section(string $title, callable $items): self
    {
        if ($this->title !== null) {
            throw new InvalidArgumentException('Menu: secao "' . $title . '" dentro de outra secao (so um nivel).');
        }

        $section = new self($title);
        $items($section);
        $this->entries[] = $section;

        return $section;
    }

    /** Mostra a secao so quando a condicao for verdadeira. */
    public function when(callable|bool $condition): self
    {
        $this->visible = $condition;

        return $this;
    }

    /** Le um arquivo no formato de app/menu.php. */
    public static function fromFile(string $file): self
    {
        $define = require $file;

        if (!is_callable($define)) {
            throw new InvalidArgumentException('Menu: ' . basename($file) . ' precisa devolver function (Menu $menu): void.');
        }

        $menu = new self();
        $define($menu);

        return $menu;
    }

    /** O menu do admin (app/menu.php), lido uma vez por requisicao. */
    public static function admin(): self
    {
        return self::$admin ??= self::fromFile(dirname(__DIR__, 2) . '/menu.php');
    }

    /** Testes: esquece o menu lido. */
    public static function reset(): void
    {
        self::$admin = null;
    }

    /**
     * O que a view desenha, ja filtrado e com o item ativo marcado:
     * list<array{title: ?string, items: list<array{label, href, icon, badge, active}>}>.
     * Itens soltos seguidos viram um bloco sem titulo.
     */
    public function build(string $currentPath): array
    {
        $blocks = [];
        $loose = [];

        foreach ($this->entries as $entry) {
            if ($entry instanceof MenuItem) {
                if ($entry->isVisible()) {
                    $loose[] = $entry;
                }

                continue;
            }

            if ($loose !== []) {
                $blocks[] = ['title' => null, 'items' => $loose];
                $loose = [];
            }

            $items = $entry->isVisible() ? array_values(array_filter($entry->entries, static fn (MenuItem $item): bool => $item->isVisible())) : [];

            if ($items !== []) {
                $blocks[] = ['title' => $entry->title, 'items' => $items];
            }
        }

        if ($loose !== []) {
            $blocks[] = ['title' => null, 'items' => $loose];
        }

        $active = self::activeItem($blocks, $currentPath);

        return array_map(static fn (array $block): array => [
            'title' => $block['title'],
            'items' => array_map(static fn (MenuItem $item): array => [
                'label' => $item->label,
                'href' => $item->href,
                'icon' => $item->icon,
                'badge' => $item->badgeCount(),
                'active' => $item === $active,
            ], $block['items']),
        ], $blocks);
    }

    private function isVisible(): bool
    {
        return is_callable($this->visible) ? (bool) ($this->visible)() : $this->visible;
    }

    private static function activeItem(array $blocks, string $currentPath): ?MenuItem
    {
        $active = null;
        $best = -1;

        foreach ($blocks as $block) {
            foreach ($block['items'] as $item) {
                $length = $item->matchLength($currentPath);

                if ($length > $best) {
                    $best = $length;
                    $active = $item;
                }
            }
        }

        return $active;
    }
}
