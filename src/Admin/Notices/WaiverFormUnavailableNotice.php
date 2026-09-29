<?php
/**
 * Admin notice: a form waiver checkout cannot show, so bookings that need it
 * are being refused (#308).
 *
 * WHY THIS EXISTS. A waiver that delegates to a Gather Grove Forms form is
 * completed inline in checkout. When that cannot happen — Forms deactivated
 * or older than 1.33.0, the form archived or deleted, or the form set up to
 * take a payment — the owner's decision is to BLOCK the booking rather than
 * fall back to a checkbox (a checkbox against the form's introduction would
 * attest to nothing). The customer only sees "This class needs a waiver we
 * can't show right now. Please contact the studio." So the studio must hear
 * about it here, naming the waiver and the form, or they learn from a
 * confused customer.
 *
 * Live, not event-recorded: it reads the same
 * {@see FormsBridge::waiver_form_status()} the gate reads, so it can never
 * disagree with what checkout does, and it clears itself the moment the
 * problem is fixed. Not dismissible — every booking that needs the waiver is
 * failing while it shows.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\FormsBridge;
use GatherGrove\Booking\Services\WaiverService;

final class WaiverFormUnavailableNotice {

	private const CACHE_KEY = 'gather_grove_waiver_form_problems';
	private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );

		// Anything that could fix (or cause) the condition.
		add_action( 'save_post_ggrove_waiver', [ self::class, 'flush_cache' ] );
		add_action( 'activated_plugin', [ self::class, 'flush_cache' ] );
		add_action( 'deactivated_plugin', [ self::class, 'flush_cache' ] );
		add_action( 'upgrader_process_complete', [ self::class, 'flush_cache' ] );
	}

	/**
	 * Active, published form waivers checkout cannot show, as
	 * `[ waiver_id => [ title, form_uuid, status ] ]`.
	 *
	 * @return array<int, array{title: string, form_uuid: string, status: string}>
	 */
	public static function problems(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$ids = get_posts(
			[
				'post_type'        => 'ggrove_waiver',
				'post_status'      => 'publish',
				'numberposts'      => 100,
				'fields'           => 'ids',
				'suppress_filters' => false,
				'meta_query'       => [
					[
						'key'     => 'gg_waiver_form_uuid',
						'value'   => '',
						'compare' => '!=',
					],
					[
						'key'   => 'gg_waiver_active',
						'value' => '1',
					],
				],
			]
		);

		$problems = [];
		foreach ( (array) $ids as $id ) {
			$id     = (int) $id;
			$status = FormsBridge::waiver_form_status( $id );
			if ( FormsBridge::STATUS_OK !== $status ) {
				$problems[ $id ] = [
					'title'     => (string) get_the_title( $id ),
					'form_uuid' => WaiverService::form_uuid( $id ),
					'status'    => $status,
				];
			}
		}

		set_transient( self::CACHE_KEY, $problems, self::CACHE_TTL );

		return $problems;
	}

	public static function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	public function maybe_render(): void {
		if ( ! current_user_can( \GatherGrove\Booking\Capabilities::MANAGE_WAIVERS ) || ! $this->is_relevant_screen() ) {
			return;
		}

		$problems = self::problems();
		if ( [] === $problems ) {
			return;
		}
		?>
		<div class="notice notice-error gg-booking-notice">
			<p>
				<strong><?php esc_html_e( 'Gather Grove — bookings that need these waivers are being refused', 'gather-grove-booking' ); ?></strong>
			</p>
			<p>
				<?php esc_html_e( 'Each waiver below is completed as a form inside checkout, and checkout cannot show its form right now. Customers are told to contact the studio.', 'gather-grove-booking' ); ?>
			</p>
			<ul style="margin:4px 0 8px 18px;list-style:disc;">
				<?php foreach ( $problems as $id => $problem ) : ?>
					<li>
						<a href="<?php echo esc_url( get_edit_post_link( (int) $id ) ?? '' ); ?>">
							<?php echo esc_html( '' !== $problem['title'] ? $problem['title'] : sprintf( '#%d', (int) $id ) ); ?>
						</a>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: Forms form id, 2: reason */
								__( ' — form %1$s: %2$s', 'gather-grove-booking' ),
								$problem['form_uuid'],
								FormsBridge::status_label( $problem['status'] )
							)
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/** Gather Grove screens, the dashboard and Plugins (where Forms is switched off). */
	private function is_relevant_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		$screen_id = (string) ( $screen->id ?? '' );
		$post_type = (string) ( $screen->post_type ?? '' );

		if ( in_array( $screen_id, [ 'dashboard', 'plugins' ], true ) ) {
			return true;
		}

		if ( false !== strpos( $screen_id, 'gather-grove' ) || false !== strpos( $screen_id, 'gg-booking-' ) ) {
			return true;
		}

		return 0 === strpos( $post_type, 'ggrove_' );
	}
}
