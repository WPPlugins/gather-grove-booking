<?php
/**
 * Tells the studio what the every-other-week catch-up did, and asks about
 * the classes it could not move on its own (audit 2026-11 H3).
 *
 * See Services\BiweeklyCatchUp. Two parts:
 *   - classes moved without asking (nobody was booked): listed, dismissible;
 *   - classes that need a decision: each with "Move the dates" and "Keep
 *     these dates". Moving is a POST (it changes dates and may email people).
 *
 * @package GatherGrove\Booking\Admin\Notices
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use GatherGrove\Booking\Capabilities;
use GatherGrove\Booking\Services\BiweeklyCatchUp;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class BiweeklyCatchUpNotice {

	private const ACTION = 'gather_grove_biweekly_catchup';

	/** Registers hooks. Called from Admin::init(). */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
	}

	/** Handles Move / Keep / Dismiss. */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE_CATALOG ) ) {
			wp_die( esc_html__( 'You are not allowed to change class dates.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::ACTION );

		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		$key    = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';

		self::apply( $choice, $key );

		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	/**
	 * Carries out one button of the notice for the current user. The caller
	 * has verified the nonce; the capability is checked again here.
	 *
	 * @param string $choice 'move', 'keep' or 'dismiss'.
	 * @param string $key    Class-schedule key (move / keep).
	 * @return bool Whether anything was done.
	 */
	public static function apply( string $choice, string $key ): bool {
		if ( ! current_user_can( Capabilities::MANAGE_CATALOG ) ) {
			return false;
		}
		if ( 'dismiss' === $choice ) {
			BiweeklyCatchUp::dismiss();
			return true;
		}
		if ( in_array( $choice, [ 'move', 'keep' ], true ) ) {
			return BiweeklyCatchUp::decide( $key, $choice );
		}
		return false;
	}

	/** Renders the notice on Gather Grove screens. */
	public function maybe_render(): void {
		if ( ! $this->is_gg_screen() || ! current_user_can( Capabilities::MANAGE_CATALOG ) ) {
			return;
		}

		$state  = BiweeklyCatchUp::state();
		$blocks = (array) $state['blocks'];

		$moved   = empty( $state['dismissed'] )
			? array_filter( $blocks, static fn( array $b ): bool => BiweeklyCatchUp::STATE_MOVED_AUTO === ( $b['state'] ?? '' ) )
			: [];
		$pending = BiweeklyCatchUp::past_deadline()
			? []
			: array_filter( $blocks, static fn( array $b ): bool => BiweeklyCatchUp::STATE_NEEDS_DECISION === ( $b['state'] ?? '' ) );

		if ( [] === $moved && [] === $pending ) {
			return;
		}

		$emails = BiweeklyCatchUp::emails_booked_people();
		?>
		<div class="notice notice-warning gg-booking-notice">
			<p><strong><?php esc_html_e( 'Gather Grove — every-other-week classes after New Year', 'gather-grove-booking' ); ?></strong></p>
			<p>
				<?php esc_html_e( 'A scheduling bug put every-other-week classes on the wrong week from January 2027: a three-week gap after the last class of December, then every date one week late. This update fixes the rule. Dates already on your calendar are listed here.', 'gather-grove-booking' ); ?>
			</p>

			<?php if ( [] !== $pending ) : ?>
				<p><strong><?php esc_html_e( 'Your decision is needed', 'gather-grove-booking' ); ?></strong></p>
				<table class="widefat striped" style="max-width:980px;margin-bottom:8px;">
					<tbody>
					<?php foreach ( $pending as $key => $block ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $this->class_title( (int) $block['class_id'] ) ); ?></strong><br>
								<?php echo esc_html( $this->summary( $block ) ); ?><br>
								<em><?php echo esc_html( $this->why( $block ) ); ?></em>
							</td>
							<td style="white-space:nowrap;vertical-align:middle;">
								<?php $this->button( (string) $key, 'move', $this->move_label( $block, $emails ), true ); ?>
								<?php $this->button( (string) $key, 'keep', __( 'Keep these dates', 'gather-grove-booking' ), false ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description">
					<?php
					echo esc_html(
						$emails
							? __( 'Moving puts every date of that class one week earlier and sends each person booked the "class changed" email with the old and new time. Keeping leaves a one-time three-week gap and the class carries on from the dates it has.', 'gather-grove-booking' )
							: __( 'Moving puts every date of that class one week earlier. Your "class changed" email is switched off, so nobody booked will be emailed: tell them yourself, or switch it on first under Emails. Keeping leaves a one-time three-week gap and the class carries on from the dates it has.', 'gather-grove-booking' )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( [] !== $moved ) : ?>
				<p><strong><?php esc_html_e( 'Moved for you (nobody was booked)', 'gather-grove-booking' ); ?></strong></p>
				<ul style="margin:4px 0 8px 18px;list-style:disc;">
					<?php foreach ( $moved as $block ) : ?>
						<li>
							<strong><?php echo esc_html( $this->class_title( (int) $block['class_id'] ) ); ?></strong>:
							<?php echo esc_html( $this->summary( $block ) ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php $this->button( '', 'dismiss', __( 'Got it', 'gather-grove-booking' ), false ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One small POST form with one button.
	 */
	private function button( string $key, string $choice, string $label, bool $primary ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 6px 6px 0;">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="choice" value="<?php echo esc_attr( $choice ); ?>">
			<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<button type="submit" class="button <?php echo $primary ? 'button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/** @param array<string, mixed> $block */
	private function move_label( array $block, bool $emails ): string {
		$booked = (int) ( $block['booked'] ?? 0 );
		if ( $booked > 0 && $emails ) {
			return sprintf(
				/* translators: %d: number of bookings. */
				_n( 'Move the dates and email %d booking', 'Move the dates and email %d bookings', $booked, 'gather-grove-booking' ),
				$booked
			);
		}
		return __( 'Move the dates', 'gather-grove-booking' );
	}

	/** @param array<string, mixed> $block */
	private function summary( array $block ): string {
		$tz = (string) ( $block['tz'] ?? '' );
		return sprintf(
			/* translators: 1: number of dates, 2: the first date as it is now, 3: the first date after moving. */
			_n(
				'%1$d date from %2$s, which becomes %3$s.',
				'%1$d dates from %2$s, which becomes %3$s (and so on, each one week earlier).',
				(int) ( $block['sessions'] ?? 0 ),
				'gather-grove-booking'
			),
			(int) ( $block['sessions'] ?? 0 ),
			$this->day( (string) ( $block['first_old'] ?? '' ), $tz ),
			$this->day( (string) ( $block['first_new'] ?? '' ), $tz )
		);
	}

	/** @param array<string, mixed> $block */
	private function why( array $block ): string {
		$parts   = [];
		$booked  = (int) ( $block['booked'] ?? 0 );
		$waiting = (int) ( $block['waiting'] ?? 0 );
		if ( $booked > 0 ) {
			/* translators: %d: number of bookings. */
			$parts[] = sprintf( _n( '%d booking on these dates.', '%d bookings on these dates.', $booked, 'gather-grove-booking' ), $booked );
		}
		if ( $waiting > 0 ) {
			/* translators: %d: number of people on a waitlist. */
			$parts[] = sprintf( _n( '%d person on a waitlist.', '%d people on a waitlist.', $waiting, 'gather-grove-booking' ), $waiting );
		}
		if ( (int) ( $block['edited'] ?? 0 ) > 0 ) {
			$parts[] = __( 'Some of these dates were edited by hand.', 'gather-grove-booking' );
		}
		if ( (int) ( $block['conflicts'] ?? 0 ) > 0 ) {
			$parts[] = __( 'A week earlier, some dates would overlap another class in the same room or with the same instructor.', 'gather-grove-booking' );
		}
		return implode( ' ', $parts );
	}

	private function day( string $utc, string $tz ): string {
		if ( '' === $utc ) {
			return '';
		}
		try {
			$local = DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), '' !== $tz ? $tz : DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable $e ) {
			return $utc;
		}
		return wp_date( get_option( 'date_format' ), $local->getTimestamp(), $local->getTimezone() );
	}

	private function class_title( int $class_id ): string {
		$title = (string) get_the_title( $class_id );
		return '' !== $title ? $title : sprintf( '#%d', $class_id );
	}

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
