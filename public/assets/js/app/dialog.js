/*
 * Dialogos sobrios no lugar de alert()/confirm():
 *   App.dialog.alert(mensagem, {title})                                    -> Promise<void>
 *   App.dialog.confirm(mensagem, {title, confirmText, cancelText, danger}) -> Promise<boolean>
 * E por atributo: data-confirm="Excluir este usuario?" num form (no envio) ou num
 * botao/link (no clique); data-confirm-danger pinta o botao de vermelho.
 */
(function () {
    'use strict';

    var FOCUSABLE = 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';

    function openDialog(message, options, withCancel) {
        var settings = options || {};
        var returnFocus = document.activeElement;

        return new Promise(function (resolve) {
            var titleId = 'app-dialog-title-' + Date.now();
            var confirmButton = App.el('button', {
                type: 'button',
                class: 'btn ' + (settings.danger ? 'btn-danger' : 'btn-primary')
            }, [settings.confirmText || (withCancel ? 'Confirmar' : 'OK')]);
            var cancelButton = withCancel ? App.el('button', { type: 'button', class: 'btn btn-outline-secondary' }, [settings.cancelText || 'Cancelar']) : null;
            var actions = App.el('div', { class: 'app-dialog-actions' }, cancelButton ? [cancelButton, confirmButton] : [confirmButton]);
            var box = App.el('div', { class: 'app-dialog', role: withCancel ? 'alertdialog' : 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId }, [
                App.el('h2', { class: 'app-dialog-title', id: titleId }, [settings.title || (withCancel ? 'Confirmar' : 'Aviso')]),
                App.el('p', { class: 'app-dialog-message' }, [String(message)]),
                actions
            ]);
            var backdrop = App.el('div', { class: 'app-dialog-backdrop' }, [box]);

            function finish(result) {
                document.removeEventListener('keydown', onKey, true);
                backdrop.remove();
                document.body.classList.remove('app-dialog-open');

                if (returnFocus && returnFocus.focus) {
                    returnFocus.focus();
                }

                resolve(result);
            }

            function onKey(event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    finish(false);

                    return;
                }

                if (event.key === 'Tab') {
                    var items = Array.prototype.slice.call(box.querySelectorAll(FOCUSABLE));
                    var first = items[0];
                    var last = items[items.length - 1];

                    if (event.shiftKey && document.activeElement === first) {
                        event.preventDefault();
                        last.focus();
                    } else if (!event.shiftKey && document.activeElement === last) {
                        event.preventDefault();
                        first.focus();
                    }
                }
            }

            confirmButton.addEventListener('click', function () {
                finish(true);
            });

            if (cancelButton) {
                cancelButton.addEventListener('click', function () {
                    finish(false);
                });
            }

            backdrop.addEventListener('mousedown', function (event) {
                if (event.target === backdrop) {
                    finish(false);
                }
            });

            document.addEventListener('keydown', onKey, true);
            document.body.appendChild(backdrop);
            document.body.classList.add('app-dialog-open');
            (settings.danger && cancelButton ? cancelButton : confirmButton).focus();
        });
    }

    App.dialog = {
        alert: function (message, options) {
            return openDialog(message, options, false).then(function () {});
        },
        confirm: function (message, options) {
            return openDialog(message, options, true);
        }
    };

    function confirmOptions(element) {
        return {
            title: element.dataset.confirmTitle || 'Confirmar',
            confirmText: element.dataset.confirmButton || (element.hasAttribute('data-confirm-danger') ? 'Excluir' : 'Confirmar'),
            danger: element.hasAttribute('data-confirm-danger')
        };
    }

    // Form com data-confirm: pergunta no envio; ao confirmar, envia sem perguntar de novo.
    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (!form.matches || !form.matches('form[data-confirm]') || form.dataset.confirmed === '1') {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        App.dialog.confirm(form.dataset.confirm, confirmOptions(form)).then(function (ok) {
            if (ok) {
                form.dataset.confirmed = '1';
                form.requestSubmit ? form.requestSubmit() : form.submit();
                delete form.dataset.confirmed;
            }
        });
    }, true);

    // Botao ou link com data-confirm (fora de form com data-confirm).
    document.addEventListener('click', function (event) {
        var trigger = event.target.closest ? event.target.closest('a[data-confirm], button[data-confirm]') : null;

        if (!trigger || trigger.dataset.confirmed === '1') {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        App.dialog.confirm(trigger.dataset.confirm, confirmOptions(trigger)).then(function (ok) {
            if (ok) {
                trigger.dataset.confirmed = '1';
                trigger.click();
                delete trigger.dataset.confirmed;
            }
        });
    }, true);
})();
