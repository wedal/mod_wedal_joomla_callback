let wjcallback_ya_counter = null;

document.addEventListener('DOMContentLoaded', () => {

    if (typeof ym !== 'undefined' && Array.isArray(ym.a) && Array.isArray(ym.a[0])) {
        wjcallback_ya_counter = ym.a[0][0];
    }

    document.querySelectorAll('.wjcallbackform.embeddedform').forEach((container) => {
        wjcallback_request_form_state(container);
    });

    document.addEventListener('click', (event) => {
        if (!event.target.closest('.wjcallback-link')) {
            return;
        }
        event.preventDefault();

        if (document.getElementById('wjcallback-modal')) {
            return;
        }

        wjcallback_reach_goals(event.target.closest('.wjcallback-link'));

        let modal_div = document.createElement('div');
        modal_div.id = "wjcallback-modal";
        document.body.append(modal_div);

        let loader_div = document.createElement('div');
        loader_div.id = "wjcallback-loader";
        document.body.append(loader_div);

        let loader = document.getElementById('wjcallback-loader');
        let wjcmodal = document.getElementById('wjcallback-modal');
        let module_id = event.target.closest('.wjcallback-link').getAttribute('data-id');

        let url = wjcallback_ajax_url('getForm', 'raw', module_id);

        fetch(url)
            .then((response) => {
                if (!response.ok) {
                    throw new Error('getForm: HTTP ' + response.status);
                }

                return response.text();
            })
            .then((response) => {
                wjcmodal.innerHTML = response;

                if (!wjcmodal.querySelector('.wjcallbackform')) {
                    throw new Error('getForm: no form in the response');
                }

                loader.remove();

                body_scrolloff('add');

                wjcmodal.classList.add('show');

                executeScriptElements(wjcmodal);

                if (typeof WJPhoneMask !== 'undefined') {
                    WJPhoneMask.apply(wjcmodal);
                }

                let close_button = wjcmodal.querySelector('.modal-header .close');

                if (close_button) {
                    close_button.addEventListener('click', () => {
                        wjcmodal_remove(wjcmodal);
                    });
                }

                document.dispatchEvent(new CustomEvent('wjcOnFormPopupAfterLoad', {detail: wjcmodal}));
            })
            .catch((error) => {
                console.error(error);

                loader.remove();
                wjcmodal.remove();
                body_scrolloff('remove');

                alert(wjcallback_delivery_error());
            });
    });

    document.addEventListener('submit', (event) => {
        if (!event.target.closest('form') || !event.target.closest('.wjcallbackform')) {
            return;
        }
        event.preventDefault();

        let form = event.target.closest('form');
        let container = event.target.closest('.wjcallbackform');
        let module_id = container.getAttribute('data-id');
        let url = wjcallback_ajax_url('sendForm', 'json', module_id) + '&page=' + encodeURIComponent(window.location.href);

        if (form.wjcallback_sending) {
            return;
        }

        if(!document.dispatchEvent(new CustomEvent('wjcOnFormBeforeSubmit', {detail: form, cancelable: true}))) {
            return;
        }

        form.wjcallback_sending = true;

        let loader_div = document.createElement('div');
        loader_div.id = "wjcallback-loader";
        document.body.append(loader_div);

        let loader = document.getElementById('wjcallback-loader');

        let state = container.wjcallback_state;

        Promise.resolve(state)
        .then((ready) => {
            if (state !== undefined && ready !== true) {
                wjcallback_request_form_state(container);

                throw new WjcallbackStateError(typeof ready === 'string' ? ready : '');
            }

            return fetch(url, {
                method: 'POST',
                body: new FormData(form)
            });
        })
        .then(response => response.text())
        .then((response) => {
            loader.remove();

            let result = wjcallback_parse_response(response);

            if (!result) {
                form.wjcallback_sending = false;
                alert(wjcallback_delivery_error());
                return;
            }

            if (!result.error) {
                document.dispatchEvent(new CustomEvent('wjcOnFormAfterSubmit', {detail: form}));

                wjcallback_show_message(form, result.message);

                wjcallback_reach_goals(form);
            } else {
                form.wjcallback_sending = false;

                if (result.reset_captcha) {
                    wjcallback_reset_captcha(form);
                }

                alert(result.message || wjcallback_delivery_error());
            }
         })
        .catch((error) => {
            let no_token = error instanceof WjcallbackStateError;

            if (!no_token) {
                console.error(error);
            }

            form.wjcallback_sending = false;

            let leftover_loader = document.getElementById('wjcallback-loader');

            if (leftover_loader) {
                leftover_loader.remove();
            }

            alert(no_token && error.message !== '' ? error.message : wjcallback_delivery_error());
         });
    });

    document.addEventListener('mousedown', (event) => {
        let wjcmodal = document.getElementById('wjcallback-modal');

        if (!wjcmodal || !wjcmodal.classList.contains('show')) {
            return;
        }

        let popup = wjcmodal.querySelector('.wjcallbackform');

        if (!popup || !popup.contains(event.target)) {
            wjcmodal_remove(wjcmodal);
        }
    });
});

