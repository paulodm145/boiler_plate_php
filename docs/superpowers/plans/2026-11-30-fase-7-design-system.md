# Fase 7: Design system, plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** a página `/admin/design-system`, só fora de produção, com os tokens, os componentes, um formulário completo de exemplo (máscaras, calendário, regras BR, `data-ajax`, dados convertidos), um formulário clássico, diálogos e toasts e uma listagem paginada, cada seção com o "Como usar".

**Architecture:**
- `RequireDevelopment` (404 em produção).
- `AdminDesignSystemController` (`show`, `submitExample`, `submitClassic`).
- `DesignSystemExampleRequest` e `DesignSystemClassicRequest`.
- A view `admin/design-system.php` com partials em `admin/design-system/`.
- `public/assets/js/design-system.js` via `$extraScripts`.

**Tech Stack:** PHP 8.2, os componentes da fase 6.

**Spec:** `docs/superpowers/specs/2026-11-30-fase-7-design-system-design.md`

## Global Constraints

- A página segue as próprias regras: nonce em todo script, nenhum handler inline, `e()` em tudo, controller sem lógica, máscara em todo campo BR, calendário em toda data, asterisco nos obrigatórios e `old()`.
- Nada é gravado. O arquivo do exemplo é descartado e só o nome, o tipo detectado e o tamanho voltam.
- Os trechos "Como usar" ficam na mesma partial do exemplo.
- Commits atômicos, semânticos, no infinitivo, com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **`APP_ENV` ausente no `.env`:** a página fica disponível (dev), e só `production` a esconde. Teste na Task 1.
2. **Arquivo enviado no exemplo:** nunca vai para o disco além do temporário do PHP, e a resposta não ecoa o caminho temporário. Teste na Task 1.
3. **POST clássico sem JS e com erro:** volta à página com os erros e o `old()`, sem o 422 JSON. Verificação na Task 2.
4. **`quantity` com milhar** (`1.234`): é aceita como 1234, por causa do `prepare()`. Teste na Task 1.
5. **Item de menu em produção:** some. Verificação na Task 2.

---

### Task 1: middleware, requests e controller

**Files:**
- Create: `app/Core/Middleware/RequireDevelopment.php`, `app/Http/Requests/DesignSystemExampleRequest.php`, `app/Http/Requests/DesignSystemClassicRequest.php` (`name` `required|max:60`, `born_on` `required|date_br`), `app/Controllers/AdminDesignSystemController.php`
- Modify: `routes.php`, `app/Core/Icon.php` (ícone `palette` próprio: três barras), `app/Views/admin/partials/sidebar.php` (item só fora de produção)
- Test: `scripts/tests/design_system_test.php`

**Interfaces:**
- `RequireDevelopment::isProduction(): bool` = `Env::get('APP_ENV') === 'production'`; `handle()` → `ErrorPage::notFound()` + HALT em produção, senão `null`.
- `DesignSystemExampleRequest`: as regras da tabela do design.
  - `prepare()` apara os textos e tira os `.` de `quantity`.
  - `transform()` devolve:
    - `born_on` em `Y-m-d`;
    - `credit_cents` (`Input::money`) no lugar de `credit`;
    - `weight` com `Input::decimal($v, 3)`;
    - `quantity` como int;
    - `cnpj` normalizado (`Br\Cnpj::format`);
    - `accepted` como `true`;
    - `attachment` como `['name' => FileName::clean, 'type' => MimeTypes::detect, 'size' => filesize]` ou `null`.
- `AdminDesignSystemController`:
  - `show()`: `ListQuery::fromRequest(['name' => 'name', 'city' => 'city'], 'name')` sobre 30 itens fictícios gerados em memória (nome, cidade, valor). A paginação, a ordenação e a busca são feitas em PHP sobre o array, montando um `Page`. Com `partial=1`, devolve só `admin/design-system/table-results`;
  - `submitExample()`: `JsonResponse::send(['message' => 'Dados válidos. Nada foi gravado.', 'data' => $data])` se `ErrorPage::wantsJson`; senão, `Flash` + `Redirect::to('/admin/design-system#form-example')`;
  - `submitClassic()`: `Flash::success('Formulário clássico válido.')` + `Redirect::to('/admin/design-system#form-classic')`.
