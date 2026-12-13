<?php

declare(strict_types=1);

use App\Crud\Grid\Action;
use App\Crud\Grid\Column;
use App\Crud\Grid\Grid;
use App\Helpers\Lgpd;
use App\Helpers\Mask;

echo "\nGrid\n";

it('Column formata cada tipo no padrao BR', function (): void {
    assertSame('R$ 1.234,56', Column::money('c', 'C')->display(['c' => 123456]));
    assertSame('24/11/2026', Column::date('d', 'D')->display(['d' => '2026-11-24']));
    assertSame('24/11/2026', Column::date('d', 'D')->display(['d' => '2026-11-24 13:00:00']));
    assertSame('1.234,568', Column::decimal('w', 'W', 3)->display(['w' => '1234.5678']));
    assertSame('1.234', Column::number('n', 'N')->display(['n' => 1234]));
    assertSame('Sim', Column::boolean('b', 'B')->display(['b' => 1]));
    assertSame('Sim', Column::boolean('b', 'B')->display(['b' => true]));
    assertSame('Não', Column::boolean('b', 'B')->display(['b' => false]));
    assertSame('Não', Column::boolean('b', 'B')->display(['b' => '0']));
    assertSame('12.345.678/0001-95', Column::masked('c', 'C', Mask::CNPJ)->display(['c' => '12345678000195']));
    assertSame('12.345.678/0001-95', Column::text('c', 'C')->mask(Mask::CNPJ)->display(['c' => '12345678000195']));
    assertSame(Lgpd::email('ana@x.com'), Column::lgpd('e', 'E', 'email')->display(['e' => 'ana@x.com']));
    assertSame('Ativo', Column::badge('s', 'S', ['active' => ['Ativo', 'success']])->display(['s' => 'active']));
    assertSame('success', Column::badge('s', 'S', ['active' => ['Ativo', 'success']])->badgeVariant(['s' => 'active']));
    assertSame(null, Column::badge('s', 'S', ['active' => ['Ativo', 'success']])->badgeVariant(['s' => 'other']));
    assertSame('other', Column::badge('s', 'S', ['active' => ['Ativo', 'success']])->display(['s' => 'other']));
    assertSame('ANA', Column::text('n', 'N')->value(fn (array $r) => strtoupper($r['n']))->display(['n' => 'ana']));
});

it('Column datetime converte de UTC para a hora local', function (): void {
    $expected = \App\Helpers\LocalTime::fromUtc('2026-11-24 13:05:00', 'd/m/Y H:i');
    assertSame($expected, Column::datetime('d', 'D')->display(['d' => '2026-11-24 13:05:00']));
});

it('Column com valor null vira texto vazio em todo tipo', function (): void {
    $columns = [
        Column::text('x', 'X'), Column::money('x', 'X'), Column::date('x', 'X'), Column::datetime('x', 'X'),
        Column::decimal('x', 'X'), Column::number('x', 'X'), Column::boolean('x', 'X'), Column::masked('x', 'X', Mask::CPF),
        Column::badge('x', 'X', ['a' => ['A', 'info']]), Column::lgpd('x', 'X', 'cpf'),
    ];

    foreach ($columns as $column) {
        assertSame('', $column->display(['x' => null]), $column->type());
        assertSame('', $column->display([]), $column->type());
    }
});

it('Column ordenavel usa a chave ou a expressao dada e alinha numeros a direita', function (): void {
    assertSame(null, Column::text('name', 'Nome')->sortExpression());
    assertSame('name', Column::text('name', 'Nome')->sortable()->sortExpression());
    assertSame('c.name', Column::text('name', 'Nome')->sortable('c.name')->sortExpression());
    assertTrue(Column::money('c', 'C')->alignEnd());
    assertFalse(Column::text('c', 'C')->alignEnd());
});

it('Column e imutavel: modificador devolve outra instancia', function (): void {
    $column = Column::text('name', 'Nome');
    $column->sortable();
    assertSame(null, $column->sortExpression());
});

it('Column recusa variante de badge, metodo lgpd e expressao de ordenacao fora da lista', function (): void {
    assertThrowsClass(InvalidArgumentException::class, fn () => Column::badge('s', 'S', ['a' => ['A', 'x" onclick="']]));
    assertThrowsClass(InvalidArgumentException::class, fn () => Column::lgpd('s', 'S', 'system'));
    assertThrowsClass(InvalidArgumentException::class, fn () => Column::text('s', 'S')->sortable('name; DROP TABLE x'));
});

