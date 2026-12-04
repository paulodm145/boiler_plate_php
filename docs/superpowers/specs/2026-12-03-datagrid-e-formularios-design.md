# Estudo: DataGrid e gerador de formulários para CRUD

Status: **aprovado em 2026-12-04** com as recomendações da seção 7 e com o cliente HTTP da seção 10. Data do estudo: 2026-12-03.

## 1. Objetivo

Acelerar telas de CRUD básico. Uma tela hoje (veja `AdminUserController`, `users.php`, `users-table.php` e `user-form.php`) exige escrever à mão:

- a tabela, com o `<th>` ordenável de cada coluna, a formatação de cada célula, as ações e a mensagem "nenhum registro";
- o formulário de filtros e o tamanho da página;
- cada campo do formulário, com label, `*` de obrigatório, `old()`, `Form::invalid`, `Form::feedback`, máscara e calendário;
- as regras de validação no `FormRequest`, repetindo os mesmos campos;
- o `SORTABLE` no repositório, repetindo as colunas.

A proposta é **descrever a tela uma vez, no Service**, e deixar que views genéricas desenhem tabela e formulário com a mesma marcação do design system. O Controller só repassa.

### Metas
- Grid com ordenação, busca, filtros, paginação, ações, troca ao vivo (`live-grid.js`) e exportação (CSV/XLSX/PDF), tudo a partir da definição das colunas.
- Formulário a partir da definição dos campos, cumprindo sozinho o checklist de formulário do `CLAUDE.md`: resumo de erros, erro por campo, `*`, `old()`, CSRF, `novalidate`, `data-ajax`, máscaras, calendário e `data-confirm` no excluir.
- Campos com AJAX: **combo dependente** (estado → cidade) e **busca de CEP** que preenche os outros campos.
- A mesma definição gera as **regras de validação** e a **conversão** (`transform`), para não repetir os campos.

### Fora do escopo
- Telas com regra de negócio complexa, wizards, formulários com vários passos e relatórios. Essas telas continuam escritas à mão, com as mesmas peças de hoje.
- Gerador de código (scaffolding) por linha de comando: fica para uma fase posterior.
- Edição inline na grid e arrastar para reordenar.

### O que seria um fracasso
- Uma "linguagem" de configuração tão grande que fica mais difícil que escrever o HTML.
- HTML vindo do Service: o Service descreve, nunca desenha.
- Funcionar só com JavaScript. A regra do projeto continua valendo: sem JS, tudo funciona.
- Qualquer caminho de XSS: célula ou campo sem escape.

## 2. Encaixe nas camadas

| Camada | Papel |
|---|---|
| **Service** | Monta a **definição** (`Grid`, `FormSchema`): objetos de dados, sem HTML e sem `$_GET`. Continua dono das regras de negócio e devolve `ServiceResult`. |
| **Controller** | Pede a definição ao Service, lê a requisição (`ListQuery`, `FormRequest`) e escolhe a resposta: a página, o pedaço da tabela (`?partial=1`), o arquivo exportado ou um redirect. |
| **FormRequest** | Pode usar as regras geradas pela definição (`$schema->rules()`) e acrescentar as suas. |
| **Repository** | Recebe a `ListQuery` (ordenação já restrita às colunas declaradas) e pagina com o QueryBuilder (`Page`). |
| **View** | Partials genéricas `crud/grid.php` e `crud/form.php` desenham com a marcação do design system e escapam tudo com `e()`. |

A definição é **declarativa e imutável** (como `ListQuery` e `Page`). Por isso pode morar no Service sem misturar camadas: o Service diz *quais* colunas e campos existem; a view decide *como* aparecem.

## 3. DataGrid

### Uso

