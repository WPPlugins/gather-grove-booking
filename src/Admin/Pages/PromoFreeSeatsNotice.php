<?php
/**
 * "These free codes now cover 1 seat per use" — the Promo Codes list notice
 * for Rob's decision 1.
 *
 * Seats per use arrived with every existing code on Unlimited, so a code that
 * takes the whole price off still let a whole group in free with one use.
 * Rob's call: those codes switch to 1 seat (and one pack) per use, once
 * (Upgrader `promo_free_one_seat_v1` → migrate()). Partial discounts, group
 * discounts (a minimum quantity or tiers) and Promote This codes are left as
 * they were. The changed ids are remembered, and this notice names them with
 * "Make Unlimited again" beside each (per-code nonce + gg_manage_bookings) —
 * which puts back exactly what the code did before: every seat and every
 * pack. A per-user Dismiss hides it until another code is listed.
 *
 * @package GatherGrove\Booking\Admin\Pages
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Integrations\Promotable\PromotionCodes;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Utilities\Logger;

final class PromoFreeSeatsNotice {

	/** Option: ids of the free codes the migration switched to 1 seat. */
	public const MIGRATED_OPTION = 'gather_grove_promo_free_one_seat';

	/** Admin-post action: put one listed code back on Unlimited. */
	public const RESTORE_ACTION = 'gather_grove_promo_free_unlimited';

	/** Admin-post action: put the notice away. */
	public const DISMISS_ACTION = 'gather_grove_promo_free_dismiss';

	/** User meta: the listed ids the user had already seen when dismissing. */
	public const DISMISSED_META = 'gather_grove_promo_free_dismissed';

	/** Query arg carrying a restored code id back to the list. */
	public const RESTORED_ARG = 'gg_promo_free_restored';

	/**
	 * Registers the two admin-post handlers.
	 */
	public function register_hooks(): void {
		add_action( 'admin_post_' . self::RESTORE_ACTION, array( $this, 'handle_restore' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Whether the one-time migration switches this code: 100% off as a
	 * percentage, still on Unlimited seats, not a group discount and not a
	 * Promote This code. Fixed-amount codes are never "clearly free" (they
	 * depend on the price), so they are left alone.
	 */
	public static function should_switch( object $row ): bool {
		return 'percent' === (string) ( $row->type ?? '' )
			&& (float) ( $row->amount ?? 0 ) >= 100
			&& property_exists( $row, 'seats_per_use' )
			&& null === PromoCode::seats_cap( $row )
			&& ! PromoCode::is_group_discount( $row )
			&& ! PromotionCodes::is_promotion_code( $row );
	}

	/**
	 * The one-time migration: every code should_switch() names goes to 1 seat
	 * and one pack per use, and its id is remembered for the notice.
	 * Idempotent — a code already at 1 seat is not touched again.
	 *
	 * @return int|null How many codes changed; null when a write failed (the
	 *                  Upgrader then retries on the next load).
	 */
	public static function migrate(): ?int {
		$ids    = self::migrated_ids();
		$failed = false;
		$done   = 0;

		foreach ( PromoCode::get_all() as $row ) {
			if ( ! self::should_switch( $row ) ) {
				continue;
			}
			$ok = PromoCode::update(
				(int) $row->id,
				array(
					'seats_per_use' => 1,
					'pack_scope'    => PromoCode::PACK_SCOPE_ONE,
				)
			);
			if ( ! $ok ) {
				$failed = true;
				continue;
			}
			$ids[] = (int) $row->id;
			++$done;
		}

		update_option( self::MIGRATED_OPTION, array_values( array_unique( $ids ) ), false );

		if ( $done > 0 ) {
			Logger::info( 'Promo codes: free codes switched to 1 seat per use', array( 'count' => $done ) );
		}

		return $failed ? null : $done;
	}

	/**
	 * The ids the migration changed.
	 *
	 * @return int[]
	 */
	public static function migrated_ids(): array {
		$ids = get_option( self::MIGRATED_OPTION, array() );
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * The codes the notice lists: changed by the migration and still at
	 * 1 seat per use (a code the studio has since edited, or put back on
	 * Unlimited, drops off).
	 *
	 * @param object[] $rows PromoCode::get_all() rows.
	 * @return object[]
	 */
	public static function codes( array $rows ): array {
		$ids = self::migrated_ids();
		if ( array() === $ids ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			if ( in_array( (int) $row->id, $ids, true ) && 1 === PromoCode::seats_cap( $row ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Print the notice (and the "restored" banner after a click).
	 *
	 * @param object[] $all_items Every promo code row.
	 */
	public static function render( array $all_items ): void {
		self::render_restored_banner();

		$codes = self::codes( $all_items );
		if ( array() === $codes || self::dismissed( $codes ) ) {
			return;
		}

		$list_url = add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) );
		$post_url = admin_url( 'admin-post.php' );

		echo '<div class="gg-banner gg-banner--info gg-promo-free-notice" role="status">';
		echo '<div class="gg-banner__body">';
		echo '<span class="gg-banner__title">' . esc_html( _n( 'This free code now covers 1 seat per use', 'These free codes now cover 1 seat per use', count( $codes ), 'gather-grove-booking' ) ) . '</span>';
		echo '<p>' . esc_html__( 'A code that takes the whole price off used to let a whole group in free with one use — and make every pack in an order free. Each of these now covers one seat in a booking and one pack in an order; the others pay full price, and checkout says so. If a code is meant for a whole group, put it back on Unlimited.', 'gather-grove-booking' ) . '</p>';
		echo '<ul class="gg-promo-free-list" style="margin:8px 0 0;">';
		foreach ( $codes as $row ) {
			$id = (int) $row->id;
			echo '<li style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 6px;">';
			echo '<code>' . esc_html( strtoupper( (string) $row->code ) ) . '</code> ';
			echo '<span>' . esc_html__( 'Free for 1 seat and 1 pack per use.', 'gather-grove-booking' ) . '</span>';
			echo '<form method="post" action="' . esc_url( $post_url ) . '" style="display:inline;margin:0;">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::RESTORE_ACTION ) . '">';
			echo '<input type="hidden" name="promo_id" value="' . esc_attr( (string) $id ) . '">';
			wp_nonce_field( self::RESTORE_ACTION . '_' . $id, '_wpnonce', false );
			echo '<button type="submit" class="button button-small">' . esc_html__( 'Make Unlimited again', 'gather-grove-booking' ) . '</button>';
			echo '</form>';
			echo '<a href="' . esc_url(
				add_query_arg(
					array(
						'action'   => 'edit',
						'promo_id' => $id,
					),
					$list_url
				)
			) . '">' . esc_html__( 'Edit', 'gather-grove-booking' ) . '</a>';
			echo '</li>';
		}
		echo '</ul>';
		echo '</div>';
		echo '<div class="gg-banner__actions">';
		echo '<form method="post" action="' . esc_url( $post_url ) . '" style="margin:0;">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::DISMISS_ACTION ) . '">';
		wp_nonce_field( self::DISMISS_ACTION, '_wpnonce', false );
		echo '<button type="submit" class="button-link">' . esc_html__( 'Dismiss', 'gather-grove-booking' ) . '</button>';
		echo '</form>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Put one listed code back to what it did before the migration: every
	 * seat and every pack. A code no longer listed is left alone.
	 */
	public static function restore( int $promo_id ): bool {
		$row = $promo_id > 0 ? PromoCode::find_by_id( $promo_id ) : null;
		if ( null === $row || array() === self::codes( array( $row ) ) ) {
			return false;
		}
		return PromoCode::update(
			$promo_id,
			array(
				'seats_per_use' => null,
				'pack_scope'    => PromoCode::PACK_SCOPE_ALL,
			)
		);
	}

	/**
	 * Admin-post: "Make Unlimited again" (per-code nonce + gg_manage_bookings).
	 */
	public function handle_restore(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to change promo codes.', 'gather-grove-booking' ), '', array( 'response' => 403 ) );
		}
		$promo_id = isset( $_POST['promo_id'] ) ? absint( $_POST['promo_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line, per code.
		check_admin_referer( self::RESTORE_ACTION . '_' . $promo_id );

		$args = array( 'page' => 'gg-booking-promo-codes' );
		if ( self::restore( $promo_id ) ) {
			$args[ self::RESTORED_ARG ] = $promo_id;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Admin-post: put the notice away for this user, remembering what it listed.
	 */
	public function handle_dismiss(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to change promo codes.', 'gather-grove-booking' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS_ACTION );

		update_user_meta( get_current_user_id(), self::DISMISSED_META, self::listed_ids() );

		wp_safe_redirect( add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The ids the notice lists right now.
	 *
	 * @return int[]
	 */
	public static function listed_ids(): array {
		return array_map(
			static fn ( object $row ): int => (int) $row->id,
			self::codes( PromoCode::get_all() )
		);
	}

	/**
	 * Whether the current user dismissed the notice while it listed every
	 * one of these codes.
	 *
	 * @param object[] $codes Rows from codes().
	 */
	public static function dismissed( array $codes ): bool {
		$seen = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		$seen = is_array( $seen ) ? array_map( 'intval', $seen ) : array();
		foreach ( $codes as $row ) {
			if ( ! in_array( (int) $row->id, $seen, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * "FREEFRIEND covers every seat and every pack again." after a click.
	 */
	private static function render_restored_banner(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; the change was nonce-checked in handle_restore().
		$id  = isset( $_GET[ self::RESTORED_ARG ] ) ? absint( $_GET[ self::RESTORED_ARG ] ) : 0;
		$row = $id > 0 ? PromoCode::find_by_id( $id ) : null;
		if ( null === $row ) {
			return;
		}
		Ui::banner(
			sprintf(
				/* translators: %s: promo code. */
				__( '%s covers every seat and every pack in an order again.', 'gather-grove-booking' ),
				strtoupper( (string) $row->code )
			),
			'success'
		);
	}
}
