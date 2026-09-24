/**
 * Gift-card redeem landing (self-contained REST landing page).
 *
 * Wires the one-click "Add $X to my balance" button to
 * POST /gather-grove/v1/gift-cards/redeem. Config arrives via the
 * gatherGroveRedeemLanding global (wp_localize_script).
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveRedeemLanding || {};
	var btn = document.getElementById( 'gg-redeem-confirm' );
	if ( ! btn || ! cfg.redeemUrl ) {
		return;
	}

	btn.addEventListener( 'click', function () {
		btn.disabled = true;
		var original = btn.textContent;
		btn.textContent = cfg.i18n && cfg.i18n.redeeming ? cfg.i18n.redeeming : '…';
		fetch( cfg.redeemUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce || '' },
			body: JSON.stringify( { card: btn.getAttribute( 'data-card' ) } )
		} )
			.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
			.then( function ( res ) {
				var msg = document.getElementById( 'gg-redeem-msg' );
				if ( res.ok && res.body && res.body.status === 'ok' ) {
					document.querySelector( '.gg-booking-h1' ).textContent = '🎉 ' + ( res.body.message || cfg.i18n.redeemed || '' );
					if ( msg ) {
						msg.textContent = ( cfg.i18n && cfg.i18n.newBalance ? cfg.i18n.newBalance : '' ) + ( res.body.new_balance_formatted || '' ) + '.';
					}
					btn.remove();
				} else {
					if ( msg ) { msg.textContent = ( res.body && res.body.message ) || original; }
					btn.disabled = false;
					btn.textContent = original;
				}
			} )
			.catch( function () {
				btn.disabled = false;
				btn.textContent = original;
			} );
	} );
} )();