```php
// app/Services/Client/ClientService.php
public function grid(): Grid
{
    return Grid::make('/admin/clients')
        ->columns(
            Column::text('name', 'Nome')->sortable(),
            Column::text('cnpj', 'CNPJ')->mask(Mask::CNPJ),
            Column::date('created_at', 'Criado em')->sortable(),
            Column::money('credit', 'Crédito'),                       // centavos -> R$ 1.234,56
            Column::badge('status', 'Situação', ['active' => ['Ativo', 'success'], 'blocked' => ['Bloqueado', 'danger']]),
        )
        ->search('name', 'cnpj')                                      // colunas da busca q=
        ->filters(Filter::select('status', 'Situação', ['active' => 'Ativo', 'blocked' => 'Bloqueado']))
        ->actions(Action::edit('/admin/clients/{uuid}/edit'), Action::delete('/admin/clients/{uuid}/delete'))
        ->defaultSort('name')
        ->exportable('clientes');                                     // ?export=csv|xlsx|pdf
}

public function list(ListQuery $list): Page
{
    return $this->clients->paginate($list, $this->grid());
}

// Controller
public function index(): void
{
    $grid = $this->clients->grid();
    $list = $grid->listQuery();                                       // ListQuery::fromRequest com o mapa das colunas sortable
    GridResponse::send($grid, $list, $this->clients->list($list), $this->shell('Clientes'));
}
```

`GridResponse::send` escolhe a página inteira, só a tabela (`?partial=1`) ou o arquivo de exportação (`?export=`).

### Peças

- **`Column`**: tipos `text`, `date`, `datetime`, `money`, `decimal`, `number`, `boolean`, `badge`, `mask` (CPF/CNPJ/CEP/telefone) e `lgpd` (`Lgpd::email`, `Lgpd::cpf` na exibição). Cada tipo usa os helpers que já existem (`DateFormat`, `MoneyFormat`, `Number`, `Mask`, `Lgpd`). `->value(fn (array $row) => ...)` calcula a célula, que **sempre** passa por `e()`: não existe coluna de HTML livre.
- **Ordenação:** `->sortable()` vira o mapa da `ListQuery` (substitui as constantes `SORTABLE`). Coluna fora do mapa nunca chega ao `ORDER BY`, como hoje.
- **Busca:** `->search('name', 'cnpj')` gera um `WHERE (name LIKE :q_0 OR cnpj LIKE :q_1)` pelo dialect (um placeholder por ocorrência, ILIKE no PostgreSQL). Grid que precisa de busca textual de verdade usa `Search::for()` (já existe) no repositório.
- **Filtros:** `Filter::select`, `Filter::boolean` e `Filter::dateRange`, todos lidos por allowlist. Viram `where()` no QueryBuilder.
- **Ações:** `Action::edit`, `Action::delete` (form POST com CSRF e `data-confirm-danger`) e `Action::link`. O `{uuid}` é trocado pelo identificador público da linha: o id interno nunca vai para a URL.
- **Repositório:** recebe a `ListQuery` e a `Grid`, e aplica busca e filtros com um apoio único (`$grid->apply($query, $list)`) sobre o QueryBuilder. Consulta complexa continua em SQL puro com `Paginator::sql`; a grid só desenha.
- **Exportação:** as mesmas colunas viram cabeçalho e linhas de `CsvExport`, `XlsxExport` e `PdfExport` (já existem, com proteção contra fórmula). A exportação respeita busca, filtros e ordenação, e tem um limite de linhas configurável.
- **View:** `crud/grid.php` (filtros, page-size e `data-live-grid`) e `crud/grid-table.php` (o pedaço trocado pelo `live-grid.js`), com a paginação existente.

## 4. Gerador de formulários

### Uso

```php
// Service
public function form(?array $client = null): FormSchema
{
    return FormSchema::make($client === null ? '/admin/clients' : '/admin/clients/' . $client['uuid'] . '/edit')
        ->fill($client ?? [])
        ->fields(
            Field::text('name', 'Nome')->required()->max(120)->col(8),
            Field::cnpj('cnpj', 'CNPJ')->required()->unique('clients', 'cnpj', $client['uuid'] ?? null)->col(4),
            Field::email('email', 'E-mail')->required()->max(180)->col(6),
            Field::phone('phone', 'Telefone')->col(6),
            Field::money('credit', 'Limite de crédito')->col(4),
            Field::date('born_on', 'Fundação')->max(gmdate('Y-m-d'))->col(4),
            Field::select('status', 'Situação', ['active' => 'Ativo', 'blocked' => 'Bloqueado'])->required()->col(4),
            Field::textarea('notes', 'Observações')->max(2000),
        )
        ->section('Endereço', ...Address::fields())                  // CEP + estado/cidade, seção 5
        ->deleteAction($client === null ? null : '/admin/clients/' . $client['uuid'] . '/delete');
}

// FormRequest
final class StoreClientRequest extends FormRequest
{
    public function rules(): array { return app(ClientService::class)->form()->rules(); }
    protected function transform(array $data): array { return FormSchema::convert($data, app(ClientService::class)->form()); }
}
```

