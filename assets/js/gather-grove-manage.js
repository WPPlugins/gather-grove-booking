/**
 * The emailed "Manage booking" page (templates/manage-booking.php,
 * appointments-parity spec §4.3): pick a new time, or cancel.
 *
 * Talks to the same REST routes as the booking widget. The manage-link token
 * rides on every write; the server decides everything (slot rules, the
 * cancellation window), this only renders its answers.
 */
( function () {
	'use strict';

	var root = document.querySelector( '.gg-booking-manage' );
	if ( ! root ) {
		return;
	}

	var rest    = root.getAttribute( 'data-rest' ) || '';
	var booking = root.getAttribute( 'data-booking' );
	var service = root.getAttribute( 'data-service' );
	var length  = root.getAttribute( 'data-duration' ) || '';
	var token   = root.getAttribute( 'data-token' ) || '';
	// Staff mode (the admin "Move" action): writes go as the signed-in staff
	// member, so the server lets them move inside the cancellation window.
	var staffNonce = root.getAttribute( 'data-nonce' ) || '';
	// The site's language (BCP-47), so the new date reads like the rest of
	// the page rather than in the browser's language. '' = browser default.
	var locale  = root.getAttribute( 'data-locale' ) || undefined;
	var notice  = root.querySelector( '[data-gg-manage-notice]' );

	function say( text, ok ) {
		if ( ! notice ) {
			return;
		}
		notice.textContent = text;
		notice.className = 'gg-booking-manage__notice ' + ( ok ? 'gg-booking-manage__notice--ok' : 'gg-booking-manage__notice--error' );
		notice.hidden = false;
	}

	function post( path, body ) {
		body.token = token;
		var headers = { 'Content-Type': 'application/json' };
		if ( staffNonce ) {
			headers[ 'X-WP-Nonce' ] = staffNonce;
		}
		return fetch( rest + path, {
			method: 'POST',
			credentials: staffNonce ? 'same-origin' : 'omit',
			headers: headers,
			body: JSON.stringify( body )
		} ).then( function ( res ) {
			return res.json().then( function ( data ) {
				return { ok: res.ok, data: data || {} };
			} );
		} );
	}

	// ── Reschedule ───────────────────────────────────────────────────────
	var move = root.querySelector( '[data-gg-manage-move]' );
	if ( move ) {
		var dateInput = move.querySelector( '[data-gg-manage-date]' );
		var slotsBox  = move.querySelector( '[data-gg-manage-slots]' );
		var confirm   = move.querySelector( '[data-gg-manage-confirm-move]' );
		var chosen    = null;

		var showSlots = function () {
			chosen = null;
			confirm.disabled = true;
			confirm.textContent = confirm.getAttribute( 'data-label' ).replace( '%s', '…' );
			slotsBox.innerHTML = '';
			var wait = document.createElement( 'p' );
			wait.textContent = slotsBox.getAttribute( 'data-loading' );
			slotsBox.appendChild( wait );

			fetch( rest + 'services/' + encodeURIComponent( service ) + '/slots?date=' + encodeURIComponent( dateInput.value ) + ( length ? '&duration=' + encodeURIComponent( length ) : '' ), { credentials: 'omit' } )
				.then( function ( res ) { return res.json(); } )
				.then( function ( data ) {
					slotsBox.innerHTML = '';
					var slots = ( data && data.slots ) || [];
					if ( ! slots.length ) {
						var none = document.createElement( 'p' );
						none.textContent = slotsBox.getAttribute( 'data-empty' );
						slotsBox.appendChild( none );
						return;
					}
					slots.forEach( function ( slot ) {
						var btn = document.createElement( 'button' );
						btn.type = 'button';
						btn.className = 'gg-booking-manage__slot';
						btn.setAttribute( 'aria-pressed', 'false' );
						btn.textContent = slot.start_label;
						btn.addEventListener( 'click', function () {
							slotsBox.querySelectorAll( '[aria-pressed="true"]' ).forEach( function ( b ) {
								b.setAttribute( 'aria-pressed', 'false' );
							} );
							btn.setAttribute( 'aria-pressed', 'true' );
							chosen = slot;
							confirm.disabled = false;
							confirm.textContent = confirm.getAttribute( 'data-label' ).replace( '%s', slot.start_label );
						} );
						slotsBox.appendChild( btn );
					} );
				} )
				.catch( function () {
					slotsBox.innerHTML = '';
				} );
		};

		dateInput.addEventListener( 'change', showSlots );

		confirm.addEventListener( 'click', function () {
			if ( ! chosen ) {
				return;
			}
			confirm.disabled = true;
			post( 'appointments/' + booking + '/reschedule', { slot_start_utc: chosen.start_utc } ).then( function ( r ) {
				if ( r.ok ) {
					say( r.data.message || '', true );
					var when = root.querySelector( '[data-gg-manage-when]' );
					if ( when ) {
						var day = new Date( dateInput.value + 'T12:00:00' );
						when.textContent = day.toLocaleDateString( locale, { weekday: 'long', month: 'long', day: 'numeric' } ) + ' · ' + chosen.start_label;
					}
					showSlots();
					return;
				}
				say( r.data.message || '', false );
				showSlots();
			} );
		} );

		showSlots();
	}

	// ── Cancel ───────────────────────────────────────────────────────────
	var cancel = root.querySelector( '[data-gg-manage-cancel]' );
	if ( cancel ) {
		var start = cancel.querySelector( '[data-gg-manage-cancel-start]' );
		var ask   = cancel.querySelector( '[data-gg-manage-cancel-confirm]' );

		start.addEventListener( 'click', function () {
			start.hidden = true;
			ask.hidden = false;
		} );
		cancel.querySelector( '[data-gg-manage-cancel-no]' ).addEventListener( 'click', function () {
			ask.hidden = true;
			start.hidden = false;
		} );
		cancel.querySelector( '[data-gg-manage-cancel-yes]' ).addEventListener( 'click', function ( e ) {
			e.target.disabled = true;
			var body = { reason: 'Cancelled from the Manage booking page.' };
			// Client's-choice refund terms (rule 184).
			var picked = cancel.querySelector( '[data-gg-manage-refund-choice] input:checked' );
			if ( picked ) {
				body.refund_to = picked.value;
			}
			post( 'bookings/' + booking + '/cancel', body ).then( function ( r ) {
				if ( r.ok ) {
					say( r.data.message || '', true );
					cancel.hidden = true;
					if ( move ) {
						move.hidden = true;
					}
					return;
				}
				e.target.disabled = false;
				say( r.data.message || '', false );
			} );
		} );
	}
} )();
