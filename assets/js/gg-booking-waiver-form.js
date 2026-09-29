/**
 * Gather Grove Booking — inline form-waiver step (#308).
 *
 * A waiver that delegates to a Gather Grove Forms form is completed INSIDE
 * checkout, as one more step of the waiver flow: fetch the form
 * (GET gather-grove/v1/waivers/{id}/form), render it in place, wait for Forms'
 * `gg-forms:submitted` event from THAT form inside THAT container, then hand
 * the entry uuid back so the booking replays with `waiver_entries`. The server
 * redeems the entry (WaiverService::redeem_form_entries()) before its gate.
 *
 * Shared by the class booking flow (gather-grove-booking.js), the appointment
 * widget (gg-booking-appointment-booking.js) and the portal's "Review & Sign"
 * modal (gather-grove-booking-core.js). No config global of its own: callers
 * pass restUrl / nonce / i18n, so each IIFE keeps its own config (rule 81).
 *
 * Guests: after a submit the entry is remembered in localStorage for 24h
 * ({waiverId, formUuid, entryUuid, email, ts}), so a later checkout for the
 * same waiver with the same typed email sends it instead of asking again. The
 * server re-verifies everything; a refused stored entry is forgotten and the
 * form shown fresh. A FRESH entry the server still refuses stops the loop
 * with a message and a Back button — it is never shown again automatically.
 */