### O que a definição gera

| A partir de | Gera |
|---|---|
| `Field::money('credit')` | `data-mask="money"`, regra `money` e conversão `Input::money()` (centavos) |
| `Field::date('born_on')->max(...)` | `data-datepicker data-max`, regra `date_br` + `before`, conversão `Br\Date::parse()` |
| `Field::cnpj('cnpj')->unique(...)` | `data-mask="cnpj"`, regras `cnpj` e `unique:clients,cnpj,<uuid>,uuid` |
| `->required()` | `*` vermelho no label e regra `required` |
| `->col(6)` | `col-md-6` dentro de `.row g-3` |

Tipos: `text`, `email`, `password` (+ `confirmed`), `textarea`, `select`, `radio`, `checkbox`, `switch`, `hidden`, `date`, `money`, `decimal:N`, `weight`, `integer`, `cpf`, `cnpj`, `cep`, `phone`, `file` (`mimes`/`max_size` por conteúdo, como hoje) e os campos com AJAX da seção 5.

### Garantias da view `crud/form.php`
- Faz o checklist inteiro do `CLAUDE.md` sem que o desenvolvedor lembre: resumo de erros dentro do `<form>`, `Form::invalid` e `Form::feedback` por campo, `old()` (nunca para senha), CSRF, `novalidate`, `data-ajax`, botões Cancelar/Salvar e o form de excluir separado com `data-confirm-danger`.
- O valor exibido passa pelo formato BR: data `dd/mm/aaaa` e dinheiro `1.234,56` a partir de centavos.
- **Escape de válvula:** `Field::custom('nome', 'partial/do/projeto')` desenha uma partial própria dentro do mesmo layout, para o campo que o gerador não cobre. A tela não precisa ser abandonada por causa de um campo.

## 5. Campos com AJAX

As duas necessidades têm o mesmo formato: **um campo muda → o servidor responde JSON → outros campos mudam**. A proposta é um endpoint de consultas e dois componentes JS pequenos, no padrão de `public/assets/js/app/` (atributos `data-*`, `App.http`, `App.el`, sem `innerHTML`).

### 5.1 Endpoint de consultas (`/lookups/{name}`)

```php
// app/lookups.php (mesmo formato de routes.php / schedule.php)
return function (Lookups $lookups): void {
    $lookups->options('cities', fn (array $p) => (new CityRepository())->options((string) ($p['state'] ?? '')));
    $lookups->options('clients', fn (array $p) => (new ClientRepository())->searchOptions((string) ($p['q'] ?? '')));
};
```

- **Rota única:** `GET /lookups/{name}`, atrás de `RequireAuth`. O `{name}` só aceita nomes registrados (allowlist); o resto é 404.
- **Resposta:** sempre `{"data": [{"value": "...", "label": "..."}]}`, com no máximo N itens e sem id interno.
- **Proteções:** rate limit por usuário e `Cache::remember` opcional por consulta (estados e cidades quase nunca mudam).

### 5.2 Combo dependente (estado → cidade)

```php
Field::select('state', 'UF', $states->options())->required()->col(3),
Field::select('city_ibge', 'Cidade')->dependsOn('state', 'cities')->required()->col(9),
```

