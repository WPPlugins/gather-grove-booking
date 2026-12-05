/**
 * Gather Grove — Frontend JavaScript
 * Version: 0.1.0
 *
 * Localised configuration is available via the `gatherGrove` global:
 *   gatherGrove.restUrl  — REST namespace URL
 *   gatherGrove.nonce    — wp_rest nonce
 *   gatherGrove.i18n     — translated strings
 *
 * Responsibilities:
 *   - Schedule widget filter form, including the date range buttons and
 *     custom date picker (all handled by native GET submission / anchor
 *     navigation; this file just listens for live seat-count refreshes)
 *   - Dashboard cancel buttons (REST POST + DOM update)
 *   - Refresh of schedule cards on the gg:booking:confirmed custom event
 */

( function () {
	'use strict';

	// gatherGrove.i18n (Frontend\\Assets::localize_core_config) with an
	// English fallback; ggCoreH() is the same, HTML-escaped for templates.
	function ggCoreT( key, fallback ) {
		var c = window.gatherGrove;
		return ( c && c.i18n && c.i18n[ key ] ) || fallback;
	}
	function ggCoreH( key, fallback ) {
		return String( ggCoreT( key, fallback ) ).replace( /[&<>"']/g, function ( ch ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ ch ];
		} );
	}

	if ( typeof window.gatherGrove === 'undefined' ) {
		return;
	}

	var config = window.gatherGrove;

	// -----------------------------------------------------------------------
	// Dashboard cancel buttons
	// -----------------------------------------------------------------------

	function bindCancelButtons() {
		var buttons = document.querySelectorAll( '.gg-booking-dashboard__cancel-btn' );

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function ( event ) {
				event.preventDefault();

				var bookingId = btn.getAttribute( 'data-booking-id' );
				if ( ! bookingId ) {
					return;
				}

				// Client's-choice refund terms (rule 184): the client picks
				// studio credit or a refund before anything is cancelled.
				if ( btn.getAttribute( 'data-refund-choice' ) === '1' ) {
					openRefundChoice( btn, bookingId );
					return;
				}

				// Per-booking prompt (1.184.0): late cancel, or where the money goes.
				if ( ! window.confirm( btn.getAttribute( 'data-confirm' ) || config.i18n.cancelConfirm ) ) {
					return;
				}

				sendCancel( btn, bookingId, '' );
			} );
		} );
	}

	/**
	 * Inline "where should your money go?" step (rule 184). Built with
	 * textContent only — the prompt is server text, never markup.
	 */
	function openRefundChoice( btn, bookingId ) {
		var host = btn.parentNode;
		if ( ! host || host.querySelector( '.gg-booking-dashboard__refund-choice' ) ) {
			return;
		}
		var i18n = config.i18n || {};
		var box = document.createElement( 'div' );
		box.className = 'gg-booking-dashboard__refund-choice';
		box.setAttribute( 'role', 'group' );

		var prompt = document.createElement( 'p' );
		prompt.textContent = btn.getAttribute( 'data-confirm' ) || i18n.cancelConfirm || '';
		box.appendChild( prompt );

		var name = 'gg-refund-to-' + bookingId;
		[ [ 'credit', i18n.refundChoiceCredit || 'Studio credit' ], [ 'card', i18n.refundChoiceCard || 'Refund to my card' ] ].forEach( function ( opt, i ) {
			var label = document.createElement( 'label' );
			label.style.display = 'block';
			var input = document.createElement( 'input' );
			input.type = 'radio';
			input.name = name;
			input.value = opt[ 0 ];
			input.checked = i === 0;
			label.appendChild( input );
			label.appendChild( document.createTextNode( ' ' + opt[ 1 ] ) );
			box.appendChild( label );
		} );

		var yes = document.createElement( 'button' );
		yes.type = 'button';
		yes.className = 'gg-booking-btn gg-booking-btn--secondary gg-booking-dashboard__refund-choice-yes';
		yes.textContent = i18n.refundChoiceConfirm || 'Cancel booking';
		var no = document.createElement( 'button' );
		no.type = 'button';
		no.className = 'gg-booking-btn gg-booking-btn--link gg-booking-dashboard__refund-choice-no';
		no.textContent = i18n.refundChoiceKeep || 'Keep it';
		box.appendChild( yes );
		box.appendChild( document.createTextNode( ' ' ) );
		box.appendChild( no );

		no.addEventListener( 'click', function () {
			box.parentNode.removeChild( box );
			btn.hidden = false;
		} );
		yes.addEventListener( 'click', function () {
			var picked = box.querySelector( 'input[name="' + name + '"]:checked' );
			box.parentNode.removeChild( box );
			btn.hidden = false;
			sendCancel( btn, bookingId, picked ? picked.value : 'credit' );
		} );

		btn.hidden = true;
		host.insertBefore( box, btn.nextSibling );
	}

	function sendCancel( btn, bookingId, refundTo ) {
		btn.disabled = true;
		btn.innerHTML = '<span class="gg-booking-spinner"></span>';

		var payload = { reason: 'Cancelled from dashboard' };
		if ( refundTo ) {
			payload.refund_to = refundTo;
		}

		fetch( config.restUrl + 'bookings/' + bookingId + '/cancel', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			},
			body: JSON.stringify( payload )
		} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'Cancel failed' );
				}
				return response.json();
			} )
			.then( function ( data ) {
				var card = btn.closest( '.gg-booking-dashboard__booking-card' );
				if ( card ) {
					// Say what happened (refund / credit / late cancel)
					// before the card fades — 1.184.0.
					var note = document.createElement( 'p' );
					note.className = 'gg-booking-dashboard__cancel-result';
					note.setAttribute( 'role', 'status' );
					note.textContent = ( data && data.message ) || '';
					if ( note.textContent && card.parentNode ) {
						card.parentNode.insertBefore( note, card );
					}
					card.style.transition = 'opacity 0.3s ease';
					card.style.opacity = '0';
					setTimeout( function () {
						if ( card.parentNode ) {
							card.parentNode.removeChild( card );
						}
					}, 300 );
				}
			} )
			.catch( function () {
				btn.disabled = false;
				btn.textContent = config.i18n.cancelError;
			} );
	}

	// -----------------------------------------------------------------------
	// Live seat-count refresh on booking confirmed
	// -----------------------------------------------------------------------

	function refreshSessionCard( sessionId ) {
		var card = document.querySelector( '.gg-booking-schedule-card[data-session-id="' + sessionId + '"]' );
		if ( ! card ) {
			return;
		}

		fetch( config.restUrl + 'sessions/' + sessionId + '/availability', {
			method: 'GET',
			credentials: 'same-origin'
		} )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( data ) {
				if ( ! data ) {
					return;
				}
				var capacityEl = card.querySelector( '.gg-booking-schedule-card__capacity' );
				if ( ! capacityEl ) {
					return;
				}
				if ( data.seats_available <= 0 ) {
					capacityEl.classList.add( 'gg-booking-schedule-card__capacity--full' );
					capacityEl.textContent = ggCoreT( 'full', 'Full' );
				} else {
					capacityEl.setAttribute( 'data-seats-remaining', String( data.seats_available ) );
					capacityEl.textContent =
						data.seats_available + ( data.seats_available === 1 ? ' spot left' : ' spots left' );
				}
			} );
	}

	document.addEventListener( 'gg:booking:confirmed', function ( event ) {
		var sessionId = event.detail && event.detail.sessionId;
		if ( sessionId ) {
			refreshSessionCard( sessionId );
		}
	} );

	// -----------------------------------------------------------------------
	// Dashboard membership cancel buttons
	// -----------------------------------------------------------------------

	function bindMembershipCancelButtons() {
		var buttons = document.querySelectorAll( '.gg-booking-cancel-membership' );

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( ! window.confirm(
					config.i18n.cancelMembershipConfirm ||
					'Cancel your membership? You will keep access until the end of your current billing period.'
				) ) {
					return;
				}

				var id = btn.dataset.id;
				btn.disabled = true;
				btn.textContent = config.i18n.cancelling || 'Cancelling\u2026';

				fetch( config.restUrl + 'memberships/cancel', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					},
					body: JSON.stringify( {
						client_package_id: parseInt( id, 10 ),
						immediate: false
					} )
				} )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) {
						if ( data.status === 'cancelled' ) {
							window.location.reload();
						} else {
							window.alert( config.i18n.cancelMembershipError || 'Cancellation failed.' );
							btn.disabled = false;
							btn.textContent = config.i18n.cancelMembership || 'Cancel Membership';
						}
					} )
					.catch( function () {
						btn.disabled = false;
						btn.textContent = config.i18n.cancelMembership || 'Cancel Membership';
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Dashboard "Change how you pay" (1.76.0)
	// -----------------------------------------------------------------------

	function bindBillingOptionButtons() {
		var buttons = document.querySelectorAll( '.gg-booking-save-billing-options' );

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var id   = parseInt( btn.dataset.id, 10 );
				var fold = btn.closest( '.gg-booking-membership-card__billing-fold' );
				if ( ! id || ! fold ) {
					return;
				}

				var feedback = fold.querySelector( '.gg-booking-billing-options__feedback' );
				var cadence  = fold.querySelector( 'input[name="gg_billing_cadence_' + id + '"]:checked' );
				var collect  = fold.querySelector( 'input[name="gg_billing_collection_' + id + '"]:checked' );

				var body = { client_package_id: id };
				if ( cadence ) {
					body.cadence = cadence.value;
				}
				if ( collect ) {
					body.collection_method = collect.value;
				}

				var originalLabel = btn.textContent;
				btn.disabled    = true;
				btn.textContent = config.i18n.saving || 'Saving…';
				if ( feedback ) {
					feedback.textContent = '';
					feedback.className   = 'gg-booking-billing-options__feedback';
				}

				fetch( config.restUrl + 'memberships/billing-options', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					},
					body: JSON.stringify( body )
				} )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) {
						btn.disabled    = false;
						btn.textContent = originalLabel;

						// A refusal carries a real explanation ("add a card
						// first"), so show it rather than a generic failure.
						var ok  = data && ( data.status === 'ok' || data.status === 'unchanged' );
						var msg = ( data && data.message ) || ( config.i18n.billingChangeError || 'We could not save that. Please try again.' );

						if ( feedback ) {
							feedback.textContent = msg;
							feedback.className   = 'gg-booking-billing-options__feedback'
								+ ( ok ? ' is-ok' : ' is-error' );
						}

						// Reload on a real change so the card restates the new
						// arrangement from the server rather than from here.
						if ( data && data.status === 'ok' ) {
							setTimeout( function () { window.location.reload(); }, 1600 );
						}
					} )
					.catch( function () {
						btn.disabled    = false;
						btn.textContent = originalLabel;
						if ( feedback ) {
							feedback.textContent = config.i18n.billingChangeError || 'We could not save that. Please try again.';
							feedback.className   = 'gg-booking-billing-options__feedback is-error';
						}
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Dashboard "Change your rate" — sliding-scale memberships (1.98.0)
	// -----------------------------------------------------------------------

	function bindRateChangeButtons() {
		var buttons = document.querySelectorAll( '.gg-booking-save-rate' );

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var id   = parseInt( btn.dataset.id, 10 );
				var fold = btn.closest( '.gg-booking-rate-change' );
				if ( ! id || ! fold ) {
					return;
				}

				var feedback = fold.querySelector( '.gg-booking-billing-options__feedback' );
				var input    = fold.querySelector( '.gg-booking-rate-change__amount' );
				var amount   = input ? parseFloat( input.value ) : NaN;

				if ( isNaN( amount ) || amount <= 0 ) {
					if ( feedback ) {
						feedback.textContent = config.i18n.rateChangeInvalid || 'Please enter an amount.';
						feedback.className   = 'gg-booking-billing-options__feedback is-error';
					}
					return;
				}

				var originalLabel = btn.textContent;
				btn.disabled    = true;
				btn.textContent = config.i18n.saving || 'Saving…';
				if ( feedback ) {
					feedback.textContent = '';
					feedback.className   = 'gg-booking-billing-options__feedback';
				}

				fetch( config.restUrl + 'memberships/rate', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					},
					body: JSON.stringify( {
						client_package_id: id,
						chosen_amount:     amount
					} )
				} )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) {
						btn.disabled    = false;
						btn.textContent = originalLabel;

						// A refusal names the band ("the minimum for this
						// membership is …"), so show the server's own words.
						var ok  = data && ( data.status === 'ok' || data.status === 'unchanged' );
						var msg = ( data && data.message ) || ( config.i18n.rateChangeError || 'We could not save that. Please try again.' );

						if ( feedback ) {
							feedback.textContent = msg;
							feedback.className   = 'gg-booking-billing-options__feedback'
								+ ( ok ? ' is-ok' : ' is-error' );
						}

						// Reload on a real change so the card announces the
						// pending rate from the server rather than from here.
						if ( data && data.status === 'ok' ) {
							setTimeout( function () { window.location.reload(); }, 1600 );
						}
					} )
					.catch( function () {
						btn.disabled    = false;
						btn.textContent = originalLabel;
						if ( feedback ) {
							feedback.textContent = config.i18n.rateChangeError || 'We could not save that. Please try again.';
							feedback.className   = 'gg-booking-billing-options__feedback is-error';
						}
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Pay ahead — pay next month's membership now (tuition billing §7)
	// -----------------------------------------------------------------------

	// The server works out the amount from the viewer's own memberships; the
	// button only names WHICH group (payer's Stripe customer + due date). On
	// success we leave for Stripe's hosted Checkout and come back to this page.
	function bindPayAheadButtons() {
		document.querySelectorAll( '.gg-booking-pay-ahead__pay' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var row      = btn.closest( '.gg-booking-pay-ahead__row' );
				var feedback = row ? row.querySelector( '.gg-booking-pay-ahead__feedback' ) : null;
				var label    = btn.textContent;

				btn.disabled    = true;
				btn.textContent = config.i18n.payAheadStarting || 'Opening secure payment…';
				if ( feedback ) {
					feedback.textContent = '';
				}

				fetch( config.restUrl + 'memberships/pay-ahead', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					},
					body: JSON.stringify( {
						customer: btn.dataset.customer || '',
						due: btn.dataset.due || '',
						method: btn.dataset.method || '',
						return_url: window.location.href
					} )
				} )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) {
						// Paid with the saved card: reload so the panel says so
						// from the server rather than from here.
						if ( data && 'credited' === data.status ) {
							window.location.reload();
							return;
						}
						if ( data && data.url ) {
							window.location.assign( data.url );
							return;
						}
						btn.disabled    = false;
						btn.textContent = label;
						if ( feedback ) {
							feedback.textContent = ( data && data.message ) || ( config.i18n.payAheadError || 'We could not start the payment. Please try again.' );
						}
					} )
					.catch( function () {
						btn.disabled    = false;
						btn.textContent = label;
						if ( feedback ) {
							feedback.textContent = config.i18n.payAheadError || 'We could not start the payment. Please try again.';
						}
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Dashboard payment methods — add / choose / remove a card (1.77.0)
	// -----------------------------------------------------------------------

	function bindPaymentMethods() {
		var root = document.querySelector( '[data-gg-payment-methods]' );
		if ( ! root ) {
			return;
		}

		var form     = root.querySelector( '.gg-booking-payment-methods__form' );
		var mount    = root.querySelector( '.gg-booking-payment-methods__card-element' );
		var cardErr  = root.querySelector( '.gg-booking-payment-methods__card-errors' );
		var feedback = root.querySelector( '.gg-booking-payment-methods__feedback' );
		var addBtn   = root.querySelector( '.gg-booking-pm-add' );
		var bankBtn  = root.querySelector( '.gg-booking-pm-add-bank' );
		var saveBtn  = root.querySelector( '.gg-booking-pm-save' );
		var cancelBtn = root.querySelector( '.gg-booking-pm-cancel' );

		var stripe      = null;
		var cardElement = null;

		function say( msg, isError ) {
			if ( ! feedback ) {
				return;
			}
			feedback.textContent = msg || '';
			feedback.className   = 'gg-booking-payment-methods__feedback'
				+ ( msg ? ( isError ? ' is-error' : ' is-ok' ) : '' );
		}

		function post( path, body ) {
			return fetch( config.restUrl + path, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce
				},
				body: JSON.stringify( body || {} )
			} ).then( function ( r ) {
				return r.json().then( function ( data ) {
					return { ok: r.ok, data: data };
				} );
			} );
		}

		// Stripe Elements is built only when someone chooses to add a card, so
		// simply viewing the dashboard costs nothing.
		function mountCardField() {
			if ( cardElement ) {
				return true;
			}
			var key = config.stripePublishableKey
				|| ( window.gatherGroveBooking && window.gatherGroveBooking.stripePublishableKey );

			if ( ! key || typeof window.Stripe !== 'function' ) {
				say( config.i18n.stripeUnavailable || 'Card payments are not available right now.', true );
				return false;
			}

			stripe      = window.Stripe( key );
			cardElement = stripe.elements().create( 'card' );
			cardElement.mount( mount );
			cardElement.on( 'change', function ( e ) {
				if ( cardErr ) {
					cardErr.textContent = e.error ? e.error.message : '';
				}
			} );
			return true;
		}

		if ( addBtn ) {
			addBtn.addEventListener( 'click', function () {
				say( '' );
				if ( ! mountCardField() ) {
					return;
				}
				form.hidden      = false;
				addBtn.hidden    = true;
				if ( bankBtn ) {
					bankBtn.hidden = true;
				}
			} );
		}

		if ( cancelBtn ) {
			cancelBtn.addEventListener( 'click', function () {
				form.hidden   = true;
				addBtn.hidden = false;
				if ( bankBtn ) {
					bankBtn.hidden = false;
				}
				if ( cardErr ) {
					cardErr.textContent = '';
				}
				say( '' );
			} );
		}

		// Adding a bank account never mounts an Element. Stripe collects the
		// account itself — either through the member's online banking, or by
		// hand — so there is no field of ours to render and no Save step: the
		// whole exchange happens inside Stripe's own dialog.
		if ( bankBtn ) {
			bankBtn.addEventListener( 'click', function () {
				var key = config.stripePublishableKey
					|| ( window.gatherGroveBooking && window.gatherGroveBooking.stripePublishableKey );

				if ( ! key || typeof window.Stripe !== 'function' ) {
					say( config.i18n.stripeUnavailable || 'Payments are not available right now.', true );
					return;
				}

				if ( ! stripe ) {
					stripe = window.Stripe( key );
				}

				if ( typeof stripe.collectBankAccountForSetup !== 'function' ) {
					say(
						config.i18n.bankUnavailable
							|| 'Adding a bank account is not available in this browser.',
						true
					);
					return;
				}

				var original = bankBtn.textContent;
				var outcome  = 'saved'; // 'saved' | 'cancelled' | 'pending'

				bankBtn.disabled    = true;
				bankBtn.textContent = config.i18n.saving || 'Saving…';
				say( '' );

				function restore() {
					bankBtn.disabled    = false;
					bankBtn.textContent = original;
				}

				post( 'payment-methods/setup-intent', { type: 'us_bank_account' } )
					.then( function ( res ) {
						if ( ! res.ok || ! res.data.client_secret ) {
							throw new Error( res.data.message || 'Could not start adding a bank account.' );
						}

						var billing = res.data.billing_details || {};

						return stripe.collectBankAccountForSetup( {
							clientSecret: res.data.client_secret,
							params: {
								payment_method_type: 'us_bank_account',
								payment_method_data: {
									billing_details: {
										name: billing.name || '',
										email: billing.email || ''
									}
								}
							},
							expand: [ 'payment_method' ]
						} );
					} )
					.then( function ( result ) {
						if ( result.error ) {
							throw new Error( result.error.message );
						}

						// Closing Stripe's dialog without choosing an account
						// is a cancel, not a failure — say nothing and put the
						// button back.
						if ( ! result.setupIntent
							|| 'requires_payment_method' === result.setupIntent.status ) {
							outcome = 'cancelled';
							return null;
						}

						// The member has picked an account; confirming it is
						// what records their authorisation for us to debit it.
						return stripe.confirmUsBankAccountSetup( result.setupIntent.client_secret );
					} )
					.then( function ( confirmed ) {
						if ( 'cancelled' === outcome ) {
							return null;
						}

						if ( confirmed.error ) {
							throw new Error( confirmed.error.message );
						}

						var intent = confirmed.setupIntent || {};

						// Typed-by-hand accounts land here: verified by two
						// small deposits over the next day or two. The account
						// is NOT chargeable yet, so making it the default now
						// would point every membership at something that
						// cannot pay — the exact silent breakage the removal
						// guard exists to prevent.
						if ( 'requires_action' === intent.status ) {
							outcome = 'pending';
							return null;
						}

						return post( 'payment-methods/default', {
							payment_method_id: intent.payment_method
						} );
					} )
					.then( function () {
						// Closing Stripe's dialog is a cancel, not a failure:
						// put the button back and say nothing.
						if ( 'cancelled' === outcome ) {
							restore();
							return;
						}

						// Both 'saved' and 'pending' re-render from the server
						// — pending needs the "awaiting verification" row, and
						// only the server knows it is there.
						window.location.reload();
					} )
					.catch( function ( err ) {
						restore();
						say( err.message || ( config.i18n.genericError || 'Something went wrong.' ), true );
					} );
			} );
		}

		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', function () {
				if ( ! cardElement || ! stripe ) {
					return;
				}

				var original = saveBtn.textContent;
				saveBtn.disabled    = true;
				saveBtn.textContent = config.i18n.saving || 'Saving…';
				say( '' );

				// A SetupIntent keeps the card details in the browser's
				// conversation with Stripe — they never reach our server.
				post( 'payment-methods/setup-intent' )
					.then( function ( res ) {
						if ( ! res.ok || ! res.data.client_secret ) {
							throw new Error( res.data.message || 'Could not start adding a card.' );
						}
						return stripe.confirmCardSetup( res.data.client_secret, {
							payment_method: { card: cardElement }
						} );
					} )
					.then( function ( result ) {
						if ( result.error ) {
							throw new Error( result.error.message );
						}

						// Make the newly saved card the one future invoices
						// use — adding a card and then still being charged the
						// old one would be its own surprise.
						return post( 'payment-methods/default', {
							payment_method_id: result.setupIntent.payment_method
						} );
					} )
					.then( function () {
						window.location.reload();
					} )
					.catch( function ( err ) {
						saveBtn.disabled    = false;
						saveBtn.textContent = original;
						say( err.message || ( config.i18n.genericError || 'Something went wrong.' ), true );
					} );
			} );
		}

		root.querySelectorAll( '.gg-booking-pm-default' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				btn.disabled = true;
				post( 'payment-methods/default', { payment_method_id: btn.dataset.pm } )
					.then( function ( res ) {
						if ( res.ok ) {
							window.location.reload();
						} else {
							btn.disabled = false;
							say( res.data.message || ( config.i18n.genericError || 'Something went wrong.' ), true );
						}
					} )
					.catch( function () {
						btn.disabled = false;
						say( config.i18n.genericError || 'Something went wrong.', true );
					} );
			} );
		} );

		root.querySelectorAll( '.gg-booking-pm-remove' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( ! window.confirm(
					config.i18n.removeCardConfirm || 'Remove this card?'
				) ) {
					return;
				}

				btn.disabled = true;
				post( 'payment-methods/detach', { payment_method_id: btn.dataset.pm } )
					.then( function ( res ) {
						if ( res.ok ) {
							window.location.reload();
						} else {
							// A refusal here is meaningful ("this is the only
							// card and a membership charges it") — show it.
							btn.disabled = false;
							say( res.data.message || ( config.i18n.genericError || 'Something went wrong.' ), true );
						}
					} )
					.catch( function () {
						btn.disabled = false;
						say( config.i18n.genericError || 'Something went wrong.', true );
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Dashboard "Leave Waitlist" buttons
	// -----------------------------------------------------------------------

	function bindWaitlistLeaveButtons() {
		var buttons = document.querySelectorAll( '.gg-booking-dashboard__leave-waitlist-btn' );

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var waitlistId = btn.getAttribute( 'data-waitlist-id' );
				if ( ! waitlistId ) {
					return;
				}

				var confirmMsg = ( config.i18n && config.i18n.leaveWaitlistConfirm ) ||
					'Leave the waitlist for this class?';
				if ( ! window.confirm( confirmMsg ) ) {
					return;
				}

				var originalText = btn.textContent;
				btn.disabled    = true;
				btn.textContent = ( config.i18n && config.i18n.leaving ) || 'Leaving…';

				fetch( config.restUrl + 'waitlist/' + waitlistId + '/leave', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					}
				} )
					.then( function ( r ) { return r.json().then( function ( data ) { return { ok: r.ok, body: data }; } ); } )
					.then( function ( result ) {
						if ( ! result.ok ) {
							throw new Error( ( result.body && result.body.message ) || 'Leave failed.' );
						}
						var card = btn.closest( '.gg-booking-dashboard__booking-card' );
						var section = btn.closest( '.gg-booking-dashboard__section' );
						if ( card ) {
							card.style.transition = 'opacity 0.3s ease';
							card.style.opacity    = '0';
							setTimeout( function () {
								if ( card.parentNode ) {
									card.parentNode.removeChild( card );
								}
								// Hide section entirely once empty.
								if ( section && ! section.querySelector( '.gg-booking-dashboard__booking-card' ) ) {
									section.parentNode.removeChild( section );
								}
							}, 300 );
						}
					} )
					.catch( function ( err ) {
						btn.disabled    = false;
						btn.textContent = originalText;
						window.alert( err.message || ( config.i18n && config.i18n.leaveWaitlistError ) || 'Something went wrong.' );
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Dashboard waiver sign buttons — open the waiver in GGModal, review +
	// agree, then POST the signature. Reuses GET /waivers/{id} (content) and
	// POST /waivers/{id}/sign (version-matched). On success the originating
	// card flips to "Signed" without a reload.
	// -----------------------------------------------------------------------

	function bindWaiverSignButtons() {
		if ( typeof window.GGModal === 'undefined' ) {
			return;
		}
		// Delegated (not per-button) so sign buttons injected after load — the
		// appointment / booking waiver gates, including ones rendered inside a
		// GGModal-hosted form — bind automatically.
		document.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '.gg-booking-sign-waiver-btn' );
			if ( ! btn ) {
				return;
			}
			e.preventDefault();
			var waiverId = btn.getAttribute( 'data-waiver-id' );
			var version  = btn.getAttribute( 'data-version' ) || '';
			if ( ! waiverId ) {
				return;
			}
			// Who the signature is FOR. Present on the dashboard's household rows
			// (a guardian signing for a dependent); absent on the booking /
			// appointment gate buttons, where the signer is always the booker.
			// The server re-authorises it via can_manage() regardless.
			openWaiverModal( waiverId, version, btn, btn.getAttribute( 'data-client-id' ) );
		} );
	}

	function openWaiverModal( waiverId, fallbackVersion, triggerBtn, forClientId ) {
		var i18n = config.i18n || {};

		fetch( config.restUrl + 'waivers/' + encodeURIComponent( waiverId ), {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': config.nonce }
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( waiver ) {
				if ( ! waiver || ! waiver.id ) {
					throw new Error();
				}

				var version = waiver.version || fallbackVersion;

				// A form waiver (#307/#308) is never signed by the agree box —
				// the sign endpoint refuses it. Its form opens here instead;
				// the submission records the signature server-side
				// (FormWaiverBridge, for this signed-in member or the household
				// member the link names).
				if ( waiver.form_backed && window.GGWaiverFormStep ) {
					openWaiverFormModal( waiver, triggerBtn, forClientId );
					return;
				}

				// Build the modal body as a detached element (GGModal accepts an
				// HTMLElement). waiver.content is server-sanitised the_content HTML.
				var wrap = document.createElement( 'div' );
				wrap.className = 'gg-booking-waiver-modal';

				var body = document.createElement( 'div' );
				body.className = 'gg-booking-waiver-modal__content';
				body.innerHTML = waiver.content || '';
				wrap.appendChild( body );

				var agree = document.createElement( 'label' );
				agree.className = 'gg-booking-waiver-modal__agree';
				var cb = document.createElement( 'input' );
				cb.type = 'checkbox';
				cb.className = 'gg-booking-waiver-modal__agree-cb';
				agree.appendChild( cb );
				var agreeText = document.createElement( 'span' );
				agreeText.textContent = i18n.waiverAgree || 'I have read and agree to this waiver.';
				agree.appendChild( agreeText );
				wrap.appendChild( agree );

				var actions = document.createElement( 'div' );
				actions.className = 'gg-booking-waiver-modal__actions';
				var signBtn = document.createElement( 'button' );
				signBtn.type = 'button';
				signBtn.className = 'gg-booking-btn gg-booking-btn--primary gg-booking-waiver-modal__sign';
				signBtn.textContent = i18n.waiverSign || 'Agree & Sign';
				signBtn.disabled = true;
				actions.appendChild( signBtn );
				var feedback = document.createElement( 'span' );
				feedback.className = 'gg-booking-waiver-modal__feedback';
				actions.appendChild( feedback );
				wrap.appendChild( actions );

				cb.addEventListener( 'change', function () {
					signBtn.disabled = ! cb.checked;
				} );

				signBtn.addEventListener( 'click', function () {
					signBtn.disabled    = true;
					signBtn.textContent = i18n.waiverSigning || 'Signing…';
					feedback.textContent = '';

					fetch( config.restUrl + 'waivers/' + encodeURIComponent( waiverId ) + '/sign', {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': config.nonce
						},
						body: JSON.stringify( ( function () {
							var payload = { version: version };
							// Only sent when the row names someone other than the
							// viewer. Omitted entirely otherwise, so the guest and
							// booking-gate paths post exactly what they always did.
							var forId = parseInt( forClientId, 10 );
							if ( forId > 0 ) {
								payload.book_for_client_id = forId;
							}
							return payload;
						} )() )
					} )
						.then( function ( r ) {
							return r.json().then( function ( j ) { return { ok: r.ok, body: j }; } );
						} )
						.then( function ( res ) {
							if ( ! res.ok || ! res.body || ! res.body.signed ) {
								throw new Error( res.body && res.body.message ? res.body.message : '' );
							}
							markWaiverSigned( triggerBtn );
							window.GGModal.close();
							// Gate contexts (appointment / class booking) carry
							// data-gg-reload — reload so the gate re-evaluates and
							// the booker appears once all required waivers are signed.
							if ( triggerBtn && triggerBtn.getAttribute( 'data-gg-reload' ) ) {
								window.location.reload();
							}
						} )
						.catch( function ( err ) {
							feedback.textContent = err.message || i18n.waiverError || 'Could not record your signature. Please try again.';
							feedback.style.color = 'var(--gg-color-error)';
							signBtn.disabled    = false;
							signBtn.textContent = i18n.waiverSign || 'Agree & Sign';
						} );
				} );

				window.GGModal.open( {
					title:   waiver.title || '',
					width:   'medium',
					content: wrap
				} );
			} )
			.catch( function () {
				window.GGModal.open( {
					width:   'narrow',
					content: '<p class="gg-modal__error">'
						+ ( i18n.waiverError || 'Could not load the waiver. Please try again.' )
						+ '</p>'
				} );
			} );
	}

	function openWaiverFormModal( waiver, triggerBtn, forClientId ) {
		var i18n = config.i18n || {};
		var wrap = document.createElement( 'div' );
		wrap.className = 'gg-booking-waiver-modal gg-booking-waiver-modal--form';

		var step = null;
		window.GGModal.open( {
			title:   waiver.title || '',
			width:   'medium',
			content: wrap,
			// Closing the modal any way (X, Escape, overlay) stops listening.
			onClose: function () {
				if ( step ) {
					step.destroy();
				}
			}
		} );

		step = window.GGWaiverFormStep.render( wrap, {
			waiver:          waiver,
			restUrl:         config.restUrl,
			nonce:           config.nonce,
			bookForClientId: parseInt( forClientId, 10 ) || 0,
			i18n:            i18n,
			onBack:          function () {
				window.GGModal.close();
			},
			onSubmitted:     function () {
				if ( triggerBtn ) {
					markWaiverSigned( triggerBtn );
				}
				window.GGModal.close();
				if ( triggerBtn && triggerBtn.getAttribute( 'data-gg-reload' ) ) {
					window.location.reload();
				}
			}
		} );

	}

	function markWaiverSigned( triggerBtn ) {
		var card = triggerBtn.closest( '.gg-booking-dashboard__waiver-card' );
		if ( ! card ) {
			return;
		}
		var status = card.querySelector( '.gg-booking-waiver-status' );
		if ( status ) {
			status.className   = 'gg-badge gg-badge--success gg-booking-waiver-status';
			status.textContent = ( config.i18n && config.i18n.waiverSigned ) || 'Signed';
		}
		triggerBtn.textContent = ( config.i18n && config.i18n.waiverResign ) || 'View / Re-sign';
	}

	// -----------------------------------------------------------------------
	// T&C modal
	// -----------------------------------------------------------------------

	function bindTncModal() {
		var host   = document.getElementById( 'gg-booking-tnc-host' );
		var fields = document.getElementById( 'gg-booking-tnc-fields' );

		// Open in the shared GGModal primitive. The fields node is moved out of
		// the hidden host on open; onClose rescues it back before GGModal clears
		// its body. GGModal owns the close X / overlay-click / ESC. Title is
		// carried server-side (already translated) on the node's data attribute.
		var trigger = document.querySelector( '.gg-booking-tnc-modal-trigger' );
		if ( trigger && fields && window.GGModal ) {
			trigger.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				window.GGModal.open( {
					title:   fields.getAttribute( 'data-gg-title' ) || '',
					width:   'medium',
					content: fields,
					onClose: function () {
						if ( host ) {
							host.appendChild( fields );
						}
					}
				} );
			} );
		}

		var acceptBtn = document.getElementById( 'gg-booking-tnc-accept' );
		if ( acceptBtn ) {
			acceptBtn.addEventListener( 'click', function () {
				var checkbox = document.getElementById( 'gg_tnc_accepted' );
				if ( checkbox ) {
					checkbox.checked = true;
				}
				if ( window.GGModal ) {
					window.GGModal.close();
				}
			} );
		}
	}

	// -----------------------------------------------------------------------
	// Dashboard tabs
	// -----------------------------------------------------------------------

	/**
	 * Wire a dashboard's tab bar, and make its tabs ADDRESSABLE.
	 *
	 * The tabs were click-only, which meant a portal tab was not a place you
	 * could send anyone: no URL named it, so "the Community tab" could only
	 * ever be described in words. That blocked linking to a tab from a site's
	 * own header menu, from an email, or from another plugin — and every tab
	 * any plugin registers on the ADR 0005 / instructor seams inherits the
	 * same limitation.
	 *
	 * `/my-account/#community` now opens on that tab, clicking a tab records
	 * it in the URL (replaceState, so the back button still leaves the page
	 * rather than walking the tabs), and the hash stays live afterwards.
	 *
	 * The hash is untrusted input: it is only ever COMPARED against tab ids
	 * that already exist in the DOM, never interpolated into a selector or any
	 * markup, and an unrecognised value leaves the default tab alone.
	 *
	 * @param {string}   tabSelector   CSS class of the tab buttons.
	 * @param {string}   dataKey       dataset key holding the tab id.
	 * @param {string}   panelSelector CSS class of the panels.
	 * @param {string}   panelPrefix   Panel id prefix, joined to the tab id.
	 * @param {string}   hiddenClass   Class marking a hidden panel.
	 * @param {string}   activeClass   Class marking the active tab.
	 * @param {Function} [onShow]      Called with the tab id once it is visible.
	 */
	function bindAddressableTabs( tabSelector, dataKey, panelSelector, panelPrefix, hiddenClass, activeClass, onShow ) {
		var tabs = Array.prototype.slice.call( document.querySelectorAll( tabSelector ) );
		if ( ! tabs.length ) {
			return;
		}

		function show( target, recordInUrl ) {
			if ( ! target ) {
				return false;
			}

			// Resolve BEFORE touching anything: an unknown hash must be a
			// no-op, not a dashboard with every tab switched off.
			var found = tabs.some( function ( t ) {
				return t.dataset[ dataKey ] === target;
			} );
			if ( ! found ) {
				return false;
			}

			tabs.forEach( function ( t ) {
				t.classList.toggle( activeClass, t.dataset[ dataKey ] === target );
			} );

			document.querySelectorAll( panelSelector ).forEach( function ( panel ) {
				panel.classList.toggle( hiddenClass, panel.id !== panelPrefix + target );
			} );

			if ( recordInUrl && window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', '#' + target );
			}

			if ( onShow ) {
				onShow( target );
			}

			return true;
		}

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				show( this.dataset[ dataKey ], true );
			} );
		} );

		// Arriving on a hash. Not recorded back to the URL — it is already there.
		show( window.location.hash.replace( /^#/, '' ), false );

		window.addEventListener( 'hashchange', function () {
			show( window.location.hash.replace( /^#/, '' ), false );
		} );
	}

	function bindDashboardTabs() {
		bindAddressableTabs(
			'.gg-booking-dashboard__tab',
			'tab',
			'.gg-booking-dashboard__panel',
			'gg-booking-panel-',
			'gg-booking-dashboard__panel--hidden',
			'gg-booking-dashboard__tab--active'
		);
	}

	// -----------------------------------------------------------------------
	// Household tab (Family Accounts) — add / rename / remove members
	// -----------------------------------------------------------------------

	function bindHouseholdManagement() {
		var panel = document.getElementById( 'gg-booking-panel-household' );
		if ( ! panel ) {
			return;
		}

		bindHouseholdAdd( panel );

		// Delegated rename + remove (rows may be added dynamically).
		panel.addEventListener( 'click', function ( e ) {
			var renameBtn = e.target.closest ? e.target.closest( '.gg-booking-household__rename' ) : null;
			if ( renameBtn ) {
				householdRename( renameBtn );
				return;
			}
			var dobBtn = e.target.closest ? e.target.closest( '.gg-booking-household__dob' ) : null;
			if ( dobBtn ) {
				householdSetDob( dobBtn );
				return;
			}
			var managerBtn = e.target.closest ? e.target.closest( '.gg-booking-household__manager' ) : null;
			if ( managerBtn ) {
				householdSetManager( managerBtn );
				return;
			}
			var supportBtn = e.target.closest ? e.target.closest( '.gg-booking-household__support-toggle' ) : null;
			if ( supportBtn ) {
				householdSetOwnSupport( supportBtn );
				return;
			}
			var removeBtn = e.target.closest ? e.target.closest( '.gg-booking-household__remove' ) : null;
			if ( removeBtn ) {
				householdRemove( removeBtn );
				return;
			}
			var resendBtn = e.target.closest ? e.target.closest( '.gg-booking-household__invite-resend' ) : null;
			if ( resendBtn ) {
				householdResendInvite( resendBtn );
				return;
			}
			var cancelBtn = e.target.closest ? e.target.closest( '.gg-booking-household__invite-cancel' ) : null;
			if ( cancelBtn ) {
				householdCancelInvite( cancelBtn );
			}
		} );

		// "Billed separately" (1.238.0) — a change event so keyboard toggling
		// works. No confirm: it moves messages, never money.
		panel.addEventListener( 'change', function ( e ) {
			var billBox = e.target.closest ? e.target.closest( '.gg-booking-household__billing-toggle' ) : null;
			if ( billBox ) {
				householdSetBilling( billBox );
			}
		} );
	}

	/**
	 * Set or clear "Billed separately" for a household member (1.238.0).
	 * Payer-only — the server refuses anyone else. Repaints from the server's
	 * answer, and puts the box back on any refusal.
	 */
	function householdSetBilling( box ) {
		var memberId = parseInt( box.dataset.memberId, 10 );
		var asked    = box.checked;
		var wrap     = box.closest( '.gg-booking-household__billing' );
		var feedback = wrap ? wrap.querySelector( '.gg-booking-household__billing-feedback' ) : null;

		function say( msg ) {
			if ( feedback ) {
				feedback.textContent = msg;
			}
		}

		box.disabled = true;
		say( '' );
		fetch( config.restUrl + 'household/members/' + memberId + '/billing', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': config.nonce,
				'Content-Type': 'application/json'
			},
			body: JSON.stringify( { billed_separately: asked } )
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				box.disabled = false;
				if ( ! res.ok ) {
					box.checked = ! asked;
					say( ( res.body && res.body.message ) || 'Could not save that change.' );
					return;
				}
				box.checked = !! ( res.body && res.body.billed_separately );
				say( ggCoreT( 'saved', 'Saved.' ) );
			} )
			.catch( function () {
				box.disabled = false;
				box.checked = ! asked;
				say( ggCoreT( 'connectionError', 'Connection error. Please try again.' ) );
			} );
	}

	function bindHouseholdAdd( panel ) {
		var toggle   = panel.querySelector( '.gg-booking-household__add-toggle' );
		var form     = panel.querySelector( '.gg-booking-household__add-form' );
		var save     = panel.querySelector( '.gg-booking-household__add-save' );
		var roster   = panel.querySelector( '.gg-booking-household__roster' );
		if ( ! toggle || ! form || ! save || ! roster ) {
			return;
		}

		var nameEl     = panel.querySelector( '.gg-booking-household__add-name' );
		var dobEl      = panel.querySelector( '.gg-booking-household__add-dob' );
		var emailEl    = panel.querySelector( '.gg-booking-household__add-email' );
		var feedbackEl = panel.querySelector( '.gg-booking-household__add-feedback' );

		toggle.addEventListener( 'click', function () {
			var open = form.hasAttribute( 'hidden' );
			if ( open ) {
				form.removeAttribute( 'hidden' );
			} else {
				form.setAttribute( 'hidden', '' );
			}
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		} );

		function setFeedback( msg, ok ) {
			if ( ! feedbackEl ) {
				return;
			}
			feedbackEl.textContent = msg || '';
			feedbackEl.className = 'gg-booking-household__add-feedback' + ( ok ? ' gg-booking-household__add-feedback--ok' : '' );
		}

		save.addEventListener( 'click', function () {
			var email = emailEl ? emailEl.value.trim() : '';
			var name  = nameEl ? nameEl.value.trim() : '';
			var dob   = dobEl ? dobEl.value.trim() : '';

			var endpoint, body, isInvite;
			if ( email ) {
				// Adults are invited (consent + identity proof) — not linked outright.
				endpoint = 'household/invite';
				body     = { email: email, name: name };
				isInvite = true;
			} else if ( name ) {
				endpoint = 'household/members';
				body     = { name: name, date_of_birth: dob };
				isInvite = false;
			} else {
				setFeedback( ggCoreT( 'householdAddNeedsNameOrEmail', 'Enter a name to add a dependent, or an email to invite an adult.' ), false );
				return;
			}

			save.disabled = true;
			setFeedback( isInvite ? ggCoreT( 'sendingInvitation', 'Sending invitation…' ) : ggCoreT( 'adding', 'Adding…' ), true );

			fetch( config.restUrl + endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
				body: JSON.stringify( body )
			} )
				.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
				.then( function ( res ) {
					save.disabled = false;

					if ( isInvite ) {
						if ( ! res.ok || ! res.body || ! res.body.id ) {
							setFeedback( ( res.body && res.body.message ) || 'Could not send that invitation.', false );
							return;
						}
						appendPendingInvite( panel, res.body );
						if ( emailEl ) { emailEl.value = ''; }
						if ( nameEl ) { nameEl.value = ''; }
						setFeedback( ggCoreT( 'invitationSentTo', 'Invitation sent to %s.' ).replace( '%s', res.body.email || email ), true );
						form.setAttribute( 'hidden', '' );
						toggle.setAttribute( 'aria-expanded', 'false' );
						return;
					}

					if ( ! res.ok || ! res.body || ! res.body.client_id ) {
						setFeedback( ( res.body && res.body.message ) || 'Could not add that member.', false );
						return;
					}
					appendHouseholdMember( roster, res.body );
					if ( nameEl ) { nameEl.value = ''; }
					if ( dobEl ) { dobEl.value = ''; }
					if ( emailEl ) { emailEl.value = ''; }
					setFeedback( '', true );
					form.setAttribute( 'hidden', '' );
					toggle.setAttribute( 'aria-expanded', 'false' );
				} )
				.catch( function () {
					save.disabled = false;
					setFeedback( ggCoreT( 'connectionError', 'Connection error. Please try again.' ), false );
				} );
		} );
	}

	// Build a pending-invite row and reveal the invites section.
	function appendPendingInvite( panel, invite ) {
		var section = panel.querySelector( '.gg-booking-household__invites' );
		var list    = panel.querySelector( '.gg-booking-household__invite-list' );
		if ( ! section || ! list ) {
			return;
		}
		section.removeAttribute( 'hidden' );

		var id    = parseInt( invite.id, 10 );
		var email = invite.email || '';
		var name  = invite.invited_name || '';
		var label = name || email;

		// Skip if a row for this invite already exists — invite_adult() is
		// idempotent and returns the same id for a duplicate (payer, email).
		var existing = list.querySelector( '.gg-booking-household__invite[data-invite-id="' + id + '"]' );
		if ( existing ) {
			return;
		}

		var li = document.createElement( 'li' );
		li.className = 'gg-booking-household__invite';
		li.setAttribute( 'data-invite-id', String( id ) );
		li.innerHTML =
			'<div class="gg-booking-household__invite-id">' +
				'<strong class="gg-booking-household__invite-name"></strong>' +
				( name && name !== email ? '<span class="gg-booking-household__invite-email"></span>' : '' ) +
				'<span class="gg-badge gg-booking-household__invite-badge">' + ggCoreH( 'invited', 'Invited' ) + '</span>' +
			'</div>' +
			'<div class="gg-booking-household__invite-actions">' +
				'<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__invite-resend" data-invite-id="' + id + '">' + ggCoreH( 'resend', 'Resend' ) + '</button>' +
				'<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__invite-cancel" data-invite-id="' + id + '">' + ggCoreH( 'cancel', 'Cancel' ) + '</button>' +
				'<span class="gg-booking-household__invite-feedback" role="alert" aria-live="polite"></span>' +
			'</div>';

		li.querySelector( '.gg-booking-household__invite-name' ).textContent = label;
		var emailEl = li.querySelector( '.gg-booking-household__invite-email' );
		if ( emailEl ) { emailEl.textContent = email; }

		list.appendChild( li );
	}

	function householdInviteFeedback( row, msg, ok ) {
		var fb = row ? row.querySelector( '.gg-booking-household__invite-feedback' ) : null;
		if ( ! fb ) { return; }
		fb.textContent = msg || '';
		fb.className = 'gg-booking-household__invite-feedback' + ( ok ? ' gg-booking-household__invite-feedback--ok' : '' );
	}

	function householdCancelInvite( btn ) {
		var row = btn.closest( '.gg-booking-household__invite' );
		if ( ! row ) { return; }
		var id = parseInt( btn.dataset.inviteId, 10 );
		if ( ! window.confirm( ggCoreT( 'cancelInvitationConfirm', 'Cancel this invitation?' ) ) ) { return; }

		btn.disabled = true;
		fetch( config.restUrl + 'household/invites/' + id + '/cancel', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce }
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				btn.disabled = false;
				if ( ! res.ok ) {
					householdInviteFeedback( row, ( res.body && res.body.message ) || 'Could not cancel.', false );
					return;
				}
				var list = row.parentNode;
				row.parentNode.removeChild( row );
				if ( list && ! list.querySelector( '.gg-booking-household__invite' ) ) {
					var section = list.closest ? list.closest( '.gg-booking-household__invites' ) : null;
					if ( section ) { section.setAttribute( 'hidden', '' ); }
				}
			} )
			.catch( function () {
				btn.disabled = false;
				householdInviteFeedback( row, ggCoreT( 'connectionError', 'Connection error. Please try again.' ), false );
			} );
	}

	function householdResendInvite( btn ) {
		var row = btn.closest( '.gg-booking-household__invite' );
		if ( ! row ) { return; }
		var id = parseInt( btn.dataset.inviteId, 10 );

		btn.disabled = true;
		householdInviteFeedback( row, ggCoreT( 'resending', 'Re-sending…' ), true );
		fetch( config.restUrl + 'household/invites/' + id + '/resend', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce }
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				btn.disabled = false;
				householdInviteFeedback( row, res.ok ? ggCoreT( 'invitationResent', 'Invitation re-sent.' ) : ( ( res.body && res.body.message ) || ggCoreT( 'couldNotResend', 'Could not re-send.' ) ), res.ok );
			} )
			.catch( function () {
				btn.disabled = false;
				householdInviteFeedback( row, ggCoreT( 'connectionError', 'Connection error. Please try again.' ), false );
			} );
	}

	// Build a fresh roster card for a just-added member (no bookings yet). Drops
	// any empty-state message that was showing.
	function appendHouseholdMember( roster, member ) {
		var empty = roster.querySelector( '.gg-booking-household__empty' );
		if ( empty ) {
			empty.parentNode.removeChild( empty );
		}

		var isDep = !! member.is_dependent;
		var card  = document.createElement( 'div' );
		card.className = 'gg-booking-dashboard__booking-card gg-booking-household__member';
		card.setAttribute( 'data-member-id', String( parseInt( member.client_id, 10 ) ) );
		card.setAttribute( 'data-is-dependent', isDep ? '1' : '0' );

		var name = member.name || '';
		var renameBtn = isDep
			? '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__rename" data-member-id="' + parseInt( member.client_id, 10 ) + '">' + ggCoreH( 'rename', 'Rename' ) + '</button>'
			: '';

		// A member added without leaving the page must get the same actions the
		// server-rendered rows have, or the button only appears after a reload.
		// The value goes into innerHTML, so it is constrained to the exact date
		// shape the server stores rather than escaped — anything else becomes
		// empty, which is the safe reading of an unexpected value anyway.
		var dobRaw   = String( member.date_of_birth || '' );
		var dobValue = /^\d{4}-\d{2}-\d{2}$/.test( dobRaw ) ? dobRaw : '';
		var dobBtn   = isDep
			? '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__dob" data-member-id="' + parseInt( member.client_id, 10 ) + '" data-dob="' + dobValue + '">' + ( dobValue ? ggCoreH( 'bornOn', 'Born %s' ).replace( '%s', dobValue ) : ggCoreH( 'addDob', 'Add date of birth' ) ) + '</button>'
			: '';

		// Co-Parent Flow: same reasoning as the DOB button above — emit the
		// control the server-rendered rows carry, or it only appears after a
		// reload. A freshly linked adult is never a manager (attach_member
		// writes the flag off), so this always starts in the grant state.
		var managerBtn = isDep
			? ''
			: '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__manager" data-member-id="' + parseInt( member.client_id, 10 ) + '" data-member-name="" data-can-manage="0" aria-pressed="false">' + ggCoreH( 'letManageChildren', 'Let them manage children' ) + '</button>';

		card.innerHTML =
			'<div class="gg-booking-household__member-head">' +
				'<div class="gg-booking-household__member-id">' +
					'<strong class="gg-booking-household__member-name"></strong>' +
					'<span class="gg-badge gg-booking-household__member-type">' + ( isDep ? ggCoreH( 'dependent', 'Dependent' ) : ggCoreH( 'linkedAccount', 'Linked account' ) ) + '</span>' +
				'</div>' +
				'<div class="gg-booking-household__member-actions">' +
					renameBtn +
					dobBtn +
					managerBtn +
					'<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-household__remove" data-member-id="' + parseInt( member.client_id, 10 ) + '" data-member-name="">' + ggCoreH( 'remove', 'Remove' ) + '</button>' +
				'</div>' +
			'</div>' +
			'<div class="gg-booking-household__member-bookings">' +
				'<p class="gg-booking-household__member-empty">' + ggCoreH( 'noUpcomingBookings', 'No upcoming bookings.' ) + '</p>' +
			'</div>';

		// Set name + the remove button's data-member-name via textContent/attr so
		// names with markup can't inject.
		card.querySelector( '.gg-booking-household__member-name' ).textContent = name;
		card.querySelector( '.gg-booking-household__remove' ).setAttribute( 'data-member-name', name );

		var managerEl = card.querySelector( '.gg-booking-household__manager' );
		if ( managerEl ) {
			managerEl.setAttribute( 'data-member-name', name );
		}

		roster.appendChild( card );
	}

	function householdRename( btn ) {
		var card = btn.closest( '.gg-booking-household__member' );
		if ( ! card ) {
			return;
		}
		var memberId = parseInt( btn.dataset.memberId, 10 );
		var nameEl   = card.querySelector( '.gg-booking-household__member-name' );
		var current  = nameEl ? nameEl.textContent : '';

		var next = window.prompt( ggCoreT( 'renamePrompt', 'New name for this member:' ), current );
		if ( next === null ) {
			return;
		}
		next = next.trim();
		if ( ! next || next === current ) {
			return;
		}

		btn.disabled = true;
		fetch( config.restUrl + 'household/members/' + memberId + '/rename', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
			body: JSON.stringify( { name: next } )
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				btn.disabled = false;
				if ( ! res.ok ) {
					window.alert( ( res.body && res.body.message ) || 'Could not rename that member.' );
					return;
				}
				if ( nameEl ) {
					nameEl.textContent = res.body && res.body.name ? res.body.name : next;
				}
				var removeBtn = card.querySelector( '.gg-booking-household__remove' );
				if ( removeBtn ) {
					removeBtn.setAttribute( 'data-member-name', nameEl ? nameEl.textContent : next );
				}
			} )
			.catch( function () {
				btn.disabled = false;
				window.alert( ggCoreT( 'connectionError', 'Connection error. Please try again.' ) );
			} );
	}

	/**
	 * Set or clear a dependent's date of birth.
	 *
	 * Uses window.prompt to match Rename directly above — the household panel's
	 * established idiom. An inline date field would be nicer, but introducing a
	 * second interaction pattern for one adjacent button is worse than matching
	 * the one already here.
	 */
	function householdSetDob( btn ) {
		var card = btn.closest( '.gg-booking-household__member' );
		if ( ! card ) {
			return;
		}
		var memberId = parseInt( btn.dataset.memberId, 10 );
		var current  = btn.dataset.dob || '';

		var next = window.prompt( ggCoreT( 'dobPrompt', 'Date of birth (YYYY-MM-DD). Leave blank to clear:' ), current );
		if ( next === null ) {
			return;
		}
		next = next.trim();
		if ( next === current ) {
			return;
		}

		// Caught here so an obvious typo does not cost a round-trip; the server
		// validates the same thing and stays authoritative.
		if ( next !== '' && ! /^\d{4}-\d{2}-\d{2}$/.test( next ) ) {
			window.alert( ggCoreT( 'dobFormat', 'Please use the format YYYY-MM-DD, for example 2018-04-09.' ) );
			return;
		}

		btn.disabled = true;
		fetch( config.restUrl + 'household/members/' + memberId + '/update', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
			body: JSON.stringify( { date_of_birth: next } )
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				btn.disabled = false;
				if ( ! res.ok ) {
					window.alert( ( res.body && res.body.message ) || 'Could not save that date of birth.' );
					return;
				}
				// Re-render from the SERVER's value, not the typed one — the
				// response is the record of what was actually stored.
				var saved = ( res.body && res.body.date_of_birth ) || '';
				btn.dataset.dob   = saved;
				btn.textContent   = saved ? ggCoreT( 'bornOn', 'Born %s' ).replace( '%s', saved ) : ggCoreT( 'addDob', 'Add date of birth' );
			} )
			.catch( function () {
				btn.disabled = false;
				window.alert( ggCoreT( 'connectionError', 'Connection error. Please try again.' ) );
			} );
	}

	/**
	 * Grant or revoke "can manage the children" for a linked adult
	 * (Co-Parent Flow). Payer-only — the server refuses anyone else, so this
	 * is convenience, never the control.
	 *
	 * Confirms on GRANT only. Granting hands another adult access to every
	 * child in the household and deserves a beat of thought; revoking is the
	 * cautious direction and should not be made tedious.
	 */
	function householdSetManager( btn ) {
		var card = btn.closest( '.gg-booking-household__member' );
		if ( ! card ) {
			return;
		}

		var memberId = parseInt( btn.dataset.memberId, 10 );
		var name     = btn.dataset.memberName || ggCoreT( 'thisPerson', 'this person' );
		var granting = btn.dataset.canManage !== '1';

		if ( granting && ! window.confirm(
			ggCoreT( 'grantManagerConfirm', 'Let %s book, cancel and sign for the children in your household? They will not see or change what you pay.' ).replace( '%s', name )
		) ) {
			return;
		}

		btn.disabled = true;
		fetch( config.restUrl + 'household/members/' + memberId + '/manager', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': config.nonce,
				'Content-Type': 'application/json'
			},
			body: JSON.stringify( { can_manage: granting } )
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				btn.disabled = false;
				if ( ! res.ok ) {
					window.alert( ( res.body && res.body.message ) || 'Could not change that permission.' );
					return;
				}

				// Repaint from the SERVER's answer, never from what we asked
				// for — a silent refusal must not leave the button lying.
				var now = !! ( res.body && res.body.can_manage );
				btn.dataset.canManage = now ? '1' : '0';
				btn.setAttribute( 'aria-pressed', now ? 'true' : 'false' );
				btn.textContent = now ? ggCoreT( 'removeChildAccess', 'Remove child access' ) : ggCoreT( 'letManageChildren', 'Let them manage children' );

				var badge = card.querySelector( '.gg-booking-household__member-manager' );
				if ( now && ! badge ) {
					badge = document.createElement( 'span' );
					badge.className = 'gg-badge gg-badge--success gg-booking-household__member-manager';
					badge.textContent = ggCoreT( 'canManageChildren', 'Can manage children' );
					var idBlock = card.querySelector( '.gg-booking-household__member-id' );
					if ( idBlock ) {
						idBlock.appendChild( badge );
					}
				} else if ( ! now && badge ) {
					badge.parentNode.removeChild( badge );
				}
			} )
			.catch( function () {
				btn.disabled = false;
				window.alert( ggCoreT( 'connectionError', 'Connection error. Please try again.' ) );
			} );
	}

	/**
	 * The supported-adult toggle on a member's OWN Household panel (1.168.0).
	 *
	 * Posts to /household/support, which takes no member id — the subject is
	 * always the caller. Confirms on GRANT only, for the same reason as the
	 * manager toggle: letting other people act for you deserves a beat of
	 * thought, and withdrawing it must never be made tedious.
	 *
	 * The page is NOT reloaded on success, so the "who can book for you" line
	 * would go stale. It is replaced with a neutral acknowledgement rather than
	 * a guessed list of names — the server owns that list, and a client-side
	 * guess at who can now act for you is exactly the wrong thing to invent.
	 */
	function householdSetOwnSupport( btn ) {
		var wrap    = btn.closest( '.gg-booking-household__support' );
		var granting = btn.dataset.supported !== '1';

		if ( granting && ! window.confirm(
			ggCoreT( 'supportConfirm', 'Let the adults in your household book classes and appointments for you? You can turn this off again at any time.' )
		) ) {
			return;
		}

		var feedback = wrap ? wrap.querySelector( '.gg-booking-household__support-feedback' ) : null;

		btn.disabled = true;
		fetch( config.restUrl + 'household/support', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': config.nonce,
				'Content-Type': 'application/json'
			},
			body: JSON.stringify( { supported: granting } )
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				btn.disabled = false;
				if ( ! res.ok ) {
					if ( feedback ) {
						feedback.textContent = ( res.body && res.body.message ) || 'Could not save that change.';
					} else {
						window.alert( ( res.body && res.body.message ) || 'Could not save that change.' );
					}
					return;
				}

				// Repaint from the SERVER's answer, never from what we asked
				// for — a silent refusal must not leave the button lying.
				var now = !! ( res.body && res.body.supported );
				btn.dataset.supported = now ? '1' : '0';
				btn.setAttribute( 'aria-pressed', now ? 'true' : 'false' );
				btn.textContent = now ? ggCoreT( 'supportStop', 'Stop letting them book for me' ) : ggCoreT( 'supportStart', 'Let my household book for me' );

				if ( wrap ) {
					wrap.dataset.supported = now ? '1' : '0';
					var state = wrap.querySelector( '.gg-booking-household__support-state' );
					if ( state ) {
						state.textContent = now
							? ggCoreT( 'supportOn', 'The adults in your household can book classes and appointments for you.' )
							: ggCoreT( 'supportOff', 'Right now you book for yourself. If you would like the adults in your household to be able to book for you, you can turn that on here — and turn it off again whenever you want.' );
					}
				}
				if ( feedback ) {
					feedback.textContent = now ? ggCoreT( 'saved', 'Saved.' ) : ggCoreT( 'turnedOff', 'Turned off.' );
				}
			} )
			.catch( function () {
				btn.disabled = false;
				if ( feedback ) {
					feedback.textContent = ggCoreT( 'connectionError', 'Connection error. Please try again.' );
				} else {
					window.alert( ggCoreT( 'connectionError', 'Connection error. Please try again.' ) );
				}
			} );
	}

	function householdRemove( btn ) {
		var card = btn.closest( '.gg-booking-household__member' );
		if ( ! card ) {
			return;
		}
		var memberId = parseInt( btn.dataset.memberId, 10 );
		var name     = btn.dataset.memberName || ggCoreT( 'thisMember', 'this member' );

		if ( ! window.confirm( ggCoreT( 'removeMemberConfirm', 'Remove %s from your household? Their booking history is kept.' ).replace( '%s', name ) ) ) {
			return;
		}

		btn.disabled = true;
		fetch( config.restUrl + 'household/members/' + memberId + '/remove', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': config.nonce }
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				if ( ! res.ok ) {
					btn.disabled = false;
					window.alert( ( res.body && res.body.message ) || 'Could not remove that member.' );
					return;
				}
				card.parentNode.removeChild( card );
			} )
			.catch( function () {
				btn.disabled = false;
				window.alert( ggCoreT( 'connectionError', 'Connection error. Please try again.' ) );
			} );
	}

	// -----------------------------------------------------------------------
	// Profile photo upload
	// -----------------------------------------------------------------------

	function bindProfilePhotoUpload() {
		var input = document.getElementById( 'gg-booking-photo-input' );
		if ( ! input ) {
			return;
		}

		input.addEventListener( 'change', function () {
			var file = this.files[0];
			if ( ! file ) {
				return;
			}

			var reader = new FileReader();
			reader.onload = function ( e ) {
				var preview = document.getElementById( 'gg-booking-profile-photo-preview' );
				if ( preview ) {
					preview.innerHTML = '<img src="' + e.target.result + '" alt="">';
				}
			};
			reader.readAsDataURL( file );

			var formData = new FormData();
			formData.append( 'photo', file );

			fetch( config.restUrl + 'profile/photo', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce },
				body: formData
			} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( ! data.success ) {
						window.alert( data.message || ( config.i18n && config.i18n.photoUploadError ) || 'Photo upload failed.' );
					}
				} )
				.catch( function () {
					window.alert( ( config.i18n && config.i18n.photoUploadError ) || 'Photo upload failed.' );
				} );
		} );
	}

	// -----------------------------------------------------------------------
	// Profile save
	// -----------------------------------------------------------------------

	function bindProfileSave() {
		var btn = document.getElementById( 'gg-booking-save-profile' );
		if ( ! btn ) {
			return;
		}

		btn.addEventListener( 'click', function () {
			var feedback = document.getElementById( 'gg-booking-profile-feedback' );

			function val( id ) {
				var el = document.getElementById( id );
				return el ? ( el.value || '' ).trim() : '';
			}

			function rawVal( id ) {
				var el = document.getElementById( id );
				return el ? el.value || '' : '';
			}

			btn.disabled = true;
			btn.textContent = ( config.i18n && config.i18n.saving ) || 'Saving\u2026';

			var payload = {
				first_name:              val( 'gg-booking-profile-first-name' ),
				last_name:               val( 'gg-booking-profile-last-name' ),
				phone:                   val( 'gg-booking-profile-phone' ),
				bio:                     val( 'gg-booking-profile-bio' ),
				emergency_contact_name:  val( 'gg-booking-profile-emergency-name' ),
				emergency_contact_phone: val( 'gg-booking-profile-emergency-phone' )
			};

			// Birthday is a date OR a month select depending on the studio's
			// setting (1.178.0). Send only the one on the page: the endpoint
			// writes only the keys it receives, so a field that is not here
			// must not arrive as '' and wipe what is on file.
			if ( document.getElementById( 'gg-booking-profile-birthday' ) ) {
				payload.birthday = rawVal( 'gg-booking-profile-birthday' );
			}
			if ( document.getElementById( 'gg-booking-profile-birth-month' ) ) {
				payload.birth_month = rawVal( 'gg-booking-profile-birth-month' );
			}

			fetch( config.restUrl + 'profile', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce
				},
				body: JSON.stringify( payload )
			} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( result ) {
					if ( result && result.success ) {
						if ( feedback ) {
							feedback.textContent = result.message || ( config.i18n && config.i18n.profileSaved ) || 'Profile saved!';
							feedback.style.color = 'var(--gg-color-success)';
							feedback.style.display = '';
							setTimeout( function () {
								feedback.style.display = 'none';
							}, 3000 );
						}
					} else {
						throw new Error( ( result && result.message ) || 'Save failed.' );
					}
				} )
				.catch( function ( err ) {
					if ( feedback ) {
						feedback.textContent = err.message || ( config.i18n && config.i18n.profileError ) || 'Something went wrong.';
						feedback.style.color = 'var(--gg-color-error)';
						feedback.style.display = '';
					}
				} )
				.then( function () {
					btn.disabled = false;
					btn.textContent = ( config.i18n && config.i18n.saveProfile ) || 'Save Profile';
				} );
		} );
	}

	// Notification preferences live in gg-booking-notification-channels.js
	// (rule 188 — the Email / In-account grid).

	// -----------------------------------------------------------------------
	// Instructor Dashboard — tabs, profile photo, profile save
	// -----------------------------------------------------------------------

	function bindInstructorTabs() {
		bindAddressableTabs(
			'.gg-booking-instructor-dashboard__tab',
			'instrTab',
			'.gg-booking-instructor-dashboard__panel',
			'gg-booking-instructor-panel-',
			'gg-booking-instructor-dashboard__panel--hidden',
			'gg-booking-instructor-dashboard__tab--active',
			function ( target ) {
				// Lazy-init the bio rich-text editor only once the Profile panel
				// is visible — TinyMCE needs a laid-out (non display:none) target
				// or its iframe renders zero-height. Runs on a hash arrival too,
				// not just a click: /instructor/#profile has to work as well as
				// pressing the tab does.
				if ( 'profile' === target ) {
					ensureInstructorBioEditor();
				}
			}
		);
	}

	// Upgrade the instructor bio <textarea> to a TinyMCE rich-text editor using
	// the same lazy wp.editor.initialize() pattern WordPress uses for hidden
	// editors. Idempotent + degrades gracefully to the plain textarea when the
	// editor assets aren't present (HTML is still preserved on save).
	function ensureInstructorBioEditor() {
		var ta = document.getElementById( 'gg-booking-instructor-bio' );
		if ( ! ta || ta.ggBioEditorReady ) {
			return;
		}
		if ( ! window.wp || ! window.wp.editor || ! window.wp.editor.initialize ) {
			return; // Plain textarea fallback.
		}
		ta.ggBioEditorReady = true;
		window.wp.editor.initialize( 'gg-booking-instructor-bio', {
			tinymce: {
				wpautop: true,
				toolbar1: 'bold,italic,bullist,numlist,link,unlink,undo,redo',
				menubar: false,
				statusbar: false,
				branding: false,
				height: 220
			},
			quicktags: { buttons: 'strong,em,ul,ol,li,link' },
			mediaButtons: false
		} );
	}

	// Instructor schedule range filter. The window label ("Next 30 days") is a
	// native <details> dropdown — presets are links, custom range is an inline
	// GET form, so it works without JS. This only adds the outside-click-close
	// nicety (and Esc to close).
	function bindInstructorRangeFilter() {
		var details = document.querySelector( '[data-instr-range]' );
		if ( ! details ) {
			return;
		}
		document.addEventListener( 'click', function ( e ) {
			if ( details.open && ! details.contains( e.target ) ) {
				details.open = false;
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && details.open ) {
				details.open = false;
			}
		} );
	}

	function bindInstructorPhotoUpload() {
		var input = document.getElementById( 'gg-booking-instructor-photo-input' );
		if ( ! input ) {
			return;
		}

		input.addEventListener( 'change', function () {
			var file = this.files[0];
			if ( ! file ) {
				return;
			}

			var reader = new FileReader();
			reader.onload = function ( e ) {
				var preview = document.getElementById( 'gg-booking-instructor-photo-preview' );
				if ( preview ) {
					preview.innerHTML = '<img src="' + e.target.result + '" alt="">';
				}
			};
			reader.readAsDataURL( file );

			var formData = new FormData();
			formData.append( 'photo', file );

			fetch( config.restUrl + 'instructor/profile/photo', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce },
				body: formData
			} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( ! data.success ) {
						window.alert( data.message || ( config.i18n && config.i18n.photoUploadError ) || 'Photo upload failed.' );
					}
				} )
				.catch( function () {
					window.alert( ( config.i18n && config.i18n.photoUploadError ) || 'Photo upload failed.' );
				} );
		} );
	}

	// Add/remove rows for the dashboard's repeatable profile fields (Specialties
	// + External Links). Delegated on the profile form; bound once.
	function bindInstructorRepeatables() {
		var form = document.querySelector( '.gg-booking-instructor-profile-form' );
		if ( ! form || form.ggRepeatBound ) {
			return;
		}
		form.ggRepeatBound = true;

		form.addEventListener( 'click', function ( e ) {
			if ( ! e.target.closest ) {
				return;
			}

			var addBtn = e.target.closest( '.gg-booking-repeat__add' );
			if ( addBtn ) {
				e.preventDefault();
				var container = addBtn.closest( '.gg-booking-repeat' );
				var rowsWrap  = container.querySelector( '.gg-booking-repeat__rows' );
				var firstRow  = rowsWrap.querySelector( '.gg-booking-repeat__row' );
				if ( ! firstRow ) {
					return;
				}
				var clone = firstRow.cloneNode( true );
				clone.querySelectorAll( 'input' ).forEach( function ( inp ) { inp.value = ''; } );
				rowsWrap.appendChild( clone );
				var firstInput = clone.querySelector( 'input' );
				if ( firstInput ) {
					firstInput.focus();
				}
				return;
			}

			var rmBtn = e.target.closest( '.gg-booking-repeat__remove' );
			if ( rmBtn ) {
				e.preventDefault();
				var rmContainer = rmBtn.closest( '.gg-booking-repeat' );
				var allRows     = rmContainer.querySelectorAll( '.gg-booking-repeat__row' );
				var row         = rmBtn.closest( '.gg-booking-repeat__row' );
				if ( allRows.length > 1 ) {
					row.parentNode.removeChild( row );
				} else {
					row.querySelectorAll( 'input' ).forEach( function ( inp ) { inp.value = ''; } );
				}
			}
		} );
	}

	function bindInstructorProfileSave() {
		bindInstructorRepeatables();

		var btn = document.getElementById( 'gg-booking-save-instructor-profile' );
		if ( ! btn ) {
			return;
		}

		btn.addEventListener( 'click', function () {
			var feedback = document.getElementById( 'gg-booking-instructor-profile-feedback' );

			// Flush any active TinyMCE (Visual mode) content back into its
			// <textarea> so the read below picks up the latest bio. No-op in
			// Text mode or when the editor was never initialised.
			if ( window.tinymce && typeof window.tinymce.triggerSave === 'function' ) {
				window.tinymce.triggerSave();
			}

			function val( id ) {
				var el = document.getElementById( id );
				return el ? ( el.value || '' ).trim() : '';
			}

			var specialties = [];
			document.querySelectorAll( '.gg-booking-instructor-specialty' ).forEach( function ( input ) {
				specialties.push( ( input.value || '' ).trim() );
			} );

			var links = [];
			document.querySelectorAll( '.gg-booking-instructor-link-row' ).forEach( function ( row ) {
				var urlEl   = row.querySelector( '.gg-booking-instructor-link-url' );
				var labelEl = row.querySelector( '.gg-booking-instructor-link-label' );
				var url     = urlEl ? ( urlEl.value || '' ).trim() : '';
				if ( url ) {
					links.push( { label: labelEl ? ( labelEl.value || '' ).trim() : '', url: url } );
				}
			} );

			btn.disabled = true;
			btn.textContent = ( config.i18n && config.i18n.saving ) || 'Saving…';

			var payload = {
				name: val( 'gg-booking-instructor-name' ),
				bio:  val( 'gg-booking-instructor-bio' ),
				specialties: specialties,
				links: links,
				notification_cadence: val( 'gg-booking-instructor-cadence' )
			};

			fetch( config.restUrl + 'instructor/profile', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce
				},
				body: JSON.stringify( payload )
			} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( result ) {
					if ( result && result.success ) {
						if ( feedback ) {
							feedback.textContent = result.message || ( config.i18n && config.i18n.profileSaved ) || 'Profile saved!';
							feedback.style.color = 'var(--gg-color-success)';
							feedback.style.display = '';
							setTimeout( function () {
								feedback.style.display = 'none';
							}, 3000 );
						}
					} else {
						throw new Error( ( result && result.message ) || 'Save failed.' );
					}
				} )
				.catch( function ( err ) {
					if ( feedback ) {
						feedback.textContent = err.message || ( config.i18n && config.i18n.profileError ) || 'Something went wrong.';
						feedback.style.color = 'var(--gg-color-error)';
						feedback.style.display = '';
					}
				} )
				.then( function () {
					btn.disabled = false;
					btn.textContent = ( config.i18n && config.i18n.saveProfile ) || 'Save Profile';
				} );
		} );
	}

	// -----------------------------------------------------------------------
	// Instructor Dashboard — roster check-in buttons
	// -----------------------------------------------------------------------

	var ATTENDANCE_LABELS = {
		'attended':    ggCoreT( 'attended', 'Attended' ),
		'no_show':     ggCoreT( 'noShow', 'No-show' ),
		'late_cancel': ggCoreT( 'lateCancel', 'Late cancel' ),
		'':            ggCoreT( 'notCheckedIn', 'Not checked in' )
	};

	function applyAttendanceStatus( row, status ) {
		if ( ! row ) {
			return;
		}
		var statusEl = row.querySelector( '.gg-booking-roster-row__status' );
		if ( ! statusEl ) {
			return;
		}
		statusEl.classList.remove(
			'gg-booking-roster-row__status--attended',
			'gg-booking-roster-row__status--no_show',
			'gg-booking-roster-row__status--late_cancel',
			'gg-booking-roster-row__status--pending'
		);
		statusEl.classList.add( 'gg-booking-roster-row__status--' + ( status || 'pending' ) );
		statusEl.setAttribute( 'data-status', status || '' );
		statusEl.textContent = ATTENDANCE_LABELS[ status ] || ATTENDANCE_LABELS[''];
	}

	/**
	 * Late cancel on the roster (rule 187): staff who may move money (the
	 * roster carries data-late-money) are asked what happens to it first.
	 * Resolves {} (nothing to ask), {late_money, refund_to}, or null when
	 * they backed out.
	 */
	function askRosterLateMoney( btn ) {
		var chooser = window.gatherGroveBooking && window.gatherGroveBooking.lateCancelMoney;
		var roster  = btn.closest( '[data-late-money]' );
		if ( 'late_cancel' !== btn.dataset.status || ! roster || ! chooser ) {
			return Promise.resolve( {} );
		}
		var url = config.restUrl + 'instructor/sessions/' + encodeURIComponent( btn.dataset.sessionId )
			+ '/late-cancel-preview?booking_id=' + encodeURIComponent( btn.dataset.bookingId );
		return fetch( url, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': config.nonce }
		} )
			.then( function ( r ) { return r.ok ? r.json() : {}; } )
			.catch( function () { return {}; } )
			.then( function ( preview ) {
				return chooser.choose( preview || {}, config.i18n && config.i18n.lateMoney );
			} );
	}

	/** Shows what a late cancel did with the money under the roster row. */
	function showRosterNote( row, message ) {
		if ( ! row || ! message ) {
			return;
		}
		var note = row.querySelector( '.gg-booking-roster-row__note' );
		if ( ! note ) {
			note = document.createElement( 'span' );
			note.className = 'gg-booking-roster-row__note';
			row.appendChild( note );
		}
		note.textContent = message;
	}

	function bindInstructorRosterCheckIn() {
		document.querySelectorAll( '[data-check-in]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var sessionId = btn.dataset.sessionId;
				var bookingId = btn.dataset.bookingId;
				var status    = btn.dataset.status;
				if ( ! sessionId || ! bookingId || ! status ) {
					return;
				}

				var row           = btn.closest( '.gg-booking-roster-row' );
				var siblingBtns   = row ? row.querySelectorAll( '[data-check-in]' ) : [];
				var originalLabel = btn.textContent;

				askRosterLateMoney( btn ).then( function ( extra ) {
					if ( null === extra ) {
						return;
					}
					siblingBtns.forEach( function ( b ) { b.disabled = true; } );
					btn.textContent = ( config.i18n && config.i18n.saving ) || 'Saving…';

					return fetch( config.restUrl + 'instructor/sessions/' + encodeURIComponent( sessionId ) + '/check-in', {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': config.nonce
						},
						body: JSON.stringify( Object.assign( { booking_id: parseInt( bookingId, 10 ), status: status }, extra ) )
					} )
						.then( function ( r ) { return r.json().then( function ( data ) { return { ok: r.ok, data: data }; } ); } )
						.then( function ( res ) {
							if ( res.ok && res.data && res.data.success ) {
								applyAttendanceStatus( row, res.data.status || status );
								showRosterNote( row, res.data.message );
							} else {
								var msg = ( res.data && ( res.data.message || ( res.data.data && res.data.data.message ) ) )
									|| ( config.i18n && config.i18n.profileError )
									|| 'Check-in failed.';
								window.alert( msg );
							}
						} )
						.catch( function () {
							window.alert( ( config.i18n && config.i18n.profileError ) || 'Check-in failed.' );
						} )
						.then( function () {
							siblingBtns.forEach( function ( b ) { b.disabled = false; } );
							btn.textContent = originalLabel;
						} );
				} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Instructor Dashboard — cancel a class
	// -----------------------------------------------------------------------

	function bindInstructorCancelSession() {
		document.querySelectorAll( '[data-cancel-session]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var sessionId = btn.dataset.sessionId;
				if ( ! sessionId ) {
					return;
				}

				var confirmMsg = ( config.i18n && config.i18n.cancelClassConfirm )
					|| 'Cancel this class? Booked clients will be notified. This cannot be undone.';
				if ( ! window.confirm( confirmMsg ) ) {
					return;
				}

				var originalLabel = btn.textContent;
				btn.disabled   = true;
				btn.textContent = ( config.i18n && config.i18n.saving ) || 'Saving…';

				fetch( config.restUrl + 'instructor/sessions/' + encodeURIComponent( sessionId ) + '/cancel', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					}
				} )
					.then( function ( r ) { return r.json().then( function ( data ) { return { ok: r.ok, data: data }; } ); } )
					.then( function ( res ) {
						if ( res.ok && res.data && res.data.success ) {
							// Reflect the cancellation in place: badge the session
							// and drop the cancel action so it can't fire twice.
							var session = btn.closest( '.gg-booking-instructor-dashboard__session' );
							if ( session ) {
								session.classList.add( 'gg-booking-instructor-dashboard__session--cancelled' );
								var header = session.querySelector( '.gg-booking-instructor-dashboard__session-header' );
								if ( header && ! header.querySelector( '.gg-booking-instructor-dashboard__cancelled-badge' ) ) {
									var badge = document.createElement( 'span' );
									badge.className   = 'gg-badge gg-badge--cancelled gg-booking-instructor-dashboard__cancelled-badge';
									badge.textContent = ( config.i18n && config.i18n.cancelled ) || 'Cancelled';
									header.appendChild( badge );
								}
							}
							var actions = btn.closest( '.gg-booking-instructor-dashboard__session-actions' );
							if ( actions && actions.parentNode ) {
								actions.parentNode.removeChild( actions );
							}
						} else {
							var msg = ( res.data && ( res.data.message || ( res.data.data && res.data.data.message ) ) )
								|| 'The class could not be cancelled.';
							window.alert( msg );
							btn.disabled    = false;
							btn.textContent = originalLabel;
						}
					} )
					.catch( function () {
						window.alert( ggCoreT( 'classCancelFailed', 'The class could not be cancelled.' ) );
						btn.disabled    = false;
						btn.textContent = originalLabel;
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Instructor Dashboard — Find a Sub
	// -----------------------------------------------------------------------

	/**
	 * Asking the team for cover, and taking the ask back.
	 *
	 * Delegated from the container rather than bound per button, because the
	 * control redraws itself after every action — binding the buttons directly
	 * would mean re-binding each freshly-created one, and a missed re-bind is a
	 * button that silently does nothing.
	 */
	function bindInstructorFindASub() {
		document.querySelectorAll( '.gg-booking-find-a-sub' ).forEach( function ( box ) {
			box.addEventListener( 'click', function ( event ) {
				var btn = event.target.closest( '[data-find-a-sub]' );
				if ( ! btn || ! box.contains( btn ) ) {
					return;
				}
				submitFindASub( box, btn );
			} );
		} );
	}

	function submitFindASub( box, btn ) {
		var mode      = btn.dataset.findASub;
		var sessionId = box.dataset.sessionId;
		var feedback  = box.querySelector( '.gg-booking-find-a-sub__feedback' );

		if ( mode === 'claim' ) {
			claimSubRequest( box, btn, feedback );
			return;
		}

		if ( mode === 'request' ) {
			var confirmMsg = ( config.i18n && config.i18n.findSubConfirm )
				|| 'Ask the teaching team to cover this class?';
			if ( ! window.confirm( confirmMsg ) ) {
				return;
			}
		}

		var original = btn.textContent;
		btn.disabled    = true;
		btn.textContent = ( config.i18n && config.i18n.saving ) || 'Saving…';
		clearFeedback( feedback );

		fetch( config.restUrl + 'instructor/sessions/' + encodeURIComponent( sessionId ) + '/sub-request', {
			method: mode === 'request' ? 'POST' : 'DELETE',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			}
		} )
			.then( function ( r ) { return r.json().then( function ( data ) { return { ok: r.ok, data: data }; } ); } )
			.then( function ( res ) {
				if ( res.ok && res.data && res.data.success ) {
					// Swap the control in place rather than reloading — an
					// instructor doing this on a phone between classes should
					// not lose their scroll position.
					renderFindASubState( box, mode === 'request' );
					showFeedback(
						box.querySelector( '.gg-booking-find-a-sub__feedback' ),
						res.data.message || '',
						'success'
					);
					return;
				}
				btn.disabled    = false;
				btn.textContent = original;
				showFeedback( feedback, ( res.data && res.data.message ) || 'Something went wrong.', 'error' );
			} )
			.catch( function () {
				btn.disabled    = false;
				btn.textContent = original;
				showFeedback( feedback, ggCoreT( 'networkErrorRetry', 'Network error. Please try again.' ), 'error' );
			} );
	}

	/**
	 * Takes another instructor's class from the "needs a sub" list. On success
	 * the button is replaced by the confirmation — the class is theirs now and
	 * appears in their schedule on the next load. A 409 (somebody was quicker)
	 * also retires the button: there is nothing left to take.
	 */
	function claimSubRequest( box, btn, feedback ) {
		var confirmMsg = ( config.i18n && config.i18n.claimSubConfirm )
			|| 'Take this class? You will be teaching it.';
		if ( ! window.confirm( confirmMsg ) ) {
			return;
		}

		var original = btn.textContent;
		btn.disabled    = true;
		btn.textContent = ( config.i18n && config.i18n.saving ) || 'Saving…';
		clearFeedback( feedback );

		fetch( config.restUrl + 'instructor/sub-requests/' + encodeURIComponent( box.dataset.requestId ) + '/claim', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			}
		} )
			.then( function ( r ) { return r.json().then( function ( data ) { return { ok: r.ok, status: r.status, data: data }; } ); } )
			.then( function ( res ) {
				var msg = ( res.data && res.data.message ) || '';
				if ( ( res.ok && res.data && res.data.success ) || res.status === 409 ) {
					btn.remove();
					showFeedback( feedback, msg, res.ok ? 'success' : 'error' );
					return;
				}
				btn.disabled    = false;
				btn.textContent = original;
				showFeedback( feedback, msg || 'Something went wrong.', 'error' );
			} )
			.catch( function () {
				btn.disabled    = false;
				btn.textContent = original;
				showFeedback( feedback, ggCoreT( 'networkErrorRetry', 'Network error. Please try again.' ), 'error' );
			} );
	}

	/**
	 * Redraws the box for the requested / not-requested state. The delegated
	 * listener lives on the container, so replacing its children needs no
	 * re-binding.
	 */
	function renderFindASubState( box, isOpen ) {
		var feedback = box.querySelector( '.gg-booking-find-a-sub__feedback' );
		box.innerHTML = '';

		if ( isOpen ) {
			var pending = document.createElement( 'span' );
			pending.className   = 'gg-booking-find-a-sub__pending';
			pending.textContent = ( config.i18n && config.i18n.subRequested ) || 'Sub requested — waiting for a taker';
			box.appendChild( pending );
		}

		var btn = document.createElement( 'button' );
		btn.type      = 'button';
		btn.className = 'gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm '
			+ ( isOpen ? 'gg-booking-find-a-sub__withdraw' : 'gg-booking-find-a-sub__request' );
		btn.setAttribute( 'data-find-a-sub', isOpen ? 'withdraw' : 'request' );
		btn.textContent = isOpen
			? ( ( config.i18n && config.i18n.withdraw ) || 'Withdraw' )
			: ( ( config.i18n && config.i18n.findASub ) || 'Find a Sub' );
		box.appendChild( btn );

		if ( ! feedback ) {
			feedback = document.createElement( 'span' );
			feedback.className = 'gg-booking-find-a-sub__feedback';
			feedback.setAttribute( 'role', 'status' );
			feedback.setAttribute( 'aria-live', 'polite' );
		}
		box.appendChild( feedback );
	}

	// -----------------------------------------------------------------------
	// Instructor Dashboard — walk-in form
	// -----------------------------------------------------------------------

	function bindInstructorWalkInForm() {
		document.querySelectorAll( '.gg-booking-walkin' ).forEach( function ( walkin ) {
			var toggle   = walkin.querySelector( '.gg-booking-walkin__toggle' );
			var form     = walkin.querySelector( '.gg-booking-walkin__form' );
			var submit   = walkin.querySelector( '[data-walkin-submit]' );
			var feedback = walkin.querySelector( '[data-walkin-feedback]' );

			if ( ! toggle || ! form || ! submit ) {
				return;
			}

			toggle.addEventListener( 'click', function () {
				var open = form.hasAttribute( 'hidden' );
				if ( open ) {
					form.removeAttribute( 'hidden' );
					toggle.setAttribute( 'aria-expanded', 'true' );
				} else {
					form.setAttribute( 'hidden', '' );
					toggle.setAttribute( 'aria-expanded', 'false' );
				}
			} );

			submit.addEventListener( 'click', function () {
				var sessionId = walkin.dataset.sessionId;
				if ( ! sessionId ) {
					return;
				}

				function val( field ) {
					var el = walkin.querySelector( '[data-walkin-field="' + field + '"]' );
					return el ? ( el.value || '' ).trim() : '';
				}

				var overrideEl = walkin.querySelector( '[data-walkin-field="override_capacity"]' );
				var payload    = {
					first_name:        val( 'first_name' ),
					last_name:         val( 'last_name' ),
					email:             val( 'email' ),
					phone:             val( 'phone' ),
					override_capacity: overrideEl ? !! overrideEl.checked : false
				};

				if ( ! payload.first_name || ! payload.email ) {
					showFeedback( feedback, ggCoreT( 'nameEmailRequired', 'First name and email are required.' ), 'error' );
					return;
				}

				// If the override checkbox is present but unchecked, require
				// an explicit confirmation before submitting.
				if ( overrideEl && ! overrideEl.checked ) {
					showFeedback( feedback, ggCoreT( 'sessionFullOverride', 'Session is full. Check the override box to proceed.' ), 'error' );
					return;
				}

				submit.disabled = true;
				submit.textContent = ( config.i18n && config.i18n.saving ) || 'Saving…';
				clearFeedback( feedback );

				fetch( config.restUrl + 'instructor/sessions/' + encodeURIComponent( sessionId ) + '/walk-in', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					},
					body: JSON.stringify( payload )
				} )
					.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, data: d }; } ); } )
					.then( function ( res ) {
						if ( ! res.ok || ! res.data || ! res.data.success ) {
							var msg = ( res.data && ( res.data.message || ( res.data.data && res.data.data.message ) ) ) || 'Walk-in failed.';
							showFeedback( feedback, msg, 'error' );
							return;
						}

						showFeedback( feedback, res.data.label || 'Added.', 'success' );
						injectWalkInRow( walkin, res.data );
						resetWalkInForm( walkin );
					} )
					.catch( function () {
						showFeedback( feedback, ggCoreT( 'requestFailed', 'Request failed. Please try again.' ), 'error' );
					} )
					.then( function () {
						submit.disabled = false;
						submit.textContent = ggCoreT( 'addToClass', 'Add to Class' );
					} );
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Instructor Dashboard — message every confirmed participant of a class
	// -----------------------------------------------------------------------

	function bindInstructorMessageClass() {
		document.querySelectorAll( '[data-message-class]' ).forEach( function ( box ) {
			var toggle   = box.querySelector( '.gg-booking-message-class__toggle' );
			var form     = box.querySelector( '.gg-booking-message-class__form' );
			var send     = box.querySelector( '.gg-booking-message-class__send' );
			var feedback = box.querySelector( '.gg-booking-message-class__feedback' );

			if ( ! toggle || ! form || ! send ) {
				return;
			}

			toggle.addEventListener( 'click', function () {
				var open = form.hasAttribute( 'hidden' );
				if ( open ) {
					form.removeAttribute( 'hidden' );
					toggle.setAttribute( 'aria-expanded', 'true' );
				} else {
					form.setAttribute( 'hidden', '' );
					toggle.setAttribute( 'aria-expanded', 'false' );
				}
			} );

			send.addEventListener( 'click', function () {
				var sessionId = box.dataset.sessionId;
				var subjectEl = box.querySelector( '.gg-booking-message-class__subject' );
				var bodyEl    = box.querySelector( '.gg-booking-message-class__body' );
				var copyEl    = box.querySelector( '.gg-booking-message-class__copy-toggle' );

				var subject = subjectEl ? subjectEl.value.trim() : '';
				var body    = bodyEl ? bodyEl.value.trim() : '';

				if ( ! sessionId ) {
					return;
				}
				if ( ! subject || ! body ) {
					showFeedback( feedback, ( config.i18n && config.i18n.messageMissingFields ) || 'Subject and message are required.', 'error' );
					return;
				}

				send.disabled   = true;
				var origLabel   = send.textContent;
				send.textContent = ( config.i18n && config.i18n.sending ) || 'Sending…';
				clearFeedback( feedback );

				fetch( config.restUrl + 'instructor/sessions/' + encodeURIComponent( sessionId ) + '/message', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': config.nonce
					},
					body: JSON.stringify( {
						subject:   subject,
						message:   body,
						send_copy: !! ( copyEl && copyEl.checked )
					} )
				} )
					.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, data: d }; } ); } )
					.then( function ( res ) {
						if ( res.ok && res.data && res.data.success ) {
							showFeedback( feedback, res.data.message || 'Message sent.', 'success' );
							if ( subjectEl ) { subjectEl.value = ''; }
							if ( bodyEl ) { bodyEl.value = ''; }
							if ( copyEl ) { copyEl.checked = false; }
						} else {
							var msg = ( res.data && ( res.data.message || ( res.data.data && res.data.data.message ) ) )
								|| 'The message could not be sent.';
							showFeedback( feedback, msg, 'error' );
						}
					} )
					.catch( function () {
						showFeedback( feedback, ggCoreT( 'requestFailed', 'Request failed. Please try again.' ), 'error' );
					} )
					.then( function () {
						send.disabled    = false;
						send.textContent = origLabel;
					} );
			} );
		} );
	}

	function showFeedback( el, text, tone ) {
		if ( ! el ) {
			return;
		}
		el.textContent = text;
		el.style.color = tone === 'success' ? 'var(--gg-color-success)' : 'var(--gg-color-error)';
		// Explicit 'block': clearing the inline style ('') would let the
		// stylesheet's display:none on the feedback elements win, silently
		// swallowing the message.
		el.style.display = 'block';
	}

	function clearFeedback( el ) {
		if ( ! el ) {
			return;
		}
		el.textContent = '';
		el.style.display = 'none';
	}

	function resetWalkInForm( walkin ) {
		walkin.querySelectorAll( 'input' ).forEach( function ( i ) {
			if ( i.type === 'checkbox' ) {
				i.checked = false;
			} else {
				i.value = '';
			}
		} );
	}

	function injectWalkInRow( walkin, data ) {
		var list = walkin.closest( '.gg-booking-instructor-dashboard__roster' ).querySelector( '.gg-booking-instructor-dashboard__roster-list' );
		var emptyNote = walkin.closest( '.gg-booking-instructor-dashboard__roster' ).querySelector( '.gg-booking-instructor-dashboard__roster-empty' );

		if ( ! list ) {
			list = document.createElement( 'ul' );
			list.className = 'gg-booking-instructor-dashboard__roster-list';
			walkin.closest( '.gg-booking-instructor-dashboard__roster' ).insertBefore( list, walkin );
		}
		if ( emptyNote ) {
			emptyNote.remove();
		}

		var sessionId = walkin.dataset.sessionId;
		var roster    = walkin.closest( '.gg-booking-instructor-dashboard__roster' );
		var li = document.createElement( 'li' );
		li.className = 'gg-booking-roster-row';
		li.dataset.bookingId = data.booking_id;

		var who = document.createElement( 'span' );
		who.className = 'gg-booking-roster-row__who';

		var name = document.createElement( 'span' );
		name.className = 'gg-booking-roster-row__name';
		name.textContent = data.client_name || 'Walk-in';
		who.appendChild( name );

		// Mirror the server-rendered contact line (roster opted in via
		// data-show-contact) using the walk-in form's own values.
		if ( roster && roster.dataset.showContact ) {
			var email = data.email || ( walkin.querySelector( '[data-walkin-field="email"]' ) || {} ).value || '';
			var phone = data.phone || ( walkin.querySelector( '[data-walkin-field="phone"]' ) || {} ).value || '';
			if ( email || phone ) {
				var contact = document.createElement( 'span' );
				contact.className = 'gg-booking-roster-row__contact';
				if ( email ) {
					var emailLink = document.createElement( 'a' );
					emailLink.className = 'gg-booking-roster-row__contact-email';
					emailLink.href = 'mailto:' + email;
					emailLink.textContent = email;
					contact.appendChild( emailLink );
				}
				if ( phone ) {
					var phoneLink = document.createElement( 'a' );
					phoneLink.className = 'gg-booking-roster-row__contact-phone';
					phoneLink.href = 'tel:' + phone.replace( /[^\d+]/g, '' );
					phoneLink.textContent = phone;
					contact.appendChild( phoneLink );
				}
				who.appendChild( contact );
			}
		}

		var status = document.createElement( 'span' );
		status.className = 'gg-booking-roster-row__status gg-booking-roster-row__status--attended';
		status.dataset.status = 'attended';
		status.textContent = ATTENDANCE_LABELS.attended;

		var actions = document.createElement( 'span' );
		actions.className = 'gg-booking-roster-row__actions';
		[ 'attended', 'no_show', 'late_cancel' ].forEach( function ( s ) {
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'gg-booking-btn gg-booking-btn--sm gg-booking-roster-row__action gg-booking-roster-row__action--' + s;
			btn.setAttribute( 'data-check-in', '' );
			btn.dataset.sessionId = sessionId;
			btn.dataset.bookingId = data.booking_id;
			btn.dataset.status = s;
			btn.textContent = ATTENDANCE_LABELS[ s ];
			btn.addEventListener( 'click', function () {
				bindRosterCheckInSingle( btn );
			} );
			actions.appendChild( btn );
		} );

		li.appendChild( who );
		li.appendChild( status );
		li.appendChild( actions );
		list.appendChild( li );

		// Bump the roster count in the summary.
		var countEl = walkin.closest( '.gg-booking-instructor-dashboard__roster' ).querySelector( '.gg-booking-instructor-dashboard__roster-count' );
		if ( countEl ) {
			var match = countEl.textContent.match( /\d+/ );
			var n = match ? parseInt( match[0], 10 ) + 1 : 1;
			countEl.textContent = '(' + n + ')';
		}
	}

	// Internal single-button re-bind for newly-injected roster rows.
	function bindRosterCheckInSingle( btn ) {
		var sessionId = btn.dataset.sessionId;
		var bookingId = btn.dataset.bookingId;
		var status    = btn.dataset.status;
		if ( ! sessionId || ! bookingId || ! status ) {
			return;
		}
		var row         = btn.closest( '.gg-booking-roster-row' );
		var siblingBtns = row ? row.querySelectorAll( '[data-check-in]' ) : [];
		var original    = btn.textContent;

		askRosterLateMoney( btn ).then( function ( extra ) {
			if ( null === extra ) {
				return;
			}
			siblingBtns.forEach( function ( b ) { b.disabled = true; } );
			btn.textContent = ( config.i18n && config.i18n.saving ) || 'Saving…';

			return fetch( config.restUrl + 'instructor/sessions/' + encodeURIComponent( sessionId ) + '/check-in', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce
				},
				body: JSON.stringify( Object.assign( { booking_id: parseInt( bookingId, 10 ), status: status }, extra ) )
			} )
				.then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, data: d }; } ); } )
				.then( function ( res ) {
					if ( res.ok && res.data && res.data.success ) {
						applyAttendanceStatus( row, res.data.status || status );
						showRosterNote( row, res.data.message );
					}
				} )
				.catch( function () {} )
				.then( function () {
					siblingBtns.forEach( function ( b ) { b.disabled = false; } );
					btn.textContent = original;
				} );
		} );
	}

	// -----------------------------------------------------------------------
	// Gift card redeem (dashboard "Gift Card" tab — Gift Cards arc Phase 2)
	// -----------------------------------------------------------------------

	function bindGiftCardRedeem() {
		var btn = document.getElementById( 'gg-booking-redeem-gift-card' );
		if ( ! btn ) {
			return;
		}

		var input    = document.getElementById( 'gg-booking-gift-card-code' );
		var feedback = document.getElementById( 'gg-booking-gift-card-feedback' );
		var balance  = document.querySelector( '.gg-booking-gift-card-redeem__balance strong' );

		function showFeedback( message, ok ) {
			if ( ! feedback ) {
				return;
			}
			feedback.textContent = message;
			feedback.style.color = ok ? 'var(--gg-color-success)' : 'var(--gg-color-error)';
			feedback.style.display = '';
		}

		btn.addEventListener( 'click', function () {
			var code = input ? ( input.value || '' ).trim() : '';
			if ( '' === code ) {
				showFeedback( ( config.i18n && config.i18n.giftCardCodeRequired ) || 'Please enter a gift card code.', false );
				return;
			}

			btn.disabled = true;
			var original = btn.textContent;
			btn.textContent = ( config.i18n && config.i18n.redeeming ) || 'Redeeming…';

			fetch( config.restUrl + 'gift-cards/redeem', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce
				},
				body: JSON.stringify( { code: code } )
			} )
				.then( function ( r ) {
					return r.json().then( function ( body ) {
						return { ok: r.ok, body: body };
					} );
				} )
				.then( function ( res ) {
					if ( res.ok && res.body && res.body.status === 'ok' ) {
						showFeedback( '🎉 ' + ( res.body.message || 'Gift card redeemed!' ), true );
						if ( balance && res.body.new_balance_formatted ) {
							balance.textContent = res.body.new_balance_formatted;
						}
						if ( input ) {
							input.value = '';
						}
					} else {
						throw new Error( ( res.body && res.body.message ) || 'Could not redeem that code.' );
					}
				} )
				.catch( function ( err ) {
					showFeedback( err.message || ( config.i18n && config.i18n.giftCardError ) || 'Could not redeem that code.', false );
				} )
				.then( function () {
					btn.disabled = false;
					btn.textContent = original;
				} );
		} );
	}

	// -----------------------------------------------------------------------
	// Dashboard "Show all upcoming" reveal
	// -----------------------------------------------------------------------

	function bindShowMoreButtons() {
		document.querySelectorAll( '.gg-booking-dashboard__show-more-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var section = btn.closest( '.gg-booking-dashboard__section' );
				var more = section ? section.querySelector( '.gg-booking-dashboard__more' ) : null;
				if ( more ) {
					more.hidden = false;
				}
				btn.hidden = true;
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Portal Inbox (in-app notifications) — dismiss + mark-all-read.
	// The panel renders on BOTH dashboard seams, so bind by delegation on
	// document rather than per-widget lookups.
	// -----------------------------------------------------------------------

	function inboxSyncTabLabels( unreadCount ) {
		// The tab label carries the unread count ("Inbox (3)") — rewrite it in
		// place so dismiss / read-all feel immediate without a reload. Both
		// dashboards' tab buttons match one of these selectors.
		var tabs = document.querySelectorAll(
			'[data-tab="inbox"], [data-instr-tab="inbox"]'
		);
		tabs.forEach( function ( tab ) {
			var base = tab.textContent.replace( /\s*\(\d+\)\s*$/, '' );
			tab.textContent = unreadCount > 0 ? base + ' (' + unreadCount + ')' : base;
		} );
	}

	function inboxUnreadCountFromDom() {
		return document.querySelectorAll( '.gg-booking-inbox__item--unread' ).length;
	}

	function bindInboxActions() {
		document.addEventListener( 'click', function ( event ) {
			var dismissBtn = event.target.closest( '[data-gg-notif-dismiss]' );
			if ( dismissBtn ) {
				event.preventDefault();
				var id = dismissBtn.getAttribute( 'data-id' );
				if ( ! id ) {
					return;
				}
				dismissBtn.disabled = true;

				fetch( config.restUrl + 'notifications/' + id + '/dismiss', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': config.nonce }
				} )
					.then( function ( response ) {
						if ( ! response.ok ) {
							throw new Error( 'Dismiss failed' );
						}
						var item = dismissBtn.closest( '[data-gg-notif]' );
						var list = item ? item.closest( '.gg-booking-inbox__list' ) : null;
						if ( item && item.parentNode ) {
							item.parentNode.removeChild( item );
						}
						if ( list && ! list.querySelector( '[data-gg-notif]' ) ) {
							list.parentNode.removeChild( list );
						}
						inboxSyncTabLabels( inboxUnreadCountFromDom() );
					} )
					.catch( function () {
						dismissBtn.disabled = false;
					} );
				return;
			}

			var readAllBtn = event.target.closest( '[data-gg-notif-read-all]' );
			if ( readAllBtn ) {
				event.preventDefault();
				readAllBtn.disabled = true;

				fetch( config.restUrl + 'notifications/read-all', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': config.nonce }
				} )
					.then( function ( response ) {
						if ( ! response.ok ) {
							throw new Error( 'Read-all failed' );
						}
						document
							.querySelectorAll( '.gg-booking-inbox__item--unread' )
							.forEach( function ( item ) {
								item.classList.remove( 'gg-booking-inbox__item--unread' );
							} );
						if ( readAllBtn.parentNode ) {
							readAllBtn.parentNode.removeChild( readAllBtn );
						}
						inboxSyncTabLabels( 0 );
					} )
					.catch( function () {
						readAllBtn.disabled = false;
					} );
				return;
			}

			// Opening a notification reads it. Anywhere on the row counts —
			// including a row with no link, where "I have seen this" was
			// previously only expressible by throwing the notification away.
			var item = event.target.closest( '[data-gg-notif]' );
			if ( ! item || ! item.classList.contains( 'gg-booking-inbox__item--unread' ) ) {
				return;
			}

			var notifId = item.getAttribute( 'data-id' );
			if ( ! notifId ) {
				return;
			}

			// No preventDefault: when the row is a link, the browser navigates
			// while this is in flight. `keepalive` is what lets the request
			// survive the page unload — without it the stamp is cancelled on
			// exactly the rows people actually open, and the count never drops.
			item.classList.remove( 'gg-booking-inbox__item--unread' );
			inboxSyncTabLabels( inboxUnreadCountFromDom() );

			fetch( config.restUrl + 'notifications/' + notifId + '/read', {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: { 'X-WP-Nonce': config.nonce }
			} ).catch( function () {
				// The class is already off and the row is on its way out of
				// view. Restoring the unread state here would flash it back at
				// someone mid-navigation to say a stamp failed, which they can
				// do nothing about; the next render reads the truth from the
				// database either way.
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Boot
	// -----------------------------------------------------------------------

	function boot() {
		bindInboxActions();
		bindCancelButtons();
		bindShowMoreButtons();
		bindMembershipCancelButtons();
		bindBillingOptionButtons();
		bindRateChangeButtons();
		bindPayAheadButtons();
		bindPaymentMethods();
		bindWaitlistLeaveButtons();
		bindWaiverSignButtons();
		bindTncModal();
		bindDashboardTabs();
		bindHouseholdManagement();
		bindProfilePhotoUpload();
		bindProfileSave();
		bindGiftCardRedeem();
		bindInstructorTabs();
		bindInstructorRangeFilter();
		bindInstructorPhotoUpload();
		bindInstructorProfileSave();
		bindInstructorRosterCheckIn();
		bindInstructorCancelSession();
		bindInstructorFindASub();
		bindInstructorWalkInForm();
		bindInstructorMessageClass();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();

// =============================================================================
// Schedule widget — ajax filter and pagination (card and list views)
// =============================================================================
( function () {
	'use strict';

	init();

	function init() {
		// Room cascade — when a Location filter dropdown changes inside any
		// schedule filter bar, hide rooms whose data-location-id doesn't
		// match the chosen Location. Slim mirror of admin/initRoomCascade()
		// — the admin JS isn't loaded on the frontend, so we re-implement
		// the same selector contract here. Both call sites stay in sync via
		// their shared data-room-target convention.
		const applyRoomCascade = function ( triggerEl ) {
			const targetName = triggerEl.getAttribute( 'data-room-target' );
			if ( ! targetName ) return;
			const targets = document.getElementsByName( targetName );
			if ( ! targets || ! targets.length ) return;
			const targetEl  = targets[ 0 ];
			const locId     = String( triggerEl.value || '0' );
			let resetWhen   = false;

			// "All locations" (empty trigger) is a filter-bar state, not a real
			// location — show every room rather than hiding them all. (This is
			// where the frontend filter bar diverges from the admin block
			// editor, where a 0 / "use class default" location intentionally
			// hides specific rooms because a room must belong to a concrete
			// location.) Without this branch, no real room option matches
			// locId '0' (rooms always carry a real data-location-id), so the
			// Room dropdown collapsed to just "All rooms" on page load.
			if ( '0' === locId ) {
				Array.prototype.forEach.call( targetEl.options, function ( opt ) {
					opt.hidden   = false;
					opt.disabled = false;
				} );
				return;
			}

			Array.prototype.forEach.call( targetEl.options, function ( opt ) {
				const optLoc = opt.getAttribute( 'data-location-id' );
				if ( '0' === optLoc || null === optLoc ) {
					opt.hidden   = false;
					opt.disabled = false;
					return;
				}
				const matches = ( optLoc === locId );
				opt.hidden    = ! matches;
				opt.disabled  = ! matches;
				if ( opt.selected && ! matches ) {
					resetWhen = true;
				}
			} );

			if ( resetWhen ) {
				targetEl.value = '';
			}
		};

		document.querySelectorAll( 'select.gg-booking-room-cascade-trigger' ).forEach( function ( triggerEl ) {
			applyRoomCascade( triggerEl );
			triggerEl.addEventListener( 'change', function () {
				applyRoomCascade( triggerEl );
			} );
		} );

		// Filter form submission — delegated from document.
		document.addEventListener( 'submit', function ( e ) {
			const form = e.target.closest( '[data-gg-booking-schedule-filter="true"]' );
			if ( ! form ) return;

			// Skip calendar view forms — they have data-gg-booking-calendar-filter too
			// and are handled by gg-booking-schedule-calendar.js.
			if ( form.dataset.ggCalendarFilter && ! form.dataset.ggTarget ) return;

			e.preventDefault();
			handleFilterSubmit( form );
		} );

		// Live filtering (D1) — re-query as the visitor changes any filter,
		// without requiring the Filter button. Scoped to card/list filter forms
		// (data-gg-booking-schedule-filter); calendar forms have no such
		// attribute and are handled by gg-booking-schedule-calendar.js. The
		// submit button + form action remain as the no-JS fallback.
		const ggDebounce = function ( fn, wait ) {
			let timer;
			return function () {
				const ctx = this, args = arguments;
				window.clearTimeout( timer );
				timer = window.setTimeout( function () { fn.apply( ctx, args ); }, wait );
			};
		};

		// Dropdowns + range selects fire immediately on change. The room-cascade
		// change listener is bound directly on its <select>, so it runs before
		// this delegated document-level handler — meaning we read the
		// already-reset room value here.
		document.addEventListener( 'change', function ( e ) {
			if ( e.target.name === 'gg_search' ) return; // search → input listener
			const form = e.target.closest( '[data-gg-booking-schedule-filter="true"]' );
			if ( ! form ) return;
			handleFilterSubmit( form );
		} );

		// Free-text search re-queries as the visitor types, debounced so we
		// don't fire on every keystroke. The stale-response guard in
		// fetchFragment() drops any superseded request.
		const ggDebouncedSearch = ggDebounce( function ( form ) {
			handleFilterSubmit( form );
		}, 300 );
		document.addEventListener( 'input', function ( e ) {
			if ( e.target.name !== 'gg_search' ) return;
			const form = e.target.closest( '[data-gg-booking-schedule-filter="true"]' );
			if ( ! form ) return;
			ggDebouncedSearch( form );
		} );

		// Custom date picker form — delegated.
		document.addEventListener( 'submit', function ( e ) {
			const form = e.target.closest( '.gg-booking-schedule-date-filter__picker' );
			if ( ! form ) return;
			e.preventDefault();

			const widgetEl = form.closest( '.gg-booking-widget-inner' );
			if ( ! widgetEl ) return;

			const formData = new FormData( form );
			const params   = {};
			formData.forEach( function ( value, key ) {
				if ( key === 'gg_cal_view' ) return;
				params[ key ] = value;
			} );

			fetchFragment( widgetEl, params );
		} );

		// Date range quick buttons — delegated (capture phase so we beat
		// Elementor's instant-page script and browser navigation).
		document.addEventListener( 'click', function ( e ) {
			const btn = e.target.closest( '[data-gg-booking-date-btn="true"]' );
			if ( ! btn ) return;
			e.preventDefault();
			e.stopPropagation();

			const widgetEl = btn.closest( '.gg-booking-widget-inner' );
			if ( ! widgetEl ) return;

			const btnUrl    = new URL( btn.href, window.location.origin );
			const dateRange = btnUrl.searchParams.get( 'date_range' ) || 'all';

			fetchFragment( widgetEl, { date_range: dateRange } );
		}, true );

		// Pagination — delegated.
		document.addEventListener( 'click', function ( e ) {
			const link = e.target.closest( '.gg-booking-pagination a' );
			if ( ! link ) return;

			const widgetEl = link.closest( '.gg-booking-widget-inner' );
			if ( ! widgetEl ) return;

			e.preventDefault();

			const linkUrl = new URL( link.href, window.location.origin );
			const page    = linkUrl.searchParams.get( 'gg_page' ) || '1';

			fetchFragment( widgetEl, { gg_page: page } );
		} );

		window.addEventListener( 'popstate', function ( e ) {
			if ( ! e.state || ! e.state.ggSchedule ) return;
			const { widgetId, params } = e.state.ggSchedule;
			const widgetEl = document.getElementById( 'gg-booking-schedule-' + widgetId );
			if ( widgetEl ) fetchFragment( widgetEl, params, false );
		} );

		// Modal Arc (A1c): Book → in-place booking popup. Delegated so it also
		// catches cards re-rendered by a fragment refresh. The button stays a
		// real <a href> to the booking page, so anything that prevents the
		// modal (JS off, missing host) falls through to a normal navigation.
		//
		// Capture phase + stopPropagation (rule 49): Elementor Pro's instant-
		// page link handler runs on capture and would navigate to the booking
		// page before a bubble-phase listener could preventDefault. We must
		// intercept first.
		document.addEventListener( 'click', function ( e ) {
			const btn = e.target.closest( 'a[data-gg-modal]' );
			if ( ! btn ) return;

			// No modal host or no booking-form runtime on this page → let the
			// link navigate to the booking page (the fallback).
			if ( typeof window.GGModal === 'undefined' || ! window.GGBookingForm ) return;

			const linkUrl = new URL( btn.href, window.location.origin );
			const handle  = linkUrl.searchParams.get( 'session_id' );
			if ( ! handle ) return; // malformed — let it navigate.

			e.preventDefault();
			e.stopPropagation();
			openBookingModal( btn.closest( '.gg-booking-widget-inner' ), handle );
		}, true );
	}

	// Fetches the gate-aware booking-form HTML for a session and opens it in
	// the GGModal host. On a confirmed booking the modal closes after a beat
	// and the originating schedule fragment refreshes so seat counts update.
	function openBookingModal( widgetEl, sessionHandle ) {
		const cfg     = window.gatherGrove || {};
		const restUrl = cfg.restUrl || '/wp-json/gather-grove/booking/v1/';
		const nonce   = cfg.nonce || '';

		// Per-instance Style scope for the body-mounted popup. A BookingForm
		// widget set to "Modal host" on this page emits a hidden marker carrying
		// its {{WRAPPER}} scope. We rebuild the FULL chain around the fetched
		// form so the widget's Style CSS (scoped to {{WRAPPER}}, which expands to
		// the short OR long form per Elementor build) matches inside the modal:
		// `.elementor-{post}` (outer) → `.elementor-element.elementor-element-{id}`
		// (inner). styleScope is also passed as GGModal panelClass for the body,
		// covering the short form. No host → raw HTML + global brand styles.
		const host       = document.querySelector( '[data-gg-booking-host]' );
		const styleScope = ( host && host.getAttribute( 'data-gg-style-scope' ) ) || '';
		const styleDoc   = ( host && host.getAttribute( 'data-gg-style-doc' ) ) || '';

		// Host widget identity → the fragment inherits the placed BookingForm's
		// saved content settings (toggles / labels / button text / success
		// message), so the popup matches what the studio configured, not just CSS.
		const hostEl   = ( host && host.getAttribute( 'data-gg-host-el' ) ) || '';
		const hostPost = ( host && host.getAttribute( 'data-gg-host-post' ) ) || '';

		// Per-placement palette: read the resolved --gg-* vars off the ORIGINATING
		// widget (widgetEl, the .gg-booking-widget-inner whose trigger fired — NOT
		// the shared modal host) so the popup recolors to match that placement's
		// palette. Inherit → the studio brand (a visual no-op). Passed per-open.
		const paletteVars = window.GGModal.readPaletteVars( widgetEl );

		let confirmed = false;
		function onConfirmed( event ) {
			confirmed = true;
			// Alt payment methods: the success state is a pay panel the booker
			// still has to use (Venmo button / QR / Zelle details) — leave the
			// modal open; the panel's Done button closes it.
			if ( event && event.detail && event.detail.holdOpen ) {
				return;
			}
			// Let the success state read for a moment, then close. The modal's
			// onClose handler does the schedule refresh.
			window.setTimeout( function () { window.GGModal.close(); }, 1800 );
		}

		let fetchUrl = restUrl + 'booking-form?session_id=' + encodeURIComponent( sessionHandle );
		if ( hostEl && hostPost ) {
			fetchUrl += '&host_el=' + encodeURIComponent( hostEl )
				+ '&host_post=' + encodeURIComponent( hostPost );
		}

		fetch(
			fetchUrl,
			{ credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } }
		)
			.then( function ( r ) { return r.json(); } )
			.then( function ( data ) {
				if ( ! data || ! data.html ) {
					throw new Error( 'No booking form returned.' );
				}

				// Merge the per-session config into window.gatherGroveBooking
				// without clobbering the page-level i18n set by
				// wp_localize_script (Object.assign is shallow).
				const prev      = window.gatherGroveBooking || {};
				const incoming  = data.config || {};
				const mergedI18n = Object.assign( {}, prev.i18n || {}, incoming.i18n || {} );
				window.gatherGroveBooking = Object.assign( {}, prev, incoming, { i18n: mergedI18n } );
				window.gatherGroveBookingPackages = data.packages || [];

				document.addEventListener( 'gg:booking:confirmed', onConfirmed );

				// Rebuild the Elementor wrapper chain around the form so the host
				// widget's per-instance Style CSS matches inside the modal. Falls
				// back to the raw HTML when no host is present on the page.
				let scopedHtml = data.html;
				if ( styleScope ) {
					scopedHtml = '<div class="elementor-element ' + styleScope + '">' + data.html + '</div>';
					if ( styleDoc ) {
						scopedHtml = '<div class="elementor ' + styleDoc + '">' + scopedHtml + '</div>';
					}
				}

				window.GGModal.open( {
					title:      data.title || '',
					width:      'medium',
					// Co-class the dialog so the BookingForm's card-chrome Style
					// controls (paired `.gg-modal.gg-booking-booking-modal …`) skin
					// the modal popup, and the in-modal form-card stripper can scope.
					dialogClass: 'gg-booking-booking-modal',
					panelClass: styleScope,
					paletteVars: paletteVars,
					content:    scopedHtml,
					onMount: function () {
						if ( window.GGBookingForm ) {
							window.GGBookingForm.mount();
						}
					},
					onClose: function () {
						document.removeEventListener( 'gg:booking:confirmed', onConfirmed );
						if ( window.GGBookingForm ) {
							window.GGBookingForm.teardown();
						}
						// Only refresh when something actually changed.
						if ( confirmed && widgetEl ) {
							fetchFragment( widgetEl, {}, false );
						}
					}
				} );
			} )
			.catch( function () {
				// The click was already intercepted, so surface a lightweight
				// modal error rather than leaving the visitor with no feedback.
				// They can dismiss and click again (the <a href> still works on
				// a normal click once any transient error clears).
				window.GGModal.open( {
					width:   'narrow',
					content: '<p class="gg-modal__error">'
						+ String( ( window.gatherGrove && window.gatherGrove.i18n && window.gatherGrove.i18n.bookingFormLoadError ) || 'Sorry — the booking form could not load. Please try again.' ).replace( /[&<>]/g, function ( ch ) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;' }[ ch ]; } )
						+ '</p>'
				} );
			} );
	}

	function handleFilterSubmit( form ) {
		const widgetEl = form.closest( '.gg-booking-widget-inner' );
		if ( ! widgetEl ) return;

		const formData = new FormData( form );
		const params   = {};
		formData.forEach( function ( value, key ) {
			if ( key === 'gg_cal_view' ) return;
			params[ key ] = value;
		} );

		fetchFragment( widgetEl, params );
	}

	function fetchFragment( widgetEl, extraParams, pushState ) {
		if ( pushState === undefined ) pushState = true;

		const config = ( window.ggScheduleWidgets || {} )[ widgetEl.id ];
		if ( ! config ) {
			console.warn( 'GG: no fragment config for widget', widgetEl.id );
			return;
		}

		// Skip calendar view — handled by gg-booking-schedule-calendar.js.
		if ( config.viewMode === 'calendar' ) return;

		const resultsEl = widgetEl.querySelector( '.gg-booking-schedule-results' );
		if ( ! resultsEl ) return;

		const url = new URL( config.restUrl );

		const params = {
			widget_id:        config.widgetId,
			view_mode:        config.viewMode,
			per_page:         config.perPage,
			booking_url:      config.bookingUrl,
			show_instructor:  config.showInstructor,
			show_location:    config.showLocation,
			show_room:        config.showRoom || 'no',
			show_price:       config.showPrice,
			show_capacity:    config.showCapacity,
			show_class_image: config.showClassImage,
			show_cancelled:   config.showCancelled,
			show_past_sessions: config.showPastSessions,
			no_classes_text:  config.noClassesText,
			book_button_behavior: config.bookButtonBehavior || 'modal',
		};

		// Merge active filter state from the current URL.
		const currentUrl = new URL( window.location.href );
		[
			'gg_category', 'ggrove_instructor', 'ggrove_location', 'ggrove_room',
			'gg_type', 'gg_level', 'gg_search', 'date_range', 'date_from', 'date_to', 'gg_page'
		].forEach( function ( key ) {
			const val = currentUrl.searchParams.get( key );
			if ( val ) params[ key ] = val;
		} );

		// Apply interaction overrides.
		Object.assign( params, extraParams );

		// Reset to page 1 unless explicitly paginating.
		if ( ! extraParams.gg_page ) {
			delete params.gg_page;
		}

		Object.entries( params ).forEach( function ( [ k, v ] ) {
			if ( v !== '' && v !== null && v !== undefined ) {
				url.searchParams.set( k, v );
			}
		} );

		resultsEl.style.opacity       = '0.5';
		resultsEl.style.transition    = 'opacity 0.15s';
		resultsEl.style.pointerEvents = 'none';

		// Stale-response guard — live filtering (typing in search, flipping
		// dropdowns) can fire several fetches in quick succession; abort the
		// prior one so only the latest query renders, never an out-of-order
		// earlier response.
		if ( widgetEl._ggFetchController ) {
			widgetEl._ggFetchController.abort();
		}
		const controller = new AbortController();
		widgetEl._ggFetchController = controller;

		fetch( url.toString(), {
			headers: { 'X-WP-Nonce': config.nonce },
			credentials: 'same-origin',
			signal: controller.signal,
		} )
		.then( function ( r ) {
			if ( ! r.ok ) throw new Error( 'Fragment fetch failed: ' + r.status );
			return r.json();
		} )
		.then( function ( data ) {
			if ( data.html ) {
				resultsEl.outerHTML = data.html;
			}

			if ( pushState ) {
				const pageUrl = new URL( window.location.href );
				Object.entries( extraParams ).forEach( function ( [ k, v ] ) {
					if ( v && k !== 'widget_id' && k !== 'view_mode' ) {
						pageUrl.searchParams.set( k, v );
					} else if ( ! v ) {
						pageUrl.searchParams.delete( k );
					}
				} );
				window.history.pushState(
					{ ggSchedule: { widgetId: config.widgetId, params: extraParams } },
					'',
					pageUrl.toString()
				);
			}
		} )
		.catch( function ( err ) {
			// A superseded request was aborted by a newer one — not an error.
			if ( err && err.name === 'AbortError' ) return;
			console.error( 'GG schedule fragment error:', err );
		} )
		.finally( function () {
			// Only clear the loading state if this is still the latest request;
			// an aborted/superseded request must not un-dim results that the
			// newer in-flight request is still loading.
			if ( widgetEl._ggFetchController !== controller ) return;
			const newResultsEl = widgetEl.querySelector( '.gg-booking-schedule-results' );
			if ( newResultsEl ) {
				newResultsEl.style.opacity       = '';
				newResultsEl.style.pointerEvents = '';
			}
		} );
	}

} )();

// =============================================================================
// GGLogin — chained login + register modal (Modal Arc PR-B; register state
// added for the in-modal account-creation flow, rule 148)
//
// A system-level auth prompt that any gate can trigger without leaving the
// page: it builds a minimal .gg-booking-login-form (reusing the base form CSS),
// opens it in the generic GGModal host, POSTs to /auth/login (or /auth/register
// in the register state), and on success runs an onSuccess callback (default:
// reload, so the gate clears and the originating form re-renders for the
// now-authenticated visitor). The modal carries both a login and a register
// panel; a toggle link swaps between them in place (no second modal).
//
// Distinct from the LoginWidget's own button-mode modal: that's a *placed
// widget* (header/CTA) with per-instance styling that routes to the dashboard
// on success. GGLogin is the always-available chaining primitive that lives in
// core.js (the LoginWidget script doesn't ship on a bare booking page). Config
// rides on window.gatherGrove.login + window.gatherGrove.register.
// =============================================================================
( function () {
	'use strict';

	function esc( s ) {
		return String( s == null ? '' : s )
			.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' ).replace( /"/g, '&quot;' );
	}

	function loginPanelHtml( L, registerEnabled ) {
		var rememberRow = L.rememberLabel
			? '<label class="gg-booking-login-form__remember"><input type="checkbox" name="remember" value="1"> <span>' + esc( L.rememberLabel ) + '</span></label>'
			: '';
		var forgot = L.forgotUrl
			? '<a class="gg-booking-login-form__link" href="' + esc( L.forgotUrl ) + '">' + esc( L.forgotText || 'Forgot password?' ) + '</a>'
			: '';
		var toggle = registerEnabled
			? '<button type="button" class="gg-booking-login-form__link gg-booking-auth__switch" data-auth-switch="register">' + esc( L.registerToggle || 'Sign up' ) + '</button>'
			: '';
		var links = ( forgot || toggle )
			? '<div class="gg-booking-login-form__links">' + forgot + toggle + '</div>'
			: '';
		return '<form class="gg-booking-login-form gg-booking-login-form--modal" novalidate>'
			+ '<div class="gg-booking-login-form__error" role="alert" aria-live="polite"></div>'
			+ '<label class="gg-booking-login-form__label" for="gg-login-email">' + esc( L.emailLabel || 'Username or Email' ) + '</label>'
			+ '<input class="gg-booking-login-form__input" type="text" id="gg-login-email" name="email" autocomplete="username" placeholder="' + esc( L.emailPlaceholder || '' ) + '" required>'
			+ '<label class="gg-booking-login-form__label" for="gg-login-password">' + esc( L.passwordLabel || 'Password' ) + '</label>'
			+ '<input class="gg-booking-login-form__input" type="password" id="gg-login-password" name="password" autocomplete="current-password" required>'
			+ rememberRow
			+ '<button type="submit" class="gg-booking-login-form__submit gg-booking-btn gg-booking-btn--primary">' + esc( L.submit || 'Sign In' ) + '</button>'
			+ links
			+ '</form>';
	}

	function registerPanelHtml( R, L ) {
		var hint = R.passwordHint
			? '<span class="gg-booking-login-form__hint">' + esc( R.passwordHint ) + '</span>'
			: '';
		// Phone row, rendered only when the studio has booking.require_phone on
		// (the server default). AuthController::register() rejects a phone-less
		// registration, so omitting the field here made the modal a dead end —
		// "Please enter a phone number." with nothing to type it into. The
		// LoginWidget's own renderer has always drawn this row; rule 148 keeps
		// the two renderers separate, so it had to be taught here too.
		var phoneRow = R.requirePhone
			? '<label class="gg-booking-login-form__label" for="gg-register-phone">' + esc( R.phoneLabel || 'Phone' ) + '</label>'
				+ '<input class="gg-booking-login-form__input" type="tel" id="gg-register-phone" name="phone" autocomplete="tel" required>'
			: '';
		return '<form class="gg-booking-login-form gg-booking-login-form--modal gg-booking-register-form" novalidate>'
			+ '<div class="gg-booking-login-form__error" role="alert" aria-live="polite"></div>'
			+ '<label class="gg-booking-login-form__label" for="gg-register-name">' + esc( R.nameLabel || 'Full Name' ) + '</label>'
			+ '<input class="gg-booking-login-form__input" type="text" id="gg-register-name" name="name" autocomplete="name" placeholder="' + esc( R.namePlaceholder || '' ) + '">'
			+ '<label class="gg-booking-login-form__label" for="gg-register-email">' + esc( R.emailLabel || 'Email' ) + '</label>'
			+ '<input class="gg-booking-login-form__input" type="email" id="gg-register-email" name="email" autocomplete="email" placeholder="' + esc( R.emailPlaceholder || '' ) + '" required>'
			+ phoneRow
			+ '<label class="gg-booking-login-form__label" for="gg-register-password">' + esc( R.passwordLabel || 'Password' ) + '</label>'
			+ '<input class="gg-booking-login-form__input" type="password" id="gg-register-password" name="password" autocomplete="new-password" minlength="8" required>'
			+ hint
			+ '<button type="submit" class="gg-booking-login-form__submit gg-booking-btn gg-booking-btn--primary">' + esc( R.submit || 'Create Account' ) + '</button>'
			+ '<div class="gg-booking-login-form__links"><button type="button" class="gg-booking-login-form__link gg-booking-auth__switch" data-auth-switch="login">' + esc( ( L && L.loginToggle ) || 'Already have an account? Log in' ) + '</button></div>'
			+ '</form>';
	}

	function buildAuthHtml( L, R, registerEnabled, initialView ) {
		var loginActive = ( 'register' !== initialView );
		var register = registerEnabled
			? '<div class="gg-booking-auth__panel" data-auth-view="register"' + ( loginActive ? ' hidden' : '' ) + '>' + registerPanelHtml( R, L ) + '</div>'
			: '';
		return '<div class="gg-booking-auth">'
			+ '<div class="gg-booking-auth__panel" data-auth-view="login"' + ( loginActive ? '' : ' hidden' ) + '>' + loginPanelHtml( L, registerEnabled ) + '</div>'
			+ register
			+ '</div>';
	}

	function postAuth( cfg, endpoint, payload, errorEl, submit, fallbackErr, networkErr, onSuccess, onRefused ) {
		if ( errorEl ) { errorEl.classList.remove( 'is-visible' ); errorEl.textContent = ''; }
		if ( submit ) { submit.disabled = true; submit.classList.add( 'is-loading' ); }

		fetch( ( cfg.restUrl || '/wp-json/gather-grove/booking/v1/' ) + endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce || '' },
			body: JSON.stringify( payload )
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { status: r.status, body: b }; } ); } )
			.then( function ( res ) {
				if ( res.status >= 200 && res.status < 300 && res.body && res.body.success ) {
					onSuccess( res.body );
					return;
				}
				if ( onRefused && onRefused( res.body || {} ) ) {
					return;
				}
				showErr( errorEl, ( res.body && res.body.message ) || fallbackErr );
			} )
			.catch( function () {
				showErr( errorEl, networkErr );
			} )
			.finally( function () {
				if ( submit ) { submit.disabled = false; submit.classList.remove( 'is-loading' ); }
			} );
	}

	function wireAuth( body, cfg, L, R, onSuccess ) {
		var loginForm = body.querySelector( '[data-auth-view="login"] .gg-booking-login-form' );
		var regForm   = body.querySelector( '[data-auth-view="register"] .gg-booking-login-form' );

		if ( loginForm ) {
			var loginErr    = loginForm.querySelector( '.gg-booking-login-form__error' );
			var loginSubmit = loginForm.querySelector( '.gg-booking-login-form__submit' );
			loginForm.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				var payload = {
					email:    ( loginForm.querySelector( '[name="email"]' )    || {} ).value || '',
					password: ( loginForm.querySelector( '[name="password"]' ) || {} ).value || '',
					remember: !! ( loginForm.querySelector( '[name="remember"]' ) || {} ).checked
				};
				// Second step of a two-factor sign-in (rule 244): once asked
				// for, the code goes with the password on every retry.
				var codeEl = loginForm.querySelector( '[name="two_factor_code"]' );
				if ( codeEl && '' !== codeEl.value.trim() ) {
					payload.two_factor_code = codeEl.value.trim();
				}
				postAuth(
					cfg, 'auth/login',
					payload,
					loginErr, loginSubmit,
					L.genericError || 'Login failed. Please try again.',
					L.networkError || 'Network error. Please try again.',
					onSuccess,
					function ( body ) {
						if ( 'gg_two_factor_required' !== body.code && 'gg_two_factor_invalid' !== body.code ) {
							return false;
						}
						var field = showTwoFactorStep( loginForm, body, L );
						if ( 'gg_two_factor_invalid' === body.code ) {
							showErr( loginErr, body.message || '' );
							field.value = '';
						}
						field.focus();
						return true;
					}
				);
			} );
		}

		if ( regForm ) {
			var regErr    = regForm.querySelector( '.gg-booking-login-form__error' );
			var regSubmit = regForm.querySelector( '.gg-booking-login-form__submit' );
			regForm.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				var password = ( regForm.querySelector( '[name="password"]' ) || {} ).value || '';
				if ( password.length < 8 ) {
					showErr( regErr, R.shortPassword || 'Password must be at least 8 characters.' );
					return;
				}
				// Phone is required only when the studio renders the field
				// (booking.require_phone). Mirrors gg-booking-login.js — the
				// server re-enforces either way; this just names the empty
				// field instead of bouncing off a 400.
				var phoneEl = regForm.querySelector( '[name="phone"]' );
				if ( phoneEl && phoneEl.hasAttribute( 'required' ) && '' === phoneEl.value.trim() ) {
					showErr( regErr, R.phoneRequired || 'Please enter a phone number.' );
					phoneEl.focus();
					return;
				}
				postAuth(
					cfg, 'auth/register',
					{
						name:     ( regForm.querySelector( '[name="name"]' )  || {} ).value || '',
						email:    ( regForm.querySelector( '[name="email"]' ) || {} ).value || '',
						password: password,
						phone:    phoneEl ? phoneEl.value : ''
					},
					regErr, regSubmit,
					R.genericError || 'Sign-up failed. Please try again.',
					R.networkError || 'Network error. Please try again.',
					onSuccess
				);
			} );
		}

		// Toggle between login + register panels in place, updating the modal
		// title to match. Delegated so both panels' switch buttons are caught.
		body.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '.gg-booking-auth__switch' );
			if ( ! btn ) { return; }
			showView( body, btn.getAttribute( 'data-auth-switch' ), L, R );
		} );
	}

	// Reveal the two-factor code field above the submit button (once) and
	// return the input (rule 244). The server's message is the hint; the
	// link is wp-login.php, where the 2FA plugin's own prompt runs.
	function showTwoFactorStep( form, body, L ) {
		var wrap = form.querySelector( '.gg-booking-login-form__two-factor' );
		if ( ! wrap ) {
			wrap = document.createElement( 'div' );
			wrap.className = 'gg-booking-login-form__two-factor';
			wrap.innerHTML = '<label class="gg-booking-login-form__label" for="gg-login-two-factor">' + esc( L.twoFactorLabel || 'Authentication code' ) + '</label>'
				+ '<input class="gg-booking-login-form__input" type="text" id="gg-login-two-factor" name="two_factor_code" autocomplete="one-time-code" required>'
				+ '<span class="gg-booking-login-form__hint"></span>';
			var submit = form.querySelector( '.gg-booking-login-form__submit' );
			if ( submit ) {
				submit.parentNode.insertBefore( wrap, submit );
			} else {
				form.appendChild( wrap );
			}
		}

		wrap.querySelector( '.gg-booking-login-form__hint' ).textContent =
			( 'gg_two_factor_required' === body.code && body.message ) ? body.message : '';

		var loginUrl = body.data && body.data.login_url;
		if ( loginUrl && ! wrap.querySelector( '.gg-booking-login-form__link' ) ) {
			var link = document.createElement( 'a' );
			link.className = 'gg-booking-login-form__link';
			link.href = loginUrl;
			link.textContent = L.twoFactorFallback || 'Trouble with the code? Use the standard login page.';
			wrap.appendChild( link );
		}

		return wrap.querySelector( '[name="two_factor_code"]' );
	}

	function showView( body, view, L, R ) {
		var panels = body.querySelectorAll( '.gg-booking-auth__panel' );
		Array.prototype.forEach.call( panels, function ( panel ) {
			var match = ( panel.getAttribute( 'data-auth-view' ) === view );
			panel.hidden = ! match;
		} );

		var titleEl = document.getElementById( 'gg-modal-title' );
		if ( titleEl ) {
			titleEl.textContent = ( 'register' === view ? ( R.title || '' ) : ( L.title || '' ) );
		}

		var first = body.querySelector( '[data-auth-view="' + view + '"] input:not([type="hidden"])' );
		if ( first ) { first.focus(); }
	}

	function showErr( el, msg ) {
		if ( ! el ) { return; }
		el.textContent = msg;
		el.classList.add( 'is-visible' );
	}

	window.GGLogin = {
		open: function ( opts ) {
			opts = opts || {};
			// No modal host → let the caller's fallback URL navigate (the
			// gate links are real <a href> to the login page).
			if ( typeof window.GGModal === 'undefined' ) {
				if ( opts.fallbackUrl ) { window.location.href = opts.fallbackUrl; }
				return;
			}
			var cfg             = window.gatherGrove || {};
			var L               = cfg.login || {};
			var R               = cfg.register || {};
			var registerEnabled = ( false !== L.registerEnabled );
			var initialView     = ( 'register' === opts.view && registerEnabled ) ? 'register' : 'login';
			var onSuccess       = ( typeof opts.onSuccess === 'function' )
				? opts.onSuccess
				: function () { window.location.reload(); };

			window.GGModal.open( {
				title:   opts.title || ( 'register' === initialView ? ( R.title || 'Sign Up' ) : ( L.title || 'Log In' ) ),
				width:   'narrow',
				content: buildAuthHtml( L, R, registerEnabled, initialView ),
				onMount: function ( body ) {
					wireAuth( body, cfg, L, R, function ( data ) {
						onSuccess( data );
					} );
					var first = body.querySelector( '[data-auth-view="' + initialView + '"] input:not([type="hidden"])' );
					if ( first ) { first.focus(); }
				}
			} );
		}
	};

	// Capture phase (rule 49) so we beat Elementor's instant-page link nav —
	// the gate "Log In" buttons are real <a href> to the login page (the
	// JS-off / no-modal fallback). On success the page reloads so the gate
	// clears and the booking form re-renders for the authenticated visitor.
	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( 'a[data-gg-login]' );
		if ( ! link ) { return; }
		if ( typeof window.GGModal === 'undefined' ) { return; } // href navigates
		e.preventDefault();
		e.stopPropagation();
		window.GGLogin.open( { fallbackUrl: link.href } );
	}, true );

	// "Create account" links (LoginWidget signup link; rule 148) open the
	// GGLogin modal directly on the register view. Same capture-phase +
	// fallback contract as data-gg-login. When the click originated inside the
	// LoginWidget's own button-mode modal, close that first (dispatch Escape —
	// its IIFE listens for it) so we don't stack two modals.
	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( 'a[data-gg-register]' );
		if ( ! link ) { return; }
		if ( typeof window.GGModal === 'undefined' ) { return; } // href navigates
		e.preventDefault();
		e.stopPropagation();
		if ( document.querySelector( '.gg-booking-login-modal' ) ) {
			document.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Escape' } ) );
		}
		window.GGLogin.open( { view: 'register', fallbackUrl: link.href } );
	}, true );

} )();
