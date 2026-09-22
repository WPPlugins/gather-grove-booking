<?php
/**
 * Admin page for managing promo codes.
 *
 * Contains PromoCodesListTable (WP_List_Table) and PromoCodesPage (controller).
 * Follows the same pattern as InvoicesPage.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\PromoCode;
use GatherGrove\Booking\Services\ClassTargeting;
use GatherGrove\Booking\Services\PromoCodeService;
use GatherGrove\Booking\Utilities\DateTimeHelper;

// ---------------------------------------------------------------------------
// List Table
// ---------------------------------------------------------------------------

final class PromoCodesListTable extends \WP_List_Table {

	private string $timezone;
	private string $date_format;

	public function __construct() {
		parent::__construct( [
			'singular' => 'promo_code',
			'plural'   => 'promo_codes',
			'ajax'     => false,
		] );

		$this->timezone    = DateTimeHelper::get_site_timezone();
		$this->date_format = (string) get_option( 'date_format', 'Y-m-d' );
	}

	public function get_columns(): array {
		return [
			'code'         => esc_html__( 'Code', 'gather-grove-booking' ),
			'discount'     => esc_html__( 'Discount', 'gather-grove-booking' ),
			'applies_to'   => esc_html__( 'Applies To', 'gather-grove-booking' ),
			'restrictions' => esc_html__( 'Restrictions', 'gather-grove-booking' ),
			'eligibility'  => esc_html__( 'Eligibility', 'gather-grove-booking' ),
			'uses'         => esc_html__( 'Uses', 'gather-grove-booking' ),
			'expires_at'   => esc_html__( 'Expires', 'gather-grove-booking' ),
			'active'       => esc_html__( 'Status', 'gather-grove-booking' ),
			'created_at'   => esc_html__( 'Created', 'gather-grove-booking' ),
			'actions'      => esc_html__( 'Actions', 'gather-grove-booking' ),
		];
	}

	public function get_sortable_columns(): array {
		return [];
	}

	public function prepare_items(): void {
		$this->_column_headers = [
			$this->get_columns(),
			[],
			$this->get_sortable_columns(),
		];

		$all_items     = PromoCode::get_all();
		$per_page      = 20;
		$current_page  = $this->get_pagenum();
		$total_items   = count( $all_items );

		$this->items = array_slice( $all_items, ( $current_page - 1 ) * $per_page, $per_page );

		$this->set_pagination_args( [
			'total_items' => $total_items,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total_items / $per_page ),
		] );
	}

	/**
	 * @param object $item
	 * @param string $column_name
	 * @return string
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'code':
				return '<code>' . esc_html( strtoupper( $item->code ) ) . '</code>';

			case 'discount':
				if ( 'tiered' === $item->type ) {
					$bands = PromoCodeService::parse_tiers( $item );
					if ( empty( $bands ) ) {
						return esc_html__( 'Tiered', 'gather-grove-booking' );
					}
					$parts = [];
					foreach ( $bands as $band ) {
						$disc    = 'percent' === $band['type']
							? rtrim( rtrim( number_format( $band['amount'], 2 ), '0' ), '.' ) . '%'
							: '$' . number_format( $band['amount'], 2 );
						/* translators: 1: minimum quantity, 2: discount (e.g. "10%" or "$5.00"). */
						$parts[] = sprintf( __( '%1$d+ → %2$s', 'gather-grove-booking' ), $band['min_qty'], $disc );
					}
					return esc_html( implode( ', ', $parts ) );
				}
				if ( 'percent' === $item->type ) {
					return esc_html( rtrim( rtrim( number_format( (float) $item->amount, 2 ), '0' ), '.' ) . '%' );
				}
				return esc_html( '$' . number_format( (float) $item->amount, 2 ) );

			case 'applies_to':
				$map = [
					'all'         => __( 'All', 'gather-grove-booking' ),
					'packages'    => __( 'Packages', 'gather-grove-booking' ),
					'dropin'      => __( 'Drop-in', 'gather-grove-booking' ),
					'memberships' => __( 'Memberships', 'gather-grove-booking' ),
				];
				$label = esc_html( $map[ $item->applies_to ] ?? $item->applies_to );
				if ( ! empty( $item->applies_to_renewals ) ) {
					$label .= '<br><span style="color:#6b7280;font-size:12px;">' . esc_html__( 'incl. every renewal', 'gather-grove-booking' ) . '</span>';
				}
				return $label;

			case 'restrictions':
				if ( empty( $item->restrictions ) ) {
					return '&mdash;';
				}
				$r = json_decode( $item->restrictions, true );
				if ( ! is_array( $r ) || empty( $r ) ) {
					return '&mdash;';
				}
				// Unified include/exclude model — human-readable summary.
				if ( ClassTargeting::is_unified_shape( $r ) ) {
					return esc_html( ClassTargeting::from_array( $r )->summary() );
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
					$parts[] = esc_html( $tax_label ) . ' / ' . sprintf(
						/* translators: %d: number of restricted taxonomy terms */
						_n( '%d term', '%d terms', count( $r['term_ids'] ), 'gather-grove-booking' ),
						count( $r['term_ids'] )
					);
				}
				return ! empty( $parts ) ? implode( ' + ', $parts ) : '&mdash;';

			case 'eligibility':
				$bits = [];
				if ( ! empty( $item->new_clients_only ) ) {
					$bits[] = '<span style="color:#7c2d12;font-weight:600;">' . esc_html__( 'New clients only', 'gather-grove-booking' ) . '</span>';
				} else {
					$bits[] = '<span class="gg-booking-muted">' . esc_html__( 'All clients', 'gather-grove-booking' ) . '</span>';
				}
				if ( isset( $item->per_client_limit ) && null !== $item->per_client_limit && (int) $item->per_client_limit > 0 ) {
					$bits[] = '<span style="color:#6b7280;font-size:12px;">' . sprintf(
						/* translators: %d: maximum redemptions per client */
						esc_html( _n( '%d use per client', '%d uses per client', (int) $item->per_client_limit, 'gather-grove-booking' ) ),
						(int) $item->per_client_limit
					) . '</span>';
				}
				return implode( '<br>', $bits );

			case 'uses':
				$limit = null !== $item->uses_limit ? (int) $item->uses_limit : '&infin;';
				return esc_html( (string) $item->uses_count ) . ' / ' . $limit;

			case 'expires_at':
				if ( empty( $item->expires_at ) ) {
					return '&mdash;';
				}
				$local = DateTimeHelper::to_local(
					DateTimeHelper::from_db( $item->expires_at ),
					$this->timezone
				);
				return esc_html( $local->format( $this->date_format ) );

			case 'created_at':
				if ( empty( $item->created_at ) ) {
					return '&mdash;';
				}
				$local = DateTimeHelper::to_local(
					DateTimeHelper::from_db( $item->created_at ),
					$this->timezone
				);
				return esc_html( $local->format( $this->date_format ) );

			case 'active':
				// Computed status: Inactive > Expired > Exhausted > Active.
				if ( 0 === (int) $item->active ) {
					return '<span class="gg-booking-muted">' . esc_html__( 'Inactive', 'gather-grove-booking' ) . '</span>';
				}
				if ( ! empty( $item->expires_at ) && $item->expires_at < current_time( 'mysql', true ) ) {
					return '<span style="color:#b91c1c;font-weight:600;">' . esc_html__( 'Expired', 'gather-grove-booking' ) . '</span>';
				}
				if ( null !== $item->uses_limit && (int) $item->uses_count >= (int) $item->uses_limit ) {
					return '<span style="color:#b45309;font-weight:600;">' . esc_html__( 'Exhausted', 'gather-grove-booking' ) . '</span>';
				}
				return '<span style="color:#166534;font-weight:600;">' . esc_html__( 'Active', 'gather-grove-booking' ) . '</span>';

			case 'actions':
				$edit_url = add_query_arg( [
					'page'     => 'gg-booking-promo-codes',
					'action'   => 'edit',
					'promo_id' => (int) $item->id,
				], admin_url( 'admin.php' ) );

				$delete_nonce = wp_create_nonce( 'gather_grove_delete_promo_' . (int) $item->id );

				return sprintf(
					'<a href="%s">%s</a> | <a href="#" class="gg-booking-delete-promo gg-booking-action-link--danger" data-id="%d" data-nonce="%s">%s</a>',
					esc_url( $edit_url ),
					esc_html__( 'Edit', 'gather-grove-booking' ),
					(int) $item->id,
					esc_attr( $delete_nonce ),
					esc_html__( 'Delete', 'gather-grove-booking' )
				);

			default:
				return '';
		}
	}
}

