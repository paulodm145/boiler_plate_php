# Fase 7: Design system (design)

Data: 2026-11-30. Roteiro: `2026-11-27-atualizacao-do-boilerplate-roteiro.md`. Branch: `feature/fase-7-design-system`, criada a partir da fase 6.

## Intenção

Uma página **viva** no admin que mostra, funcionando, tudo o que o boilerplate oferece para montar telas. Ela é a referência visual e de código para quem cria um formulário ou uma lista num projeto derivado. O dono pediu exemplos de uso das validações, das máscaras e do AJAX nos formulários. Como a tendência é esquecer de aplicar esses recursos, a página também serve de modelo para copiar.

## Decisões já tomadas (dono)

- Design system com exemplos de uso das validações e das máscaras em formulários, e do AJAX nos formulários (2026-11-27).
- Checklist de "formulário novo" no CLAUDE.md. Ele já existe desde as fases 3 e 6, e esta fase aponta para a página.
- Componentes sóbrios e sem dependência (fase 6).

## Objetivos

1. **Página `/admin/design-system`**, com uma navegação lateral por âncoras e as seções:
   - **Tokens:** as cores do `app.css` (`--admin-*` e as do Bootstrap retintadas) como amostras com o nome da variável, mais a tipografia (títulos, texto, texto secundário, `code`) e os espaçamentos usados nas telas;
   - **Botões:** primário, secundário, contorno, perigo, link, tamanhos, desabilitado e com ícone (`Icon::svg`);
   - **Alertas e Flash:** os quatro tipos e o resumo de erros (`form-errors.php`) preenchido;
   - **Badges e estados vazios.**
   - **Formulário completo de exemplo** (o principal):
     - um "Cadastro de cliente" fictício com **todos** os tipos de campo: nome (obrigatório), e-mail, CPF, **CNPJ alfanumérico**, CEP, telefone, data de nascimento (calendário com `data-max` = hoje), valor de crédito (dinheiro com `input-group` "R$"), peso (`weight`), quantidade (`integer`), código no padrão próprio (`data-mask="AA-####"`), select, textarea, checkbox de aceite e um arquivo (PDF ou imagem, tipo pelo conteúdo);
     - usa `data-ajax`, o resumo no topo, cada campo com `Form::invalid`/`Form::feedback`, o asterisco nos obrigatórios e `old()`;
     - o envio vai para um `FormRequest` de exemplo com as regras BR e um `transform()` que converte data → `aaaa-mm-dd`, dinheiro → centavos e peso → string decimal;
     - no sucesso, a resposta mostra **os dados convertidos** num painel ao lado ("o que o Service receberia"), deixando claro o caminho tela → FormRequest → banco;
     - **nada é gravado** e o arquivo é descartado. A página explica isso;
     - sem JavaScript, o mesmo formulário envia normalmente e volta com os erros (o caminho do 303).
   - **Validação sem AJAX:** um formulário pequeno (dois campos) que usa o caminho clássico, ou seja, o 303 de volta com os erros e o `old()`, para mostrar os dois modos.
   - **Diálogos e toasts:** botões que abrem `App.dialog.alert`, `App.dialog.confirm` (normal e de perigo) e cada tipo de toast, e um link com `data-confirm`.
   - **Tabela com listagem:** a tabela com cabeçalho ordenável (`sortLink`), a paginação e o "exibir N", sobre uma lista fictícia em memória (30 itens) paginada com `ListQuery` + `Page`, com `live-grid.js` e busca.
   - **Trechos de código:** cada seção tem um bloco "Como usar" com o HTML ou PHP mínimo, em `<pre><code>`, com botão de copiar (`navigator.clipboard`, com nonce, sem inline handler).
2. **Disponível só em desenvolvimento:** o middleware `RequireDevelopment` devolve 404 quando `APP_ENV=production`, e o item "Design system" só aparece no menu fora de produção. O instalador grava `APP_ENV=production`. Em dev (`.env.docker`), `APP_ENV=local`. *(Decisão do Claude: a página não grava nada, mas é uma vitrine interna. Em produção ela não precisa existir.)*
3. **Documentação:**
   - o CLAUDE.md aponta para a página ("antes de montar uma tela, abra `/admin/design-system`") e o checklist do formulário novo remete ao formulário de exemplo;
   - o `docs/componentes-js.md` aponta para a página;
   - fica escrito como acrescentar um componente novo à página: uma partial por seção, em `app/Views/admin/design-system/`.

## Não-objetivos

