<?php
/**
 * Currency formatting helpers.
 *
 * Amounts follow the SITE LANGUAGE's convention (1.253.0): an Italian studio
 * charging in euros reads "22,00 €", an American one "$22.00". The currency
 * is the studio's (General Settings); where the symbol goes, the decimal
 * mark and the grouping come from the locale — ICU's `NumberFormatter` when
 * the intl extension is loaded, else WordPress's own separators
 * (`number_format_i18n()`) plus a small per-language symbol-position table.
 *
 * The browser does the same with `Intl.NumberFormat` (`window.ggFormatMoney`,
 * assets/js/gg-money.js); {@see self::js_config()} hands it the locale and
 * currency so both sides agree.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

final class CurrencyHelper {

	/**
	 * Symbol for each supported currency (the five offered in General
	 * Settings). A studio configures exactly one currency, so the shared
	 * '$' across USD/CAD/AUD is unambiguous within a single site — which is
	 * why the formatter is told to print these rather than ICU's "CA$" / "A$".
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
	 * Languages that write the symbol AFTER the amount, separated by a
	 * (non-breaking) space: "22,00 €". Used only without intl — ICU knows
	 * every locale.
	 *
	 * @var string[]
	 */
	private const SYMBOL_AFTER = [
		'it', 'fr', 'de', 'es', 'pt', 'ca', 'gl', 'eu', 'fi', 'sv', 'nb', 'nn', 'da', 'is',
		'pl', 'cs', 'sk', 'sl', 'hr', 'sr', 'bs', 'hu', 'ro', 'bg', 'ru', 'uk', 'be',
		'el', 'lt', 'lv', 'et', 'tr', 'vi',
	];

	/**
	 * Languages / locales that put the symbol first with a space: "€ 22,00".
	 * Checked before SYMBOL_AFTER, so a locale here wins over its language.
	 *
	 * @var string[]
	 */
	private const SYMBOL_FIRST_SPACED = [ 'nl', 'pt_BR', 'de_CH', 'de_AT', 'it_CH' ];

	/**
	 * Formatter per "locale|currency", built once per request.
	 *
	 * @var array<string, \NumberFormatter|false>
	 */
	private static array $formatters = [];

	/**
	 * The bare symbol for a currency, for the few callers that must format an
	 * amount somewhere this class cannot reach.
	 *
	 * Falls back to the ISO code plus a space so an unsupported currency reads
	 * 'JPY 12.00' rather than an unlabelled number. Prefer format() wherever
	 * the amount is assembled in PHP, and `ggFormatMoney()` in JavaScript —
	 * a symbol alone cannot say which side of the number it goes on.
	 *
	 * @param string $currency ISO 4217 currency code, e.g. 'USD'.
	 */
	public static function symbol( string $currency = 'USD' ): string {
		$currency = strtoupper( $currency );

		return self::SYMBOLS[ $currency ] ?? $currency . ' ';
	}

	/**
	 * The studio's currency (General Settings), upper case.
	 */
	public static function site_currency(): string {
		$currency = strtoupper( trim( (string) SettingsManager::get( 'general.currency', 'USD' ) ) );
		return '' !== $currency ? $currency : 'USD';
	}

	/**
	 * The studio's currency symbol, trimmed, for labels like "Amount (€)".
	 */
	public static function site_symbol(): string {
		return trim( self::symbol( self::site_currency() ) );
	}

	/**
	 * Formats an amount in the studio's own currency.
	 *
	 * @param float $amount The amount to format.
	 */
	public static function site( float $amount ): string {
		return self::format( $amount, self::site_currency() );
	}

	/**
	 * Formats a decimal amount for display in the given currency, the way the
	 * site's language writes money.
	 *
	 * @param float       $amount   The amount to format.
	 * @param string      $currency ISO 4217 currency code, e.g. 'USD'.
	 * @param string|null $locale   WordPress locale (e.g. 'it_IT'); null = the
	 *                              current one ({@see self::locale()}).
	 *
	 * @return string E.g. '$12.00' / '-$5.00' (en_US), '12,00 €' / '-5,00 €' (it_IT).
	 */
	public static function format( float $amount, string $currency = 'USD', ?string $locale = null ): string {
		$currency = strtoupper( '' !== trim( $currency ) ? trim( $currency ) : 'USD' );
		$locale   = null !== $locale && '' !== $locale ? $locale : self::locale();

		// English keeps the exact pre-1.253.0 shape ('$1,234.50', '-$5.00',
		// 'JPY 12.00'): every email, ledger line and test written against it
		// stays byte-identical, and it is what ICU's en_US says anyway.
		if ( self::is_english( $locale ) ) {
			return self::format_legacy( $amount, $currency );
		}

		$formatter = self::formatter( $locale, $currency );
		if ( $formatter instanceof \NumberFormatter ) {
			$out = $formatter->format( $amount );
			if ( is_string( $out ) && '' !== $out ) {
				return $out;
			}
		}

		return self::format_fallback( $amount, $currency, $locale );
	}

	/**
	 * The current WordPress locale: the visitor-facing one on the front end,
	 * the user's own in wp-admin (`determine_locale()`).
	 */
	public static function locale(): string {
		if ( function_exists( 'determine_locale' ) ) {
			$locale = (string) determine_locale();
		} elseif ( function_exists( 'get_locale' ) ) {
			$locale = (string) get_locale();
		} else {
			$locale = 'en_US';
		}
		return '' !== $locale ? $locale : 'en_US';
	}

	/**
	 * A WordPress locale as a BCP-47 language tag for `Intl.*` in the
	 * browser: 'it_IT' → 'it-IT', 'de_DE_formal' → 'de-DE', 'en' → 'en'.
	 *
	 * @param string|null $locale WordPress locale; null = the current one.
	 */
	public static function bcp47( ?string $locale = null ): string {
		$locale = null !== $locale && '' !== $locale ? $locale : self::locale();
		$parts  = array_values( array_filter( explode( '_', str_replace( '-', '_', $locale ) ), 'strlen' ) );
		if ( [] === $parts ) {
			return 'en-US';
		}
		$tag = strtolower( $parts[0] );
		if ( isset( $parts[1] ) && preg_match( '/^[A-Za-z]{2}$|^\d{3}$/', $parts[1] ) ) {
			$tag .= '-' . strtoupper( $parts[1] );
		}
		return $tag;
	}

	/**
	 * What the browser needs to format money the same way:
	 * `{ locale: 'it-IT', currency: 'EUR', symbol: '€' }`.
	 *
	 * @return array{locale:string, currency:string, symbol:string}
	 */
	public static function js_config(): array {
		$currency = self::site_currency();
		return [
			'locale'   => self::bcp47(),
			'currency' => $currency,
			'symbol'   => self::symbol( $currency ),
		];
	}

	/**
	 * Like {@see self::format()}, but a whole amount drops its cents —
	 * "$1,000" rather than "$1,000.00", "1.000 €" rather than "1.000,00 €".
	 * For tight price slots that show a range (a sliding-scale band on a
	 * card, 1.260.1); an amount with cents keeps them ("$12.50"). Ledgers,
	 * receipts and messages keep {@see self::format()}.
	 *
	 * @param float       $amount   The amount to format.
	 * @param string      $currency ISO 4217 currency code, e.g. 'USD'.
	 * @param string|null $locale   WordPress locale; null = the current one.
	 */
	public static function format_short( float $amount, string $currency = 'USD', ?string $locale = null ): string {
		if ( abs( round( $amount, 2 ) - round( $amount ) ) >= 0.005 ) {
			return self::format( $amount, $currency, $locale );
		}

		$amount   = round( $amount );
		$currency = strtoupper( '' !== trim( $currency ) ? trim( $currency ) : 'USD' );
		$locale   = null !== $locale && '' !== $locale ? $locale : self::locale();

		if ( self::is_english( $locale ) ) {
			return self::format_legacy( $amount, $currency, 0 );
		}

		$formatter = self::formatter( $locale, $currency, 0 );
		if ( $formatter instanceof \NumberFormatter ) {
			$out = $formatter->format( $amount );
			if ( is_string( $out ) && '' !== $out ) {
				return $out;
			}
		}

		return self::format_fallback( $amount, $currency, $locale, 0 );
	}

	/**
	 * Clears the formatter cache (tests switch locale mid-run).
	 */
	public static function reset_for_tests(): void {
		self::$formatters = [];
	}

	/**
	 * The pre-1.253.0 formatter, kept for English: symbol first, sign outside
	 * it, '.' decimals and ',' grouping.
	 */
	private static function format_legacy( float $amount, string $currency, int $decimals = 2 ): string {
		$symbol = self::SYMBOLS[ $currency ] ?? '';

		// Render the sign outside the symbol so refunds read '-$5.00'
		// rather than '$-5.00'.
		$sign      = $amount < 0 ? '-' : '';
		$formatted = number_format( abs( $amount ), $decimals );

		if ( '' !== $symbol ) {
			return $sign . $symbol . $formatted;
		}

		// Unknown currency: prefix the ISO code so the amount is never
		// ambiguous (e.g. 'JPY 12.00').
		return $sign . $currency . ' ' . $formatted;
	}

	/**
	 * Without intl: WordPress's decimal mark + grouping for the active
	 * language, and the symbol on the side the language puts it.
	 */
	private static function format_fallback( float $amount, string $currency, string $locale, int $decimals = 2 ): string {
		$sign   = $amount < 0 ? '-' : '';
		$number = function_exists( 'number_format_i18n' )
			? (string) number_format_i18n( abs( $amount ), $decimals )
			: number_format( abs( $amount ), $decimals );
		$symbol = self::SYMBOLS[ $currency ] ?? $currency;
		$nbsp   = "\u{00A0}";

		$lang = strtolower( (string) strtok( $locale, '_' ) );
		if ( in_array( $locale, self::SYMBOL_FIRST_SPACED, true ) || in_array( $lang, self::SYMBOL_FIRST_SPACED, true ) ) {
			return $sign . $symbol . $nbsp . $number;
		}
		if ( in_array( $lang, self::SYMBOL_AFTER, true ) || ! isset( self::SYMBOLS[ $currency ] ) ) {
			return $sign . $number . $nbsp . $symbol;
		}
		return $sign . $symbol . $number;
	}

	/**
	 * An ICU currency formatter for the locale, printing the studio's symbol
	 * with two decimals (or `$decimals`); false when intl is missing or
	 * refuses the locale.
	 *
	 * @return \NumberFormatter|false
	 */
	private static function formatter( string $locale, string $currency, int $decimals = 2 ) {
		$key = $locale . '|' . $currency . '|' . $decimals;
		if ( array_key_exists( $key, self::$formatters ) ) {
			return self::$formatters[ $key ];
		}
		if ( ! class_exists( '\NumberFormatter' ) ) {
			self::$formatters[ $key ] = false;
			return false;
		}

		try {
			$formatter = new \NumberFormatter( str_replace( '-', '_', self::bcp47( $locale ) ), \NumberFormatter::CURRENCY );
			$formatter->setTextAttribute( \NumberFormatter::CURRENCY_CODE, $currency );
			$formatter->setSymbol( \NumberFormatter::CURRENCY_SYMBOL, self::SYMBOLS[ $currency ] ?? $currency );
			$formatter->setAttribute( \NumberFormatter::MIN_FRACTION_DIGITS, $decimals );
			$formatter->setAttribute( \NumberFormatter::MAX_FRACTION_DIGITS, $decimals );
		} catch ( \Throwable ) {
			$formatter = false;
		}

		self::$formatters[ $key ] = $formatter;
		return $formatter;
	}

	/**
	 * English locales ('en', 'en_US', 'en_GB' …) keep the legacy shape.
	 */
	private static function is_english( string $locale ): bool {
		$locale = strtolower( $locale );
		return 'en' === $locale || str_starts_with( $locale, 'en_' ) || str_starts_with( $locale, 'en-' );
	}
}