function wjcallback_reset_captcha(form) {
    let reset = 0;

    form.querySelectorAll('altcha-widget').forEach((widget) => {
        if (typeof widget.reset === 'function') {
            widget.reset();
            reset++;
        }
    });

    let grecaptcha = window.grecaptcha;

    if (grecaptcha && typeof grecaptcha.reset === 'function') {
        let single = document.querySelectorAll('.g-recaptcha').length === 1;

        form.querySelectorAll('.g-recaptcha').forEach((element) => {
            let widget = element.getAttribute('data-recaptcha-widget-id');

            if (widget === null || widget === '') {
                if (!single) {
                    return;
                }

                widget = undefined;
            }

            grecaptcha.reset(widget);

            // Невидимая reCAPTCHA сама не запускается: плагины делают это при загрузке страницы.
            if (element.getAttribute('data-size') === 'invisible' && typeof grecaptcha.execute === 'function') {
                grecaptcha.execute(widget);
            }

            reset++;
        });
    }

    if (window.hcaptcha && typeof window.hcaptcha.reset === 'function') {
        form.querySelectorAll('.h-captcha iframe[data-hcaptcha-widget-id]').forEach((frame) => {
            window.hcaptcha.reset(frame.getAttribute('data-hcaptcha-widget-id'));
            reset++;
        });
    }

    if (window.turnstile && typeof window.turnstile.reset === 'function') {
        form.querySelectorAll('.cf-turnstile').forEach((element) => {
            window.turnstile.reset(element);
            reset++;
        });
    }

    return reset;
}

function wjcallback_show_message(form, message) {
    let footer = form.querySelector('.modal-footer');
    let body = form.querySelector('.modal-body');

    if (footer) {
        footer.style.display = 'none';
    }

    if (!body) {
        return false;
    }

    Array.from(body.childNodes).forEach((node) => {
        if (node.nodeType === 1) {
            node.style.display = 'none';
        } else if (node.nodeType === 3 && node.textContent.trim() !== '') {
            let wrapper = document.createElement('span');
            wrapper.style.display = 'none';
            body.insertBefore(wrapper, node);
            wrapper.append(node);
        }
    });

    let message_div = document.createElement('div');
    message_div.className = 'wjcallback-message';
    message_div.innerHTML = message;
    body.append(message_div);

    return true;
}

function wjcallback_reach_goals(element) {
    if (!element) {
        return;
    }

    let ym_aimid = element.getAttribute('data-ym-aimid');
    let ga_event = element.getAttribute('data-ga-event');

    try {
        if (ym_aimid && wjcallback_ya_counter) {
            ym(wjcallback_ya_counter, 'reachGoal', ym_aimid);
        }
    } catch (error) {
        console.error(error);
    }

    try {
        if (ga_event) {
            wjcallback_send_ga_event(ga_event);
        }
    } catch (error) {
        console.error(error);
    }
}

function wjcallback_send_ga_event(ga_event) {
    if (typeof gtag === 'function') {
        gtag('event', ga_event);

        return true;
    }

    if (Array.isArray(window.dataLayer)) {
        window.dataLayer.push({'event': ga_event});

        return true;
    }

    return false;
}

