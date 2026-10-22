<?php
/**
 * Centralised settings access layer (Booking).
 *
 * Thin delegator over the shared core facade
 * {@see \GatherGrove\Core\Settings\SettingsManager}. The storage model, dot
 * notation, per-group caching, and default-resolution all live in core now
 * (Foundation Kit, core 0.18.0); Booking keeps this class as the stable static
 * entry point its ~300 call sites already use, plus its own domain defaults.
 *
 * All plugin code must go through this class — never call get_option() or
 * update_option() directly.
 *
 * Settings are keyed with dot notation: 'group.key'
 * Each group maps to a single wp_options row named 'gather_grove_{group}'.
 *
 * Usage:
 *   SettingsManager::get( 'booking.cancellation_window_hours' );         // with no default
 *   SettingsManager::get( 'general.currency', 'USD' );                   // with default
 *   SettingsManager::set( 'branding.studio_name', 'Sunrise Yoga Studio' );
 *
 * @package GatherGrove\Booking\Admin\Settings
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

use GatherGrove\Core\Settings\SettingsManager as CoreSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Booking's static settings entry point — a thin delegator over the prefix-bound
 * core settings facade, preserving the historical get()/set() API and defaults.
 */
final class SettingsManager {

	/**
	 * The option-name prefix this plugin's settings live under.
	 */
	private const PREFIX = 'gather_grove';

	/**
	 * Defaults applied when a stored value is missing, keyed by full dot key.
	 *
	 * Seeded onto the bound core instance via set_defaults().
	 *
	 * @var array<string, mixed>
	 */
	private static array $defaults = array(
		'general.currency'                     => 'USD',
		// general.date_format / general.time_format have NO static default
		// (1.253.0, CS-12): a studio that never chose one follows WordPress's
		// own Date Format / Time Format — see WP_FORMAT_FALLBACKS.
		'general.duration_display'             => 'auto',
		'general.demo_nightly_cleanup'         => 'off',
		'general.magic_login'                  => 'members',
		// Front Desk Phase 3: the view the screen opens on ('week' | 'today').
		'general.front_desk_default_view'      => 'week',
		'booking.cancellation_window_hours'    => 24,
		'booking.cancel_refund_to'             => 'credit',
		// Rule 184: late cancels get nothing back unless a fee (1–99) is set.
		'booking.late_cancel_fee_percent'      => 0,
		'booking.registration_close_value'     => 0,
		'booking.registration_close_unit'      => 'hours',
		'booking.waitlist_accept_window_hours' => 12,
		'booking.guest_booking_enabled'        => true,
		'booking.session_horizon_days'         => 180,
		'booking.instructor_walk_in_mode'      => 'auto',
		'booking.application_fallback'         => 'block',
		'notifications.reminder_hours_before'  => 24,
		// ⚠ A different thing from the line above, and worth the two seconds it
		// takes to see why: `reminder_hours_before` is the EMAIL reminder,
		// dispatched twice daily. This is the BELL — five-minutely, and from
		// there a member's phone. Same event, two channels, two lead times a
		// studio may reasonably want set differently: an email the night
		// before, a nudge an hour ahead. 0 turns the bell one off.
		'booking.reminder_lead_minutes'        => 60,
		// Alt payment methods (docs/alt-payment-methods-spec.md §2, §6): the
		// unpaid-seat release is OFF, and 24 hours once a studio turns it on.
		'payments.alt_release_enabled'         => '0',
		'payments.alt_release_hours'           => 24,
		'payments.alt_in_person_enabled'       => '0',
		// Household payer billing (docs/household-payer-billing-spec.md
		// §3.2, 1.240.0): a child with their own login is billed to the
		// household payer for NEW memberships unless the studio turns it off.
		'payments.bill_household_children_to_payer' => '1',
		'general.invoice_expiry_days'          => 30,
		// Space rentals (rule 232): an approved rental holds the room this
		// many hours for payment (never past its start), and a request must
		// be at least this many hours ahead. Edited on Rental Requests.
		'rentals.hold_hours'                   => 72,
		'rentals.lead_hours'                   => 24,
		// Waiver reminders (1.188.0): the daily sweep that emails a signing
		// link to clients booked in the next N days without a valid waiver.
		'general.waiver_auto_reminders'        => '1',
		'general.waiver_reminder_days_ahead'   => 7,
		'invoice.number_sequence'              => '0',
		// Monthly instructor hours report (1.189.0): on unless the studio
		// turns it off under Settings → Notifications.
		'notifications.monthly_instructor_report' => '1',
		// Account updates (rule 187): each on unless the studio turns it off.
		'notifications.booking_late_cancelled' => '1',
		'notifications.refund_issued'          => '1',
		'notifications.credit_adjusted'        => '1',
		'notifications.sessions_adjusted'      => '1',
		'notifications.invoice_voided'         => '1',
		// "Keep me posted" on guest checkouts (CheckoutConsent): the box
		// starts ticked, and ticking it joins the Pulse list "Newsletter".
		'notifications.checkout_optin_default' => '1',
		'notifications.checkout_optin_tag'     => 'Newsletter',
	);

