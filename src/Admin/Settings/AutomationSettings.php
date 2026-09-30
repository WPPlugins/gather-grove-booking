<?php
/**
 * Registers the automation-trigger config option group + sanitize callback.
 *
 * Storage shape inside `gather_grove_automations`:
 *   [ '{automation_type}' => [ 'enabled' => bool, 'delay' => int|string ], ... ]
 *
 * SettingsManager keys (rule 3 — never read get_option directly):
 *   automations.{type}.enabled
 *   automations.{type}.delay
 *   automations.birthday_greeting.timing   ('day' | 'month', 1.178.0)
 *   automations.class_under_enrolled_alert.{lead_days|notify_instructors|
 *     only_with_minimum|min_bookings}      (1.209.0, rule 179 — see
 *     Services\LowSignups; lead_days is clamped 1–60)
 *
 * The Automated sub-tab in SettingsPage renders the form against this
 * option. Subject and body still live in `gather_grove_email.templates.{type}`
 * — this class only owns the trigger-side knobs (enabled, delay,
 * thresholds). Keeps content vs. trigger config in two separate option
 * groups so saving one does not stomp the other.
 *
 * Phase 1.1: registers + sanitizes. Phase 1.5+: more `extras` keys per type
 * (capacity %, min bookings, milestone counts, etc.) flow through the
 * sanitizer's whitelist.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Automations\AutomationType;

final class AutomationSettings {

	public const OPTION_NAME = 'gather_grove_automations';
	public const PAGE_SLUG   = 'gg-booking-settings-automations';

	/**
	 * Registers the admin_init hook. Called by Admin::boot_settings().
	 */
	public function init(): void {
		add_action( 'admin_init', [ $this, 'register' ] );
	}

	public function register(): void {
		register_setting(
			self::OPTION_NAME,
			self::OPTION_NAME,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_options' ],
				'default'           => [],
			]
		);
	}

	/**
	 * Sanitizes the submitted form. Validates each automation_type against
	 * the registry and clamps per-type values to safe ranges.
	 *
	 * @param mixed $input
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function sanitize_options( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$valid = AutomationType::keys();
		$clean = [];

		// Carry-over (rule 180): a type the input does not carry keeps its
		// stored row, and a posted row without `enabled` keeps the stored
		// switch — so a write that names one type (AutomationSwitch is a
		// whole-option write, but any other writer may not be) never resets
		// the others to their defaults.
		$stored = get_option( self::OPTION_NAME, [] );
		$stored = is_array( $stored ) ? $stored : [];

		foreach ( $input as $type => $entry ) {
			$type = (string) $type;

			if ( ! in_array( $type, $valid, true ) ) {
				continue;
			}
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$row = [];

			// Enabled — checkbox semantics: present + truthy → '1', absent → '0'.
			// The form always posts a hidden 0 before the checkbox; when the
			// key is missing altogether, the stored switch is kept.
			if ( array_key_exists( 'enabled', $entry ) ) {
				$row['enabled'] = $this->to_int_bool( $entry['enabled'] );
			} elseif ( is_array( $stored[ $type ] ?? null ) && array_key_exists( 'enabled', $stored[ $type ] ) ) {
				$row['enabled'] = $this->to_int_bool( $stored[ $type ]['enabled'] );
			}

			// Delay — accept any non-negative integer up to 10 years in days.
			// Per-type units are documented in AutomationConfig::DEFAULT_VALUES;
			// we don't enforce the unit here (the UI does), only the magnitude.
			if ( isset( $entry['delay'] ) && '' !== $entry['delay'] && is_numeric( $entry['delay'] ) ) {
				$delay = (int) $entry['delay'];
				if ( $delay < 0 ) {
					$delay = 0;
				}
				if ( $delay > 3650 ) {
					$delay = 3650;
				}
				$row['delay'] = $delay;
			}

			// Type-specific extras — whitelist a few known keys. Future
			// per-type fields land here as the senders ship.
			$extras_whitelist = [
				'min_bookings',
				'after_count',
				'capacity_threshold',
				// Low sign-ups alert (1.209.0, rule 179): lead time in days
				// before the session, and two on/off switches (hidden 0 +
				// checkbox 1, so both states arrive numeric).
				'lead_days',
				'notify_instructors',
				'only_with_minimum',
			];
			foreach ( $extras_whitelist as $extra_key ) {
				if ( isset( $entry[ $extra_key ] ) && '' !== $entry[ $extra_key ] && is_numeric( $entry[ $extra_key ] ) ) {
					$row[ $extra_key ] = (int) $entry[ $extra_key ];
				}
			}
			if ( isset( $row['lead_days'] ) ) {
				$row['lead_days'] = max( 1, min( \GatherGrove\Booking\Services\LowSignups::MAX_LEAD_DAYS, $row['lead_days'] ) );
			}
			foreach ( [ 'notify_instructors', 'only_with_minimum' ] as $flag ) {
				if ( isset( $row[ $flag ] ) ) {
					$row[ $flag ] = $row[ $flag ] > 0 ? 1 : 0;
				}
			}

			// Birthday greeting timing (1.178.0): on the day, or at the start
			// of the birthday month. Whitelisted; anything else is dropped so
			// BirthdayMonth::mode() falls back to the default.
			if ( isset( $entry['timing'] ) && in_array( $entry['timing'], [ 'day', 'month' ], true ) ) {
				$row['timing'] = (string) $entry['timing'];
			}

			if ( ! empty( $row ) ) {
				$clean[ $type ] = $row;
			}
		}

		foreach ( $stored as $type => $row ) {
			if ( is_string( $type ) && in_array( $type, $valid, true ) && ! array_key_exists( $type, $input ) && is_array( $row ) && [] !== $row ) {
				$clean[ $type ] = $row;
			}
		}

		return $clean;
	}

	private function to_int_bool( mixed $value ): int {
		if ( is_bool( $value ) ) {
			return $value ? 1 : 0;
		}
		if ( is_numeric( $value ) ) {
			return (int) $value > 0 ? 1 : 0;
		}
		$value = strtolower( trim( (string) $value ) );
		return in_array( $value, [ '1', 'true', 'yes', 'on' ], true ) ? 1 : 0;
	}
}
