<?php
/**
 * Public signing page for guest-seat waivers (Me + Guests, rule 130
 * extension).
 *
 * A named guest on a group booking isn't present at checkout, so their
 * seat is flagged "waiver pending" and — when the buyer supplied an email
 * — they receive a signing link pointing here:
 *
 *   GET  /gather-grove/v1/bookings/{handle}/guest-waiver?token=…  → HTML page
 *        showing every required-but-unsigned waiver with a sign form.
 *   POST same route → records the signature(s) against the guest's own
 *        client row via WaiverService::sign(), clears the pending note on
 *        the seat, and re-renders the page in its signed state.
 *
 * Auth is a signed token bound to the child booking's created_at
 * (hash_equals per rule 63) — the link works without any login. The route
 * only ever operates on guest child rows (parent_booking_id set), so it
 * cannot be used to sign for arbitrary clients.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Utilities\Logger;

final class GuestWaiverController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/bookings/(?P<id>[\w-]+)/guest-waiver',
			[
				// GET renders the signing page (email link click); POST is the
				// page's own form submit. Both are token-authenticated inside
				// the callback — no login exists for a guest attendee.
				'methods'             => 'GET, POST',
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id'    => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'token' => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Mints the signing-link token. Bound to the child booking + created_at,
	 * namespaced so it can't collide with approval tokens for the same row.
	 */
	public static function generate_token( int $booking_id, string $created_at ): string {
		return wp_hash( $booking_id . '|' . $created_at . '|guest-waiver' );
	}

	public static function verify_token( int $booking_id, string $supplied ): bool {
		if ( $booking_id <= 0 || '' === $supplied ) {
			return false;
		}
		$booking = Booking::find( $booking_id );
		if ( null === $booking ) {
			return false;
		}
		return hash_equals( self::generate_token( $booking_id, (string) $booking->created_at ), $supplied );
	}

	/**
	 * Builds the public signing URL for a guest child booking row.
	 */
	public static function signing_url( object $booking ): string {
		$handle = ! empty( $booking->uuid ) ? rawurlencode( (string) $booking->uuid ) : (string) $booking->id;
		$token  = self::generate_token( (int) $booking->id, (string) $booking->created_at );

		return rest_url( sprintf( 'gather-grove/v1/bookings/%s/guest-waiver?token=%s', $handle, rawurlencode( $token ) ) );
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$booking_id = Booking::resolve_handle( $request->get_param( 'id' ) );
		$token      = (string) $request->get_param( 'token' );

		$booking = $booking_id > 0 ? Booking::find( $booking_id ) : null;

		if ( null === $booking
			|| empty( $booking->parent_booking_id )
			|| (int) ( $booking->client_id ?? 0 ) <= 0
			|| ! self::verify_token( $booking_id, $token )
		) {
			$this->render_page(
				'error',
				sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'This signing link is not valid. Please contact %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
				[],
				''
			);
			exit;
		}

		$guest_client_id = (int) $booking->client_id;
		$class_id        = $this->resolve_class_id( (int) $booking->session_id );
		$guest_name      = \GatherGrove\Booking\Services\ClientService::display_name( $guest_client_id );

		// POST = the page's own sign form. Record a signature for every
		// still-unsigned required waiver, then fall through to render the
		// (now signed) state.
		if ( 'POST' === $request->get_method() ) {
			$unsigned = WaiverService::unsigned_waiver_ids_for( $guest_client_id, $class_id );
			$signed   = 0;

			foreach ( $unsigned as $wid ) {
				$display = WaiverService::get_waiver_for_display( (int) $wid );
				// #307: a form waiver is never signed by this agree box — its
				// text is an introduction, not the agreement.
				if ( null === $display || ! empty( $display['form_backed'] ) ) {
					continue;
				}
				$row_id = WaiverService::sign(
					$guest_client_id,
					(int) $wid,
					(string) $display['version'],
					isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : ''
				);
				if ( $row_id > 0 ) {
					++$signed;
				}
			}

			if ( $signed > 0 ) {
				$this->clear_pending_note( $booking );
				Logger::info( 'Guest waiver(s) signed via emailed link', [
					'booking_id'      => $booking_id,
					'guest_client_id' => $guest_client_id,
					'signed'          => $signed,
				] );
			}
		}

		$still_unsigned = WaiverService::unsigned_waiver_ids_for( $guest_client_id, $class_id );

		if ( empty( $still_unsigned ) ) {
			$this->render_page(
				'signed',
				$guest_name
					? sprintf(
						/* translators: %s: guest name */
						__( 'All set, %s — your waiver is signed. See you in class!', 'gather-grove-booking' ),
						$guest_name
					)
					: __( 'All set — your waiver is signed. See you in class!', 'gather-grove-booking' ),
				[],
				''
			);
			exit;
		}

		$waivers = [];
		foreach ( $still_unsigned as $wid ) {
			$display = WaiverService::get_waiver_for_display( (int) $wid );
			if ( null !== $display ) {
				$waivers[] = $display;
			}
		}

		$this->render_page(
			'form',
			$guest_name
				? sprintf(
					/* translators: 1: guest name, 2: class title */
					__( 'Hi %1$s — please review and sign the waiver below for %2$s.', 'gather-grove-booking' ),
					$guest_name,
					(string) get_the_title( $class_id )
				)
				: sprintf(
					/* translators: %s: class title */
					__( 'Hi! Please review and sign the waiver below for %s.', 'gather-grove-booking' ),
					(string) get_the_title( $class_id )
				),
			$waivers,
			self::signing_url( $booking )
		);
		exit;
	}

	private function resolve_class_id( int $session_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT class_id FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
	}

	/**
	 * Removes the "⚠ Waiver pending (guest seat)" line from the child
	 * booking's notes once the guest has signed, so rosters and admin views
	 * stop flagging a collected signature.
	 */
	private function clear_pending_note( object $booking ): void {
		global $wpdb;

		$notes = (string) ( $booking->notes ?? '' );
		if ( '' === $notes ) {
			return;
		}

		// Shared with the any-route clean-up (WaiverPendingNotes, 1.188.0) so
		// the two cannot disagree about what a pending line looks like.
		$wpdb->update(
			DbTables::bookings(),
			[
				'notes'      => \GatherGrove\Booking\Services\WaiverPendingNotes::strip( $notes, 'Waiver pending (guest seat)' ),
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'id' => (int) $booking->id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Renders the self-contained signing page (mirrors the approval-landing
	 * pattern — no theme, no login). Exits are handled by the caller.
	 *
	 * @param string $state    'form' | 'signed' | 'error'
	 * @param string $message  Lead message.
	 * @param array<int, array{title:string, content:string, version:string}> $waivers
	 * @param string $post_url Form action URL (form state only).
	 */
	private function render_page( string $state, string $message, array $waivers, string $post_url ): void {
		$studio_name = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		status_header( 'error' === $state ? 403 : 200 );

		$accent = 'error' === $state ? '#b32d2e' : '#4a7c59';
		$banner = 'form' === $state
			? __( 'Sign your waiver', 'gather-grove-booking' )
			: ( 'signed' === $state ? __( 'Waiver signed', 'gather-grove-booking' ) : __( 'Link not valid', 'gather-grove-booking' ) );

		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $banner . ' — ' . $studio_name ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body style="--gg-color-accent: <?php echo esc_attr( $accent ); ?>;">
	<div class="gg-card gg-card--waiver">
		<span class="gg-badge"><?php esc_html_e( 'Waiver', 'gather-grove-booking' ); ?></span>
		<h1 class="gg-booking-h1"><?php echo esc_html( $banner ); ?></h1>
		<p class="gg-booking-msg"><?php echo esc_html( $message ); ?></p>

		<?php if ( 'form' === $state ) : ?>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php
				// ⚠ 1.91.0's lesson, applied to a plain form POST. Core's
				// rest_cookie_check_errors() treats an ABSENT nonce as an
				// anonymous request but rejects a PRESENT-and-invalid one. A
				// real guest is logged out and must therefore send none — but
				// anyone who happens to BE logged in (staff opening a guest's
				// link to check it; a member added as somebody else's guest)
				// carries a login cookie, and without a nonce their submit
				// 403s as "Cookie check failed" on a page that looks perfect.
				// Emitting it unconditionally would break the guests this
				// route exists for, so it is conditional — the same shape as
				// Core\REST\Nonce::for_output() on the front-end surfaces.
				if ( is_user_logged_in() ) {
					wp_nonce_field( 'wp_rest', '_wpnonce', false );
				}
				?>
				<?php $has_plain = false; ?>
				<?php foreach ( $waivers as $waiver ) : ?>
					<div class="gg-waiver-doc">
						<h3><?php echo esc_html( (string) $waiver['title'] ); ?></h3>
						<?php echo wp_kses_post( (string) $waiver['content'] ); ?>
						<?php if ( ! empty( $waiver['form_backed'] ) ) : ?>
							<p><em><?php esc_html_e( 'This one is completed as a form — the studio will help you with it at your visit.', 'gather-grove-booking' ); ?></em></p>
						<?php else : ?>
							<?php $has_plain = true; ?>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>

				<?php if ( $has_plain ) : ?>
				<label class="gg-waiver-agree">
					<input type="checkbox" required>
					<span><?php esc_html_e( 'I have read, understood, and agree to the waiver(s) above, and I am signing on my own behalf.', 'gather-grove-booking' ); ?></span>
				</label>

				<p>
					<button type="submit" class="gg-booking-btn">
						<?php esc_html_e( 'Sign waiver', 'gather-grove-booking' ); ?>
					</button>
				</p>
				<?php endif; ?>
			</form>
		<?php endif; ?>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
	}
}
