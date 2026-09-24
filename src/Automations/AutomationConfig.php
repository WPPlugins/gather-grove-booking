<?php
/**
 * Configuration resolver for automation behaviour at dispatch time.
 *
 * Resolution precedence (per spec):
 *   1. Per-class post meta on the resolved class (only when class_id is
 *      provided AND the type is per_class-eligible).
 *   2. Global setting in SettingsManager under notifications.automated.{type}.
 *   3. Hard-coded defaults from AutomationType / DEFAULT_DELAYS.
 *
 * The resolver returns a normalised array — callers never read settings or
 * post meta directly. This keeps the precedence rules in one place.
 *
 * Subject / body are intentionally NOT returned here. Email content lives
 * under email.templates.{type} (rule 56 — same accordion as every other
 * notification template) and is fetched at render time by the sender.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class AutomationConfig {

	/**
	 * Hard-coded default delay / threshold values per type.
	 *
	 * Units depend on the type:
	 *   - hours:   post_class_followup, pre_class_prep, pre_class_roster,
	 *              review_request, class_under_enrolled_alert
	 *   - days:    inactivity_winback, package_expiring_soon,
	 *              membership_renewal_reminder, comeback_welcome
	 *   - minutes: (none currently)
	 *   - count:   class_full_alert (capacity %), milestone_class_count
	 *              (uses fixed milestones), class_under_enrolled_alert
	 *              (booking floor)
	 *
	 * Types not in this map have no delay control surfaced in the UI
	 * (e.g. immediate sends like session_changed).
	 */
	private const DEFAULT_VALUES = [
		AutomationType::POST_CLASS_FOLLOWUP         => [ 'delay' => 3,  'unit' => 'hours' ],
		AutomationType::FIRST_CLASS_FOLLOWUP        => [ 'delay' => 8,  'unit' => 'hours' ],
		AutomationType::INACTIVITY_WINBACK          => [ 'delay' => 45, 'unit' => 'days'  ],
		AutomationType::PACKAGE_EXPIRING_SOON       => [ 'delay' => 7,  'unit' => 'days'  ],
		AutomationType::MEMBERSHIP_RENEWAL_REMINDER => [ 'delay' => 7,  'unit' => 'days'  ],
		AutomationType::PRE_CLASS_PREP              => [ 'delay' => 48, 'unit' => 'hours' ],
		AutomationType::PRE_CLASS_ROSTER            => [ 'delay' => 60, 'unit' => 'minutes' ],
		AutomationType::CLASS_FULL_ALERT            => [ 'delay' => 80, 'unit' => 'percent' ],
		AutomationType::CLASS_UNDER_ENROLLED_ALERT  => [ 'delay' => 24, 'unit' => 'hours', 'min_bookings' => 3 ],
		AutomationType::COMEBACK_WELCOME            => [ 'delay' => 60, 'unit' => 'days'  ],
		AutomationType::REVIEW_REQUEST              => [ 'delay' => 4,  'unit' => 'hours', 'after_count' => 3 ],
		// Days BEFORE grace_until the ending-soon warning fires (spec §7a).
		// grace_expired and rate_check_in carry no delay: expiry fires AT
		// grace_until, and the check-in cadence is per-package meta
		// (gg_package_pwyw_review_months), not a global delay.
		AutomationType::MEMBERSHIP_GRACE_ENDING     => [ 'delay' => 3,  'unit' => 'days'  ],
	];

	/**
	 * Resolves the runtime config for an automation type, optionally scoped
	 * to a class for per-class overrides.
	 *
	 * @return array{
	 *   enabled: bool,
	 *   delay:   int|null,
	 *   unit:    string|null,
	 *   class:   string,
	 *   audience:string,
	 *   force_send: bool,
	 *   extras:  array<string, mixed>,
	 *   source:  array<string, string>,
	 * }
	 */
	public static function resolve( string $type, ?int $class_id = null ): array {
		$meta = AutomationType::get( $type );
		if ( null === $meta ) {
			return [
				'enabled'    => false,
				'delay'      => null,
				'unit'       => null,
				'class'      => 'marketing',
				'audience'   => 'client',
				'force_send' => false,
				'extras'     => [],
				'source'     => [ 'enabled' => 'unknown', 'delay' => 'unknown' ],
			];
		}

		$source  = [];
		$enabled = AutomationType::default_enabled( $type );
		$source['enabled'] = 'default';

		// Layer 2 — global setting.
		$global = SettingsManager::get( 'automations.' . $type . '.enabled', null );
		if ( null !== $global ) {
			$enabled            = self::to_bool( $global );
			$source['enabled']  = 'global';
		}

		$default_values = self::DEFAULT_VALUES[ $type ] ?? [];
		$delay          = $default_values['delay'] ?? null;
		$unit           = $default_values['unit']  ?? null;
		$source['delay'] = 'default';
		$extras          = $default_values;
		unset( $extras['delay'], $extras['unit'] );

		$global_delay = SettingsManager::get( 'automations.' . $type . '.delay', null );
		if ( null !== $global_delay && '' !== $global_delay ) {
			$delay           = (int) $global_delay;
			$source['delay'] = 'global';
		}

		// Type-specific extras (after_count, min_bookings, …) are saved under
		// the same group by AutomationSettings; read them here so a stored
		// value outranks the hard-coded default instead of being ignored.
		foreach ( array_keys( $extras ) as $extra_key ) {
			$global_extra = SettingsManager::get( 'automations.' . $type . '.' . $extra_key, null );
			if ( null !== $global_extra && '' !== $global_extra && is_numeric( $global_extra ) ) {
				$extras[ $extra_key ] = (int) $global_extra;
			}
		}

		// Layer 1 — per-class meta override (only for per_class-eligible
		// types and when a class_id is supplied).
		if ( $class_id && AutomationType::is_per_class( $type ) ) {
			$meta_enabled_key = 'gg_class_notif_' . $type . '_enabled';
			$meta_delay_key   = 'gg_class_notif_' . $type . '_delay';

			$meta_enabled = (string) get_post_meta( $class_id, $meta_enabled_key, true );
			if ( '1' === $meta_enabled ) {
				$enabled            = true;
				$source['enabled']  = 'class_override';
			} elseif ( '0' === $meta_enabled ) {
				$enabled            = false;
				$source['enabled']  = 'class_override';
			}

			$meta_delay = (string) get_post_meta( $class_id, $meta_delay_key, true );
			if ( '' !== $meta_delay && is_numeric( $meta_delay ) ) {
				$delay           = (int) $meta_delay;
				$source['delay'] = 'class_override';
			}
		}

		return [
			'enabled'    => $enabled,
			'delay'      => is_int( $delay ) ? $delay : null,
			'unit'       => is_string( $unit ) ? $unit : null,
			'class'      => (string) $meta['class'],
			'audience'   => (string) $meta['audience'],
			'force_send' => (bool) $meta['force_send'],
			'extras'     => $extras,
			'source'     => $source,
		];
	}

	/**
	 * Convenience accessor — returns true when the automation is enabled
	 * (globally or via per-class override). Wraps resolve() so callers do
	 * not have to destructure the return value.
	 */
	public static function is_enabled( string $type, ?int $class_id = null ): bool {
		return (bool) self::resolve( $type, $class_id )['enabled'];
	}

	/**
	 * Returns the resolved delay value for a type. Null when no delay
	 * concept applies (e.g. immediate sends).
	 */
	public static function delay( string $type, ?int $class_id = null ): ?int {
		$resolved = self::resolve( $type, $class_id );
		return $resolved['delay'];
	}

	private static function to_bool( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_numeric( $value ) ) {
			return (int) $value > 0;
		}
		$value = strtolower( trim( (string) $value ) );
		return in_array( $value, [ '1', 'true', 'yes', 'on' ], true );
	}
}
