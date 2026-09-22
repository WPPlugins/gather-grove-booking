<?php
/**
 * Writes prefixed log entries to the WordPress debug log.
 *
 * Thin delegator over the shared `GatherGrove\Core\Support\Logger` (core 0.16.0).
 * The logic — four levels, the gating policy, `[Gather Grove]` prefix formatting,
 * the `error_log()` sink — lives in core now; this keeps Booking's call sites
 * (`Logger::error( … )`, ~static, throughout the plugin) unchanged. Removable at
 * a future major in favour of calling the core Logger directly.
 *
 * NOTE the gating policy moved with the logic: error + warning are now always
 * emitted (so failures reach the production log), info + debug emit only under
 * WP_DEBUG — previously every level was gated on WP_DEBUG_LOG.
 *
 * Usage:
 *   Logger::error(   'Booking failed', [ 'session_id' => 42, 'error' => $e->getMessage() ] );
 *   Logger::warning( 'Duplicate module id', [ 'id' => 'booking' ] );
 *   Logger::info(    'Session generated', [ 'session_id' => 99 ] );
 *   Logger::debug(   'Capacity check', [ 'seats_taken' => 3, 'capacity' => 10 ] );
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

use GatherGrove\Core\Support\Logger as CoreLogger;

defined( 'ABSPATH' ) || exit;

final class Logger {

	/**
	 * Channel label — preserves Booking's historical `[Gather Grove]` log prefix.
	 */
	private const CHANNEL = 'Gather Grove';

	/**
	 * Logs an error-level message. Always emitted.
	 *
	 * @param string               $message Human-readable description.
	 * @param array<string, mixed> $context Optional structured data.
	 */
	public static function error( string $message, array $context = [] ): void {
		CoreLogger::error( $message, $context, self::CHANNEL );
	}

	/**
	 * Logs a warning-level message. Always emitted.
	 *
	 * @param string               $message Human-readable description.
	 * @param array<string, mixed> $context Optional structured data.
	 */
	public static function warning( string $message, array $context = [] ): void {
		CoreLogger::warning( $message, $context, self::CHANNEL );
	}

	/**
	 * Logs an info-level message. Emitted only under WP_DEBUG.
	 *
	 * @param string               $message Human-readable description.
	 * @param array<string, mixed> $context Optional structured data.
	 */
	public static function info( string $message, array $context = [] ): void {
		CoreLogger::info( $message, $context, self::CHANNEL );
	}

	/**
	 * Logs a debug-level message. Emitted only under WP_DEBUG.
	 *
	 * @param string               $message Human-readable description.
	 * @param array<string, mixed> $context Optional structured data.
	 */
	public static function debug( string $message, array $context = [] ): void {
		CoreLogger::debug( $message, $context, self::CHANNEL );
	}
}
