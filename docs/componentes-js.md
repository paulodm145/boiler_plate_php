# Componentes JavaScript

Componentes **sem dependência e sem build**, ligados por atributo HTML (`data-*`) e carregados em toda página do admin e do site pela partial `app/Views/partials/scripts.php`. Os arquivos ficam em `public/assets/js/app/`:

| Arquivo | O que faz |
|---|---|
| `format.js` | lógica pura das máscaras e datas (`window.AppFormat`), testada em Node |
| `core.js` | `window.App`: registro e inicialização dos componentes |
| `masks.js` | `data-mask` |
| `datepicker.js` | `data-datepicker` |
| `http.js` | `App.http` |
| `toast.js` | `App.toast` |
| `dialog.js` | `App.dialog` e `data-confirm` |
| `forms.js` | `form[data-ajax]` |

Veja todos funcionando em **`/admin/design-system`**, disponível fora de produção, com um formulário completo de exemplo e um trecho "Como usar" em cada seção.

Regra de ouro: **sem JavaScript, tudo continua funcionando**. O formulário envia normalmente e o servidor valida com as regras do `FormRequest`. O JavaScript só formata, avisa e evita recarregar a página.

## Máscaras (`data-mask`)

```html
<input class="form-control" name="cnpj" data-mask="cnpj" value="<?= e(old('cnpj', $client['cnpj'])) ?>">
```

| `data-mask` | Mostra e envia | Regra no servidor |
|---|---|---|
| `cpf` | `529.982.247-25` | `cpf` |
| `cnpj` | `12.ABC.345/01DE-35`: **alfanumérico**, as 12 primeiras posições aceitam letras (viram maiúsculas) e as 2 últimas só dígitos | `cnpj` |
| `cep` | `29100-000` | `cep` |
| `phone` | `(27) 3333-4444` / `(27) 99999-1234`, alternando pela quantidade de dígitos | `phone` |
| `date` | `24/11/2026` (o calendário já aplica esta máscara) | `date_br` |
| `money` | `1.234,56`, digitado da direita para a esquerda (centavos); colar `1.234,56` ou `1234.56` mantém o valor | `money` |
| `decimal:N` | `1.234,5678` com N casas (padrão 2); quem digita põe a vírgula | `decimal_br:N` |
| `weight` | `1.234,567` (= `decimal:3`) | `weight` |
| `integer` | `1.234`; com `data-mask-thousands="false"`, só dígitos (porta, código) | `integer` |
| padrão próprio | `data-mask="##.###-AA"`: `#` dígito, `A` letra (maiúscula), `X` letra ou dígito; o resto é literal | `regex` |

- O valor enviado é **o texto formatado**, exatamente o que a regra do servidor espera. O `FormRequest::transform()` converte para o banco: `Input::money()` em centavos, `Input::decimal()` em string decimal, `Br\Date::parse()` em `aaaa-mm-dd`.
- Funciona ao digitar e ao colar, e formata o valor inicial.
- Para mostrar `R$` ao lado, use um `input-group` do Bootstrap. O símbolo nunca entra no valor.

## Calendário (`data-datepicker`)

```html
<input class="form-control" name="born_on" data-datepicker data-max="<?= gmdate('Y-m-d') ?>"
    value="<?= e(old('born_on', Br\Date::format($person['born_on']))) ?>">
```

- Use um `<input type="text">`, **nunca `type="date"`**: com o navegador em inglês, o campo nativo muda para o formato americano.
- O campo **mostra e envia `dd/mm/aaaa`**. No `FormRequest`, use a regra `date_br` e converta no `transform()` com `Br\Date::parse()`.
- `data-min` e `data-max` recebem `aaaa-mm-dd`.
- O calendário abre pelo botão ao lado do campo ou com Alt+Seta para baixo. Teclado:
  - as setas mudam o dia e a semana;
  - `PageUp`/`PageDown` mudam o mês, e com `Shift`, o ano;
  - `Home`/`End` vão ao começo e ao fim da semana;
  - `Enter` escolhe e `Esc` fecha.

## Requisições (`App.http`)

```js
App.http.post('/admin/clients/abc/notes', { text: 'Ligar amanhã' })
    .then(function (result) { App.toast.success('Anotação salva.'); })
    .catch(function (error) {          // App.HttpError
        App.toast.error(error.message); // error.status, error.code, error.fields
    });
```

- Os métodos são `get(url)`, `post(url, body)`, `put`, `patch`, `delete` e `request(method, url, body, {timeout, headers})`.
- O corpo objeto vai como JSON, e um `FormData` vai como está.
- Manda `Accept: application/json`, `X-Requested-With` e **o token CSRF da página** (`<meta name="csrf-token">`) sozinho.
- Fora de 2xx, rejeita com `App.HttpError`, que lê o formato único de erro do servidor.

