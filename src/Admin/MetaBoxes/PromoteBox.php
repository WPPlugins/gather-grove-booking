<?php
/**
 * "Promote" side box on the class editor (rule 177, 1.207.0).
 *
 * Three states, decided before the box is even registered — a box with
 * nothing to say is never added:
 *
 *   1. No promoter plugin is active → one line inviting the studio to
 *      install Pulse, shown ONLY to people who can activate plugins.
 *   2. A promoter is active and this person may promote
 *      (`PromotableRegistry::can_promote()`, answered by the promoter) →
 *      "Promote this class", or — when a promotion is already running —
 *      its status, the date promoted (drop-in classes), the next email,
 *      sign-ups so far and a "Manage promotion" link. With a promoter on
 *      core 0.68.0 results (rule 178) the sign-ups line becomes "5 sign-ups
 *      · $427.50 from this promotion (+2 after an email)" plus "Reached 70 ·
 *      3 used the code".
 *   3. Otherwise → nothing.
 *
 * Booking never names the promoter's caps, screens or classes: every
 * answer comes through core's registry. Without core 0.67.0 (a stale
 * sibling won arbitration) the box never appears.
 *
 * @package GatherGrove\Booking\Admin\MetaBoxes
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\MetaBoxes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Integrations\Promotable\Registrar;
use GatherGrove\Booking\Utilities\LabelHelper;

final class PromoteBox {

	public const BOX_ID = 'gg_class_promote';

	public const STATE_NONE    = 'none';
	public const STATE_INSTALL = 'install';
	public const STATE_UNSAVED = 'unsaved';
	public const STATE_PROMOTE = 'promote';
	public const STATE_RUNNING = 'running';

	private const POST_TYPE = 'ggrove_class';

	public function init(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, [ $this, 'register' ] );
	}

	/**
	 * Adds the box when there is something to show this person.
	 *
	 * @param \WP_Post $post The class being edited.
	 */
	public function register( $post ): void {
		if ( ! $post instanceof \WP_Post || self::STATE_NONE === self::state( $post ) ) {
			return;
		}
		add_meta_box(
			self::BOX_ID,
			__( 'Promote', 'gather-grove-booking' ),
			[ $this, 'render' ],
			self::POST_TYPE,
			'side',
			'default'
		);
	}

	/**
	 * Which of the states applies to this post for the current user.
	 *
	 * @param \WP_Post $post The class.
	 */
	public static function state( \WP_Post $post ): string {
		if ( self::POST_TYPE !== $post->post_type || ! Registrar::available() ) {
			return self::STATE_NONE;
		}

		$registry = Registrar::REGISTRY;

		if ( null === $registry::promoter() ) {
			return current_user_can( 'activate_plugins' ) ? self::STATE_INSTALL : self::STATE_NONE;
		}

		if ( ! $registry::can_promote() ) {
			return self::STATE_NONE;
		}

		if ( 'auto-draft' === $post->post_status ) {
			return self::STATE_UNSAVED;
		}

		if ( null !== $registry::promotion_for( Registrar::TYPE, (int) $post->ID ) ) {
			return self::STATE_RUNNING;
		}

		return null !== $registry::promote_url( Registrar::TYPE, (int) $post->ID ) ? self::STATE_PROMOTE : self::STATE_NONE;
	}

	/**
	 * Box body.
	 *
	 * @param \WP_Post $post The class.
	 */
	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$state = self::state( $post );
		$noun  = self::noun( (int) $post->ID );

		echo '<div class="gg-booking-promote-box" data-state="' . esc_attr( $state ) . '">';

		switch ( $state ) {
			case self::STATE_INSTALL:
				echo '<p>' . esc_html(
					sprintf(
						/* translators: %s: the class noun, lower case (e.g. "class", "workshop"). */
						__( 'Install Pulse to promote this %s to people who already know you.', 'gather-grove-booking' ),
						$noun
					)
				) . '</p>';
				break;

			case self::STATE_UNSAVED:
				echo '<p>' . esc_html(
					sprintf(
						/* translators: %s: the class noun, lower case. */
						__( 'Save this %s to promote it.', 'gather-grove-booking' ),
						$noun
					)
				) . '</p>';
				break;

			case self::STATE_PROMOTE:
				self::render_promote( (int) $post->ID, $noun );
				break;

			case self::STATE_RUNNING:
				self::render_running( (int) $post->ID );
				break;
		}

		echo '</div>';
	}

	/**
	 * The call to action.
	 */
	private static function render_promote( int $class_id, string $noun ): void {
		$registry = Registrar::REGISTRY;
		$url      = (string) $registry::promote_url( Registrar::TYPE, $class_id );

		echo '<p class="description">' . esc_html__( 'Send a short, well-timed series of emails to people who already know you — past students and this category\'s regulars.', 'gather-grove-booking' ) . '</p>';
		echo '<p><a class="button button-primary gg-booking-promote-box__cta" href="' . esc_url( $url ) . '">'
			. '<span class="dashicons dashicons-megaphone" aria-hidden="true"></span> '
			. esc_html(
				sprintf(
					/* translators: %s: the class noun, lower case. */
					__( 'Promote this %s', 'gather-grove-booking' ),
					$noun
				)
			)
			. '</a></p>';
	}

	/**
	 * A running (or drafted / paused / awaiting approval) promotion.
	 */
	private static function render_running( int $class_id ): void {
		$registry  = Registrar::REGISTRY;
		$promotion = (array) $registry::promotion_for( Registrar::TYPE, $class_id );

		$status = (string) ( $promotion['status_label'] ?? $promotion['status'] ?? '' );
		$date   = is_string( $promotion['occurrence_label'] ?? null ) ? (string) $promotion['occurrence_label'] : '';
		$next   = (string) ( $promotion['next_send_label'] ?? '' );
		$signup = (int) ( $promotion['signups'] ?? 0 );
		$manage = (string) ( $promotion['manage_url'] ?? '' );
		$result = self::results_line( $promotion );

		echo '<p class="gg-booking-promote-box__status"><span class="dashicons dashicons-megaphone" aria-hidden="true"></span> <strong>' . esc_html( $status ) . '</strong></p>';
		echo '<dl class="gg-booking-promote-box__facts">';
		if ( '' !== $date ) {
			echo '<dt>' . esc_html__( 'Date promoted', 'gather-grove-booking' ) . '</dt><dd>' . esc_html( $date ) . '</dd>';
		}
		echo '<dt>' . esc_html__( 'Next email', 'gather-grove-booking' ) . '</dt><dd>' . esc_html( '' !== $next ? $next : __( 'None scheduled', 'gather-grove-booking' ) ) . '</dd>';
		if ( null !== $result ) {
			echo '<dt>' . esc_html__( 'Results', 'gather-grove-booking' ) . '</dt><dd class="gg-booking-promote-box__results">' . esc_html( $result ) . '</dd>';
			$detail = self::results_detail( $promotion );
			if ( '' !== $detail ) {
				echo '<dd class="gg-booking-promote-box__results-detail">' . esc_html( $detail ) . '</dd>';
			}
		} else {
			echo '<dt>' . esc_html__( 'Sign-ups so far', 'gather-grove-booking' ) . '</dt><dd>' . esc_html( number_format_i18n( $signup ) ) . '</dd>';
		}
		echo '</dl>';

		if ( '' !== $manage ) {
			echo '<p><a class="button" href="' . esc_url( $manage ) . '">' . esc_html__( 'Manage promotion', 'gather-grove-booking' ) . '</a></p>';
		}
	}

	/**
	 * "5 sign-ups · $427.50 from this promotion (+2 after an email)" — when
	 * the promoter sends core 0.68.0's results keys (`revenue_label` /
	 * `signups_reached` / `reached` / `code_uses`, rule 178); null otherwise,
	 * so the caller keeps the phase-2 "Sign-ups so far" line. `signups`
	 * then means exact + clicked; `signups_reached` is the softer "+N".
	 *
	 * @param array<string, mixed> $promotion A promotion_for() payload.
	 */
	public static function results_line( array $promotion ): ?string {
		if ( ! self::has_results( $promotion ) ) {
			return null;
		}

		$signups = max( 0, (int) ( $promotion['signups'] ?? 0 ) );
		$revenue = trim( (string) ( $promotion['revenue_label'] ?? '' ) );
		$reached = max( 0, (int) ( $promotion['signups_reached'] ?? 0 ) );

		$line = sprintf(
			/* translators: %s: number of sign-ups. */
			_n( '%s sign-up', '%s sign-ups', $signups, 'gather-grove-booking' ),
			number_format_i18n( $signups )
		);
		if ( '' !== $revenue ) {
			$line .= ' · ' . $revenue;
		}
		$line .= ' ' . __( 'from this promotion', 'gather-grove-booking' );
		if ( $reached > 0 ) {
			$line .= ' ' . sprintf(
				/* translators: %s: number of further sign-ups from people who were emailed but did not click. */
				__( '(+%s after an email)', 'gather-grove-booking' ),
				number_format_i18n( $reached )
			);
		}
		return $line;
	}

	/**
	 * "Reached 70 · 3 used the code" — the results keys beyond the headline.
	 *
	 * @param array<string, mixed> $promotion A promotion_for() payload.
	 */
	public static function results_detail( array $promotion ): string {
		$parts = [];
		if ( isset( $promotion['reached'] ) && is_numeric( $promotion['reached'] ) ) {
			$parts[] = sprintf(
				/* translators: %s: number of people emailed. */
				__( 'Reached %s', 'gather-grove-booking' ),
				number_format_i18n( max( 0, (int) $promotion['reached'] ) )
			);
		}
		if ( isset( $promotion['code_uses'] ) && is_numeric( $promotion['code_uses'] ) ) {
			$uses    = max( 0, (int) $promotion['code_uses'] );
			$parts[] = sprintf(
				/* translators: %s: number of times the promotion's discount code was used. */
				_n( '%s used the code', '%s used the code', $uses, 'gather-grove-booking' ),
				number_format_i18n( $uses )
			);
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Whether a payload carries the 0.68.0 results keys.
	 *
	 * @param array<string, mixed> $promotion A promotion_for() payload.
	 */
	public static function has_results( array $promotion ): bool {
		return array_key_exists( 'revenue_label', $promotion ) || array_key_exists( 'signups_reached', $promotion );
	}

	/**
	 * The class noun, lower case ("class", or the studio's own word).
	 */
	private static function noun( int $class_id ): string {
		$word = LabelHelper::class_singular_for( $class_id );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $word ) : strtolower( $word );
	}
}
