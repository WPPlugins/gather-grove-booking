<?php
/**
 * ManageLink — the private "Manage booking" link a client gets by email
 * (appointments-parity spec §4.3): reschedule or cancel without logging in.
 *
 * Possession of the link is the proof, as with BookingInvite: the token is a
 * truncated HMAC-SHA256 of the booking id keyed on wp_salt( 'auth' ), with
 * its own context string, so an invite token never opens a manage page and
 * nothing is stored. Rotating the salt retires every outstanding link.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

final class ManageLink {

	private const TOKEN_CONTEXT = 'gg_booking_manage:';

	private const TOKEN_LENGTH = 32;

	public static function token_for( int $booking_id ): string {
		if ( $booking_id <= 0 ) {
			return '';
		}

		return substr(
			hash_hmac( 'sha256', self::TOKEN_CONTEXT . $booking_id, wp_salt( 'auth' ) ),
			0,
			self::TOKEN_LENGTH
		);
	}

	/** The page URL (…/gather-grove-booking/manage/{id}/{token}/), or '' for no booking. */
	public static function url_for( int $booking_id ): string {
		$token = self::token_for( $booking_id );
		return '' === $token ? '' : home_url( '/gather-grove-booking/manage/' . $booking_id . '/' . $token . '/' );
	}

	/**
	 * Everything templates/manage-booking.php shows, from a booking loaded by
	 * AppointmentReschedule::load(). Times are in the studio's timezone.
	 *
	 * @return array<string, mixed>
	 */
	public static function view( object $booking, bool $as_staff = false ): array {
		$service_id = (int) $booking->service_id;
		$start      = (int) strtotime( (string) $booking->start_datetime . ' UTC' );
		$styles     = \GatherGrove\Booking\Admin\Settings\EmailSettings::get_styles();
		$logo_id    = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_logo_id', 0 );
		$cancelled  = in_array( (string) $booking->status, [ 'cancelled', 'late_cancel' ], true );
		$started    = $start <= time();
		$provider   = (int) get_post_meta( $service_id, 'gg_service_instructor_id', true );
		$location   = (int) get_post_meta( $service_id, 'gg_service_location_id', true );
		$bounds     = Slots\BookingRules::service_bounds( $service_id );
		$today      = (string) wp_date( 'Y-m-d' );

		return [
			'booking_id'    => (int) $booking->id,
			'service_id'    => $service_id,
			'service_name'  => get_the_title( $service_id ),
			'date_label'    => (string) wp_date( (string) get_option( 'date_format', 'F j, Y' ), $start ),
			'time_label'    => (string) wp_date( (string) get_option( 'time_format', 'g:i a' ), $start ),
			'current_date'  => (string) wp_date( 'Y-m-d', $start ),
			// The appointment keeps its length when it moves (ServiceLengths).
			'duration'      => Slots\ServiceLengths::minutes_between( (string) $booking->start_datetime, (string) $booking->end_datetime ),
			'provider_name' => $provider > 0 ? get_the_title( $provider ) : '',
			'location_name' => $location > 0 ? get_the_title( $location ) : '',
			'studio_name'   => (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) ),
			'logo_url'      => $logo_id > 0 ? (string) wp_get_attachment_image_url( $logo_id, 'medium' ) : '',
			'accent'        => (string) ( $styles['button_bg_color'] ?? '#4a7c59' ),
			'accent_text'   => (string) ( $styles['button_text_color'] ?? '#ffffff' ),
			'is_cancelled'  => $cancelled,
			'is_past'       => $started,
			'move_blocked'  => $cancelled || $started ? '' : AppointmentReschedule::can_move( $booking, $as_staff ),
			'late_cancel'   => ! $cancelled && ! $started && RefundTerms::is_late( RefundTerms::for_booking( $booking ), (string) $booking->start_datetime ),
			// A member of staff opening the link (the admin "Move" action):
			// writes go as them, so the cancellation window doesn't apply.
			'staff'         => $as_staff,
			'nonce'         => $as_staff ? wp_create_nonce( 'wp_rest' ) : '',
			'policy'        => (string) get_post_meta( $service_id, 'gg_service_cancellation_policy', true ),
			// Rule 184: the refund terms in plain words, the late-cancel line
			// they imply, and whether the client picks where money goes.
			'refund_terms'  => RefundTerms::describe( RefundTerms::for_booking( $booking ) ),
			'late_refunds'  => RefundTerms::late_refunds( RefundTerms::for_booking( $booking ) ),
			'late_fee'      => (int) RefundTerms::for_booking( $booking )['late_fee_percent'],
			'refund_choice' => ! $cancelled && ! $started && CancellationRefund::offers_choice( $booking ),
			'date_min'      => null !== $bounds['first'] && $bounds['first'] > $today ? $bounds['first'] : $today,
			'date_max'      => (string) ( $bounds['last'] ?? '' ),
			'rest_root'     => esc_url_raw( rest_url( 'gather-grove/v1/' ) ),
		];
	}

	/** Constant-time check. Malformed tokens fail without hashing. */
	public static function verify( int $booking_id, string $token ): bool {
		if ( $booking_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{' . self::TOKEN_LENGTH . '}$/', $token ) ) {
			return false;
		}

		return hash_equals( self::token_for( $booking_id ), $token );
	}
}