- Rotas: `GET /admin/design-system` e `POST /admin/design-system/example|classic` com `[RequireAuth, RequireDevelopment]` (os POST também com `VerifyCsrfToken`).

- [ ] **Step 1: Testes:**
  - `RequireDevelopment` com `APP_ENV=production` → HALT + 404; com `local` e ausente → `null`;
  - `DesignSystemExampleRequest` válido → as conversões acima (com um PNG de 1x1 num `TestFileValidator`-like: use uma subclasse do request que injeta um `Validator` de teste, ou valide o `attachment` ausente e teste o `transform` do arquivo separadamente via um método `protected static fileSummary(array $file)` exposto numa subclasse de teste);
  - `quantity` `1.234` → 1234;
  - inválido → erros em `cnpj` (`12.ABC.345/01DE-36`), `born_on` (`31/02/2026`), `accepted` (ausente) e `plan` (`gold`);
  - `fileSummary` não traz o `tmp_name`.
- [ ] **Step 2: Rodar.** Esperado: falhas.
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Suíte verde.**
- [ ] **Step 5: Commit** `feat(design-system): adicionar rotas, controller e requests de exemplo so para desenvolvimento`.

### Task 2: a página

**Files:**
- Create: `app/Views/admin/design-system.php` e as partials em `app/Views/admin/design-system/`:
  - `nav.php` (âncoras);
  - `tokens.php`;
  - `buttons.php`;
  - `alerts.php` (alertas, resumo de erros de exemplo, badges, estado vazio);
  - `form-example.php` (o formulário completo + o painel `[data-ds-converted]`);
  - `form-classic.php`;
  - `feedback.php` (botões de toast e diálogo + link com `data-confirm`);
  - `table.php` + `table-results.php`;
  - `snippet.php`: um helper que recebe `$code` e mostra `<pre><code>` escapado + o botão `[data-ds-copy]`.
- Create também: `public/assets/js/design-system.js`, com os botões `[data-ds-toast="success|error|info|warning"]` e `[data-ds-dialog="alert|confirm|danger"]`, o `[data-ds-copy]` (`navigator.clipboard.writeText` com toast "Copiado") e, no `ajax:success` do `#ds-example-form`, o preenchimento do `[data-ds-converted]` com `JSON.stringify(data, null, 2)` via `textContent`. O CSS fica em `components.css` (seção "Design system": amostras de cor, grade das seções, painel).

- [ ] **Step 1: Implementar.**
- [ ] **Step 2: Ponta a ponta:**
  - instalação no `app_e2e`, `APP_ENV=local`:
    - `GET /admin/design-system` → 200, todo `<script>` com o nonce e o item no menu;
    - POST AJAX inválido → 422 com `fields`;
    - válido (com um PNG pequeno) → 200 com `data.credit_cents` int, `data.born_on` ISO e `data.attachment.type` `image/png`;
    - POST clássico inválido sem AJAX → 303 e o GET mostra o erro e o `old()`;
    - `?partial=1&q=...` → só a tabela;
  - com `APP_ENV=production` → 404 e o item some do menu;
  - jsdom com os scripts reais: as máscaras foram aplicadas nos campos do exemplo e o painel convertido aparece no `ajax:success`;
  - restaurar o `.env.docker`.
- [ ] **Step 3: Suíte verde.**
- [ ] **Step 4: Commit** `feat(design-system): adicionar a pagina viva com tokens, componentes, formularios e listagem`.

### Task 3: documentação

**Files:** Modify `CLAUDE.md` (seção curta "Design system": abrir `/admin/design-system` antes de montar uma tela, só fora de produção, e como acrescentar uma seção; o checklist do formulário novo aponta para o formulário de exemplo), `docs/componentes-js.md` (aponta para a página) e o roteiro (marcar a Fase 7).

- [ ] **Step 1: Escrever.**
- [ ] **Step 2: Suítes verdes.**
- [ ] **Step 3: Commit** `docs: documentar o design system`.
