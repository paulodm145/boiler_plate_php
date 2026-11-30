/*
 * Requisicoes sobre o fetch: App.http.get|post|put|patch|delete(url, body?, options?).
 * Manda Accept JSON, X-Requested-With e o token CSRF da pagina; corpo objeto vira JSON,
 * FormData vai como esta. Resolve {status, data, response}; fora de 2xx rejeita com
 * App.HttpError {status, code, message, fields, data} (formato unico de erro do app).
 */
(function () {
    'use strict';

    var DEFAULT_TIMEOUT = 30000;

    function HttpError(status, body, fallbackMessage) {
        var error = body && body.error ? body.error : {};

        this.name = 'HttpError';
        this.status = status;
        this.code = error.code || (status === 0 ? 'network_error' : 'http_' + status);
        this.message = error.message || fallbackMessage || 'Não foi possível concluir a operação.';
        this.fields = error.fields || {};
        this.data = body;
    }

    HttpError.prototype = Object.create(Error.prototype);
    HttpError.prototype.constructor = HttpError;

    function request(method, url, body, options) {
        var settings = options || {};
        var headers = Object.assign({
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': App.csrfToken()
        }, settings.headers || {});
        var payload;

        if (body instanceof FormData) {
            payload = body;
        } else if (body !== undefined && body !== null) {
            headers['Content-Type'] = 'application/json';
            payload = JSON.stringify(body);
        }

        var controller = new AbortController();
        var timer = setTimeout(function () {
            controller.abort();
        }, settings.timeout || DEFAULT_TIMEOUT);

        return fetch(url, {
            method: method.toUpperCase(),
            headers: headers,
            body: payload,
            credentials: 'same-origin',
            signal: controller.signal
        }).then(function (response) {
            clearTimeout(timer);

            var isJson = (response.headers.get('Content-Type') || '').indexOf('application/json') !== -1;
            var parsed = isJson ? response.json().catch(function () { return null; }) : Promise.resolve(null);

            return parsed.then(function (data) {
                if (!response.ok) {
                    throw new HttpError(response.status, data);
                }

                return { status: response.status, data: data, response: response };
            });
        }, function (failure) {
            clearTimeout(timer);

            throw new HttpError(0, null, failure && failure.name === 'AbortError'
                ? 'O servidor demorou para responder. Tente novamente.'
                : 'Sem conexão com o servidor. Verifique a internet e tente novamente.');
        });
    }

    App.HttpError = HttpError;
    App.http = {
        request: request,
        get: function (url, options) { return request('GET', url, null, options); },
        post: function (url, body, options) { return request('POST', url, body, options); },
        put: function (url, body, options) { return request('PUT', url, body, options); },
        patch: function (url, body, options) { return request('PATCH', url, body, options); },
        delete: function (url, body, options) { return request('DELETE', url, body, options); }
    };
})();
