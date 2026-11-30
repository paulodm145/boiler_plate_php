# Fase 6: Componentes JavaScript e CSP com nonce (design)

Data: 2026-11-29. Roteiro: `2026-11-27-atualizacao-do-boilerplate-roteiro.md`. Branch: `feature/fase-6-componentes-js`.

## Intenção

Dar aos formulários e às telas do boilerplate um conjunto pequeno de componentes JavaScript **sem dependência** e **sem etapa de build**, todos acionados por atributo HTML (`data-*`):

- máscaras de campo para os formatos brasileiros e máscara customizada;
- calendário próprio, que mostra sempre `dd/mm/aaaa` em qualquer idioma do navegador;
- helper de AJAX sobre o `fetch`;
- formulário enviado por AJAX que pinta os erros do servidor nos campos;
- toasts e alert/confirm sóbrios.

Junto entra o **CSP de scripts com nonce**: o navegador só executa os scripts que o servidor marcou naquela resposta.

## Decisões já tomadas (conversa com o dono)

- Sem dependências, nem para o calendário, nem para os alertas. Fica algo mais sóbrio que o SweetAlert, simples no começo e melhorado com o tempo.
- Máscaras de data, moeda, peso, decimal, inteiro, CPF, **CNPJ alfanumérico**, CEP, telefone e máscara customizada.
- O `input type="date"` nativo sai de cena, porque com o navegador em inglês ele muda para o formato americano.
- Helper de AJAX que abstrai o `fetch`.
- CSP com nonce nesta fase (dono, 2026-11-27).
- Usa o Bootstrap 5.3 que o admin já carrega, só o CSS e as variáveis. *(Decisão do Claude, já registrada no roteiro.)*
- **Todo formulário aplica as máscaras, o calendário e os erros por campo** (regra do dono; vai para o checklist do CLAUDE.md).

## Objetivos

1. **`App` global e auto-inicialização:** `public/assets/js/app/core.js` cria `window.App` e um `App.init(root)`, que liga todos os componentes dentro de `root`. Roda no `DOMContentLoaded` e de novo quando o `live-grid.js` troca a tabela. Cada componente se registra com `App.register(name, initFn)`.
2. **Máscaras** (`masks.js`), por `data-mask`:

   | `data-mask` | Mostra | Observação |
   |---|---|---|
   | `cpf` | `529.982.247-25` | só dígitos |
   | `cnpj` | `12.ABC.345/01DE-35` | **alfanumérico**: 12 posições `A-Z0-9` (maiúscula automática) + 2 dígitos |
   | `cep` | `29100-000` | |
   | `phone` | `(27) 3333-4444` / `(27) 99999-1234` | alterna fixo e celular pela quantidade de dígitos |
   | `date` | `24/11/2026` | só a máscara; o calendário é o `data-datepicker` |
   | `money` | `1.234,56` | digitação da direita para a esquerda (centavos), como em app de banco; `data-mask-prefix="R$ "` opcional |
   | `decimal:N` | `1.234,567` com N casas | `decimal:2` padrão |
   | `weight` | `1.234,567` | = `decimal:3` |
   | `integer` | `1.234` | com separador de milhar, só dígitos |
   | customizada | `data-mask="##.###-AA"` | `#` dígito, `A` letra (vira maiúscula), `X` letra ou dígito, outros caracteres são literais |

   - Funciona ao digitar, ao colar e ao preencher o valor inicial.
   - Mantém o cursor numa posição razoável e não bloqueia apagar.
   - O valor enviado é o **texto formatado**, que é o que o servidor espera: as regras `cpf`/`cnpj`/`date_br`/`money`/`decimal_br`/`weight` e os conversores `Input::money`/`Input::decimal`/`Br\Date::parse` da fase 3 leem esse formato.
   - Sem JS, o campo continua sendo texto livre, e o servidor valida do mesmo jeito.
