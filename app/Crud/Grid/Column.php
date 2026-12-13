<?php

namespace App\Crud\Grid;

use App\Helpers\Br\Date;
use App\Helpers\Lgpd;
use App\Helpers\LocalTime;
use App\Helpers\Mask;
use App\Helpers\MoneyFormat;
use App\Helpers\Number;
use InvalidArgumentException;

/**
 * Uma coluna da Grid: chave da linha, titulo e como o valor vira texto.
 * Imutavel: cada modificador devolve outra instancia. display() devolve texto
 * puro; quem escapa e a view (crud/grid-table.php), sempre com e().
 *
 *     Column::money('credit', 'Credito');                    // centavos -> R$ 1.234,56
 *     Column::text('name', 'Nome')->sortable();
 *     Column::badge('status', 'Situacao', ['active' => ['Ativo', 'success']]);
 */
final class Column
{
    public const BADGE_VARIANTS = ['success', 'danger', 'warning', 'info', 'primary', 'secondary', 'light', 'dark'];
    public const LGPD_METHODS = ['cpf', 'cnpj', 'email', 'phone', 'name', 'cep', 'ip'];

    /** Expressao de ordenacao: coluna ou alias.coluna, nunca SQL livre. */
    private const SORT_EXPRESSION = '/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/';

    private const ALIGN_END = ['money', 'number', 'decimal'];
    private const TRUE_VALUES = [1, '1', true, 't', 'true'];

    private ?string $sortExpression = null;

    /** @var callable|null */
    private $valueFn = null;

    private ?string $maskPattern = null;

    private function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly string $type,
        private readonly array $options = []
    ) {
    }

    public static function text(string $key, string $label): self
    {
        return new self($key, $label, 'text');
    }

    public static function date(string $key, string $label): self
    {
        return new self($key, $label, 'date');
    }

    /** Data e hora gravadas em UTC, exibidas na hora local (dd/mm/aaaa HH:MM). */
    public static function datetime(string $key, string $label): self
    {
        return new self($key, $label, 'datetime');
    }

    /** Valor em centavos (inteiro). */
    public static function money(string $key, string $label): self
    {
        return new self($key, $label, 'money');
    }

    public static function decimal(string $key, string $label, int $scale = 2): self
    {
        return new self($key, $label, 'decimal', ['scale' => $scale]);
    }

    public static function number(string $key, string $label): self
    {
        return new self($key, $label, 'number');
    }

    public static function boolean(string $key, string $label): self
    {
        return new self($key, $label, 'boolean');
    }

    /** @param array<string, array{0: string, 1: string}> $map valor => [texto, variante do Bootstrap] */
    public static function badge(string $key, string $label, array $map): self
    {
        foreach ($map as $value => $badge) {
            if (!is_array($badge) || count($badge) !== 2 || !in_array($badge[1] ?? null, self::BADGE_VARIANTS, true)) {
                throw new InvalidArgumentException("Column::badge('{$key}'): o valor '{$value}' precisa de [texto, variante] com variante em " . implode('|', self::BADGE_VARIANTS));
            }
        }

        return new self($key, $label, 'badge', ['map' => $map]);
    }

    /** Padrao de App\Helpers\Mask (Mask::CPF, Mask::CNPJ, '##.###'...). */
    public static function masked(string $key, string $label, string $pattern): self
    {
        $column = new self($key, $label, 'mask');
        $column->maskPattern = $pattern;

        return $column;
    }

    /** Dado pessoal escondido na exibicao, com um metodo de App\Helpers\Lgpd. */
    public static function lgpd(string $key, string $label, string $method): self
    {
        if (!in_array($method, self::LGPD_METHODS, true)) {
            throw new InvalidArgumentException("Column::lgpd('{$key}'): metodo desconhecido '{$method}'; use " . implode('|', self::LGPD_METHODS));
        }

        return new self($key, $label, 'lgpd', ['method' => $method]);
    }

    /** Ordenavel pela propria chave ou por $expression (coluna ou alias.coluna). */
    public function sortable(?string $expression = null): self
    {
        $expression ??= $this->key;

        if (preg_match(self::SORT_EXPRESSION, $expression) !== 1) {
            throw new InvalidArgumentException("Column('{$this->key}')->sortable(): expressao invalida '{$expression}'");
        }

        $clone = clone $this;
        $clone->sortExpression = $expression;

        return $clone;
    }

    /** Calcula o valor da celula a partir da linha; o resultado ainda passa pelo formato do tipo. */
    public function value(callable $fn): self
    {
        $clone = clone $this;
        $clone->valueFn = $fn;

        return $clone;
    }

    /** Aplica um padrao de mascara ao texto da celula. */
    public function mask(string $pattern): self
    {
        $clone = clone $this;
        $clone->maskPattern = $pattern;

        return $clone;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function scale(): int
    {
        return (int) ($this->options['scale'] ?? 0);
    }

    /** null = coluna nao ordenavel. */
    public function sortExpression(): ?string
    {
        return $this->sortExpression;
    }

    public function alignEnd(): bool
    {
        return in_array($this->type, self::ALIGN_END, true);
    }

    /** Valor bruto da celula (depois de value(), antes do formato). */
    public function raw(array $row): mixed
    {
        return $this->valueFn !== null ? ($this->valueFn)($row) : ($row[$this->key] ?? null);
    }

    /** Texto da celula, sem escape. null ou vazio vira ''. */
    public function display(array $row): string
    {
        $value = $this->raw($row);

        if ($value === null || $value === '') {
            return '';
        }

        $text = match ($this->type) {
            'date' => Date::format((string) $value),
            'datetime' => LocalTime::fromUtc((string) $value, 'd/m/Y H:i'),
            'money' => MoneyFormat::format((int) $value),
            'decimal' => Number::format((float) $value, $this->scale()),
            'number' => Number::format((int) $value),
            'boolean' => in_array($value, self::TRUE_VALUES, true) ? 'Sim' : 'Não',
            'badge' => (string) ($this->options['map'][(string) $value][0] ?? $value),
            'lgpd' => Lgpd::{$this->options['method']}((string) $value),
            default => (string) $value,
        };

        return $this->maskPattern !== null ? Mask::apply($text, $this->maskPattern) : $text;
    }

    /** Variante do Bootstrap do badge desta linha; null se o valor nao esta no mapa. */
    public function badgeVariant(array $row): ?string
    {
        $value = $this->raw($row);

        return $this->type === 'badge' && $value !== null ? ($this->options['map'][(string) $value][1] ?? null) : null;
    }
}
