<?php

namespace App\Crud\Grid;

use App\Core\QueryBuilder;
use App\Http\ListQuery;
use InvalidArgumentException;

/**
 * Definicao de uma listagem de CRUD (ADR 0004): colunas, busca, filtros,
 * acoes e exportacao, montada no Service. Imutavel e sem HTML: quem desenha
 * sao as views crud/*.php, e quem responde e GridResponse. Guia: docs/crud.md.
 *
 *     Grid::make('/admin/clients')
 *         ->title('Clientes')->createLink('/admin/clients/create', 'Novo cliente')
 *         ->columns(Column::text('name', 'Nome')->sortable(), Column::money('credit', 'Credito'))
 *         ->search('name', 'cnpj')
 *         ->filters(Filter::select('status', 'Situacao', ['active' => 'Ativo']))
 *         ->actions(Action::edit('/admin/clients/{uuid}/edit'))
 *         ->defaultSort('name')
 *         ->exportable('clientes');
 */
final class Grid
{
    public const EXPORT_FORMATS = ['csv', 'xlsx', 'pdf'];

    private const COLUMN = '/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/';

    private string $title = '';
    private ?string $createUrl = null;
    private ?string $createLabel = null;

    /** @var list<Column> */
    private array $columns = [];

    /** @var list<Filter> */
    private array $filters = [];

    /** @var list<Action> */
    private array $actions = [];

    /** @var list<string> */
    private array $searchColumns = [];

    private ?string $defaultSort = null;
    private string $defaultDir = 'asc';
    private string $emptyText = 'Nenhum registro encontrado.';
    private ?string $fileName = null;
    private int $maxExportRows = 5000;

    private function __construct(private readonly string $basePath)
    {
    }

    public static function make(string $basePath): self
    {
        return new self($basePath);
    }

    public function title(string $title): self
    {
        return $this->with(fn (self $grid) => $grid->title = $title);
    }

    public function createLink(string $url, string $label): self
    {
        return $this->with(function (self $grid) use ($url, $label): void {
            $grid->createUrl = $url;
            $grid->createLabel = $label;
        });
    }

    public function columns(Column ...$columns): self
    {
        return $this->with(fn (self $grid) => $grid->columns = array_values($columns));
    }

    /** Colunas da busca ?q= (coluna ou alias.coluna). */
    public function search(string ...$columns): self
    {
        foreach ($columns as $column) {
            if (preg_match(self::COLUMN, $column) !== 1) {
                throw new InvalidArgumentException("Grid->search(): coluna invalida '{$column}'");
            }
        }

        return $this->with(fn (self $grid) => $grid->searchColumns = array_values($columns));
    }

    public function filters(Filter ...$filters): self
    {
        return $this->with(fn (self $grid) => $grid->filters = array_values($filters));
    }

    public function actions(Action ...$actions): self
    {
        return $this->with(fn (self $grid) => $grid->actions = array_values($actions));
    }

    /** $key: chave de uma coluna ->sortable(). */
    public function defaultSort(string $key, string $dir = 'asc'): self
    {
        return $this->with(function (self $grid) use ($key, $dir): void {
            $grid->defaultSort = $key;
            $grid->defaultDir = strtolower($dir) === 'desc' ? 'desc' : 'asc';
        });
    }

    public function emptyMessage(string $text): self
    {
        return $this->with(fn (self $grid) => $grid->emptyText = $text);
    }

    /** Liga ?export=csv|xlsx|pdf, com no maximo $maxRows linhas por arquivo. */
    public function exportable(string $fileName, int $maxRows = 5000): self
    {
        return $this->with(function (self $grid) use ($fileName, $maxRows): void {
            $grid->fileName = $fileName;
            $grid->maxExportRows = max(1, $maxRows);
        });
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    public function heading(): string
    {
        return $this->title;
    }

    public function createUrl(): ?string
    {
        return $this->createUrl;
    }

    public function createLabel(): ?string
    {
        return $this->createLabel;
    }

    /** @return list<Column> */
    public function columnList(): array
    {
        return $this->columns;
    }

    /** @return list<Filter> */
    public function filterList(): array
    {
        return $this->filters;
    }

    /** @return list<Action> */
    public function actionList(): array
    {
        return $this->actions;
    }

    /** @return list<string> */
    public function searchColumns(): array
    {
        return $this->searchColumns;
    }

    public function emptyText(): string
    {
        return $this->emptyText;
    }

    /** Nome do arquivo exportado; null = grid sem exportacao. */
    public function fileName(): ?string
    {
        return $this->fileName;
    }

    public function maxExportRows(): int
    {
        return $this->maxExportRows;
    }

    /** @return array<string, string> chave publica => expressao SQL, so das colunas ->sortable() */
    public function sortable(): array
    {
        $map = [];

        foreach ($this->columns as $column) {
            if ($column->sortExpression() !== null) {
                $map[$column->key()] = $column->sortExpression();
            }
        }

        return $map;
    }

    /** Parametros saneados do pedido; com ?export= valido, sem paginar (ate maxExportRows). */
    public function listQuery(?array $query = null): ListQuery
    {
        $sortable = $this->sortable();
        $default = $this->defaultSort ?? (string) array_key_first($sortable);

        if ($default !== '' && !isset($sortable[$default])) {
            throw new InvalidArgumentException("Grid->defaultSort('{$default}'): a coluna precisa ser ->sortable()");
        }
        $list = ListQuery::fromRequest($sortable, $default, $this->defaultDir, 25, $query);

        return $this->exportFormat($list) !== null ? $list->forExport($this->maxExportRows) : $list;
    }

    /** csv|xlsx|pdf pedido em ?export=, ou null (grid sem exportacao ou formato desconhecido). */
    public function exportFormat(ListQuery $list): ?string
    {
        $format = $list->param('export');

        return $this->fileName !== null && is_string($format) && in_array($format, self::EXPORT_FORMATS, true) ? $format : null;
    }

    /** Aplica a busca ?q= e os filtros sobre a consulta do repositorio. */
    public function apply(QueryBuilder $query, ListQuery $list): QueryBuilder
    {
        if ($this->searchColumns !== [] && $list->search() !== '') {
            $query->whereLikeAny($this->searchColumns, '%' . $list->search() . '%');
        }

        foreach ($this->filters as $filter) {
            $filter->apply($query, $list);
        }

        return $query;
    }

    private function with(callable $change): self
    {
        $clone = clone $this;
        $change($clone);

        return $clone;
    }
}