it('Action troca o placeholder pelo identificador publico e recusa {id}', function (): void {
    assertSame('/admin/clients/a%2Fb/edit', Action::edit('/admin/clients/{uuid}/edit')->url(['uuid' => 'a/b']));
    assertSame('link', Action::edit('/x/{uuid}')->kind());
    assertSame('Editar', Action::edit('/x/{uuid}')->label());
    assertSame('delete', Action::delete('/x/{uuid}/delete')->kind());
    assertTrue(Action::delete('/x/{uuid}/delete')->confirm() !== null);
    assertSame(null, Action::link('/x/{slug}', 'Ver')->confirm());
    assertThrowsClass(InvalidArgumentException::class, fn () => Action::edit('/admin/clients/{id}/edit'));
    assertThrowsClass(LogicException::class, fn () => Action::edit('/x/{uuid}')->url(['name' => 'sem uuid']));
});

class GridProbe extends \App\Core\Model
{
    protected $table = 'grid_probe';
    protected $fillable = ['uuid', 'name', 'status', 'active', 'credit', 'created_at'];
}

function probeGrid(): \App\Crud\Grid\Grid
{
    return \App\Crud\Grid\Grid::make('/admin/probe')
        ->title('Sondas')
        ->createLink('/admin/probe/create', 'Nova sonda')
        ->columns(
            Column::text('name', 'Nome')->sortable(),
            Column::badge('status', 'Situação', ['active' => ['Ativo', 'success'], 'blocked' => ['Bloqueado', 'danger']]),
            Column::boolean('active', 'Ativo'),
            Column::money('credit', 'Crédito'),
            Column::date('created_at', 'Criado em')->sortable(),
        )
        ->search('name')
        ->filters(
            \App\Crud\Grid\Filter::select('status', 'Situação', ['active' => 'Ativo', 'blocked' => 'Bloqueado']),
            \App\Crud\Grid\Filter::boolean('active', 'Ativo'),
            \App\Crud\Grid\Filter::dateRange('created_at', 'Criado em'),
        )
        ->actions(Action::edit('/admin/probe/{uuid}/edit'), Action::delete('/admin/probe/{uuid}/delete'))
        ->defaultSort('name')
        ->exportable('sondas');
}

function gridProbeDb(): \App\Database\Database
{
    $db = testDatabase();
    $db->execute('DROP TABLE IF EXISTS grid_probe');
    fixtureExec($db, 'CREATE TABLE grid_probe (id INT AUTO_INCREMENT PRIMARY KEY, uuid VARCHAR(36), name VARCHAR(60), status VARCHAR(20), active TINYINT(1), credit INT, created_at DATETIME)');
    $rows = [['Ana', 'active', 1], ['ANAstácia', 'blocked', 0], ['Bruno', 'active', 1], ['100% Certo', 'active', 1], ['Carla', 'blocked', 0], ['Diego', 'active', 1]];

    foreach ($rows as $index => [$name, $status, $active]) {
        $db->execute('INSERT INTO grid_probe (uuid, name, status, active, credit, created_at) VALUES (:uuid, :name, :status, :active, :credit, :created)', [
            'uuid' => 'u-' . ($index + 1), 'name' => $name, 'status' => $status, 'active' => $active,
            'credit' => 1000 * ($index + 1), 'created' => sprintf('2026-11-%02d 10:00:00', $index + 1),
        ]);
    }

    return $db;
}

it('ListQuery::param le o valor bruto e forExport volta para a pagina 1 sem paginar', function (): void {
    $list = \App\Http\ListQuery::fromRequest(['name' => 'name'], 'name', 'asc', 25, ['status' => 'active', 'page' => '4']);
    assertSame('active', $list->param('status'));
    assertSame(null, $list->param('missing'));
    $export = $list->forExport(5000);
    assertSame(1, $export->page());
    assertSame(5000, $export->perPage());
    assertSame('active', $export->param('status'));
});

it('sortable vem das colunas e sort desconhecido cai no padrao', function (): void {
    $grid = probeGrid();
    assertSame(['name' => 'name', 'created_at' => 'created_at'], $grid->sortable());
    assertSame('name', $grid->listQuery(['sort' => 'status'])->sortKey());
    assertSame('created_at', $grid->listQuery(['sort' => 'created_at'])->sortKey());
});

