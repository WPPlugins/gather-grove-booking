<?php
/**
 * Client-IP resolution for rate limiting and abuse controls.
 *
 * @package GatherGrove\Core\Support
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the caller's IP for a rate-limit bucket key.
 *
 * The default is `REMOTE_ADDR` — the one value a client cannot spoof, because
 * the web server sets it from the actual TCP connection. Forwarded headers
 * (`X-Forwarded-For`, `CF-Connecting-IP`, …) ARE client-spoofable, so they are
 * trusted ONLY when the site operator declares a trusted reverse proxy / CDN
 * sits in front of the app, via the {@see self::TRUSTED_PROXY_FILTER} filter.
 *
 * This is the shared fix for the ecosystem-wide "rate limiter keys on
 * REMOTE_ADDR only" gap: correct for a direct-served site, but behind a CDN it
 * collapses every visitor onto the edge IP — one shared bucket, so legitimate
 * users trip each other's limits and a single attacker IP is indistinguishable
 * from the crowd. Setting the filter restores per-visitor buckets WITHOUT
 * opening a spoofing hole, because the operator has asserted the proxy is real.
 * Consumers swap `$_SERVER['REMOTE_ADDR']` for `ClientIp::bucket()` in their
 * rate limiters.
 */
final class ClientIp {

	/**
	 * Filter naming the `$_SERVER` key that carries the real client IP when a
	 * TRUSTED proxy sits in front (e.g. `'HTTP_CF_CONNECTING_IP'` or
	 * `'HTTP_X_FORWARDED_FOR'`). Default `''` — trust nothing, use REMOTE_ADDR.
	 */
	public const TRUSTED_PROXY_FILTER = 'gather_grove/trusted_proxy_header';

	/**
	 * The caller's IP, or `''` when none is resolvable.
	 */
	public static function resolve(): string {
		$remote = self::valid_ip( isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : '' );

		/**
		 * The `$_SERVER` key of the header to trust for the real client IP when
		 * a trusted reverse proxy / CDN fronts the app. Only set this when such
		 * a proxy is guaranteed — the header is otherwise client-spoofable.
		 *
		 * @param string $header The `$_SERVER` key to read, or `''` to disable.
		 */
		$header = (string) apply_filters( self::TRUSTED_PROXY_FILTER, '' );
		if ( '' === $header || ! isset( $_SERVER[ $header ] ) ) {
			return $remote;
		}

		// X-Forwarded-For is a "client, proxy1, proxy2" list, and every entry
		// but the LAST was written by whoever sent the request — a client can
		// put anything it likes on the left. The rightmost entry is the one the
		// trusted proxy itself appended: the address that actually connected
		// to it. Taking the leftmost would let a caller rotate a fake IP
		// through every rate limiter keyed on bucket(). A single-value header
		// (CF-Connecting-IP) has just one entry, so rightmost is that one.
		$forwarded = explode( ',', (string) wp_unslash( $_SERVER[ $header ] ) );
		$candidate = self::valid_ip( (string) end( $forwarded ) );

		return '' !== $candidate ? $candidate : $remote;
	}

	/**
	 * A stable hash of the resolved IP, suitable for a rate-limit bucket key.
	 * Never the raw IP, so PII stays out of transient keys and logs.
	 */
	public static function bucket(): string {
		return md5( self::resolve() );
	}

	private static function valid_ip( string $value ): string {
		$value = trim( $value );
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}
}
