<?php
/**
 * REST controller for the /clients endpoints.
 *
 * Route prefix: gather-grove/v1/clients
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\BirthdayMonth;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Core\Support\ClientIp;

final class ClientsController {

	/**
	 * Registers REST routes via register_rest_route().
	 */
	public function register_routes(): void {
		$namespace = 'gather-grove/v1';

		// Every route below is first-person: the client id comes from the
		// session, never the request, so a logged-in check is the whole gate.
		// Written out at each site rather than hoisted into a variable so the
		// check stays visible — and verifiable — beside the route it protects.

		register_rest_route(
			$namespace,
			'/profile',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_profile' ],
					'permission_callback' => static function (): bool {
						return is_user_logged_in();
					},
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'update_profile' ],
					'permission_callback' => static function (): bool {
						return is_user_logged_in();
					},
				],
			]
		);

		register_rest_route(
			$namespace,
			'/profile/photo',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'update_photo' ],
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
			]
		);

		register_rest_route(
			$namespace,
			'/profile/notification-prefs',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_notification_prefs' ],
					'permission_callback' => static function (): bool {
						return is_user_logged_in();
					},
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'update_notification_prefs' ],
					'permission_callback' => static function (): bool {
						return is_user_logged_in();
					},
				],
			]
		);

		register_rest_route(
			$namespace,
			'/clients/check-email',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'check_email' ],
				// Logged-in only; the handler additionally IP-rate-limits to
				// neutralise email-enumeration (a logged-in client could
				// otherwise probe whether arbitrary emails have accounts).
				'permission_callback' => function (): bool {
					return is_user_logged_in();
				},
				'args'                => [
					'email'      => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
						'validate_callback' => function ( $value ): bool {
							return is_email( $value );
						},
					],
					'package_id' => [
						'required'          => false,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	/**
	 * GET /clients/check-email — checks if a user exists by email and whether
	 * they already own the specified package.
	 */
	public function check_email( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		// Rate limiting by IP — max 20 lookups per 60 seconds. Closes the
		// email-enumeration vector while leaving ample headroom for the
		// legitimate gift / household-link flows (which check 1–2 emails).
		$ip_hash       = ClientIp::bucket();
		$transient_key = 'gather_grove_checkemail_rl_' . $ip_hash;
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= 20 ) {
			return new \WP_Error(
				'rate_limited',
				__( 'Too many lookups. Please wait a moment and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}

		set_transient( $transient_key, $attempts + 1, 60 );

		$email      = strtolower( sanitize_email( (string) $request->get_param( 'email' ) ) );
		$package_id = absint( $request->get_param( 'package_id' ) ?? 0 );

		$user = get_user_by( 'email', $email );

		if ( ! $user ) {
			return rest_ensure_response( [
				'exists' => false,
				'owns'   => false,
			] );
		}

		// Get client_id from gg_clients.
		global $wpdb;
		$client = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d",
				DbTables::clients(),
				$user->ID
			)
		);

		$client_id = $client ? (int) $client->id : 0;

		
		// the free WordPress.org build, where no packages exist — $owns stays
		// false.
		$owns = false;
		

		$package_type = $package_id
			? get_post_meta( $package_id, 'gg_package_type', true )
			: '';

		// Deliberately returns only the booking-flow booleans — no display name
		// or client_id — so a logged-in user can't use this (rate-limited)
		// endpoint to resolve the real identity behind an arbitrary email.
		return rest_ensure_response( [
			'exists'       => true,
			'owns'         => $owns,
			'package_type' => $package_type,
		] );
	}

	/**
	 * GET /profile — returns the current user's profile data.
	 */
	public function get_profile(): \WP_REST_Response {
		global $wpdb;

		$user_id = get_current_user_id();
		$user    = wp_get_current_user();

		$client = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE user_id = %d",
				DbTables::clients(),
				$user_id
			)
		);

		$photo_url = '';
		if ( $client && ! empty( $client->photo_id ) ) {
			$photo_url = wp_get_attachment_image_url( (int) $client->photo_id, 'thumbnail' ) ?: '';
		}

		return rest_ensure_response( [
			'first_name'              => $user->first_name,
			'last_name'               => $user->last_name,
			'email'                   => $user->user_email,
			'phone'                   => $client->phone ?? '',
			'birthday'                => $client->birthday ?? '',
			'birth_month'             => BirthdayMonth::sanitize( $client->birth_month ?? null )
				?? BirthdayMonth::from_date( (string) ( $client->birthday ?? '' ) ),
			'bio'                     => $client->bio ?? '',
			'photo_url'               => $photo_url,
			'photo_id'                => (int) ( $client->photo_id ?? 0 ),
			'address_1'               => $client->address_1 ?? '',
			'address_2'               => $client->address_2 ?? '',
			'city'                    => $client->city ?? '',
			'state'                   => $client->state ?? '',
			'zip'                     => $client->zip ?? '',
			'country'                 => $client->country ?? 'US',
			'emergency_contact_name'  => $client->emergency_contact_name ?? '',
			'emergency_contact_phone' => $client->emergency_contact_phone ?? '',
		] );
	}

	/**
	 * POST /profile — updates the current user's profile data.
	 *
	 * Writes ONLY the fields present in the request (1.178.0). The previous
	 * version wrote every column on every save, so a field the form did not
	 * send was blanked: the My Account form has no address inputs, and each
	 * profile save wiped address_1/2, city, state and zip and reset country
	 * to US. The birthday is now a date OR a month depending on the studio's
	 * setting, which would have wiped the other one the same way.
	 */
	public function update_profile( \WP_REST_Request $request ): \WP_REST_Response {
		$user_id = get_current_user_id();

		$first_name = sanitize_text_field( (string) ( $request['first_name'] ?? '' ) );
		$last_name  = sanitize_text_field( (string) ( $request['last_name'] ?? '' ) );

		$current = wp_get_current_user();
		wp_update_user( [
			'ID'           => $user_id,
			'first_name'   => $first_name,
			'last_name'    => $last_name,
			'display_name' => trim( $first_name . ' ' . $last_name ) ?: $current->display_name,
		] );

		$data = [];

		$text_fields = [ 'phone', 'address_1', 'address_2', 'city', 'state', 'zip', 'country', 'emergency_contact_name', 'emergency_contact_phone' ];
		foreach ( $text_fields as $key ) {
			if ( $request->has_param( $key ) ) {
				$data[ $key ] = sanitize_text_field( (string) $request[ $key ] );
			}
		}
		if ( $request->has_param( 'bio' ) ) {
			$data['bio'] = sanitize_textarea_field( (string) $request['bio'] );
		}

		// A full date also sets its month, so birth_month never disagrees with
		// the date beside it (BirthdayMonth write invariant).
		if ( $request->has_param( 'birthday' ) ) {
			$birthday = sanitize_text_field( (string) $request['birthday'] );
			if ( $birthday && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $birthday ) ) {
				$birthday = '';
			}
			$data['birthday']    = $birthday ?: null;
			$data['birth_month'] = BirthdayMonth::from_date( $birthday );
		} elseif ( $request->has_param( 'birth_month' ) ) {
			// Month only: the date column is left alone. The effective month
			// reads birth_month first, so an older date cannot contradict it.
			$data['birth_month'] = BirthdayMonth::sanitize( $request['birth_month'] );
		}

		global $wpdb;
		$table = DbTables::clients();

		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d",
				$table,
				$user_id
			)
		);

		if ( $existing ) {
			if ( ! empty( $data ) ) {
				$wpdb->update( $table, $data, [ 'user_id' => $user_id ], null, [ '%d' ] );
			}
		} else {
			$data['user_id'] = $user_id;
			$wpdb->insert( $table, $data );
		}

		Logger::info( 'Client profile updated', [ 'user_id' => $user_id ] );

		return rest_ensure_response( [
			'success' => true,
			'message' => __( 'Profile updated successfully.', 'gather-grove-booking' ),
		] );
	}

	/**
	 * POST /profile/photo — uploads a profile photo via the WP media library.
	 */
	public function update_photo( \WP_REST_Request $request ) {
		$user_id = get_current_user_id();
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

		global $wpdb;
		$table = DbTables::clients();

		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE user_id = %d",
				$table,
				$user_id
			)
		);

		if ( $existing ) {
			$wpdb->update(
				$table,
				[ 'photo_id' => $attachment_id ],
				[ 'user_id' => $user_id ],
				[ '%d' ],
				[ '%d' ]
			);
		} else {
			$wpdb->insert(
				$table,
				[
					'user_id'  => $user_id,
					'photo_id' => $attachment_id,
				],
				[ '%d', '%d' ]
			);
		}

		$photo_url = wp_get_attachment_image_url( (int) $attachment_id, 'thumbnail' ) ?: '';

		Logger::info( 'Client photo updated', [
			'user_id'       => $user_id,
			'attachment_id' => $attachment_id,
		] );

		return rest_ensure_response( [
			'success'   => true,
			'photo_url' => $photo_url,
			'photo_id'  => (int) $attachment_id,
		] );
	}

	/**
	 * GET /profile/notification-prefs — returns the current user's per-type
	 * automation preferences plus the registry of toggleable types so the
	 * UI can render checkboxes without hardcoding the list.
	 *
	 * Operational and force_send types are returned in the registry but
	 * marked toggleable=false — those always send regardless of prefs and
	 * the UI should hide or disable them.
	 */
	public function get_notification_prefs(): \WP_REST_Response {
		global $wpdb;

		$user_id = get_current_user_id();
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, marketing_opt_in, notification_prefs
				 FROM %i
				 WHERE user_id = %d",
				DbTables::clients(),
				$user_id
			)
		);

		$prefs = [];
		if ( $row && ! empty( $row->notification_prefs ) ) {
			$decoded = json_decode( (string) $row->notification_prefs, true );
			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $k => $v ) {
					$prefs[ (string) $k ] = (bool) $v;
				}
			}
		}

		$types = [];
		foreach ( \GatherGrove\Booking\Automations\AutomationType::all() as $type => $meta ) {
			if ( 'client' !== $meta['audience'] ) {
				continue;
			}
			$toggleable = ! ( (bool) $meta['force_send'] || 'operational' === $meta['class'] );
			$types[]    = [
				'key'         => $type,
				'label'       => (string) $meta['label'],
				'description' => (string) $meta['description'],
				'toggleable'  => $toggleable,
				'enabled'     => array_key_exists( $type, $prefs ) ? $prefs[ $type ] : true,
			];
		}

		return rest_ensure_response( [
			// Both facts (rule 180): Booking's flag AND core's consent.
			'marketing_opt_in' => \GatherGrove\Booking\Services\MarketingConsent::is_subscribed(
				$row ? (int) ( $row->marketing_opt_in ?? 0 ) : 1,
				(int) $user_id
			),
			'types'            => $types,
		] );
	}

	/**
	 * POST /profile/notification-prefs — accepts a JSON object of
	 * { "{automation_type}": bool, ... } plus an optional
	 * "marketing_opt_in" boolean.
	 *
	 * Only known toggleable types are persisted. Unknown keys silently
	 * dropped so the client cannot inject arbitrary JSON into the column.
	 */
	public function update_notification_prefs( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$user_id = get_current_user_id();

		// Resolve gg_clients.id (rule 34).
		$client_id = ( new \GatherGrove\Booking\Services\ClientService() )->get_or_create( $user_id );
		if ( $client_id <= 0 ) {
			return rest_ensure_response( [ 'success' => false, 'reason' => 'client_not_resolvable' ] );
		}

		// Build whitelist of toggleable client-audience types.
		$toggleable = [];
		foreach ( \GatherGrove\Booking\Automations\AutomationType::all() as $type => $meta ) {
			if ( 'client' !== $meta['audience'] ) {
				continue;
			}
			if ( $meta['force_send'] || 'operational' === $meta['class'] ) {
				continue;
			}
			$toggleable[] = $type;
		}

		$incoming = (array) ( $request['types'] ?? [] );
		$clean    = [];
		foreach ( $incoming as $type => $enabled ) {
			$type = (string) $type;
			if ( ! in_array( $type, $toggleable, true ) ) {
				continue;
			}
			$clean[ $type ] = (bool) $enabled;
		}

		$data    = [ 'notification_prefs' => wp_json_encode( $clean ) ];
		$formats = [ '%s' ];

		$wpdb->update(
			DbTables::clients(),
			$data,
			[ 'id' => $client_id ],
			$formats,
			[ '%d' ]
		);

		// The member's own switch writes BOTH facts (rule 180): Booking's flag
		// and core's consent — so turning it back on after an unsubscribe
		// link really resubscribes them, in Booking and in Pulse.
		if ( $request->has_param( 'marketing_opt_in' ) ) {
			\GatherGrove\Booking\Services\MarketingConsent::set_subscribed(
				$client_id,
				(bool) $request->get_param( 'marketing_opt_in' ),
				'booking_profile'
			);
		}

		return rest_ensure_response( [
			'success' => true,
			'count'   => count( $clean ),
		] );
	}
}
