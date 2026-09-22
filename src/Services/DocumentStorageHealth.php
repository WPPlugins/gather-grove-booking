<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Answers one question honestly: can anyone on the internet fetch a stored
 * client document by URL?
 *
 * The plugin has always intended private storage — files live outside the
 * Media Library, `DocumentService::stream()` is meant to be the only way to
 * read one, and an `.htaccess` deny sits in the folder. On Apache that holds.
 * **On nginx `.htaccess` is inert**, and nginx is what most managed WordPress
 * hosting runs, so the intended control silently does nothing there.
 *
 * Rather than assume either way, this probes: it writes a canary file into the
 * real storage root and tries to fetch it over HTTP the way a stranger would.
 * A studio finds out from a status screen instead of from an incident.
 */
final class DocumentStorageHealth {

	private const CACHE_KEY = 'gather_grove_doc_storage_exposure';
	private const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	public const VERDICT_PROTECTED = 'protected';
	public const VERDICT_EXPOSED   = 'exposed';
	public const VERDICT_UNKNOWN   = 'unknown';

	/**
	 * @return array{
	 *   root: string,
	 *   inside_web_root: bool,
	 *   verdict: string,
	 *   probe_url: string,
	 *   http_code: int,
	 *   configurable: bool,
	 *   checked_at: string
	 * }
	 */
	public static function check( bool $force = false ): array {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$root   = DocumentService::get_configured_root();
		$inside = DocumentService::is_within_web_root( $root );

		$result = [
			'root'            => $root,
			'inside_web_root' => $inside,
			'verdict'         => self::VERDICT_UNKNOWN,
			'probe_url'       => '',
			'http_code'       => 0,
			'configurable'    => ! defined( 'GATHER_GROVE_PRIVATE_DIR' ),
			'checked_at'      => current_time( 'mysql', true ),
		];

		// Outside the web root there is no URL that could reach it. No probe
		// needed, and none possible.
		if ( ! $inside ) {
			$result['verdict'] = self::VERDICT_PROTECTED;
			set_transient( self::CACHE_KEY, $result, self::CACHE_TTL );
			return $result;
		}

		$url = self::url_for_path( $root );
		if ( '' === $url ) {
			set_transient( self::CACHE_KEY, $result, self::CACHE_TTL );
			return $result;
		}

		// A canary rather than a real document: probing a real client file
		// would mean fetching someone's private paperwork to test whether it
		// is private, and would leave that URL in the access log.
		$token    = wp_generate_password( 24, false );
		$filename = 'gg-storage-probe-' . wp_generate_uuid4() . '.txt';
		$path     = $root . '/' . $filename;

		if ( ! is_dir( $root ) ) {
			DocumentService::get_storage_root();
		}

		if ( false === file_put_contents( $path, $token ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			set_transient( self::CACHE_KEY, $result, self::CACHE_TTL );
			return $result;
		}

		$probe_url           = trailingslashit( $url ) . $filename;
		$result['probe_url'] = $probe_url;

		$response = wp_remote_get(
			$probe_url,
			[
				'timeout'   => 10,
				'sslverify' => false, // A staging cert must not read as "protected".
				'headers'   => [ 'Cache-Control' => 'no-cache' ],
			]
		);

		wp_delete_file( $path );

		if ( is_wp_error( $response ) ) {
			// Could not reach our own site — that is not evidence of safety.
			set_transient( self::CACHE_KEY, $result, self::CACHE_TTL );
			return $result;
		}

		$code                = (int) wp_remote_retrieve_response_code( $response );
		$body                = (string) wp_remote_retrieve_body( $response );
		$result['http_code'] = $code;

		// Exposed only when the server handed back the canary's own contents.
		// A 200 carrying a themed 404 page is not an exposure.
		$result['verdict'] = ( 200 === $code && trim( $body ) === $token )
			? self::VERDICT_EXPOSED
			: self::VERDICT_PROTECTED;

		set_transient( self::CACHE_KEY, $result, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Maps an absolute server path to the URL that would serve it, or '' when
	 * no such URL exists.
	 */
	private static function url_for_path( string $path ): string {
		$uploads = wp_upload_dir();

		$real_path = realpath( $path );
		if ( false === $real_path ) {
			return '';
		}

		$candidates = [];
		$base_dir   = realpath( (string) ( $uploads['basedir'] ?? '' ) );
		if ( false !== $base_dir && ! empty( $uploads['baseurl'] ) ) {
			$candidates[] = [ $base_dir, (string) $uploads['baseurl'] ];
		}
		$abs = realpath( ABSPATH );
		if ( false !== $abs ) {
			$candidates[] = [ $abs, site_url() ];
		}

		foreach ( $candidates as [ $dir, $url ] ) {
			if ( 0 === strpos( trailingslashit( $real_path ), trailingslashit( $dir ) ) ) {
				$relative = ltrim( substr( $real_path, strlen( $dir ) ), '/' );
				return untrailingslashit( $url ) . ( '' !== $relative ? '/' . $relative : '' );
			}
		}

		return '';
	}

	/**
	 * Clears the cached verdict — call after storage is relocated so a studio
	 * sees the effect of a fix immediately rather than in twelve hours.
	 */
	public static function flush(): void {
		delete_transient( self::CACHE_KEY );
	}
}
