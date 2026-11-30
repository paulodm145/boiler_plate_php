/*
 * Toasts: App.toast.success|error|info|warning(mensagem, {timeout}).
 * Empilham no canto superior direito; somem em 5 s (erro fica ate fechar).
 */
(function () {
    'use strict';

    var TITLES = { success: 'Sucesso', error: 'Erro', info: 'Informação', warning: 'Atenção' };
    var region = null;

    function container() {
        if (!region || !document.body.contains(region)) {
            region = App.el('div', { class: 'app-toasts', 'aria-live': 'polite' });
            document.body.appendChild(region);
        }

        return region;
    }

    function dismiss(toast) {
        toast.classList.add('is-leaving');
        setTimeout(function () {
            toast.remove();
        }, 180);
    }

    function show(type, message, options) {
        var kind = TITLES[type] ? type : 'info';
        var settings = options || {};
        var timeout = settings.timeout !== undefined ? settings.timeout : (kind === 'error' ? 0 : 5000);
        var close = App.el('button', { type: 'button', class: 'btn-close app-toast-close', 'aria-label': 'Fechar' });
        var toast = App.el('div', { class: 'app-toast app-toast-' + kind, role: kind === 'error' ? 'alert' : 'status' }, [
            App.el('div', { class: 'app-toast-body' }, [
                App.el('strong', { class: 'app-toast-title' }, [TITLES[kind]]),
                App.el('span', {}, [String(message)])
            ]),
            close
        ]);

        close.addEventListener('click', function () {
            dismiss(toast);
        });

        container().appendChild(toast);

        if (timeout > 0) {
            setTimeout(function () {
                dismiss(toast);
            }, timeout);
        }

        return toast;
    }

    App.toast = {
        show: show,
        success: function (message, options) { return show('success', message, options); },
        error: function (message, options) { return show('error', message, options); },
        info: function (message, options) { return show('info', message, options); },
        warning: function (message, options) { return show('warning', message, options); }
    };

    // Layout com data-flash-toast: as mensagens Flash do servidor viram toast.
    App.register('flashToast', function (root) {
        App.find(root, '[data-flash-toast]').forEach(function (flash) {
            if (App.claim(flash, 'flashToast')) {
                show(flash.dataset.flashType === 'danger' ? 'error' : (flash.dataset.flashType || 'info'), flash.textContent.trim());
                flash.remove();
            }
        });
    });
})();
