<?php
/**
 * `GET gather-grove/v1/opt-consents/ask` — which optional permissions a
 * checkout should ask (rule 247).
 *
 * Read-only and never part of a gate. A guest gets every active permission
 * (there is no email parameter, so the route can never reveal what someone
 * answered); a signed-in member gets what they, or a household member they
 * manage (`client_id`), have not answered at the current version.
 *
 * @package GatherGrove\Booking\REST\Controllers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\OptionalConsents;
use GatherGrove\Booking\Utilities\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class OptionalConsentsController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/opt-consents/ask',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'ask' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'client_id' => [
							'required'          => false,
							'sanitize_callback' => 'absint',
							'default'           => 0,
						],
					],
				],
			]
		);

		// My Account (rule 247 follow-up): see, change or withdraw answers.
		register_rest_route(
			self::NAMESPACE,
			'/opt-consents/mine',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'mine' ],
					'permission_callback' => static fn(): bool => is_user_logged_in(),
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/opt-consents/answer',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'answer' ],
					'permission_callback' => static fn(): bool => is_user_logged_in(),
					'args'                => [
						'client_id'  => [
							'required'          => false,
							'sanitize_callback' => 'absint',
							'default'           => 0,
						],
						'consent_id' => [
							'required'          => true,
							'sanitize_callback' => 'absint',
						],
						'version'    => [
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						],
						'answer'     => [
							'required'          => true,
							'validate_callback' => static fn( $v ): bool => in_array( (string) $v, [ 'authorized', 'declined', 'withdrawn' ], true ),
						],
					],
				],
			]
		);
	}

	/**
	 * `GET /opt-consents/mine` — My Account: the signed-in person and every
	 * household member they may book for, each with their current answers
	 * and the who + when history (rule 247 follow-up).
	 */
	public function mine( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$actor = ClientService::find_by_user_id( get_current_user_id() );
		if ( $actor <= 0 ) {
			return new \WP_REST_Response( [ 'people' => [] ], 200 );
		}

		$response = new \WP_REST_Response( [ 'people' => self::people_for( $actor ) ], 200 );
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * `POST /opt-consents/answer` — change or withdraw one answer from My
	 * Account, for yourself or someone you manage. Recorded with who + when.
	 */
	public function answer( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$actor     = ClientService::find_by_user_id( get_current_user_id() );
		$client_id = absint( $request->get_param( 'client_id' ) );
		$client_id = $client_id > 0 ? $client_id : $actor;
		if ( $actor <= 0 || ! ClientService::can_manage( $actor, $client_id ) ) {
			return new \WP_Error( 'gg_forbidden', __( 'You can only answer for yourself or your household.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}

		$consent_id = absint( $request->get_param( 'consent_id' ) );
		if ( ! OptionalConsents::is_active( $consent_id ) ) {
			return new \WP_Error( 'gg_not_found', __( 'That permission is no longer asked.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		OptionalConsents::record(
			$client_id,
			[
				[
					'consent_id' => $consent_id,
					'version'    => (string) $request->get_param( 'version' ),
					'answer'     => (string) $request->get_param( 'answer' ),
				],
			],
			OptionalConsents::SOURCE_ACCOUNT,
			get_current_user_id()
		);

		foreach ( self::people_for( $actor ) as $person ) {
			if ( $person['client_id'] === $client_id ) {
				return new \WP_REST_Response( [ 'person' => $person ], 200 );
			}
		}

		return new \WP_REST_Response( [ 'person' => null ], 200 );
	}

	/**
	 * The signed-in person first, then the household members they may book
	 * for, each with their answers and recent history.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function people_for( int $actor ): array {
		$people = [
			[
				'client_id' => $actor,
				'name'      => __( 'You', 'gather-grove-booking' ),
				'self'      => true,
			],
		];
		if ( ClientService::household_enabled() ) {
			foreach ( ClientService::bookable_members( $actor ) as $member ) {
				$id = (int) $member['client_id'];
				if ( $id > 0 && $id !== $actor && ClientService::can_manage( $actor, $id ) ) {
					$people[] = [
						'client_id' => $id,
						'name'      => (string) $member['name'],
						'self'      => false,
					];
				}
			}
		}

		$active = [];
		foreach ( OptionalConsents::active() as $consent ) {
			$active[ $consent['id'] ] = $consent;
		}

		$out = [];
		foreach ( $people as $person ) {
			$consents = [];
			foreach ( OptionalConsents::statuses_for( $person['client_id'] ) as $row ) {
				$consents[] = [
					'id'           => $row['id'],
					'title'        => $row['title'],
					'content'      => $active[ $row['id'] ]['content'] ?? '',
					'version'      => $row['version'],
					'status'       => $row['status'],
					'status_label' => OptionalConsents::status_label( $row['status'] ),
					'answered_at'  => '' !== $row['answered_at'] ? self::local( $row['answered_at'] ) : '',
					'answered_by'  => $row['answered_by'],
				];
			}
			$history = [];
			foreach ( OptionalConsents::history( $person['client_id'], 20 ) as $h ) {
				$history[] = [
					'title'       => $h['title'],
					'answer'      => OptionalConsents::status_label( $h['answer'] ),
					'answered_by' => $h['answered_by'],
					'source'      => OptionalConsents::source_label( $h['source'] ),
					'when'        => self::local( $h['created_at'] ),
				];
			}
			$out[] = $person + [
				'consents' => $consents,
				'history'  => $history,
			];
		}

		return $out;
	}

	private static function local( string $utc ): string {
		$tz = \GatherGrove\Booking\Utilities\DateTimeHelper::get_site_timezone();

		return \GatherGrove\Booking\Utilities\DateTimeHelper::wp_format(
			\GatherGrove\Booking\Utilities\DateTimeHelper::to_local( \GatherGrove\Booking\Utilities\DateTimeHelper::from_db( $utc ), $tz ),
			get_option( 'date_format' ) . ' ' . get_option( 'time_format' )
		);
	}

	public function ask( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( RateLimiter::exceeded( 'opt_consent_ask', 60, 300 ) ) {
			return new \WP_Error(
				'gg_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		$client_id = 0;
		$user_id   = get_current_user_id();
		if ( $user_id > 0 ) {
			$actor     = ClientService::find_by_user_id( $user_id );
			$requested = absint( $request->get_param( 'client_id' ) );
			$client_id = $requested > 0 ? $requested : $actor;
			if ( $requested > 0 && ( $actor <= 0 || ! ClientService::can_manage( $actor, $requested ) ) ) {
				return new \WP_Error( 'gg_forbidden', __( 'You can only answer for yourself or your household.', 'gather-grove-booking' ), [ 'status' => 403 ] );
			}
		}

		$response = new \WP_REST_Response(
			[ 'consents' => OptionalConsents::to_ask( $client_id ) ],
			200
		);
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}
}
