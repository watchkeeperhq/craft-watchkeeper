(function () {
    'use strict';

    var ACTIONS = ['watchkeeper/onboarding/generate-key', 'watchkeeper/onboarding/test-connection', 'watchkeeper/onboarding/send-report'];
    var VARIABLE = /^\$[A-Za-z_][A-Za-z0-9_]*$/;
    // A private key is 86 characters, so a name that long is a pasted key; the server refuses it either way.
    var KEY_LENGTH = 86;

    function t(message) {
        return window.Craft && Craft.t ? Craft.t('watchkeeper', message) : message;
    }

    // The message is a live region that is always in the page, so screen readers announce each new text. Its class picks
    // the feedback icon: a check for success, an octagon for an error.
    // A failure may carry a fix: the reason is shown in bold with the fix under it, the same words the Status tab uses.
    function showMessage(section, text, isError, fix) {
        var message = section.querySelector('[data-watchkeeper-message]');
        var span = document.createElement('span');

        if (typeof fix === 'string' && fix !== '') {
            var reason = document.createElement('strong');
            var advice = document.createElement('span');

            reason.textContent = text;
            advice.textContent = fix;
            span.className = 'wk-feedback__text';
            span.append(reason, advice);
        } else {
            span.textContent = text;
        }

        message.replaceChildren(span);
        message.className = 'wk-feedback ' + (isError ? 'wk-feedback--error' : 'wk-feedback--success');
    }

    function clearMessage(section) {
        var message = section.querySelector('[data-watchkeeper-message]');

        if (message) {
            message.replaceChildren();
            message.className = 'wk-feedback';
        }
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

        return data && typeof data.message === 'string' ? data.message : t('The request failed. Reload the page and try again.');
    }

    function run(button, action) {
        var section = button.closest('[data-watchkeeper-section]');
        var result = section.querySelector('[data-watchkeeper-result]');
        var isKey = action === ACTIONS[0];

        // aria-disabled instead of disabled, so the focused button keeps keyboard focus while the request runs.
        button.setAttribute('aria-disabled', 'true');
        button.classList.add('loading');
        section.setAttribute('aria-busy', 'true');
        clearMessage(section);

        if (isKey) {
            clearResult(section);
        }

        Craft.sendActionRequest('POST', action)
            .then(function (response) {
                var data = response.data;

                if (!data || typeof data !== 'object' || typeof (isKey ? data.privateKey : data.message) !== 'string') {
                    showMessage(section, t('The request failed. Reload the page and try again.'), true);

                    return;
                }

                if (isKey) {
                    fill(section, data);
                    result.hidden = false;
                    showMessage(section, t('Key generated. Copy it now: it is only shown once.'), false);

                    return;
                }

                showMessage(section, data.message, data.connected !== true, data.connected === true ? null : data.fix);
            })
            .catch(function (error) {
                if (isKey) {
                    clearResult(section);
                }

                showMessage(section, errorText(error), true);
            })
            .finally(function () {
                button.removeAttribute('aria-disabled');
                button.classList.remove('loading');
                section.removeAttribute('aria-busy');
            });
    }

    function copy(button) {
        var source = document.getElementById(button.getAttribute('aria-controls'));

        if (source && navigator.clipboard) {
            navigator.clipboard.writeText(source.textContent).then(function () {
                Craft.cp.displayNotice(t('Copied.'));
            });
        }
    }

    // Replace key: one step at a time. Without the script every step shows, in order.
    function showStep(container, step) {
        var total = container.querySelectorAll('[data-watchkeeper-step]').length;

        container.setAttribute('data-watchkeeper-current', String(step));
        container.querySelectorAll('[data-watchkeeper-step]').forEach(function (section) {
            section.hidden = Number(section.getAttribute('data-watchkeeper-step')) !== step;
        });
        container.querySelectorAll('[data-watchkeeper-step-mark]').forEach(function (mark) {
            if (Number(mark.getAttribute('data-watchkeeper-step-mark')) === step) {
                mark.setAttribute('aria-current', 'step');
            } else {
                mark.removeAttribute('aria-current');
            }
        });
        container.querySelector('[data-watchkeeper-step-back]').hidden = step === 1;
        container.querySelector('[data-watchkeeper-step-next]').hidden = step === total;
        container.querySelector('[data-watchkeeper-step-done]').hidden = step !== total;
    }

    document.querySelectorAll('[data-watchkeeper-steps]').forEach(function (container) {
        showStep(container, 1);
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-watchkeeper-action]');
        var action = button ? button.getAttribute('data-watchkeeper-action') : null;
        var copyButton = event.target.closest('[data-watchkeeper-copy]');
        var stepButton = event.target.closest('[data-watchkeeper-step-back], [data-watchkeeper-step-next]');

        if (button && ACTIONS.indexOf(action) !== -1) {
            event.preventDefault();

            if (button.getAttribute('aria-disabled') !== 'true') {
                run(button, action);
            }
        }

        if (copyButton) {
            copy(copyButton);
        }

        if (stepButton) {
            var container = stepButton.closest('[data-watchkeeper-steps]');
            var current = Number(container.getAttribute('data-watchkeeper-current'));

            showStep(container, stepButton.hasAttribute('data-watchkeeper-step-next') ? current + 1 : current - 1);
            container.querySelector('[data-watchkeeper-step]:not([hidden]) h3').focus();
        }
    });

    // Self-hosted reveals the address field; Watchkeeper Cloud needs none.
    document.addEventListener('change', function (event) {
        if (event.target.matches('[data-watchkeeper-dashboard-choice]')) {
            document.querySelectorAll('[data-watchkeeper-self-hosted]').forEach(function (field) {
                field.hidden = event.target.value !== 'self-hosted';
            });
            document.querySelectorAll('[data-watchkeeper-cloud-note]').forEach(function (note) {
                note.hidden = event.target.value !== 'cloud';
            });
        }
    });

    // The variable menu offers names only, but a changed page could still post a key. It is stopped in the browser, so
    // it is never posted and recorded by request tools.
    if (window.jQuery) {
        window.jQuery(document).on('submit', 'form', function (event) {
            var input = this.querySelector('[data-attribute="privateKey"] select:not([disabled]), [data-attribute="privateKey"] input:not([disabled])');
            var value = input ? input.value.trim() : '';

            if (value !== '' && (!VARIABLE.test(value) || value.length > KEY_LENGTH)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                input.value = '';
                Craft.cp.displayError(t('The private key must be an environment variable reference, such as $WATCHKEEPER_PRIVATE_KEY. Never enter the key itself.'));
            }
        });
    }

    // A generated key must not survive in a page the browser keeps for the back button.
    window.addEventListener('pagehide', function () {
        document.querySelectorAll('[data-watchkeeper-section]').forEach(function (section) {
            clearResult(section);
            clearMessage(section);
        });
    });
})();
