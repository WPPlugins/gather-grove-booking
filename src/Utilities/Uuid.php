<?php
/**
 * Uuid — single source of truth for generating + validating UUID handles.
 *
 * The Session D alignment work (per gap report) adds a
 * `uuid CHAR(36) NOT NULL UNIQUE` column to every externally-exposed
 * Booking table (sessions, bookings, clients, client_packages,
 * transactions, promo_codes, waiver_signatures, waitlist). UUIDs are
 * the canonical public handle in URLs, emails, and REST responses;
 * auto-increment IDs become an internal-only join key per
 * ecosystem-conventions.md §4.
 *
 * Why this thin wrapper over a direct wp_generate_uuid4() call at
 * every INSERT site:
 *
 *   - **Tests can swap implementation.** Production uses
 *     wp_generate_uuid4(); unit tests can deterministically inject
 *     fixed values without needing the WP harness.
 *   - **Validation lives next to generation.** Resolvers throughout
 *     the codebase (Session::resolve_handle, Booking::resolve_handle,
 *     etc.) ask Uuid::looks_like() to disambiguate "is this an int id
 *     or a uuid string?" — one check, one regex.
 *   - **Single grep target.** Every UUID-aware site references this
 *     class; finding them in the future is straightforward.
 *
 * UUIDs follow RFC 4122 v4 format: 32 hex characters in 5 groups
 * separated by dashes, total 36 characters. Stored as CHAR(36) (not
 * BINARY(16)) so SQL is human-readable in logs and DBT-style
 * queries — the storage overhead is negligible at Booking's scale.
 *
 * @package GatherGrove\Booking\Utilities
 * @since   0.7.78-beta
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class Uuid {

	/**
	 * Length of an RFC 4122 v4 UUID string (32 hex + 4 dashes).
	 */
	public const LENGTH = 36;

	/**
	 * Strict RFC 4122 v4 UUID pattern.
	 *
	 * Note the `4` in position 14 (version) and the [89ab] in position
	 * 19 (variant). wp_generate_uuid4() emits exactly this shape; using
	 * the strict form lets `looks_like()` reject lookalike strings that
	 * happen to be 36 hex+dash chars but don't follow v4 semantics.
	 */
	private const V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

	/**
	 * Generates a fresh RFC 4122 v4 UUID.
	 *
	 * Delegates to wp_generate_uuid4() so we inherit WP's cryptographic
	 * randomness source (random_bytes when available, openssl_random_pseudo_bytes
	 * fallback, mt_rand() as last resort).
	 */
	public static function generate(): string {
		return wp_generate_uuid4();
	}

	/**
	 * Returns true if $value is shaped like an RFC 4122 v4 UUID.
	 *
	 * Used by resolve_handle() helpers to disambiguate "is this an int
	 * id or a uuid string?" — callers should not match against
	 * is_numeric() because a bare 12345 is a valid int id, never a uuid.
	 *
	 * @param mixed $value Anything castable to string. Non-strings
	 *                     return false without coercion.
	 */
	public static function looks_like( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		if ( strlen( $value ) !== self::LENGTH ) {
			return false;
		}

		return (bool) preg_match( self::V4_PATTERN, $value );
	}

	/**
	 * Renders a uuid as a short, human-readable confirmation reference.
	 *
	 * Customer-facing surfaces used to print the raw auto-increment id
	 * ("Reference #1"), which reads as placeholder text on a young install
	 * and leaks how much business the studio has done on an older one.
	 * This derives a stable code from the row's existing uuid instead — no
	 * new column, no sequence to maintain, and it stays unique because the
	 * uuid is.
	 *
	 * Takes the first 8 hex characters and splits them into two groups
	 * ("3f9a-21c4" → "3F9A-21C4"), which is short enough to read down a
	 * phone and long enough that a studio can search on it. Deliberately
	 * NOT a checksum or an invoice-style sequence — an appointment
	 * reference only has to be quotable and findable, and
	 * `invoice.number_sequence` already owns the case where a number
	 * carries legal/accounting weight.
	 *
	 * ⚠️ Presentation only. Never resolve a booking FROM this value — it is
	 * a truncation, so it is not guaranteed collision-free the way the full
	 * uuid is. `Model::resolve_handle()` (rule 143) stays the only lookup
	 * path.
	 *
	 * @param string $uuid Full v4 uuid. Anything else returns ''.
	 * @return string Formatted reference, or '' when $uuid is unusable —
	 *                callers decide what to show when there is no handle.
	 */
	public static function to_reference( string $uuid ): string {
		if ( ! self::looks_like( $uuid ) ) {
			return '';
		}

		$hex = substr( $uuid, 0, 4 ) . '-' . substr( $uuid, 4, 4 );

		return strtoupper( $hex );
	}
}