// ---------------------------------------------------------------------------
// Page Controller
// ---------------------------------------------------------------------------

final class PromoCodesPage {

	/**
	 * Registers AJAX hooks for promo code CRUD.
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_save_promo_code', [ $this, 'ajax_save_promo_code' ] );
		add_action( 'wp_ajax_gather_grove_delete_promo_code', [ $this, 'ajax_delete_promo_code' ] );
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
	 * Renders the promo codes list table.
	 */
	private function render_list(): void {
		$create_url = add_query_arg( [
			'page'   => 'gg-booking-promo-codes',
			'action' => 'create',
		], admin_url( 'admin.php' ) );

		// Welcome empty state — no promo codes exist at all. Shown before the
		// list table so new studios see a clear CTA instead of empty chrome.
		global $wpdb;
		$promo_t     = DbTables::promo_codes();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery
		$total_promo = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $promo_t ));

		if ( 0 === $total_promo ) {
			?>
			<div class="wrap">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Promo Codes', 'gather-grove-booking' ); ?></h1>
				<a href="<?php echo esc_url( $create_url ); ?>" class="page-title-action"><?php esc_html_e( 'Add Promo Code', 'gather-grove-booking' ); ?></a>
				<hr class="wp-header-end">

				<div class="gg-empty-state">
					<span class="gg-empty-state__icon" aria-hidden="true">🏷️</span>
					<h3 class="gg-empty-state__title"><?php esc_html_e( 'No promo codes yet.', 'gather-grove-booking' ); ?></h3>
					<p class="gg-empty-state__description"><?php esc_html_e( 'Create discount codes for drop-in bookings, package purchases, or membership signups.', 'gather-grove-booking' ); ?></p>
					<a href="<?php echo esc_url( $create_url ); ?>" class="button button-primary">
						<?php esc_html_e( 'Create Your First Promo Code', 'gather-grove-booking' ); ?>
					</a>
				</div>
			</div>
			<?php
			return;
		}

		$table = new PromoCodesListTable();
		$table->prepare_items();

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Promo Codes', 'gather-grove-booking' ) . '</h1>';
		echo ' <a href="' . esc_url( $create_url ) . '" class="page-title-action">' . esc_html__( 'Add Promo Code', 'gather-grove-booking' ) . '</a>';
		echo '<hr class="wp-header-end">';

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="gg-booking-promo-codes">';
		$table->display();
		echo '</form>';

		echo '</div>';

		// Delete confirmation JS. $confirm_msg is wp_json_encode()'d above, so it
		// is a safe JS string literal; concatenated (not echoed) into the inline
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
		$applies_to       = $is_edit ? $promo->applies_to : 'all';
		$uses_limit       = $is_edit && null !== $promo->uses_limit ? (int) $promo->uses_limit : '';
		$per_client_limit = $is_edit && isset( $promo->per_client_limit ) && null !== $promo->per_client_limit
			? (int) $promo->per_client_limit
			: '';
		$new_clients_only    = $is_edit && ! empty( $promo->new_clients_only ) ? 1 : 0;
		$applies_to_renewals = $is_edit && ! empty( $promo->applies_to_renewals ) ? 1 : 0;
		$min_quantity     = $is_edit && isset( $promo->min_quantity ) && (int) $promo->min_quantity > 1
			? (int) $promo->min_quantity
			: '';
		$expires_at       = $is_edit && ! empty( $promo->expires_at )
			? gmdate( 'Y-m-d', strtotime( $promo->expires_at ) )
			: '';
		$active     = $is_edit ? (int) $promo->active : 1;
		$promo_id   = $is_edit ? (int) $promo->id : 0;

		$nonce = wp_create_nonce( 'gather_grove_promo_code_save' );

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<hr class="wp-header-end">';
		echo '<a href="' . esc_url( $list_url ) . '">&larr; ' . esc_html__( 'Back to Promo Codes', 'gather-grove-booking' ) . '</a>';

		echo '<form id="gg-booking-promo-form" method="post" style="max-width:600px;margin-top:20px;">';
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
		echo '<option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html__( 'Fixed ($)', 'gather-grove-booking' ) . '</option>';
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

		// Applies to.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-applies">' . esc_html__( 'Applies To', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><select id="gg-booking-promo-applies" name="applies_to">';
		echo '<option value="all"' . selected( $applies_to, 'all', false ) . '>' . esc_html__( 'All', 'gather-grove-booking' ) . '</option>';
		echo '<option value="packages"' . selected( $applies_to, 'packages', false ) . '>' . esc_html__( 'Packages', 'gather-grove-booking' ) . '</option>';
		echo '<option value="dropin"' . selected( $applies_to, 'dropin', false ) . '>' . esc_html__( 'Drop-in', 'gather-grove-booking' ) . '</option>';
		echo '<option value="memberships"' . selected( $applies_to, 'memberships', false ) . '>' . esc_html__( 'Memberships', 'gather-grove-booking' ) . '</option>';
		echo '</select></td>';
		echo '</tr>';

		// Membership renewals — only meaningful when the code can hit a
		// membership checkout, so the row hides for Packages/Drop-in scopes.
		$renewals_row_hidden = ! in_array( $applies_to, [ 'all', 'memberships' ], true );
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
		echo '<th scope="row">' . esc_html__( 'Applies to', 'gather-grove-booking' ) . '</th>';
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
			'help'             => __( 'Leave both empty to apply to all classes.', 'gather-grove-booking' ),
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

		// Uses limit.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-limit">' . esc_html__( 'Total Usage Limit', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="number" id="gg-booking-promo-limit" name="uses_limit" value="' . esc_attr( (string) $uses_limit ) . '" min="0" step="1" class="small-text">';
		echo '<p class="description">' . esc_html__( 'Total redemptions allowed across all clients. Leave blank for unlimited.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Per-client limit.
		echo '<tr>';
		echo '<th scope="row"><label for="gg-booking-promo-per-client">' . esc_html__( 'Per-Client Limit', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="number" id="gg-booking-promo-per-client" name="per_client_limit" value="' . esc_attr( (string) $per_client_limit ) . '" min="0" step="1" class="small-text">';
		echo '<p class="description">' . esc_html__( 'Maximum times a single client (by email) can use this code. Leave blank for unlimited.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// Minimum quantity (group discount — "X off when booking N+"). Hidden for
		// tiered codes, whose floor is the lowest tier's quantity.
		echo '<tr id="gg-promo-minqty-row"' . ( $is_tiered ? ' style="display:none;"' : '' ) . '>';
		echo '<th scope="row"><label for="gg-booking-promo-min-quantity">' . esc_html__( 'Minimum Quantity', 'gather-grove-booking' ) . '</label></th>';
		echo '<td><input type="number" id="gg-booking-promo-min-quantity" name="min_quantity" value="' . esc_attr( (string) $min_quantity ) . '" min="1" step="1" class="small-text">';
		echo '<p class="description">' . esc_html__( 'Require this many spots in a single order before the code applies — e.g. set 2 for a "discount when booking 2 or more" group offer. Counts seats in a group booking or members in a family order. Leave blank or 1 for no minimum.', 'gather-grove-booking' ) . '</p></td>';
		echo '</tr>';

		// New clients only.
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Eligibility', 'gather-grove-booking' ) . '</th>';
		echo '<td><label><input type="checkbox" name="new_clients_only" value="1"' . checked( $new_clients_only, 1, false ) . '> ';
		echo esc_html__( 'New clients only (no previous bookings)', 'gather-grove-booking' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'When checked, clients who have previously booked a class cannot use this code. Guest status does not matter — what matters is whether they have any booking history.', 'gather-grove-booking' ) . '</p></td>';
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
		echo '<div id="gg-booking-promo-feedback" style="display:none;margin-top:12px;"></div>';
		echo '</form>';
		echo '</div>';

		// Form submission JS.
		$saving_msg     = __( 'Saving...', 'gather-grove-booking' );
		$error_msg      = __( 'Error saving promo code.', 'gather-grove-booking' );
		$save_label_msg = __( 'Save Promo Code', 'gather-grove-booking' );
		// Translation-ready labels for the JS-built (dynamically added) tier rows.
		$tier_labels = [
			'minQty'   => __( 'Min qty', 'gather-grove-booking' ),
			'percent'  => __( 'Percent (%)', 'gather-grove-booking' ),
			'fixed'    => __( 'Fixed ($)', 'gather-grove-booking' ),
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

			// Membership-renewals row: only shown when the code's scope can
			// reach a membership checkout (server ignores the flag otherwise).
			var appliesSel  = document.getElementById('gg-booking-promo-applies');
			var renewalsRow = document.getElementById('gg-promo-renewals-row');
			if ( appliesSel && renewalsRow ) {
				appliesSel.addEventListener('change', function(){
					var canRenew = ( appliesSel.value === 'memberships' || appliesSel.value === 'all' );
					renewalsRow.style.display = canRenew ? '' : 'none';
				});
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
		$html .= '<option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html__( 'Fixed ($)', 'gather-grove-booking' ) . '</option>';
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
		$applies_to       = sanitize_key( $_POST['applies_to'] ?? 'all' );
		$uses_limit       = absint( $_POST['uses_limit'] ?? 0 );
		$per_client_limit = absint( $_POST['per_client_limit'] ?? 0 );
		$new_clients_only = isset( $_POST['new_clients_only'] ) ? 1 : 0;
		$min_quantity     = max( 1, absint( $_POST['min_quantity'] ?? 1 ) );
		// Renewal flag only makes sense where a membership checkout can occur.
		$applies_to_renewals = isset( $_POST['applies_to_renewals'] )
			&& in_array( $applies_to, [ 'all', 'memberships' ], true ) ? 1 : 0;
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
		if ( ! in_array( $applies_to, [ 'all', 'packages', 'dropin', 'memberships' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid applies-to value.', 'gather-grove-booking' ) ] );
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

		$data = [
			'code'             => $code,
			'type'             => $type,
			'amount'           => $amount,
			'applies_to'       => $applies_to,
			'uses_limit'       => $uses_limit > 0 ? $uses_limit : 0,
			'per_client_limit' => $per_client_limit > 0 ? $per_client_limit : 0,
			'new_clients_only'    => $new_clients_only,
			'min_quantity'        => $min_quantity,
			'applies_to_renewals' => $applies_to_renewals,
			'tiers'               => $is_tiered ? $tiers : null,
			'expires_at'       => $expires_utc,
			'active'           => $active,
			'restrictions'     => ! empty( $restrictions ) ? $restrictions : null,
		];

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
