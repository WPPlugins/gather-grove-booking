/**
 * Gather Grove Password Reset Widget — frontend interactions.
 *
 * Handles both forms rendered by PasswordResetWidget:
 *   - data-gg-booking-reset-mode="request" → POSTs email to /auth/reset-request
 *   - data-gg-booking-reset-mode="reset"   → POSTs key+login+password to /auth/reset
 *
 * On success, the widget shows the configured success text. For the reset
 * form, it additionally swaps the form for a "Sign In" CTA pointing at the
 * configured Login Page so users can move forward immediately without
 * round-tripping back through email.
 *
 * Config from gatherGroveResetConfig (localised in ElementorManager).
 */
( function () {
	'use strict';

	const config = window.gatherGroveResetConfig || {};
	const i18n   = config.i18n || {};

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.gg-booking-login-form[data-gg-booking-reset-mode]' ).forEach( function ( form ) {
			wireForm( form );
		} );
	} );

	function wireForm( form ) {
		if ( form.dataset.ggResetWired === '1' ) return;
		form.dataset.ggResetWired = '1';

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			submitForm( form );
		} );
	}

	function submitForm( form ) {
		const mode      = form.dataset.ggBookingResetMode;
		const submitBtn = form.querySelector( '.gg-booking-login-form__submit' );
		const errorEl   = form.querySelector( '.gg-booking-login-form__error' );
		const successEl = form.querySelector( '.gg-booking-login-form__success' );

		// Reset both notice slots.
		clearNotice( errorEl );
		clearNotice( successEl );

		if ( submitBtn ) {
			submitBtn.classList.add( 'is-loading' );
			submitBtn.disabled = true;
		}

		const endpoint = mode === 'reset' ? config.resetUrl : config.resetRequestUrl;
		const payload  = buildPayload( form, mode, errorEl );

		// Client-side validation can short-circuit with a UI-only error
		// (e.g. password mismatch for the reset form) — buildPayload
		// returns null in that case after writing the message.
		if ( payload === null ) {
			if ( submitBtn ) {
				submitBtn.classList.remove( 'is-loading' );
				submitBtn.disabled = false;
			}
			return;
		}

		fetch( endpoint, {
			method:      'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce':   config.nonce || ''
			},
			body: JSON.stringify( payload )
		} )
			.then( function ( r ) {
				return r.json().then( function ( data ) {
					return { status: r.status, body: data };
				} );
			} )
			.then( function ( res ) {
				if ( res.status >= 200 && res.status < 300 && res.body && res.body.success ) {
					handleSuccess( form, mode, res.body );
					return;
				}

				const msg = ( res.body && res.body.message )
					? res.body.message
					: ( i18n.genericError || 'Something went wrong. Please try again.' );
				showNotice( errorEl, msg );
			} )
			.catch( function () {
				showNotice( errorEl, i18n.networkError || 'Network error. Please check your connection and try again.' );
			} )
			.finally( function () {
				if ( submitBtn ) {
					submitBtn.classList.remove( 'is-loading' );
					submitBtn.disabled = false;
				}
			} );
	}

	function buildPayload( form, mode, errorEl ) {
		if ( mode === 'request' ) {
			const emailEl = form.querySelector( '[name="email"]' );
			return { email: emailEl ? emailEl.value : '' };
		}

		// mode === 'reset'
		const pwEl      = form.querySelector( '[name="password"]' );
		const confirmEl = form.querySelector( '[name="password_confirm"]' );
		const pw        = pwEl ? pwEl.value : '';
		const confirm   = confirmEl ? confirmEl.value : '';

		if ( pw !== confirm ) {
			showNotice( errorEl, i18n.mismatch || 'Passwords don\'t match. Please try again.' );
			return null;
		}

		if ( pw.length < 8 ) {
			showNotice( errorEl, i18n.tooShort || 'Password must be at least 8 characters.' );
			return null;
		}

		return {
			key:      form.dataset.ggBookingKey,
			login:    form.dataset.ggBookingLogin,
			password: pw
		};
	}

	function handleSuccess( form, mode, body ) {
		const successEl  = form.querySelector( '.gg-booking-login-form__success' );
		const successTxt = form.dataset.ggBookingSuccessText
			|| ( body.message || '' )
			|| ( i18n.success || 'Success.' );

		// Hide the form inputs/submit since they're no longer relevant.
		form.querySelectorAll(
			'.gg-booking-login-form__field, .gg-booking-login-form__submit, .gg-booking-login-form__links'
		).forEach( function ( el ) {
			el.style.display = 'none';
		} );

		showNotice( successEl, successTxt );

		// Reset-form success: append a "Sign In" CTA if Login Page URL is
		// configured. Studios who left it blank get just the success text.
		if ( mode === 'reset' ) {
			const loginUrl = form.dataset.ggBookingLoginUrl;
			const ctaText  = form.dataset.ggBookingLoginCta;
			if ( loginUrl && ctaText ) {
				const cta = document.createElement( 'a' );
				cta.href = loginUrl;
				cta.className = 'gg-booking-btn gg-booking-btn--primary gg-booking-login-form__submit';
				cta.textContent = ctaText;
				cta.style.marginTop = '8px';
				form.appendChild( cta );
			}
		}
	}

	function showNotice( el, msg ) {
		if ( ! el ) return;
		el.textContent = msg;
		el.classList.add( 'is-visible' );
		el.setAttribute( 'tabindex', '-1' );
		el.focus();
	}

	function clearNotice( el ) {
		if ( ! el ) return;
		el.textContent = '';
		el.classList.remove( 'is-visible' );
	}

} )();
