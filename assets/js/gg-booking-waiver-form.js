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

	// -------------------------------------------------------------------
	// Waiver FIRST (1.205.0, #313, rule 175): details → waiver → payment.
	// -------------------------------------------------------------------

	/**
	 * GET waivers/owed — which waivers this checkout should show before
	 * payment. Resolves with the body, or null on any failure (the caller
	 * then reveals payment and the server gate's 403 is the fallback).
	 *
	 * @param {Object} params {context, id, book_for_client_id?}
	 */
	function preflight( restUrl, nonce, params ) {
		var q = [ 'context=' + encodeURIComponent( params.context ), 'id=' + encodeURIComponent( params.id ) ];
		if ( params.book_for_client_id && parseInt( params.book_for_client_id, 10 ) > 0 ) {
			q.push( 'book_for_client_id=' + parseInt( params.book_for_client_id, 10 ) );
		}
		return fetch( String( restUrl || '' ) + 'waivers/owed?' + q.join( '&' ), {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': nonce || '' }
		} )
			.then( function ( r ) {
				return r.json().then( function ( b ) {
					return r.ok ? b : null;
				}, function () {
					return null;
				} );
			} )
			.catch( function () {
				return null;
			} );
	}

	/**
	 * Step through waivers BEFORE payment, collecting instead of posting:
	 * an agree-and-sign waiver becomes `{waiver_id, version}` (recorded
	 * server-side on the booking POST — no account exists yet for a guest),
	 * a form waiver becomes a Forms entry (the inline form step above, with
	 * the 24h guest reuse). done({entries, agreements}) when all are through.
	 *
	 * @param {Object} ctx {restUrl, nonce, i18n, email, isLoggedIn,
	 *                     bookForClientId, memberLabel, onBack}
	 */
	function collect( flowEl, waivers, ctx, done ) {
		var i18n       = ctx.i18n || {};
		var queue      = ( waivers || [] ).filter( function ( w ) { return w && w.id; } );
		var entries    = [];
		var agreements = [];
		var active     = null;

		function back() {
			if ( active ) {
				active.destroy();
				active = null;
			}
			if ( typeof ctx.onBack === 'function' ) {
				ctx.onBack();
			}
		}

		function next() {
			if ( ! queue.length ) {
				done( { entries: entries, agreements: agreements } );
				return;
			}
			var w = queue.shift();

			if ( w.form_backed ) {
				var decision = plan( w, entries, { email: ctx.email || '', isLoggedIn: !! ctx.isLoggedIn } );
				if ( 'reused' === decision.action ) {
					next();
					return;
				}
				active = render( flowEl, {
					waiver:          w,
					restUrl:         ctx.restUrl,
					nonce:           ctx.nonce,
					bookForClientId: ctx.bookForClientId || 0,
					memberLabel:     ctx.memberLabel || '',
					email:           ctx.isLoggedIn ? '' : ( ctx.email || '' ),
					i18n:            i18n,
					onBack:          back,
					onSubmitted:     function ( entryUuid ) {
						active = null;
						entries.push( { waiver_id: Number( w.id ), entry_uuid: entryUuid, source: 'fresh' } );
						if ( ! ctx.isLoggedIn && ctx.email ) {
							remember( w.id, w.form_uuid || '', entryUuid, ctx.email );
						}
						next();
					}
				} );
				return;
			}

			// Agree-and-sign: same markup classes as the 403 flow, but the
			// agreement is COLLECTED — it travels on the booking POST.
			flowEl.innerHTML = '';
			var titleEl = document.createElement( 'h3' );
			titleEl.className   = 'gg-booking-waiver-title';
			titleEl.tabIndex    = -1;
			titleEl.textContent = ( w.title || '' ) + ( ctx.memberLabel ? ' — ' + ctx.memberLabel : '' );

			var contentEl = document.createElement( 'div' );
			contentEl.className = 'gg-booking-waiver-content';
			contentEl.innerHTML = w.content || '';

			var label = document.createElement( 'label' );
			label.className = 'gg-booking-waiver-agree-label';
			var cb = document.createElement( 'input' );
			cb.type      = 'checkbox';
			cb.className = 'gg-booking-waiver-agree-checkbox';
			label.appendChild( cb );
			label.appendChild( document.createTextNode( ' ' + ( i18n.waiverAgree || 'I have read and agree to this waiver.' ) ) );

			var agreeBtn = document.createElement( 'button' );
			agreeBtn.type        = 'button';
			agreeBtn.className   = 'gg-booking-btn gg-booking-btn--primary gg-booking-waiver-sign-btn';
			agreeBtn.textContent = i18n.waiverAgreeContinue || 'Agree & continue';
			agreeBtn.disabled    = true;
			cb.addEventListener( 'change', function () {
				agreeBtn.disabled = ! cb.checked;
			} );
			agreeBtn.addEventListener( 'click', function () {
				if ( ! cb.checked ) {
					return;
				}
				agreements.push( { waiver_id: Number( w.id ), version: String( w.version || '' ) } );
				next();
			} );

			var backBtn = document.createElement( 'button' );
			backBtn.type        = 'button';
			backBtn.className   = 'gg-booking-btn gg-booking-btn--secondary gg-booking-waiver-form-back';
			backBtn.textContent = i18n.waiverFormBack || 'Back';
			backBtn.addEventListener( 'click', back );

			flowEl.appendChild( titleEl );
			flowEl.appendChild( contentEl );
			flowEl.appendChild( label );
			flowEl.appendChild( agreeBtn );
			flowEl.appendChild( backBtn );
			if ( typeof flowEl.scrollIntoView === 'function' ) {
				flowEl.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
			titleEl.focus();
		}

		next();
		return {
			destroy: function () {
				if ( active ) {
					active.destroy();
				}
			}
		};
	}

	/**
	 * Put the waiver between the customer's details and payment on one
	 * checkout surface. Payment controls are hidden (data-gg-payment +
	 * .gg-booking-waiver-first--pending) behind a "Continue" button while a
	 * waiver is owed; Continue validates the details, runs the waiver step in
	 * a container beside the form, then reveals payment. Nothing is owed (or
	 * the preflight fails) ⇒ no extra step at all, and the server gate's 403
	 * stays the fallback.
	 *
	 * @param {Object} opts {
	 *   root           — element that gets the pending class,
	 *   form           — details element hidden during the step,
	 *   payment()      — array of payment elements to hold back,
	 *   anchor         — the Continue button goes before this element,
	 *   params()       — {context, id, book_for_client_id},
	 *   email()        — the guest's typed email ('' when signed in),
	 *   isLoggedIn, skip() → true when no waiver applies (gift, multi-member),
	 *   validate()     — details valid? (shows its own errors),
	 *   memberLabel()  — optional, restUrl, nonce, i18n
	 * }
	 */
	function gate( opts ) {
		var i18n    = opts.i18n || {};
		var owed    = [];
		var blocked = '';
		var done    = null;
		var known   = false;
		var seq     = 0;
		var flowEl  = null;
		var step    = null;

		( opts.payment() || [] ).forEach( function ( el ) {
			if ( el ) {
				el.setAttribute( 'data-gg-payment', '' );
			}
		} );

		var bar = document.createElement( 'div' );
		bar.className = 'gg-booking-waiver-first';
		bar.hidden    = true;
		var note = document.createElement( 'p' );
		note.className   = 'gg-booking-waiver-first__note';
		// data-gg-pay="none" (1.258.0): a free class with nothing payable —
		// promising "Payment comes after" there sends people looking for a
		// card form that never appears. "maybe" / "required" / absent keep
		// the payment wording.
		var payHost = opts.root && opts.root.closest ? opts.root.closest( '[data-gg-pay]' ) : null;
		var nothingToPay = !! payHost && 'none' === payHost.getAttribute( 'data-gg-pay' );
		note.textContent = nothingToPay
			? ( i18n.waiverFirstNoteFree || 'Next: read and sign the waiver, then confirm your booking.' )
			: ( i18n.waiverFirstNote || 'Next: read and sign the waiver. Payment comes after.' );
		var msg = document.createElement( 'p' );
		msg.className = 'gg-booking-waiver-first__blocked';
		msg.setAttribute( 'role', 'alert' );
		msg.hidden = true;
		var btn = document.createElement( 'button' );
		btn.type        = 'button';
		btn.className   = 'gg-booking-btn gg-booking-btn--primary gg-booking-waiver-first__continue';
		btn.textContent = i18n.waiverFirstContinue || 'Continue to waiver';
		bar.appendChild( note );
		bar.appendChild( msg );
		bar.appendChild( btn );
		if ( opts.anchor && opts.anchor.parentNode ) {
			opts.anchor.parentNode.insertBefore( bar, opts.anchor );
		} else {
			opts.root.appendChild( bar );
		}

		function key() {
			var p = opts.params() || {};
			return normEmail( opts.isLoggedIn ? '' : opts.email() ) + '|' + ( parseInt( p.book_for_client_id, 10 ) || 0 );
		}

		function setPending( pending ) {
			opts.root.classList.toggle( 'gg-booking-waiver-first--pending', !! pending );
			bar.hidden = ! pending;
		}

		function sync() {
			if ( opts.skip && opts.skip() ) {
				setPending( false );
				return;
			}
			if ( blocked ) {
				msg.hidden      = false;
				msg.textContent = blocked;
				note.hidden     = true;
				btn.hidden      = true;
				setPending( true );
				return;
			}
			msg.hidden  = true;
			note.hidden = false;
			btn.hidden  = false;
			setPending( owed.length > 0 && ! ( done && done.key === key() ) );
		}

		function refresh() {
			var mine = ++seq;
			known    = false;
			return preflight( opts.restUrl, opts.nonce, opts.params() ).then( function ( body ) {
				if ( mine !== seq ) {
					return;
				}
				known   = true;
				owed    = body && Array.isArray( body.waivers ) ? body.waivers : [];
				blocked = body && body.blocked ? String( body.message || '' ) : '';
				sync();
			} );
		}

		function start() {
			if ( ! owed.length || ( opts.validate && ! opts.validate() ) ) {
				return;
			}
			var formEl = opts.form;
			flowEl = document.createElement( 'div' );
			flowEl.className = 'gg-booking-waiver-first-flow';
			// Beside the form, never inside it: a Forms form cannot nest in a
			// <form> (#308 gotcha).
			formEl.parentNode.insertBefore( flowEl, formEl.nextSibling );
			formEl.style.display = 'none';

			function restore() {
				if ( flowEl && flowEl.parentNode ) {
					flowEl.parentNode.removeChild( flowEl );
				}
				flowEl = null;
				step   = null;
				formEl.style.display = '';
			}

			var p = opts.params() || {};
			step = collect( flowEl, owed, {
				restUrl:         opts.restUrl,
				nonce:           opts.nonce,
				i18n:            i18n,
				email:           opts.isLoggedIn ? '' : opts.email(),
				isLoggedIn:      !! opts.isLoggedIn,
				bookForClientId: p.book_for_client_id || 0,
				memberLabel:     opts.memberLabel ? opts.memberLabel() : '',
				onBack:          restore
			}, function ( result ) {
				done = { key: key(), entries: result.entries, agreements: result.agreements };
				restore();
				sync();
				// Payment is next: bring it into view.
				var firstPay = opts.root.querySelector( '[data-gg-payment]' );
				if ( firstPay && typeof firstPay.scrollIntoView === 'function' ) {
					firstPay.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				}
			} );
		}

		btn.addEventListener( 'click', start );

		var api = {
			refresh: refresh,
			start:   start,
			/** Owed and not yet done — the submit handler starts the step instead. */
			pending: function () {
				return ! ( opts.skip && opts.skip() ) && ( !! blocked || ( owed.length > 0 && ! ( done && done.key === key() ) ) );
			},
			blockedMessage: function () {
				return blocked;
			},
			/** Identity (email / member) changed: what was signed no longer applies. */
			identityChanged: function () {
				if ( done && done.key !== key() ) {
					done = null;
				}
				sync();
			},
			/** Copy the collected waivers onto the FIRST booking POST. */
			apply: function ( payload ) {
				if ( done && done.key === key() ) {
					if ( done.entries.length ) {
						payload.waiver_entries = done.entries.slice();
					}
					if ( done.agreements.length ) {
						payload.waiver_agreements = done.agreements.slice();
					}
				}
				return payload;
			},
			known: function () {
				return known;
			},
			destroy: function () {
				if ( step ) {
					step.destroy();
				}
			}
		};

		sync();
		refresh();
		return api;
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
		refusalsFrom: refusalsFrom,
		preflight: preflight,
		collect: collect,
		gate: gate
	};
}() );
