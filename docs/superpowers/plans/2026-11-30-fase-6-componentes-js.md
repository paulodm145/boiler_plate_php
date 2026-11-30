# Fase 6: Componentes JS e CSP com nonce, plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** CSP de scripts com nonce valendo, e os componentes JS sem dependência (máscaras, calendário, http, formulário AJAX, toasts, diálogos) aplicados aos formulários do admin.

**Architecture:**
- **Lógica pura:** formatação, parse e calendário ficam em `public/assets/js/app/format.js`, um módulo UMD que funciona no navegador (`window.AppFormat`) e no Node (`module.exports`), testado em `scripts/js-tests/` com Node via Docker, só no dev.
- **Componentes de DOM:** ficam em `public/assets/js/app/{core,masks,datepicker,http,toast,dialog,forms}.js`, ligados por `data-*` e registrados em `window.App`.
- **Carregamento:** pela partial `app/Views/partials/scripts.php`, com `defer` e o nonce.

**Tech Stack:** JS ES2017 do navegador, sem build; PHP 8.2; Node 20 em Docker só para os testes de JS.

**Spec:** `docs/superpowers/specs/2026-11-29-fase-6-componentes-js-design.md`

## Global Constraints

- Sem dependência JS e sem npm. Usa o Bootstrap 5.3 (o CSS dele e o bundle já carregado) e as variáveis de `app.css`.
- Todo `<script>` em `app/Views` tem `nonce="<?= e(csp_nonce()) ?>"`. Nenhum atributo `on*=` nas views.
- Sem `innerHTML` com texto vindo do usuário ou do servidor. Usa `textContent` e cria os elementos.
- O valor enviado pelos campos com máscara é o texto formatado que as regras BR do servidor aceitam (`cpf`, `cnpj`, `date_br`, `money`, `decimal_br`, `weight`).
- Textos dos componentes em pt-BR, código em inglês e ASCII.
- Commits atômicos, semânticos, no infinitivo, com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Suíte PHP: `docker compose exec -T --user www-data app php scripts/test_install.php`. Testes JS: `docker run --rm -v "$(pwd):/app" -w /app node:20-alpine node scripts/js-tests/run.js`.

## Review Focus

1. **CNPJ colado com letras minúsculas e pontuação** (`12.abc.345/01de-35`) vira `12.ABC.345/01DE-35`, e um dígito verificador digitado como letra é descartado. Teste JS na Task 2.
2. **Dinheiro colado no formato brasileiro** (`1.234,56`) **ou com ponto decimal** (`1234.56`) mostra `1.234,56`, nunca `123.456,00`. Teste JS na Task 2.
3. **Data impossível digitada** (`31/02/2026`): o calendário não a seleciona, o campo mantém o texto e o servidor recusa com `date_br`. Teste JS na Task 2.
4. **Resposta 422 de um `data-ajax` com campo que não existe no form**: entra no resumo, sem quebrar. Verificação na Task 4.
5. **Página com script inline sem nonce, ou com `onclick=`**: o teste da suíte reprova. Task 1.

---

### Task 1: CSP com nonce e marcação das views

**Files:**
- Create: `app/Http/Csp.php` (`nonce(): string`, 16 bytes `random_bytes` em base64, estável na requisição, e `reset()` para teste), `app/Views/partials/scripts.php` (Bootstrap bundle CDN + `app/*.js`; recebe `$extraScripts` opcional, uma lista de caminhos de `public/assets/js`), `scripts/tests/csp_test.php`
- Modify:
  - `app/functions.php`: `csp_nonce(): string`;
  - `app/Http/SecurityHeaders.php`: a CSP passa a ser `script-src 'nonce-<n>' 'strict-dynamic'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'`; `headersFor(bool $https, string $nonce)`;
  - `app/Views/admin/partials/head.php`, `app/Views/partials/site-top.php`, `app/Views/install/layout.php` e os heads das telas de auth: `<meta name="csrf-token" content="<?= e(\App\Core\Csrf::token()) ?>">` (exceto o instalador, que não usa CSRF), e nonce nos scripts inline;
  - `shell-bottom.php` e `site-bottom.php` passam a usar a partial `scripts.php`;
  - `update.php`, `users.php`, `install/migrate.php` e `install/database.php`: nonce nos `<script>`;
  - `user-form.php`: `onsubmit` → `data-confirm`;
  - `scripts/tests/security_headers_test.php`: ajustar o "sem CSP de scripts nesta fase".

