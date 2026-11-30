/*
 * Mascaras por atributo: <input data-mask="cpf|cnpj|cep|phone|date|money|decimal:N|weight|integer">
 * ou um padrao proprio, data-mask="##.###-AA" (# digito, A letra, X letra ou digito).
 * O valor enviado e o texto formatado, que as regras do servidor aceitam. Sem JS o
 * campo continua livre e o servidor valida do mesmo jeito.
 * data-mask-thousands="false" tira o separador de milhar do "integer".
 */
(function () {
    'use strict';

    var F = window.AppFormat;
    var NUMERIC = ['cpf', 'cep', 'phone', 'date', 'money', 'integer', 'weight'];

    /** Funcao que formata o valor do campo; `typing` diz se veio da digitacao. */
    function formatterFor(input) {
        var spec = input.dataset.mask || '';
        var name = spec.split(':')[0];
        var argument = spec.indexOf(':') === -1 ? null : spec.slice(spec.indexOf(':') + 1);

        switch (name) {
            case 'cpf':
            case 'cnpj':
            case 'cep':
            case 'phone':
            case 'date':
                return function (value) { return F[name](value); };
            case 'money':
                return function (value, typing) { return typing ? F.moneyTyping(value) : F.money(value); };
            case 'decimal':
                return function (value, typing) { return F.decimal(value, argument === null ? 2 : Number(argument), typing); };
            case 'weight':
                return function (value, typing) { return F.decimal(value, 3, typing); };
            case 'integer':
                return function (value) { return F.integer(value, input.dataset.maskThousands !== 'false'); };
            default:
                return function (value) { return F.pattern(value, spec); };
        }
    }

    function meaningfulBefore(value, position) {
        return value.slice(0, position).replace(/[^A-Za-z0-9]/g, '').length;
    }

    /** Posicao no valor novo depois de `count` caracteres que importam (letras e digitos). */
    function positionAfter(value, count) {
        if (count === 0) {
            return 0;
        }

        var seen = 0;

        for (var i = 0; i < value.length; i++) {
            if (/[A-Za-z0-9]/.test(value.charAt(i)) && ++seen === count) {
                return i + 1;
            }
        }

        return value.length;
    }

    function bind(input) {
        if (!App.claim(input, 'mask')) {
            return;
        }

        var format = formatterFor(input);
        var kind = (input.dataset.mask || '').split(':')[0];

        if (!input.hasAttribute('inputmode')) {
            input.setAttribute('inputmode', NUMERIC.indexOf(kind) !== -1 ? 'numeric' : (kind === 'decimal' ? 'decimal' : 'text'));
        }

        if (input.value !== '') {
            input.value = format(input.value, false);
        }

        input.addEventListener('input', function (event) {
            var before = input.value;
            var caret = input.selectionStart === null ? before.length : input.selectionStart;
            var typing = ['insertFromPaste', 'insertFromDrop'].indexOf(event.inputType) === -1;

            // Decimal/peso: o "." digitado (teclado em ingles, celular) e a virgula decimal.
            if ((kind === 'decimal' || kind === 'weight') && event.data === '.' && caret > 0 && before.charAt(caret - 1) === '.') {
                before = before.slice(0, caret - 1) + ',' + before.slice(caret);
            }
            var formatted = format(before, typing);

            if (formatted === input.value) {
                return;
            }

            input.value = formatted;

            // Dinheiro cresce pela direita: o cursor fica no fim. Os demais mantem a posicao logica.
            var position = kind === 'money' ? formatted.length : positionAfter(formatted, meaningfulBefore(before, caret));

            if (document.activeElement === input && input.setSelectionRange) {
                input.setSelectionRange(position, position);
            }
        });
    }

    /** Para outros componentes (calendario) ligarem a mascara num campo. */
    App.bindMask = bind;

    App.register('masks', function (root) {
        App.find(root, 'input[data-mask]').forEach(bind);
    });
})();
