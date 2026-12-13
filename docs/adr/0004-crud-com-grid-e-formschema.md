# ADR 0004: CRUD básico com Grid e FormSchema

- **Status:** aceito (2026-12-13)
- **Data:** 2026-12-13
- **Escopo:** telas de CRUD básico do painel (listagem, criação, edição e exclusão de um registro). Não cobre telas com regra de negócio complexa, wizards, formulários de vários passos e relatórios, que continuam escritos à mão com as mesmas peças (`FormRequest`, `ListQuery`, partials do design system).
- **Detalhe de implementação:** `docs/crud.md` e `docs/superpowers/specs/2026-12-03-datagrid-e-formularios-design.md`.

## Contexto

Uma tela de CRUD exige hoje escrever à mão a tabela (cada `<th>` ordenável, cada célula formatada, ações, "nenhum registro"), o formulário de filtros, cada campo do formulário com label, `*`, `old()`, `Form::invalid`, `Form::feedback`, máscara e calendário, as regras do `FormRequest` repetindo os mesmos campos e o mapa `SORTABLE` do repositório repetindo as colunas. É muito código repetido, e cada repetição é uma chance de esquecer o escape, a máscara ou o CSRF.

## Decisão

A tela é **descrita uma vez, no Service**, com objetos de definição em `App\Crud`: `Grid` (colunas, busca, filtros, ações, exportação) e `FormSchema` (campos, layout, regras e conversão). Views genéricas em `app/Views/crud/` desenham tabela e formulário com a marcação do design system. O Controller só repassa: lê a requisição, chama o Service e escolhe a resposta (`GridResponse`, `Redirect::to`).

```php
public function grid(): Grid
{
    return Grid::make('/admin/clients')
        ->columns(Column::text('name', 'Nome')->sortable(), Column::money('credit', 'Crédito'))
        ->search('name')
        ->actions(Action::edit('/admin/clients/{uuid}/edit'))
        ->exportable('clientes');
}
```

### Regras imutáveis

1. **CRUD básico usa `Grid` e `FormSchema`.** Tela com regra complexa continua escrita à mão, com as mesmas peças de antes.
2. **A definição é dado imutável montado no Service**, sem HTML e sem superglobais (`$_GET`, `$_POST`, sessão). O Service diz *quais* colunas e campos existem; a view decide *como* aparecem.
3. **Tudo escapado com `e()`.** As views genéricas escapam toda célula e todo valor de campo. Não existe coluna nem campo de HTML livre; o escape de válvula é `Field::custom()`, que desenha uma partial do projeto, responsável pelo próprio escape.
4. **Allowlist em toda entrada.** `ORDER BY` só das colunas declaradas ordenáveis; filtros só com valores declarados; consultas AJAX (`/lookups/{name}`) só com nomes registrados. Valor inválido cai no padrão, sem erro.
5. **Nenhum id interno** em URL de ação, formulário ou resposta de consulta. O placeholder `{id}` numa ação é recusado.
6. **Tudo funciona sem JavaScript.** `live-grid.js`, combo dependente e busca de CEP só aceleram.
7. **Exportação só por `App\Helpers\Export`** (proteção contra fórmula sempre ligada), respeitando busca, filtros e ordenação, com limite de linhas.

## Consequências

- O mapa `SORTABLE` some das telas que usam `Grid`: vem das colunas `->sortable()`.
- As regras de validação e a conversão BR → banco saem da mesma definição dos campos; o `FormRequest` só acrescenta o que for específico.
- Uma tela que precise de algo que a definição não cobre sobrescreve um método, usa `Field::custom()` ou volta a ser escrita à mão. A definição não cresce para cobrir todo caso.
