<?php
/**
 * Thin Zoom REST API client over wp_remote_request().
 *
 * Auth is the Server-to-Server OAuth `account_credentials` grant: the studio's
 * own S2S app (Account ID + Client ID + Client Secret from Settings →
 * Integrations) mints ~1-hour access tokens on demand — no refresh token, no
 * user OAuth dance. Tokens are cached in a transient keyed to a hash of the
 * credentials (so rotating any credential naturally busts the cache) and
 * expire ~60 s early to avoid using a token that dies mid-request.
 *
 * Every method returns a typed value or WP_Error — this class never throws,
 * so a Zoom outage can never break a checkout path. Failures are logged via
 * Logger (error/warning are always emitted). Timeouts are short (10 s):
 * callers run synchronously inside the payment-confirmed hook and fall back
 * to an Action Scheduler retry on failure.
 *
 * @package GatherGrove\Booking\Services\Zoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Zoom;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\Logger;

final class ZoomClient implements ZoomClientInterface {

	private const TOKEN_URL = 'https://zoom.us/oauth/token';
	private const API_BASE  = 'https://api.zoom.us/v2';

	/**
	 * HTTP timeout in seconds. Deliberately short — the create call runs
	 * synchronously in the checkout-adjacent payment-confirmed hook.
	 */
	private const TIMEOUT = 10;

	/**
	 * Seconds shaved off the token TTL so we never present a token that is
	 * about to expire.
	 */
	private const TOKEN_EXPIRY_MARGIN = 60;

	/**
	 * Credentials: account_id / client_id / client_secret. Null until first
	 * read (lazy — pulled from SettingsManager), or injected for tests.
	 *
	 * @var array{account_id: string, client_id: string, client_secret: string}|null
	 */
	private ?array $credentials;

	/**
	 * @param array{account_id: string, client_id: string, client_secret: string}|null $credentials
	 *        Optional credential override (tests / multi-account futures).
	 *        Null = read from SettingsManager on first use.
	 */
	public function __construct( ?array $credentials = null ) {
		$this->credentials = $credentials;
	}

	/**
	 * Whether Account ID + Client ID + Client Secret are all present.
	 */
	public function is_configured(): bool {
		$creds = $this->credentials();

		return '' !== $creds['account_id']
			&& '' !== $creds['client_id']
			&& '' !== $creds['client_secret'];
	}

	/**
	 * Creates a meeting under the given host user.
	 *
	 * @param string               $host_email Zoom user the meeting belongs to.
	 * @param array<string, mixed> $payload    Zoom meeting payload.
	 *
	 * @return array<string, mixed>|\WP_Error Decoded meeting object or WP_Error.
	 */
	public function create_meeting( string $host_email, array $payload ): array|\WP_Error {
		$result = $this->request(
			'POST',
			'/users/' . rawurlencode( $host_email ) . '/meetings',
			$payload
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 201 !== $result['code'] || ! is_array( $result['body'] ) ) {
			Logger::error( 'ZoomClient::create_meeting — unexpected response', [
				'code'    => $result['code'],
				'message' => is_array( $result['body'] ) ? ( $result['body']['message'] ?? '' ) : '',
			] );

			return new \WP_Error(
				'gg_zoom_create_failed',
				__( 'Zoom meeting creation failed.', 'gather-grove-booking' ),
				[ 'status' => $result['code'] ]
			);
		}

		return $result['body'];
	}

	/**
	 * Updates an existing meeting.
	 *
	 * @param string               $meeting_id Zoom meeting id.
	 * @param array<string, mixed> $payload    Fields to change.
	 *
	 * @return true|\WP_Error
	 */
	public function update_meeting( string $meeting_id, array $payload ): bool|\WP_Error {
		$result = $this->request(
			'PATCH',
			'/meetings/' . rawurlencode( $meeting_id ),
			$payload
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( $result['code'] < 200 || $result['code'] >= 300 ) {
			Logger::error( 'ZoomClient::update_meeting — unexpected response', [
				'code'       => $result['code'],
				'meeting_id' => $meeting_id,
			] );

			return new \WP_Error(
				'gg_zoom_update_failed',
				__( 'Zoom meeting update failed.', 'gather-grove-booking' ),
				[ 'status' => $result['code'] ]
			);
		}

		return true;
	}

	/**
	 * Deletes a meeting. A 404 (already deleted on the Zoom side) counts as
	 * success — the desired end state is "meeting gone" either way.
	 *
	 * @param string $meeting_id Zoom meeting id.
	 *
	 * @return true|\WP_Error
	 */
	public function delete_meeting( string $meeting_id ): bool|\WP_Error {
		$result = $this->request(
			'DELETE',
			'/meetings/' . rawurlencode( $meeting_id )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 404 === $result['code'] || ( $result['code'] >= 200 && $result['code'] < 300 ) ) {
			return true;
		}

		Logger::error( 'ZoomClient::delete_meeting — unexpected response', [
			'code'       => $result['code'],
			'meeting_id' => $meeting_id,
		] );

		return new \WP_Error(
			'gg_zoom_delete_failed',
			__( 'Zoom meeting deletion failed.', 'gather-grove-booking' ),
			[ 'status' => $result['code'] ]
		);
	}

	/**
	 * Fetches a meeting (id, start_url, join_url, …).
	 *
	 * @param string $meeting_id Zoom meeting id.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_meeting( string $meeting_id ): array|\WP_Error {
		$result = $this->request(
			'GET',
			'/meetings/' . rawurlencode( $meeting_id )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 200 !== $result['code'] || ! is_array( $result['body'] ) ) {
			Logger::error( 'ZoomClient::get_meeting — unexpected response', [
				'code'       => $result['code'],
				'meeting_id' => $meeting_id,
			] );

			return new \WP_Error(
				'gg_zoom_get_failed',
				__( 'Zoom meeting lookup failed.', 'gather-grove-booking' ),
				[ 'status' => $result['code'] ]
			);
		}

		return $result['body'];
	}

	/**
	 * Fetches a meeting's cloud recordings. Zoom answers 404 while there is
	 * none (never recorded, still processing, deleted): that comes back as
	 * `gg_zoom_recording_not_found`, logged at info only, because it is the
	 * normal answer for most meetings.
	 *
	 * @param string $meeting_id Zoom meeting id.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_recordings( string $meeting_id ): array|\WP_Error {
		$result = $this->request(
			'GET',
			'/meetings/' . rawurlencode( $meeting_id ) . '/recordings'
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 404 === $result['code'] ) {
			return new \WP_Error(
				'gg_zoom_recording_not_found',
				__( 'Zoom has no recording for this meeting yet.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		if ( 200 !== $result['code'] || ! is_array( $result['body'] ) ) {
			Logger::error( 'ZoomClient::get_recordings — unexpected response', [
				'code'       => $result['code'],
				'meeting_id' => $meeting_id,
				'message'    => is_array( $result['body'] ) ? ( $result['body']['message'] ?? '' ) : '',
			] );

			return new \WP_Error(
				'gg_zoom_recordings_failed',
				__( 'Zoom recording lookup failed.', 'gather-grove-booking' ),
				[ 'status' => $result['code'] ]
			);
		}

		return $result['body'];
	}

	// ---------------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------------

	/**
	 * Performs an authenticated API request.
	 *
	 * @param string                    $method HTTP verb.
	 * @param string                    $path   Path under /v2 (leading slash).
	 * @param array<string, mixed>|null $body   JSON body, or null for none.
	 *
	 * @return array{code: int, body: mixed}|\WP_Error
	 */
	private function request( string $method, string $path, ?array $body = null ): array|\WP_Error {
		$token = $this->get_access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$args = [
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			],
		];

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::API_BASE . $path, $args );

		if ( is_wp_error( $response ) ) {
			Logger::error( 'ZoomClient — transport error', [
				'path'  => $path,
				'error' => $response->get_error_message(),
			] );
			return $response;
		}

		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : null;

		return [
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => $decoded,
		];
	}

	/**
	 * Returns a valid access token, minting one via the account_credentials
	 * grant when the transient cache is cold.
	 *
	 * @return string|\WP_Error
	 */
	private function get_access_token(): string|\WP_Error {
		$creds = $this->credentials();

		if ( ! $this->is_configured() ) {
			return new \WP_Error(
				'gg_zoom_not_configured',
				__( 'Zoom credentials are not configured.', 'gather-grove-booking' )
			);
		}

		$cache_key = 'gather_grove_zoom_token_' . md5(
			$creds['account_id'] . '|' . $creds['client_id'] . '|' . $creds['client_secret']
		);

		$cached = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$url = self::TOKEN_URL
			. '?grant_type=account_credentials&account_id=' . rawurlencode( $creds['account_id'] );

		$response = wp_remote_request( $url, [
			'method'  => 'POST',
			'timeout' => self::TIMEOUT,
			'headers' => [
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth encoding, not obfuscation.
				'Authorization' => 'Basic ' . base64_encode( $creds['client_id'] . ':' . $creds['client_secret'] ),
			],
		] );

		if ( is_wp_error( $response ) ) {
			Logger::error( 'ZoomClient — token request transport error', [
				'error' => $response->get_error_message(),
			] );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		$token = is_array( $body ) ? (string) ( $body['access_token'] ?? '' ) : '';

		if ( 200 !== $code || '' === $token ) {
			Logger::error( 'ZoomClient — token request rejected', [
				'code'   => $code,
				'reason' => is_array( $body ) ? (string) ( $body['reason'] ?? ( $body['message'] ?? '' ) ) : '',
			] );

			return new \WP_Error(
				'gg_zoom_token_failed',
				__( 'Could not authenticate with Zoom. Check the Account ID, Client ID, and Client Secret in Settings → Integrations.', 'gather-grove-booking' ),
				[ 'status' => $code ]
			);
		}

		$expires_in = is_array( $body ) ? (int) ( $body['expires_in'] ?? 3600 ) : 3600;
		$ttl        = max( self::TOKEN_EXPIRY_MARGIN, $expires_in - self::TOKEN_EXPIRY_MARGIN );

		set_transient( $cache_key, $token, $ttl );

		return $token;
	}

	/**
	 * Lazily resolves credentials from SettingsManager (rule 3 — never
	 * get_option() directly).
	 *
	 * @return array{account_id: string, client_id: string, client_secret: string}
	 */
	private function credentials(): array {
		if ( null === $this->credentials ) {
			$this->credentials = [
				'account_id'    => (string) SettingsManager::get( 'integrations.zoom_account_id', '' ),
				'client_id'     => (string) SettingsManager::get( 'integrations.zoom_client_id', '' ),
				'client_secret' => (string) SettingsManager::get( 'integrations.zoom_client_secret', '' ),
			];
		}

		return $this->credentials;
	}
}
