/*
 * Booking detail → "Add seats" (rule 182, staff mode).
 *
 * The card is server-rendered (BookingsPage::render_add_seats_card()): one
 * seat row, a payment select, a "total collected" box for at-the-desk
 * payments and an email toggle. This adds rows (up to data-max), shows the
 * guest name/email only for a guest, and posts to admin-ajax
 * `gather_grove_admin_add_seats` (nonce + gg_manage_bookings checked
 * server-side). Success reloads the page so the booking's seats and notes
 * are current. A card on file the desk can't charge (3DS needed, declined)
 * switches the select to "Send the client an invoice" when it is offered.
 */
( function () {
	'use strict';

	var OFFLINE = [ 'cash', 'check', 'admin_override' ];

	function initForm( form ) {
		var rows     = form.querySelector( '.gg-admin-add-seats__rows' );
		var more     = form.querySelector( '.gg-admin-add-seats__more' );
		var method   = form.querySelector( '.gg-admin-add-seats__method' );
		var amount   = form.querySelector( '.gg-admin-add-seats__amount' );
		var amtWrap  = form.querySelector( '.gg-admin-add-seats__amount-wrap' );
		var notify   = form.querySelector( '.gg-admin-add-seats__notify' );
		var submit   = form.querySelector( '.gg-admin-add-seats__submit' );
		var feedback = form.querySelector( '.gg-admin-add-seats__feedback' );
		var max      = parseInt( form.getAttribute( 'data-max' ), 10 ) || 1;
		var unit     = Number( form.getAttribute( 'data-unit-price' ) ) || 0;
		if ( ! rows || ! method || ! submit ) {
			return;
		}
		var template = rows.querySelector( '.gg-admin-add-seats__row' ).cloneNode( true );

		function rowCount() {
			return rows.querySelectorAll( '.gg-admin-add-seats__row' ).length;
		}

		function syncRow( row ) {
			var who     = row.querySelector( '.gg-admin-add-seats__who' );
			var isGuest = ! who || 'guest' === who.value;
			row.querySelector( '.gg-admin-add-seats__name' ).style.display  = isGuest ? '' : 'none';
			row.querySelector( '.gg-admin-add-seats__email' ).style.display = isGuest ? '' : 'none';
		}

		function syncMethod() {
			var offline = OFFLINE.indexOf( method.value ) !== -1;
			if ( amtWrap ) {
				amtWrap.style.display = offline || 'balance' === method.value ? '' : 'none';
			}
			if ( amount && '' === amount.value ) {
				amount.placeholder = ( Math.round( unit * rowCount() * 100 ) / 100 ).toFixed( 2 );
			}
			if ( more ) {
				more.disabled = rowCount() >= max;
			}
		}

		function wire( row ) {
			var who = row.querySelector( '.gg-admin-add-seats__who' );
			if ( who ) {
				who.addEventListener( 'change', function () { syncRow( row ); } );
			}
			syncRow( row );
		}

		Array.prototype.forEach.call( rows.querySelectorAll( '.gg-admin-add-seats__row' ), wire );

		if ( more ) {
			more.addEventListener( 'click', function () {
				if ( rowCount() >= max ) {
					return;
				}
				var row = template.cloneNode( true );
				Array.prototype.forEach.call( row.querySelectorAll( 'input' ), function ( i ) { i.value = ''; } );
				rows.appendChild( row );
				wire( row );
				syncMethod();
			} );
		}
		method.addEventListener( 'change', syncMethod );
		syncMethod();

		function seats() {
			var out = [];
			Array.prototype.forEach.call( rows.querySelectorAll( '.gg-admin-add-seats__row' ), function ( row ) {
				var who = row.querySelector( '.gg-admin-add-seats__who' );
				if ( who && 'guest' !== who.value ) {
					out.push( { client_id: parseInt( who.value, 10 ) } );
				} else {
					out.push( {
						name:  row.querySelector( '.gg-admin-add-seats__name' ).value.trim(),
						email: row.querySelector( '.gg-admin-add-seats__email' ).value.trim()
					} );
				}
			} );
			return out;
		}

		function show( text, ok ) {
			if ( feedback ) {
				feedback.textContent = text;
				feedback.style.color = ok ? '' : '#b32d2e';
			}
		}

		submit.addEventListener( 'click', function () {
			var list = seats();
			for ( var i = 0; i < list.length; i++ ) {
				if ( ! list[ i ].client_id && ! list[ i ].name ) {
					show( form.getAttribute( 'data-name-needed' ) || 'Each guest needs a name.', false );
					return;
				}
			}
			var opt  = method.options[ method.selectedIndex ];
			var body = new FormData();
			body.append( 'action', 'gather_grove_admin_add_seats' );
			body.append( 'nonce', form.getAttribute( 'data-nonce' ) || '' );
			body.append( 'booking_id', form.getAttribute( 'data-booking-id' ) || '0' );
			body.append( 'seats', JSON.stringify( list ) );
			body.append( 'payment_method', method.value );
			body.append( 'client_package_id', ( opt && opt.getAttribute( 'data-package-id' ) ) || '0' );
			body.append( 'notify', notify && notify.checked ? '1' : '0' );
			// One id per submit: a double click never charges a card twice.
			body.append( 'request_id', 'r' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 8 ) );
			if ( amount && '' !== amount.value && amtWrap && 'none' !== amtWrap.style.display ) {
				body.append( 'amount_paid', amount.value );
			}

			submit.disabled = true;
			show( '…', true );
			return fetch( form.getAttribute( 'data-ajax-url' ) || '/wp-admin/admin-ajax.php', {
				method: 'POST',
				credentials: 'same-origin',
				body: body
			} ).then( function ( r ) {
				return r.json();
			} ).then( function ( json ) {
				var data = ( json && json.data ) || {};
				if ( json && json.success ) {
					show( data.message || '', true );
					if ( window.location && 'function' === typeof window.location.reload ) {
						window.location.reload();
					}
					return;
				}
				submit.disabled = false;
				show( data.message || form.getAttribute( 'data-error' ) || 'The seats could not be added.', false );
				// The card on file can't be charged from the desk (the bank
				// wants the client, or it was declined): offer the invoice.
				if ( data.offer_invoice && method.querySelector( 'option[value="invoice"]' ) ) {
					method.value = 'invoice';
					syncMethod();
				}
			} ).catch( function () {
				submit.disabled = false;
				show( form.getAttribute( 'data-error' ) || 'The seats could not be added.', false );
			} );
		} );
	}

	function initAll() {
		Array.prototype.forEach.call( document.querySelectorAll( 'form.gg-admin-add-seats' ), initForm );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initAll );
	} else {
		initAll();
	}
} )();
