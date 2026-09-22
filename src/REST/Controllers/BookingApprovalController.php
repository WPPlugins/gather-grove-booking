<?php
/**
 * REST endpoints for the booking approval workflow (rule 125).
 *
 * Routes:
 *   GET  /gather-grove/v1/bookings/{id}/approve|reject — SAFE: renders a
 *        confirmation page only; never decides. Email links land here.
 *   POST /gather-grove/v1/bookings/{id}/approve
 *   POST /gather-grove/v1/bookings/{id}/reject  (accepts optional `reason`)
 *
 * The decision executes ONLY on POST. GETs must be safe: email security
 * scanners pre-fetch every link in staff emails, and a scanner auto-rejected
 * real membership requests on 2026-07-12 when GET still decided. The confirm
 * page's button re-POSTs the same signed token (hidden field, `landing=1`
 * so the form gets the HTML result page; admin AJAX still gets JSON).
 *
 * Authentication is either:
 *   - a signed token in the URL (`?token=...`) issued by
 *     ApprovalService::generate_token() and embedded in the email
 *     approval-request link, OR
 *   - a logged-in user with `gg_manage_bookings` capability OR matching
 *     instructor_id on the session (instructor-portal flow).
 *
 * Token comparison uses `hash_equals()` per rule 63. Tokens are
 * naturally one-shot because the booking's status flip changes the
 * row's state — but they're also bound to the booking's created_at, so
 * a re-issued booking with the same ID would need a fresh token.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ApprovalService;

final class BookingApprovalController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/bookings/(?P<id>[\w-]+)/approve',
			[
				// GET renders the confirmation page (safe — email links,
				// which scanners pre-fetch, land there). POST executes the
				// decision: from the confirm page's button (landing=1 →
				// HTML result) or admin AJAX (→ JSON).
				//
				// `id` accepts either the legacy auto-increment integer
				// OR the uuid public handle (Session D alignment); the
				// callback resolves via `Booking::resolve_handle()`.
				'methods'             => 'GET, POST',
				'callback'            => [ $this, 'approve' ],
				// Auth happens INSIDE the callback because we accept either
				// a signed token (no logged-in user required) or a cap
				// check. Returning __return_true here defers to that check.
				'permission_callback' => '__return_true',
				'args'                => [
					'id'      => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'token'   => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'landing' => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/bookings/(?P<id>[\w-]+)/reject',
			[
				// GET renders the confirmation page (safe); POST decides.
				// See the approve route above for the full rationale.
				'methods'             => 'GET, POST',
				'callback'            => [ $this, 'reject' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id'      => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'token'   => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'reason'  => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'landing' => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	public function approve( \WP_REST_Request $request ): \WP_REST_Response {
		$booking_id = Booking::resolve_handle( $request->get_param( 'id' ) );
		$token      = (string) $request->get_param( 'token' );
		$is_get     = 'GET' === $request->get_method();

		$auth = $this->authorize( $booking_id, $token );
		if ( is_wp_error( $auth ) ) {
			$http = (int) ( $auth->get_error_data( $auth->get_error_code() )['status'] ?? 403 );
			if ( $is_get ) {
				$this->render_html_landing( 'error', $auth->get_error_message(), $booking_id, 'approve' );
				exit;
			}
			return rest_ensure_response(
				new \WP_REST_Response( [ 'message' => $auth->get_error_message() ], $http )
			);
		}

		// Safe GET: never decide — render the confirm page whose button
		// POSTs back here (scanners pre-fetch email links; POSTs are human).
		if ( $is_get ) {
			$this->render_confirm_page( $booking_id, 'approve', $token );
			exit;
		}

		$result      = ApprovalService::approve( $booking_id, (int) ( $auth['user_id'] ?? 0 ) );
		$status_code = 'ok' === $result['status'] ? 200 : 400;

		if ( '1' === (string) $request->get_param( 'landing' ) ) {
			$this->render_html_landing( $result['status'], $result['message'], $booking_id, 'approve' );
			exit;
		}

		return rest_ensure_response(
			new \WP_REST_Response(
				[
					'status'  => $result['status'],
					'message' => $result['message'],
				],
				$status_code
			)
		);
	}

	public function reject( \WP_REST_Request $request ): \WP_REST_Response {
		$booking_id = Booking::resolve_handle( $request->get_param( 'id' ) );
		$token      = (string) $request->get_param( 'token' );
		$reason     = (string) $request->get_param( 'reason' );
		$is_get     = 'GET' === $request->get_method();

		$auth = $this->authorize( $booking_id, $token );
		if ( is_wp_error( $auth ) ) {
			$http = (int) ( $auth->get_error_data( $auth->get_error_code() )['status'] ?? 403 );
			if ( $is_get ) {
				$this->render_html_landing( 'error', $auth->get_error_message(), $booking_id, 'reject' );
				exit;
			}
			return rest_ensure_response(
				new \WP_REST_Response( [ 'message' => $auth->get_error_message() ], $http )
			);
		}

		// Safe GET: never decide — see approve().
		if ( $is_get ) {
			$this->render_confirm_page( $booking_id, 'reject', $token );
			exit;
		}

		$result      = ApprovalService::reject( $booking_id, (int) ( $auth['user_id'] ?? 0 ), $reason );
		$status_code = 'ok' === $result['status'] ? 200 : 400;

		if ( '1' === (string) $request->get_param( 'landing' ) ) {
			$this->render_html_landing( $result['status'], $result['message'], $booking_id, 'reject' );
			exit;
		}

		return rest_ensure_response(
			new \WP_REST_Response(
				[
					'status'  => $result['status'],
					'message' => $result['message'],
				],
				$status_code
			)
		);
	}

	/**
	 * Renders the safe-GET confirm page: shows what's about to happen and a
	 * button that POSTs the decision back to this route (signed token +
	 * landing=1 as hidden fields). Email links land here, so a link-scanner's
	 * pre-fetch renders this page and changes nothing. Exits after emitting.
	 *
	 * @param string $action 'approve' | 'reject'.
	 */
	private function render_confirm_page( int $booking_id, string $action, string $token ): void {
		$studio_name = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		$is_approve = 'approve' === $action;
		$accent     = $is_approve ? '#4a7c59' : '#b32d2e';
		$banner     = $is_approve ? __( 'Approve this booking?', 'gather-grove-booking' ) : __( 'Reject this booking?', 'gather-grove-booking' );
		$button     = $is_approve ? __( 'Approve booking', 'gather-grove-booking' ) : __( 'Reject booking', 'gather-grove-booking' );
		$form_url   = rest_url( self::NAMESPACE . "/bookings/{$booking_id}/{$action}" );

		$page_title = sprintf(
			/* translators: %s: confirm question — Approve this booking? / Reject this booking? */
			__( '%s — Gather Grove', 'gather-grove-booking' ),
			$banner
		);

		status_header( 200 );
		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $page_title ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body style="--gg-color-accent: <?php echo esc_attr( $accent ); ?>;">
	<div class="gg-card">
		<span class="gg-badge"><?php echo esc_html( $is_approve ? __( 'Approval', 'gather-grove-booking' ) : __( 'Rejection', 'gather-grove-booking' ) ); ?></span>
		<h1 class="gg-booking-h1"><?php echo esc_html( $banner ); ?></h1>
		<p class="gg-booking-meta">
			<?php
			printf(
				/* translators: %d: booking ID */
				esc_html__( 'Booking #%d', 'gather-grove-booking' ),
				(int) $booking_id
			);
			?>
		</p>
		<form method="post" action="<?php echo esc_url( $form_url ); ?>">
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
			<input type="hidden" name="landing" value="1">
			<?php if ( ! $is_approve ) : ?>
				<p>
					<label for="gg-reject-reason" class="gg-booking-msg"><?php esc_html_e( 'Reason (optional, shared with the client):', 'gather-grove-booking' ); ?></label><br>
					<textarea id="gg-reject-reason" name="reason" rows="3" style="width:100%;max-width:28rem;"></textarea>
				</p>
			<?php endif; ?>
			<p>
				<button type="submit" class="gg-booking-btn"><?php echo esc_html( $button ); ?></button>
				<a class="gg-booking-btn gg-booking-btn--secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=gg-booking-bookings' ) ); ?>">
					<?php esc_html_e( 'Review in Bookings admin instead', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</form>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
	}

	/**
	 * Renders a self-contained HTML confirmation page after an
	 * email-link approve/reject. Exits PHP after emitting so the REST
	 * framework doesn't try to wrap or serialize anything.
	 *
	 * @param string $status     'ok' | 'error'
	 * @param string $message    Human-readable result message.
	 * @param int    $booking_id The booking that was acted on (0 if
	 *                           the action errored before resolving).
	 * @param string $action     'approve' | 'reject' — used for the
	 *                           page heading.
	 */
	private function render_html_landing( string $status, string $message, int $booking_id, string $action ): void {
		$studio_name = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		$is_ok = 'ok' === $status;
		// HTTP status that matches the operation outcome — most clients
		// (including email-link previews) ignore it for body-render
		// scenarios but it's the right thing to set.
		status_header( $is_ok ? 200 : 400 );

		$accent = $is_ok ? '#4a7c59' : '#b32d2e';
		$banner = $is_ok
			? ( 'approve' === $action ? __( 'Booking approved', 'gather-grove-booking' ) : __( 'Booking rejected', 'gather-grove-booking' ) )
			: __( 'Action failed', 'gather-grove-booking' );

		$bookings_admin_url = admin_url( 'admin.php?page=gg-booking-bookings' );

		$page_title = sprintf(
			/* translators: %s: action — Approved / Rejected / Failed */
			__( '%s — Gather Grove', 'gather-grove-booking' ),
			$banner
		);

		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $page_title ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body style="--gg-color-accent: <?php echo esc_attr( $accent ); ?>;">
	<div class="gg-card">
		<span class="gg-badge"><?php echo esc_html( 'approve' === $action ? __( 'Approval', 'gather-grove-booking' ) : __( 'Rejection', 'gather-grove-booking' ) ); ?></span>
		<h1 class="gg-booking-h1"><?php echo esc_html( $banner ); ?></h1>
		<p class="gg-booking-msg"><?php echo esc_html( $message ); ?></p>
		<?php if ( $booking_id > 0 ) : ?>
			<p class="gg-booking-meta">
				<?php
				printf(
					/* translators: %d: booking ID */
					esc_html__( 'Booking #%d', 'gather-grove-booking' ),
					(int) $booking_id
				);
				?>
			</p>
		<?php endif; ?>
		<p>
			<a class="gg-booking-btn" href="<?php echo esc_url( $bookings_admin_url ); ?>">
				<?php esc_html_e( 'Open Bookings admin', 'gather-grove-booking' ); ?>
			</a>
			<a class="gg-booking-btn gg-booking-btn--secondary" href="<?php echo esc_url( home_url( '/' ) ); ?>">
				<?php esc_html_e( 'Go to site', 'gather-grove-booking' ); ?>
			</a>
		</p>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
	}

	/**
	 * Authorizes the request via signed-token OR capability/instructor
	 * ownership. Returns the resolved acting user_id (0 for token-only
	 * requests) on success, or WP_Error on failure.
	 *
	 * @return array{user_id:int}|\WP_Error
	 */
	private function authorize( int $booking_id, string $token ) {
		// 1. Signed-token path. Used by email links — no logged-in user
		//    required. Token shape: ApprovalService::generate_token().
		if ( '' !== $token && ApprovalService::verify_token( $booking_id, $token ) ) {
			return [ 'user_id' => (int) get_current_user_id() ]; // 0 when not logged in.
		}

		// 2. Capability path. Studio admins / managers approve from the
		//    Bookings admin page; instructors approve from their portal.
		if ( is_user_logged_in() ) {
			if ( current_user_can( 'gg_manage_bookings' ) ) {
				return [ 'user_id' => (int) get_current_user_id() ];
			}

			// Instructor ownership — they can approve bookings on sessions
			// they're the active instructor for. Mirrors the
			// InstructorController authorization pattern (rule 94: primary
			// instructor or active sub).
			$booking = Booking::find( $booking_id );
			if ( null !== $booking ) {
				$session_row = $this->load_session_row( (int) $booking->session_id );
				if ( null !== $session_row && $this->is_session_instructor( $session_row, (int) get_current_user_id() ) ) {
					return [ 'user_id' => (int) get_current_user_id() ];
				}
			}
		}

		return new \WP_Error(
			'gg_approval_unauthorized',
			__( 'You are not allowed to approve or reject this booking.', 'gather-grove-booking' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * Loads the session row needed for the instructor-ownership check.
	 */
	private function load_session_row( int $session_id ): ?object {
		if ( $session_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, instructor_id, sub_instructor_id, is_substitute
				 FROM %i
				 WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * True when the current user is the session's active instructor —
	 * primary when not substituted, sub_instructor when substituted.
	 * Mirrors rule 51 + rule 94's behaviour so the instructor portal +
	 * approval REST stay in lock-step.
	 */
	private function is_session_instructor( object $session_row, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$active_instructor_post_id = ( (int) $session_row->is_substitute === 1 && (int) ( $session_row->sub_instructor_id ?? 0 ) > 0 )
			? (int) $session_row->sub_instructor_id
			: (int) $session_row->instructor_id;

		if ( $active_instructor_post_id <= 0 ) {
			return false;
		}

		$linked_user_id = (int) get_post_meta( $active_instructor_post_id, 'gg_instructor_user_id', true );
		return $linked_user_id > 0 && $linked_user_id === $user_id;
	}
}
