<?php
/**
 * RateLimiter — a tiny per-IP sliding-window throttle backed by transients.
 *
 * Extracted as the canonical form of the inline pattern AuthController has used
 * for login / register / password-reset (per-IP transient counter, fixed
 * window). Public, unauthenticated POST endpoints (booking, appointment, the
 * waitlist-join that shares the booking endpoint) use it as a flood guard that
 * complements the honeypot: the honeypot stops dumb bots cheaply, the rate
 * limit caps a determined flood regardless of honeypot evasion.
 *
 * Generous by design — a real member booking a week of classes in one sitting
 * must never trip it; only automated floods (hundreds/min) should.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class RateLimiter {

	/**
	 * Record a hit for `$bucket` from the caller's IP and report whether the
	 * window's allowance is already spent.
	 *
	 * Returns true (and does NOT increment further) when the IP has already
	 * reached `$max` hits inside the current window — the caller should reject.
	 * Otherwise increments the counter and returns false.
	 *
	 * @param string $bucket      Logical action name (e.g. 'booking', 'appointment').
	 * @param int    $max         Allowed hits per window.
	 * @param int    $window_secs Window length in seconds.
	 */
	public static function exceeded( string $bucket, int $max, int $window_secs ): bool {
		$key      = self::key( $bucket );
		$attempts = (int) get_transient( $key );

		if ( $attempts >= $max ) {
			return true;
		}

		set_transient( $key, $attempts + 1, $window_secs );
		return false;
	}

	/**
	 * Whether the caller's IP has already spent `$max` hits in `$bucket` —
	 * WITHOUT recording one. For "count only the failures" guards: check
	 * reached() first, and call exceeded() only when an attempt fails.
	 */
	public static function reached( string $bucket, int $max ): bool {
		return (int) get_transient( self::key( $bucket ) ) >= $max;
	}

	/**
	 * Clear the counter for a bucket + the current IP (e.g. after a successful,
	 * legitimate action where future attempts should start fresh).
	 */
	public static function clear( string $bucket ): void {
		delete_transient( self::key( $bucket ) );
	}

	/**
	 * Transient key — bucketed + per-IP (hashed, so no raw IP lands in options).
	 */
	private static function key( string $bucket ): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		return 'gather_grove_rl_' . $bucket . '_' . md5( $ip );
	}
}
