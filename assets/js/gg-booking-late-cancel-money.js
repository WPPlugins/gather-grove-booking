/**
 * Gather Grove — "What happens to the money?" when staff mark a late cancel
 * (rule 187).
 *
 * One small dialog shared by every staff surface that marks Late Cancel: the
 * admin Attendance rows, the booking detail "Update Attendance", and the
 * instructor dashboard roster. It only ASKS — the server decides what moves
 * (LateCancelMoney, BookingService) and refuses the choice to anyone without
 * gg_manage_bookings.
 *
 *   window.gatherGroveBooking.lateCancelMoney.choose( preview, i18n )
 *     → Promise<{ late_money: 'terms'|'none'|'full', refund_to: 'credit'|'card'|'' } | null>
 *
 * `preview` is LateCancelMoney::preview(): { options: {terms, none, full},
 * destination, method_choice }. null = staff backed out; nothing is marked.
 */
( function () {
	'use strict';

	var NS = window.gatherGroveBooking = window.gatherGroveBooking || {};

	var DEFAULTS = {
		title: 'Late cancel — what happens to the money?',
		method: 'Send it to',
		credit: 'Studio credit',
		card: 'The card that paid',
		confirm: 'Mark late cancel',
		back: 'Go back',
		terms: 'Per refund terms',
		none: 'No refund',
		full: 'Full refund (goodwill)'
	};

	function text( i18n, key ) {
		return ( i18n && i18n[ key ] ) || DEFAULTS[ key ];
	}

	function choose( preview, i18n ) {
		preview = preview || {};
		var options = preview.options || {};

		return new Promise( function ( resolve ) {
			var overlay = document.createElement( 'div' );
			overlay.className = 'gg-late-money';
			overlay.setAttribute( 'style', 'position:fixed;inset:0;z-index:100100;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;padding:16px;' );

			var box = document.createElement( 'div' );
			box.className = 'gg-late-money__box';
			box.setAttribute( 'role', 'dialog' );
			box.setAttribute( 'aria-modal', 'true' );
			box.setAttribute( 'style', 'background:var(--gg-color-surface,#fff);color:var(--gg-color-text,#1d2327);max-width:460px;width:100%;border-radius:8px;padding:20px 22px;box-shadow:0 10px 30px rgba(0,0,0,.25);font-size:14px;line-height:1.45;' );

			var title = document.createElement( 'p' );
			title.className = 'gg-late-money__title';
			title.id = 'gg-late-money-title';
			title.setAttribute( 'style', 'margin:0 0 12px;font-weight:600;font-size:15px;' );
			title.textContent = text( i18n, 'title' );
			box.setAttribute( 'aria-labelledby', title.id );
			box.appendChild( title );

			var radios = [];
			[ 'terms', 'none', 'full' ].forEach( function ( key ) {
				var label = document.createElement( 'label' );
				label.setAttribute( 'style', 'display:flex;gap:8px;align-items:flex-start;margin:0 0 8px;cursor:pointer;' );
				var input = document.createElement( 'input' );
				input.type = 'radio';
				input.name = 'gg-late-money';
				input.value = key;
				input.checked = 'terms' === key;
				var span = document.createElement( 'span' );
				span.textContent = options[ key ] || text( i18n, key );
				label.appendChild( input );
				label.appendChild( span );
				box.appendChild( label );
				radios.push( input );
			} );

			var methodWrap = null;
			var select = null;
			if ( preview.method_choice ) {
				methodWrap = document.createElement( 'label' );
				methodWrap.className = 'gg-late-money__method';
				methodWrap.setAttribute( 'style', 'display:block;margin:10px 0 0;' );
				methodWrap.appendChild( document.createTextNode( text( i18n, 'method' ) + ' ' ) );
				select = document.createElement( 'select' );
				[ 'credit', 'card' ].forEach( function ( m ) {
					var opt = document.createElement( 'option' );
					opt.value = m;
					opt.textContent = text( i18n, m );
					opt.selected = ( preview.destination || 'credit' ) === m;
					select.appendChild( opt );
				} );
				methodWrap.appendChild( select );
				box.appendChild( methodWrap );
			}

			function syncMethod() {
				if ( ! methodWrap ) {
					return;
				}
				var picked = radios.filter( function ( r ) { return r.checked; } )[ 0 ];
				methodWrap.style.display = picked && 'none' === picked.value ? 'none' : 'block';
			}
			radios.forEach( function ( r ) { r.addEventListener( 'change', syncMethod ); } );
			syncMethod();

			var actions = document.createElement( 'div' );
			actions.setAttribute( 'style', 'display:flex;gap:8px;justify-content:flex-end;margin-top:16px;flex-wrap:wrap;' );
			var back = document.createElement( 'button' );
			back.type = 'button';
			back.className = 'button gg-booking-btn gg-booking-btn--secondary gg-late-money__back';
			back.textContent = text( i18n, 'back' );
			var ok = document.createElement( 'button' );
			ok.type = 'button';
			ok.className = 'button button-primary gg-booking-btn gg-late-money__confirm';
			ok.textContent = text( i18n, 'confirm' );
			actions.appendChild( back );
			actions.appendChild( ok );
			box.appendChild( actions );

			overlay.appendChild( box );
			document.body.appendChild( overlay );
			radios[ 0 ].focus();

			function close( result ) {
				document.removeEventListener( 'keydown', onKey );
				overlay.remove();
				resolve( result );
			}
			function onKey( e ) {
				if ( 'Escape' === e.key ) {
					close( null );
				}
			}
			document.addEventListener( 'keydown', onKey );
			back.addEventListener( 'click', function () { close( null ); } );
			overlay.addEventListener( 'click', function ( e ) {
				if ( e.target === overlay ) {
					close( null );
				}
			} );
			ok.addEventListener( 'click', function () {
				var picked = radios.filter( function ( r ) { return r.checked; } )[ 0 ];
				var money = picked ? picked.value : 'terms';
				close( {
					late_money: money,
					refund_to: select && 'none' !== money ? select.value : ''
				} );
			} );
		} );
	}

	NS.lateCancelMoney = { choose: choose };
}() );