## Formulário AJAX (`data-ajax`)

```html
<form method="post" action="/admin/clients" novalidate data-ajax>
    <?= \App\Core\Csrf::field() ?>
    <?php require __DIR__ . '/partials/form-errors.php'; ?>   <!-- resumo: data-form-errors -->
    ...
</form>
```

- Envia sem recarregar e desabilita o botão de envio enquanto isso.
- **422:** pinta cada campo com `is-invalid` e a mensagem embaixo, põe o foco no primeiro campo com erro e preenche o resumo `[data-form-errors]`, inclusive com erros de campos que não estão no formulário.
- **Sucesso:** o controller responde com `Redirect::to('/caminho')`, que dá 303 para o navegador e `{"redirect": "/caminho"}` para o AJAX, e a página navega. Use sempre `Redirect::to()` depois de um POST, senão o `fetch` segue o 303 e consome o `Flash` antes da página certa abrir. Uma resposta JSON com `message` vira um toast.
- **Outro erro:** toast de erro.
- Dispara os eventos `ajax:success` e `ajax:error` no form, para personalizar.

## Toasts (`App.toast`)

```js
App.toast.success('Cliente salvo.');
App.toast.error('Não foi possível salvar.');   // fica até ser fechado
App.toast.info('Sincronizando...', { timeout: 2000 });
```

Ficam empilhados no canto superior direito e somem em 5 s, exceto o de erro. Um elemento com `data-flash-toast data-flash-type="success"` vira toast ao carregar a página. Por padrão, o admin mostra o `Flash` como alerta na página.

## Diálogos (`App.dialog`, `data-confirm`)

```js
App.dialog.alert('Exportação concluída.');
App.dialog.confirm('Arquivar este cliente?', { confirmText: 'Arquivar' }).then(function (ok) { ... });
```

```html
<form method="post" action="/admin/clients/abc" data-confirm="Excluir este cliente?" data-confirm-danger>
    <input type="hidden" name="_method" value="DELETE"> ...
</form>
<a href="/admin/clients/abc/reset" data-confirm="Reiniciar a senha?">Reiniciar</a>
```

- O diálogo é modal, prende o foco dentro dele, fecha com `Esc` e com clique fora, e devolve o foco ao elemento de origem.
- Com `data-confirm-danger`, o botão fica vermelho e o foco começa no "Cancelar".
- `data-confirm-title` e `data-confirm-button` personalizam o título e o texto do botão.
- Nunca use `alert()`/`confirm()` nativos nem `onsubmit="..."`. O CSP bloqueia handlers inline.

## CSP com nonce: como incluir um script

O servidor manda `Content-Security-Policy: script-src 'nonce-...' 'strict-dynamic'`. **Só roda o `<script>` que tiver o nonce daquela resposta**, e nenhum atributo `on*=` (`onclick`, `onsubmit`...) roda.

```php
<script nonce="<?= e(csp_nonce()) ?>" src="<?= e(\App\Helpers\Asset::url('js/clients.js')) ?>" defer></script>
```

- Para um script só de uma tela do admin, use `<?php $extraScripts = ['js/clients.js']; ?>` antes de incluir `shell-bottom.php`.
- Script inline também precisa do nonce. Prefira um arquivo e eventos com `addEventListener`.
- O `scripts/tests/csp_test.php` reprova qualquer `<script` sem `nonce=` e qualquer atributo `on*=` nas views.

## Componente novo

1. A lógica pura (formatar, calcular) vai para o `format.js`, ou para outro módulo no mesmo padrão UMD, com teste em `scripts/js-tests/<nome>.test.js`.
2. O DOM vai em `public/assets/js/app/<nome>.js`:
   ```js
   App.register('nome', function (root) {
       App.find(root, '[data-nome]').forEach(function (el) {
           if (App.claim(el, 'nome')) { /* liga uma vez */ }
       });
   });
   ```
3. Acrescente o arquivo na lista de `app/Views/partials/scripts.php` e o CSS em `public/assets/css/components.css`, usando as variáveis do Bootstrap.
4. Crie elementos com `App.el(...)` e texto com `textContent`. Nunca use `innerHTML` com dado do usuário ou do servidor.

## Testes

```bash
docker run --rm -v "$(pwd):/app" -w /app node:20-alpine node scripts/js-tests/run.js
```

O runner é próprio, sem npm. O Node roda só no dev, num container. Nada de Node vai para produção.
