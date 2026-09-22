<?php
/**
 * SubmissionStamp — a signed render-time timestamp for public form surfaces.
 *
 * The honeypot catches a bot that fills every input it sees. It does NOT catch
 * the more common case on a WordPress site: a bot that skips the HTML
 * altogether and POSTs straight at the REST route it found by walking
 * `/wp-json/`. Such a request simply never carries the decoy field, so a check
 * shaped "reject when the honeypot is non-empty" waves it through.
 *
 * This is the second half of that defence — proof the submission came from a
 * page we actually rendered, and that a human plausibly had time to fill it in.
 *
 * ⚠️ The stamp is SIGNED, unlike the sibling `gg_ts` field in Gather Grove
 * Forms. An unsigned timestamp is trivially forged — a bot posts a value from
 * ten minutes ago and clears the trap. Forms can afford that (its stamp is one
 * weighted signal inside `SpamGuard`'s aggregate score); an endpoint that
 * treats the trap as a hard reject cannot. Signing costs one `wp_hash()` and
 * makes the field unforgeable without the site's auth salt.
 *
 * Deliberately NOT a nonce. `wp_create_nonce()` is bound to the session + a
 * 24-hour tick, which is exactly what makes it fail behind a page cache — a
 * logged-out visitor served an 18-hour-old Varnish copy submits a nonce minted
 * for a different tick. This stamp is session-independent and only ever gets
 * MORE valid as it ages, so a stale cached page degrades to "no trap" rather
 * than "every submission rejected".
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class SubmissionStamp {

	/**
	 * Seconds a human plausibly needs between the form painting and a submit.
	 *
	 * Tuned low on purpose. The cost of a false positive here is a real
	 * customer told their booking failed for no visible reason, which is far
	 * worse than letting a patient bot through — the per-IP rate limit and the
	 * honeypot are the load-bearing controls. Two seconds only catches the
	 * instant-replay scripts.
	 */
	public const MIN_SECONDS = 3;

	/** Domain separator, so a stamp can't be lifted from another surface. */
	private const CONTEXT = 'gg_submission_stamp';

	/**
	 * Mints a stamp for embedding in a rendered form.
	 *
	 * @return string `<unix-ts>.<hmac>` — opaque to the client.
	 */
	public static function issue(): string {
		$ts = time();

		return $ts . '.' . self::sign( $ts );
	}

	/**
	 * Seconds elapsed since a stamp was issued.
	 *
	 * @param string $stamp Raw submitted value.
	 * @return int|null Elapsed seconds, or null when the stamp is missing,
	 *                  malformed, or fails signature verification. Callers MUST
	 *                  treat null as "no signal" and fall through to their other
	 *                  checks — never as "spam". A null here is what a page
	 *                  cached before this field existed looks like, and refusing
	 *                  those would break booking for every visitor holding a
	 *                  stale copy.
	 */
	public static function elapsed( string $stamp ): ?int {
		if ( ! str_contains( $stamp, '.' ) ) {
			return null;
		}

		[ $ts_raw, $hmac ] = explode( '.', $stamp, 2 );

		if ( ! ctype_digit( $ts_raw ) || '' === $hmac ) {
			return null;
		}

		$ts = (int) $ts_raw;

		if ( ! hash_equals( self::sign( $ts ), $hmac ) ) {
			return null;
		}

		$elapsed = time() - $ts;

		// A stamp from the future is a clock skew or a replay attempt; either
		// way we have no honest reading, so report no signal rather than a
		// negative one the caller would have to special-case.
		return $elapsed < 0 ? null : $elapsed;
	}

	private static function sign( int $ts ): string {
		return wp_hash( $ts . '|' . self::CONTEXT );
	}
}
