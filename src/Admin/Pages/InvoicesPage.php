<?php
/**
 * Gather Grove Invoices admin page.
 *
 * List table for all invoices with status tabs, client filter, and
 * create/detail views for managing individual invoices.
 *
 * Slug: gg-booking-invoices
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

// =============================================================================
// List Table
// =============================================================================

final class Invoices_List_Table extends \WP_List_Table {

	private string $timezone;
	private string $date_format;
	private string $currency;

	private const STATUS_TABS = [
		'any'                               => 'All',
		InvoicePostType::STATUS_DRAFT       => 'Draft',
		InvoicePostType::STATUS_SENT        => 'Sent',
		InvoicePostType::STATUS_PAID        => 'Paid',
		InvoicePostType::STATUS_EXPIRED     => 'Expired',
		InvoicePostType::STATUS_VOID        => 'Void',
		InvoicePostType::STATUS_SEND_FAILED => 'Send Failed',
	];

	public function __construct() {
		parent::__construct( [
			'singular' => 'invoice',
			'plural'   => 'invoices',
			'ajax'     => false,
		] );

		$this->timezone    = DateTimeHelper::get_site_timezone();
		$this->date_format = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$this->currency    = SettingsManager::get( 'general.currency', 'USD' );
	}

	public function get_columns(): array {
		return [
			'cb'         => '<input type="checkbox">',
			'number'     => esc_html__( 'Invoice #', 'gather-grove-booking' ),
			'client'     => esc_html__( 'Client', 'gather-grove-booking' ),
			'amount'     => esc_html__( 'Amount', 'gather-grove-booking' ),
			'status'     => esc_html__( 'Status', 'gather-grove-booking' ),
			'linked'     => esc_html__( 'Linked To', 'gather-grove-booking' ),
			'created_at' => esc_html__( 'Created', 'gather-grove-booking' ),
			'actions'    => esc_html__( 'Actions', 'gather-grove-booking' ),
		];
	}

	public function get_sortable_columns(): array {
		return [
			'created_at' => [ 'date', true ],
		];
	}

	public function get_bulk_actions(): array {
		return [
			'void' => esc_html__( 'Mark Void', 'gather-grove-booking' ),
		];
	}

	/** @param object $item */
	protected function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="invoice[]" value="%d">',
			absint( $item->id )
		);
	}

	/** @param object $item */
	protected function column_number( $item ): string {
		$url = add_query_arg( [
			'page'       => 'gg-booking-invoices',
			'action'     => 'edit',
			'invoice_id' => $item->id,
		], admin_url( 'admin.php' ) );

		return sprintf(
			'<a href="%s"><strong>%s</strong></a>',
			esc_url( $url ),
			esc_html( $item->gg_invoice_number )
		);
	}

	/** @param object $item */
	protected function column_client( $item ): string {
		$user = get_userdata( $item->gg_invoice_client_id );
		if ( ! $user ) {
			return '<em>' . esc_html__( 'Unknown', 'gather-grove-booking' ) . '</em>';
		}
		return esc_html( $user->display_name );
	}

	/** @param object $item */
	protected function column_amount( $item ): string {
		return '<strong>' . esc_html( CurrencyHelper::format( $item->gg_invoice_amount, $this->currency ) ) . '</strong>';
	}

	/** @param object $item */
	protected function column_status( $item ): string {
		$label = Invoice::status_label( $item->post_status );
		$class = 'gg-badge gg-badge--invoice-' . str_replace( 'gg_', '', $item->post_status );
		return '<span class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/** @param object $item */
	protected function column_linked( $item ): string {
		$type = (string) $item->gg_invoice_linked_type;
		$id   = (int) $item->gg_invoice_linked_id;

		if ( '' === $type || $id <= 0 ) {
			return '&mdash;';
		}

		if ( 'booking' === $type ) {
			return esc_html( sprintf(
				/* translators: %d: booking ID number */
				__( 'Booking #%d', 'gather-grove-booking' ),
				$id
			) );
		}

		$post = get_post( $id );
		if ( ! $post ) {
			return esc_html( ucfirst( $type ) . ' #' . $id . ' (deleted)' );
		}

		return esc_html( ucfirst( $type ) . ': ' . html_entity_decode( get_the_title( $post ) ) );
	}

	/** @param object $item */
	protected function column_created_at( $item ): string {
		try {
			$formatted = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $item->post_date ),
				$this->timezone
			)->format( $this->date_format );
		} catch ( \Throwable $e ) {
			$formatted = $item->post_date;
		}
		return esc_html( $formatted );
	}

	/** @param object $item */
	protected function column_actions( $item ): string {
		$actions = [];

		$edit_url = add_query_arg( [
			'page'       => 'gg-booking-invoices',
			'action'     => 'edit',
			'invoice_id' => $item->id,
		], admin_url( 'admin.php' ) );

		$actions[] = '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'View', 'gather-grove-booking' ) . '</a>';

		if ( Invoice::can_send( $item->post_status ) ) {
			$actions[] = '<button type="button" class="button button-small gg-booking-send-invoice" data-invoice-id="' . absint( $item->id ) . '">'
				. esc_html__( 'Send', 'gather-grove-booking' ) . '</button>';
		}

		if ( InvoicePostType::STATUS_SENT === $item->post_status || InvoicePostType::STATUS_PAID === $item->post_status ) {
			$url = (string) $item->gg_invoice_stripe_link_url;
			if ( '' !== $url ) {
				$actions[] = '<button type="button" class="button button-small gg-booking-copy-url" data-url="' . esc_attr( $url ) . '">'
					. esc_html__( 'Copy URL', 'gather-grove-booking' ) . '</button>';
			}
		}

		return implode( ' ', $actions );
	}

	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$status    = sanitize_text_field( wp_unslash( $_GET['invoice_status'] ?? 'any' ) );
		$client_id = absint( $_GET['client_id'] ?? 0 );
		$search    = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$per_page  = 20;
		$paged     = $this->get_pagenum();
		$orderby   = sanitize_key( $_GET['orderby'] ?? 'date' );
		$order     = strtoupper( sanitize_key( $_GET['order'] ?? 'DESC' ) );
		// phpcs:enable

		if ( ! in_array( $order, [ 'ASC', 'DESC' ], true ) ) {
			$order = 'DESC';
		}

		$valid_statuses = array_keys( self::STATUS_TABS );
		if ( ! in_array( $status, $valid_statuses, true ) ) {
			$status = 'any';
		}

		$result = Invoice::query( [
			'status'    => $status,
			'client_id' => $client_id,
			'per_page'  => $per_page,
			'paged'     => $paged,
			'orderby'   => $orderby,
			'order'     => $order,
			'search'    => $search,
		] );

		$this->_column_headers = [
			$this->get_columns(),
			[],
			$this->get_sortable_columns(),
		];
		$this->items = $result['items'];

		$this->set_pagination_args( [
			'total_items' => $result['total'],
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $result['total'] / $per_page ),
		] );
	}

	/**
	 * Renders the status filter tabs above the list table.
	 */
	public function render_status_tabs(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = sanitize_text_field( wp_unslash( $_GET['invoice_status'] ?? 'any' ) );

		echo '<ul class="subsubsub">';
		$tabs = [];
		foreach ( self::STATUS_TABS as $slug => $label ) {
			$url   = add_query_arg( [ 'page' => 'gg-booking-invoices', 'invoice_status' => $slug ], admin_url( 'admin.php' ) );
			$class = ( $current === $slug ) ? ' class="current"' : '';
			$tabs[] = '<li><a href="' . esc_url( $url ) . '"' . $class . '>'
				. esc_html( $label ) . '</a></li>';
		}
		echo wp_kses_post( implode( ' | ', $tabs ) );
		echo '</ul>';
	}
}

