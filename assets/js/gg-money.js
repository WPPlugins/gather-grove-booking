/**
 * Gather Grove Booking — money in the site's language (1.253.0).
 *
 * window.ggFormatMoney( amount [, currency ] ) formats an amount the way the
 * PHP side does (CurrencyHelper::format()): the studio's currency, written the
 * way the site language writes money — "22,00 €" on an Italian site, "$22.00"
 * on an American one. The locale + currency arrive from PHP as window.ggMoney
 * ({ locale: 'it-IT', currency: 'EUR', symbol: '€' }, printed before this file).
 *
 * Every front-end script that shows a price formats it here instead of gluing
 * a '$' to toFixed( 2 ).
 */
( function () {
	'use strict';

	var cfg = window.ggMoney || {};
	var cache = {};

	function formatter( locale, currency ) {
		var key = locale + '|' + currency;
		if ( Object.prototype.hasOwnProperty.call( cache, key ) ) {
			return cache[ key ];
		}
		var fmt = null;
		try {
			// narrowSymbol: '$' for CAD / AUD as well, matching the PHP side
			// (one studio, one currency — "CA$" would only be noise).
			fmt = new Intl.NumberFormat( locale, {
				style: 'currency',
				currency: currency,
				currencyDisplay: 'narrowSymbol',
				// 'always': group 4-digit amounts too ("1.234,50 €"), as PHP's
				// ICU does — CLDR's minimum-grouping rule would print "1234,50 €"
				// in the browser beside "1.234,50 €" from the server.
				useGrouping: 'always',
				minimumFractionDigits: 2,
				maximumFractionDigits: 2
			} );
		} catch ( e ) {
			try {
				fmt = new Intl.NumberFormat( locale, { style: 'currency', currency: currency, minimumFractionDigits: 2, maximumFractionDigits: 2 } );
			} catch ( e2 ) {
				fmt = null;
			}
		}
		cache[ key ] = fmt;
		return fmt;
	}

	function ggFormatMoney( amount, currency ) {
		var n = Number( amount );
		if ( ! isFinite( n ) ) {
			n = 0;
		}
		var cur = String( currency || cfg.currency || 'USD' ).toUpperCase();
		var locale = cfg.locale || ( document.documentElement && document.documentElement.lang ) || 'en-US';
		var fmt = formatter( locale, cur );
		if ( fmt ) {
			return fmt.format( n );
		}
		var symbol = cur === String( cfg.currency || '' ).toUpperCase() && cfg.symbol ? cfg.symbol : cur + ' ';
		return ( n < 0 ? '-' : '' ) + symbol + Math.abs( n ).toFixed( 2 );
	}

	window.ggFormatMoney = ggFormatMoney;
}() );
