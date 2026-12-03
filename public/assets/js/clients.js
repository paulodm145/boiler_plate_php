/*
 * Tela de clientes. Sem JS tudo continua funcionando: o formulario mostra CPF e
 * CNPJ juntos (o servidor so le o do tipo escolhido) e os links de exportacao
 * levam os filtros com que a pagina abriu.
 *
 * - [data-client-form]: mostra so o campo de documento do tipo escolhido e troca
 *   os rotulos (Nome/Razao social, nascimento/fundacao).
 * - [data-client-export]: mantem os links de exportacao com os filtros atuais do
 *   live-grid (busca e tipo), que mudam sem recarregar a pagina.
 */
(function () {
    'use strict';

    App.register('clientForm', function (root) {
        App.find(root, 'form[data-client-form]').forEach(function (form) {
            if (!App.claim(form, 'clientForm')) {
                return;
            }

            var select = form.querySelector('[data-client-type]');

            function apply() {
                var type = select.value === 'pj' ? 'pj' : 'pf';

                App.find(form, '[data-client-only]').forEach(function (block) {
                    block.hidden = block.dataset.clientOnly !== type;
                });

                App.find(form, '[data-client-label]').forEach(function (label) {
                    label.textContent = label.dataset[type];
                });
            }

            select.addEventListener('change', apply);
            apply();
        });
    });

    App.register('clientExport', function (root) {
        App.find(root, '[data-client-export]').forEach(function (group) {
            if (!App.claim(group, 'clientExport')) {
                return;
            }

            var filters = document.querySelector('form[data-grid-filters]');

            if (!filters) {
                return;
            }

            function update() {
                var params = new URLSearchParams();
                ['q', 'type'].forEach(function (name) {
                    var field = filters.elements[name];

                    if (field && String(field.value).trim() !== '') {
                        params.set(name, String(field.value).trim());
                    }
                });

                var query = params.toString();
                App.find(group, 'a[data-format]').forEach(function (link) {
                    link.href = '/admin/clients/export/' + link.dataset.format + (query !== '' ? '?' + query : '');
                });
            }

            filters.addEventListener('input', update);
            filters.addEventListener('change', update);
        });
    });
})();
