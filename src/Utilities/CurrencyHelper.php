<?php
/**
 * Currency formatting helpers.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class CurrencyHelper {

	/**
	 * Symbol for each supported currency (the five offered in General
	 * Settings). A studio configures exactly one currency, so the shared
	 * '$' across USD/CAD/AUD is unambiguous within a single site.
	 *
	 * @var array<string, string>
	 */
	private const SYMBOLS = [
		'USD' => '$',
		'CAD' => '$',
		'AUD' => '$',
		'EUR' => '€',
		'GBP' => '£',
	];

	/**
	 * The bare symbol for a currency, for the few callers that must format an
	 * amount somewhere this class cannot reach — JavaScript, chiefly.
	 *
	 * Falls back to the ISO code plus a space so an unsupported currency reads
	 * 'JPY 12.00' rather than an unlabelled number, matching what format()
	 * does. Prefer format() wherever the amount is assembled in PHP.
	 *
	 * @param string $currency ISO 4217 currency code, e.g. 'USD'.
	 */
	public static function symbol( string $currency = 'USD' ): string {
		$currency = strtoupper( $currency );

		return self::SYMBOLS[ $currency ] ?? $currency . ' ';
	}

	/**
	 * Formats a decimal amount for display in the given currency.
	 *
	 * @param float  $amount    The amount to format.
	 * @param string $currency  ISO 4217 currency code, e.g. 'USD'.
	 *
	 * @return string  E.g. '$12.00', '-$5.00', '€12.00'.
	 */
	public static function format( float $amount, string $currency = 'USD' ): string {
		$currency = strtoupper( $currency );
		$symbol   = self::SYMBOLS[ $currency ] ?? '';

		// Render the sign outside the symbol so refunds read '-$5.00'
		// rather than '$-5.00'.
		$sign      = $amount < 0 ? '-' : '';
		$formatted = number_format( abs( $amount ), 2 );

		if ( '' !== $symbol ) {
			return $sign . $symbol . $formatted;
		}

		// Unknown currency: prefix the ISO code so the amount is never
		// ambiguous (e.g. 'JPY 12.00').
		return $sign . $currency . ' ' . $formatted;
	}

	/**
	 * Converts a float dollar amount to the smallest currency unit (cents).
	 *
	 * Required by the Stripe API.
	 *
	 * @param float  $amount    Dollar amount.
	 * @param string $currency  ISO 4217 currency code.
	 *
	 * @return int  Amount in cents (or equivalent).
	 */
	public static function to_stripe_amount( float $amount, string $currency = 'USD' ): int {
		// TODO: Handle zero-decimal currencies (JPY, etc.).
		return (int) round( $amount * 100 );
	}
}