- **HTML gerado:** `<select data-depends-on="state" data-lookup="cities">`. Ao mudar a UF, o `dependent-select.js` chama `/lookups/cities?state=SP`, troca as opções (com `App.el`), limpa a cidade anterior, mostra "Carregando…" e desabilita o campo durante a busca.
- **Sem JS:** o servidor já desenha as cidades da UF atual (registro editado ou `old()`). Se a pessoa trocar a UF, o envio falha na validação ("escolha a cidade") e a página volta com as cidades da UF nova. Funciona em dois passos.
- **Validação:** `exists:cities,ibge_code` **mais** a regra de que a cidade pertence à UF escolhida. Essa segunda é uma regra com contexto e vai no `FormRequest`; o gerador oferece `->dependsOn()` já com essa checagem.
- **Dados:** tabelas `states` (27) e `cities` (5.570, com o código IBGE), com Models, preenchidas por migration a partir da lista oficial do IBGE. Funcionam offline e sem API externa na hora do cadastro. *Decisão sua; ver seção 7.*

### 5.3 Busca de CEP que preenche os outros campos

```php
...Address::fields()   // atalho do boilerplate para o bloco abaixo

Field::cep('zip_code', 'CEP')->lookupAddress([            // campo do form => dado do CEP
    'street' => 'street', 'district' => 'district', 'state' => 'state', 'city_ibge' => 'city_ibge',
])->col(3),
Field::text('street', 'Logradouro')->col(9),
Field::text('number', 'Número')->col(3),
Field::text('district', 'Bairro')->col(5),
Field::select('state', 'UF', ...)->col(4),
Field::select('city_ibge', 'Cidade')->dependsOn('state', 'cities')->col(8),
```

- **No navegador** (`cep-lookup.js`): com os 8 dígitos completos, chama `/lookups/cep?cep=29100000`, preenche os campos mapeados, ajusta a UF, espera a cidade carregar no combo dependente e seleciona pelo código IBGE. Depois põe o foco em "Número". CEP inexistente mostra um aviso no campo, sem toast. Quem digitou algo à mão antes da resposta não tem o texto sobrescrito.
- **No servidor**, um proxy, e não o navegador direto na ViaCEP:
  - `App\Services\Address\CepService` consulta a ViaCEP e cai para a BrasilAPI se a primeira falhar (cURL com timeout de 3 s).
  - Devolve um formato único: `street`, `district`, `city`, `city_ibge`, `state`.
  - Guarda a resposta em `Cache` por 30 dias e tem rate limit.
  - **Por que proxy:** a troca de provedor fica num lugar só; o CEP não vai do navegador do usuário para terceiros; a CSP pode ganhar `connect-src 'self'` sem quebrar nada; e o cache evita bater na API a cada digitação.
- **Sem JS ou com a API fora do ar:** os campos ficam editáveis e a pessoa digita. O CEP nunca é obrigatório para conseguir salvar.

### 5.4 Busca remota (fase 2)

`Field::remote('client_uuid', 'Cliente')->lookup('clients')` é um campo de texto com sugestões, para escolher entre milhares de registros. Usa o mesmo `/lookups/{name}?q=` e o mesmo formato de resposta. Fica para depois do combo dependente e do CEP.

## 6. Controller de CRUD (opcional, o maior acelerador)

Com Grid, FormSchema e Service padronizados, um CRUD básico cabe numa base pequena:

```php
final class AdminClientController extends CrudController
{
    protected string $title = 'Clientes';
    protected string $basePath = '/admin/clients';

    public function __construct(ClientService $service) { parent::__construct($service); }
    protected function storeRequest(): array { return StoreClientRequest::validate(); }
    protected function updateRequest(string $uuid): array { return (new UpdateClientRequest($uuid))->validated(); }
}
```

- **O Service implementa `CrudService`:** `grid()`, `form(?array)`, `list()`, `find()`, `create()`, `update()` e `delete()`, cada um devolvendo `ServiceResult`.
- **`CrudController`** cuida de `index`, `create`, `store`, `edit`, `update` e `delete`, além de 404, `Flash`, `Redirect::to` e `ValidationException` para os códigos de falha.
- **Rotas:** `$router->crud('/admin/clients', AdminClientController::class, [RequireAuth::class])` registra as seis rotas com `VerifyCsrfToken` nos POST.
- Quem precisar de algo diferente sobrescreve um método ou não usa a base.

## 7. Decisões (aprovadas em 2026-12-04)