- [ ] **Step 1: Testes** (`csp_test.php`):
  - o nonce é estável, tem 128 bits e é base64 (`/^[A-Za-z0-9+\/]{22}==$/`);
  - `headersFor(false, 'abc')['Content-Security-Policy']` contém `script-src 'nonce-abc' 'strict-dynamic'`;
  - toda view em `app/Views` não tem `<script` sem `nonce=` (regex por tag) nem atributo `\son[a-z]+\s*=`;
  - `admin/partials/head.php` contém `name="csrf-token"`.
- [ ] **Step 2: Rodar.** Esperado: falhas.
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Suíte verde. `curl` (app instalado no `app_e2e`):** o cabeçalho CSP de `/admin/login` tem um nonce e todos os `<script` do HTML têm `nonce="<o mesmo>"`.
- [ ] **Step 5: Commit** `feat(seguranca): adicionar CSP de scripts com nonce e marcar todos os scripts das views`.

### Task 2: lógica pura (`format.js`) e runner de testes JS

**Files:** Create `public/assets/js/app/format.js`, `scripts/js-tests/run.js` (um runner mínimo com `test(name, fn)` e `equal(actual, expected)`, que carrega os `*.test.js` da pasta e sai com código 1 se algo falhar) e `scripts/js-tests/format.test.js`.

**Interfaces (`AppFormat`):**
- `digits(s): string` e `alnumUpper(s): string`;
- `pattern(value, mask): string`: tokens `#` dígito, `A` letra maiúscula, `X` letra ou dígito maiúsculo, outros literais; para no primeiro caractere de entrada que faltar;
- `cpf(v)`, `cep(v)`, `phone(v)` (10 dígitos `(##) ####-####`, 11 `(##) #####-####`) e `date(v)` (`##/##/####`);
- `cnpj(v)`: as 12 primeiras posições aceitam `[A-Z0-9]` em maiúscula e as 2 últimas só dígitos, formatado `XX.XXX.XXX/XXXX-##`;
- `money(v, decimals = 2)`: do texto digitado ou colado → `1.234,56`. Se o texto já tem vírgula decimal ou ponto decimal com no máximo `decimals` casas, mantém o valor (`1234.56` → `1.234,56`); senão, trata os dígitos como centavos (`123456` → `1.234,56`). Vazio → `''`;
- `decimal(v, places)`: quem digita controla a vírgula; milhar automático na parte inteira; casas cortadas em `places`. Ex.: `1234,5678` com 3 → `1.234,567`;
- `integer(v, thousands = true)`;
- `parseDateBr(s): {y, m, d} | null` (valida com o calendário real) e `formatDateBr(y, m, d)`;
- `monthGrid(y, m): Array<Array<{y, m, d, outside}>>`: 6 semanas, começando no domingo;
- `isoFromBr(s)`/`brFromIso(s)`.

- [ ] **Step 1: Testes** (`format.test.js`):
  - cada máscara com um valor completo, um parcial e um colado com lixo;
  - CNPJ `12.abc.345/01de-35` → `12.ABC.345/01DE-35`;
  - CNPJ com letra nas duas últimas posições é ignorado;
  - money `1.234,56` → `1.234,56`, `1234.56` → `1.234,56`, `123456` → `1.234,56`, `5` → `0,05`;
  - decimal `1234,5678` com 3 → `1.234,567`;
  - `parseDateBr('31/02/2026') === null`, e `29/02/2028` é válido;
  - `monthGrid(2026, 11)[0][0]` é `{y: 2026, m: 11, d: 1}`, porque 1/11/2026 é domingo;
  - `pattern('12ab', '##.AA')` → `12.AB`.
- [ ] **Step 2: Rodar o runner.** Esperado: falhas.
- [ ] **Step 3: Implementar `format.js`.**
- [ ] **Step 4: Runner verde.**
- [ ] **Step 5: Commit** `feat(js): adicionar a logica de mascaras e datas com testes em Node`.

### Task 3: núcleo, máscaras e calendário

**Files:** Create `public/assets/js/app/{core,masks,datepicker}.js` e `public/assets/css/components.css` (incluído no `head.php` do admin e no `site-top.php`). Modify `public/assets/js/live-grid.js` (chamar `window.App && App.init(results)` depois de trocar a tabela).

**Interfaces:**
- `App.register(name, fn(root))`, `App.init(root = document)` (idempotente: marca os elementos já ligados com `data-app-bound`) e `App.csrfToken()`;
- `masks.js` liga `[data-mask]`: o valor `cpf|cnpj|cep|phone|date|money|decimal:N|weight|integer`, ou um padrão com `#`/`A`/`X`; `data-mask-thousands="false"` para inteiros sem milhar; `data-mask-prefix`. Formata no `input` e no `paste`, mantendo o cursor no fim do trecho digitado, e formata o valor inicial;
- `datepicker.js` liga `[data-datepicker]`:
  - aplica a máscara `date` e põe um botão de calendário ao lado;
  - popup `role="dialog"` com `aria-label` do mês e grade `role="grid"`;
  - navegação por mês e ano, "Hoje" e "Limpar";
  - teclado: setas, PageUp/PageDown, Home/End, Enter e Esc;
  - `data-min`/`data-max` em `aaaa-mm-dd`;
  - fecha ao clicar fora e, ao escolher, dispara `change` no campo.

