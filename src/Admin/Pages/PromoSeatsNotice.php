<?php
/**
 * The "these codes discount every seat" notice on the Promo Codes list.
 *
 * Seats per use (Unreleased, Rob's decision A) caps how many seats one
 * redemption discounts — a group drop-in, Me + Guests, a family order, added
 * seats. (Packs have their own "On packs" choice since — rule 185.) New
 * codes start at 1 seat. Codes that
 * existed before were migrated to Unlimited so nothing changed under them
 * (Upgrader::add_promo_seats_per_use_column() remembers their ids), and this
 * notice names them once, 100%-off codes first, each with "Limit to 1 seat
 * per use". Nothing changes until the studio clicks; the list is the same
 * shape as the narrowed-codes notice (rule 170).
 *
 * 100%-off codes are no longer offered here: they were switched to 1 seat
 * (Rob's decision 1) and are named by PromoFreeSeatsNotice instead — a code
 * the studio put back on Unlimited from there is never offered again.
 *
 * @package GatherGrove\Booking\Admin\Pages
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Integrations\Promotable\PromotionCodes;
use GatherGrove\Booking\Models\PromoCode;

final class PromoSeatsNotice {

	/** Option: ids of the codes that existed when seat limits arrived. */
	public const MIGRATED_OPTION = 'gather_grove_promo_seats_migrated';

	/** Admin-post action: limit one listed code to 1 seat per use. */
	public const LIMIT_ACTION = 'gather_grove_promo_seats_limit';

	/** Admin-post action: put the notice away. */
	public const DISMISS_ACTION = 'gather_grove_promo_seats_dismiss';

	/** User meta: the listed ids the user had already seen when dismissing. */
	public const DISMISSED_META = 'gather_grove_promo_seats_dismissed';

	/** Query arg carrying a limited code id back to the list. */
	public const LIMITED_ARG = 'gg_promo_seats_limited';

	/**
	 * Registers the two admin-post handlers.
	 */
	public function register_hooks(): void {
		add_action( 'admin_post_' . self::LIMIT_ACTION, array( $this, 'handle_limit' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * The codes the notice lists: migrated, still Unlimited, still usable
	 * (active, unexpired, not used up), usable where an order can have more
	 * than one seat (drop-ins — packs follow "On packs" now), and not a
	 * group-discount code (a minimum quantity or tiers — those exist to
	 * discount the group). A Promote This code is managed by its promotion
	 * and left out, as in the narrowed-codes notice. A code the free-code
	 * migration changed is PromoFreeSeatsNotice's, never listed here.
	 * 100%-off codes come first.
	 *
	 * @param object[] $rows    PromoCode::get_all() rows.
	 * @param string   $now_utc 'Y-m-d H:i:s' UTC.
	 * @return object[]
	 */
	public static function codes( array $rows, string $now_utc ): array {
		$migrated = get_option( self::MIGRATED_OPTION, array() );
		$migrated = is_array( $migrated ) ? array_map( 'intval', $migrated ) : array();
		if ( array() === $migrated ) {
			return array();
		}

		$free_ids = PromoFreeSeatsNotice::migrated_ids();

		$out = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( (int) $row->id, $migrated, true )
				|| in_array( (int) $row->id, $free_ids, true )
				|| null !== PromoCode::seats_cap( $row )
				|| ! property_exists( $row, 'seats_per_use' )
				|| 1 !== (int) ( $row->active ?? 0 )
				|| ( ! empty( $row->expires_at ) && (string) $row->expires_at < $now_utc )
				|| ( null !== ( $row->uses_limit ?? null ) && PromoCodesPage::spoken_for( $row ) >= (int) $row->uses_limit )
			) {
				continue;
			}
			if ( (int) ( $row->min_quantity ?? 1 ) > 1 || 'tiered' === ( $row->type ?? '' ) ) {
				continue;
			}
			$applies = (string) ( $row->applies_to ?? '' );
			if ( ! PromoCode::applies_to_context( $applies, 'dropin' ) ) {
				continue;
			}
			if ( PromotionCodes::is_promotion_code( $row ) ) {
				continue;
			}
			$out[] = $row;
		}

		usort(
			$out,
			static fn ( object $a, object $b ): int => array( self::is_free_code( $b ) ? 1 : 0, (int) $a->id ) <=> array( self::is_free_code( $a ) ? 1 : 0, (int) $b->id )
		);

		return $out;
	}

	/**
	 * Whether a code takes 100% off (the one that hands a whole group in
	 * free when it covers every seat).
	 */
	public static function is_free_code( object $row ): bool {
		return 'percent' === ( $row->type ?? '' ) && (float) ( $row->amount ?? 0 ) >= 100;
	}

	/**
	 * Print the notice (and the "limited" banner after a click).
	 *
	 * @param object[] $all_items Every promo code row.
	 * @param string   $now_utc   'Y-m-d H:i:s' UTC.
	 */
	public static function render( array $all_items, string $now_utc ): void {
		self::render_limited_banner();

		$codes = self::codes( $all_items, $now_utc );
		if ( array() === $codes || self::dismissed( $codes ) ) {
			return;
		}

		$list_url = add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) );
		$post_url = admin_url( 'admin-post.php' );

		echo '<div class="gg-banner gg-banner--info gg-promo-seats-notice" role="status">';
		echo '<div class="gg-banner__body">';
		echo '<span class="gg-banner__title">' . esc_html(
			sprintf(
				/* translators: %d: number of promo codes. */
				_n( '%d code discounts every seat in an order', '%d codes discount every seat in an order', count( $codes ), 'gather-grove-booking' ),
				count( $codes )
			)
		) . '</span>';
		echo '<p>' . esc_html__( 'Each code now has a "Seats per use" setting: how many seats one use discounts in a group booking, a booking with guests, a family order or added seats. Seats past it pay full price. New codes cover 1 seat. The codes below were made before this setting and still discount every seat — so one use of a code that takes the whole price off lets a whole group in free. Limit a code with one click, or leave it as it is.', 'gather-grove-booking' ) . '</p>';
		echo '<ul class="gg-promo-seats-list" style="margin:8px 0 0;">';
		foreach ( $codes as $row ) {
			$id = (int) $row->id;
			echo '<li style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 6px;">';
			echo '<code>' . esc_html( strtoupper( (string) $row->code ) ) . '</code> ';
			echo '<span>' . esc_html(
				self::is_free_code( $row )
					? __( 'Free on every seat — a whole group can come free with one use.', 'gather-grove-booking' )
					: __( 'Discounts every seat in the order.', 'gather-grove-booking' )
			) . '</span>';
			echo '<form method="post" action="' . esc_url( $post_url ) . '" style="display:inline;margin:0;">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::LIMIT_ACTION ) . '">';
			echo '<input type="hidden" name="promo_id" value="' . esc_attr( (string) $id ) . '">';
			wp_nonce_field( self::LIMIT_ACTION . '_' . $id, '_wpnonce', false );
			echo '<button type="submit" class="button button-small">' . esc_html__( 'Limit to 1 seat per use', 'gather-grove-booking' ) . '</button>';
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
	 * Limit one listed code to 1 seat per use. Only `seats_per_use` changes;
	 * a code no longer listed (already limited, switched off) is left alone.
	 */
	public static function limit( int $promo_id ): bool {
		$row = $promo_id > 0 ? PromoCode::find_by_id( $promo_id ) : null;
		if ( null === $row || array() === self::codes( array( $row ), current_time( 'mysql', true ) ) ) {
			return false;
		}
		return PromoCode::update( $promo_id, array( 'seats_per_use' => 1 ) );
	}

	/**
	 * Admin-post: "Limit to 1 seat per use" (per-code nonce + gg_manage_bookings).
	 */
	public function handle_limit(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to change promo codes.', 'gather-grove-booking' ), '', array( 'response' => 403 ) );
		}
		$promo_id = isset( $_POST['promo_id'] ) ? absint( $_POST['promo_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line, per code.
		check_admin_referer( self::LIMIT_ACTION . '_' . $promo_id );

		$args = array( 'page' => 'gg-booking-promo-codes' );
		if ( self::limit( $promo_id ) ) {
			$args[ self::LIMITED_ARG ] = $promo_id;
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

		$ids = array_map(
			static fn ( object $row ): int => (int) $row->id,
			self::codes( PromoCode::get_all(), current_time( 'mysql', true ) )
		);
		update_user_meta( get_current_user_id(), self::DISMISSED_META, $ids );

		wp_safe_redirect( add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Whether the current user dismissed the notice while it listed every
	 * one of these codes.
	 *
	 * @param object[] $codes Rows from codes().
	 */
	private static function dismissed( array $codes ): bool {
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
	 * "FREEFRIEND now covers 1 seat per use." after a click.
	 */
	private static function render_limited_banner(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; the change was nonce-checked in handle_limit().
		$id  = isset( $_GET[ self::LIMITED_ARG ] ) ? absint( $_GET[ self::LIMITED_ARG ] ) : 0;
		$row = $id > 0 ? PromoCode::find_by_id( $id ) : null;
		if ( null === $row ) {
			return;
		}
		Ui::banner(
			sprintf(
				/* translators: %s: promo code. */
				__( '%s now covers 1 seat per use. Extra seats pay full price.', 'gather-grove-booking' ),
				strtoupper( (string) $row->code )
			),
			'success'
		);
	}

	/**
	 * The list column: "1 seat", "4 seats" or "Unlimited". Plain text.
	 */
	public static function cell( object $row ): string {
		$cap = PromoCode::seats_cap( $row );
		if ( null === $cap ) {
			return __( 'Unlimited', 'gather-grove-booking' );
		}
		/* translators: %d: seats one use of the code discounts. */
		return sprintf( _n( '%d seat', '%d seats', $cap, 'gather-grove-booking' ), $cap );
	}

	/**
	 * The lowest seat count a code may be limited to: a group-discount code
	 * must cover at least the group it needs (its minimum quantity, or its
	 * lowest tier). 1 otherwise.
	 *
	 * @param array<int, array{min_qty:int}> $tiers Sanitized tiers (tiered codes).
	 */
	public static function floor_for( string $type, int $min_quantity, array $tiers ): int {
		if ( 'tiered' === $type && array() !== $tiers ) {
			return max( 1, (int) min( array_column( $tiers, 'min_qty' ) ) );
		}
		return max( 1, $min_quantity );
	}
}
