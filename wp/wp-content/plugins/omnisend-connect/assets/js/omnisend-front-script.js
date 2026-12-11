/*
omnisend_woo_data - object is created by WP, check following properties bellow
ajax_url
nonce
identify_user
 */
let omnisend_email_submitted = '';
let omnisend_email_submit_in_progress = false;
let omnisend_email_to_identify = '';
let omnisend_waiting_for_consent = false;
const omnisend_contact_id = getCookieValue('omnisendContactID');

if (omnisend_woo_data.identify_user) {
    omnisend_on_marketing_consent(function () {
        if (!omnisend_email_to_identify) {
            fetch(omnisend_identify_url(''), { method: 'POST', headers: { Accept: 'application/json' } }).catch(function () {});
        }
    });
}

function omnisend_on_marketing_consent(callback, onTimeout) {
    var started = Date.now();

    var check = function () {
        var api = window.__omnisend_api;
        var consentManager = api && api.consent && api.consent.consentManager;

        if (!consentManager || typeof consentManager.subscribeConsent !== 'function') {
            if (Date.now() - started < 10000) {
                setTimeout(check, 100);
            } else if (onTimeout) {
                onTimeout();
            }
            return;
        }

        var consent = consentManager.getConsent();
        if (consent && consent.marketing === true) {
            callback();
            return;
        }

        var unsubscribe = consentManager.subscribeConsent(function (next) {
            if (next && next.marketing === true) {
                unsubscribe();
                callback();
            }
        });
    };

    check();
}

window.addEventListener('load', function () {
    const elements = ['#billing_email', '.wc-block-components-text-input > #email'];

    elements.forEach(function (selector) {
        var emailInput = document.querySelector(selector);
        if (emailInput) {
            emailInput.addEventListener('focus', omnisend_handle_email_change);
            emailInput.addEventListener('change', omnisend_handle_email_change);
        }
    });
});

function omnisend_handle_email_change(event) {
    var email = event.target.value;

    var validEmail = function (email) {
        return /^[a-zA-Z0-9.!#$%&’*+/=?^_`{|}~-]+@[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)*$/.test(email);
    };

    if (!validEmail(email)) {
        omnisend_email_to_identify = '';
        return;
    }

    if (omnisend_email_submitted === email) {
        return;
    }

    omnisend_email_to_identify = email;

    if (omnisend_waiting_for_consent) {
        return;
    }

    omnisend_waiting_for_consent = true;
    omnisend_on_marketing_consent(function () {
        omnisend_waiting_for_consent = false;
        if (omnisend_email_to_identify) {
            omnisend_identify_email(omnisend_email_to_identify);
        }
    }, function () {
        omnisend_waiting_for_consent = false;
    });
}

function omnisend_identify_url(email) {
    var urlParams = new URLSearchParams({
        action: 'omnisend_identify',
        email: email,
        _wpnonce: omnisend_woo_data.nonce
    });

    if (omnisend_contact_id) {
        urlParams.set('contact_id', omnisend_contact_id);
    }

    return omnisend_woo_data.ajax_url + '?' + urlParams.toString();
}

function omnisend_identify_email(email) {
    if (omnisend_email_submit_in_progress || omnisend_email_submitted === email) {
        return;
    }

    omnisend_email_submit_in_progress = true;

    fetch(omnisend_identify_url(email), {
        method: 'POST',
        headers: {
            Accept: 'application/json'
        }
    })
        .then(function (response) {
            var successful = response.status >= 200 && response.status < 400;
            if (successful) {
                omnisend_email_submitted = email;
            }
            omnisend_email_submit_in_progress = false;
        })
        .catch(function () {
            omnisend_email_submit_in_progress = false;
        });
}

function getCookieValue(key) {
    const cookies = Object.fromEntries(document.cookie.split('; ').map((cookie) => cookie.split('=')));
    return cookies[key] ? decodeURIComponent(cookies[key]) : null;
}
