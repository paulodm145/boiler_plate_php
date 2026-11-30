/*
 * Calendario proprio: <input type="text" data-datepicker [data-min="aaaa-mm-dd"] [data-max="aaaa-mm-dd"]>.
 * Mostra e envia dd/mm/aaaa em qualquer idioma do navegador (o servidor valida com
 * date_br e converte no FormRequest). Abre pelo botao ao lado do campo ou com
 * Alt+Seta para baixo; teclado: setas (dia/semana), PageUp/PageDown (mes, com
 * Shift: ano), Home/End (comeco/fim da semana), Enter escolhe, Esc fecha.
 */
(function () {
    'use strict';

    var F = window.AppFormat;
    var MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    var WEEKDAYS = [['D', 'domingo'], ['S', 'segunda'], ['T', 'terça'], ['Q', 'quarta'], ['Q', 'quinta'], ['S', 'sexta'], ['S', 'sábado']];
    var open = null;

    function iso(y, m, d) {
        return y + '-' + (m < 10 ? '0' : '') + m + '-' + (d < 10 ? '0' : '') + d;
    }

    function addDays(day, amount) {
        var date = new Date(Date.UTC(day.y, day.m - 1, day.d + amount));

        return { y: date.getUTCFullYear(), m: date.getUTCMonth() + 1, d: date.getUTCDate() };
    }

    function addMonths(day, amount) {
        var first = new Date(Date.UTC(day.y, day.m - 1 + amount, 1));
        var y = first.getUTCFullYear();
        var m = first.getUTCMonth() + 1;
        var last = new Date(Date.UTC(y, m, 0)).getUTCDate();

        return { y: y, m: m, d: Math.min(day.d, last) };
    }

    function today() {
        var now = new Date();

        return { y: now.getFullYear(), m: now.getMonth() + 1, d: now.getDate() };
    }

    /** Icone de calendario em SVG (criado pelo DOM, sem innerHTML). */
    function calendarIcon() {
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('width', '16');
        svg.setAttribute('height', '16');
        svg.setAttribute('viewBox', '0 0 16 16');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '1.5');
        svg.setAttribute('aria-hidden', 'true');

        [['rect', { x: '2', y: '3', width: '12', height: '11', rx: '1.5' }], ['path', { d: 'M2 6.5h12M5 1.5v3M11 1.5v3' }]].forEach(function (shape) {
            var node = document.createElementNS(ns, shape[0]);
            Object.keys(shape[1]).forEach(function (name) { node.setAttribute(name, shape[1][name]); });
            svg.appendChild(node);
        });

        return svg;
    }

    function bind(input) {
        if (!App.claim(input, 'datepicker')) {
            return;
        }

        input.dataset.mask = 'date';
        App.bindMask(input);
        input.setAttribute('autocomplete', 'off');
        input.setAttribute('placeholder', input.getAttribute('placeholder') || 'dd/mm/aaaa');

        var wrap = App.el('span', { class: 'app-datepicker' });
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);

        var toggle = App.el('button', {
            type: 'button',
            class: 'app-datepicker-toggle',
            'aria-label': 'Abrir calendário',
            'aria-haspopup': 'dialog',
            'aria-expanded': 'false'
        }, [calendarIcon()]);
        wrap.appendChild(toggle);

        var picker = { input: input, wrap: wrap, toggle: toggle, popup: null, focused: null };

        toggle.addEventListener('click', function () {
            picker.popup ? close(picker, true) : show(picker);
        });

        input.addEventListener('keydown', function (event) {
            if (event.altKey && event.key === 'ArrowDown') {
                event.preventDefault();
                show(picker);
            }
        });
    }

    function inRange(input, day) {
        var value = iso(day.y, day.m, day.d);

        return !(input.dataset.min && value < input.dataset.min) && !(input.dataset.max && value > input.dataset.max);
    }

    function show(picker) {
        if (open && open !== picker) {
            close(open, false);
        }

        picker.focused = F.parseDateBr(picker.input.value) || today();
        picker.popup = App.el('div', { class: 'app-datepicker-popup', role: 'dialog', 'aria-modal': 'false' });
        picker.wrap.appendChild(picker.popup);
        picker.toggle.setAttribute('aria-expanded', 'true');
        open = picker;

        picker.popup.addEventListener('keydown', function (event) {
            onKey(picker, event);
        });

        render(picker, true);
    }

    function close(picker, focusInput) {
        if (!picker.popup) {
            return;
        }

        picker.popup.remove();
        picker.popup = null;
        picker.toggle.setAttribute('aria-expanded', 'false');
        open = open === picker ? null : open;

        if (focusInput) {
            picker.input.focus();
        }
    }

    function choose(picker, day) {
        if (!inRange(picker.input, day)) {
            return;
        }

        picker.input.value = F.formatDateBr(day.y, day.m, day.d);
        picker.input.dispatchEvent(new Event('input', { bubbles: true }));
        picker.input.dispatchEvent(new Event('change', { bubbles: true }));
        close(picker, true);
    }

    function navButton(label, text, onClick) {
        var button = App.el('button', { type: 'button', class: 'app-datepicker-nav', 'aria-label': label }, [text]);
        button.addEventListener('click', onClick);

        return button;
    }

    function render(picker, focusGrid) {
        var popup = picker.popup;
        var focused = picker.focused;
        var selected = F.parseDateBr(picker.input.value);
        var now = today();
        var title = MONTHS[focused.m - 1] + ' de ' + focused.y;

        while (popup.firstChild) {
            popup.removeChild(popup.firstChild);
        }

        popup.setAttribute('aria-label', 'Calendário, ' + title);

        var move = function (change) {
            return function () {
                picker.focused = change(picker.focused);
                render(picker, false);
            };
        };

        popup.appendChild(App.el('div', { class: 'app-datepicker-head' }, [
            navButton('Ano anterior', '«', move(function (day) { return addMonths(day, -12); })),
            navButton('Mês anterior', '‹', move(function (day) { return addMonths(day, -1); })),
            App.el('span', { class: 'app-datepicker-title', 'aria-live': 'polite' }, [title]),
            navButton('Próximo mês', '›', move(function (day) { return addMonths(day, 1); })),
            navButton('Próximo ano', '»', move(function (day) { return addMonths(day, 12); }))
        ]));

        var head = App.el('tr', {}, WEEKDAYS.map(function (weekday) {
            return App.el('th', { scope: 'col', abbr: weekday[1] }, [weekday[0]]);
        }));
        var body = App.el('tbody');
        var focusTarget = null;

        F.monthGrid(focused.y, focused.m).forEach(function (week) {
            var row = App.el('tr');

            week.forEach(function (day) {
                var isFocused = day.y === focused.y && day.m === focused.m && day.d === focused.d;
                var isSelected = selected && day.y === selected.y && day.m === selected.m && day.d === selected.d;
                var classes = ['app-datepicker-day'];

                if (day.outside) {
                    classes.push('is-outside');
                }

                if (isSelected) {
                    classes.push('is-selected');
                }

                if (day.y === now.y && day.m === now.m && day.d === now.d) {
                    classes.push('is-today');
                }

                var button = App.el('button', {
                    type: 'button',
                    class: classes.join(' '),
                    tabindex: isFocused ? '0' : '-1',
                    'aria-label': day.d + ' de ' + MONTHS[day.m - 1] + ' de ' + day.y,
                    'aria-selected': isSelected ? 'true' : 'false',
                    // aria-disabled, nao disabled: um botao desabilitado nao recebe foco e o
                    // teclado se perderia ao andar ate um dia fora de data-min/data-max.
                    'aria-disabled': inRange(picker.input, day) ? null : 'true'
                }, [String(day.d)]);

                button.addEventListener('click', function () {
                    choose(picker, day);
                });

                if (isFocused) {
                    focusTarget = button;
                }

                row.appendChild(App.el('td', { role: 'gridcell' }, [button]));
            });

            body.appendChild(row);
        });

        popup.appendChild(App.el('table', { class: 'app-datepicker-grid', role: 'grid' }, [App.el('thead', {}, [head]), body]));

        var todayButton = App.el('button', { type: 'button', class: 'btn btn-sm btn-link' }, ['Hoje']);
        todayButton.addEventListener('click', function () {
            choose(picker, today());
        });

        var clearButton = App.el('button', { type: 'button', class: 'btn btn-sm btn-link' }, ['Limpar']);
        clearButton.addEventListener('click', function () {
            picker.input.value = '';
            picker.input.dispatchEvent(new Event('change', { bubbles: true }));
            close(picker, true);
        });

        popup.appendChild(App.el('div', { class: 'app-datepicker-foot' }, [todayButton, clearButton]));

        if (focusGrid && focusTarget) {
            focusTarget.focus();
        } else if (focusTarget && popup.contains(document.activeElement) && document.activeElement.classList.contains('app-datepicker-day')) {
            focusTarget.focus();
        }
    }

    function onKey(picker, event) {
        var moves = {
            ArrowLeft: function (day) { return addDays(day, -1); },
            ArrowRight: function (day) { return addDays(day, 1); },
            ArrowUp: function (day) { return addDays(day, -7); },
            ArrowDown: function (day) { return addDays(day, 7); },
            PageUp: function (day) { return addMonths(day, event.shiftKey ? -12 : -1); },
            PageDown: function (day) { return addMonths(day, event.shiftKey ? 12 : 1); },
            Home: function (day) { return addDays(day, -new Date(Date.UTC(day.y, day.m - 1, day.d)).getUTCDay()); },
            End: function (day) { return addDays(day, 6 - new Date(Date.UTC(day.y, day.m - 1, day.d)).getUTCDay()); }
        };

        if (event.key === 'Escape') {
            event.preventDefault();
            close(picker, true);

            return;
        }

        if (moves[event.key] && event.target.classList.contains('app-datepicker-day')) {
            event.preventDefault();
            picker.focused = moves[event.key](picker.focused);
            render(picker, true);
        }
    }

    document.addEventListener('mousedown', function (event) {
        if (open && !open.wrap.contains(event.target)) {
            close(open, false);
        }
    });

    App.register('datepicker', function (root) {
        App.find(root, 'input[data-datepicker]').forEach(bind);
    });
})();
