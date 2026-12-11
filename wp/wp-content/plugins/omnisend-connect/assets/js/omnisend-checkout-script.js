(function () {
	let lastSentEmail = ''
	let pendingEmail = ''
	let waitingForConsent = false
	const omnisend_contact_id= getCookieValue("omnisendContactID");

	window.addEventListener(
		'load',
		function () {
			var inputElement = document.querySelector( 'input[name="billing_email"], #billing_email, .wc-block-components-text-input > #email');
			var email = inputElement && extractEmailValue( inputElement )
			if (email || omnisend_contact_id) {
				trackEvent(email);
			}

			if (inputElement) {
				inputElement.addEventListener( 'change', inputListener );
			}
		}
	);

	function getUrl(email = '') {
		const params = new URLSearchParams({
			action: 'omnisend_track_started_checkout_event',
			email: email,
			_wpnonce: omnisend_checkout_vars.nonce
		})

		return omnisend_checkout_vars.ajax_url + '?' + params.toString()
	}

	function trackEvent(email) {
		pendingEmail = email;

		if (waitingForConsent || typeof omnisend_on_marketing_consent !== 'function') {
			return;
		}

		waitingForConsent = true;
		omnisend_on_marketing_consent(function () {
			waitingForConsent = false;
			if (pendingEmail || omnisend_contact_id) {
				sendEvent(pendingEmail);
			}
		}, function () {
			waitingForConsent = false;
		});
	}

	function sendEvent(email) {
		if (lastSentEmail && lastSentEmail === email) {
			return;
		}

		lastSentEmail = email;

		return fetch( getUrl( email ) );
	}

	function extractEmailValue(inputElement) {
		if (inputElement.checkValidity && inputElement.checkValidity()) {
			return inputElement.value.trim();
		} else {
			return '';
		}
	}

	function inputListener(event) {
		var email = extractEmailValue( event.target );
		if (email) {
			trackEvent( email )
		} else {
			pendingEmail = '';
		}
	}

	function getCookieValue(key) {
		const cookies = Object.fromEntries(
			document.cookie.split('; ').map(cookie => cookie.split('='))
		);
		return cookies[key] ? decodeURIComponent(cookies[key]) : null;
	}
})();
