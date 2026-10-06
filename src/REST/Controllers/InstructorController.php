<?php
/**
 * REST controller for instructor self-service profile editing.
 *
 * Route prefix: gather-grove/v1/instructor
 *
 * The current user must be logged in AND linked to a published ggrove_instructor
 * post via the `gg_instructor_user_id` meta. Admin-only fields (linked user,
 * contact email, contact phone) are never writable here — those stay on the
 * wp-admin meta box. The goal is parity with the client /profile endpoint:
 * instructors can manage their own public-facing bio/photo/specialties/name
 * and their own notification cadence without a round-trip through admin.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\SubRequestService;
use GatherGrove\Booking\Utilities\Logger;

final class InstructorController {

	private const ALLOWED_CADENCES = [ 'immediate', 'daily', 'weekly', 'off' ];

	private const ALLOWED_ATTENDANCE_STATUSES = [
		'attended',
		'no_show',
		'late_cancel',
	];

	/**
	 * Registers REST routes via register_rest_route().
	 */
	public function register_routes(): void {
		$namespace = 'gather-grove/v1';

		// Identity gate, written out at each route below rather than hoisted
		// into a variable so the check is visible at every registration site.
		// resolve_instructor_post_id() returns > 0 only for a signed-in user
		// linked to a ggrove_instructor post, so it implies authentication as well
		// as authorisation; every callback then re-resolves the same id and
		// scopes its query to it, so one instructor can never read another's.

		register_rest_route(
			$namespace,
			'/instructor/profile',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_profile' ],
					'permission_callback' => static function (): bool {
						return self::resolve_instructor_post_id() > 0;
					},
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'update_profile' ],
					'permission_callback' => static function (): bool {
						return self::resolve_instructor_post_id() > 0;
					},
				],
			]
		);

		register_rest_route(
			$namespace,
			'/instructor/profile/photo',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'update_photo' ],
				'permission_callback' => static function (): bool {
					return self::resolve_instructor_post_id() > 0;
				},
			]
		);

		register_rest_route(
			$namespace,
			'/instructor/sessions/(?P<id>\d+)/check-in',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'check_in' ],
				'permission_callback' => static function (): bool {
					return self::resolve_instructor_post_id() > 0;
				},
				'args'                => [
					'id' => [
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (int) $value > 0;
						},
					],
				],
			]
		);

		// Rule 187: what each "What happens to the money?" answer would do,
		// for the roster's late-cancel prompt. Only someone who may choose
		// (gg_manage_bookings) is ever shown it.
		register_rest_route(
			$namespace,
			'/instructor/sessions/(?P<id>\d+)/late-cancel-preview',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'late_cancel_preview' ],
				'permission_callback' => static function (): bool {
					return self::resolve_instructor_post_id() > 0
						&& \GatherGrove\Booking\Services\LateCancelMoney::can_choose();
				},
				'args'                => [
					'id' => [
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (int) $value > 0;
						},
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/instructor/sessions/(?P<id>\d+)/walk-in',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'walk_in' ],
				'permission_callback' => static function (): bool {
					return self::resolve_instructor_post_id() > 0;
				},
				'args'                => [
					'id' => [
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (int) $value > 0;
						},
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/instructor/sessions/(?P<id>\d+)/cancel',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'cancel_session' ],
				'permission_callback' => static function (): bool {
					return self::resolve_instructor_post_id() > 0;
				},
				'args'                => [
					'id' => [
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (int) $value > 0;
						},
					],
				],
			]
		);

		// Find-a-sub. Raising and withdrawing are scoped to the session's own
		// instructor inside the service; CLAIMING deliberately is not, because
		// the whole point is that a DIFFERENT instructor picks it up. The
		// permission callback still requires a linked instructor post, so a
		// member or a stranger cannot claim a class.
		register_rest_route(
			$namespace,
			'/instructor/sessions/(?P<id>\d+)/sub-request',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_sub_request' ],
					'permission_callback' => static function (): bool {
						return self::resolve_instructor_post_id() > 0;
					},
					'args'                => [
						'id' => [
							'validate_callback' => function ( $value ): bool {
								return is_numeric( $value ) && (int) $value > 0;
							},
						],
					],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'withdraw_sub_request' ],
					'permission_callback' => static function (): bool {
						return self::resolve_instructor_post_id() > 0;
					},
					'args'                => [
						'id' => [
							'validate_callback' => function ( $value ): bool {
								return is_numeric( $value ) && (int) $value > 0;
							},
						],
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/instructor/sub-requests/(?P<id>\d+)/claim',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'claim_sub_request' ],
				'permission_callback' => static function (): bool {
					return self::resolve_instructor_post_id() > 0;
				},
				'args'                => [
					'id' => [
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (int) $value > 0;
						},
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/instructor/sessions/(?P<id>\d+)/message',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'message_participants' ],
				'permission_callback' => static function (): bool {
					return self::resolve_instructor_post_id() > 0;
				},
				'args'                => [
					'id' => [
						'validate_callback' => function ( $value ): bool {
							return is_numeric( $value ) && (int) $value > 0;
						},
					],
				],
			]
		);
	}

	/**
	 * POST /instructor/sessions/{id}/sub-request — ask the team for cover.
	 */
	public function create_sub_request( \WP_REST_Request $request ) {
		$session_id    = (int) $request->get_param( 'id' );
		$instructor_id = self::resolve_instructor_post_id();

		$result = SubRequestService::request(
			$session_id,
			$instructor_id,
			(string) $request->get_param( 'reason' )
		);

		if ( is_wp_error( $result ) ) {
			return $this->sub_error( $result );
		}

		return rest_ensure_response( [
			'success'    => true,
			'request_id' => $result,
			'message'    => __( 'Your request has gone out to the team.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * DELETE /instructor/sessions/{id}/sub-request — withdraw it.
	 */
	public function withdraw_sub_request( \WP_REST_Request $request ) {
		$session_id    = (int) $request->get_param( 'id' );
		$instructor_id = self::resolve_instructor_post_id();

		$open = SubRequestService::open_for_session( $session_id );
		if ( null === $open ) {
			return new \WP_Error(
				'gg_sub_not_found',
				__( 'There is no open sub request for this class.', 'gather-grove-booking' ),
				[ 'status' => 404 ]
			);
		}

		$result = SubRequestService::cancel( (int) $open->id, $instructor_id );

		if ( is_wp_error( $result ) ) {
			return $this->sub_error( $result );
		}

		return rest_ensure_response( [
			'success' => true,
			'message' => __( 'Request withdrawn.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * POST /instructor/sub-requests/{id}/claim — volunteer to cover it.
	 */
	public function claim_sub_request( \WP_REST_Request $request ) {
		$request_id    = (int) $request->get_param( 'id' );
		$instructor_id = self::resolve_instructor_post_id();

		$result = SubRequestService::claim( $request_id, $instructor_id );

		if ( is_wp_error( $result ) ) {
			return $this->sub_error( $result );
		}

		return rest_ensure_response( [
			'success' => true,
			'message' => __( 'You are covering this class — it is on your schedule now.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * Maps a SubRequestService WP_Error onto an HTTP status.
	 *
	 * "Someone already took it" is the one an instructor will actually hit, and
	 * it is a 409 rather than a 400: nothing was malformed, they simply lost the
	 * race. The UI leans on that distinction to say so kindly.
	 */
	private function sub_error( \WP_Error $error ): \WP_Error {
		$status = [
			'gg_sub_taken'         => 409,
			'gg_sub_already_open'  => 409,
			'gg_sub_conflict'      => 409,
			'gg_sub_not_yours'     => 403,
			'gg_sub_self'          => 403,
			'gg_sub_not_found'     => 404,
			'gg_sub_no_session'    => 404,
		][ $error->get_error_code() ] ?? 400;

		return new \WP_Error(
			$error->get_error_code(),
			$error->get_error_message(),
			[ 'status' => $status ]
		);
	}

	/**
	 * Returns the published ggrove_instructor post ID linked to the current user,
	 * or 0 if none exists. A non-zero return is also the authorization check —
	 * anyone without a linked instructor post fails the permission callback.
	 */
	public static function resolve_instructor_post_id(): int {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return 0;
		}

		$posts = get_posts( [
			'post_type'   => 'ggrove_instructor',
			'post_status' => 'publish',
			'meta_key'    => 'gg_instructor_user_id',
			'meta_value'  => $user_id,
			'numberposts' => 1,
			'fields'      => 'ids',
		] );

		return ! empty( $posts ) ? (int) $posts[0] : 0;
	}

	/**
	 * GET /instructor/profile — returns the current instructor's editable fields.
	 */
	public function get_profile(): \WP_REST_Response {
		$post_id = self::resolve_instructor_post_id();
		$post    = get_post( $post_id );

		$photo_id  = (int) get_post_meta( $post_id, 'gg_instructor_photo_id', true );
		$photo_url = $photo_id ? (string) wp_get_attachment_image_url( $photo_id, 'thumbnail' ) : '';

		$raw_specialties = get_post_meta( $post_id, 'gg_instructor_specialties', true );
		$specialties     = [];
		if ( is_array( $raw_specialties ) ) {
			$specialties = $raw_specialties;
		} elseif ( is_string( $raw_specialties ) && '' !== $raw_specialties ) {
			$decoded = json_decode( $raw_specialties, true );
			if ( is_array( $decoded ) ) {
				$specialties = $decoded;
			}
		}
		$specialties = array_values( array_map( 'strval', $specialties ) );
		for ( $i = count( $specialties ); $i < 3; $i++ ) {
			$specialties[] = '';
		}
		$specialties = array_slice( $specialties, 0, 10 );

		$cadence = (string) get_post_meta( $post_id, 'gg_instructor_notification_cadence', true );
		if ( ! in_array( $cadence, self::ALLOWED_CADENCES, true ) ) {
			$cadence = 'immediate';
		}

		return rest_ensure_response( [
			'name'                 => $post ? $post->post_title : '',
			'bio'                  => (string) get_post_meta( $post_id, 'gg_instructor_bio', true ),
			'specialties'          => $specialties,
			'links'                => \GatherGrove\Booking\Utilities\InstructorLinks::get( $post_id ),
			'photo_id'             => $photo_id,
			'photo_url'            => $photo_url,
			'notification_cadence' => $cadence,
		] );
	}

	/**
	 * POST /instructor/profile — updates the current instructor's editable fields.
	 */
	public function update_profile( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = self::resolve_instructor_post_id();

		$name = sanitize_text_field( (string) ( $request['name'] ?? '' ) );
		// Bio supports basic formatting (rich-text in admin); preserve HTML so a
		// dashboard save never strips an admin-authored rich bio. The display
		// surfaces are HTML-safe (InstructorProfileWidget wp_kses_post + wpautop;
		// InstructorBioTag strips for its truncated/plain context).
		$bio  = wp_kses_post( (string) ( $request['bio'] ?? '' ) );

		$specialties_raw = $request['specialties'] ?? [];
		if ( ! is_array( $specialties_raw ) ) {
			$specialties_raw = [];
		}
		$specialties = array_values( array_filter(
			array_map( 'sanitize_text_field', $specialties_raw ),
			'strlen'
		) );
		$specialties = array_slice( $specialties, 0, 10 );

		// External links (repeatable {label,url}) — sanitized + capped by the
		// shared helper (same as the admin metabox path).
		$links = \GatherGrove\Booking\Utilities\InstructorLinks::sanitize( $request['links'] ?? [] );

		$cadence = sanitize_text_field( (string) ( $request['notification_cadence'] ?? 'immediate' ) );
		if ( ! in_array( $cadence, self::ALLOWED_CADENCES, true ) ) {
			$cadence = 'immediate';
		}

		if ( '' !== $name ) {
			wp_update_post( [
				'ID'         => $post_id,
				'post_title' => $name,
				'post_name'  => sanitize_title( $name ),
			] );
		}

		update_post_meta( $post_id, 'gg_instructor_bio', $bio );
		update_post_meta( $post_id, 'gg_instructor_specialties', wp_json_encode( $specialties, JSON_UNESCAPED_UNICODE ) );
		update_post_meta( $post_id, 'gg_instructor_links', wp_json_encode( $links, JSON_UNESCAPED_UNICODE ) );
		update_post_meta( $post_id, 'gg_instructor_notification_cadence', $cadence );

		Logger::info( 'Instructor profile self-updated', [
			'post_id' => $post_id,
			'user_id' => get_current_user_id(),
		] );

		return rest_ensure_response( [
			'success' => true,
			'message' => __( 'Profile updated successfully.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * POST /instructor/sessions/{id}/check-in — marks attendance for a booking
	 * on one of the current instructor's own sessions. The instructor must be
	 * the assigned `instructor_id` OR the active `sub_instructor_id` on the
	 * session (rule 51). Upserts `gg_attendance` with status and checked_in_at.
	 * SessionCompletionJob (rule 50) leaves manual check-ins alone, so an
	 * instructor's check-in survives the nightly auto-complete.
	 */
	public function check_in( \WP_REST_Request $request ) {
		$instructor_post_id = self::resolve_instructor_post_id();
		$session_id         = (int) $request['id'];
		$booking_id         = absint( $request['booking_id'] ?? 0 );
		$status             = sanitize_text_field( (string) ( $request['status'] ?? '' ) );

		if ( $session_id <= 0 || $booking_id <= 0 ) {
			return new \WP_Error( 'gg_invalid_args', __( 'Invalid session or booking.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( ! in_array( $status, self::ALLOWED_ATTENDANCE_STATUSES, true ) ) {
			return new \WP_Error( 'gg_invalid_status', __( 'Invalid attendance status.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		global $wpdb;

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, instructor_id, sub_instructor_id, is_substitute
				 FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session ) {
			return new \WP_Error( 'gg_session_not_found', __( 'Session not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		// Team Teaching: lead of record, active substitute, OR co-instructor
		// may act on the session (centralized in SessionInstructors::teaches()).
		$owns_session = \GatherGrove\Booking\Services\SessionInstructors::teaches( $instructor_post_id, $session_id );

		if ( ! $owns_session ) {
			return new \WP_Error( 'gg_forbidden', __( 'You are not assigned to this session.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}

		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, session_id, client_id, status
				 FROM %i WHERE id = %d",
				DbTables::bookings(),
				$booking_id
			)
		);

		if ( ! $booking || (int) $booking->session_id !== $session_id ) {
			return new \WP_Error( 'gg_booking_not_found', __( 'Booking not found for this session.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		$attendance_t  = DbTables::attendance();
		$now           = current_time( 'mysql', true );
		$checked_in_at = 'attended' === $status ? $now : null;

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM %i WHERE booking_id = %d",
				$attendance_t,
				$booking_id
			)
		);
		$existing_id  = $existing ? (int) $existing->id : 0;
		$prior_status = $existing ? (string) $existing->status : '';

		if ( $existing_id ) {
			$data   = [ 'status' => $status ];
			$format = [ '%s' ];
			if ( null !== $checked_in_at ) {
				$data['checked_in_at'] = $checked_in_at;
				$format[]              = '%s';
			}
			$wpdb->update( $attendance_t, $data, [ 'id' => absint( $existing_id ) ], $format, [ '%d' ] );
			$attendance_id = absint( $existing_id );
		} else {
			$wpdb->insert(
				$attendance_t,
				[
					'session_id'    => $session_id,
					'booking_id'    => $booking_id,
					'client_id'     => $booking->client_id ? absint( $booking->client_id ) : null,
					'status'        => $status,
					'checked_in_at' => $checked_in_at,
				],
				[ '%d', '%d', '%d', '%s', '%s' ]
			);
			$attendance_id = (int) $wpdb->insert_id;
		}

		// Rule 156 — keep the booking underneath in agreement with the roster:
		// "Late Cancel" actually retires the booking and frees the seat, and
		// re-marking someone present undoes it.
		// A late cancel carries the prompt's money answer (rule 187) — only
		// honoured for a user with gg_manage_bookings; an instructor without
		// it always gets "per refund terms".
		\GatherGrove\Booking\Services\AttendanceService::sync_booking_lifecycle(
			$booking_id,
			$status,
			get_current_user_id(),
			[
				'money'     => sanitize_key( (string) ( $request['late_money'] ?? '' ) ),
				'refund_to' => sanitize_key( (string) ( $request['refund_to'] ?? '' ) ),
			]
		);

		// Notify the automations subsystem of the attendance transition.
		if ( in_array( $status, [ 'attended', 'no_show' ], true ) ) {
			do_action(
				'gather_grove_attendance_marked_' . $status,
				$attendance_id,
				$booking_id,
				$session_id,
				$booking->client_id ? absint( $booking->client_id ) : null
			);
		}

		// Bundle-handshakes §2.3 (THE MOAT) — slash-style bridge event for
		// Courses lesson completion. Fires only on 'attended' status.
		// Guests + orphaned clients skipped.
		if ( 'attended' === $status && $booking->client_id ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				absint( $booking->client_id )
			) );
			if ( $user_id > 0 ) {
				do_action(
					'gather_grove/booking/attendance_recorded',
					$session_id,
					[ $user_id ]
				);
				// Bundle-handshakes §2.8 activity stream — instructor
				// portal check-in, actor is the current instructor.
				\GatherGrove\Booking\Services\ActivityEmitter::session_attended(
					$user_id,
					$session_id,
					$booking_id,
					get_current_user_id()
				);
			}
		}

		// Bundle-handshakes §2.8 activity stream — the absence is an event in
		// its own right, not the silence left by a missing `session.attended`.
		// Pulse's first-visit-activation and no-show-followup automations read
		// this; without it they cannot tell "did not come" from "not marked yet".
		if ( 'no_show' === $status && $booking->client_id ) {
			$user_id = \GatherGrove\Booking\Services\ActivityEmitter::resolve_user_id_from_client_id( absint( $booking->client_id ) );
			if ( $user_id > 0 ) {
				\GatherGrove\Booking\Services\ActivityEmitter::session_no_show(
					$user_id,
					$session_id,
					$booking_id,
					get_current_user_id()
				);
			}
		}

		// Bundle-handshakes §2.3 companion — fires when a prior 'attended'
		// status is flipped to anything else (no_show, registered, etc.).
		// Courses listens here to reverse a lesson completion when
		// `completion_source === 'live_session' && completion_session_id`
		// matches. Guests + orphaned clients skipped.
		if ( 'attended' === $prior_status && 'attended' !== $status && $booking->client_id ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				absint( $booking->client_id )
			) );
			if ( $user_id > 0 ) {
				do_action(
					'gather_grove/booking/attendance_removed',
					$session_id,
					[ $user_id ]
				);
			}
		}

		Logger::info( 'Instructor check-in recorded', [
			'session_id' => $session_id,
			'booking_id' => $booking_id,
			'status'     => $status,
			'user_id'    => get_current_user_id(),
		] );

		return rest_ensure_response( [
			'success' => true,
			'status'  => $status,
			// What a late cancel did with the money (rule 187), for the roster.
			'message' => 'late_cancel' === $status ? \GatherGrove\Booking\Services\LateCancelMoney::result_message( $booking_id ) : '',
		] );
	}

	/**
	 * GET /instructor/sessions/{id}/late-cancel-preview?booking_id= — the
	 * labels of the late-cancel money prompt (rule 187,
	 * LateCancelMoney::preview()). Same ownership rule as check_in; nothing
	 * moves.
	 */
	public function late_cancel_preview( \WP_REST_Request $request ) {
		global $wpdb;

		$session_id = (int) $request['id'];
		$booking_id = absint( $request['booking_id'] ?? 0 );
		if ( ! \GatherGrove\Booking\Services\SessionInstructors::teaches( self::resolve_instructor_post_id(), $session_id ) ) {
			return new \WP_Error( 'gg_forbidden', __( 'You are not assigned to this session.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}
		$on_session = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT session_id FROM %i WHERE id = %d', DbTables::bookings(), $booking_id )
		);
		if ( $booking_id <= 0 || $on_session !== $session_id ) {
			return new \WP_Error( 'gg_booking_not_found', __( 'Booking not found for this session.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		return rest_ensure_response( \GatherGrove\Booking\Services\LateCancelMoney::preview( $booking_id ) );
	}

	/**
	 * POST /instructor/sessions/{id}/walk-in — records a walk-in on one of
	 * the current instructor's sessions. Same ownership rules as check_in
	 * (primary or sub instructor). Delegates the business logic to
	 * WalkInService; the controller's job is auth + shaping the response.
	 */
	public function walk_in( \WP_REST_Request $request ) {
		$instructor_post_id = self::resolve_instructor_post_id();
		$session_id         = (int) $request['id'];

		if ( $session_id <= 0 ) {
			return new \WP_Error( 'gg_invalid_args', __( 'Invalid session.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		global $wpdb;
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, instructor_id, sub_instructor_id, is_substitute
				 FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session ) {
			return new \WP_Error( 'gg_session_not_found', __( 'Session not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		// Team Teaching: lead of record, active substitute, OR co-instructor
		// may act on the session (centralized in SessionInstructors::teaches()).
		$owns_session = \GatherGrove\Booking\Services\SessionInstructors::teaches( $instructor_post_id, $session_id );

		if ( ! $owns_session ) {
			return new \WP_Error( 'gg_forbidden', __( 'You are not assigned to this session.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}

		$result = \GatherGrove\Booking\Services\WalkInService::record_walkin(
			$session_id,
			[
				'first_name'        => (string) ( $request['first_name'] ?? '' ),
				'last_name'         => (string) ( $request['last_name'] ?? '' ),
				'email'             => (string) ( $request['email'] ?? '' ),
				'phone'             => (string) ( $request['phone'] ?? '' ),
				'override_capacity' => (bool) ( $request['override_capacity'] ?? false ),
			]
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array_merge(
			[ 'success' => true ],
			$result
		) );
	}

	/**
	 * POST /instructor/sessions/{id}/cancel
	 *
	 * Lets an instructor cancel a session they teach (lead of record, active
	 * substitute, or co-instructor — same authorization as check-in / walk-in).
	 * Delegates to {@see \GatherGrove\Booking\Services\SessionService::cancel_session()},
	 * the canonical path (rule 172) that refunds every booking, closes the
	 * waitlist and any open sub request, then emails clients, the rest of the
	 * teaching team and the waitlist.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_session( \WP_REST_Request $request ) {
		$instructor_post_id = self::resolve_instructor_post_id();
		$session_id         = (int) $request['id'];

		if ( $session_id <= 0 ) {
			return new \WP_Error( 'gg_invalid_args', __( 'Invalid session.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		global $wpdb;

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session ) {
			return new \WP_Error( 'gg_session_not_found', __( 'Session not found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		// Authorization: lead of record, active substitute, OR co-instructor
		// (centralized in SessionInstructors::teaches()), mirroring check_in().
		if ( ! \GatherGrove\Booking\Services\SessionInstructors::teaches( $instructor_post_id, $session_id ) ) {
			return new \WP_Error( 'gg_forbidden', __( 'You are not assigned to this session.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}

		if ( 'cancelled' === $session->status ) {
			return new \WP_Error( 'gg_already_cancelled', __( 'This session is already cancelled.', 'gather-grove-booking' ), [ 'status' => 409 ] );
		}

		// Optional reason (rule 172) — shown to clients, the rest of the
		// teaching team and the waitlist. The dashboard sends none today.
		$reason = sanitize_textarea_field( (string) ( $request['reason'] ?? '' ) );
		$result = ( new \GatherGrove\Booking\Services\SessionService() )->cancel_session( $session_id, $reason, [ 'source' => 'instructor' ] );

		if ( ! $result['cancelled'] ) {
			if ( 'already_cancelled' === $result['error'] ) {
				return new \WP_Error( 'gg_already_cancelled', __( 'This session is already cancelled.', 'gather-grove-booking' ), [ 'status' => 409 ] );
			}
			return new \WP_Error( 'gg_cancel_failed', __( 'The class could not be cancelled. Please try again.', 'gather-grove-booking' ), [ 'status' => 500 ] );
		}

		return new \WP_REST_Response( [
			'success' => true,
			'message' => __( 'Class cancelled. Booked clients will be notified.', 'gather-grove-booking' ),
		], 200 );
	}

	/**
	 * POST /instructor/sessions/{id}/message
	 *
	 * Lets an instructor email every confirmed participant of a session they
	 * teach (lead of record, active substitute, or co-instructor — the same
	 * authorization as check-in / walk-in / cancel). Delegates the send to
	 * {@see \GatherGrove\Booking\Services\ParticipantMessenger}, the shared
	 * path behind the admin Sessions page "Message Participants" action.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function message_participants( \WP_REST_Request $request ) {
		$instructor_post_id = self::resolve_instructor_post_id();
		$session_id         = (int) $request['id'];
		$subject            = sanitize_text_field( (string) ( $request['subject'] ?? '' ) );
		$message            = sanitize_textarea_field( (string) ( $request['message'] ?? '' ) );
		$send_copy          = (bool) ( $request['send_copy'] ?? false );

		if ( $session_id <= 0 ) {
			return new \WP_Error( 'gg_invalid_args', __( 'Invalid session.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( '' === $subject || '' === $message ) {
			return new \WP_Error( 'gg_invalid_args', __( 'Subject and message are required.', 'gather-grove-booking' ), [ 'status' => 400 ] );
		}

		if ( ! \GatherGrove\Booking\Services\SessionInstructors::teaches( $instructor_post_id, $session_id ) ) {
			return new \WP_Error( 'gg_forbidden', __( 'You are not assigned to this session.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}

		$result = \GatherGrove\Booking\Services\ParticipantMessenger::send( $session_id, $subject, $message, $send_copy );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( [
			'success' => true,
			'sent'    => $result['sent'],
			'failed'  => $result['failed'],
			'message' => sprintf(
				/* translators: 1: number of recipients the message was sent to, 2: number of failed sends */
				__( 'Message sent to %1$d participant(s). %2$d failed.', 'gather-grove-booking' ),
				$result['sent'],
				$result['failed']
			),
		], 200 );
	}

	/**
	 * POST /instructor/profile/photo — uploads a profile photo via the WP media library.
	 */
	public function update_photo( \WP_REST_Request $request ) {
		$post_id = self::resolve_instructor_post_id();
		$files   = $request->get_file_params();

		if ( empty( $files['photo'] ) ) {
			return new \WP_Error(
				'no_file',
				__( 'No photo provided.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		$file    = $files['photo'];
		$allowed = [ 'image/jpeg', 'image/png', 'image/webp' ];
		$finfo   = new \finfo( FILEINFO_MIME_TYPE );
		$mime    = $finfo->file( $file['tmp_name'] );

		if ( ! in_array( $mime, $allowed, true ) ) {
			return new \WP_Error(
				'invalid_type',
				__( 'Please upload a JPG, PNG or WebP image.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		if ( $file['size'] > 5 * 1024 * 1024 ) {
			return new \WP_Error(
				'too_large',
				__( 'Photo must be under 5MB.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = media_handle_upload( 'photo', 0 );

		if ( is_wp_error( $attachment_id ) ) {
			return new \WP_Error(
				'upload_failed',
				$attachment_id->get_error_message(),
				[ 'status' => 500 ]
			);
		}

		update_post_meta( $post_id, 'gg_instructor_photo_id', (int) $attachment_id );

		$photo_url = wp_get_attachment_image_url( (int) $attachment_id, 'thumbnail' ) ?: '';

		Logger::info( 'Instructor photo self-updated', [
			'post_id'       => $post_id,
			'user_id'       => get_current_user_id(),
			'attachment_id' => $attachment_id,
		] );

		return rest_ensure_response( [
			'success'   => true,
			'photo_url' => $photo_url,
			'photo_id'  => (int) $attachment_id,
		] );
	}
}