it('filtros por allowlist ignoram valor invalido, array e data impossivel', function (): void {
    $grid = probeGrid();
    [$status, $active, $created] = $grid->filterList();
    assertSame(null, $status->value($grid->listQuery(['status' => 'hacked'])));
    assertSame(null, $status->value($grid->listQuery(['status' => ['active']])));
    assertSame('active', $status->value($grid->listQuery(['status' => 'active'])));
    assertSame(null, $active->value($grid->listQuery(['active' => 'yes'])));
    assertSame('0', $active->value($grid->listQuery(['active' => '0'])));
    assertSame(null, $created->value($grid->listQuery(['created_at_from' => '31/02/2026'])));
    assertSame(['from' => '2026-11-02', 'to' => null], $created->value($grid->listQuery(['created_at_from' => '02/11/2026'])));
    assertSame(['created_at_from', 'created_at_to'], $created->params());
    assertThrowsClass(InvalidArgumentException::class, fn () => \App\Crud\Grid\Filter::select('sort', 'S', []));
    assertThrowsClass(InvalidArgumentException::class, fn () => \App\Crud\Grid\Grid::make('/x')->search('name OR 1=1'));
});

it('export so com exportable e formato conhecido, e lista de exportacao sem paginar', function (): void {
    $plain = \App\Crud\Grid\Grid::make('/x')->columns(Column::text('n', 'N')->sortable())->defaultSort('n');
    assertSame(null, $plain->exportFormat($plain->listQuery(['export' => 'csv'])));
    assertSame(25, $plain->listQuery(['export' => 'csv'])->perPage());
    $grid = probeGrid();
    assertSame(null, $grid->exportFormat($grid->listQuery(['export' => 'exe'])));
    assertSame(null, $grid->exportFormat($grid->listQuery(['export' => ['csv']])));
    $list = $grid->listQuery(['export' => 'csv', 'page' => '3']);
    assertSame('csv', $grid->exportFormat($list));
    assertSame(1, $list->page());
    assertSame(5000, $list->perPage());
});

it('apply busca sem diferenciar caixa e combina filtros (banco)', function (): void {
    $db = gridProbeDb();
    $grid = probeGrid();
    assertSame(2, $grid->apply(GridProbe::on($db), $grid->listQuery(['q' => 'ana']))->count());
    assertSame(1, $grid->apply(GridProbe::on($db), $grid->listQuery(['q' => 'ana', 'status' => 'active']))->count());
    assertSame(1, $grid->apply(GridProbe::on($db), $grid->listQuery(['q' => '100%']))->count());
    assertSame(4, $grid->apply(GridProbe::on($db), $grid->listQuery(['active' => '1']))->count());
    assertSame(2, $grid->apply(GridProbe::on($db), $grid->listQuery(['active' => '0']))->count());
    assertSame(6, $grid->apply(GridProbe::on($db), $grid->listQuery(['status' => 'hacked']))->count());
    $page = $grid->apply(GridProbe::on($db)->select('uuid', 'name'), $grid->listQuery(['q' => 'ana']))->paginate($grid->listQuery([]), 'id ASC');
    assertSame(2, $page->total);
});

it('dateRange inclui o dia final inteiro (banco)', function (): void {
    $db = gridProbeDb();
    $grid = probeGrid();
    assertSame(3, $grid->apply(GridProbe::on($db), $grid->listQuery(['created_at_from' => '02/11/2026', 'created_at_to' => '04/11/2026']))->count());
    assertSame(2, $grid->apply(GridProbe::on($db), $grid->listQuery(['created_at_to' => '02/11/2026']))->count());
});

it('exportacao usa as colunas formatadas e protege formula', function (): void {
    $rows = [['id' => 9, 'uuid' => 'u1', 'name' => '=HYPERLINK("x")', 'status' => 'active', 'active' => 1, 'credit' => 123456, 'created_at' => '2026-11-02 10:00:00']];
    $csv = \App\Crud\Grid\GridExport::build(probeGrid(), 'csv', $rows)->toString();
    assertContains('Nome', $csv);
    assertContains("'=HYPERLINK", $csv);
    assertContains('R$ 1.234,56', $csv);
    assertContains('Ativo', $csv);
    assertContains('02/11/2026', $csv);
    assertFalse(str_contains($csv, 'u1'), 'so as colunas declaradas vao para o arquivo');
    assertTrue(\App\Crud\Grid\GridExport::build(probeGrid(), 'xlsx', $rows) instanceof \App\Helpers\Export\XlsxExport);
    assertTrue(str_starts_with(\App\Crud\Grid\GridExport::build(probeGrid(), 'pdf', $rows)->toString(), '%PDF'));
    assertThrowsClass(InvalidArgumentException::class, fn () => \App\Crud\Grid\GridExport::build(probeGrid(), 'exe', $rows));
});

