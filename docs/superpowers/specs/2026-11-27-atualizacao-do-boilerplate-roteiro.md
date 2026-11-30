# Atualização do boilerplate — roteiro

Data: 2026-11-27. Status: **roteiro aprovado em conversa; cada fase ainda passa por design próprio antes de ser construída.**

## Por que

O mydaily e o lorencine (`~/Projetos/mydaily`, `~/Projetos/lorencine/sistema`) nasceram deste boilerplate e precisaram desenvolver peças que faltavam aqui: helpers, exportação padronizada, API, Services, e-mail com classes próprias, upload seguro, paginação e correções estruturais. O objetivo é trazer essas peças de volta, para que o próximo projeto comece com elas.

## Decisões já tomadas

- O boilerplate passa para **PHP 8.2**. A restrição a PHP 7.2 sai do CLAUDE.md.
- O **QueryBuilder/Model/Relations** daqui continuam, mas **queries complexas usam SQL puro**.
- **Controllers só recebem e validam a request. A lógica fica nos Services**, que devolvem `ServiceResult`. Repositories só fazem SQL.
- A validação segue o estilo do **FormRequest do Laravel**: regras declarativas por pipe, erros por campo, `old()` e `validated()`. Na API, a falha responde 422 em JSON.
- **Erros nos formulários:** os que já existem mantêm o resumo no topo, como no mydaily. Os formulários novos marcam em vermelho os campos com erro e mostram embaixo de cada um o que falta.
- O CNPJ é sempre **alfanumérico** (IN RFB 2.229/2024): 12 posições `A-Z0-9` mais 2 dígitos verificadores, guardado como texto. Vale para o PHP e para o JS.
- Os componentes JS não têm dependência e usam só o Bootstrap 5.3 que o admin já carrega (CSS e variáveis). Começam simples e evoluem com o tempo. *(Decisão do Claude.)*
- **Todo formulário aplica máscaras, calendário e erros por campo.** Isso vira regra no CLAUDE.md e item de checklist, porque a tendência é esquecer.

## Fases (nesta ordem)

Cada fase segue o mesmo caminho: design, plano, branch própria, TDD, suíte verde no PHP 8.2 e CLAUDE.md atualizado no mesmo merge.

### Fase 1 — Base e correções
- [x] Docker em PHP 8.2 (tomando como base o `Dockerfile`/compose do lorencine), mantendo as portas 8002/3308.
- [x] **`Csrf` + `VerifyCsrfToken`**, que estão faltando hoje: o `routes.php` usa a classe e o login quebra com erro fatal. Origem: mydaily, via lorencine `892f129`. O `migrate-progress.js` passa a enviar `X-CSRF-Token`.
- [x] `.htaccess` da raiz bloqueando `lib/`, `docs/`, `docker/`, `routes.php`, arquivos ocultos e `*.md` (lorencine `faebe28`).
- [x] SMTP pelo `.env` (`SMTP_*`), com precedência campo a campo sobre a tela de Configurações (lorencine `8665116`).
- [x] `Logger` + `ErrorHandler` (mydaily): log diário com chaves sensíveis ocultas e página 500 com `request_id`.
- [x] `SecurityHeaders` básicos (mydaily). O CSP com nonce entra na fase 6.
- [x] Instalador: administrador opcional quando já há usuários (lorencine `19bbfb8`).
- [x] CLAUDE.md: PHP 8.2, a política do QueryBuilder e a documentação de `Model`/`Relations`, que existem mas não estão documentados.

### Fase 2 — Helpers PHP (`App\Helpers`, puros)
- [x] Texto, arrays e números: `Str`, `Arr`, `Number`, `Text` (unificando com `Core\Text`), `Mask`, `Lgpd`.
- [x] Brasil: `Br\Cpf`, **`Br\Cnpj` alfanumérico**, `Br\Cep`, `Br\Phone`, unindo os formatos do `Core\Br` do lorencine (moeda, decimal e data).
- [x] Datas e dinheiro: `DateOnly`, `DateFormat`, `LocalTime`, `Duration`, `MoneyFormat`.
- [x] Entrada e saída: `Input` (`money("1.234,56")` → centavos sem passar por float, decimal, peso e data BR → `Y-m-d`) `Url`, `Asset` (`JsonResponse` foi para a fase 3).
- [x] Segurança: `HtmlSanitizer`, `Color`, `Uuid` (`FileName` e `ContentDisposition` foram para a fase 4).
- [x] Função global `e()`.
- [x] Testes: nenhum para os helpers simples (decisão do dono, 2026-11-27).