- [ ] **Step 1: Implementar.**
- [ ] **Step 2: Verificar num navegador headless** (`docker run --rm ... mcr.microsoft.com/playwright` se disponível; senão, registrar no ledger como verificado só por leitura + testes da lógica):
  - digitar nos campos aplica a máscara;
  - o calendário abre e escolhe uma data.
- [ ] **Step 3: Suíte PHP e runner JS verdes.**
- [ ] **Step 4: Commit** `feat(js): adicionar nucleo App, mascaras por data-mask e calendario proprio`.

### Task 4: http, formulário AJAX, toasts e diálogos, e a aplicação nos formulários

**Files:**
- Create: `public/assets/js/app/{http,toast,dialog,forms}.js`
- Modify:
  - `components.css`;
  - `app/Views/admin/user-form.php` (`data-ajax`, `data-form-errors` no resumo, `data-confirm` + `data-confirm-danger` no excluir);
  - `app/Views/admin/settings.php` (`data-ajax`; porta com `data-mask="integer" data-mask-thousands="false"`);
  - `app/Views/admin/partials/form-errors.php` (um container `data-form-errors` sempre presente, oculto quando vazio, para o JS preencher).

**Interfaces:**
- `App.http.request(method, url, body, options)` e os atalhos `get/post/put/patch/delete`. Devolve `{status, data, response}`; fora de 2xx, rejeita com `App.HttpError {status, code, message, fields, data}`. Headers: `Accept: application/json`, `X-Requested-With: XMLHttpRequest` e `X-CSRF-Token`. Corpo objeto → JSON; `FormData` vai como está. Timeout padrão de 30 s;
- `App.toast.show(type, message, {timeout})` e `success/error/info/warning`;
- `App.dialog.alert(message, {title})` → `Promise<void>`; `App.dialog.confirm(message, {title, confirmText = 'Confirmar', cancelText = 'Cancelar', danger})` → `Promise<boolean>`. `[data-confirm]` num form (no submit) ou num botão ou link (no clique) pede a confirmação; ao confirmar, refaz a ação sem perguntar de novo;
- `forms.js` liga `form[data-ajax]`:
  - no submit, envia `FormData` por `App.http.request(form.method || 'POST', form.action)`;
  - desabilita os `[type=submit]` durante o envio;
  - **422:** limpa e pinta `is-invalid` + `.invalid-feedback`, cria o feedback se faltar, põe o foco no primeiro campo e preenche `[data-form-errors]` com todas as mensagens (inclusive as de campos que não estão no form);
  - **2xx com `response.redirected`:** `location = response.url`;
  - **2xx com JSON `redirect`:** navega; com `message`, mostra um toast;
  - **outro erro:** toast de erro;
  - dispara `ajax:success` e `ajax:error`.
- Servidor: nenhuma mudança. O POST de usuário já responde 303, que o `fetch` segue, ou 422 JSON quando `Accept: application/json`.

- [ ] **Step 1: Implementar.**
- [ ] **Step 2: Ponta a ponta:**
  - `curl -H 'Accept: application/json' -H 'X-Requested-With: XMLHttpRequest'` num POST inválido de usuário → 422 com `fields`;
  - um POST válido → 303 (o `fetch` segue);
  - headless, se disponível: erro pintado no campo sem recarregar, o confirm de excluir aparece e o toast de sucesso aparece.
- [ ] **Step 3: Suítes verdes.**
- [ ] **Step 4: Commit** `feat(js): adicionar http, formulario AJAX, toasts e dialogos e aplicar no admin`.

### Task 5: documentação

**Files:** Create `docs/componentes-js.md` (cada componente com o atributo ou a chamada, um exemplo e as regras: o que o servidor recebe e como funciona sem JS; mais o CSP e o nonce: como incluir um script novo). Modify `CLAUDE.md` (seções "Frontend components" e "CSP"; checklist do formulário novo com as máscaras e o calendário; comando dos testes JS) e o roteiro (marcar a Fase 6).

- [ ] **Step 1: Escrever.**
- [ ] **Step 2: Suítes verdes.**
- [ ] **Step 3: Commit** `docs: documentar os componentes JS e o CSP com nonce`.
