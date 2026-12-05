(function () {
    'use strict';

    var ACTIONS = ['watchkeeper/onboarding/generate-key', 'watchkeeper/onboarding/test-connection'];
    var FAILED = 'The request failed. Reload the page and try again.';
    var NOT_A_VARIABLE = 'The private key must be an environment variable reference, such as $WATCHKEEPER_PRIVATE_KEY. Never enter the key itself.';
    var VARIABLE = /^\$[A-Za-z_][A-Za-z0-9_]*$/;
    // A private key is 86 characters, so a name that long is a pasted key; the server refuses it either way.
    var KEY_LENGTH = 86;

    function showMessage(section, text, isError) {
        var message = section.querySelector('[data-watchkeeper-message]');

        message.textContent = text;
        message.className = isError ? 'error' : 'success';
        message.hidden = false;
    }

    function clearResult(section) {
        var result = section.querySelector('[data-watchkeeper-result]');

        if (!result) {
            return;
        }

        result.hidden = true;
        result.querySelectorAll('[data-watchkeeper-field]').forEach(function (field) {
            field.value = '';
        });
    }

    function fill(section, data) {
        section.querySelectorAll('[data-watchkeeper-field]').forEach(function (field) {
            var value = data[field.getAttribute('data-watchkeeper-field')];

            if (typeof value === 'string') {
                field.value = value;
            }
        });
    }

    function errorText(error) {
        var data = error && error.response ? error.response.data : null;

        return data && typeof data.message === 'string' ? data.message : FAILED;
    }

    function run(button, action) {
        var section = button.closest('[data-watchkeeper-section]');
        var result = section.querySelector('[data-watchkeeper-result]');

        button.disabled = true;
        button.classList.add('loading');
        section.querySelector('[data-watchkeeper-message]').hidden = true;
        clearResult(section);

        Craft.sendActionRequest('POST', action)
            .then(function (response) {
                var data = response.data;

                if (!data || typeof data !== 'object' || typeof (data.message || data.privateKey) !== 'string') {
                    showMessage(section, FAILED, true);

                    return;
                }

                if (result) {
                    fill(section, data);
                    result.hidden = false;
                }

                if (typeof data.message === 'string') {
                    showMessage(section, data.message, data.connected !== true);
                }
            })
            .catch(function (error) {
                clearResult(section);
                showMessage(section, errorText(error), true);
            })
            .finally(function () {
                button.disabled = false;
                button.classList.remove('loading');
            });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-watchkeeper-action]');
        var action = button ? button.getAttribute('data-watchkeeper-action') : null;

        if (button && ACTIONS.indexOf(action) !== -1) {
            event.preventDefault();
            run(button, action);
        }
    });

    // A key pasted into the variable field is stopped in the browser, so it is never posted and recorded by request tools.
    if (window.jQuery) {
        window.jQuery(document).on('submit', 'form', function (event) {
            var input = this.querySelector('[data-attribute="privateKey"] input:not([disabled])');
            var value = input ? input.value.trim() : '';

            if (value !== '' && (!VARIABLE.test(value) || value.length > KEY_LENGTH)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                input.value = '';
                Craft.cp.displayError(NOT_A_VARIABLE);
            }
        });
    }

    // A generated key must not survive in a page the browser keeps for the back button.
    window.addEventListener('pagehide', function () {
        document.querySelectorAll('[data-watchkeeper-section]').forEach(clearResult);
    });
})();
