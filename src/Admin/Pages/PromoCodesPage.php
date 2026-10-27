<?php
/**
 * Admin page for managing promo codes.
 *
 * The list renders through Admin\Ui (cards, badges, purpose-built rows)
 * since 1.159.0; the create/edit form and the AJAX CRUD are unchanged.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Integrations\Promotable\PromotionCodes;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Services\ClassTargeting;
use GatherGrove\Booking\Services\PromoCodeService;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class PromoCodesPage {

	/** admin-post action: make one code work on every purchase type. */
	public const WIDEN_ACTION = 'gather_grove_promo_widen';

	/** admin-post action: put the narrowed-codes notice away. */
	public const DISMISS_ACTION = 'gather_grove_promo_narrow_dismiss';

	/**
	 * User meta: the narrowed code ids the user had already seen when they
	 * dismissed the notice. It comes back only when a code not in this list
	 * joins the narrowed set.
	 */
	public const DISMISSED_META = 'gather_grove_promo_narrow_dismissed';

	/** Query arg carrying a widened code id back to the list. */
	public const WIDENED_ARG = 'gg_promo_widened';

	/**
	 * Registers AJAX hooks for promo code CRUD.
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_save_promo_code', [ $this, 'ajax_save_promo_code' ] );
		add_action( 'wp_ajax_gather_grove_delete_promo_code', [ $this, 'ajax_delete_promo_code' ] );
		// The "only works on some purchases" notice (rule 170): widen one code
		// to every purchase type, or put the notice away.
		add_action( 'admin_post_' . self::WIDEN_ACTION, [ $this, 'handle_widen' ] );
		add_action( 'admin_post_' . self::DISMISS_ACTION, [ $this, 'handle_dismiss_narrowed' ] );
		// The "these codes discount every seat" notice (Seats per use).
		( new PromoSeatsNotice() )->register_hooks();
		// "These free codes now cover 1 seat per use" (Rob's decision 1).
		( new PromoFreeSeatsNotice() )->register_hooks();
	}

	/**
	 * Main render dispatcher.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		$action = sanitize_key( $_GET['action'] ?? '' );

		switch ( $action ) {
			case 'create':
				$this->render_create_form();
				break;
			case 'edit':
				$this->render_edit_form();
				break;
			default:
				$this->render_list();
				break;
		}
	}

	/**
	 * Renders the promo codes list.
	 */
	private function render_list(): void {
		$list_url   = add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) );
		$create_url = add_query_arg( 'action', 'create', $list_url );

		$all_items = PromoCode::get_all();
		$total     = count( $all_items );

		// Welcome empty state — no promo codes exist at all. Shown instead of
		// empty chrome so new studios see a clear CTA.
		if ( 0 === $total ) {
			Ui::page_open( __( 'Promo Codes', 'gather-grove-booking' ), Ui::page_action( __( 'Add Promo Code', 'gather-grove-booking' ), $create_url ) );
			Ui::empty_state(
				__( 'No promo codes yet.', 'gather-grove-booking' ),
				__( 'Create discount codes for drop-in classes, class packs, memberships, appointments and courses.', 'gather-grove-booking' ),
				sprintf( '<a href="%s" class="button button-primary">%s</a>', esc_url( $create_url ), esc_html__( 'Create Your First Promo Code', 'gather-grove-booking' ) ),
				'🏷️'
			);
			Ui::page_close();

			return;
		}

		$per_page = 20;
		$page     = Ui::page_number();
		$items    = array_slice( $all_items, ( $page - 1 ) * $per_page, $per_page );
		$now      = current_time( 'mysql', true );

		Ui::page_open(
			__( 'Promo Codes', 'gather-grove-booking' ),
			Ui::page_action( __( 'Add Promo Code', 'gather-grove-booking' ), $create_url ),
			$total,
			__( 'Discount codes for drop-in classes, class packs, memberships, appointments and courses. A code is consumed only when its payment succeeds.', 'gather-grove-booking' )
		);

		$this->render_widened_banner();
		$this->render_narrowed_notice( $all_items, $now );
		PromoFreeSeatsNotice::render( $all_items );
		PromoSeatsNotice::render( $all_items, $now );

		Ui::card_open( '', '', '', 'gg-booking-card--table' );
		Ui::table_open( [
			__( 'Code', 'gather-grove-booking' ),
			__( 'Discount', 'gather-grove-booking' ),
			__( 'Applies To', 'gather-grove-booking' ),
			__( 'Restrictions', 'gather-grove-booking' ),
			__( 'Eligibility', 'gather-grove-booking' ),
			__( 'Seats per use', 'gather-grove-booking' ),
			__( 'On packs', 'gather-grove-booking' ),
			__( 'Uses', 'gather-grove-booking' ),
			__( 'Expires', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Created', 'gather-grove-booking' ),
			'',
		] );

		foreach ( $items as $item ) {
			echo '<tr>';
			echo '<td class="gg-booking-table__primary"><code>' . esc_html( strtoupper( (string) $item->code ) ) . '</code></td>';
			echo '<td>' . esc_html( $this->discount_cell( $item ) ) . '</td>';

			echo '<td>';
			$this->applies_to_cell( $item );
			echo '</td>';

			echo '<td>' . esc_html( $this->restrictions_cell( $item ) ) . '</td>';

			echo '<td>';
			$this->eligibility_cell( $item );
			echo '</td>';

			echo '<td>' . esc_html( PromoSeatsNotice::cell( $item ) ) . '</td>';
			echo '<td>' . esc_html( self::pack_scope_cell( $item ) ) . '</td>';
			echo '<td class="gg-booking-table__num">' . esc_html( self::uses_cell( $item ) ) . '</td>';
			echo '<td>' . esc_html( $this->date_cell( (string) ( $item->expires_at ?? '' ) ) ) . '</td>';

			echo '<td>';
			$this->status_badge( $item, $now );
			echo '</td>';

			echo '<td>' . esc_html( $this->date_cell( (string) ( $item->created_at ?? '' ) ) ) . '</td>';

			echo '<td>';
			Ui::row_actions( sprintf(
				'<a href="%s">%s</a><a href="#" class="gg-booking-delete-promo gg-booking-action-link--danger" data-id="%d" data-nonce="%s">%s</a>',
				esc_url( add_query_arg( [ 'action' => 'edit', 'promo_id' => (int) $item->id ], $list_url ) ),
				esc_html__( 'Edit', 'gather-grove-booking' ),
				(int) $item->id,
				esc_attr( wp_create_nonce( 'gather_grove_delete_promo_' . (int) $item->id ) ),
				esc_html__( 'Delete', 'gather-grove-booking' )
			) );
			echo '</td>';
			echo '</tr>';
		}

		Ui::table_close();
		Ui::pager( $total, $per_page, $page, $list_url );
		Ui::card_close();
		Ui::page_close();

		// Delete confirmation JS. $confirm_msg is wp_json_encode()'d, so it is a
		// safe JS string literal; concatenated (not echoed) into the inline
		// script payload — no HEREDOC, no raw <script>.
		$confirm_msg = wp_json_encode( __( 'Are you sure you want to delete this promo code?', 'gather-grove-booking' ) );

		$js  = '(function(){';
		$js .= "document.querySelectorAll('.gg-booking-delete-promo').forEach(function(link){";
		$js .= "link.addEventListener('click', function(e){";
		$js .= 'e.preventDefault();';
		$js .= 'if ( ! confirm(' . $confirm_msg . ') ) { return; }';
		$js .= 'var id    = this.dataset.id;';
		$js .= 'var nonce = this.dataset.nonce;';
		$js .= "var row   = this.closest('tr');";
		$js .= 'fetch(ajaxurl, {';
		$js .= "method: 'POST',";
		$js .= "headers: { 'Content-Type': 'application/x-www-form-urlencoded' },";
		$js .= "body: 'action=gather_grove_delete_promo_code&id=' + id + '&nonce=' + nonce";
		$js .= '})';
		$js .= '.then(function(r){ return r.json(); })';
		$js .= '.then(function(data){ if ( data.success && row ) { row.remove(); } });';
		$js .= '}); }); })();';

		wp_add_inline_script( 'gather-grove-admin', $js );
	}

	/**
	 * The discount column — a flat amount, a percentage, or the tier ladder.
	 * Plain text; the caller escapes.
	 */
	private function discount_cell( object $item ): string {
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		if ( 'tiered' === $item->type ) {
			$bands = PromoCodeService::parse_tiers( $item );
			if ( empty( $bands ) ) {
				return __( 'Tiered', 'gather-grove-booking' );
			}
			$parts = [];
			foreach ( $bands as $band ) {
				$disc    = 'percent' === $band['type']
					? rtrim( rtrim( number_format( $band['amount'], 2 ), '0' ), '.' ) . '%'
					: CurrencyHelper::format( (float) $band['amount'], $currency );
				/* translators: 1: minimum quantity, 2: discount (e.g. "10%" or "$5.00"). */
				$parts[] = sprintf( __( '%1$d+ → %2$s', 'gather-grove-booking' ), $band['min_qty'], $disc );
			}
			return implode( ', ', $parts );
		}
		if ( 'percent' === $item->type ) {
			return rtrim( rtrim( number_format( (float) $item->amount, 2 ), '0' ), '.' ) . '%';
		}
		return CurrencyHelper::format( (float) $item->amount, $currency );
	}

	private function applies_to_cell( object $item ): void {
		echo '<div class="gg-booking-table__stack">';
		echo '<span>' . esc_html( self::applies_to_summary(
			(string) ( $item->applies_to ?? '' ),
			self::category_limit_names( $item->restrictions ?? null )
		) ) . '</span>';
		if ( ! empty( $item->applies_to_renewals ) ) {
			Ui::muted( __( 'incl. every renewal', 'gather-grove-booking' ) );
		}
		echo '</div>';
	}

	/**
	 * Short labels for the applies_to values (rule 170), keyed like
	 * PromoCode::APPLIES_ALL + PromoCode::TYPES.
	 *
	 * @return array<string,string>
	 */
	public static function type_labels(): array {
		return [
			PromoCode::APPLIES_ALL => __( 'All purchase types', 'gather-grove-booking' ),
			'dropin'               => __( 'Drop-in', 'gather-grove-booking' ),
			'packages'             => __( 'Class packs', 'gather-grove-booking' ),
			'memberships'          => __( 'Memberships', 'gather-grove-booking' ),
			'appointments'         => __( 'Appointments', 'gather-grove-booking' ),
			'courses'              => __( 'Courses', 'gather-grove-booking' ),
		];
	}

	/**
	 * One line for the list's Applies To column: "All purchase types",
	 * "Drop-in + Class packs", plus " · Ceramics" when a category limit exists.
	 *
	 * @param string   $applies_to     Stored applies_to value.
	 * @param string[] $category_names Names of the code's category limit, if any.
	 */
	public static function applies_to_summary( string $applies_to, array $category_names = [] ): string {
		$labels = self::type_labels();
		$parts  = [];
		foreach ( PromoCode::applies_to_types( $applies_to ) as $type ) {
			$parts[] = $labels[ $type ] ?? $type;
		}
		$line = $parts
			? implode( ' + ', $parts )
			: __( 'Nothing — edit to choose', 'gather-grove-booking' );

		$category_names = array_values( array_filter( array_map( 'strval', $category_names ), 'strlen' ) );
		if ( $category_names ) {
			$line .= ' · ' . implode( ', ', $category_names );
		}
		return $line;
	}

	/**
	 * Validates the posted Applies To checkboxes (rule 170). Returns the
	 * canonical stored value ('all' or "dropin,packages"…), or null when
	 * nothing was ticked or an unknown value was posted — the save refuses.
	 *
	 * @param mixed $raw The unslashed $_POST['applies_to'] (array; a legacy
	 *                   single string is accepted too).
	 */
	public static function sanitize_applies_to_input( mixed $raw ): ?string {
		$tokens = is_array( $raw ) ? $raw : ( is_scalar( $raw ) ? explode( ',', (string) $raw ) : [] );
		$known  = array_merge( [ PromoCode::APPLIES_ALL ], PromoCode::TYPES );
		$clean  = [];
		foreach ( $tokens as $token ) {
			$token = is_scalar( $token ) ? sanitize_key( (string) $token ) : '';
			if ( '' === $token ) {
				continue;
			}
			if ( ! in_array( $token, $known, true ) ) {
				return null;
			}
			$clean[] = $token;
		}
		$value = PromoCode::normalize_applies_to( $clean );
		return '' === $value ? null : $value;
	}

	/**
	 * Category names in a code's class limit (the include side), for display.
	 *
	 * @param mixed $restrictions Stored restrictions JSON / array / null.
	 * @return string[]
	 */
	private static function category_limit_names( mixed $restrictions ): array {
		$names = [];
		foreach ( ClassTargeting::for_promo( $restrictions )->include_categories() as $term_id ) {
			$term = get_term( (int) $term_id, 'ggrove_class_category' );
			if ( $term instanceof \WP_Term ) {
				$names[] = $term->name;
			}
		}
		return $names;
	}

	/**
	 * Plain text; the caller escapes.
	 */
	private function restrictions_cell( object $item ): string {
		if ( empty( $item->restrictions ) ) {
			return '—';
		}
		$r = json_decode( $item->restrictions, true );
		if ( ! is_array( $r ) || empty( $r ) ) {
			return '—';
		}
		// Package restriction (1.164.0) rides in the same blob and reads first —
		// it is the harder limit of the two, and a package-scoped code is
		// usually scoped to nothing else.
		$package_summary = '';
		if ( ! empty( $r['package_ids'] ) && is_array( $r['package_ids'] ) ) {
			$titles = [];
			foreach ( array_map( 'intval', $r['package_ids'] ) as $restricted_id ) {
				$title    = get_the_title( $restricted_id );
				$titles[] = '' !== $title ? $title : (string) $restricted_id;
			}
			$package_summary = sprintf(
				/* translators: %s: comma-separated package titles the code is limited to. */
				__( 'Only: %s', 'gather-grove-booking' ),
				implode( ', ', $titles )
			);
		}

		// Unified include/exclude model — human-readable summary.
		if ( ClassTargeting::is_unified_shape( $r ) ) {
			$summary = ClassTargeting::from_array( $r )->summary();
			return '' !== $package_summary ? $package_summary . ' · ' . $summary : $summary;
		}

		if ( '' !== $package_summary ) {
			return $package_summary;
		}
		// Legacy {class_ids, term_ids, taxonomy} shape.
		$parts = [];
		if ( ! empty( $r['class_ids'] ) && is_array( $r['class_ids'] ) ) {
			$parts[] = sprintf(
				/* translators: %d: number of restricted classes */
				_n( '%d class', '%d classes', count( $r['class_ids'] ), 'gather-grove-booking' ),
				count( $r['class_ids'] )
			);
		}
		if ( ! empty( $r['term_ids'] ) && is_array( $r['term_ids'] ) && ! empty( $r['taxonomy'] ) ) {
			$tax_labels = [
				'ggrove_class_type'     => __( 'Type', 'gather-grove-booking' ),
				'ggrove_class_category' => __( 'Category', 'gather-grove-booking' ),
				'ggrove_class_level'    => __( 'Level', 'gather-grove-booking' ),
			];
			$tax_label = $tax_labels[ $r['taxonomy'] ] ?? $r['taxonomy'];
			$parts[]   = $tax_label . ' / ' . sprintf(
				/* translators: %d: number of restricted taxonomy terms */
				_n( '%d term', '%d terms', count( $r['term_ids'] ), 'gather-grove-booking' ),
				count( $r['term_ids'] )
			);
		}
		return ! empty( $parts ) ? implode( ' + ', $parts ) : '—';
	}

	private function eligibility_cell( object $item ): void {
		echo '<div class="gg-booking-table__stack">';
		if ( ! empty( $item->new_clients_only ) ) {
			Ui::badge( __( 'New clients only', 'gather-grove-booking' ), 'accent' );
		} else {
			Ui::muted( __( 'All clients', 'gather-grove-booking' ) );
		}
		if ( isset( $item->per_client_limit ) && null !== $item->per_client_limit && (int) $item->per_client_limit > 0 ) {
			$per_year = PromoCode::PERIOD_YEAR === PromoCode::sanitize_period( $item->per_client_period ?? '' );
			Ui::muted( sprintf(
				$per_year
					/* translators: %d: maximum redemptions per client per calendar year */
					? _n( '%d use per client per year', '%d uses per client per year', (int) $item->per_client_limit, 'gather-grove-booking' )
					/* translators: %d: maximum redemptions per client */
					: _n( '%d use per client', '%d uses per client', (int) $item->per_client_limit, 'gather-grove-booking' ),
				(int) $item->per_client_limit
			) );
		}
		if ( ! empty( $item->birthday_month_only ) ) {
			Ui::badge( __( 'Birthday month only', 'gather-grove-booking' ), 'accent' );
		}
		echo '</div>';
	}

	/**
	 * The "On packs" column: "One pack" or "Every pack" (rule 185).
	 */
	public static function pack_scope_cell( object $item ): string {
		return PromoCode::PACK_SCOPE_ALL === PromoCode::pack_scope( $item )
			? __( 'Every pack', 'gather-grove-booking' )
			: __( 'One pack', 'gather-grove-booking' );
	}

	/**
	 * The Uses column: "3 / 10" — or, while some uses are on hold (promo
	 * holds: an invoice or pay-at-the-door booking not paid yet),
	 * "3 used · 1 on hold / 10". Only paid uses are "used"; a hold still takes
	 * a slot under the limit.
	 */
	public static function uses_cell( object $item ): string {
		$used  = (int) ( $item->uses_count ?? 0 );
		$held  = (int) ( $item->held_count ?? 0 );
		$limit = null !== ( $item->uses_limit ?? null ) ? (string) (int) $item->uses_limit : '∞';

		if ( $held <= 0 ) {
			return $used . ' / ' . $limit;
		}

		return sprintf(
			/* translators: 1: paid uses, 2: uses on hold until a bill is paid, 3: usage limit (a number, or ∞). */
			__( '%1$d used · %2$d on hold / %3$s', 'gather-grove-booking' ),
			$used,
			$held,
			$limit
		);
	}

	/**
	 * Uses that take a slot under the limit: paid uses plus uses on hold.
	 */
	public static function spoken_for( object $item ): int {
		return (int) ( $item->uses_count ?? 0 ) + (int) ( $item->held_count ?? 0 );
	}

	/**
	 * Computed status: Inactive > Expired > Exhausted > Active. A code whose
	 * every remaining use is on hold is Exhausted — nobody can use it now.
	 */
	private function status_badge( object $item, string $now_utc ): void {
		if ( 0 === (int) $item->active ) {
			Ui::badge( __( 'Inactive', 'gather-grove-booking' ), 'muted' );
		} elseif ( ! empty( $item->expires_at ) && $item->expires_at < $now_utc ) {
			Ui::badge( __( 'Expired', 'gather-grove-booking' ), 'error' );
		} elseif ( null !== $item->uses_limit && self::spoken_for( $item ) >= (int) $item->uses_limit ) {
			Ui::badge( __( 'Exhausted', 'gather-grove-booking' ), 'warning' );
		} else {
			Ui::badge( __( 'Active', 'gather-grove-booking' ), 'success' );
		}
	}

	// ------------------------------------------------------------------
	// "Only works on some purchases" notice (rule 170)
	// ------------------------------------------------------------------

	/**
	 * The codes the notice lists: usable right now (switched on, not expired,
	 * not used up) and limited to some purchase types — an explicit set that
	 * leaves at least one of PromoCode::TYPES out (or, from junk, nothing at
	 * all). A promotion's early-bird code is left out on purpose: it is
	 * limited to one class and already works on the ways that class is sold
	 * (drop-in + courses — PromotionCodes::APPLIES_TO).
	 *
	 * @param object[] $rows    Promo code rows (PromoCode::get_all()).
	 * @param string   $now_utc 'Y-m-d H:i:s' UTC.
	 * @return object[] The matching rows, in the order given.
	 */
	public static function narrowed_codes( array $rows, string $now_utc ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( 1 !== (int) ( $row->active ?? 0 )
				|| ( ! empty( $row->expires_at ) && (string) $row->expires_at < $now_utc )
				|| ( null !== ( $row->uses_limit ?? null ) && self::spoken_for( $row ) >= (int) $row->uses_limit )
			) {
				continue;
			}
			if ( [] === self::missing_types( (string) ( $row->applies_to ?? '' ) ) ) {
				continue;
			}
			if ( PromotionCodes::is_promotion_code( $row ) ) {
				continue;
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * The purchase types (PromoCode::TYPES keys) a stored applies_to does NOT
	 * reach, read through the rule-170 reader. [] for 'all'.
	 *
	 * @return string[]
	 */
	public static function missing_types( string $applies_to ): array {
		$types = PromoCode::applies_to_types( $applies_to );
		if ( [ PromoCode::APPLIES_ALL ] === $types ) {
			return [];
		}
		return array_values( array_diff( PromoCode::TYPES, $types ) );
	}

	/**
	 * Whether the current user put the notice away while it listed every one
	 * of these codes. A code that joins the set later brings it back.
	 *
	 * @param object[] $narrowed Rows from narrowed_codes().
	 */
	private static function narrowed_notice_dismissed( array $narrowed ): bool {
		$seen = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		$seen = is_array( $seen ) ? array_map( 'intval', $seen ) : [];
		foreach ( $narrowed as $row ) {
			if ( ! in_array( (int) $row->id, $seen, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The notice itself: each narrowed code, what it does and does not work
	 * on, and a one-click "Make this code work on everything". Nothing
	 * changes until the studio clicks.
	 *
	 * @param object[] $all_items Every promo code row.
	 * @param string   $now_utc   'Y-m-d H:i:s' UTC.
	 */
	private function render_narrowed_notice( array $all_items, string $now_utc ): void {
		$narrowed = self::narrowed_codes( $all_items, $now_utc );
		if ( [] === $narrowed || self::narrowed_notice_dismissed( $narrowed ) ) {
			return;
		}

		$labels   = self::type_labels();
		$list_url = add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) );
		$post_url = admin_url( 'admin-post.php' );

		echo '<div class="gg-banner gg-banner--info gg-promo-narrowed-notice" role="status">';
		echo '<div class="gg-banner__body">';
		echo '<span class="gg-banner__title">' . esc_html(
			sprintf(
				/* translators: %d: number of promo codes. */
				_n( '%d code only works on some purchases', '%d codes only work on some purchases', count( $narrowed ), 'gather-grove-booking' ),
				count( $narrowed )
			)
		) . '</span>';
		echo '<p>' . esc_html__( 'Promo codes can now work on everything — drop-in classes, class packs, memberships, appointments and courses. The codes below are still limited to some of these. Make a code work everywhere with one click, or leave it as it is. Any class or category limit on the code stays the same.', 'gather-grove-booking' ) . '</p>';
		echo '<ul class="gg-promo-narrowed-list" style="margin:8px 0 0;">';
		foreach ( $narrowed as $row ) {
			$id      = (int) $row->id;
			$missing = array_map( static fn ( string $t ): string => $labels[ $t ] ?? $t, self::missing_types( (string) $row->applies_to ) );
			echo '<li style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 6px;">';
			echo '<code>' . esc_html( strtoupper( (string) $row->code ) ) . '</code> ';
			echo '<span>' . esc_html(
				sprintf(
					/* translators: 1: purchase types the code works on, e.g. "Drop-in + Class packs"; 2: types it does not, e.g. "Memberships, Courses". */
					__( 'Works on: %1$s. Not on: %2$s.', 'gather-grove-booking' ),
					self::applies_to_summary( (string) $row->applies_to ),
					implode( ', ', $missing )
				)
			) . '</span>';
			echo '<form method="post" action="' . esc_url( $post_url ) . '" style="display:inline;margin:0;">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::WIDEN_ACTION ) . '">';
			echo '<input type="hidden" name="promo_id" value="' . esc_attr( (string) $id ) . '">';
			wp_nonce_field( self::WIDEN_ACTION . '_' . $id, '_wpnonce', false );
			echo '<button type="submit" class="button button-small">' . esc_html__( 'Make this code work on everything', 'gather-grove-booking' ) . '</button>';
			echo '</form>';
			echo '<a href="' . esc_url( add_query_arg( [ 'action' => 'edit', 'promo_id' => $id ], $list_url ) ) . '">' . esc_html__( 'Edit', 'gather-grove-booking' ) . '</a>';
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
	 * "SUMMER10 now works on every purchase type." after a widen.
	 */
	private function render_widened_banner(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; the change itself was nonce-checked in handle_widen().
		$id  = isset( $_GET[ self::WIDENED_ARG ] ) ? absint( $_GET[ self::WIDENED_ARG ] ) : 0;
		$row = $id > 0 ? PromoCode::find_by_id( $id ) : null;
		if ( null === $row ) {
			return;
		}
		Ui::banner(
			sprintf(
				/* translators: %s: promo code. */
				__( '%s now works on every purchase type.', 'gather-grove-booking' ),
				strtoupper( (string) $row->code )
			),
			'success'
		);
	}

	/**
	 * Makes one listed code work on every purchase type (applies_to = 'all').
	 * Only `applies_to` changes; a code no longer in the narrowed set (already
	 * widened, switched off, a promotion's code) is left alone.
	 *
	 * @return bool Whether the code was widened.
	 */
	public static function widen( int $promo_id ): bool {
		$row = $promo_id > 0 ? PromoCode::find_by_id( $promo_id ) : null;
		if ( null === $row || [] === self::narrowed_codes( [ $row ], current_time( 'mysql', true ) ) ) {
			return false;
		}
		return PromoCode::update( $promo_id, [ 'applies_to' => PromoCode::APPLIES_ALL ] );
	}

	/**
	 * admin-post: "Make this code work on everything" (per-code nonce +
	 * gg_manage_bookings, like every save on this screen).
	 */
	public function handle_widen(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to change promo codes.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}
		$promo_id = isset( $_POST['promo_id'] ) ? absint( $_POST['promo_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line, per code.
		check_admin_referer( self::WIDEN_ACTION . '_' . $promo_id );

		$args = [ 'page' => 'gg-booking-promo-codes' ];
		if ( self::widen( $promo_id ) ) {
			$args[ self::WIDENED_ARG ] = $promo_id;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * admin-post: put the notice away for this user, remembering which codes
	 * it listed.
	 */
	public function handle_dismiss_narrowed(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to change promo codes.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::DISMISS_ACTION );

		$ids = array_map(
			static fn ( object $row ): int => (int) $row->id,
			self::narrowed_codes( PromoCode::get_all(), current_time( 'mysql', true ) )
		);
		update_user_meta( get_current_user_id(), self::DISMISSED_META, $ids );

		wp_safe_redirect( add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * A UTC DB datetime as a site-local date, or a dash.
	 */
	private function date_cell( string $utc ): string {
		if ( '' === $utc ) {
			return '—';
		}
		$local = DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), DateTimeHelper::get_site_timezone() );

		return $local->format( (string) get_option( 'date_format', 'Y-m-d' ) );
	}

	/**
	 * Renders the create promo code form.
	 */
	private function render_create_form(): void {
		$this->render_form( null );
	}

	/**
	 * Renders the edit promo code form.
	 */
	private function render_edit_form(): void {
		$promo_id = absint( $_GET['promo_id'] ?? 0 );
		$promo    = PromoCode::find_by_id( $promo_id );

		if ( ! $promo ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__( 'Promo code not found.', 'gather-grove-booking' ) . '</p></div></div>';
			return;
		}

		$this->render_form( $promo );
	}

	/**
	 * Shared form renderer for create/edit.
	 *
	 * @param object|null $promo Existing promo code row or null for new.
	 */
	private function render_form( ?object $promo ): void {
		$is_edit  = null !== $promo;
		$title    = $is_edit
			? __( 'Edit Promo Code', 'gather-grove-booking' )
			: __( 'Add Promo Code', 'gather-grove-booking' );

		$list_url = add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) );

		$code             = $is_edit ? $promo->code : '';
		$type             = $is_edit ? $promo->type : 'percent';
		$amount           = $is_edit ? (float) $promo->amount : '';
		$tiers            = [];
		if ( $is_edit && ! empty( $promo->tiers ) ) {
			$decoded = is_array( $promo->tiers ) ? $promo->tiers : json_decode( (string) $promo->tiers, true );
			if ( is_array( $decoded ) ) {
				$tiers = $decoded;
			}
		}
		$is_tiered        = ( 'tiered' === $type );
		$applies_types    = $is_edit ? PromoCode::applies_to_types( (string) $promo->applies_to ) : [ PromoCode::APPLIES_ALL ];
		$applies_all      = in_array( PromoCode::APPLIES_ALL, $applies_types, true );
		$uses_limit       = $is_edit && null !== $promo->uses_limit ? (int) $promo->uses_limit : '';
		$per_client_limit = $is_edit && isset( $promo->per_client_limit ) && null !== $promo->per_client_limit
			? (int) $promo->per_client_limit
			: '';
		$new_clients_only    = $is_edit && ! empty( $promo->new_clients_only ) ? 1 : 0;
		$per_client_period   = $is_edit ? PromoCode::sanitize_period( $promo->per_client_period ?? '' ) : PromoCode::PERIOD_LIFETIME;
		$birthday_month_only = $is_edit && ! empty( $promo->birthday_month_only ) ? 1 : 0;
		$applies_to_renewals = $is_edit && ! empty( $promo->applies_to_renewals ) ? 1 : 0;
		$min_quantity     = $is_edit && isset( $promo->min_quantity ) && (int) $promo->min_quantity > 1
			? (int) $promo->min_quantity
			: '';
		// Seats per use: a new code covers 1 seat; an existing code shows what
		// it has (a pre-seat-limit row reads Unlimited — PromoCode::seats_cap()).
		$seats_cap        = $is_edit ? PromoCode::seats_cap( $promo ) : 1;
		$seats_mode       = null === $seats_cap ? 'unlimited' : ( 1 === $seats_cap ? 'one' : 'number' );
		$seats_number     = null !== $seats_cap && $seats_cap > 1 ? $seats_cap : 2;
		// On packs: a new code discounts one pack of a multi-pack order.
		$pack_scope       = $is_edit ? PromoCode::pack_scope( $promo ) : PromoCode::PACK_SCOPE_ONE;
		$expires_at       = $is_edit && ! empty( $promo->expires_at )
			? gmdate( 'Y-m-d', strtotime( $promo->expires_at ) )
			: '';
		$active     = $is_edit ? (int) $promo->active : 1;
		$promo_id   = $is_edit ? (int) $promo->id : 0;

		$nonce = wp_create_nonce( 'gather_grove_promo_code_save' );

		Ui::page_open( $title );
		echo '<a class="gg-booking-back-link" href="' . esc_url( $list_url ) . '">&larr; ' . esc_html__( 'Back to Promo Codes', 'gather-grove-booking' ) . '</a>';

		Ui::card_open( '', '', '', 'gg-booking-form-card' );
		echo '<form id="gg-booking-promo-form" method="post">';
		echo '<input type="hidden" name="promo_id" value="' . esc_attr( (string) $promo_id ) . '">';
		echo '<input type="hidden" name="nonce" value="' . esc_attr( $nonce ) . '">';

		echo '<table class="form-table">';

		// Code.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-code">' . esc_html__( 'Code', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="text" id="gg-booking-promo-code" name="code" value="' . esc_attr( strtoupper( $code ) ) . '" class="regular-text" required style="text-transform:uppercase;"></td>';
		echo '</tr>';

		// Type.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-type">' . esc_html__( 'Discount Type', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><select id="gg-booking-promo-type" name="type">';
		echo '<option value="percent"' . selected( $type, 'percent', false ) . '>' . esc_html__( 'Percent (%)', 'gather-grove-booking' ) . '</option>';
		echo '<option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Fixed (%s)', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site_symbol() ) ) . '</option>';
		echo '<option value="tiered"' . selected( $type, 'tiered', false ) . '>' . esc_html__( 'Tiered (by quantity)', 'gather-grove-booking' ) . '</option>';
		echo '</select></td>';
		echo '</tr>';

		// Amount (flat codes only — hidden for tiered). Not `required` because a
		// tiered code leaves it blank; the save handler validates per-type.
		echo '<tr id="gg-promo-amount-row"' . ( $is_tiered ? ' style="display:none;"' : '' ) . '>';
		echo '<th scope="row"><label for="gg-booking-promo-amount">' . esc_html__( 'Amount', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="number" id="gg-booking-promo-amount" name="amount" value="' . esc_attr( (string) $amount ) . '" step="0.01" min="0.01" class="small-text"></td>';
		echo '</tr>';

		// Tier ladder (tiered codes only). Each band: min quantity + discount
		// (percent/fixed). The active band is the highest whose min the order
		// quantity reaches. Below the lowest band, the code does not apply.
		echo '<tr id="gg-promo-tiers-row"' . ( $is_tiered ? '' : ' style="display:none;"' ) . '>';
		echo '<th scope="row">' . esc_html__( 'Discount Tiers', 'gather-grove-booking' ) . '</th>';
		echo '<td>';
		echo '<div id="gg-promo-tiers-list">';
		$tier_index = 0;
		foreach ( $tiers as $band ) {
			if ( ! is_array( $band ) ) {
				continue;
			}
			$b_min  = isset( $band['min_qty'] ) ? max( 1, (int) $band['min_qty'] ) : 2;
			$b_type = ( isset( $band['type'] ) && 'fixed' === $band['type'] ) ? 'fixed' : 'percent';
			$b_amt  = isset( $band['amount'] ) ? (float) $band['amount'] : '';
			echo wp_kses( $this->render_tier_row( $tier_index, $b_min, $b_type, (string) $b_amt ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- builder emits escaped markup.
			$tier_index++;
		}
		echo '</div>';
		echo '<p><button type="button" class="button" id="gg-promo-add-tier">' . esc_html__( '+ Add tier', 'gather-grove-booking' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Example: "2" → 10% and "4" → 20% gives 10% off for 2–3 spots and 20% off for 4 or more. Quantity counts seats in a group booking or members in a family order.', 'gather-grove-booking' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		// Applies to — one or more purchase types (rule 170). "All purchase
		// types" is the first, recommended choice and what a NEW code starts
		// on; while it is ticked the individual types are greyed out (the
		// inline JS) — untick it to narrow the code. The save re-checks.
		$type_labels = [
			'dropin'       => [ __( 'Drop-in classes', 'gather-grove-booking' ), __( 'single sessions, including a drop-in on a course that allows one', 'gather-grove-booking' ) ],
			'packages'     => [ __( 'Class packs', 'gather-grove-booking' ), __( 'also course-access packages', 'gather-grove-booking' ) ],
			'memberships'  => [ __( 'Memberships', 'gather-grove-booking' ), '' ],
			'appointments' => [ __( 'Appointments (1:1 services)', 'gather-grove-booking' ), '' ],
			'courses'      => [ __( 'Courses & series', 'gather-grove-booking' ), __( 'enrolling in a whole course at its course price', 'gather-grove-booking' ) ],
		];
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Applies To', 'gather-grove-booking' ) . '</th>';
		echo '<td><fieldset id="gg-booking-promo-applies">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Applies To', 'gather-grove-booking' ) . '</legend>';
		echo '<label class="gg-promo-applies-all-label" style="display:inline-block;margin-bottom:6px;"><input type="checkbox" id="gg-promo-applies-all" name="applies_to[]" value="all"' . checked( $applies_all, true, false ) . '> ';
		echo '<strong>' . esc_html__( 'All purchase types', 'gather-grove-booking' ) . '</strong> ';
		echo '<span class="description">' . esc_html__( '(recommended)', 'gather-grove-booking' ) . '</span></label><br>';
		echo '<span class="description" style="display:block;margin:0 0 8px 1.5em;">' . esc_html__( 'Drop-in classes, class packs, memberships, appointments and courses — and any purchase type added later.', 'gather-grove-booking' ) . '</span>';
		echo '<span class="description" style="display:block;margin:0 0 4px 1.5em;">' . esc_html__( 'Or only these:', 'gather-grove-booking' ) . '</span>';
		foreach ( $type_labels as $type_key => $type_label ) {
			echo '<label style="margin-left:1.5em;"><input type="checkbox" class="gg-promo-applies-type" name="applies_to[]" value="' . esc_attr( $type_key ) . '"'
				. checked( ! $applies_all && in_array( $type_key, $applies_types, true ), true, false )
				. disabled( $applies_all, true, false ) . '> '
				. esc_html( $type_label[0] ) . '</label>';
			if ( '' !== $type_label[1] ) {
				echo ' <span class="description">(' . esc_html( $type_label[1] ) . ')</span>';
			}
			echo '<br>';
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'A new code works on everything. To limit it, untick "All purchase types" and tick the ones you want. A class or category limit below still applies either way.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Membership renewals — only meaningful when the code can hit a
		// membership checkout, so the row hides unless All purchase types or
		// Memberships is ticked.
		$renewals_row_hidden = ! PromoCode::can_discount_renewals( $applies_types );
		echo '<tr id="gg-promo-renewals-row"' . ( $renewals_row_hidden ? ' style="display:none;"' : '' ) . '>';
		echo '<th scope="row">' . esc_html__( 'Membership Renewals', 'gather-grove-booking' ) . '</th>';
		echo '<td><label><input type="checkbox" name="applies_to_renewals" value="1"' . checked( $applies_to_renewals, 1, false ) . '> ';
		echo esc_html__( 'Apply the discount to every renewal, not just the first payment', 'gather-grove-booking' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Memberships only. When checked, a membership bought with this code keeps the discount on every monthly renewal — use for an agreed ongoing rate (e.g. a family paying a negotiated price). When unchecked, only the first payment is discounted and renewals bill at full price. Has no effect on class packs or drop-ins.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Class targeting — unified include/exclude model shared with packages &
		// memberships (rule 72). "Applies to" (empty = all classes) AND not in
		// "Except". Each group = Category checklist (OR) + specific-class
		// multiselect (OR).
		$targeting = ( $is_edit && $promo )
			? ClassTargeting::for_promo( $promo->restrictions ?? null )
			: new ClassTargeting();

		// One-time heads-up when an older code restricted by Type/Level — the
		// unified UI is category-only, so for_promo() couldn't map it. The legacy
		// rule still enforces at checkout until the studio re-picks + saves here.
		$legacy_taxonomy_warning = '';
		if ( $is_edit && ! empty( $promo->restrictions ) ) {
			$decoded_r = json_decode( $promo->restrictions, true );
			if ( is_array( $decoded_r )
				&& ! ClassTargeting::is_unified_shape( $decoded_r )
				&& ! empty( $decoded_r['term_ids'] )
				&& in_array( $decoded_r['taxonomy'] ?? '', [ 'ggrove_class_type', 'ggrove_class_level' ], true ) ) {
				$legacy_taxonomy_warning = __( 'This code previously restricted by Class Type or Level. That option has been replaced by Category + specific-class targeting below. The old rule still applies until you set the equivalent here and save.', 'gather-grove-booking' );
			}
		}

		$categories = get_terms( [
			'taxonomy'   => 'ggrove_class_category',
			'hide_empty' => false,
		] );
		$categories = ( is_array( $categories ) && ! is_wp_error( $categories ) ) ? $categories : [];

		$types = get_terms( [
			'taxonomy'   => 'ggrove_class_type',
			'hide_empty' => false,
		] );
		$types = ( is_array( $types ) && ! is_wp_error( $types ) ) ? $types : [];

		$levels = get_terms( [
			'taxonomy'   => 'ggrove_class_level',
			'hide_empty' => false,
		] );
		$levels = ( is_array( $levels ) && ! is_wp_error( $levels ) ) ? $levels : [];

		$all_classes = get_posts( [
			'post_type'   => 'ggrove_class',
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => 'title',
			'order'       => 'ASC',
		] );

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Only for these categories (optional)', 'gather-grove-booking' ) . '</th>';
		\GatherGrove\Booking\Admin\Support\TargetingFields::render_group( [
			'field_prefix'     => 'targeting_include',
			'open'             => true,
			'empty_summary'    => __( 'All classes (nothing selected)', 'gather-grove-booking' ),
			'taxonomies'       => [
				[ 'suffix' => 'category_ids', 'terms' => $categories, 'selected' => $targeting->include_categories(), 'label' => __( 'Categories', 'gather-grove-booking' ), 'empty' => __( 'No class categories defined yet.', 'gather-grove-booking' ) ],
				[ 'suffix' => 'level_ids',    'terms' => $levels,     'selected' => $targeting->include_levels(),     'label' => __( 'Levels', 'gather-grove-booking' ),     'empty' => __( 'No class levels defined yet.', 'gather-grove-booking' ) ],
				[ 'suffix' => 'type_ids',     'terms' => $types,      'selected' => $targeting->include_types(),      'label' => __( 'Types', 'gather-grove-booking' ),      'empty' => __( 'No class types defined yet.', 'gather-grove-booking' ) ],
			],
			'classes'          => $all_classes,
			'selected_classes' => $targeting->include_classes(),
			'help'             => __( 'Leave empty for no category limit. A category includes its subcategories (Ceramics covers Wheel Throwing). A limit combines with Applies To using AND: "Class packs" + Ceramics means Ceramics class packs only, and "Drop-in" + Ceramics means Ceramics drop-ins only. A class pack or membership counts only when every class it can be used for is in the limit, so a studio-wide pack does not qualify. Appointments never match a category limit. Levels, types and specific classes narrow the same way.', 'gather-grove-booking' ),
		] );
		echo '</tr>';

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Except', 'gather-grove-booking' ) . '</th>';
		\GatherGrove\Booking\Admin\Support\TargetingFields::render_group( [
			'field_prefix'     => 'targeting_exclude',
			'open'             => false,
			'empty_summary'    => __( 'Nothing excluded', 'gather-grove-booking' ),
			'taxonomies'       => [
				[ 'suffix' => 'category_ids', 'terms' => $categories, 'selected' => $targeting->exclude_categories(), 'label' => __( 'Categories', 'gather-grove-booking' ), 'empty' => __( 'No class categories defined yet.', 'gather-grove-booking' ) ],
				[ 'suffix' => 'level_ids',    'terms' => $levels,     'selected' => $targeting->exclude_levels(),     'label' => __( 'Levels', 'gather-grove-booking' ),     'empty' => __( 'No class levels defined yet.', 'gather-grove-booking' ) ],
				[ 'suffix' => 'type_ids',     'terms' => $types,      'selected' => $targeting->exclude_types(),      'label' => __( 'Types', 'gather-grove-booking' ),      'empty' => __( 'No class types defined yet.', 'gather-grove-booking' ) ],
			],
			'classes'          => $all_classes,
			'selected_classes' => $targeting->exclude_classes(),
			'help'             => __( 'Anything selected here is excluded even if it matches "Applies to".', 'gather-grove-booking' ),
		] );
		echo '</tr>';

		if ( '' !== $legacy_taxonomy_warning ) {
			echo '<tr><td colspan="2"><p class="description" style="color:#7c2d12;">' . esc_html( $legacy_taxonomy_warning ) . '</p></td></tr>';
		}

		// Package restriction (1.164.0) — a plain list of ggrove_package posts.
		// This is what makes a single-product code safe to hand out: with a
		// package picked, the code buys THAT package and nothing else, on every
		// rail (shop modal, gift, hosted enrollment checkout). Left empty the
		// code behaves as before and applies to whatever "Applies to" allows.
		$restricted_packages = [];
		if ( $is_edit && ! empty( $promo->restrictions ) ) {
			$decoded_pkg = json_decode( (string) $promo->restrictions, true );
			if ( is_array( $decoded_pkg ) && ! empty( $decoded_pkg['package_ids'] ) && is_array( $decoded_pkg['package_ids'] ) ) {
				$restricted_packages = array_map( 'intval', $decoded_pkg['package_ids'] );
			}
		}

		$all_packages = get_posts( [
			'post_type'   => 'ggrove_package',
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => 'title',
			'order'       => 'ASC',
		] );

		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-packages">' . esc_html__( 'Only these packages', 'gather-grove-booking' ) . '</label></th>';
		echo '<td>';
		if ( empty( $all_packages ) ) {
			echo '<p class="description">' . esc_html__( 'No published packages yet.', 'gather-grove-booking' ) . '</p>';
		} else {
			echo '<select id="gg-booking-promo-packages" name="restrict_package_ids[]" multiple size="' . esc_attr( (string) min( 8, max( 3, count( $all_packages ) ) ) ) . '" style="min-width:320px;">';
			foreach ( $all_packages as $package_post ) {
				echo '<option value="' . esc_attr( (string) $package_post->ID ) . '"'
					. selected( in_array( (int) $package_post->ID, $restricted_packages, true ), true, false ) . '>'
					. esc_html( get_the_title( $package_post ) ) . '</option>';
			}
			echo '</select>';
		}
		echo '<p class="description">' . esc_html__( 'Leave empty to apply to any package. Pick one or more and the code works ONLY when buying those — it is refused on class bookings, appointments and every other package.', 'gather-grove-booking' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		// Uses limit.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-limit">' . esc_html__( 'Total Usage Limit', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="number" id="gg-booking-promo-limit" name="uses_limit" value="' . esc_attr( (string) $uses_limit ) . '" min="0" step="1" class="small-text">';
		echo '<p class="description">' . esc_html__( 'Total redemptions allowed across all clients. Leave blank for unlimited.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Per-client limit.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-per-client">' . esc_html__( 'Per-Client Limit', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="number" id="gg-booking-promo-per-client" name="per_client_limit" value="' . esc_attr( (string) $per_client_limit ) . '" min="0" step="1" class="small-text"> ';
		echo '<select name="per_client_period" aria-label="' . esc_attr__( 'Per-client limit period', 'gather-grove-booking' ) . '">';
		echo '<option value="lifetime"' . selected( $per_client_period, PromoCode::PERIOD_LIFETIME, false ) . '>' . esc_html__( 'per client, ever', 'gather-grove-booking' ) . '</option>';
		echo '<option value="year"' . selected( $per_client_period, PromoCode::PERIOD_YEAR, false ) . '>' . esc_html__( 'per client, per calendar year', 'gather-grove-booking' ) . '</option>';
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Maximum times a single client (by email) can use this code. Leave blank for unlimited. "Per calendar year" starts counting again every January 1 — right for a birthday or anniversary code.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Minimum quantity (group discount — "X off when booking N+"). Hidden for
		// tiered codes, whose floor is the lowest tier's quantity.
		echo '<tr id="gg-promo-minqty-row"' . ( $is_tiered ? ' style="display:none;"' : '' ) . '>';
		echo '<th scope="row"><label for="gg-booking-promo-min-quantity">' . esc_html__( 'Minimum Quantity', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="number" id="gg-booking-promo-min-quantity" name="min_quantity" value="' . esc_attr( (string) $min_quantity ) . '" min="1" step="1" class="small-text">';
		echo '<p class="description">' . esc_html__( 'Require this many spots in a single order before the code applies — e.g. set 2 for a "discount when booking 2 or more" group offer. Counts seats in a group booking or members in a family order. Leave blank or 1 for no minimum.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Seats per use: how many seats ONE use discounts.
		echo '<tr id="gg-promo-seats-row">';
		echo '<th scope="row">' . esc_html__( 'Seats per use', 'gather-grove-booking' ) . '</th>';
		echo '<td><fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Seats per use', 'gather-grove-booking' ) . '</legend>';
		echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="seats_mode" value="one"' . checked( $seats_mode, 'one', false ) . '> ' . esc_html__( '1 seat (recommended)', 'gather-grove-booking' ) . '</label>';
		echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="seats_mode" value="number"' . checked( $seats_mode, 'number', false ) . '> ' . esc_html__( 'Up to', 'gather-grove-booking' ) . ' ';
		echo '<input type="number" name="seats_number" id="gg-booking-promo-seats-number" value="' . esc_attr( (string) $seats_number ) . '" min="2" max="' . esc_attr( (string) PromoCode::SEATS_PER_USE_MAX ) . '" step="1" class="small-text" aria-label="' . esc_attr__( 'Seats per use', 'gather-grove-booking' ) . '"> ' . esc_html__( 'seats', 'gather-grove-booking' ) . '</label>';
		echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="seats_mode" value="unlimited"' . checked( $seats_mode, 'unlimited', false ) . '> ' . esc_html__( 'Unlimited — every seat in the order', 'gather-grove-booking' ) . '</label>';
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'How many seats one use of the code discounts: the seats in a group booking or a booking with guests, the members in a family order, or seats added to a booking. Seats past this pay full price — the code still works, and checkout shows "Code covers 1 of 3 seats". A full-discount code with 1 seat lets one person in free, not their whole group. A group discount ("2 or more") needs at least that many.', 'gather-grove-booking' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		// On packs: how many packs of a multi-pack order ONE use discounts.
		echo '<tr id="gg-promo-packs-row">';
		echo '<th scope="row">' . esc_html__( 'On packs', 'gather-grove-booking' ) . '</th>';
		echo '<td><fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'On packs', 'gather-grove-booking' ) . '</legend>';
		echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="pack_scope" value="' . esc_attr( PromoCode::PACK_SCOPE_ONE ) . '"' . checked( $pack_scope, PromoCode::PACK_SCOPE_ONE, false ) . '> ' . esc_html__( 'One pack (recommended)', 'gather-grove-booking' ) . '</label>';
		echo '<label style="display:block;margin:0 0 4px;"><input type="radio" name="pack_scope" value="' . esc_attr( PromoCode::PACK_SCOPE_ALL ) . '"' . checked( $pack_scope, PromoCode::PACK_SCOPE_ALL, false ) . '> ' . esc_html__( 'Every pack in the order', 'gather-grove-booking' ) . '</label>';
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'When someone buys more than one of a pack in a single order — a pack where they choose how many, or several bought for someone else — how many of them one use of this code discounts. The rest pay full price, and checkout shows "Code covers 1 of 3 packs". A group discount covers every pack.', 'gather-grove-booking' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		// New clients only.
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Eligibility', 'gather-grove-booking' ) . '</th>';
		echo '<td><label><input type="checkbox" name="new_clients_only" value="1"' . checked( $new_clients_only, 1, false ) . '> ';
		echo esc_html__( 'New clients only (no previous bookings)', 'gather-grove-booking' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'When checked, clients who have previously booked a class cannot use this code. Guest status does not matter — what matters is whether they have any booking history.', 'gather-grove-booking' ) . '</p>';
		echo '<label><input type="checkbox" name="birthday_month_only" value="1"' . checked( $birthday_month_only, 1, false ) . '> ';
		echo esc_html__( 'Only during the client’s birthday month', 'gather-grove-booking' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'The code works only for a signed-in client whose birthday month (from their profile) is this month. Pair it with a limit of 1 per calendar year for a "free class in your birthday month" code that is safe to share.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Expires at.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-expires">' . esc_html__( 'Expires', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="date" id="gg-booking-promo-expires" name="expires_at" value="' . esc_attr( $expires_at ) . '">';
		echo '<p class="description">' . esc_html__( 'Leave blank for no expiration.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Active.
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Active', 'gather-grove-booking' ) . '</th>';
		echo '<td><label><input type="checkbox" name="active" value="1"' . checked( $active, 1, false ) . '> ';
		echo esc_html__( 'Promo code is active', 'gather-grove-booking' ) . '</label></td>';
		echo '</tr>';

		echo '</table>';

		echo '<p class="submit">';
		echo '<button type="submit" class="button button-primary" id="gg-booking-promo-save">' . esc_html__( 'Save Promo Code', 'gather-grove-booking' ) . '</button>';
		echo '</p>';
		echo '<div id="gg-booking-promo-feedback" class="gg-booking-form-feedback" style="display:none;"></div>';
		echo '</form>';
		Ui::card_close();
		Ui::page_close();

		// Form submission JS.
		$saving_msg     = __( 'Saving...', 'gather-grove-booking' );
		$error_msg      = __( 'Error saving promo code.', 'gather-grove-booking' );
		$save_label_msg = __( 'Save Promo Code', 'gather-grove-booking' );
		$applies_required_msg = __( 'Choose at least one purchase type under Applies To.', 'gather-grove-booking' );
		// Translation-ready labels for the JS-built (dynamically added) tier rows.
		$tier_labels = [
			'minQty'   => __( 'Min qty', 'gather-grove-booking' ),
			'percent'  => __( 'Percent (%)', 'gather-grove-booking' ),
			'fixed'    => sprintf( /* translators: %s: currency symbol */ __( 'Fixed (%s)', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site_symbol() ),
			'discount' => __( 'Discount', 'gather-grove-booking' ),
			'remove'   => __( 'Remove', 'gather-grove-booking' ),
		];
		ob_start();
		?>
		// Tier-builder: type-toggle + add/remove rows. The active band at booking
		// time is resolved server-side (PromoCodeService::resolve_tier).
		(function(){
			var typeSel = document.getElementById('gg-booking-promo-type');
			if ( ! typeSel ) return;
			var amountRow = document.getElementById('gg-promo-amount-row');
			var minqtyRow = document.getElementById('gg-promo-minqty-row');
			var tiersRow  = document.getElementById('gg-promo-tiers-row');
			var list      = document.getElementById('gg-promo-tiers-list');
			var addBtn    = document.getElementById('gg-promo-add-tier');
			var labels    = <?php echo wp_json_encode( $tier_labels ); ?>;
			var counter   = list ? list.querySelectorAll('.gg-promo-tier').length : 0;

			function toggle(){
				var tiered = ( typeSel.value === 'tiered' );
				if ( amountRow ) { amountRow.style.display = tiered ? 'none' : ''; }
				if ( minqtyRow ) { minqtyRow.style.display = tiered ? 'none' : ''; }
				if ( tiersRow )  { tiersRow.style.display  = tiered ? '' : 'none'; }
			}
			typeSel.addEventListener('change', toggle);

			// Seats per use: a group discount (tiers, or a minimum quantity of
			// 2+) is for the whole group, so a code switched to one starts on
			// Unlimited instead of "1 seat" — the save would refuse 1.
			function seatsForGroup(){
				var minEl = document.getElementById('gg-booking-promo-min-quantity');
				var group = typeSel.value === 'tiered' || ( minEl && parseInt( minEl.value, 10 ) > 1 );
				var one   = document.querySelector('input[name="seats_mode"][value="one"]');
				var unl   = document.querySelector('input[name="seats_mode"][value="unlimited"]');
				if ( group && one && one.checked && unl ) { unl.checked = true; }
				var onePack = document.querySelector('input[name="pack_scope"][value="one"]');
				var allPack = document.querySelector('input[name="pack_scope"][value="all"]');
				if ( group && onePack && onePack.checked && allPack ) { allPack.checked = true; }
			}
			typeSel.addEventListener('change', seatsForGroup);
			var minQtyEl = document.getElementById('gg-booking-promo-min-quantity');
			if ( minQtyEl ) { minQtyEl.addEventListener('change', seatsForGroup); }

			// Applies To checkboxes (rule 170): "All purchase types" greys out the
			// individual types (disabled boxes are not posted). The renewals
			// row shows only when the code can reach a membership checkout
			// (server ignores the flag otherwise).
			var appliesSet  = document.getElementById('gg-booking-promo-applies');
			var appliesAll  = document.getElementById('gg-promo-applies-all');
			var renewalsRow = document.getElementById('gg-promo-renewals-row');
			if ( appliesSet && appliesAll ) {
				var typeBoxes = appliesSet.querySelectorAll('.gg-promo-applies-type');
				var syncApplies = function(){
					var memberships = false;
					for ( var i = 0; i < typeBoxes.length; i++ ) {
						typeBoxes[i].disabled = appliesAll.checked;
						if ( appliesAll.checked ) { typeBoxes[i].checked = false; }
						if ( typeBoxes[i].value === 'memberships' && typeBoxes[i].checked ) { memberships = true; }
					}
					if ( renewalsRow ) {
						renewalsRow.style.display = ( appliesAll.checked || memberships ) ? '' : 'none';
					}
				};
				appliesSet.addEventListener('change', syncApplies);
			}

			function rowHtml(i){
				return '<div class="gg-promo-tier" style="margin-bottom:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">'
					+ '<label>' + labels.minQty + ' <input type="number" name="tiers['+i+'][min_qty]" value="2" min="2" step="1" class="small-text"></label> '
					+ '<select name="tiers['+i+'][type]"><option value="percent">' + labels.percent + '</option><option value="fixed">' + labels.fixed + '</option></select> '
					+ '<input type="number" name="tiers['+i+'][amount]" min="0.01" step="0.01" class="small-text" placeholder="' + labels.discount + '"> '
					+ '<button type="button" class="button-link-delete gg-promo-tier-remove">' + labels.remove + '</button>'
					+ '</div>';
			}
			if ( addBtn && list ) {
				addBtn.addEventListener('click', function(){
					var tmp = document.createElement('div');
					tmp.innerHTML = rowHtml(counter++);
					list.appendChild(tmp.firstChild);
				});
			}
			if ( list ) {
				list.addEventListener('click', function(e){
					if ( e.target && e.target.classList.contains('gg-promo-tier-remove') ) {
						var row = e.target.closest('.gg-promo-tier');
						if ( row ) { row.parentNode.removeChild(row); }
					}
				});
			}
		})();

		(function(){
			var form = document.getElementById('gg-booking-promo-form');
			if ( ! form ) return;

			form.addEventListener('submit', function(e){
				e.preventDefault();
				var btn      = document.getElementById('gg-booking-promo-save');
				var feedback = document.getElementById('gg-booking-promo-feedback');
				if ( ! form.querySelector('input[name="applies_to[]"]:checked') ) {
					feedback.textContent = <?php echo wp_json_encode( $applies_required_msg ); ?>;
					feedback.style.display = 'block';
					feedback.style.color = '#b91c1c';
					return;
				}
				btn.disabled = true;
				btn.textContent = <?php echo wp_json_encode( $saving_msg ); ?>;
				feedback.style.display = 'none';

				var data = new FormData(form);
				data.append('action', 'gather_grove_save_promo_code');

				fetch(ajaxurl, {
					method: 'POST',
					body: data
				})
				.then(function(r){ return r.json(); })
				.then(function(resp){
					if ( resp.success && resp.data && resp.data.redirect ) {
						window.location.href = resp.data.redirect;
					} else {
						feedback.textContent = (resp.data && resp.data.message) || <?php echo wp_json_encode( $error_msg ); ?>;
						feedback.style.display = 'block';
						feedback.style.color = '#b91c1c';
						btn.disabled = false;
						btn.textContent = <?php echo wp_json_encode( $save_label_msg ); ?>;
					}
				})
				.catch(function(){
					feedback.textContent = <?php echo wp_json_encode( $error_msg ); ?>;
					feedback.style.display = 'block';
					feedback.style.color = '#b91c1c';
					btn.disabled = false;
					btn.textContent = <?php echo wp_json_encode( $save_label_msg ); ?>;
				});
			});
		})();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/**
	 * Renders one server-side tier-builder row (the matching client-side template
	 * lives in the inline JS above). Returns escaped markup.
	 *
	 * @param int    $index   The 0-based row index (drives the tiers[i][...] names).
	 * @param int    $min_qty Minimum order quantity for the band.
	 * @param string $type    'percent' or 'fixed'.
	 * @param string $amount  Discount amount as a string (blank for a fresh row).
	 */
	private function render_tier_row( int $index, int $min_qty, string $type, string $amount ): string {
		$name  = 'tiers[' . $index . ']';
		$html  = '<div class="gg-promo-tier" style="margin-bottom:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">';
		$html .= '<label>' . esc_html__( 'Min qty', 'gather-grove-booking' ) . ' ';
		$html .= '<input type="number" name="' . esc_attr( $name . '[min_qty]' ) . '" value="' . esc_attr( (string) $min_qty ) . '" min="2" step="1" class="small-text"></label> ';
		$html .= '<select name="' . esc_attr( $name . '[type]' ) . '">';
		$html .= '<option value="percent"' . selected( $type, 'percent', false ) . '>' . esc_html__( 'Percent (%)', 'gather-grove-booking' ) . '</option>';
		$html .= '<option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Fixed (%s)', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site_symbol() ) ) . '</option>';
		$html .= '</select> ';
		$html .= '<input type="number" name="' . esc_attr( $name . '[amount]' ) . '" value="' . esc_attr( $amount ) . '" min="0.01" step="0.01" class="small-text" placeholder="' . esc_attr__( 'Discount', 'gather-grove-booking' ) . '"> ';
		$html .= '<button type="button" class="button-link-delete gg-promo-tier-remove">' . esc_html__( 'Remove', 'gather-grove-booking' ) . '</button>';
		$html .= '</div>';
		return $html;
	}

	/**
	 * Reads a POSTed array of positive ints. Nonce is verified by the caller
	 * (ajax_save_promo_code).
	 *
	 * @return int[]
	 */
	private function post_id_list( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return [];
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return array_values( array_filter( array_map( 'absint', wp_unslash( $_POST[ $key ] ) ) ) );
	}

	/**
	 * AJAX handler: create or update a promo code.
	 */
	public function ajax_save_promo_code(): void {
		check_ajax_referer( 'gather_grove_promo_code_save', 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		$promo_id         = absint( $_POST['promo_id'] ?? 0 );
		$code             = strtolower( sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ) );
		$type             = sanitize_key( $_POST['type'] ?? 'percent' );
		$amount           = floatval( wp_unslash( $_POST['amount'] ?? 0 ) );
		// A checkbox set since 1.199.0 (rule 170); validated below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_applies_to_input() sanitize_key()s each token and allow-lists it.
		$applies_to       = self::sanitize_applies_to_input( isset( $_POST['applies_to'] ) ? wp_unslash( $_POST['applies_to'] ) : [] );
		$uses_limit       = absint( $_POST['uses_limit'] ?? 0 );
		$per_client_limit = absint( $_POST['per_client_limit'] ?? 0 );
		$new_clients_only = isset( $_POST['new_clients_only'] ) ? 1 : 0;
		$per_client_period   = PromoCode::sanitize_period( sanitize_key( wp_unslash( $_POST['per_client_period'] ?? '' ) ) );
		$birthday_month_only = isset( $_POST['birthday_month_only'] ) ? 1 : 0;
		$min_quantity     = max( 1, absint( $_POST['min_quantity'] ?? 1 ) );
		// Seats per use: 'one' (the default), 'number' (2+), or 'unlimited'.
		// A form without the choice (a tab opened before it existed) leaves
		// the code's seats alone — never limits an Unlimited code silently.
		$seats_posted     = isset( $_POST['seats_mode'] );
		$seats_mode       = sanitize_key( wp_unslash( $_POST['seats_mode'] ?? 'one' ) );
		$seats_per_use    = 'unlimited' === $seats_mode
			? null
			: ( 'number' === $seats_mode ? PromoCode::sanitize_seats_per_use( absint( $_POST['seats_number'] ?? 0 ) ) : 1 );
		if ( 'number' === $seats_mode && null === $seats_per_use ) {
			wp_send_json_error( [ 'message' => __( 'Enter how many seats one use covers, or choose Unlimited.', 'gather-grove-booking' ) ] );
		}
		// On packs: 'one' or 'all'. Like seats, a form without the choice
		// leaves the code's packs alone.
		$pack_posted = isset( $_POST['pack_scope'] );
		$pack_scope  = PromoCode::sanitize_pack_scope( sanitize_key( wp_unslash( $_POST['pack_scope'] ?? '' ) ) );
		if ( $pack_posted && null === $pack_scope ) {
			wp_send_json_error( [ 'message' => __( 'Choose how many packs one use of the code discounts.', 'gather-grove-booking' ) ] );
		}
		// Renewal flag only makes sense where a membership checkout can occur.
		$applies_to_renewals = isset( $_POST['applies_to_renewals'] )
			&& null !== $applies_to && PromoCode::can_discount_renewals( $applies_to ) ? 1 : 0;
		$expires_at       = sanitize_text_field( wp_unslash( $_POST['expires_at'] ?? '' ) );
		$active           = isset( $_POST['active'] ) ? 1 : 0;

		// Tiered codes carry a ladder of bands instead of a flat amount.
		$is_tiered = ( 'tiered' === $type );
		$tiers     = $is_tiered ? $this->sanitize_tiers_from_post() : [];

		// Validate.
		if ( '' === $code ) {
			wp_send_json_error( [ 'message' => __( 'Code is required.', 'gather-grove-booking' ) ] );
		}
		if ( ! in_array( $type, [ 'percent', 'fixed', 'tiered' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid discount type.', 'gather-grove-booking' ) ] );
		}
		if ( $is_tiered ) {
			if ( empty( $tiers ) ) {
				wp_send_json_error( [ 'message' => __( 'Add at least one discount tier (minimum quantity + discount).', 'gather-grove-booking' ) ] );
			}
			$amount = 0.0; // Flat amount is unused for tiered codes.
		} elseif ( $amount <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Amount must be greater than zero.', 'gather-grove-booking' ) ] );
		}
		if ( null === $applies_to ) {
			wp_send_json_error( [ 'message' => __( 'Choose at least one purchase type under Applies To.', 'gather-grove-booking' ) ] );
		}
		// A group discount must cover the group it needs.
		$seats_floor = PromoSeatsNotice::floor_for( $type, $is_tiered ? 1 : $min_quantity, $tiers );
		if ( $seats_posted && null !== $seats_per_use && $seats_per_use < $seats_floor ) {
			wp_send_json_error( [
				'message' => sprintf(
					/* translators: %d: the smallest group the code needs. */
					__( 'This code needs %1$d or more seats in an order, so Seats per use must be at least %1$d (or Unlimited).', 'gather-grove-booking' ),
					$seats_floor
				),
			] );
		}

		// A group discount covers the whole order of packs too.
		if ( $pack_posted && PromoCode::PACK_SCOPE_ONE === $pack_scope
			&& PromoCode::is_group_discount( [ 'type' => $type, 'min_quantity' => $min_quantity ] )
			&& PromoCode::applies_to_context( $applies_to, 'packages' )
		) {
			wp_send_json_error( [ 'message' => __( 'This is a group discount, so it must cover every pack in the order. Choose "Every pack in the order" under On packs.', 'gather-grove-booking' ) ] );
		}

		// Convert expires_at date to UTC datetime.
		$expires_utc = null;
		if ( '' !== $expires_at ) {
			$dt = \DateTime::createFromFormat( 'Y-m-d', $expires_at );
			if ( $dt ) {
				// Set to end of day UTC.
				$expires_utc = $dt->format( 'Y-m-d' ) . ' 23:59:59';
			}
		}

		// Build restrictions from the unified include/exclude targeting (the same
		// ClassTargeting model packages & memberships use). Stored as the
		// canonical {include,exclude} JSON; null when nothing is restricted.
		$targeting = new ClassTargeting(
			include_categories: $this->post_id_list( 'targeting_include_category_ids' ),
			include_classes:    $this->post_id_list( 'targeting_include_class_ids' ),
			exclude_categories: $this->post_id_list( 'targeting_exclude_category_ids' ),
			exclude_classes:    $this->post_id_list( 'targeting_exclude_class_ids' ),
			include_types:      $this->post_id_list( 'targeting_include_type_ids' ),
			include_levels:     $this->post_id_list( 'targeting_include_level_ids' ),
			exclude_types:      $this->post_id_list( 'targeting_exclude_type_ids' ),
			exclude_levels:     $this->post_id_list( 'targeting_exclude_level_ids' )
		);
		$restrictions = $targeting->is_unrestricted() ? null : $targeting->to_array();

		// Package restriction (1.164.0): rides alongside the class targeting in
		// the same JSON blob rather than in a column of its own — one code can
		// legitimately carry both (classes for a drop-in, packages for a pack).
		// It is a plain list of ggrove_package IDs; PromoCodeService reads it
		// independently of the {include,exclude} shape.
		$package_ids = $this->post_id_list( 'restrict_package_ids' );
		if ( ! empty( $package_ids ) ) {
			$restrictions = is_array( $restrictions ) ? $restrictions : [];
			$restrictions['package_ids'] = $package_ids;
		}

		$data = [
			'code'             => $code,
			'type'             => $type,
			'amount'           => $amount,
			'applies_to'       => $applies_to,
			'uses_limit'       => $uses_limit > 0 ? $uses_limit : 0,
			'per_client_limit' => $per_client_limit > 0 ? $per_client_limit : 0,
			'new_clients_only'    => $new_clients_only,
			'per_client_period'   => $per_client_period,
			'birthday_month_only' => $birthday_month_only,
			'min_quantity'        => $min_quantity,
			'seats_per_use'       => $seats_per_use,
			'pack_scope'          => $pack_scope,
			'applies_to_renewals' => $applies_to_renewals,
			'tiers'               => $is_tiered ? $tiers : null,
			'expires_at'       => $expires_utc,
			'active'           => $active,
			'restrictions'     => ! empty( $restrictions ) ? $restrictions : null,
		];

		if ( ! $seats_posted ) {
			unset( $data['seats_per_use'] );
		}
		if ( ! $pack_posted ) {
			unset( $data['pack_scope'] );
		}

		if ( $promo_id > 0 ) {
			PromoCode::update( $promo_id, $data );
		} else {
			PromoCode::create( $data );
		}

		$redirect = add_query_arg( 'page', 'gg-booking-promo-codes', admin_url( 'admin.php' ) );

		wp_send_json_success( [ 'redirect' => $redirect ] );
	}

	/**
	 * Sanitizes the posted tier ladder into a clean, ascending list of bands.
	 *
	 * Each POST row is {min_qty, type, amount}; drops malformed rows (min < 1 or
	 * amount <= 0), clamps types to percent/fixed, dedupes by min_qty (last wins),
	 * and sorts ascending by min_qty so resolution is deterministic. The server
	 * is authoritative — the client builder is convenience only.
	 *
	 * @return array<int, array{min_qty:int,type:string,amount:float}>
	 */
	private function sanitize_tiers_from_post(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in ajax_save_promo_code(); each tier field is unslashed + sanitized element-wise in the loop below.
		$raw = isset( $_POST['tiers'] ) ? wp_unslash( $_POST['tiers'] ) : [];
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$by_min = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$min  = isset( $row['min_qty'] ) ? absint( wp_unslash( $row['min_qty'] ) ) : 0;
			$type = ( isset( $row['type'] ) && 'fixed' === $row['type'] ) ? 'fixed' : 'percent';
			$amt  = isset( $row['amount'] ) ? (float) wp_unslash( $row['amount'] ) : 0.0;
			if ( $min >= 1 && $amt > 0 ) {
				$by_min[ $min ] = [ 'min_qty' => $min, 'type' => $type, 'amount' => round( $amt, 2 ) ];
			}
		}

		ksort( $by_min );
		return array_values( $by_min );
	}

	/**
	 * AJAX handler: delete a promo code.
	 */
	public function ajax_delete_promo_code(): void {
		$id = absint( $_POST['id'] ?? 0 );

		check_ajax_referer( 'gather_grove_delete_promo_' . $id, 'nonce' );

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ] );
		}

		PromoCode::delete( $id );

		wp_send_json_success();
	}
}
