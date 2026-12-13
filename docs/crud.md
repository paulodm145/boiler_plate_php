# CRUD com Grid e FormSchema

Regras: **`docs/adr/0004-crud-com-grid-e-formschema.md`**. Estudo completo: `docs/superpowers/specs/2026-12-03-datagrid-e-formularios-design.md`.

A tela de CRUD básico é **descrita uma vez, no Service**, e desenhada por views genéricas em `app/Views/crud/`. O Service diz quais colunas e campos existem; a view decide como aparecem e escapa tudo com `e()`. Tela com regra complexa continua escrita à mão, com as mesmas peças.

> Situação: a **Grid** (listagem) está pronta. O gerador de formulários (`FormSchema`), as consultas AJAX (`/lookups`) e o `CrudController` chegam nas próximas fases.

## Grid (listagem)

### Exemplo completo

```php
// Service
use App\Crud\Grid\{Action, Column, Filter, Grid};

public function grid(): Grid
{
    return Grid::make('/admin/clients')
        ->title('Clientes')
        ->createLink('/admin/clients/create', 'Novo cliente')
        ->columns(
            Column::text('name', 'Nome')->sortable(),
            Column::masked('cnpj', 'CNPJ', Mask::CNPJ),
            Column::money('credit', 'Crédito'),
            Column::badge('status', 'Situação', ['active' => ['Ativo', 'success'], 'blocked' => ['Bloqueado', 'danger']]),
            Column::datetime('created_at', 'Criado em')->sortable(),
        )
        ->search('name', 'cnpj')
        ->filters(
            Filter::select('status', 'Situação', ['active' => 'Ativo', 'blocked' => 'Bloqueado']),
            Filter::dateRange('created_at', 'Criado em')->utc(),
        )
        ->actions(Action::edit('/admin/clients/{uuid}/edit'), Action::delete('/admin/clients/{uuid}/delete'))
        ->defaultSort('name')
        ->exportable('clientes');
}

public function list(ListQuery $list, Grid $grid): Page
{
    return $this->clients->paginate($list, $grid);
}

// Repository
public function paginate(ListQuery $list, Grid $grid): Page
{
    $query = $this->query()->select('uuid', 'name', 'cnpj', 'credit', 'status', 'created_at');

    return $grid->apply($query, $list)->paginate($list, 'id ASC')->map(fn (Client $c) => $c->toArray());
}

// Controller
public function index(): void
{
    $grid = $this->clients->grid();
    $list = $grid->listQuery();

    GridResponse::send($grid, $list, $this->clients->list($list, $grid), $this->shell('Clientes | Admin'));
}
```

`GridResponse::send` responde a página inteira (`crud/index.php`), só a tabela com `?partial=1` (`crud/grid-table.php`, para o `live-grid.js`) ou o arquivo com `?export=csv|xlsx|pdf`. Referência real: `UserService::grid()` e `AdminUserController::index()`.

### Colunas (`Column`)

| Fábrica | Exibe |
|---|---|
| `text($key, $label)` | o texto |
| `date` | `dd/mm/aaaa` (aceita `Y-m-d` e `Y-m-d H:i:s`) |
| `datetime` | `dd/mm/aaaa HH:MM` na hora local (o banco grava UTC) |
| `money` | centavos → `R$ 1.234,56` |
| `decimal($key, $label, $scale = 2)` | `1.234,57` |
| `number` | `1.234` |
| `boolean` | `Sim` / `Não` (aceita `1`, `true`, `t` do PostgreSQL) |
| `badge($key, $label, [valor => [texto, variante]])` | badge do Bootstrap; variante só em `success danger warning info primary secondary light dark` |
| `masked($key, $label, Mask::CPF)` | o valor com máscara |
| `lgpd($key, $label, 'email')` | dado escondido com `App\Helpers\Lgpd` (`cpf cnpj email phone name cep ip`) |

Modificadores (cada um devolve outra instância): `->sortable()` (pela chave) ou `->sortable('c.name')` (coluna com alias), `->value(fn (array $row) => ...)` (calcula o valor antes do formato) e `->mask($pattern)`. `null` vira célula vazia em qualquer tipo. Não existe coluna de HTML livre: toda célula passa por `e()`.

### Ordenação, busca e filtros

- **Ordenação:** só as colunas `->sortable()` entram no `ORDER BY`; `sort` desconhecido cai em `defaultSort()`. Substitui as constantes `SORTABLE`.
- **Busca:** `->search('name', 'cnpj')` gera `(name LIKE :x OR cnpj LIKE :y)` com o LIKE do dialect (ILIKE no PostgreSQL), via `QueryBuilder::whereLikeAny()`. Para busca textual de verdade, use `Search::for()` no repositório.
- **Filtros:** `Filter::select($key, $label, $options)`, `Filter::boolean($key, $label)` (`?key=1|0`) e `Filter::dateRange($key, $label)` (`?key_from=dd/mm/aaaa&key_to=...`, o dia final entra inteiro; `->utc()` para coluna DATETIME em UTC). O terceiro argumento opcional é a coluna, quando difere da chave. Valor fora da lista, array ou data impossível é ignorado, sem erro. As chaves `page per_page sort dir q partial export` são reservadas.

### Ações (`Action`)

`Action::edit($url)`, `Action::link($url, $label)` e `Action::delete($url, $label?, $confirm?)` — esta vira um form POST com CSRF e `data-confirm-danger`. A URL leva placeholders com o identificador público da linha (`{uuid}`, `{slug}`), que precisa estar no `select`. `{id}` é recusado.

### Exportação

`->exportable('clientes', 5000)` liga os links CSV, Excel e PDF. O arquivo respeita busca, filtros e ordenação, leva só as colunas declaradas (nunca o `id`) e no máximo `$maxRows` linhas (padrão 5.000). CSV e PDF levam o texto da tela; o XLSX leva dinheiro em reais, datas como datas e números como números. A proteção contra fórmula das classes de `App\Helpers\Export` vale sempre.

### Consulta em SQL puro

A Grid só desenha. Listagem com joins, agregações ou relatórios monta a consulta à mão com `Paginator::sql($db, $sql, $params, $list, 'id ASC')`; a busca e os filtros dessa consulta ficam no repositório (leia os valores com `$filter->value($list)`).
