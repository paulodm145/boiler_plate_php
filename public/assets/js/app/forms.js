/*
 * Formulario enviado por AJAX: <form data-ajax method="post" action="...">.
 * - 422: pinta cada campo de error.fields (is-invalid + .invalid-feedback), foca o
 *   primeiro e preenche [data-form-errors] com todas as mensagens;
 * - sucesso com redirect (ex.: 303 do controller): navega para a URL final;
 *   JSON com "redirect": navega; com "message": toast;
 * - outro erro: toast.
 * Dispara ajax:success / ajax:error no form. Sem JS, e um formulario comum.
 */
(function () {
    'use strict';

    function fieldsNamed(form, name) {
        return Array.prototype.filter.call(form.elements, function (element) {
            return element.name === name || element.name === name + '[]';
        });
    }

    function clearErrors(form) {
        Array.prototype.forEach.call(form.querySelectorAll('.is-invalid'), function (element) {
            element.classList.remove('is-invalid');
        });

        Array.prototype.forEach.call(form.querySelectorAll('.invalid-feedback[data-ajax-feedback]'), function (element) {
            element.remove();
        });

        var summary = form.querySelector('[data-form-errors]');

        if (summary) {
            summary.hidden = true;

            var list = summary.querySelector('ul');

            if (list) {
                list.replaceChildren();
            }
        }
    }

    /**
     * Mensagem embaixo do campo, no mesmo lugar que o Form::feedback() do servidor poe:
     * reaproveita o .invalid-feedback que ja existe no bloco do campo; senao cria no fim do
     * .input-group (depois do "kg"/"R$"), depois do label no .form-check, ou logo apos o campo.
     */
    function feedbackFor(field) {
        var group = field.closest('.input-group');
        var check = field.closest('.form-check');
        var holder = field.closest('.app-datepicker') || field;
        var scope = group || check || holder.parentNode;
        var existing = scope.querySelector('.invalid-feedback');

        if (existing) {
            return existing;
        }

        var feedback = App.el('div', { class: 'invalid-feedback', 'data-ajax-feedback': '' });

        if (group || check) {
            (group || check).appendChild(feedback);
        } else {
            holder.parentNode.insertBefore(feedback, holder.nextSibling);
        }

        return feedback;
    }

    function showErrors(form, fields) {
        var first = null;
        var all = [];

        Object.keys(fields).forEach(function (name) {
            var messages = [].concat(fields[name]);

            all = all.concat(messages);

            fieldsNamed(form, name).forEach(function (field) {
                field.classList.add('is-invalid');
                feedbackFor(field).textContent = messages[0];
                first = first || field;
            });
        });

        var summary = form.querySelector('[data-form-errors]');

        if (summary && all.length > 0) {
            var list = summary.querySelector('ul') || summary.appendChild(App.el('ul', { class: 'mb-0' }));

            list.replaceChildren.apply(list, all.map(function (message) {
                return App.el('li', {}, [message]);
            }));
            summary.hidden = false;
        }

        if (first) {
            first.focus();
        } else if (summary) {
            summary.scrollIntoView({ block: 'nearest' });
        }
    }

    function setBusy(form, busy) {
        Array.prototype.forEach.call(form.querySelectorAll('[type="submit"]'), function (button) {
            button.disabled = busy;
        });

        form.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    function submit(form) {
        clearErrors(form);
        setBusy(form, true);

        var method = (form.getAttribute('method') || 'POST').toUpperCase();

        App.http.request(method, form.getAttribute('action') || window.location.href, new FormData(form)).then(function (result) {
            form.dispatchEvent(new CustomEvent('ajax:success', { detail: result, bubbles: true }));

            if (result.response.redirected) {
                window.location.assign(result.response.url);

                return;
            }

            if (result.data && result.data.redirect) {
                window.location.assign(result.data.redirect);

                return;
            }

            setBusy(form, false);

            if (result.data && result.data.message) {
                App.toast.success(result.data.message);
            }
        }, function (error) {
            setBusy(form, false);
            form.dispatchEvent(new CustomEvent('ajax:error', { detail: error, bubbles: true }));

            if (error.status === 422 && Object.keys(error.fields || {}).length > 0) {
                showErrors(form, error.fields);

                return;
            }

            App.toast.error(error.message);
        });
    }

    App.ajaxForm = { submit: submit, showErrors: showErrors, clearErrors: clearErrors };

    // Em bolha: o data-confirm (captura) pergunta antes e so deixa chegar aqui ao confirmar.
    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (form.matches && form.matches('form[data-ajax]')) {
            event.preventDefault();
            submit(form);
        }
    });
})();