it('exportacao xlsx leva dinheiro em reais e data como data', function (): void {
    $rows = [['name' => 'Ana', 'status' => 'active', 'active' => 1, 'credit' => 123456, 'created_at' => '2026-11-02']];
    $xlsx = \App\Crud\Grid\GridExport::xlsxRows(probeGrid(), $rows);
    assertSame([['Ana', 'Ativo', 'Sim', 1234.56, '2026-11-02']], $xlsx);
    assertSame([3 => 'money', 4 => 'date'], \App\Crud\Grid\GridExport::xlsxTypes(probeGrid()));
});

it('GridResponse escolhe export, partial ou page', function (): void {
    $grid = probeGrid();
    assertSame('export', \App\Crud\Grid\GridResponse::mode($grid, $grid->listQuery(['export' => 'csv', 'partial' => '1'])));
    assertSame('partial', \App\Crud\Grid\GridResponse::mode($grid, $grid->listQuery(['partial' => '1'])));
    assertSame('page', \App\Crud\Grid\GridResponse::mode($grid, $grid->listQuery(['export' => 'exe'])));
    assertSame('page', \App\Crud\Grid\GridResponse::mode($grid, $grid->listQuery([])));
});

it('grid-table escapa celulas, desenha acoes e nao leva id interno', function (): void {
    $grid = probeGrid();
    $page = new \App\Database\Page([['id' => 77, 'uuid' => 'u-1', 'name' => '<script>alert(1)</script>', 'status' => 'active', 'active' => 1, 'credit' => 0, 'created_at' => null]], 1, 1, 25);
    $html = \App\Core\View::capture('crud/grid-table', ['grid' => $grid, 'list' => $grid->listQuery([]), 'page' => $page]);
    assertContains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    assertFalse(str_contains($html, '<script>alert'));
    assertContains('href="/admin/probe/u-1/edit"', $html);
    assertContains('action="/admin/probe/u-1/delete"', $html);
    assertContains('data-confirm-danger', $html);
    assertContains('name="_csrf"', $html);
    assertContains('badge text-bg-success', $html);
    assertContains('aria-sort', $html);
    assertFalse(str_contains($html, '/77/'));
});

it('grid-table sem linhas mostra a mensagem vazia', function (): void {
    $grid = probeGrid()->emptyMessage('Nenhuma sonda.');
    $html = \App\Core\View::capture('crud/grid-table', ['grid' => $grid, 'list' => $grid->listQuery([]), 'page' => new \App\Database\Page([], 0, 1, 25)]);
    assertContains('colspan="6"', $html);
    assertContains('Nenhuma sonda.', $html);
});

it('grid desenha busca, filtros com valor atual e links de exportacao', function (): void {
    $grid = probeGrid();
    $list = $grid->listQuery(['q' => '"><b>', 'status' => 'blocked', 'created_at_from' => '02/11/2026']);
    $html = \App\Core\View::capture('crud/grid', ['grid' => $grid, 'list' => $list, 'page' => new \App\Database\Page([], 0, 1, 25)]);
    assertContains('data-live-grid', $html);
    assertContains('data-grid-filters', $html);
    assertContains('value="&quot;&gt;&lt;b&gt;"', $html);
    assertContains('<option value="blocked" selected>', $html);
    assertContains('name="created_at_from"', $html);
    assertContains('data-datepicker', $html);
    assertContains('value="02/11/2026"', $html);
    assertContains('export=xlsx', $html);
    assertContains('data-grid-results', $html);
});

it('links de exportacao sao marcados para o live-grid levar a busca atual', function (): void {
    $grid = probeGrid();
    $html = \App\Core\View::capture('crud/grid', ['grid' => $grid, 'list' => $grid->listQuery([]), 'page' => new \App\Database\Page([], 0, 1, 25)]);
    assertSame(3, substr_count($html, 'data-grid-export'));
});

it('grid sem coluna ordenavel pagina sem quebrar o SQL (banco)', function (): void {
    $db = gridProbeDb();
    $grid = \App\Crud\Grid\Grid::make('/x')->columns(Column::text('name', 'Nome'))->search('name');
    $list = $grid->listQuery(['q' => 'ana', 'sort' => 'name']);
    $page = $grid->apply(GridProbe::on($db)->select('uuid', 'name'), $list)->paginate($list, 'id ASC');
    assertSame(2, $page->total);
    assertSame('Ana', $page->items[0]->toArray()['name']);
    $sql = \App\Database\Paginator::sql($db, 'SELECT name FROM grid_probe', [], $list);
    assertSame(6, $sql->total);
});

it('defaultSort fora das colunas ordenaveis e erro de quem montou', function (): void {
    assertThrowsClass(InvalidArgumentException::class, fn () => Grid::make('/x')->columns(Column::text('n', 'N')->sortable())->defaultSort('bogus')->listQuery([]));
});