- Um design system "de produto", com tema escuro, tokens novos ou biblioteca de componentes PHP. A página mostra o que existe.
- Storybook ou ferramenta externa.
- Gravar o formulário de exemplo ou fazer upload de verdade.
- Tela pública: a página é só do admin logado.

## Anti-objetivos

- Exemplo que não segue as regras que ele mesmo ensina, como script sem nonce, controller com lógica ou campo sem máscara.
- Trecho de código na página que diverge do que a página realmente usa. Os trechos ficam junto do exemplo na mesma partial, para mudarem juntos.

## Peças

- `App\Core\Middleware\RequireDevelopment`: 404 (`ErrorPage::notFound()` + HALT) se `Env::get('APP_ENV') === 'production'`.
- `App\Controllers\AdminDesignSystemController`:
  - `show()`: a página com a lista fictícia paginada (`ListQuery` sobre um array; `partial=1` devolve só a tabela);
  - `submitExample()`: `DesignSystemExampleRequest::validate()` → `JsonResponse::send(['message' => 'Dados válidos (nada foi gravado).', 'data' => $converted])`, ou o 303 de volta quando a requisição não é AJAX;
  - `submitClassic()`: o formulário pequeno, com `Flash` + `Redirect::to()`.
- `App\Http\Requests\DesignSystemExampleRequest`:

  | Campo | Regras |
  |---|---|
  | `name` | `required\|string\|max:120` |
  | `email` | `required\|email` |
  | `cpf` | `nullable\|cpf` |
  | `cnpj` | `nullable\|cnpj` |
  | `cep` | `nullable\|cep` |
  | `phone` | `nullable\|phone` |
  | `born_on` | `required\|date_br` |
  | `credit` | `nullable\|money` |
  | `weight` | `nullable\|weight` |
  | `quantity` | `nullable\|integer\|between:1,100000` |
  | `code` | `nullable\|regex:/^[A-Z]{2}-\d{4}$/` |
  | `plan` | `required\|in:basic,pro,enterprise` |
  | `notes` | `nullable\|string\|max:500` |
  | `accepted` | `required` |
  | `attachment` | `nullable\|file\|mimes:pdf,jpg,png\|max_size:2048` |

  O `transform()` converte o que precisa de conversão e descarta o arquivo, devolvendo só o nome, o tipo detectado e o tamanho.
  
  O campo `quantity` usa a máscara com milhar. Por isso o `prepare()` tira os pontos antes de validar `integer`, e isso também vira exemplo de `prepare()`.
- A view `app/Views/admin/design-system.php` mais as partials por seção em `app/Views/admin/design-system/` (`tokens`, `buttons`, `alerts`, `form-example`, `form-classic`, `feedback`, `table`).
- `public/assets/js/design-system.js` (via `$extraScripts`): mostra o painel "dados convertidos" no `ajax:success` do formulário de exemplo, liga os botões de demonstração de toast e diálogo e o "copiar código".
- As rotas `GET /admin/design-system` e `POST /admin/design-system/example` e `/classic`, com `RequireAuth` e `RequireDevelopment` (POST também com `VerifyCsrfToken`).
- O item no menu lateral (`palette`, ou outro ícone que exista em `Icon`), visível só fora de produção.

## Testes

- **`RequireDevelopment`:** 404 com `APP_ENV=production` e passa com `local`.
- **`DesignSystemExampleRequest`:**
  - dados válidos → `born_on` `aaaa-mm-dd`, `credit` em centavos (int), `weight` string decimal, `quantity` sem pontos;
  - inválidos → erro em `cnpj` alfanumérico errado, em `born_on` `31/02/2026` e em `accepted` ausente.
- **`csp_test`** (que já existe) cobre as views novas.
- **Ponta a ponta com `curl`:**
  - a página responde 200 em `local` e 404 em `production`;
  - o POST AJAX inválido → 422 com `fields`;
  - o válido → 200 com `data` convertida;
  - o POST clássico inválido → 303 de volta e a página mostra os erros e o `old()`;
  - `partial=1` → só a tabela.
- **jsdom:** a página carregada com os scripts reais; máscaras aplicadas nos campos do exemplo; o painel de dados convertidos aparece no `ajax:success`.

## Decisões do Claude (confira ao ler)

- A página fica disponível só fora de produção (`APP_ENV != production`), com 404 em produção.
- O formulário de exemplo não grava nada e mostra os dados convertidos, para ensinar o caminho tela → FormRequest → banco.
- Cada seção é uma partial com o exemplo e o trecho "Como usar" juntos.
- Sem tema escuro nem tokens novos: a página documenta o que existe.
