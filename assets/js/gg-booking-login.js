/**
 * Gather Grove Login Widget — frontend interactions.
 *
 * Handles:
 *   - AJAX form submit (POST /gather-grove/v1/auth/login for the login panel,
 *     POST /gather-grove/v1/auth/register for the register panel)
 *   - In-place Login ↔ Register panel switching (.gg-booking-login-auth, the
 *     [data-gg-auth-switch] links) — mirrors the GGLogin modal (rule 148) but
 *     inside the widget's OWN renderer so the widget's per-instance styling
 *     applies to both panels (distinct from GGLogin, per rule 148)
 *   - Modal open/close for button-mode widgets (body-mounted overlay
 *     pattern, matched to the Calendar Popover at rule 117)
 *   - Inline error rendering with WP-style fade-in
 *   - Post-success navigation using the server-resolved redirect_url
 *     (server is the single source of truth for role routing — no
 *     client-side role logic).
 *
 * The widget exposes config via the `gatherGroveLoginConfig` global registered
 * by ElementorManager. i18n strings are plain __() server-side per
 * rule 92, since this script writes user-visible text via textContent.
 */
( function () {
	'use strict';

	const config          = window.gatherGroveLoginConfig || {};
	const i18n            = config.i18n || {};
	const loginUrl        = config.restUrl || '';
	const registerUrl     = config.registerUrl || '';
	const magicRequestUrl = config.magicRequestUrl || '';

	document.addEventListener( 'DOMContentLoaded', function () {
		// Wire every inline form on the page (login + register panels of every
		// LoginWidget instance rendered in inline mode).
		document.querySelectorAll( '.gg-booking-login-form' ).forEach( function ( form ) {
			wireForm( form );
		} );

		// Apply the configured default view to each auth container.
		document.querySelectorAll( '.gg-booking-login-auth' ).forEach( function ( auth ) {
			applyInitialView( auth );
		} );

		// Wire every button-mode trigger.
		document.querySelectorAll( '.gg-booking-login-button[data-gg-booking-login-trigger]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				openModal( btn );
			} );
		} );

		wireAccountAvatars();
	} );

	// ---------------------------------------------------------------------------
	// Account menu
	// ---------------------------------------------------------------------------

	/**
	 * Drop an avatar that failed to load so the monogram underneath shows.
	 *
	 * The PHP requests the photo with Gravatar's `d=404`, so a member who never
	 * set one gets a 404 rather than the grey mystery-person. Inspire Roots does
	 * this with an inline `onerror="this.remove()"`; that cannot survive
	 * wp_kses(), which strips every event handler, so the listener lives here.
	 *
	 * A `load`/`error` event can fire BEFORE this runs — the image is in the
	 * header and may already be settled by DOMContentLoaded. `complete` with a
	 * zero naturalWidth is the "already failed" signal, so that case is checked
	 * directly rather than waited for.
	 */
	function wireAccountAvatars() {
		document.querySelectorAll( 'img[data-gg-account-avatar]' ).forEach( function ( img ) {
			if ( img.complete && img.naturalWidth === 0 ) {
				img.remove();
				return;
			}
			img.addEventListener( 'error', function () {
				img.remove();
			} );
		} );
	}

	/**
	 * Keep the open panel inside the viewport.
	 *
	 * The panel is anchored to the pill's right edge, which is right for the
	 * header placement this is built for and wrong for a pill sitting near the
	 * left edge — there the panel hangs off the side of the screen. Measured on
	 * open rather than guessed at render time, because the widget's position is
	 * a layout outcome the server cannot know.
	 *
	 * Both classes are cleared first so a menu that is opened, the window
	 * resized, and opened again is re-measured rather than keeping a stale flip.
	 */
	function positionAccountPanel( menu ) {
		const panel = menu.querySelector( '.gg-booking-login-account__panel' );
		if ( ! panel ) return;

		panel.classList.remove( 'gg-booking-login-account__panel--flip-left', 'gg-booking-login-account__panel--flip-right' );

		const rect = panel.getBoundingClientRect();
		if ( rect.left < 8 ) {
			panel.classList.add( 'gg-booking-login-account__panel--flip-left' );
		} else if ( rect.right > document.documentElement.clientWidth - 8 ) {
			panel.classList.add( 'gg-booking-login-account__panel--flip-right' );
		}
	}

	// `toggle` fires on open AND close, and is the only reliable signal for a
	// <details> the user may also have opened by keyboard.
	document.addEventListener( 'toggle', function ( e ) {
		const menu = e.target;
		if ( ! menu.classList || ! menu.classList.contains( 'gg-booking-login-account' ) ) return;
		if ( menu.open ) positionAccountPanel( menu );
	}, true ); // capture: `toggle` does not bubble.

	// The two behaviours <details> does not provide. Both are enhancements: with
	// no JS at all the menu still opens, closes on a second click of the summary,
	// and is fully keyboard operable.
	document.addEventListener( 'click', function ( e ) {
		document.querySelectorAll( 'details.gg-booking-login-account[open]' ).forEach( function ( menu ) {
			if ( ! menu.contains( e.target ) ) menu.removeAttribute( 'open' );
		} );
	} );

	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key !== 'Escape' ) return;

		document.querySelectorAll( 'details.gg-booking-login-account[open]' ).forEach( function ( menu ) {
			menu.removeAttribute( 'open' );
			// Return focus to the control that opened it — otherwise focus is
			// orphaned on a node that just left the accessibility tree.
			const summary = menu.querySelector( 'summary' );
			if ( summary ) summary.focus();
		} );
	} );

	// Document-level delegation for the in-place Login ↔ Register switch, so it
	// works for inline panels AND transplanted modal panels (present + future).
	document.addEventListener( 'click', function ( e ) {
		const switchLink = e.target.closest( '[data-gg-auth-switch]' );
		if ( ! switchLink ) return;

		const scope = switchLink.closest( '.gg-booking-login-modal, .gg-booking-login-auth' );
		if ( ! scope ) return; // not one of ours — let the link behave normally (no-JS fallback URL)

		e.preventDefault();
		showView( scope, normalizeView( switchLink.getAttribute( 'data-gg-auth-switch' ) ), true );
	} );

	// -------------------------------------------------------------------------
	// Login / Register / Magic panel switching
	// -------------------------------------------------------------------------

	// Unknown view names collapse to 'login' — a stale attribute can never
	// hide every panel at once.
	function normalizeView( view ) {
		return ( view === 'register' || view === 'magic' ) ? view : 'login';
	}

	// Shows the requested panel ('login' | 'register' | 'magic') within a scope
	// (an auth container or a modal) and hides the others. `focus` is opt-in: a
	// user-initiated switch moves focus to the new panel (a11y), but the initial
	// page-load view must NOT steal focus (it would scroll the page to an inline
	// widget below the fold — a regression from the pre-register behaviour).
	function showView( scope, view, focus ) {
		const panels = scope.querySelectorAll( '[data-gg-auth-view]' );
		let target   = null;
		panels.forEach( function ( panel ) {
			const isMatch = panel.getAttribute( 'data-gg-auth-view' ) === view;
			panel.hidden = ! isMatch;
			if ( isMatch ) target = panel;
		} );
		if ( focus && target ) {
			const firstInput = target.querySelector( 'input:not([type="hidden"])' );
			if ( firstInput ) firstInput.focus();
		}
	}

	// Applies the server-set default view (data-gg-default-view) on load — no
	// focus (see showView).
	function applyInitialView( scope ) {
		showView( scope, normalizeView( scope.getAttribute( 'data-gg-default-view' ) ), false );
	}

	// -------------------------------------------------------------------------
	// Form submit
	// -------------------------------------------------------------------------

	function wireForm( form ) {
		// Defensive idempotency — the same form node could be picked up by
		// a re-render. Mark it after wiring so we don't double-bind.
		if ( form.dataset.ggLoginWired === '1' ) return;
		form.dataset.ggLoginWired = '1';

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			submitForm( form );
		} );
	}

	function submitForm( form ) {
		// The magic-link panel has no password field, so it forks before the
		// email+password guard below.
		if ( form.dataset.ggAuth === 'magic' ) {
			submitMagicForm( form );
			return;
		}

		const isRegister = form.dataset.ggAuth === 'register';
		const emailEl    = form.querySelector( '[name="email"]' );
		const passwordEl = form.querySelector( '[name="password"]' );
		const rememberEl = form.querySelector( '[name="remember"]' );
		const nameEl     = form.querySelector( '[name="name"]' );
		const phoneEl    = form.querySelector( '[name="phone"]' );
		const submitBtn  = form.querySelector( '.gg-booking-login-form__submit' );
		const errorEl    = form.querySelector( '.gg-booking-login-form__error' );

		if ( ! emailEl || ! passwordEl ) return;

		// Reset error state.
		if ( errorEl ) {
			errorEl.classList.remove( 'is-visible' );
			errorEl.textContent = '';
		}

		// Phone is required at registration only when the studio renders the
		// field (booking.require_phone). The server re-enforces; this is UX.
		if ( isRegister && phoneEl && phoneEl.hasAttribute( 'required' ) && '' === phoneEl.value.trim() ) {
			if ( errorEl ) {
				errorEl.textContent = i18n.phoneRequired || 'Please enter a phone number.';
				errorEl.classList.add( 'is-visible' );
			}
			phoneEl.focus();
			return;
		}

		// Loading state on submit button. Disable to prevent double-submit
		// (re-enabled in finally{} below).
		if ( submitBtn ) {
			submitBtn.classList.add( 'is-loading' );
			submitBtn.disabled = true;
		}

		// The page this sign-in was FOR, when the link carried one — e.g. a
		// Communities invite sends an existing account to
		// /sign-in/?redirect_to=<room>. Passed through untouched; the server
		// decides whether it is safe to honour (same-site frontend only).
		const redirectTo = new URLSearchParams( window.location.search ).get( 'redirect_to' ) || '';

		const endpoint = isRegister ? registerUrl : loginUrl;
		const payload  = isRegister
			? {
				name:        nameEl ? nameEl.value : '',
				email:       emailEl.value,
				password:    passwordEl.value,
				phone:       phoneEl ? phoneEl.value : '',
				redirect_to: redirectTo
			}
			: {
				email:       emailEl.value,
				password:    passwordEl.value,
				remember:    rememberEl ? rememberEl.checked : false,
				redirect_to: redirectTo
			};

		// Second step of a two-factor sign-in (rule 244): once the server has
		// asked for a code, it goes with the password on every retry.
		const codeEl = isRegister ? null : form.querySelector( '[name="two_factor_code"]' );
		if ( codeEl && '' !== codeEl.value.trim() ) {
			payload.two_factor_code = codeEl.value.trim();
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
					// Success — navigate to the server-resolved URL. The
					// server has already run LoginRedirectService so no
					// client-side role logic is needed here.
					window.location.href = res.body.redirect_url || '/';
					return;
				}

				// The password was right and the account uses two-factor login:
				// ask for the code on this form (rule 244).
				const code = res.body && res.body.code;
				if ( ! isRegister && ( 'gg_two_factor_required' === code || 'gg_two_factor_invalid' === code ) ) {
					const field = showTwoFactorStep( form, res.body );
					if ( 'gg_two_factor_invalid' === code ) {
						showError( errorEl, res.body.message || '' );
						field.value = '';
					}
					field.focus();
					return;
				}

				// Failure — surface the message returned by the API.
				const msg = ( res.body && res.body.message )
					? res.body.message
					: ( i18n.genericError || 'Login failed. Please try again.' );
				showError( errorEl, msg );
			} )
			.catch( function () {
				showError( errorEl, i18n.networkError || 'Network error. Please check your connection and try again.' );
			} )
			.finally( function () {
				if ( submitBtn ) {
					submitBtn.classList.remove( 'is-loading' );
					submitBtn.disabled = false;
				}
			} );
	}

	// Magic-link panel: POST the email to /auth/magic-request, then swap the
	// field + button for the "check your email" state (the reset widget's
	// handleSuccess pattern). The response is deliberately generic server-side
	// (no account-existence leak), so success copy comes from the widget's own
	// data-gg-magic-success with the API message as fallback.
	function submitMagicForm( form ) {
		const emailEl   = form.querySelector( '[name="email"]' );
		const hpEl      = form.querySelector( '[name="website"]' );
		const submitBtn = form.querySelector( '.gg-booking-login-form__submit' );
		const errorEl   = form.querySelector( '.gg-booking-login-form__error' );
		const successEl = form.querySelector( '.gg-booking-login-form__success' );

		if ( ! emailEl || ! magicRequestUrl ) return;

		if ( errorEl ) {
			errorEl.classList.remove( 'is-visible' );
			errorEl.textContent = '';
		}

		if ( submitBtn ) {
			submitBtn.classList.add( 'is-loading' );
			submitBtn.disabled = true;
		}

		fetch( magicRequestUrl, {
			method:      'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce':   config.nonce || ''
			},
			body: JSON.stringify( {
				email:   emailEl.value,
				website: hpEl ? hpEl.value : ''
			} )
		} )
			.then( function ( r ) {
				return r.json().then( function ( data ) {
					return { status: r.status, body: data };
				} );
			} )
			.then( function ( res ) {
				if ( res.status >= 200 && res.status < 300 && res.body && res.body.success ) {
					// Hide the input + button; the success slot takes over.
					form.querySelectorAll( '.gg-booking-login-form__field' ).forEach( function ( field ) {
						field.hidden = true;
					} );
					if ( submitBtn ) submitBtn.hidden = true;

					if ( successEl ) {
						successEl.textContent = form.dataset.ggMagicSuccess || ( res.body.message || '' );
						successEl.classList.add( 'is-visible' );
						successEl.setAttribute( 'tabindex', '-1' );
						successEl.focus();
					}
					return;
				}

				const msg = ( res.body && res.body.message )
					? res.body.message
					: ( i18n.genericError || 'Something went wrong. Please try again.' );
				showError( errorEl, msg );
			} )
			.catch( function () {
				showError( errorEl, i18n.networkError || 'Network error. Please check your connection and try again.' );
			} )
			.finally( function () {
				if ( submitBtn ) {
					submitBtn.classList.remove( 'is-loading' );
					submitBtn.disabled = false;
				}
			} );
	}

	// Reveal the two-factor code field above the submit button (once per
	// form) and return the input. The server's message is the field's hint;
	// the link goes to wp-login.php, where the 2FA plugin's own prompt runs.
	let twoFactorCount = 0;
	function showTwoFactorStep( form, body ) {
		let wrap = form.querySelector( '.gg-booking-login-form__two-factor' );
		if ( ! wrap ) {
			twoFactorCount += 1;
			const id = 'gg-login-two-factor-' + twoFactorCount;
			wrap = document.createElement( 'div' );
			wrap.className = 'gg-booking-login-form__two-factor';

			const label = document.createElement( 'label' );
			label.className = 'gg-booking-login-form__label';
			label.htmlFor = id;
			label.textContent = i18n.twoFactorLabel || 'Authentication code';

			const input = document.createElement( 'input' );
			input.className = 'gg-booking-login-form__input';
			input.type = 'text';
			input.id = id;
			input.name = 'two_factor_code';
			input.autocomplete = 'one-time-code';
			input.required = true;

			const hint = document.createElement( 'span' );
			hint.className = 'gg-booking-login-form__hint';

			wrap.appendChild( label );
			wrap.appendChild( input );
			wrap.appendChild( hint );

			const submitBtn = form.querySelector( '.gg-booking-login-form__submit' );
			if ( submitBtn ) {
				submitBtn.parentNode.insertBefore( wrap, submitBtn );
			} else {
				form.appendChild( wrap );
			}
		}

		const hintEl = wrap.querySelector( '.gg-booking-login-form__hint' );
		hintEl.textContent = ( body && 'gg_two_factor_required' === body.code && body.message ) ? body.message : '';

		const loginUrl = body && body.data && body.data.login_url;
		if ( loginUrl && ! wrap.querySelector( '.gg-booking-login-form__link' ) ) {
			const link = document.createElement( 'a' );
			link.className = 'gg-booking-login-form__link';
			link.href = loginUrl;
			link.textContent = i18n.twoFactorFallback || 'Trouble with the code? Use the standard login page.';
			wrap.appendChild( link );
		}

		return wrap.querySelector( '[name="two_factor_code"]' );
	}

	function showError( errorEl, msg ) {
		if ( ! errorEl ) return;
		errorEl.textContent = msg;
		errorEl.classList.add( 'is-visible' );
		// Move keyboard focus to the error so screen readers announce it.
		errorEl.setAttribute( 'tabindex', '-1' );
		errorEl.focus();
	}

	// -------------------------------------------------------------------------
	// Modal (button-mode) — opens in the shared GGModal primitive so the login
	// popup is cohesive with every other GG modal (same close X / overlay-click
	// / ESC / focus-trap / mobile bottom-sheet). The dialog is co-classed
	// `gg-booking-login-modal` so the widget's Modal Container + close Style
	// controls (targeting `.gg-modal.gg-booking-login-modal`) reach it, and the
	// auth-switch delegation can scope to it.
	// -------------------------------------------------------------------------

	function openModal( trigger ) {
		if ( ! window.GGModal ) return;

		// The trigger button's data attributes carry the markup we need: title
		// text, the form HTML serialised at PHP render time, and the configured
		// vertical position.
		const title    = trigger.dataset.modalTitle    || ( i18n.loginTitle || 'Log In' );
		const formHtml = trigger.dataset.modalForm     || '';
		const position = trigger.dataset.modalPosition === 'top' ? 'top' : 'center';

		if ( ! formHtml ) return;

		window.GGModal.open( {
			title:       title,
			width:       'narrow',
			position:    position,
			dialogClass: 'gg-booking-login-modal',
			// Form HTML is rendered + escaped by the widget's PHP; GGModal just
			// drops it into the modal body via innerHTML.
			content:     formHtml,
			onMount: function ( body ) {
				// Wire the freshly-inserted form(s). When sign-up is enabled there
				// are TWO panels (login + register) wrapped in .gg-booking-login-auth.
				body.querySelectorAll( '.gg-booking-login-form' ).forEach( wireForm );
				const auth = body.querySelector( '.gg-booking-login-auth' );
				if ( auth ) applyInitialView( auth );

				// Focus the first input of the VISIBLE panel (runs after GGModal's
				// own focusFirst, which can land on a hidden panel's field). The
				// :not([hidden]) scope avoids focusing an input in the hidden panel.
				setTimeout( function () {
					const firstInput = body.querySelector( '.gg-booking-login-form:not([hidden]) input[type="email"], .gg-booking-login-form:not([hidden]) input[type="text"], .gg-booking-login-form:not([hidden]) input[type="password"]' );
					if ( firstInput ) firstInput.focus();
				}, 60 );
			}
		} );
	}

} )();