// =============================================================================
// Page Controller
// =============================================================================

final class InvoicesPage {

	/**
	 * Registers AJAX hooks. Called by Admin::init().
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_send_invoice_email', [ $this, 'ajax_send_invoice_email' ] );
		add_action( 'wp_ajax_gather_grove_generate_invoice_payment_link', [ $this, 'ajax_generate_payment_link' ] );
		add_action( 'wp_ajax_gather_grove_update_invoice_status', [ $this, 'ajax_update_invoice_status' ] );
		add_action( 'wp_ajax_gather_grove_search_clients_for_invoice', [ $this, 'ajax_search_clients' ] );
		add_action( 'wp_ajax_gather_grove_create_invoice', [ $this, 'ajax_create_invoice' ] );
	}

	// ---------------------------------------------------------------------------
	// Render dispatcher
	// ---------------------------------------------------------------------------

	public function render(): void {
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_text_field( wp_unslash( $_GET['action'] ?? '' ) );

		if ( 'create' === $action ) {
			$this->render_create_form();
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$invoice_id = absint( $_GET['invoice_id'] ?? 0 );
		if ( 'edit' === $action && $invoice_id > 0 ) {
			$this->render_detail( $invoice_id );
			return;
		}

		$this->process_bulk_actions();
		$this->render_list();
	}

	// ---------------------------------------------------------------------------
	// List view
	// ---------------------------------------------------------------------------

	private function render_list(): void {
		$create_url = add_query_arg( [
			'page'   => 'gg-booking-invoices',
			'action' => 'create',
		], admin_url( 'admin.php' ) );

		// Welcome empty state — no invoice posts exist in any status.
		// Shown before the status tabs + search so new studios get a clear
		// CTA instead of a table full of zero-count tabs.
		// NOTE: must go through Invoice::query()'s explicit status list (the
		// same source the table reads). get_posts with post_status 'any' can
		// never see an invoice — every gg_* invoice status registers
		// exclude_from_search, which 'any' honours — so the old check kept
		// rendering the welcome screen forever once real invoices existed.
		$any_invoice = Invoice::query( [ 'per_page' => 1, 'paged' => 1 ] );

		if ( 0 === (int) ( $any_invoice['total'] ?? 0 ) ) {
			?>
			<div class="wrap">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Invoices', 'gather-grove-booking' ); ?></h1>
				<a href="<?php echo esc_url( $create_url ); ?>" class="page-title-action">
					<?php esc_html_e( 'Create Invoice', 'gather-grove-booking' ); ?>
				</a>
				<hr class="wp-header-end">

				<?php $this->maybe_show_transient_notice(); ?>

				<div class="gg-empty-state">
					<span class="gg-empty-state__icon" aria-hidden="true">📄</span>
					<h3 class="gg-empty-state__title"><?php esc_html_e( 'No invoices yet.', 'gather-grove-booking' ); ?></h3>
					<p class="gg-empty-state__description"><?php esc_html_e( 'Create and send invoices to clients directly from their client detail page, or use the Create Invoice button above.', 'gather-grove-booking' ); ?></p>
					<a href="<?php echo esc_url( $create_url ); ?>" class="button button-primary">
						<?php esc_html_e( 'Create Your First Invoice', 'gather-grove-booking' ); ?>
					</a>
				</div>
			</div>
			<?php
			return;
		}

		$list_table = new Invoices_List_Table();
		$list_table->prepare_items();

		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Invoices', 'gather-grove-booking' ); ?></h1>
			<a href="<?php echo esc_url( $create_url ); ?>" class="page-title-action">
				<?php esc_html_e( 'Create Invoice', 'gather-grove-booking' ); ?>
			</a>
			<hr class="wp-header-end">

			<?php $this->maybe_show_transient_notice(); ?>

			<?php $list_table->render_status_tabs(); ?>

			<form method="get">
				<input type="hidden" name="page" value="gg-booking-invoices">
				<?php
				$list_table->search_box( esc_html__( 'Search Invoices', 'gather-grove-booking' ), 'gg-booking-invoice-search' );
				$list_table->display();
				?>
			</form>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------------
	// Create form
	// ---------------------------------------------------------------------------

	private function render_create_form(): void {
		$nonce = wp_create_nonce( 'gather_grove_invoice_action' );
		$back  = add_query_arg( 'page', 'gg-booking-invoices', admin_url( 'admin.php' ) );

		// Pre-populate client if passed via URL.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$prefill_client_id = absint( $_GET['client_id'] ?? 0 );
		$prefill_user      = $prefill_client_id > 0 ? get_userdata( $prefill_client_id ) : null;

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Create Invoice', 'gather-grove-booking' ); ?></h1>
			<hr class="wp-header-end">
			<a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'Back to Invoices', 'gather-grove-booking' ); ?></a>

			<div id="gg-booking-invoice-create-form" class="gg-booking-admin-card" style="max-width:700px; margin-top:20px;">
				<table class="form-table">
					<tr>
						<th scope="row"><label for="gg-booking-invoice-client"><?php esc_html_e( 'Client', 'gather-grove-booking' ); ?> <span class="required">*</span></label></th>
						<td>
							<div class="gg-booking-client-search-wrapper">
								<input type="text" id="gg-booking-invoice-client-search" class="regular-text"
									placeholder="<?php esc_attr_e( 'Search by name or email...', 'gather-grove-booking' ); ?>"
									value="<?php echo $prefill_user ? esc_attr( $prefill_user->display_name . ' (' . $prefill_user->user_email . ')' ) : ''; ?>"
									autocomplete="off">
								<input type="hidden" id="gg-booking-invoice-client-id"
									value="<?php echo esc_attr( (string) $prefill_client_id ); ?>">
								<div id="gg-booking-invoice-client-results" class="gg-booking-search-results" style="display:none;"></div>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gg-booking-invoice-amount"><?php esc_html_e( 'Amount', 'gather-grove-booking' ); ?> <span class="required">*</span></label></th>
						<td>
							<input type="number" id="gg-booking-invoice-amount" class="regular-text" min="0.50" step="0.01" placeholder="0.00">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gg-booking-invoice-description"><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></label></th>
						<td>
							<textarea id="gg-booking-invoice-description" rows="4" class="large-text"></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gg-booking-invoice-linked-type"><?php esc_html_e( 'Link to (optional)', 'gather-grove-booking' ); ?></label></th>
						<td>
							<select id="gg-booking-invoice-linked-type" class="regular-text">
								<option value=""><?php esc_html_e( '— None —', 'gather-grove-booking' ); ?></option>
								<option value="package"><?php esc_html_e( 'Package', 'gather-grove-booking' ); ?></option>
								<option value="membership"><?php esc_html_e( 'Membership', 'gather-grove-booking' ); ?></option>
								<option value="booking"><?php esc_html_e( 'Booking', 'gather-grove-booking' ); ?></option>
							</select>
						</td>
					</tr>
					<tr id="gg-booking-invoice-linked-id-row" style="display:none;">
						<th scope="row"><label for="gg-booking-invoice-linked-id"><?php esc_html_e( 'Linked Object ID', 'gather-grove-booking' ); ?></label></th>
						<td>
							<input type="number" id="gg-booking-invoice-linked-id" class="regular-text" min="1" step="1">
							<p class="description"><?php esc_html_e( 'Enter the post ID of the package/membership or the row ID of the booking.', 'gather-grove-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gg-booking-invoice-expiry"><?php esc_html_e( 'Expires in (days)', 'gather-grove-booking' ); ?></label></th>
						<td>
							<input type="number" id="gg-booking-invoice-expiry" class="small-text" min="1"
								value="<?php echo absint( SettingsManager::get( 'general.invoice_expiry_days', 30 ) ); ?>">
						</td>
					</tr>
				</table>

				<div class="gg-booking-admin-card__footer" style="padding:16px 0; border-top:1px solid #e0e0e0; margin-top:16px;">
					<button type="button" id="gg-booking-invoice-save-draft" class="button button-primary"
						data-nonce="<?php echo esc_attr( $nonce ); ?>">
						<?php esc_html_e( 'Save Draft', 'gather-grove-booking' ); ?>
					</button>
					<button type="button" id="gg-booking-invoice-save-and-send" class="button"
						data-nonce="<?php echo esc_attr( $nonce ); ?>">
						<?php esc_html_e( 'Save & Send', 'gather-grove-booking' ); ?>
					</button>
					<span id="gg-booking-invoice-create-feedback" style="margin-left:12px;"></span>
				</div>
			</div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------------
	// Detail / edit view
	// ---------------------------------------------------------------------------

	private function render_detail( int $invoice_id ): void {
		$invoice = Invoice::find( $invoice_id );
		if ( ! $invoice ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>'
				. esc_html__( 'Invoice not found.', 'gather-grove-booking' ) . '</p></div></div>';
			return;
		}

		$user      = get_userdata( $invoice->gg_invoice_client_id );
		$nonce     = wp_create_nonce( 'gather_grove_invoice_action' );
		$back      = add_query_arg( 'page', 'gg-booking-invoices', admin_url( 'admin.php' ) );
		$timezone  = DateTimeHelper::get_site_timezone();
		$date_fmt  = SettingsManager::get( 'general.date_format', 'F j, Y' );
		$time_fmt  = SettingsManager::get( 'general.time_format', 'g:i a' );
		$currency  = SettingsManager::get( 'general.currency', 'USD' );

		$payment_url = (string) $invoice->gg_invoice_stripe_link_url;

		?>
		<div class="wrap">
			<h1>
				<?php
				printf(
					/* translators: %s: invoice number */
					esc_html__( 'Invoice %s', 'gather-grove-booking' ),
					esc_html( $invoice->gg_invoice_number )
				);
				?>
			</h1>
			<hr class="wp-header-end">
			<a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'Back to Invoices', 'gather-grove-booking' ); ?></a>

			<div class="gg-booking-admin-card" style="max-width:700px; margin-top:20px;">
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
						<td>
							<span class="gg-badge gg-badge--invoice-<?php echo esc_attr( str_replace( 'gg_', '', $invoice->post_status ) ); ?>">
								<?php echo esc_html( Invoice::status_label( $invoice->post_status ) ); ?>
							</span>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Client', 'gather-grove-booking' ); ?></th>
						<td>
							<?php if ( $user ) : ?>
								<?php echo esc_html( $user->display_name ); ?> (<?php echo esc_html( $user->user_email ); ?>)
							<?php else : ?>
								<em><?php esc_html_e( 'Unknown', 'gather-grove-booking' ); ?></em>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Amount', 'gather-grove-booking' ); ?></th>
						<td><strong><?php echo esc_html( CurrencyHelper::format( $invoice->gg_invoice_amount, $currency ) ); ?></strong></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></th>
						<td><?php echo wp_kses_post( wpautop( $invoice->post_content ) ); ?></td>
					</tr>
					<?php if ( '' !== (string) $invoice->gg_invoice_linked_type ) : ?>
					<tr>
						<th><?php esc_html_e( 'Linked To', 'gather-grove-booking' ); ?></th>
						<td>
							<?php
							$linked_type = (string) $invoice->gg_invoice_linked_type;
							$linked_id   = (int) $invoice->gg_invoice_linked_id;
							if ( 'booking' === $linked_type ) {
								echo esc_html( sprintf(
									/* translators: %d: booking ID number */
									__( 'Booking #%d', 'gather-grove-booking' ),
									$linked_id
								) );
							} else {
								$linked_post = get_post( $linked_id );
								echo esc_html(
									$linked_post
										? ucfirst( $linked_type ) . ': ' . html_entity_decode( get_the_title( $linked_post ) )
										: ucfirst( $linked_type ) . ' #' . $linked_id
								);
							}
							?>
						</td>
					</tr>
					<?php endif; ?>
				</table>

				<h3 style="margin-top:24px;"><?php esc_html_e( 'Timeline', 'gather-grove-booking' ); ?></h3>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Created', 'gather-grove-booking' ); ?></th>
						<td>
							<?php
							try {
								$created_formatted = DateTimeHelper::to_local(
									DateTimeHelper::from_db( $invoice->post_date ),
									$timezone
								)->format( $date_fmt . ' ' . $time_fmt );
							} catch ( \Throwable $e ) {
								$created_formatted = $invoice->post_date;
							}
							echo esc_html( $created_formatted );
							?>
						</td>
					</tr>
					<?php if ( '' !== (string) $invoice->gg_invoice_sent_at ) : ?>
					<tr>
						<th><?php esc_html_e( 'Sent', 'gather-grove-booking' ); ?></th>
						<td>
							<?php
							try {
								$sent_formatted = DateTimeHelper::to_local(
									DateTimeHelper::from_db( $invoice->gg_invoice_sent_at ),
									$timezone
								)->format( $date_fmt . ' ' . $time_fmt );
							} catch ( \Throwable $e ) {
								$sent_formatted = $invoice->gg_invoice_sent_at;
							}
							echo esc_html( $sent_formatted );
							?>
						</td>
					</tr>
					<?php endif; ?>
					<?php if ( '' !== (string) $invoice->gg_invoice_paid_at ) : ?>
					<tr>
						<th><?php esc_html_e( 'Paid', 'gather-grove-booking' ); ?></th>
						<td>
							<?php
							try {
								$paid_formatted = DateTimeHelper::to_local(
									DateTimeHelper::from_db( $invoice->gg_invoice_paid_at ),
									$timezone
								)->format( $date_fmt . ' ' . $time_fmt );
							} catch ( \Throwable $e ) {
								$paid_formatted = $invoice->gg_invoice_paid_at;
							}
							echo esc_html( $paid_formatted );
							?>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th><?php esc_html_e( 'Expires', 'gather-grove-booking' ); ?></th>
						<td>
							<?php
							try {
								$expires_formatted = DateTimeHelper::to_local(
									DateTimeHelper::from_db( $invoice->gg_invoice_expires_at ),
									$timezone
								)->format( $date_fmt . ' ' . $time_fmt );
							} catch ( \Throwable $e ) {
								$expires_formatted = $invoice->gg_invoice_expires_at;
							}
							echo esc_html( $expires_formatted );
							?>
						</td>
					</tr>
				</table>

				<?php if ( '' !== $payment_url ) : ?>
				<h3 style="margin-top:24px;"><?php esc_html_e( 'Payment Link', 'gather-grove-booking' ); ?></h3>
				<div style="display:flex; align-items:center; gap:8px; margin-bottom:16px;">
					<input type="text" value="<?php echo esc_attr( $payment_url ); ?>" class="regular-text gg-booking-flex-1" readonly>
					<button type="button" class="button gg-booking-copy-url" data-url="<?php echo esc_attr( $payment_url ); ?>">
						<?php esc_html_e( 'Copy', 'gather-grove-booking' ); ?>
					</button>
				</div>
				<?php endif; ?>

				<div class="gg-booking-admin-card__footer" style="padding:16px 0; border-top:1px solid #e0e0e0; margin-top:16px; display:flex; gap:8px;">
					<?php if ( Invoice::can_send( $invoice->post_status ) ) : ?>
						<?php if ( '' === $payment_url ) : ?>
							<button type="button" id="gg-booking-invoice-gen-link" class="button"
								data-invoice-id="<?php echo absint( $invoice->id ); ?>"
								data-nonce="<?php echo esc_attr( $nonce ); ?>">
								<?php esc_html_e( 'Generate Payment Link', 'gather-grove-booking' ); ?>
							</button>
						<?php endif; ?>
						<button type="button" class="button button-primary gg-booking-send-invoice"
							data-invoice-id="<?php echo absint( $invoice->id ); ?>"
							data-nonce="<?php echo esc_attr( $nonce ); ?>">
							<?php esc_html_e( 'Send Email', 'gather-grove-booking' ); ?>
						</button>
					<?php endif; ?>

					<?php if ( Invoice::can_void( $invoice->post_status ) ) : ?>
						<button type="button" id="gg-booking-invoice-void" class="button"
							data-invoice-id="<?php echo absint( $invoice->id ); ?>"
							data-nonce="<?php echo esc_attr( $nonce ); ?>">
							<?php esc_html_e( 'Void Invoice', 'gather-grove-booking' ); ?>
						</button>
					<?php endif; ?>

					<span id="gg-booking-invoice-detail-feedback" style="margin-left:12px; line-height:30px;"></span>
				</div>
			</div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------------
	// Bulk actions
	// ---------------------------------------------------------------------------

	/**
	 * Voids the selected invoices.
	 *
	 * Same ordering discipline as BookingsPage: the action name is read only
	 * to decide whether this request is aimed at us, and both the nonce and
	 * the capability are confirmed before a single invoice id is read. render()
	 * already gates the whole screen on the same capability — this repeats it
	 * so the guarantee lives next to the state change rather than one caller away.
	 */
	private function process_bulk_actions(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing only; the nonce is verified immediately below.
		$action  = sanitize_key( wp_unslash( $_GET['action'] ?? '' ) );
		$action2 = sanitize_key( wp_unslash( $_GET['action2'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'void' !== $action && 'void' !== $action2 ) {
			return;
		}

		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ),
			'bulk-invoices'
		) ) {
			return;
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'gather-grove-booking' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array unslashed here, sanitized element-wise via array_map( 'absint' ).
		$raw_ids = isset( $_GET['invoice'] ) ? (array) wp_unslash( $_GET['invoice'] ) : [];
		$ids     = array_map( 'absint', $raw_ids );
		$count = 0;

		foreach ( $ids as $id ) {
			$invoice = Invoice::find( $id );
			if ( $invoice && Invoice::can_void( $invoice->post_status ) ) {
				InvoiceService::mark_void( $id );
				$count++;
			}
		}

		if ( $count > 0 ) {
			set_transient(
				'gather_grove_invoice_notice_' . get_current_user_id(),
				sprintf(
					/* translators: %d: number of invoices */
					_n( '%d invoice voided.', '%d invoices voided.', $count, 'gather-grove-booking' ),
					$count
				),
				30
			);

			wp_safe_redirect( add_query_arg( 'page', 'gg-booking-invoices', admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	// ---------------------------------------------------------------------------
	// Transient notice
	// ---------------------------------------------------------------------------

	private function maybe_show_transient_notice(): void {
		$key = 'gather_grove_invoice_notice_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( ! $msg ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	// ---------------------------------------------------------------------------
	// AJAX handlers
	// ---------------------------------------------------------------------------

	public function ajax_create_invoice(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_invoice_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$client_id   = absint( $_POST['client_id'] ?? 0 );
		$amount      = floatval( wp_unslash( $_POST['amount'] ?? 0 ) );
		$description = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );
		$linked_type = sanitize_key( $_POST['linked_type'] ?? '' );
		$linked_id   = absint( $_POST['linked_id'] ?? 0 );
		$expiry_days = absint( $_POST['expiry_days'] ?? 0 );

		$result = InvoiceService::create_invoice(
			$client_id,
			$amount,
			$description,
			$linked_type,
			$linked_id,
			$expiry_days > 0 ? $expiry_days : null
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		$send_now = isset( $_POST['send_now'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['send_now'] ) );
		if ( $send_now ) {
			$send_result = InvoiceService::send_invoice_email( $result );
			if ( is_wp_error( $send_result ) ) {
				wp_send_json_success( [
					'invoice_id' => $result,
					'sent'       => false,
					'message'    => __( 'Invoice created but email send failed: ', 'gather-grove-booking' ) . $send_result->get_error_message(),
				] );
			}
		}

		$edit_url = add_query_arg( [
			'page'       => 'gg-booking-invoices',
			'action'     => 'edit',
			'invoice_id' => $result,
		], admin_url( 'admin.php' ) );

		wp_send_json_success( [
			'invoice_id' => $result,
			'sent'       => $send_now,
			'redirect'   => $edit_url,
			'message'    => $send_now
				? __( 'Invoice created and sent.', 'gather-grove-booking' )
				: __( 'Invoice draft saved.', 'gather-grove-booking' ),
		] );
	}

	public function ajax_send_invoice_email(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_invoice_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$invoice_id = absint( $_POST['invoice_id'] ?? 0 );
		$result     = InvoiceService::send_invoice_email( $invoice_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( [ 'message' => __( 'Invoice email sent.', 'gather-grove-booking' ) ] );
	}

	public function ajax_generate_payment_link(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_invoice_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$invoice_id = absint( $_POST['invoice_id'] ?? 0 );
		$result     = InvoiceService::create_stripe_payment_link( $invoice_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( [
			'url'     => $result,
			'message' => __( 'Payment link generated.', 'gather-grove-booking' ),
		] );
	}

	public function ajax_update_invoice_status(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_invoice_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$invoice_id = absint( $_POST['invoice_id'] ?? 0 );
		$new_status = sanitize_key( $_POST['status'] ?? '' );

		if ( 'void' === $new_status ) {
			$result = InvoiceService::mark_void( $invoice_id );
		} else {
			wp_send_json_error( [ 'message' => __( 'Invalid status transition.', 'gather-grove-booking' ) ] );
			return;
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( [ 'message' => __( 'Invoice status updated.', 'gather-grove-booking' ) ] );
	}

	public function ajax_search_clients(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_invoice_action'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
		if ( strlen( $term ) < 2 ) {
			wp_send_json_success( [ 'results' => [] ] );
		}

		$users = get_users( [
			'search'  => '*' . $term . '*',
			'number'  => 15,
			'orderby' => 'display_name',
			'order'   => 'ASC',
		] );

		$results = [];
		foreach ( $users as $user ) {
			$results[] = [
				'id'    => $user->ID,
				'name'  => $user->display_name,
				'email' => $user->user_email,
			];
		}

		wp_send_json_success( [ 'results' => $results ] );
	}
}