function wjcallback_ajax_url(method, format, module_id) {
    let options = Joomla.getOptions('wedal_joomla_callback');
    let itemid = options && options['itemid'] ? '&Itemid=' + options['itemid'] : '';
    let lang = options && typeof options['lang'] === 'string' && options['lang'] !== '' ? '&lang=' + encodeURIComponent(options['lang']) : '';
    let base = wjcallback_base_url();

    return base + '/index.php?option=com_ajax&module=wedal_joomla_callback&format=' + format + '&method=' + method + '&modid=' + module_id + itemid + lang;
}

function wjcallback_base_url() {
    let options = Joomla.getOptions('wedal_joomla_callback');

    if (options && typeof options['baseurl'] === 'string') {
        return options['baseurl'].replace(/\/+$/, '');
    }

    let paths = Joomla.getOptions('system.paths');

    return paths && typeof paths['root'] === 'string' ? paths['root'].replace(/\/+$/, '') : '';
}

function wjcallback_request_form_state(container) {
    container.wjcallback_state = fetch(wjcallback_ajax_url('getFormState', 'json', container.getAttribute('data-id')))
        .then(response => response.text())
        .then((response) => {
            let state = wjcallback_parse_response(response);

            if (!state) {
                return false;
            }

            wjcallback_set_prefill(container, state.prefill);

            if (!state.token) {
                return typeof state.message === 'string' && state.message !== '' ? state.message : false;
            }

            return wjcallback_set_token(container, state.token);
        })
        .catch((error) => {
            console.error(error);

            return false;
        });

    return container.wjcallback_state;
}

const WJCALLBACK_PREFILL_FIELDS = ['name', 'email'];

function wjcallback_set_prefill(container, prefill) {
    let form = container.querySelector('form');

    if (!form || !prefill || typeof prefill !== 'object') {
        return false;
    }

    WJCALLBACK_PREFILL_FIELDS.forEach((name) => {
        let value = prefill[name];

        if (typeof value !== 'string' || value === '') {
            return;
        }

        let field = form.querySelector('[name="' + name + '"]');

        if (field && field.value === '') {
            field.value = value;
        }
    });

    return true;
}

function wjcallback_set_token(container, name) {
    let form = container.querySelector('form');

    if (!form) {
        return false;
    }

    let field = form.querySelector('input.wjcallback-token');

    if (!field) {
        field = document.createElement('input');
        field.type = 'hidden';
        field.className = 'wjcallback-token';
        form.append(field);
    }

    field.name = name;
    field.value = '1';

    return true;
}

class WjcallbackStateError extends Error {
}

function wjcallback_parse_response(response) {
    let parsed;

    try {
        parsed = JSON.parse(response);
    } catch (e) {
        return null;
    }

    let payload = parsed && typeof parsed === 'object' ? parsed.data : null;

    return payload && typeof payload === 'object' ? payload : null;
}

function wjcallback_delivery_error() {
    return Joomla.Text._('MOD_WEDAL_JOOMLA_CALLBACK_DELIVERY_ERROR');
}

function wjcmodal_remove(wjcmodal) {
    if (wjcmodal.wjcallback_closing) {
        return;
    }

    if(!document.dispatchEvent(new CustomEvent('wjcOnFormBeforeClose', {detail: wjcmodal, cancelable: true}))) {
        return;
    }

    wjcmodal.wjcallback_closing = true;
    wjcmodal.classList.remove('show');

    setTimeout(function () {
        wjcmodal.remove();
        body_scrolloff('remove');
    }, 500);
}

function body_scrolloff(event) {
    const scrollbarWidth = parseInt(window.innerWidth) - parseInt(document.documentElement.clientWidth);

    if (event === 'add') {
        document.body.classList.add('wjcallback-body-scrolloff');
        document.body.style.paddingRight = scrollbarWidth + 'px';
    }

    if (event === 'remove') {
        document.body.classList.remove('wjcallback-body-scrolloff');
        document.body.style.paddingRight = '';
    }
}

function executeScriptElements(containerElement) {
    const scriptElements = containerElement.querySelectorAll("script");

    Array.from(scriptElements).forEach((scriptElement) => {
        const clonedElement = document.createElement("script");

        Array.from(scriptElement.attributes).forEach((attribute) => {
            clonedElement.setAttribute(attribute.name, attribute.value);
        });

        clonedElement.text = scriptElement.text;

        scriptElement.parentNode.replaceChild(clonedElement, scriptElement);
    });
}