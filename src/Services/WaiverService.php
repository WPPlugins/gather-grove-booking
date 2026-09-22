<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\WaiverSignature;

final class WaiverService {

	/**
	 * How long a guest signing credential stays usable (wp.org Round 7).
	 * Long enough to read a waiver and finish checkout, short enough that a
	 * leaked token in a browser history or referrer is dead on arrival.
	 */
	private const SIGN_TOKEN_TTL = HOUR_IN_SECONDS;

	/**
	 * Mints the credential a LOGGED-OUT booker needs to record a signature.
	 *
	 * A signature is a legal record, so the sign endpoint must know that the
	 * caller is the person whose checkout hit the waiver gate — not merely
	 * that they can type an email address. The server issues this token only
	 * from inside a gate response it produced itself (rule 74), after it has
	 * already resolved the client row; the browser echoes it back verbatim.
	 *
	 * The token is a random opaque handle; the client_id it stands for lives
	 * server-side in a transient (wp.org Round 8). Nothing about the account —
	 * not even its numeric id — is readable out of the token itself, and only
	 * this server can mint one (a random 128-bit handle cannot be forged the
	 * way a guessable payload could). The TTL is enforced by the transient's
	 * own expiry. Logged-in signers never need one: their session is the
	 * credential.
	 */
	public static function issue_sign_token( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}

		$key = wp_generate_password( 32, false, false );
		set_transient( 'gather_grove_waiver_sign_' . $key, $client_id, self::SIGN_TOKEN_TTL );