3. **Calendário** (`datepicker.js`, `data-datepicker` num `<input type="text">`):
   - aplica a máscara `date` ao campo;
   - mostra um popup ao focar ou clicar no ícone, com mês e ano navegáveis, dias da semana em pt-BR começando no domingo e "Hoje";
   - teclado completo: as setas movem o dia, `PageUp`/`PageDown` o mês, `Enter` escolhe e `Esc` fecha;
   - `data-min`/`data-max` (`aaaa-mm-dd`) desabilitam os dias de fora;
   - fecha ao clicar fora;
   - ARIA de `dialog`/`grid`.
   
   **O campo envia `dd/mm/aaaa`,** e o FormRequest usa `date_br` e converte no `transform()`. *(Decisão do Claude: o roteiro falava em campo oculto `aaaa-mm-dd`. Um campo só, no formato que a pessoa vê, funciona sem JS, mantém o `old()` simples e aproveita a regra `date_br` que já existe.)*
4. **HTTP** (`http.js`): `App.http.get|post|put|patch|delete(url, body?, options?)` devolve uma `Promise` de `{status, data, response}`.
   - O corpo vai em JSON, ou como `FormData` se for um `FormData`.
   - Manda `Accept: application/json` e `X-Requested-With`.
   - **Manda o CSRF automático** (`X-CSRF-Token` lido de `<meta name="csrf-token">`, que os layouts passam a ter).
   - Tem timeout (padrão 30 s, com `AbortController`).
   - Uma resposta fora de 2xx rejeita com um `App.HttpError` (`status`, `code`, `message` e `fields`, já no formato único de erro da fase 5).
   - 401 e 419 não têm tratamento automático, quem chama decide.
5. **Formulário AJAX** (`forms.js`, `<form data-ajax>`):
   - envia com `App.http` (FormData, o mesmo método e a mesma action);
   - desabilita o botão de envio durante o envio;
   - **422:** limpa os erros antigos e pinta cada campo de `fields` com `is-invalid` + `invalid-feedback` (o mesmo HTML do `Form::feedback`), põe o foco no primeiro campo com erro e mostra o resumo no topo se o form tiver `[data-form-errors]`;
   - sucesso: se a resposta foi um redirect, navega para a URL final; se veio JSON com `message`, mostra um toast; se veio `redirect`, navega para ele;
   - outros erros: toast de erro com a `message`;
   - eventos `ajax:success` e `ajax:error` no form, para personalizar.
   
   Sem JS, é um formulário normal.
6. **Toasts** (`toast.js`): `App.toast.success|error|info|warning(message, {timeout})`.
   - Ficam empilhados no canto superior direito (no topo, no celular).
   - Somem sozinhos em 5 s, mas o erro fica até ser fechado.
   - Botão de fechar; `role="status"`/`aria-live="polite"` (o erro usa `alert`).
   - Visual sóbrio: cartão branco, borda à esquerda na cor do tipo, ícone pequeno e animação curta.
   - O `Flash` do servidor continua como alerta na página. Com `data-flash-toast` no layout, ele vira toast. *(O padrão do admin é o alerta.)*
7. **Diálogos** (`dialog.js`):
   - `App.dialog.alert(message, {title})` devolve uma `Promise<void>`, e `App.dialog.confirm(message, {title, confirmText, cancelText, danger})` devolve uma `Promise<boolean>`;
   - modal centralizado e simples, com foco preso dentro, `Esc` cancelando, clique fora cancelando e foco devolvido ao elemento de origem;
   - `confirm` com `danger: true` pinta o botão de vermelho;
   - **`data-confirm="Excluir este usuário?"`** num form ou botão pede confirmação antes de enviar. Substitui os `onsubmit="return confirm(...)"`, que o CSP passa a bloquear. `data-confirm-danger` opcional.
8. **CSP com nonce:**
   - `App\Http\Csp::nonce()` gera um nonce aleatório por requisição (128 bits, base64) e a função `csp_nonce()` o expõe nas views;
   - o `SecurityHeaders` passa a enviar, **valendo e não só como relatório**: `script-src 'nonce-<x>' 'strict-dynamic'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'`;
   - todo `<script>` das views (layouts, instalador, `update.php`, o tema do site e o Bootstrap do CDN) ganha `nonce="<?= e(csp_nonce()) ?>"`, e os inline handlers (`on*=`) saem;
   - um teste varre `app/Views` e reprova qualquer `<script` sem `nonce=` e qualquer atributo `on[a-z]+=`.
   
   *(Decisão do Claude: valer desde já, e não ficar só em relatório como no mydaily. O boilerplate é pequeno, todos os scripts estão mapeados e o teste impede regressão. Se o dono preferir começar em Report-Only, é só um cabeçalho.)*
