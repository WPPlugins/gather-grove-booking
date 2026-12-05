/**
 * Gather Grove Booking — optional permissions at checkout (rule 247).
 *
 * window.GGOptionalConsents.render( mount, opts ) fills a
 * `[data-gg-opt-consents]` mount (printed by OptionalConsentFields::render())
 * with one block per person: each permission they have not answered, with
 * Authorize / Do not authorize / Decide later (the default). Nothing here is
 * required and nothing here can stop a checkout: a failed fetch just hides
 * the section.
 *
 *   opts.restUrl  — 'gather-grove/booking/v1/' base (with trailing slash)
 *   opts.nonce    — X-WP-Nonce value ('' for a guest is fine)
 *   opts.targets  — [{ clientId: 12, name: 'Mia' }]; clientId 0 = the
 *                   signed-in person themselves, or a guest
 *
 * answersFor( mount, clientId ) → [{ consent_id, version, answer }] for the
 * request that books / buys for that person. Skipped permissions send
 * nothing.
 *
 * Shared by the class booking form and the Package Shop's membership
 * modal (gather-grove-booking.js). Config-free, like gg-booking-waiver-form.js.
 */
( function () {
	'use strict';

	var seq = 0;

	function el( tag, cls, text ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function fetchAsk( restUrl, nonce, clientId ) {
		var url = restUrl + 'opt-consents/ask' + ( clientId > 0 ? '?client_id=' + encodeURIComponent( clientId ) : '' );
		var headers = {};
		if ( nonce ) {
			headers[ 'X-WP-Nonce' ] = nonce;
		}
		return fetch( url, { credentials: 'same-origin', headers: headers } )
			.then( function ( res ) {
				return res.ok ? res.json() : { consents: [] };
			} )
			.then( function ( data ) {
				return data && Array.isArray( data.consents ) ? data.consents : [];
			} )
			.catch( function () {
				return [];
			} );
	}

	function choice( name, value, label, checked ) {
		var wrap  = el( 'label', 'gg-booking-opt-consent__choice' );
		var input = document.createElement( 'input' );
		input.type    = 'radio';
		input.name    = name;
		input.value   = value;
		input.checked = !! checked;
		wrap.appendChild( input );
		wrap.appendChild( el( 'span', '', label ) );
		return wrap;
	}

	function personBlock( mount, target, consents, showName ) {
		var block = el( 'div', 'gg-booking-opt-consents__person' );
		block.setAttribute( 'data-client-id', String( target.clientId || 0 ) );

		if ( showName && target.name ) {
			block.appendChild( el( 'p', 'gg-booking-opt-consents__for', String( mount.dataset.for || '%s' ).replace( '%s', target.name ) ) );
		}

		consents.forEach( function ( consent ) {
			var set = el( 'fieldset', 'gg-booking-opt-consent' );
			set.setAttribute( 'data-consent-id', String( consent.id ) );
			set.setAttribute( 'data-version', String( consent.version || '' ) );
			set.appendChild( el( 'legend', 'gg-booking-opt-consent__title', consent.title ) );

			if ( consent.content ) {
				var body = el( 'div', 'gg-booking-opt-consent__text' );
				// Server-rendered through wp_kses_post().
				body.innerHTML = consent.content;
				set.appendChild( body );
			}

			var name    = 'gg_opt_consent_' + ( ++seq );
			var choices = el( 'div', 'gg-booking-opt-consent__choices' );
			choices.appendChild( choice( name, 'authorized', mount.dataset.authorize || 'Authorize', false ) );
			choices.appendChild( choice( name, 'declined', mount.dataset.decline || 'Do not authorize', false ) );
			choices.appendChild( choice( name, '', mount.dataset.later || 'Decide later', true ) );
			set.appendChild( choices );
			block.appendChild( set );
		} );

		return block;
	}

	/**
	 * (Re)builds the section for these people. Safe to call on every
	 * "Who is this for?" change: answers already picked for a person who is
	 * still listed are kept.
	 */
	function render( mount, opts ) {
		if ( ! mount || ! opts || ! opts.restUrl ) {
			return Promise.resolve();
		}
		var targets = Array.isArray( opts.targets ) && opts.targets.length ? opts.targets : [ { clientId: 0, name: '' } ];
		var kept    = {};
		targets.forEach( function ( t ) {
			kept[ t.clientId || 0 ] = answersFor( mount, t.clientId || 0 );
		} );

		var token = String( ++seq );
		mount.dataset.ggRenderToken = token;

		return Promise.all(
			targets.map( function ( t ) {
				return fetchAsk( opts.restUrl, opts.nonce || '', t.clientId || 0 );
			} )
		).then( function ( lists ) {
			// A newer render (the picker changed again) wins.
			if ( mount.dataset.ggRenderToken !== token ) {
				return;
			}
			mount.innerHTML = '';
			var any = false;
			var showName = targets.length > 1 || targets.some( function ( t ) { return ( t.clientId || 0 ) > 0 && !! t.name; } );

			targets.forEach( function ( t, i ) {
				if ( ! lists[ i ].length ) {
					return;
				}
				any = true;
				mount.appendChild( personBlock( mount, t, lists[ i ], showName ) );
			} );

			if ( ! any ) {
				mount.hidden = true;
				return;
			}

			var head = el( 'h4', 'gg-booking-opt-consents__heading', mount.dataset.heading || '' );
			var intro = el( 'p', 'gg-booking-modal-hint gg-booking-opt-consents__intro', mount.dataset.intro || '' );
			mount.insertBefore( intro, mount.firstChild );
			mount.insertBefore( head, mount.firstChild );
			mount.hidden = false;

			// Put back what was already chosen.
			Object.keys( kept ).forEach( function ( cid ) {
				kept[ cid ].forEach( function ( a ) {
					var input = mount.querySelector(
						'.gg-booking-opt-consents__person[data-client-id="' + cid + '"] fieldset[data-consent-id="' + a.consent_id + '"] input[value="' + a.answer + '"]'
					);
					if ( input ) {
						input.checked = true;
					}
				} );
			} );
		} );
	}

	function answersFor( mount, clientId ) {
		if ( ! mount ) {
			return [];
		}
		var block = mount.querySelector( '.gg-booking-opt-consents__person[data-client-id="' + String( clientId || 0 ) + '"]' );
		if ( ! block ) {
			return [];
		}
		var out = [];
		block.querySelectorAll( 'fieldset[data-consent-id]' ).forEach( function ( set ) {
			var picked = set.querySelector( 'input[type="radio"]:checked' );
			if ( ! picked || ! picked.value ) {
				return;
			}
			out.push( {
				consent_id: parseInt( set.getAttribute( 'data-consent-id' ), 10 ),
				version: set.getAttribute( 'data-version' ) || '',
				answer: picked.value
			} );
		} );
		return out;
	}

	function clear( mount ) {
		if ( mount ) {
			mount.dataset.ggRenderToken = String( ++seq );
			mount.innerHTML = '';
			mount.hidden = true;
		}
	}

	/* ── My Account → Permissions (rule 247 follow-up) ─────────────────── */

	function accountPerson( root, person ) {
		var d     = root.dataset;
		var block = el( 'section', 'gg-booking-opt-consents-account__person' );
		block.setAttribute( 'data-client-id', String( person.client_id ) );
		block.appendChild( el( 'h4', 'gg-booking-opt-consents-account__name', person.name ) );

		( person.consents || [] ).forEach( function ( c ) {
			var item = el( 'div', 'gg-booking-opt-consent gg-booking-opt-consent--' + c.status );
			item.appendChild( el( 'p', 'gg-booking-opt-consent__title', c.title ) );
			if ( c.content ) {
				var body = el( 'div', 'gg-booking-opt-consent__text' );
				// Server-rendered through wp_kses_post().
				body.innerHTML = c.content;
				item.appendChild( body );
			}
			var status = c.status_label;
			if ( c.answered_at ) {
				status = String( d.answered || '%1$s on %2$s by %3$s' )
					.replace( '%1$s', c.status_label )
					.replace( '%2$s', c.answered_at )
					.replace( '%3$s', c.answered_by || '' );
			}
			item.appendChild( el( 'p', 'gg-booking-opt-consent__status', status ) );

			var actions = el( 'div', 'gg-booking-opt-consent__choices' );
			var buttons = [];
			if ( 'authorized' !== c.status ) {
				buttons.push( [ 'authorized', d.authorize || 'Authorize' ] );
			}
			if ( 'authorized' === c.status ) {
				buttons.push( [ 'withdrawn', d.withdraw || 'Withdraw permission' ] );
			} else if ( 'declined' !== c.status && 'withdrawn' !== c.status ) {
				buttons.push( [ 'declined', d.decline || 'Do not authorize' ] );
			}
			buttons.forEach( function ( b ) {
				var btn = el( 'button', 'gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm', b[1] );
				btn.type = 'button';
				btn.setAttribute( 'data-answer', b[0] );
				btn.setAttribute( 'data-consent-id', String( c.id ) );
				btn.setAttribute( 'data-version', String( c.version || '' ) );
				actions.appendChild( btn );
			} );
			item.appendChild( actions );
			block.appendChild( item );
		} );

		if ( person.history && person.history.length ) {
			var det = el( 'details', 'gg-booking-opt-consents-account__history' );
			det.appendChild( el( 'summary', '', d.history || 'History' ) );
			var list = el( 'ul', '' );
			person.history.forEach( function ( h ) {
				list.appendChild( el( 'li', '', h.when + ' · ' + h.title + ': ' + h.answer + ( h.answered_by ? ' (' + h.answered_by + ', ' + h.source + ')' : ' (' + h.source + ')' ) ) );
			} );
			det.appendChild( list );
			block.appendChild( det );
		}

		block.appendChild( el( 'p', 'gg-booking-opt-consents-account__feedback' ) );
		return block;
	}

	function accountFetch( root, path, opts ) {
		var headers = { 'X-WP-Nonce': root.dataset.restNonce || '' };
		if ( opts && opts.body ) {
			headers[ 'Content-Type' ] = 'application/json';
		}
		return fetch( root.dataset.restUrl + path, {
			method: opts && opts.method ? opts.method : 'GET',
			credentials: 'same-origin',
			headers: headers,
			body: opts && opts.body ? JSON.stringify( opts.body ) : undefined
		} ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( 'http ' + res.status );
			}
			return res.json();
		} );
	}

	function initAccount( root ) {
		if ( ! root || root.dataset.ggBound ) {
			return Promise.resolve();
		}
		root.dataset.ggBound = '1';
		root.textContent = root.dataset.loading || '';

		root.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest ? e.target.closest( 'button[data-answer]' ) : null;
			if ( ! btn || ! root.contains( btn ) ) {
				return;
			}
			var person = btn.closest( '.gg-booking-opt-consents-account__person' );
			var fb     = person.querySelector( '.gg-booking-opt-consents-account__feedback' );
			btn.disabled = true;
			accountFetch( root, 'answer', {
				method: 'POST',
				body: {
					client_id: parseInt( person.getAttribute( 'data-client-id' ), 10 ),
					consent_id: parseInt( btn.getAttribute( 'data-consent-id' ), 10 ),
					version: btn.getAttribute( 'data-version' ),
					answer: btn.getAttribute( 'data-answer' )
				}
			} ).then( function ( data ) {
				if ( data && data.person ) {
					var fresh = accountPerson( root, data.person );
					person.parentNode.replaceChild( fresh, person );
					fresh.querySelector( '.gg-booking-opt-consents-account__feedback' ).textContent = root.dataset.saved || '';
				}
			} ).catch( function () {
				btn.disabled = false;
				fb.textContent = root.dataset.error || '';
			} );
		} );

		return accountFetch( root, 'mine' ).then( function ( data ) {
			root.innerHTML = '';
			( data.people || [] ).forEach( function ( p ) {
				root.appendChild( accountPerson( root, p ) );
			} );
		} ).catch( function () {
			root.textContent = root.dataset.error || '';
		} );
	}

	function initAllAccounts() {
		document.querySelectorAll( '[data-gg-opt-consents-account]' ).forEach( initAccount );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', initAllAccounts );
	} else {
		initAllAccounts();
	}

	window.GGOptionalConsents = {
		render: render,
		answersFor: answersFor,
		clear: clear,
		initAccount: initAccount
	};
}() );