		return $key;
	}

	/**
	 * Resolves a signing token back to its client_id, or 0 when the token is
	 * malformed, expired or unknown. Fails closed on every branch.
	 */
	public static function resolve_sign_token( string $token ): int {
		if ( 32 !== strlen( $token ) || ! ctype_alnum( $token ) ) {
			return 0;
		}

		$client_id = absint( get_transient( 'gather_grove_waiver_sign_' . $token ) );

		return $client_id > 0 ? $client_id : 0;
	}

	/**
	 * Swaps the internal `client_id` carried on a BookingService waiver-gate
	 * error for the opaque signing token the browser is allowed to see.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function attach_sign_token( array $data ): array {
		$client_id = absint( $data['client_id'] ?? 0 );
		unset( $data['client_id'] );

		if ( $client_id > 0 ) {
			$data['sign_token'] = self::issue_sign_token( $client_id );
		}

		return $data;
	}

	/**
	 * Returns true if the client has a valid (current version, not expired)
	 * signature for the given waiver.
	 */
	public static function has_valid_signature( int $client_id, int $waiver_id ): bool {
		if ( $client_id <= 0 || $waiver_id <= 0 ) {
			return false;
		}

		$current_version = get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( '' === $current_version ) {
			return false;
		}

		$sig = WaiverSignature::find_latest( $client_id, $waiver_id );
		if ( null === $sig ) {
			return false;
		}

		if ( $sig->version_signed !== $current_version ) {
			return false;
		}

		$valid_for_days = get_post_meta( $waiver_id, 'gg_waiver_valid_for_days', true );
		if ( '' !== $valid_for_days && null !== $valid_for_days ) {
			$signed_ts = strtotime( $sig->signed_at );
			$expiry_ts = $signed_ts + ( (int) $valid_for_days * DAY_IN_SECONDS );
			if ( time() > $expiry_ts ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the list of waiver IDs that must be signed before a client
	 * can book a given class session.
	 *
	 * Checks both the studio-wide waiver (general.studio_waiver_id) and
	 * any class-specific waiver (gg_class_required_waiver on the class post).
	 *
	 * Returns only waivers that are active (gg_waiver_active = '1').
	 *
	 * @return int[]
	 */
	public static function get_required_waiver_ids( int $class_id ): array {
		return self::get_required_waiver_ids_for( $class_id, 'gg_class_required_waiver' );
	}

	/**
	 * Polymorphic variant: pass the meta key explicitly so service-bound
	 * sessions (Appointments arc, rule 127) can resolve their own waiver
	 * via gg_service_required_waiver instead of gg_class_required_waiver.
	 *
	 * @return int[]
	 */
	public static function get_required_waiver_ids_for( int $subject_post_id, string $meta_key ): array {
		$ids = [];

		$studio_waiver_id = (int) SettingsManager::get( 'general.studio_waiver_id', 0 );
		if ( $studio_waiver_id > 0 ) {
			$ids[] = $studio_waiver_id;
		}

		$subject_waiver_id = (int) get_post_meta( $subject_post_id, $meta_key, true );
		if ( $subject_waiver_id > 0 && $subject_waiver_id !== $studio_waiver_id ) {
			$ids[] = $subject_waiver_id;
		}

		return array_values( array_filter( $ids, function ( int $id ): bool {
			return '1' === get_post_meta( $id, 'gg_waiver_active', true );
		} ) );
	}

	/**
	 * Returns waiver content suitable for rendering inline in the booking form.
	 *
	 * @return array{id: int, title: string, content: string, version: string}|null
	 */
	public static function get_waiver_for_display( int $waiver_id ): ?array {
		$post = get_post( $waiver_id );
		// The publish check matters: this feeds a public REST endpoint, so a
		// draft/private waiver must not be readable by walking ids.
		if ( null === $post || 'ggrove_waiver' !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		return [
			'id'      => $waiver_id,
			'title'   => $post->post_title,
			'content' => apply_filters( 'the_content', $post->post_content ),
			'version' => (string) ( get_post_meta( $waiver_id, 'gg_waiver_version', true ) ?: '' ),
		];
	}

	/**
	 * Returns the required-waiver IDs the client has not (validly) signed for
	 * the given class. Empty array = nothing outstanding. Clients without a
	 * record (id 0) are never gated here — that mirrors the drop-in gate,
	 * where a guest's client row is created before the check runs.
	 *
	 * @return int[]
	 */
	public static function unsigned_waiver_ids_for( int $client_id, int $class_id ): array {
		if ( $client_id <= 0 ) {
			return [];
		}

		$unsigned = [];
		foreach ( self::get_required_waiver_ids( $class_id ) as $wid ) {
			if ( ! self::has_valid_signature( $client_id, $wid ) ) {
				$unsigned[] = $wid;
			}
		}

		return $unsigned;
	}

	/**
	 * Builds the standard gg_waiver_required REST error (403) carrying the
	 * waiver content, matching the shape BookingsController returns for the
	 * drop-in flow — every checkout surface renders the same inline signing
	 * flow off this payload (body.data.waivers).
	 *
	 * @param int[] $unsigned_waiver_ids
	 * @param int   $client_id The client the signature must land on. Carries
	 *                         the guest signing credential back to the browser
	 *                         (see issue_sign_token()); 0 for logged-in-only
	 *                         surfaces, which authenticate by session instead.
	 */
	public static function rest_waiver_required_error( array $unsigned_waiver_ids, int $class_id, int $client_id = 0 ): \WP_Error {
		$waivers_for_display = [];
		foreach ( $unsigned_waiver_ids as $wid ) {
			$waiver = self::get_waiver_for_display( (int) $wid );
			if ( null !== $waiver ) {
				$waivers_for_display[] = $waiver;
			}
		}

		return new \WP_Error(
			'gg_waiver_required',
			__( 'Please sign the required waiver(s) before booking.', 'gather-grove-booking' ),
			[
				'status'  => 403,
				'waivers' => $waivers_for_display,
				'data'    => self::attach_sign_token( [
					'waiver_ids' => array_map( 'absint', $unsigned_waiver_ids ),
					'class_id'   => $class_id,
					'client_id'  => $client_id,
				] ),
			]
		);
	}

	/**
	 * Records a signature for a client. Returns the new row ID or 0 on failure.
	 */
	public static function sign( int $client_id, int $waiver_id, string $version, string $ip ): int {
		$post = get_post( $waiver_id );
		if ( null === $post || 'ggrove_waiver' !== $post->post_type ) {
			return 0;
		}

		$active = get_post_meta( $waiver_id, 'gg_waiver_active', true );
		if ( '1' !== $active ) {
			return 0;
		}

		$current_version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( $version !== $current_version ) {
			return 0;
		}

		return WaiverSignature::create( $client_id, $waiver_id, $version, $ip );
	}
}