### Fase 3 — Camadas, validação e paginação
- [x] Regra das camadas no CLAUDE.md, com tabela do que pode e do que não pode, mais `ServiceResult`.
- [x] `Database::transaction()` reentrante (mydaily).
- [x] `JsonResponse` (mydaily), que mapeia `ServiceResult` para status HTTP.
- [x] `FormRequest` com `rules()`, `messages()`, `validated()`, erros por campo, resumo e `old()`. Falha no form volta para o formulário; falha na API responde 422 em JSON.
- [x] `Validator` com regras por pipe, substituindo o `Core\Validator` atual:
  - gerais: `required`, `nullable`, `string`, `email`, `min`, `max`, `between`, `in`, `numeric`, `integer`, `regex`, `confirmed`, `same`, `date`, `before`, `after`, `unique`, `exists`, `file`, `mimes` (pelo conteúdo), `max_size`;
  - **BR:** `cpf`, `cnpj` (alfanumérico), `cep`, `phone`, `date_br` (`dd/mm/aaaa`), `money` (`1.234,56`), `decimal_br`, `weight`.
- [x] `Flash` (lorencine) e partials de erro por campo (`is-invalid` + `invalid-feedback`) e do resumo.
- [x] **Classe padrão de paginação e listagem:** parâmetros uniformes (`page`, `per_page` com lista permitida, `sort` com colunas permitidas, `dir`, `q`). Funciona com o QueryBuilder e com SQL puro e devolve itens + meta. Une o `Paginator`/`Grid` do lorencine e o `skip/take` do mydaily. Inclui as partials de paginação e de "exibir N" e o `live-grid.js` (lorencine).
- [x] Reescrever como exemplo: usuários, configurações e recuperação de senha em Controller → FormRequest → Service (o instalador só trocou o validador).

### Fase 4 — Infraestrutura
- [x] **E-mail:** classes `Mailable` (destinatário, assunto, view e dados), `Mailer` com `SmtpMailer` (PHPMailer) e `NullMailer`/log para dev e testes, templates em `Views/emails/` com `_layout`. A recuperação de senha passa a usar isso.
- [x] **Upload:** `UploadService` com o tipo pelo conteúdo (`finfo`), lista permitida, tamanho, nome `<uuid>.<ext>`, `FileName::clean`, `ContentDisposition` e `StoragePath::assertSafe`, mais `storage/` sem acesso web. `FileResponse` entrega com `nosniff`, `Content-Disposition` RFC 6266 e `sandbox`. Disco abstrato com `LocalDisk`. *S3 fica fora por enquanto.*
- [x] **Exportação:** base `Export` (Template Method), `CsvExport` (BOM, `;` e proteção contra fórmula), `PdfExport` (FPDF vendorizado em `lib/fpdf`) e `XlsxExport` (o `XlsxWriter` do lorencine adaptado à base). Guia em `docs/exportacao.md`.

### Fase 5 — API
- [x] Rotas `/api/v1/...` sem sessão, com um ponto de encaixe para a autenticação (middleware), sem implementá-la.
- [x] `ApiRequest`, `ApiResponse` (formato padrão e erros com código), `FormRequest` respondendo 422 e a mesma classe de paginação da fase 3.
- [x] `Router` com todos os métodos HTTP, `group()` (prefixo `/api` e versão opcional), 405 com `Allow`, `OPTIONS` automático e `_method` para formulários.
- [x] Endpoint de exemplo (`/api/v1/status` e o CRUD `/api/v1/users`) e `docs/api.md`. OpenAPI fica para quando houver endpoints reais e autenticação.
- [ ] **Autenticação da API (JWT) fica fora desta fase:** o dono vai desenvolvê-la numa tarefa separada, com instruções próprias.

### Fase 6 — Componentes JavaScript (sem dependências)
- [x] **CSP de scripts com nonce** entra nesta fase, junto com os componentes.
- [x] **Máscaras** aplicadas por atributo (`data-mask="cpf"`): CPF, **CNPJ alfanumérico**, CEP, telefone, data, moeda, peso, decimal, inteiro, e **máscara customizada** (`data-mask="##.###-AA"`).
- [x] **Calendário próprio:** mostra e envia `dd/mm/aaaa` (o servidor valida com `date_br` e converte no `FormRequest`), sem depender do idioma do navegador. Navegável pelo teclado.
- [x] **Helper de AJAX** sobre `fetch`: JSON, CSRF automático e tratamento de erro. Uma resposta 422 marca os campos.
- [x] **Formulário AJAX opcional:** envia por fetch e pinta os erros por campo vindos do servidor.
- [x] **Toasts** e **alert/confirm** sóbrios, com Promise, substituindo o `confirm()` nativo.
- [x] *Não é objetivo:* validação completa no cliente. O servidor é a fonte da verdade.

### Fase 7 — Design system
- [ ] Página no admin com os componentes, os tokens e **formulários de exemplo** usando FormRequest, máscaras, calendário, erros por campo, envio AJAX e toasts.
- [ ] Guia de uso e checklist "formulário novo" no CLAUDE.md.

## Fora do escopo (por enquanto)
- S3, Redis e fila: viram fases independentes, depois deste roteiro.
- Autenticação da API com JWT: tarefa separada do dono.
- Multi-tenancy (o padrão continua só documentado no CLAUDE.md).
- Regras de negócio dos projetos de origem.
