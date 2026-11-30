/*
 * Logica pura dos componentes (sem DOM): mascaras brasileiras e datas.
 * No navegador vira window.AppFormat; no Node (scripts/js-tests) e um modulo.
 * O texto produzido e exatamente o que as regras do servidor aceitam
 * (cpf, cnpj, cep, phone, date_br, money, decimal_br, weight).
 */
(function (root, factory) {
    'use strict';

    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.AppFormat = factory();
    }
})(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var MASKS = {
        cpf: '###.###.###-##',
        cnpj: 'XX.XXX.XXX/XXXX-##',
        cep: '#####-###',
        phone: '(##) ####-####',
        mobile: '(##) #####-####',
        date: '##/##/####'
    };

    function text(value) {
        return value === null || value === undefined ? '' : String(value);
    }

    function digits(value) {
        return text(value).replace(/\D+/g, '');
    }

    function alnumUpper(value) {
        return text(value).toUpperCase().replace(/[^A-Z0-9]+/g, '');
    }

    /** O caractere serve para o token? '#' digito, 'A' letra, 'X' letra ou digito. */
    function fits(token, char) {
        if (token === '#') {
            return /[0-9]/.test(char);
        }

        if (token === 'A') {
            return /[A-Za-z]/.test(char);
        }

        return /[A-Za-z0-9]/.test(char);
    }

    function isToken(char) {
        return char === '#' || char === 'A' || char === 'X';
    }

    /**
     * Aplica um padrao: tokens # (digito), A (letra, maiuscula), X (letra ou digito,
     * maiuscula); o resto e literal. Caracteres da entrada que nao servem para o token
     * da vez sao pulados; um literal so entra se ainda houver entrada para o proximo token.
     */
    function pattern(value, mask) {
        var input = text(value).split('');
        var output = '';
        var next = 0;

        for (var i = 0; i < mask.length; i++) {
            var slot = mask.charAt(i);

            if (!isToken(slot)) {
                var token = null;

                for (var j = i + 1; j < mask.length; j++) {
                    if (isToken(mask.charAt(j))) {
                        token = mask.charAt(j);
                        break;
                    }
                }

                var remainingFits = token !== null && input.slice(next).some(function (char) {
                    return fits(token, char);
                });

                if (!remainingFits) {
                    break;
                }

                output += slot;
                continue;
            }

            while (next < input.length && !fits(slot, input[next])) {
                next++;
            }

            if (next >= input.length) {
                break;
            }

            output += slot === '#' ? input[next] : input[next].toUpperCase();
            next++;
        }

        return output;
    }

    function cpf(value) {
        return pattern(digits(value), MASKS.cpf);
    }

    /** CNPJ alfanumerico (IN RFB 2.229/2024): 12 posicoes A-Z0-9 + 2 digitos verificadores. */
    function cnpj(value) {
        return pattern(alnumUpper(value), MASKS.cnpj);
    }

    function cep(value) {
        return pattern(digits(value), MASKS.cep);
    }

    /** Fixo com 10 digitos, celular com 11. */
    function phone(value) {
        var number = digits(value).slice(0, 11);

        return pattern(number, number.length > 10 ? MASKS.mobile : MASKS.phone);
    }

    function date(value) {
        return pattern(digits(value), MASKS.date);
    }

    function groupThousands(integerDigits) {
        return integerDigits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function stripLeadingZeros(integerDigits) {
        var stripped = integerDigits.replace(/^0+(?=\d)/, '');

        return stripped === '' ? '0' : stripped;
    }

    /** Digitos tratados como centavos: "123456" -> "1.234,56" (como app de banco). */
    function moneyFromDigits(value, decimals) {
        var number = digits(value).replace(/^0+/, '');

        if (number === '') {
            return digits(value) === '' ? '' : '0,' + new Array(decimals + 1).join('0');
        }

        while (number.length <= decimals) {
            number = '0' + number;
        }

        var integer = number.slice(0, number.length - decimals);

        return groupThousands(stripLeadingZeros(integer)) + (decimals > 0 ? ',' + number.slice(-decimals) : '');
    }

    /**
     * Dinheiro para exibir/colar: "1.234,56" e "1234.56" mantem o valor; so digitos
     * contam como centavos ("123456" -> "1.234,56"). Vazio -> "".
     */
    function money(value, decimals) {
        var places = decimals === undefined ? 2 : decimals;
        var raw = text(value).trim().replace(/^R\$\s*/, '');

        if (raw === '') {
            return '';
        }

        var br = /^(\d{1,3}(?:\.\d{3})*|\d+),(\d*)$/.exec(raw);
        var dot = places > 0 ? new RegExp('^(\\d+)\\.(\\d{1,' + places + '})$').exec(raw) : null;
        // Inteiro com milhar ("1.000", "12.345.678"): reais inteiros, como o servidor le.
        var whole = /^(\d{1,3}(?:\.\d{3})+)$/.exec(raw);
        var match = br && br[2].length <= places ? br : (whole ? [raw, whole[1], ''] : dot);

        if (!match) {
            return moneyFromDigits(raw, places);
        }

        var fraction = match[2];

        while (fraction.length < places) {
            fraction += '0';
        }

        return groupThousands(stripLeadingZeros(match[1].replace(/\./g, ''))) + (places > 0 ? ',' + fraction : '');
    }

    /** Na digitacao o campo de dinheiro sempre trata os digitos como centavos. */
    function moneyTyping(value, decimals) {
        return moneyFromDigits(value, decimals === undefined ? 2 : decimals);
    }

    /**
     * Decimal (peso, quantidade): quem digita controla a virgula; milhar automatico na
     * parte inteira; casas alem de `places` sao cortadas. "1234,5678" (3) -> "1.234,567".
     * Sem virgula, um ponto unico vale como decimal quando nao pode ser milhar ("1.5",
     * "1234.567"; teclado em ingles), mas "1.234" continua mil duzentos e trinta e quatro.
     * Um "-" no comeco e mantido (o servidor aceita negativos). Na digitacao (`typing`),
     * os pontos sao o milhar que a propria mascara pos; o "." digitado o masks.js troca por ",".
     */
    function decimal(value, places, typing) {
        var raw = text(value).trim();
        var sign = raw.charAt(0) === '-' ? '-' : '';
        var body = sign ? raw.slice(1) : raw;
        var single = typing ? null : /^(\d+)\.(\d+)$/.exec(body);

        if (body.indexOf(',') === -1 && single && (single[2].length !== 3 || single[1].length > 3)) {
            body = single[1] + ',' + single[2];
        }

        var commaAt = body.indexOf(',');
        var integerPart = digits(commaAt === -1 ? body : body.slice(0, commaAt));
        var fractionPart = commaAt === -1 ? '' : digits(body.slice(commaAt + 1)).slice(0, places);

        if (integerPart === '' && fractionPart === '' && commaAt === -1) {
            return sign;
        }

        var integer = groupThousands(stripLeadingZeros(integerPart === '' ? '0' : integerPart));

        return sign + (commaAt === -1 || places === 0 ? integer : integer + ',' + fractionPart);
    }

    function integer(value, thousands) {
        var number = digits(value);

        if (thousands === false || number === '') {
            return number;
        }

        return groupThousands(stripLeadingZeros(number));
    }

    function pad(number) {
        return number < 10 ? '0' + number : String(number);
    }

    function isValidDate(y, m, d) {
        var check = new Date(Date.UTC(y, m - 1, d));

        return check.getUTCFullYear() === y && check.getUTCMonth() === m - 1 && check.getUTCDate() === d;
    }

    /** "24/11/2026" -> {y: 2026, m: 11, d: 24}; data inexistente ou incompleta -> null. */
    function parseDateBr(value) {
        var match = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(text(value).trim());

        if (!match) {
            return null;
        }

        var y = Number(match[3]);
        var m = Number(match[2]);
        var d = Number(match[1]);

        return isValidDate(y, m, d) ? { y: y, m: m, d: d } : null;
    }

    function formatDateBr(y, m, d) {
        return pad(d) + '/' + pad(m) + '/' + y;
    }

    function isoFromBr(value) {
        var parsed = parseDateBr(value);

        return parsed === null ? null : parsed.y + '-' + pad(parsed.m) + '-' + pad(parsed.d);
    }

    function brFromIso(value) {
        var match = /^(\d{4})-(\d{2})-(\d{2})/.exec(text(value));

        if (!match || !isValidDate(Number(match[1]), Number(match[2]), Number(match[3]))) {
            return '';
        }

        return match[3] + '/' + match[2] + '/' + match[1];
    }

    /** Grade do mes: 6 semanas x 7 dias, comecando no domingo; dias de outros meses com outside. */
    function monthGrid(y, m) {
        var offset = new Date(Date.UTC(y, m - 1, 1)).getUTCDay();
        var weeks = [];

        for (var week = 0; week < 6; week++) {
            var days = [];

            for (var weekday = 0; weekday < 7; weekday++) {
                var cell = new Date(Date.UTC(y, m - 1, 1 - offset + week * 7 + weekday));
                var cellMonth = cell.getUTCMonth() + 1;

                days.push({ y: cell.getUTCFullYear(), m: cellMonth, d: cell.getUTCDate(), outside: cellMonth !== m });
            }

            weeks.push(days);
        }

        return weeks;
    }

    return {
        MASKS: MASKS,
        digits: digits,
        alnumUpper: alnumUpper,
        pattern: pattern,
        cpf: cpf,
        cnpj: cnpj,
        cep: cep,
        phone: phone,
        date: date,
        money: money,
        moneyTyping: moneyTyping,
        decimal: decimal,
        integer: integer,
        parseDateBr: parseDateBr,
        formatDateBr: formatDateBr,
        isoFromBr: isoFromBr,
        brFromIso: brFromIso,
        monthGrid: monthGrid
    };
});