	/**
	 * Keys that fall back to a WordPress option, then a last-resort format,
	 * when the studio never saved a value of its own (1.253.0, CS-12). Before
	 * this, Booking said "F j, Y" / "g:i a" on every site that had not visited
	 * its General settings — "October 20, 2026 7:00 pm" on an Italian site
	 * whose WordPress says "20 ottobre 2026 19:00". A saved value (even one
	 * equal to the old default) is the studio's and always wins.
	 *
	 * @var array<string, array{0:string, 1:string}>
	 */
	private const WP_FORMAT_FALLBACKS = [
		'general.date_format' => [ 'date_format', 'F j, Y' ],
		'general.time_format' => [ 'time_format', 'g:i a' ],
	];

	/**
	 * The defaults-seeded core instance bound to Booking's option prefix.
	 *
	 * @var CoreSettings|null
	 */
	private static ?CoreSettings $core = null;

	/**
	 * Retrieves a setting value.
	 *
	 * @param string $key     Dot-notation key, e.g. 'booking.cancellation_window_hours'.
	 * @param mixed  $default Returned when neither a stored value nor a built-in
	 *                        default exists.
	 * @return mixed
	 */
	public static function get( string $key, mixed $default = null ): mixed {
		if ( isset( self::WP_FORMAT_FALLBACKS[ $key ] ) ) {
			$value = self::core()->get( $key, null );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return $value;
			}
			[ $wp_option, $last_resort ] = self::WP_FORMAT_FALLBACKS[ $key ];
			$wp_value = function_exists( 'get_option' ) ? (string) get_option( $wp_option, '' ) : '';
			return '' !== trim( $wp_value ) ? $wp_value : $last_resort;
		}
		return self::core()->get( $key, $default );
	}

	/**
	 * Persists a setting value.
	 *
	 * @param string $key   Dot-notation key.
	 * @param mixed  $value Value to store.
	 */
	public static function set( string $key, mixed $value ): void {
		self::core()->set( $key, $value );
	}

	/**
	 * Replaces a whole group option (`gather_grove_{group}`) in one write and
	 * refreshes the per-request cache, so a read later in the same request
	 * sees it. The write path for nested values (rule 180): read the whole
	 * option, change it, hand the whole thing back here — never set() a
	 * dotted key, which stores a FLAT key the settings screens cannot see.
	 *
	 * @param string               $group  Group name, e.g. 'email'.
	 * @param array<string, mixed> $values The complete option value.
	 */
	public static function replace_group( string $group, array $values ): void {
		self::core()->replace_group( $group, $values );
	}

	/**
	 * Folds stray FLAT dotted keys (what set() of a dotted key stores, e.g.
	 * `templates.reminder.subject`) into the nested shape and removes them.
	 * A flat key is what get() reads first, so it is the value in force: it
	 * wins over the nested one it shadowed, and nothing a member sees today
	 * changes. Used before every whole-option write (rule 180).
	 *
	 * @param array<string, mixed> $option A whole group option.
	 * @return array<string, mixed>
	 */
	public static function fold_flat_keys( array $option ): array {
		foreach ( array_keys( $option ) as $key ) {
			if ( ! is_string( $key ) || ! str_contains( $key, '.' ) ) {
				continue;
			}
			$value = $option[ $key ];
			unset( $option[ $key ] );

			$node     = &$option;
			$segments = explode( '.', $key );
			$last     = array_pop( $segments );
			foreach ( $segments as $segment ) {
				if ( ! isset( $node[ $segment ] ) || ! is_array( $node[ $segment ] ) ) {
					$node[ $segment ] = [];
				}
				$node = &$node[ $segment ];
			}
			$node[ $last ] = $value;
			unset( $node );
		}
		return $option;
	}

	/**
	 * The core settings facade bound to Booking's prefix + domain defaults.
	 *
	 * @return CoreSettings
	 */
	private static function core(): CoreSettings {
		if ( null === self::$core ) {
			self::$core = CoreSettings::for( self::PREFIX )->set_defaults( self::$defaults );
		}

		return self::$core;
	}
}