1. **Estados e cidades:** tabelas `states`/`cities` do IBGE no core do boilerplate, preenchidas por migration, sem API externa.
2. **Fonte do CEP:** proxy no servidor (ViaCEP com reserva na BrasilAPI e cache), feito sobre o cliente HTTP da seção 10.
3. **Validação a partir do formulário:** a definição gera regras e conversão; o `FormRequest` só acrescenta o que for específico.
4. **Exemplo de referência:** o CRUD de clientes (branch `teste/crud-clientes`) é refeito com as ferramentas novas.
5. **`CrudController` + `$router->crud()`:** entram, na última fase.

## 8. Chamadas que fiz (corrija se discordar)

- Namespaces `App\Crud\Grid\*`, `App\Crud\Form\*` e `App\Crud\Lookup\*`; views em `app/Views/crud/`; JS em `public/assets/js/app/dependent-select.js` e `cep-lookup.js`; guia em `docs/crud.md`; nova seção no `/admin/design-system`.
- Um **ADR 0004** antes do código (o 0002 virou o de armazenamento e o 0003 é o do cliente HTTP), porque a regra "CRUD básico usa Grid e FormSchema" restringe código futuro (`CLAUDE.md`, "Architecture decision records").
- Testes só do que é lógica nova: geração de regras e conversão, mapa de ordenação e allowlist de filtros, endpoint de lookup (allowlist e formato), proxy de CEP com transporte falso (sem rede), escape das células e da exportação. Os helpers simples continuam sem teste.

## 9. Fases sugeridas

0. Cliente HTTP (seção 10) + ADR 0003.
1. ADR 0004 + Grid (colunas, ordenação, busca, filtros, ações, partial e exportação).
2. FormSchema (campos, layout, regras e conversão geradas, `crud/form.php`).
3. Lookups: endpoint, combo dependente, estados/cidades e CEP com proxy.
4. `CrudController` + `$router->crud()` + exemplo de referência + `docs/crud.md` + seção no design system.

Cada fase é um PR, com a suíte nos dois bancos e o exemplo funcionando em `curl` e no navegador.

## 10. Cliente HTTP (fase 0, pedido em 2026-12-04)

Toda requisição HTTP de saída passa a usar uma ferramenta só, que esconde o `curl` nativo. A base já existe desde o armazenamento em nuvem (`App\Http\Client`: `HttpClient` com nova tentativa, `CurlTransport`, `FakeTransport`), mas é de baixo nível: quem chama monta um `HttpRequest` à mão. A fase 0 acrescenta:

- **Fachada `Http` com construtor fluente** (`PendingRequest`, imutável), no estilo do Laravel:

  ```php
  $response = Http::timeout(3)->acceptJson()->get('https://viacep.com.br/ws/' . $cep . '/json/');
  $response = Http::baseUrl('https://api.exemplo.com')->withToken($token)->post('/v1/pedidos', ['total' => 1000]);   // corpo JSON
  Http::asForm()->post($url, ['grant_type' => 'refresh_token']);                                                      // x-www-form-urlencoded
  $response->successful(); $response->json('data.0.name'); $response->throw();                                       // HttpResponseException em 4xx/5xx
  ```

- **Configuração** em `config/http.php` (`HTTP_TIMEOUT`, `HTTP_CONNECT_TIMEOUT`, `HTTP_RETRIES`, `HTTP_USER_AGENT`), com timeout por requisição.
- **Um transporte por processo:** `HttpClient` sem transporte explícito usa o da fachada, então `Http::fake()` intercepta também S3, Google Drive e o proxy de CEP. `Http::fake()` aceita fila de respostas, callable ou mapa `padrão de URL => resposta`, e o fake ganha `assertSent()`, `assertSentCount()` e `assertNothingSent()`.
- **Regra imutável (ADR 0003):** fora de `CurlTransport`, nenhum `curl_*`, `fsockopen`, `stream_socket_client` ou `file_get_contents`/`fopen` com URL `http(s)` em `app/`, `config/`, `public/`, `routes.php`, `schedule.php` e `scripts/*.php`. Um teste da suíte falha se aparecer. `allow_url_fopen = Off` no PHP do Docker, como reforço.
- TLS sempre verificado (sem opção de desligar), timeout sempre, sem seguir redirect, log sem query string, cabeçalhos ou corpo.