( function () {
	'use strict';

	var STORAGE_KEY = 'ggBookingWaiverEntries';
	var MAX_AGE_MS  = 24 * 60 * 60 * 1000;

	function normEmail( email ) {
		return String( email || '' ).trim().toLowerCase();
	}

	function readStore() {
		try {
			var raw = window.localStorage.getItem( STORAGE_KEY );
			var list = raw ? JSON.parse( raw ) : [];
			return Array.isArray( list ) ? list : [];
		} catch ( e ) {
			return [];
		}
	}

	function writeStore( list ) {
		try {
			window.localStorage.setItem( STORAGE_KEY, JSON.stringify( list ) );
		} catch ( e ) {
			// Private mode / storage full: reuse is a convenience only.
		}
	}

	/** Drops expired rows (and garbage) and persists the result. */
	function freshRows() {
		var now  = Date.now();
		var list = readStore().filter( function ( row ) {
			return row && row.entryUuid && row.waiverId && ( now - Number( row.ts || 0 ) ) < MAX_AGE_MS;
		} );
		writeStore( list );
		return list;
	}

	function remember( waiverId, formUuid, entryUuid, email ) {
		email = normEmail( email );
		if ( ! email || ! entryUuid || ! waiverId ) {
			return;
		}
		var list = freshRows().filter( function ( row ) {
			return ! ( Number( row.waiverId ) === Number( waiverId ) && row.email === email );
		} );
		list.push( {
			waiverId: Number( waiverId ),
			formUuid: String( formUuid || '' ),
			entryUuid: String( entryUuid ),
			email: email,
			ts: Date.now()
		} );
		writeStore( list );
	}

	function recall( waiverId, email, formUuid ) {
		email = normEmail( email );
		if ( ! email ) {
			return '';
		}
		var rows = freshRows();
		for ( var i = rows.length - 1; i >= 0; i-- ) {
			var row = rows[ i ];
			if ( Number( row.waiverId ) === Number( waiverId ) && row.email === email
				&& ( ! formUuid || ! row.formUuid || row.formUuid === formUuid ) ) {
				return String( row.entryUuid );
			}
		}
		return '';
	}

	function forget( waiverId, email ) {
		email = normEmail( email );
		writeStore( freshRows().filter( function ( row ) {
			return ! ( Number( row.waiverId ) === Number( waiverId ) && ( ! email || row.email === email ) );
		} ) );
	}

	function findEntry( entries, waiverId ) {
		for ( var i = 0; i < entries.length; i++ ) {
			if ( Number( entries[ i ].waiver_id ) === Number( waiverId ) ) {
				return i;
			}
		}
		return -1;
	}

	/**
	 * Decide what to do for a form waiver the server is (still) asking for.
	 *
	 * @param {Object} waiver  {id, form_uuid, …} from the 403.
	 * @param {Array}  entries Caller-owned list the replay sends as waiver_entries.
	 * @param {Object} ctx     {email, isLoggedIn}
	 * @return {Object} {action: 'form'|'reused'|'refused'}
	 */
	function plan( waiver, entries, ctx ) {
		ctx = ctx || {};
		var at = findEntry( entries, waiver.id );

		if ( at >= 0 ) {
			// We already sent an entry for this waiver and the server still
			// asks for it: it was refused. Loop guard.
			var prior = entries.splice( at, 1 )[ 0 ];
			if ( prior && prior.source === 'stored' ) {
				// A remembered entry went stale (redeemed, expired, other
				// email): forget it and ask for the form once, fresh.
				forget( waiver.id, ctx.email );
				return { action: 'form' };
			}
			return { action: 'refused' };
		}

		if ( ! ctx.isLoggedIn && ctx.email ) {
			var stored = recall( waiver.id, ctx.email, waiver.form_uuid );
			if ( stored ) {
				entries.push( { waiver_id: Number( waiver.id ), entry_uuid: stored, source: 'stored' } );
				return { action: 'reused' };
			}
		}

		return { action: 'form' };
	}

	/** The words for a refused entry (server reason code → sentence). */
	function refusalMessage( code, i18n ) {
		i18n = i18n || {};
		if ( code === 'email_mismatch' ) {
			return i18n.waiverFormEmailMismatch
				|| 'The email on the form has to match the email you are booking with. Go back, check both, and try again.';
		}
		if ( code === 'not_found' ) {
			// Forms had no completed entry to show for it — most often a
			// submit it held back as spam (sent within seconds of the form
			// appearing). Filling it in again, at a human pace, fixes it.
			return i18n.waiverFormNotFound
				|| 'We couldn\u2019t find your form submission. Please go back and complete the form again.';
		}
		if ( code === 'expired' ) {
			return i18n.waiverFormExpired || 'That form was filled in too long ago. Please go back and book again to fill it in fresh.';
		}
		return i18n.waiverFormRefused
			|| 'We couldn’t accept that form for this booking. Please go back and try again, or contact the studio.';
	}

	function focusInto( host, fallback ) {
		var sel = 'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), [tabindex]:not([tabindex="-1"])';
		var el  = host.querySelector( sel );
		var target = el || fallback;
		if ( target && typeof target.focus === 'function' ) {
			try {
				target.focus( { preventScroll: true } );
			} catch ( e ) {
				target.focus();
			}
		}
	}

	/**
	 * Render a form waiver's form into `flowEl` and wait for its submission.
	 *
	 * @param {HTMLElement} flowEl
	 * @param {Object} opts {
	 *   waiver: {id, title, form_uuid},
	 *   restUrl, nonce, bookForClientId, memberLabel, i18n,
	 *   onSubmitted( entryUuid ), onBack()
	 * }
	 * @return {Object} {destroy()}
	 */
	function render( flowEl, opts ) {
		var i18n   = opts.i18n || {};
		var waiver = opts.waiver || {};
		var done   = false;
		var formUuid = String( waiver.form_uuid || '' );

		flowEl.innerHTML = '';
		flowEl.classList.add( 'gg-booking-waiver-flow--form' );

		var titleEl = document.createElement( 'h3' );
		titleEl.className   = 'gg-booking-waiver-title';
		titleEl.tabIndex    = -1;
		titleEl.textContent = ( waiver.title || '' ) + ( opts.memberLabel ? ' — ' + opts.memberLabel : '' );

		var introEl = document.createElement( 'p' );
		introEl.className   = 'gg-booking-waiver-form-intro';
		introEl.textContent = i18n.waiverFormInline || 'Please complete this form. Your booking carries on as soon as you submit it.';

		var host = document.createElement( 'div' );
		host.className = 'gg-booking-waiver-form-host';
		host.setAttribute( 'aria-busy', 'true' );
		host.textContent = i18n.waiverFormLoading || 'Loading the form…';

		var feedback = document.createElement( 'div' );
		feedback.className = 'gg-booking-field-feedback gg-booking-waiver-form-feedback';
		feedback.setAttribute( 'role', 'alert' );

		var backBtn = document.createElement( 'button' );
		backBtn.type        = 'button';
		backBtn.className   = 'gg-booking-btn gg-booking-btn--secondary gg-booking-waiver-form-back';
		backBtn.textContent = i18n.waiverFormBack || 'Back';

		flowEl.appendChild( titleEl );
		flowEl.appendChild( introEl );
		flowEl.appendChild( host );
		flowEl.appendChild( feedback );
		flowEl.appendChild( backBtn );

		function onSubmitted( evt ) {
			var d = ( evt && evt.detail ) || {};
			if ( done || ! d.entryUuid || String( d.formUuid || '' ) !== formUuid ) {
				return;
			}
			// Only THIS form, inside THIS container — another form on the page
			// (an intake step, a newsletter box) must never advance checkout.
			if ( ! d.wrapper || ! host.contains( d.wrapper ) ) {
				return;
			}
			destroy();
			opts.onSubmitted( String( d.entryUuid ) );
		}

		function destroy() {
			done = true;
			document.removeEventListener( 'gg-forms:submitted', onSubmitted );
			window.removeEventListener( 'gg-forms:submitted', onSubmitted );
		}

		backBtn.addEventListener( 'click', function () {
			destroy();
			if ( typeof opts.onBack === 'function' ) {
				opts.onBack();
			}
		} );

		document.addEventListener( 'gg-forms:submitted', onSubmitted );
		window.addEventListener( 'gg-forms:submitted', onSubmitted );

		// Fetched when the step OPENS, with the email of the booking attempt
		// that raised it — so a changed email (Back, edit, book again) always
		// gets a fresh render bound to the new address. A guest's email rides
		// the entry as its signer email (a waiver form may ask for none), and
		// pre-fills the form's own email question if it has one.
		var query = [];
		if ( opts.bookForClientId && parseInt( opts.bookForClientId, 10 ) > 0 ) {
			query.push( 'book_for_client_id=' + parseInt( opts.bookForClientId, 10 ) );
		}
		if ( opts.email ) {
			query.push( 'email=' + encodeURIComponent( normEmail( opts.email ) ) );
		}
		var url = String( opts.restUrl || '' ) + 'waivers/' + encodeURIComponent( waiver.id ) + '/form'
			+ ( query.length ? '?' + query.join( '&' ) : '' );

		if ( typeof flowEl.scrollIntoView === 'function' ) {
			flowEl.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		fetch( url, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': opts.nonce || '' }
		} )
			.then( function ( r ) {
				return r.json().then( function ( b ) {
					return { ok: r.ok, body: b };
				}, function () {
					return { ok: r.ok, body: null };
				} );
			} )
			.then( function ( res ) {
				if ( done ) {
					return;
				}
				host.removeAttribute( 'aria-busy' );
				if ( ! res.ok || ! res.body || ! res.body.html ) {
					host.textContent = '';
					feedback.textContent = ( res.body && res.body.message )
						|| i18n.waiverFormUnavailable
						|| 'This class needs a waiver we can’t show right now. Please contact the studio.';
					backBtn.focus();
					return;
				}
				if ( res.body.form_uuid ) {
					formUuid = String( res.body.form_uuid );
				}
				// Server-rendered Forms markup (the form's own shortcode). Forms'
				// bundle, enqueued at page render, mounts it when it lands.
				host.innerHTML = res.body.html;
				// Focus moves into the form once Forms has mounted it; a second
				// try covers a slower (conversational) mount.
				setTimeout( function () {
					if ( ! done ) {
						focusInto( host, titleEl );
					}
				}, 80 );
				setTimeout( function () {
					if ( ! done && ! host.contains( document.activeElement ) ) {
						focusInto( host, titleEl );
					}
				}, 600 );
			} )
			.catch( function () {
				if ( done ) {
					return;
				}
				host.removeAttribute( 'aria-busy' );
				host.textContent = '';
				feedback.textContent = i18n.genericError || 'Connection error. Please try again.';
			} );

		return { destroy: destroy };
	}

	/** Reads `entry_refusals` off a gg_waiver_required body (both nestings). */
	function refusalsFrom( body ) {
		var d = ( body && body.data ) || {};
		return ( d.data && d.data.entry_refusals ) || d.entry_refusals || {};
	}

	window.GGWaiverFormStep = {
		STORAGE_KEY: STORAGE_KEY,
		MAX_AGE_MS: MAX_AGE_MS,
		remember: remember,
		recall: recall,
		forget: forget,
		plan: plan,
		render: render,
		refusalMessage: refusalMessage,
		refusalsFrom: refusalsFrom
	};
}() );
