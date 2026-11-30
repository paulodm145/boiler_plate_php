/*
 * Demonstracoes da pagina /admin/design-system (so fora de producao): amostras de cor,
 * botoes de toast e dialogo, "copiar" dos trechos e o painel com os dados convertidos
 * do formulario de exemplo. Tudo por addEventListener (o CSP bloqueia on*=).
 */
(function () {
    'use strict';

    App.register('designSystem', function (root) {
        App.find(root, '[data-ds-color]').forEach(function (swatch) {
            if (App.claim(swatch, 'dsColor')) {
                swatch.style.background = 'var(' + swatch.dataset.dsColor + ')';
            }
        });

        App.find(root, '[data-ds-toast]').forEach(function (button) {
            if (!App.claim(button, 'dsToast')) {
                return;
            }

            button.addEventListener('click', function () {
                var messages = {
                    success: 'Cliente salvo.',
                    error: 'Não foi possível salvar. Tente novamente.',
                    warning: 'O prazo vence amanhã.',
                    info: 'Sincronizando os dados...'
                };

                App.toast[button.dataset.dsToast](messages[button.dataset.dsToast]);
            });
        });

        App.find(root, '[data-ds-dialog]').forEach(function (button) {
            if (!App.claim(button, 'dsDialog')) {
                return;
            }

            button.addEventListener('click', function () {
                var kind = button.dataset.dsDialog;

                if (kind === 'alert') {
                    App.dialog.alert('A exportação terminou e o arquivo foi baixado.', { title: 'Exportação concluída' });

                    return;
                }

                App.dialog.confirm(
                    kind === 'danger' ? 'Excluir este cliente? Esta ação não pode ser desfeita.' : 'Arquivar este cliente?',
                    kind === 'danger' ? { title: 'Excluir cliente', confirmText: 'Excluir', danger: true } : { title: 'Arquivar cliente', confirmText: 'Arquivar' }
                ).then(function (ok) {
                    App.toast.info(ok ? 'Você confirmou.' : 'Você cancelou.');
                });
            });
        });

        App.find(root, '[data-ds-copy]').forEach(function (button) {
            if (!App.claim(button, 'dsCopy')) {
                return;
            }

            button.addEventListener('click', function () {
                var code = button.parentNode.querySelector('code');

                if (!navigator.clipboard) {
                    App.toast.warning('Copie selecionando o texto (o navegador não liberou a área de transferência).');

                    return;
                }

                navigator.clipboard.writeText(code ? code.textContent : '').then(function () {
                    App.toast.success('Trecho copiado.', { timeout: 2000 });
                }, function () {
                    App.toast.warning('Não foi possível copiar. Selecione o texto.');
                });
            });
        });
    });

    // Formulario de exemplo: mostra os dados que o FormRequest devolveu, ja convertidos.
    document.addEventListener('ajax:success', function (event) {
        if (event.target.id !== 'ds-example-form') {
            return;
        }

        var panel = document.querySelector('[data-ds-converted]');
        var data = event.detail && event.detail.data ? event.detail.data.data : null;

        if (panel && data) {
            panel.textContent = JSON.stringify(data, null, 2);
        }
    });
})();
