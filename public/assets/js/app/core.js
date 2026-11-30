/*
 * Nucleo dos componentes (docs/componentes-js.md): window.App com o registro
 * dos componentes e a inicializacao por atributo data-*. Cada componente faz
 * App.register('nome', function (root) { ... }) e liga os elementos dentro de
 * root. App.init(root) roda no DOMContentLoaded e de novo quando um pedaco de
 * HTML novo entra na pagina (ex.: live-grid.js).
 */
(function () {
    'use strict';

    var components = [];
    var App = window.App || {};

    /** Registra um componente; se a pagina ja carregou, liga-o na hora. */
    App.register = function (name, init) {
        components.push({ name: name, init: init });

        if (document.readyState !== 'loading') {
            init(document);
        }
    };

    /** Liga todos os componentes dentro de root (idempotente: ver App.claim). */
    App.init = function (root) {
        var scope = root || document;

        components.forEach(function (component) {
            component.init(scope);
        });
    };

    /** true na primeira vez que o componente `name` pega o elemento; false nas seguintes. */
    App.claim = function (element, name) {
        var key = 'appBound' + name.charAt(0).toUpperCase() + name.slice(1);

        if (element.dataset[key] === '1') {
            return false;
        }

        element.dataset[key] = '1';

        return true;
    };

    /** Elementos de root (inclusive o proprio) que casam com o seletor. */
    App.find = function (root, selector) {
        var found = Array.prototype.slice.call((root || document).querySelectorAll(selector));

        if (root && root.matches && root.matches(selector)) {
            found.unshift(root);
        }

        return found;
    };

    /** Token CSRF da pagina (<meta name="csrf-token">). */
    App.csrfToken = function () {
        var meta = document.querySelector('meta[name="csrf-token"]');

        return meta ? meta.getAttribute('content') || '' : '';
    };

    /**
     * Cria um elemento sem innerHTML: App.el('button', {type: 'button', class: 'btn'}, ['Texto']).
     * Texto vira sempre textNode (nunca HTML).
     */
    App.el = function (tag, attributes, children) {
        var element = document.createElement(tag);

        Object.keys(attributes || {}).forEach(function (name) {
            var value = attributes[name];

            if (value === null || value === undefined || value === false) {
                return;
            }

            if (name === 'class') {
                element.className = value;
            } else {
                element.setAttribute(name, value === true ? '' : String(value));
            }
        });

        (children || []).forEach(function (child) {
            element.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
        });

        return element;
    };

    window.App = App;

    document.addEventListener('DOMContentLoaded', function () {
        App.init(document);
    });
})();
