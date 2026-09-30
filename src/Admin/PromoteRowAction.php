<?php
/**
 * Classes list: a "Promote" row action and a "Promoting" state (rule 177).
 *
 * Both appear only while core's Promotable seam is loaded, a promoter plugin
 * is active and it says this person may promote. The list's promotions are
 * fetched ONCE per screen with `PromotableRegistry::promotions_for()` for
 * every class on the page — never one lookup per row.
 *
 * @package GatherGrove\Booking\Admin
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\MetaBoxes\PromoteBox;
use GatherGrove\Booking\Integrations\Promotable\Registrar;

final class PromoteRowAction {

	private const POST_TYPE = 'ggrove_class';

	/** The promotion status that counts as live. */
	private const LIVE_STATUS = 'active';

	/**
	 * Per-screen memo: null = not fetched yet; id => promotion.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static ?array $promotions = null;

	/**
	 * May the current user promote? Null = not asked yet.
	 *
	 * @var bool|null
	 */
	private static ?bool $can = null;

	public function init(): void {
		add_filter( 'post_row_actions', [ $this, 'row_actions' ], 10, 2 );
		add_filter( 'display_post_states', [ $this, 'post_states' ], 10, 2 );
	}

	/**
	 * Tests only.
	 */
	public static function reset(): void {
		self::$promotions = null;
		self::$can        = null;
	}

	/**
	 * @param array<string, string> $actions Row actions.
	 * @param \WP_Post              $post    Row post.
	 * @return array<string, string>
	 */
	public function row_actions( $actions, $post ) {
		if ( ! is_array( $actions ) || ! $post instanceof \WP_Post || ! self::applies( $post ) ) {
			return $actions;
		}

		$promotion = self::promotion( (int) $post->ID );
		if ( null !== $promotion && '' !== (string) ( $promotion['manage_url'] ?? '' ) ) {
			$actions['gg-promote'] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( (string) $promotion['manage_url'] ),
				esc_html__( 'Promotion', 'gather-grove-booking' )
			);
			return $actions;
		}

		$registry = Registrar::REGISTRY;
		$url      = $registry::promote_url( Registrar::TYPE, (int) $post->ID );
		if ( null !== $url ) {
			$actions['gg-promote'] = sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( $url ),
				/* translators: %s: class title. */
				esc_attr( sprintf( __( 'Promote “%s”', 'gather-grove-booking' ), get_the_title( $post ) ) ),
				esc_html__( 'Promote', 'gather-grove-booking' )
			);
		}

		return $actions;
	}

	/**
	 * @param array<string, string> $states Post states.
	 * @param \WP_Post              $post   Row post.
	 * @return array<string, string>
	 */
	public function post_states( $states, $post ) {
		if ( ! is_array( $states ) || ! $post instanceof \WP_Post || ! self::applies( $post ) ) {
			return $states;
		}

		$promotion = self::promotion( (int) $post->ID );
		if ( null !== $promotion && self::LIVE_STATUS === (string) ( $promotion['status'] ?? '' ) ) {
			$states['gg_promoting'] = '<span class="dashicons dashicons-megaphone" aria-hidden="true"></span> '
				. esc_html__( 'Promoting', 'gather-grove-booking' );
			// With results (rule 178): "Promoting · 5 sign-ups · $427.50".
			if ( PromoteBox::has_results( $promotion ) ) {
				$signups = max( 0, (int) ( $promotion['signups'] ?? 0 ) );
				$revenue = trim( (string) ( $promotion['revenue_label'] ?? '' ) );
				$summary = sprintf(
					/* translators: %s: number of sign-ups. */
					_n( '%s sign-up', '%s sign-ups', $signups, 'gather-grove-booking' ),
					number_format_i18n( $signups )
				);
				if ( '' !== $revenue ) {
					$summary .= ' · ' . $revenue;
				}
				$states['gg_promoting'] .= ' · <span class="gg-promoting-results">' . esc_html( $summary ) . '</span>';
			}
		}

		return $states;
	}

	/**
	 * A class row, seam loaded, promoter active, user may promote.
	 */
	private static function applies( \WP_Post $post ): bool {
		if ( self::POST_TYPE !== $post->post_type || in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ) {
			return false;
		}
		if ( ! Registrar::available() ) {
			return false;
		}
		$registry = Registrar::REGISTRY;
		if ( null === $registry::promoter() ) {
			return false;
		}
		if ( null === self::$can ) {
			self::$can = $registry::can_promote();
		}
		return self::$can;
	}

	/**
	 * This row's promotion from the one batched fetch, or null.
	 */
	private static function promotion( int $class_id ): ?array {
		if ( null === self::$promotions ) {
			self::$promotions = self::prefetch( $class_id );
		}
		return self::$promotions[ $class_id ] ?? null;
	}

	/**
	 * One `promotions_for()` call for every class the list is showing.
	 *
	 * @param int $class_id The row that asked first (always included).
	 * @return array<int, array<string, mixed>>
	 */
	private static function prefetch( int $class_id ): array {
		$ids   = [ $class_id ];
		$query = $GLOBALS['wp_query'] ?? null;
		if ( is_object( $query ) && isset( $query->posts ) && is_array( $query->posts ) ) {
			foreach ( $query->posts as $row ) {
				if ( $row instanceof \WP_Post && self::POST_TYPE === $row->post_type ) {
					$ids[] = (int) $row->ID;
				}
			}
		}

		$registry = Registrar::REGISTRY;
		return $registry::promotions_for( Registrar::TYPE, $ids );
	}
}
