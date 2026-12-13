<?php

namespace App\Crud\Grid;

use App\Core\QueryBuilder;
use App\Helpers\Br\Date;
use App\Helpers\DateOnly;
use App\Helpers\LocalTime;
use App\Http\ListQuery;
use InvalidArgumentException;

/**
 * Filtro da Grid, lido da query string por allowlist: valor fora da lista,
 * array no lugar de texto ou data impossivel e ignorado, sem erro.
 *
 *     Filter::select('status', 'Situacao', ['active' => 'Ativo', 'blocked' => 'Bloqueado']);
 *     Filter::boolean('active', 'Ativo');                       // ?active=1|0
 *     Filter::dateRange('born_on', 'Nascimento');               // ?born_on_from=dd/mm/aaaa&born_on_to=...
 *     Filter::dateRange('created_at', 'Criado em')->utc();      // coluna DATETIME gravada em UTC
 */
final class Filter
{
    /** Parametros da listagem que um filtro nao pode usar. */
    public const RESERVED = ['page', 'per_page', 'sort', 'dir', 'q', 'partial', 'export'];

    private const COLUMN = '/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/';

    private bool $utc = false;

    private function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly string $type,
        private readonly array $options = [],
        private readonly ?string $column = null
    ) {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $key) !== 1 || in_array($key, self::RESERVED, true)) {
            throw new InvalidArgumentException("Filter: chave invalida ou reservada '{$key}'");
        }

        if (preg_match(self::COLUMN, $this->column()) !== 1) {
            throw new InvalidArgumentException("Filter('{$key}'): coluna invalida '{$this->column()}'");
        }
    }

    /** @param array<string, string> $options valor => texto */
    public static function select(string $key, string $label, array $options, ?string $column = null): self
    {
        return new self($key, $label, 'select', $options, $column);
    }

    public static function boolean(string $key, string $label, ?string $column = null): self
    {
        return new self($key, $label, 'boolean', ['1' => 'Sim', '0' => 'Não'], $column);
    }

    public static function dateRange(string $key, string $label, ?string $column = null): self
    {
        return new self($key, $label, 'dateRange', [], $column);
    }

    /** A coluna guarda data e hora em UTC: os limites do dia local sao convertidos. */
    public function utc(): self
    {
        $clone = clone $this;
        $clone->utc = true;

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

    /** select|boolean|dateRange */
    public function type(): string
    {
        return $this->type;
    }

    /** @return array<string, string> */
    public function options(): array
    {
        return $this->options;
    }

    /** Coluna filtrada (a chave, se nenhuma foi dada). */
    public function column(): string
    {
        return $this->column ?? $this->key;
    }

    /** Nomes dos parametros da query string. */
    public function params(): array
    {
        return $this->type === 'dateRange' ? [$this->key . '_from', $this->key . '_to'] : [$this->key];
    }

    /**
     * Valor valido do pedido ou null. dateRange devolve ['from' => 'Y-m-d'|null, 'to' => 'Y-m-d'|null].
     */
    public function value(ListQuery $list): mixed
    {
        if ($this->type === 'dateRange') {
            $range = ['from' => self::date($list->param($this->key . '_from')), 'to' => self::date($list->param($this->key . '_to'))];

            return $range['from'] === null && $range['to'] === null ? null : $range;
        }

        $value = $list->param($this->key);

        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $value = (string) $value;

        return array_key_exists($value, $this->options) ? $value : null;
    }

    /** O texto que o formulario de filtros mostra no parametro $param (dd/mm/aaaa para datas). */
    public function inputValue(ListQuery $list, string $param): string
    {
        $value = $list->param($param);

        return is_string($value) ? $value : '';
    }

    public function apply(QueryBuilder $query, ListQuery $list): void
    {
        $value = $this->value($list);

        if ($value === null) {
            return;
        }

        if ($this->type !== 'dateRange') {
            $query->where($this->column(), (string) $value);

            return;
        }

        if ($value['from'] !== null) {
            $query->where($this->column(), '>=', $this->bound($value['from']));
        }

        if ($value['to'] !== null) {
            $query->where($this->column(), '<', $this->bound(DateOnly::shift($value['to'], 1)));
        }
    }

    /** Inicio do dia, em UTC se a coluna e UTC. */
    private function bound(string $day): string
    {
        return $this->utc ? (string) LocalTime::toUtc($day . ' 00:00') : $day . ' 00:00:00';
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Date::parse($value) : null;
    }
}
