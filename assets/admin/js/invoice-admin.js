/**
 * Gather Grove — Invoice Admin JS
 *
 * Handles client search, invoice creation, payment link generation,
 * email sending, URL copying, and status updates on the Invoices page.
 *
 * Depends on: jQuery, gatherGroveInvoice (localized by Admin::enqueue_assets).
 */
( function( $ ) {
	'use strict';

	var searchTimer = null;

	// -------------------------------------------------------------------------
	// Client search (create form)
	// -------------------------------------------------------------------------

	$( document ).on( 'input', '#gg-booking-invoice-client-search', function() {
		var term = $( this ).val().trim();
		var $results = $( '#gg-booking-invoice-client-results' );

		clearTimeout( searchTimer );

		if ( term.length < 2 ) {
			$results.hide().empty();
			return;
		}

		searchTimer = setTimeout( function() {
			$.post( gatherGroveInvoice.ajaxUrl, {
				action: 'gather_grove_search_clients_for_invoice',
				nonce:  gatherGroveInvoice.nonce,
				term:   term
			}, function( response ) {
				if ( ! response.success || ! response.data.results.length ) {
					$results.hide().empty();
					return;
				}

				var html = '';
				response.data.results.forEach( function( user ) {
					html += '<div class="gg-booking-search-result" data-id="' + user.id + '"'
						+ ' data-name="' + $( '<span>' ).text( user.name ).html() + '"'
						+ ' data-email="' + $( '<span>' ).text( user.email ).html() + '">'
						+ '<strong>' + $( '<span>' ).text( user.name ).html() + '</strong>'
						+ ' <span style="color:#6b7280;">' + $( '<span>' ).text( user.email ).html() + '</span>'
						+ '</div>';
				} );

				$results.html( html ).show();
			} );
		}, 300 );
	} );

	$( document ).on( 'click', '.gg-booking-search-result', function() {
		var $el = $( this );
		$( '#gg-booking-invoice-client-id' ).val( $el.data( 'id' ) );
		$( '#gg-booking-invoice-client-search' ).val( $el.data( 'name' ) + ' (' + $el.data( 'email' ) + ')' );
		$( '#gg-booking-invoice-client-results' ).hide().empty();
	} );

	$( document ).on( 'click', function( e ) {
		if ( ! $( e.target ).closest( '.gg-booking-client-search-wrapper' ).length ) {
			$( '#gg-booking-invoice-client-results' ).hide();
		}
	} );

	// -------------------------------------------------------------------------
	// Linked type toggle
	// -------------------------------------------------------------------------

	$( document ).on( 'change', '#gg-booking-invoice-linked-type', function() {
		var show = $( this ).val() !== '';
		$( '#gg-booking-invoice-linked-id-row' ).toggle( show );
	} );

	// -------------------------------------------------------------------------
	// Create invoice
	// -------------------------------------------------------------------------

	function createInvoice( sendNow ) {
		var clientId   = $( '#gg-booking-invoice-client-id' ).val();
		var amount     = $( '#gg-booking-invoice-amount' ).val();
		var $feedback  = $( '#gg-booking-invoice-create-feedback' );

		if ( ! clientId || clientId === '0' ) {
			$feedback.text( gatherGroveInvoice.i18n.error ).css( 'color', '#c0392b' );
			return;
		}

		if ( ! amount || parseFloat( amount ) < 0.50 ) {
			$feedback.text( gatherGroveInvoice.i18n.error ).css( 'color', '#c0392b' );
			return;
		}

		$feedback.text( gatherGroveInvoice.i18n.processing ).css( 'color', '#6b7280' );

		$.post( gatherGroveInvoice.ajaxUrl, {
			action:      'gather_grove_create_invoice',
			nonce:       $( '#gg-booking-invoice-save-draft' ).data( 'nonce' ),
			client_id:   clientId,
			amount:      amount,
			description: $( '#gg-booking-invoice-description' ).val(),
			linked_type: $( '#gg-booking-invoice-linked-type' ).val(),
			linked_id:   $( '#gg-booking-invoice-linked-id' ).val() || 0,
			expiry_days: $( '#gg-booking-invoice-expiry' ).val() || 30,
			send_now:    sendNow ? '1' : '0'
		}, function( response ) {
			if ( response.success ) {
				$feedback.text( response.data.message ).css( 'color', '#166534' );
				if ( response.data.redirect ) {
					window.location.href = response.data.redirect;
				}
			} else {
				$feedback.text( response.data.message || gatherGroveInvoice.i18n.error ).css( 'color', '#c0392b' );
			}
		} ).fail( function() {
			$feedback.text( gatherGroveInvoice.i18n.error ).css( 'color', '#c0392b' );
		} );
	}

	$( document ).on( 'click', '#gg-booking-invoice-save-draft', function() {
		createInvoice( false );
	} );

	$( document ).on( 'click', '#gg-booking-invoice-save-and-send', function() {
		createInvoice( true );
	} );

	// -------------------------------------------------------------------------
	// Send invoice email
	// -------------------------------------------------------------------------

	$( document ).on( 'click', '.gg-booking-send-invoice', function() {
		if ( ! confirm( gatherGroveInvoice.i18n.confirmSend ) ) {
			return;
		}

		var $btn    = $( this );
		var id      = $btn.data( 'invoice-id' );
		var nonce   = $btn.data( 'nonce' ) || gatherGroveInvoice.nonce;
		var origTxt = $btn.text();

		$btn.prop( 'disabled', true ).text( gatherGroveInvoice.i18n.processing );

		$.post( gatherGroveInvoice.ajaxUrl, {
			action:     'gather_grove_send_invoice_email',
			nonce:      nonce,
			invoice_id: id
		}, function( response ) {
			if ( response.success ) {
				window.location.reload();
			} else {
				alert( response.data.message || gatherGroveInvoice.i18n.error );
				$btn.prop( 'disabled', false ).text( origTxt );
			}
		} ).fail( function() {
			alert( gatherGroveInvoice.i18n.error );
			$btn.prop( 'disabled', false ).text( origTxt );
		} );
	} );

	// -------------------------------------------------------------------------
	// Generate payment link
	// -------------------------------------------------------------------------

	$( document ).on( 'click', '#gg-booking-invoice-gen-link', function() {
		var $btn    = $( this );
		var id      = $btn.data( 'invoice-id' );
		var nonce   = $btn.data( 'nonce' );
		var origTxt = $btn.text();

		$btn.prop( 'disabled', true ).text( gatherGroveInvoice.i18n.processing );

		$.post( gatherGroveInvoice.ajaxUrl, {
			action:     'gather_grove_generate_invoice_payment_link',
			nonce:      nonce,
			invoice_id: id
		}, function( response ) {
			if ( response.success ) {
				window.location.reload();
			} else {
				alert( response.data.message || gatherGroveInvoice.i18n.error );
				$btn.prop( 'disabled', false ).text( origTxt );
			}
		} ).fail( function() {
			alert( gatherGroveInvoice.i18n.error );
			$btn.prop( 'disabled', false ).text( origTxt );
		} );
	} );

	// -------------------------------------------------------------------------
	// Copy URL
	// -------------------------------------------------------------------------

	$( document ).on( 'click', '.gg-booking-copy-url', function() {
		var $btn = $( this );
		var url  = $btn.data( 'url' );
		var origTxt = $btn.text();

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( url ).then( function() {
				$btn.text( gatherGroveInvoice.i18n.copied );
				setTimeout( function() { $btn.text( origTxt ); }, 2000 );
			} );
		} else {
			var $temp = $( '<input>' ).val( url ).appendTo( 'body' ).select();
			document.execCommand( 'copy' );
			$temp.remove();
			$btn.text( gatherGroveInvoice.i18n.copied );
			setTimeout( function() { $btn.text( origTxt ); }, 2000 );
		}
	} );

	// -------------------------------------------------------------------------
	// Void invoice
	// -------------------------------------------------------------------------

	$( document ).on( 'click', '#gg-booking-invoice-void', function() {
		if ( ! confirm( gatherGroveInvoice.i18n.confirmVoid ) ) {
			return;
		}

		var $btn  = $( this );
		var id    = $btn.data( 'invoice-id' );
		var nonce = $btn.data( 'nonce' );

		$btn.prop( 'disabled', true ).text( gatherGroveInvoice.i18n.processing );

		$.post( gatherGroveInvoice.ajaxUrl, {
			action:     'gather_grove_update_invoice_status',
			nonce:      nonce,
			invoice_id: id,
			status:     'void'
		}, function( response ) {
			if ( response.success ) {
				window.location.reload();
			} else {
				alert( response.data.message || gatherGroveInvoice.i18n.error );
				$btn.prop( 'disabled', false );
			}
		} ).fail( function() {
			alert( gatherGroveInvoice.i18n.error );
			$btn.prop( 'disabled', false );
		} );
	} );

} )( jQuery );
