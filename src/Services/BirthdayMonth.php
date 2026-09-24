<?php
/**
 * Birthday month — the one place that knows how a client's birthday month
 * is derived and whether the studio greets by day or by month.
 *
 * A client's month can come from three columns: `birth_month` (1.178.0,
 * written by the month-only profile field and kept in step with every full
 * date write), `birthday` (profile / admin / REST) and `date_of_birth` (the
 * base column dependents and migrations fill). EFFECTIVE_MONTH_SQL is the
 * only definition any reader may use — a reader that picks one column
 * silently drops the clients who only have another, which is exactly the
 * bug the day-based sweep shipped with before 1.68.0.
 *
 * Spec: docs/birthday-month-spec.md.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class BirthdayMonth {

	public const MODE_DAY   = 'day';
	public const MODE_MONTH = 'month';

	/**
	 * The client's birthday month, 1–12, or NULL when none is on file.
	 * Unqualified column names: callers select FROM gg_clients directly.
	 * Queries spell this out as a literal (so prepare() sees one string);
	 * BirthdayMonthEffectiveSqlParityTest pins every copy to this one.
	 */
	public const EFFECTIVE_MONTH_SQL = 'COALESCE( birth_month, MONTH( COALESCE( birthday, date_of_birth ) ) )';

	/**
	 * How the birthday greeting is timed: on the day, or at the start of
	 * the birthday month. Anything unrecognised reads as the default.
	 */
	public static function mode(): string {
		$stored = (string) SettingsManager::get(
			'automations.' . AutomationType::BIRTHDAY_GREETING . '.timing',
			self::MODE_DAY
		);
		return self::MODE_MONTH === $stored ? self::MODE_MONTH : self::MODE_DAY;
	}

	public static function is_month_mode(): bool {
		return self::MODE_MONTH === self::mode();
	}

	/**
	 * Normalises a submitted month to 1–12, or NULL for "not set" / junk.
	 */
	public static function sanitize( mixed $value ): ?int {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
			return null;
		}
		$month = (int) $value;
		return ( $month >= 1 && $month <= 12 ) ? $month : null;
	}

	/**
	 * The month of a Y-m-d date, or NULL when the date is empty / malformed.
	 * Every full-date write passes through here so birth_month never
	 * disagrees with the date beside it.
	 */
	public static function from_date( string $date ): ?int {
		if ( ! preg_match( '/^\d{4}-(\d{2})-\d{2}$/', $date, $m ) ) {
			return null;
		}
		return self::sanitize( $m[1] );
	}

	/**
	 * Localised month name ("September"), or '' for an invalid month.
	 */
	public static function name( int $month ): string {
		if ( $month < 1 || $month > 12 ) {
			return '';
		}
		global $wp_locale;
		if ( is_object( $wp_locale ) && method_exists( $wp_locale, 'get_month' ) ) {
			return (string) $wp_locale->get_month( $month );
		}
		return gmdate( 'F', gmmktime( 0, 0, 0, $month, 15, 2000 ) );
	}

	/**
	 * Month choices for a select, 1 => "January" … 12 => "December".
	 *
	 * @return array<int, string>
	 */
	public static function options(): array {
		$out = [];
		for ( $m = 1; $m <= 12; $m++ ) {
			$out[ $m ] = self::name( $m );
		}
		return $out;
	}

	/**
	 * The studio's current month, 1–12.
	 */
	public static function current_month(): int {
		return (int) DateTimeHelper::site_local_date( 'n' );
	}

	/**
	 * A client's effective birthday month by gg_clients.id, or NULL.
	 */
	public static function for_client( int $client_id ): ?int {
		if ( $client_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE( birth_month, MONTH( COALESCE( birthday, date_of_birth ) ) ) FROM %i WHERE id = %d',
				DbTables::clients(),
				$client_id
			)
		);
		return self::sanitize( $value );
	}
}
