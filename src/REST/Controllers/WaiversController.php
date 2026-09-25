<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\WaiverService;

final class WaiversController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/waivers/(?P<id>\d+)/sign', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'sign' ],
				// Open route, but never an unauthenticated one. A guest checking
				// out a waiver-required class is never wp_signon'd, so a
				// current_user_can() gate would block every guest booking. Instead
				// each caller must present a credential inside sign():
				//   logged in  → their WP session,
				//   logged out → the opaque, expiring sign_token this server
				//                minted when its own waiver gate refused their
				//                booking (WaiverService::issue_sign_token) —
				//                a random handle resolved server-side, carrying
				//                no readable account data.
				// No credential, no signature — a submitted email is not identity.
				'permission_callback' => '__return_true',
				'args'                => [
					'id' => [
						'validate_callback' => fn( $v ) => is_numeric( $v ) && (int) $v > 0,
						'sanitize_callback' => 'absint',
					],
					'version' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					// Family Accounts (Phase 1): a guardian signs on behalf of a
					// managed household member (gg_clients.id). A login-less
					// dependent can never call this endpoint themselves; the payer
					// signs for them. Authorization via ClientService::can_manage.
					'book_for_client_id' => [
						'required'          => false,
						'sanitize_callback' => 'absint',
						'default'           => 0,
					],
					// Guest checkout credential. Issued by this server inside the
					// gg_waiver_required gate response and echoed back verbatim;
					// carries the signer's client_id under an HMAC with a short
					// expiry. Required whenever the caller is not logged in.
					'sign_token' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
				],
			],
		] );

		register_rest_route( self::NAMESPACE, '/waivers/(?P<id>\d+)', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_waiver' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id' => [
						'validate_callback' => fn( $v ) => is_numeric( $v ) && (int) $v > 0,
						'sanitize_callback' => 'absint',
					],
				],
			],
		] );
	}

	/**
	 * POST /gather-grove/v1/waivers/{id}/sign
	 */
	public function sign( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		// Per-IP flood guard, same posture as the public booking endpoint: a
		// household signing several waivers in one checkout won't trip it, an
		// automated flood does (wp.org Round 8 — sign() is a public write).
		if ( \GatherGrove\Booking\Utilities\RateLimiter::exceeded( 'waiver_sign', 20, 300 ) ) {
			return new \WP_Error(
				'gg_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		$waiver_id = absint( $request['id'] );
		$version   = sanitize_text_field( (string) ( $request->get_param( 'version' ) ?? '' ) );

		if ( '' === $version ) {
			return new \WP_Error( 'missing_version', __( 'Version is required.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( is_user_logged_in() ) {
			// Create the client row on demand (rule 34's single creator). A
			// signed-in person with no gg_clients row yet — an account made
			// through core WordPress registration, or a staff login signing
			// ahead of their first class — used to get a 404 here, so the one
			// person trying hardest to be ready could not sign at all.
			$client_id = ClientService::get_or_create( get_current_user_id() );

			if ( $client_id <= 0 ) {
				return new \WP_Error(
					'no_client_record',
					__( 'No client record found for your account.', 'gather-grove-booking' ),
					[ 'status' => 404 ]
				);
			}

			// Family Accounts (Phase 1, spec §5): a guardian signs on behalf of a
			// managed member. The signature is recorded against the MEMBER's client_id
			// (their per-member waiver state, rule 73), but the acting session is the
			// guardian's. Server-authoritative — never trust the submitted target.
			// When gated, ignore the target and sign for self (own-your-data §5.5).
			$book_for_client_id = absint( $request->get_param( 'book_for_client_id' ) );
			if ( $book_for_client_id > 0
				&& $book_for_client_id !== $client_id
				&& ClientService::household_enabled()
			) {
				if ( ! ClientService::can_manage( $client_id, $book_for_client_id ) ) {
					return new \WP_Error(
						'gg_not_household_member',
						__( "You don't have permission to sign for that person.", 'gather-grove-booking' ),
						[ 'status' => 403 ]
					);
				}
				$client_id = $book_for_client_id;
			}
		} else {
			// Guest checkout (rule 73/74). A logged-out booker has no session to
			// authenticate against, so the credential is the signing token the
			// server itself minted when its waiver gate refused their booking —
			// by which point it had already resolved the gg_clients row (Step 1b
			// created it from the checkout email). The token IS the authorization:
			// we read the client_id out of it rather than trusting anything the
			// request claims about who the signer is.
			//
			// A submitted email is NOT accepted as identity. Knowing an address
			// must never be enough to attach a legal record to someone's account.
			// Household-on-behalf signing stays login-only — guests sign for self.
			$client_id = WaiverService::resolve_sign_token(
				sanitize_text_field( (string) $request->get_param( 'sign_token' ) )
			);

			if ( $client_id <= 0 ) {
				return new \WP_Error(
					'gg_sign_token_invalid',
					__( 'This signing session has expired. Please start your booking again, or log in to sign.', 'gather-grove-booking' ),
					[ 'status' => 403 ]
				);
			}

			// The token proves who the signer is; confirm the row still exists
			// before writing a signature against it.
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE id = %d",
					DbTables::clients(),
					$client_id
				)
			);

			if ( $exists <= 0 ) {
				return new \WP_Error(
					'no_client_record',
					__( 'Unable to resolve your account.', 'gather-grove-booking' ),
					[ 'status' => 422 ]
				);
			}
		}

		// Idempotent: a valid signature already on file (same current version,
		// not expired) is simply re-confirmed — a replayed request within the
		// token TTL must not pile up duplicate signature rows.
		if ( WaiverService::has_valid_signature( $client_id, $waiver_id ) ) {
			return new \WP_REST_Response( [
				'signed'    => true,
				'waiver_id' => $waiver_id,
				'client_id' => $client_id,
				'version'   => $version,
			], 200 );
		}

		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) );

		$row_id = WaiverService::sign( $client_id, $waiver_id, $version, $ip );

		if ( 0 === $row_id ) {
			return new \WP_Error(
				'sign_failed',
				__( 'Unable to record signature. The waiver may be inactive or the version is outdated.', 'gather-grove-booking' ),
				[ 'status' => 422 ]
			);
		}

		return new \WP_REST_Response( [
			'signed'    => true,
			'waiver_id' => $waiver_id,
			'client_id' => $client_id,
			'version'   => $version,
		], 201 );
	}

	/**
	 * GET /gather-grove/v1/waivers/{id}
	 */
	public function get_waiver( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$waiver_id = absint( $request['id'] );
		$waiver    = WaiverService::get_waiver_for_display( $waiver_id );

		if ( null === $waiver ) {
			return new \WP_Error( 'not_found', __( 'Waiver not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		return new \WP_REST_Response( $waiver, 200 );
	}
}
