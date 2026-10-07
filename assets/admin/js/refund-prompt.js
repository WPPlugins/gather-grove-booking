/**
 * Refund prompt — the inline "Issue refund for this booking?" confirm
 * (destination, keep-in-class) behind every `.gg-booking-refund-btn`.
 *
 * Moved out of gather-grove-admin.js in 1.242.0 unchanged, except that it
 * listens once on `document`: the Reports hub draws its Transactions rows
 * (with their Refund action) after the page has loaded. Posts to
 * `wp_ajax_gather_grove_process_refund` with the button's `data-nonce`
 * (`gather_grove_process_refund`); the handler checks gg_manage_bookings.
 */
( function () {
	'use strict';

	// -------------------------------------------------------------------------
	// Refund buttons
	// -------------------------------------------------------------------------

	/**
	 * Tiny ISO-currency-code → glyph mapper. Used by openRefundPrompt for the
	 * deposit hint. Falls back to the code itself + a trailing space so
	 * "AUD 25.00" still reads cleanly for unmapped currencies.
	 */
	function currencySymbol( code ) {
		var map = { USD: '$', CAD: '$', AUD: '$', NZD: '$', GBP: '£', EUR: '€', JPY: '¥' };
		return map[ String( code || '' ).toUpperCase() ] || ( String( code || '' ).toUpperCase() + ' ' );
	}

	/**
	 * One delegated listener for every Refund button on the page — the
	 * Bookings and Clients screens, and the Reports hub's Transactions rows,
	 * which the hub loads after the page (so a per-button binding at
	 * DOMContentLoaded would miss them).
	 */
	function onClick( event ) {
		var btn = event.target && event.target.closest ? event.target.closest( '.gg-booking-refund-btn' ) : null;
		if ( ! btn || btn.disabled ) {
			return;
		}
		event.preventDefault();
		// If a prompt is already open for this button, ignore the click.
		if ( btn.parentElement.querySelector( '.gg-booking-refund-prompt' ) ) {
			return;
		}
		openRefundPrompt( btn );
	}

	function openRefundPrompt( btn ) {
		// Deposit hint (rule 127 / Stage 3.D). When amount_paid is the
		// deposit and total_amount is the full price, show a callout so
		// admins understand they're refunding the deposit only — the
		// remainder was never charged so there's nothing to refund there.
		var paid     = parseFloat( btn.dataset.amountPaid  || '0' );
		var total    = btn.dataset.totalAmount ? parseFloat( btn.dataset.totalAmount ) : null;
		var currency = btn.dataset.currency || 'USD';
		var depositHintHtml = '';
		if ( null !== total && ! isNaN( total ) && total > paid + 0.001 ) {
			var unsettled = ( total - paid ).toFixed( 2 );
			var settled   = paid.toFixed( 2 );
			var sym       = currencySymbol( currency );
			depositHintHtml =
				'<div style="margin:0 0 12px;padding:10px 12px;background:#fef9e7;border-left:3px solid #d4a72c;border-radius:0 4px 4px 0;font-size:12px;color:#6b5500;">' +
					'<strong>Deposit booking.</strong> ' +
					'Only ' + sym + settled + ' was charged. ' +
					'The remaining ' + sym + unsettled + ' was never collected, so there\'s nothing to refund there.' +
				'</div>';
		}

		var prompt = document.createElement( 'div' );
		prompt.className = 'gg-booking-refund-prompt';
		prompt.style.cssText = 'white-space:normal;text-align:left;margin-top:8px;padding:12px 14px;border:1px solid #ccd0d4;background:#f6f7f7;border-radius:4px;max-width:480px;';
		prompt.innerHTML =
			'<p style="margin:0 0 10px;font-weight:600;">Issue refund for this booking?</p>' +
			depositHintHtml +
			'<div style="margin-bottom:12px;">' +
				'<p style="margin:0 0 6px;font-weight:600;font-size:13px;">Refund destination</p>' +
				'<label style="display:block;margin:0 0 4px;font-weight:normal;">' +
					'<input type="radio" name="gg-booking-refund-dest" value="stripe" checked> ' +
					'Original payment method ' +
					'<span style="color:#6b7280;font-size:12px;">(Stripe refund when applicable)</span>' +
				'</label>' +
				'<label style="display:block;font-weight:normal;">' +
					'<input type="radio" name="gg-booking-refund-dest" value="balance"> ' +
					"Client's studio credit balance " +
					'<span style="color:#6b7280;font-size:12px;">(faster re-book; avoids Stripe fees)</span>' +
				'</label>' +
			'</div>' +
			'<label style="display:block;margin-bottom:12px;font-weight:normal;">' +
				'<input type="checkbox" class="gg-booking-refund-keep"> ' +
				'Keep client in class ' +
				'<span style="color:#6b7280;font-size:12px;">(by default, the client is also removed and the seat is released)</span>' +
			'</label>' +
			'<button type="button" class="button button-primary gg-booking-refund-confirm">Process Refund</button>' +
			'<button type="button" class="button gg-booking-refund-cancel" style="margin-left:6px;">Cancel</button>';

		btn.insertAdjacentElement( 'afterend', prompt );
		btn.style.display = 'none';

		prompt.querySelector( '.gg-booking-refund-cancel' ).addEventListener( 'click', function () {
			prompt.remove();
			btn.style.display = '';
		} );

		prompt.querySelector( '.gg-booking-refund-confirm' ).addEventListener( 'click', function () {
			var keepInClass  = prompt.querySelector( '.gg-booking-refund-keep' ).checked;
			var destInput    = prompt.querySelector( 'input[name="gg-booking-refund-dest"]:checked' );
			var destination  = destInput ? destInput.value : 'stripe';
			submitRefund( btn, prompt, keepInClass, destination );
		} );
	}

	function submitRefund( btn, prompt, keepInClass, destination ) {
		var confirmBtn = prompt.querySelector( '.gg-booking-refund-confirm' );
		var cancelBtn  = prompt.querySelector( '.gg-booking-refund-cancel' );
		confirmBtn.disabled    = true;
		cancelBtn.disabled     = true;
		confirmBtn.textContent = 'Processing...';

		var feedback = btn.parentElement.querySelector( '.gg-booking-refund-feedback' );

		var formData = new FormData();
		formData.append( 'action', 'gather_grove_process_refund' );
		formData.append( 'booking_id', btn.dataset.bookingId );
		formData.append( 'nonce', btn.dataset.nonce );
		formData.append( 'reason', 'requested_by_customer' );
		formData.append( 'keep_in_class', keepInClass ? '1' : '0' );
		formData.append( 'refund_destination', destination || 'stripe' );

		fetch( window.ajaxurl, {
			method: 'POST',
			body:   formData,
			credentials: 'same-origin',
		} )
		.then( function ( r ) { return r.json(); } )
		.then( function ( data ) {
			if ( data.success ) {
				prompt.remove();
				btn.textContent   = 'Refunded';
				btn.style.opacity = '0.5';
				btn.disabled      = true;
				btn.style.display = '';
				if ( feedback ) {
					feedback.textContent = data.data.message;
					feedback.classList.remove( 'gg-booking-refund-feedback--error' );
					feedback.classList.add( 'gg-booking-refund-feedback--success' );
				}
				window.setTimeout( function () {
					window.location.reload();
				}, 2000 );
			} else {
				confirmBtn.disabled    = false;
				cancelBtn.disabled     = false;
				confirmBtn.textContent = 'Process Refund';
				if ( feedback ) {
					feedback.textContent = ( data.data && data.data.message ) || 'Refund failed.';
					feedback.classList.remove( 'gg-booking-refund-feedback--success' );
					feedback.classList.add( 'gg-booking-refund-feedback--error' );
				}
			}
		} )
		.catch( function () {
			confirmBtn.disabled    = false;
			cancelBtn.disabled     = false;
			confirmBtn.textContent = 'Process Refund';
			if ( feedback ) {
				feedback.textContent = 'Something went wrong.';
				feedback.classList.remove( 'gg-booking-refund-feedback--success' );
				feedback.classList.add( 'gg-booking-refund-feedback--error' );
			}
		} );
	}

	document.addEventListener( 'click', onClick );

	window.ggBookingRefund = { open: openRefundPrompt };
} )();