9. **Carregamento:** a partial `app/Views/partials/scripts.php` inclui o Bootstrap (CDN, com nonce) e os `app/*.js` com `defer`, nonce e `Asset::url()`. O admin, o site e as telas de login usam essa partial. O `admin-table.js`, o `live-grid.js` e o `migrate-progress.js` continuam arquivos próprios, carregados só nas telas que os usam, também com nonce. CSS em `public/assets/css/components.css`, usando as variáveis do Bootstrap e do `app.css`.
10. **Aplicar nos formulários existentes:**
    - o formulário de usuário troca o `onsubmit` de excluir por `data-confirm`;
    - o formulário de usuário e o de configurações passam a usar `data-ajax`, com erros por campo sem recarregar a página. O login, o esqueci a senha e o reset continuam como formulário comum, para não mexer no limite de tentativas e na resposta idêntica do "esqueci a senha".
    - configurações: a porta usa `data-mask="integer"` sem milhar (`data-mask-thousands="false"`).
    
    A página de exemplo com todos os componentes é a **fase 7** (design system).

## Não-objetivos

- Validação completa no cliente. O servidor é a fonte da verdade, e o cliente só formata e mostra o que o servidor diz.
- Bibliotecas de terceiros, npm ou bundler em produção.
- Seletor de hora, intervalo de datas e autocomplete. Ficam para depois, quando houver uso.
- Internacionalização (os textos dos componentes são em pt-BR).

## Anti-objetivos

- Componente que não funcione sem JS: o formulário precisa continuar enviando e o servidor validando.
- Máscara que troque o valor de forma que o servidor não entenda. O formato enviado é exatamente o que as regras BR esperam.
- `eval`, `innerHTML` com dado do usuário, ou script inline sem nonce.
- `alert()`/`confirm()` nativos nas telas do sistema.

## Testes

- **JS (lógica pura):**
  - as funções de formatação e de parse (máscaras, CNPJ alfanumérico, dinheiro digitado, decimal, datas, cálculo do mês do calendário) ficam em módulos sem DOM e são testadas com um runner próprio e mínimo em `scripts/js-tests/` (`node scripts/js-tests/run.js`, **rodado num container `node:20-alpine` só no dev**: `docker run --rm -v "$(pwd):/app" -w /app node:20-alpine node scripts/js-tests/run.js`);
  - sem npm e sem pacotes; nada de Node vai para produção. *(Decisão do Claude: lógica de máscara sem teste é exatamente o que quebra; o Docker já está no dev.)*
- **PHP:**
  - `Csp::nonce()`: estável na requisição, 128 bits, base64;
  - `SecurityHeaders`: o cabeçalho com o nonce e `strict-dynamic`;
  - o teste das views sem `<script>` sem nonce e sem `on*=`;
  - o layout tem `<meta name="csrf-token">`.
- **Ponta a ponta (manual, com navegador headless se o ambiente permitir; senão, com `curl` para os cabeçalhos e o HTML):**
  - o CSP está presente e todos os `<script>` da página têm o nonce da resposta;
  - o formulário de usuário com erro, enviado por AJAX, recebe 422 JSON;
  - a exclusão com `data-confirm` funciona.
  
  O comportamento visual e de teclado é verificado na página de exemplo da fase 7.

## Decisões do Claude (confira ao ler)

- O calendário envia `dd/mm/aaaa`, um campo só, e não um oculto `aaaa-mm-dd`.
- O CSP passa a valer já nesta fase, em vez de ficar só em relatório.
- Login, esqueci a senha e reset ficam fora do envio AJAX nesta fase; usuário e configurações ganham AJAX.
- Os testes da lógica JS rodam em Node via Docker, só no dev.
- O `Flash` continua como alerta na página, e vira toast só se o layout pedir.
