<?php

namespace App\Http\Menu;

use App\Core\Icon;
use InvalidArgumentException;

/**
 * Um link da sidebar, declarado em app/menu.php:
 *
 *     $menu->item('Clientes', '/admin/clients', 'address-book')
 *         ->badge(fn () => $pendentes)          // numero ao lado (0/null = sem badge)
 *         ->when(fn () => Auth::user() !== null) // some quando false
 *         ->activeOn('/admin/clientes-antigos'); // outros caminhos que acendem o item
 *
 * Callables (badge, when) so rodam quando a sidebar e montada, nunca ao declarar.
 */
final class MenuItem
{
    /** @var list<string> */
    private array $activePaths;
    /** @var callable|null */
    private $badge = null;
    /** @var callable|bool */
    private $visible = true;

    public function __construct(
        public readonly string $label,
        public readonly string $href,
        public readonly ?string $icon = null
    ) {
        if ($href === '' || $href[0] !== '/') {
            throw new InvalidArgumentException('Menu: o link de "' . $label . '" precisa comecar com "/".');
        }

        if ($icon !== null && !Icon::has($icon)) {
            throw new InvalidArgumentException('Menu: icone desconhecido "' . $icon . '" em "' . $label . '" (veja App\Core\Icon).');
        }

        $this->activePaths = [self::normalize($href)];
    }

    /** Numero ao lado do rotulo; a funcao devolve int|null (0 ou null esconde). */
    public function badge(callable $count): self
    {
        $this->badge = $count;

        return $this;
    }

    /** Mostra o item so quando a condicao for verdadeira (bool ou funcao sem argumento). */
    public function when(callable|bool $condition): self
    {
        $this->visible = $condition;

        return $this;
    }

    /** Caminhos a mais que tambem acendem este item (ele e os filhos deles). */
    public function activeOn(string ...$paths): self
    {
        foreach ($paths as $path) {
            $this->activePaths[] = self::normalize($path);
        }

        return $this;
    }

    public function isVisible(): bool
    {
        return is_callable($this->visible) ? (bool) ($this->visible)() : $this->visible;
    }

    public function badgeCount(): ?int
    {
        if ($this->badge === null) {
            return null;
        }

        $count = ($this->badge)();

        return is_int($count) && $count > 0 ? $count : null;
    }

    /**
     * Tamanho do caminho que casa com $path (o mais longo entre os do item), ou -1.
     * Casa o proprio caminho e os filhos, sempre em fronteira de segmento:
     * "/admin/users" acende em "/admin/users/x/edit", nao em "/admin/users-old".
     */
    public function matchLength(string $path): int
    {
        $path = self::normalize($path);
        $best = -1;

        foreach ($this->activePaths as $candidate) {
            if ($path === $candidate || str_starts_with($path, rtrim($candidate, '/') . '/')) {
                $best = max($best, strlen($candidate));
            }
        }

        return $best;
    }

    public static function normalize(string $path): string
    {
        $path = (string) (parse_url($path, PHP_URL_PATH) ?: '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
