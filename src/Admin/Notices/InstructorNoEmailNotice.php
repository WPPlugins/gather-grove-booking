<?php
/**
 * Admin notice: instructors who cannot receive booking notifications.
 *
 * WHY THIS EXISTS. An instructor post with no `gg_instructor_email` and no
 * linked user silently drops every booking notification addressed to them —
 * {@see \GatherGrove\Booking\Notifications\InstructorBookingEmail::load()}
 * logs and returns. That log was `Logger::info`, which is emitted only under
 * WP_DEBUG, so on a production site the failure was completely invisible: the
 * studio assigns an instructor, bookings arrive, and the instructor is simply
 * never told. Found on gathergrove.io 2026-07-29, where the site owner's own
 * instructor record had no contact identity.
 *
 * Reachability is decided by
 * {@see InstructorBookingEmail::resolve_recipient_email()} — the same resolver
 * the mailer uses, deliberately, so this notice can never disagree with what
 * actually happens at send time.
 *
 * Demo-seeded instructors are excluded: on a showroom install they would make
 * the notice permanently noisy and train the studio to ignore it.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Notifications\InstructorBookingEmail;
use GatherGrove\Booking\Services\DemoMode;

final class InstructorNoEmailNotice {

	private const DISMISS_TRANSIENT_PREFIX = 'gather_grove_instructor_email_notice_dismissed_';
	private const DISMISS_DURATION         = WEEK_IN_SECONDS;
	private const NONCE_ACTION             = 'gather_grove_dismiss_instructor_email_notice';

	/** Cache of the scan, so this costs one meta sweep per few minutes, not per page load. */
	private const CACHE_KEY = 'gather_grove_unreachable_instructors';
	private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/** Never list more than this many by name; the rest are summarised. */
	private const MAX_LISTED = 5;

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init',   [ $this, 'handle_dismiss' ] );

		// Any instructor save could fix (or cause) the condition.
		add_action( 'save_post_ggrove_instructor', [ self::class, 'flush_cache' ] );
		add_action( 'deleted_post',                [ self::class, 'flush_cache' ] );
	}

	/**
	 * Instructors that cannot receive mail, as [ id => title ].
	 *
	 * @return array<int, string>
	 */
	public static function unreachable_instructors(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$posts = get_posts(
			[
				'post_type'        => 'ggrove_instructor',
				'post_status'      => 'publish',
				'numberposts'      => 200,
				'fields'           => 'ids',
				'suppress_filters' => false,
				// Showroom seed data must not drive a real warning.
				'meta_query'       => [
					[
						'key'     => DemoMode::SEED_POST_META,
						'compare' => 'NOT EXISTS',
					],
				],
			]
		);

		$unreachable = [];
		foreach ( (array) $posts as $id ) {
			$id = (int) $id;
			if ( '' === InstructorBookingEmail::resolve_recipient_email( $id ) ) {
				$unreachable[ $id ] = (string) get_the_title( $id );
			}
		}

		set_transient( self::CACHE_KEY, $unreachable, self::CACHE_TTL );

		return $unreachable;
	}

	/** Drops the cached scan. */
	public static function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Renders the notice if conditions are met.
	 */
	public function maybe_render(): void {
		// The fix is editing an instructor, so ask what that editor asks (rule 169).
		if ( ! $this->is_gg_screen() || ! current_user_can( \GatherGrove\Booking\Capabilities::MANAGE_CATALOG ) ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( get_transient( self::DISMISS_TRANSIENT_PREFIX . $user_id ) ) {
			return;
		}

		$unreachable = self::unreachable_instructors();
		if ( [] === $unreachable ) {
			return;
		}

		$count       = count( $unreachable );
		$listed      = array_slice( $unreachable, 0, self::MAX_LISTED, true );
		$dismiss_url = wp_nonce_url(
			add_query_arg( 'gather_grove_dismiss_instructor_email_notice', '1' ),
			self::NONCE_ACTION
		);

		?>
		<div class="notice notice-warning gg-booking-notice">
			<p>
				<strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of instructors. */
							_n(
								'Gather Grove — %d instructor can’t receive booking notifications',
								'Gather Grove — %d instructors can’t receive booking notifications',
								$count,
								'gather-grove-booking'
							),
							$count
						)
					);
					?>
				</strong>
			</p>
			<p>
				<?php esc_html_e( 'They have no email address and no linked WordPress user, so booking, cancellation and reminder emails addressed to them are being skipped silently.', 'gather-grove-booking' ); ?>
			</p>
			<ul style="margin:4px 0 8px 18px;list-style:disc;">
				<?php foreach ( $listed as $id => $title ) : ?>
					<li>
						<a href="<?php echo esc_url( get_edit_post_link( $id ) ?? '' ); ?>">
							<?php echo esc_html( '' !== $title ? $title : sprintf( '#%d', $id ) ); ?>
						</a>
					</li>
				<?php endforeach; ?>
				<?php if ( $count > self::MAX_LISTED ) : ?>
					<li>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of additional instructors. */
								_n( '…and %d more', '…and %d more', $count - self::MAX_LISTED, 'gather-grove-booking' ),
								$count - self::MAX_LISTED
							)
						);
						?>
					</li>
				<?php endif; ?>
			</ul>
			<p>
				<?php esc_html_e( 'Add an email address on the instructor, or link them to a WordPress user.', 'gather-grove-booking' ); ?>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left:12px;font-size:12px;color:#6b7280;text-decoration:none;">
					<?php esc_html_e( 'Dismiss for 7 days', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handles the dismiss action — sets a per-user transient.
	 */
	public function handle_dismiss(): void {
		if ( empty( $_GET['gather_grove_dismiss_instructor_email_notice'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			set_transient(
				self::DISMISS_TRANSIENT_PREFIX . $user_id,
				'1',
				self::DISMISS_DURATION
			);
		}

		$redirect = remove_query_arg( [ 'gather_grove_dismiss_instructor_email_notice', '_wpnonce' ] );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Returns true when the current screen belongs to Gather Grove.
	 */
	private function is_gg_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		$screen_id = (string) ( $screen->id ?? '' );
		$post_type = (string) ( $screen->post_type ?? '' );

		if ( false !== strpos( $screen_id, 'gather-grove-booking' ) || false !== strpos( $screen_id, 'gg-booking-' ) ) {
			return true;
		}

		return in_array( $post_type, [ 'ggrove_class', 'ggrove_instructor', 'ggrove_location', 'ggrove_package', 'ggrove_waiver' ], true );
	}
}
