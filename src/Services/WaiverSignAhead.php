<?php
/**
 * Sign a waiver ahead of time — no booking needed (1.188.0).
 *
 * Until now a waiver could only be signed from inside a checkout that hit the
 * gate, from the My Account Waivers tab, or from a reminder link. A studio
 * could not simply send people to "/waiver" before their first class, and the
 * people who arrive by the bypass paths (walk-in, staff booking, gifted seat)
 * had no front door at all. This is the logic behind the
 * `[gather_grove_waiver]` shortcode; the page itself is
 * {@see \GatherGrove\Booking\Frontend\WaiverSignAheadShortcode}.
 *
 * 🔑 Identity follows the rules the rest of the waiver surface already keeps:
 *
 *  - Signed in → the session is the credential. The client row is created on
 *    demand (rule 34's single creator). A guardian may sign for a household
 *    member they can manage, authorised by ClientService::can_manage() —
 *    exactly what WaiversController::sign() accepts as `book_for_client_id`.
 *  - Signed out → the same trust the guest checkout rail extends, no more. A
 *    typed email that belongs to a MEMBER (a claimed account) is refused with
 *    "please log in": knowing an address must never attach a legal record to
 *    somebody's account. A new email, or one that only ever came from a
 *    guest checkout, resolves through ClientService::get_or_create_by_email()
 *    — the guest checkout's own path, including the WP user it creates — and
 *    a row this call creates is flagged `is_guest = 1`, so the same person
 *    can still check out as a guest afterwards.
 *
 * Every signature goes through WaiverService::sign(), so version matching,
 * the active check and the booking gate's later verdict are the ones every
 * other surface uses — a signature made here satisfies the gate later with no
 * special case anywhere.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class WaiverSignAhead {

	/**
	 * The waivers a sign-ahead page offers: the ids named (comma-separated),
	 * or the studio-wide waiver(s) when none are. Only published, active
	 * waivers survive — an inactive waiver cannot take a signature anyway.
	 *
	 * @return int[]
	 */
	public static function resolve_waiver_ids( string $ids = '' ): array {
		$named = array_values( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $ids ) ?: [] ) ) );
		$pool  = [] !== $named ? $named : WaiverService::studio_waiver_ids();

		return array_values( array_unique( array_filter(
			$pool,
			static function ( int $id ): bool {
				$post = get_post( $id );

				return $post instanceof \WP_Post
					&& 'ggrove_waiver' === $post->post_type
					&& 'publish' === $post->post_status
					&& '1' === (string) get_post_meta( $id, 'gg_waiver_active', true );
			}
		) ) );
	}

	/**
	 * Signs for a logged-in user — themselves, or a household member they
	 * manage.
	 *
	 * @param int[] $waiver_ids
	 * @return array<string, mixed>|\WP_Error See sign_for_client().
	 */
	public static function sign_as_user( int $user_id, array $waiver_ids, int $for_client_id, string $ip ) {
		$client_id = ClientService::get_or_create( $user_id );

		if ( $client_id <= 0 ) {
			return new \WP_Error(
				'gg_no_client_record',
				__( 'We could not find your account. Please try again or contact us.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		$target = $client_id;

		if ( $for_client_id > 0 && $for_client_id !== $client_id ) {
			if ( ! ClientService::household_enabled() || ! ClientService::can_manage( $client_id, $for_client_id ) ) {
				return new \WP_Error(
					'gg_not_household_member',
					__( "You don't have permission to sign for that person.", 'gather-grove-booking' ),
					[ 'status' => 403 ]
				);
			}
			$target = $for_client_id;
		}

		return self::sign_for_client( $target, $waiver_ids, $ip );
	}

	/**
	 * Signs for a logged-out visitor from the details they typed.
	 *
	 * @param int[] $waiver_ids
	 * @return array<string, mixed>|\WP_Error See sign_for_client(); the array
	 *         also carries `is_new` (true when this call created the client).
	 */
	public static function sign_as_visitor( string $name, string $email, string $phone, array $waiver_ids, string $ip ) {
		$name  = trim( sanitize_text_field( $name ) );
		$email = strtolower( trim( sanitize_email( $email ) ) );
		$phone = trim( sanitize_text_field( $phone ) );

		if ( '' === $name ) {
			return new \WP_Error( 'gg_name_required', __( 'Please enter your name.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( '' === $email || ! is_email( $email ) ) {
			return new \WP_Error( 'gg_email_invalid', __( 'Please enter a valid email address.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( '' === $phone && ClientService::phone_required() ) {
			return new \WP_Error( 'gg_phone_required', __( 'Please enter your phone number.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		// A claimed account signs from its own session — never from a form
		// anyone can type an address into (audit B5/B6's rule, applied here).
		if ( ClientService::email_belongs_to_member( $email ) ) {
			return new \WP_Error(
				'gg_login_required',
				__( 'You already have an account with us. Please log in to sign — it keeps your signature attached to the right person.', 'gather-grove-booking' ),
				[ 'status' => 401 ]
			);
		}

		$account_existed = ClientService::email_has_account( $email );
		$client_id       = ClientService::get_or_create_by_email( $email, $name, 'booking' );

		if ( $client_id <= 0 ) {
			return new \WP_Error(
				'gg_client_create_failed',
				__( 'We could not save your details. Please try again or contact us.', 'gather-grove-booking' ),
				[ 'status' => 500 ]
			);
		}

		// Same flag Step 1b of a guest checkout sets, and for the same reason:
		// only a row THIS call created is a guest. Leaving it 0 would make the
		// email read as a member's, and the person's next guest checkout would
		// be told to log in to an account they never set a password for.
		if ( ! $account_existed ) {
			global $wpdb;
			$wpdb->update( DbTables::clients(), [ 'is_guest' => 1 ], [ 'id' => $client_id ], [ '%d' ], [ '%d' ] );
		}

		ClientService::save_phone( $client_id, $phone );

		$result           = self::sign_for_client( $client_id, $waiver_ids, $ip );
		$result['is_new'] = ! $account_existed;

		return $result;
	}

	/**
	 * Signs every offered waiver the client does not already hold a valid
	 * signature for.
	 *
	 * Form-backed waivers are never signed here — their agreement lives in a
	 * form (see WaiverService::sign_all_owed()) — they come back as links.
	 *
	 * @param int[] $waiver_ids
	 * @return array{client_id:int, signed:int[], already:int[], forms:array<int,string>, failed:int[]}
	 */
	public static function sign_for_client( int $client_id, array $waiver_ids, string $ip ): array {
		$result = [
			'client_id' => $client_id,
			'signed'    => [],
			'already'   => [],
			'forms'     => [],
			'failed'    => [],
		];

		foreach ( $waiver_ids as $waiver_id ) {
			$waiver_id = (int) $waiver_id;

			if ( WaiverService::has_valid_signature( $client_id, $waiver_id ) ) {
				$result['already'][] = $waiver_id;
				continue;
			}

			if ( WaiverService::delegates_to_form( $waiver_id ) ) {
				// #307: the per-client link is a permanent credential, so only a
				// signed-in owner (or their household manager) is given one. A
				// visitor who typed an email is told to complete it at checkout.
				$result['forms'][ $waiver_id ] = WaiverService::may_receive_form_link( $client_id )
					? WaiverService::signing_url_for( $waiver_id, $client_id )
					: '';
				continue;
			}

			$version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );

			if ( '' !== $version && WaiverService::sign( $client_id, $waiver_id, $version, $ip ) > 0 ) {
				$result['signed'][] = $waiver_id;
			} else {
				$result['failed'][] = $waiver_id;
			}
		}

		if ( [] !== $result['signed'] ) {
			Logger::info( 'Waiver(s) signed ahead of booking', [
				'client_id'  => $client_id,
				'waiver_ids' => $result['signed'],
			] );
		}

		return $result;
	}
}
