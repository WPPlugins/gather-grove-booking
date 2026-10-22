<?php
/**
 * Gather Grove Invoices admin page.
 *
 * Every invoice with status tabs, client filter, search and bulk void, plus
 * create/detail views for managing individual invoices. Renders through
 * Admin\Ui (cards, badges, purpose-built rows) since 1.159.0; the AJAX
 * handlers and the bulk-void handler are unchanged.
 *
 * Slug: gg-booking-invoices
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\RowCachePrimer;

final class InvoicesPage {

	/** Rows per page on the list. */
	private const PER_PAGE = 20;

	/** Status views, in tab order. `any` is every status the CPT registers. */
	private const STATUS_TABS = [
		'any'                               => 'All',
		InvoicePostType::STATUS_DRAFT       => 'Draft',
		InvoicePostType::STATUS_SENT        => 'Sent',
		InvoicePostType::STATUS_PAID        => 'Paid',
		InvoicePostType::STATUS_EXPIRED     => 'Expired',
		InvoicePostType::STATUS_VOID        => 'Void',
		InvoicePostType::STATUS_SEND_FAILED => 'Send Failed',
	];

	/**
	 * Invoice status → badge variant. Every value is either a semantic
	 * variant or an alias the admin stylesheet maps to one.
	 */
	private const STATUS_VARIANTS = [
		InvoicePostType::STATUS_DRAFT       => 'muted',
		InvoicePostType::STATUS_SENT        => 'info',
		InvoicePostType::STATUS_PAID        => 'paid',
		InvoicePostType::STATUS_EXPIRED     => 'expired',
		InvoicePostType::STATUS_VOID        => 'void',
		InvoicePostType::STATUS_SEND_FAILED => 'failed',
	];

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
		$list_url   = add_query_arg( 'page', 'gg-booking-invoices', admin_url( 'admin.php' ) );
		$create_url = add_query_arg( 'action', 'create', $list_url );
		$action     = Ui::page_action( __( 'Create Invoice', 'gather-grove-booking' ), $create_url );

		// Welcome empty state — no invoice posts exist in any status.
		// Shown before the status tabs + search so new studios get a clear
		// CTA instead of a table full of zero-count tabs.
		// NOTE: must go through Invoice::query()'s explicit status list (the
		// same source the table reads). get_posts with post_status 'any' can
		// never see an invoice — every gg_* invoice status registers
		// exclude_from_search, which 'any' honours — so the old check kept
		// rendering the welcome screen forever once real invoices existed.
		$any_invoice = Invoice::query( [ 'per_page' => 1, 'paged' => 1 ] );
		$total_ever  = (int) ( $any_invoice['total'] ?? 0 );

		if ( 0 === $total_ever ) {
			Ui::page_open( __( 'Invoices', 'gather-grove-booking' ), $action );
			$this->maybe_show_transient_notice();
			Ui::empty_state(
				__( 'No invoices yet.', 'gather-grove-booking' ),
				__( 'Create and send invoices to clients directly from their client detail page, or use the Create Invoice button above.', 'gather-grove-booking' ),
				sprintf( '<a href="%s" class="button button-primary">%s</a>', esc_url( $create_url ), esc_html__( 'Create Your First Invoice', 'gather-grove-booking' ) ),
				'📄'
			);
			Ui::page_close();

			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters of a list screen.
		$status    = sanitize_text_field( wp_unslash( $_GET['invoice_status'] ?? 'any' ) );
		$client_id = absint( $_GET['client_id'] ?? 0 );
		$search    = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		// phpcs:enable

		if ( ! array_key_exists( $status, self::STATUS_TABS ) ) {
			$status = 'any';
		}

		// One URL carrying every current filter: the sort headings add
		// orderby/order to it, the pager adds paged.
		$filter_url = $list_url;
		if ( 'any' !== $status ) {
			$filter_url = add_query_arg( 'invoice_status', $status, $filter_url );
		}
		if ( $client_id > 0 ) {
			$filter_url = add_query_arg( 'client_id', $client_id, $filter_url );
		}
		if ( '' !== $search ) {
			$filter_url = add_query_arg( 's', $search, $filter_url );
		}

		$sort      = Ui::sort_state( [ 'date' ], 'date', 'desc', $filter_url );
		$paged     = Ui::page_number();
		$pager_url = add_query_arg( [ 'orderby' => $sort['orderby'], 'order' => $sort['order'] ], $filter_url );

		$result = Invoice::query( [
			'status'    => $status,
			'client_id' => $client_id,
			'per_page'  => self::PER_PAGE,
			'paged'     => $paged,
			'orderby'   => $sort['orderby'],
			'order'     => strtoupper( $sort['order'] ),
			'search'    => $search,
		] );

		$items    = (array) ( $result['items'] ?? [] );
		$total    = (int) ( $result['total'] ?? 0 );
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		// One user-cache fill for every client on the page and one post prime
		// for the linked packages / enrolments — client_cell() and
		// linked_cell() below then read the cache instead of querying per row.
		if ( function_exists( 'cache_users' ) ) {
			cache_users( array_map( static fn( object $i ): int => (int) ( $i->gg_invoice_client_id ?? 0 ), $items ) );
		}
		RowCachePrimer::prime_posts( array_map(
			static fn( object $i ): int => in_array( (string) ( $i->gg_invoice_linked_type ?? '' ), [ 'booking', 'enrollment', 'seats', 'rental' ], true ) ? 0 : (int) ( $i->gg_invoice_linked_id ?? 0 ),
			$items
		) );

		Ui::page_open(
			__( 'Invoices', 'gather-grove-booking' ),
			$action,
			$total_ever,
			__( 'Every invoice the studio has raised. Send one by email, copy its payment link, or void it once it no longer applies.', 'gather-grove-booking' )
		);
		$this->maybe_show_transient_notice();
		$this->render_status_tabs( $status, $list_url );

		Ui::card_open( '', '', '', 'gg-booking-card--table' );

		// One GET form carries the search, the bulk action and the selected
		// rows — the bulk handler reads action/action2, invoice[] and the
		// bulk-invoices nonce from the query string.
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="gg-booking-invoices">';
		if ( 'any' !== $status ) {
			echo '<input type="hidden" name="invoice_status" value="' . esc_attr( $status ) . '">';
		}
		if ( $client_id > 0 ) {
			echo '<input type="hidden" name="client_id" value="' . esc_attr( (string) $client_id ) . '">';
		}
		echo '<input type="hidden" name="orderby" value="' . esc_attr( $sort['orderby'] ) . '">';
		echo '<input type="hidden" name="order" value="' . esc_attr( $sort['order'] ) . '">';
		wp_nonce_field( 'bulk-invoices' );

		Ui::toolbar_open();
		printf(
			'<label class="screen-reader-text" for="gg-booking-invoice-search">%s</label><input type="search" id="gg-booking-invoice-search" name="s" value="%s" placeholder="%s">',
			esc_html__( 'Search Invoices', 'gather-grove-booking' ),
			esc_attr( $search ),
			esc_attr__( 'Search invoices…', 'gather-grove-booking' )
		);
		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Search Invoices', 'gather-grove-booking' ) );
		Ui::toolbar_close();

		Ui::table_open(
			[
				[ 'check' => true ],
				__( 'Invoice #', 'gather-grove-booking' ),
				__( 'Client', 'gather-grove-booking' ),
				__( 'Amount', 'gather-grove-booking' ),
				__( 'Status', 'gather-grove-booking' ),
				__( 'Linked To', 'gather-grove-booking' ),
				[
					'label' => __( 'Created', 'gather-grove-booking' ),
					'sort'  => 'date',
				],
				'',
			],
			$sort,
			'gg-booking-invoices-table'
		);

		if ( empty( $items ) ) {
			Ui::empty_row( __( 'No invoices match these filters.', 'gather-grove-booking' ), 8 );
		}

		foreach ( $items as $item ) {
			$edit_url = add_query_arg( [ 'action' => 'edit', 'invoice_id' => (int) $item->id ], $list_url );
			$number   = (string) $item->gg_invoice_number;

			echo '<tr>';
			Ui::row_check( 'invoice[]', (int) $item->id, sprintf(
				/* translators: %s: invoice number */
				__( 'Select invoice %s', 'gather-grove-booking' ),
				$number
			) );

			printf( '<td class="gg-booking-table__primary"><a href="%s">%s</a></td>', esc_url( $edit_url ), esc_html( $number ) );

			echo '<td>';
			$this->client_cell( (int) $item->gg_invoice_client_id );
			echo '</td>';

			echo '<td><strong>' . esc_html( CurrencyHelper::format( $item->gg_invoice_amount, $currency ) ) . '</strong></td>';

			echo '<td>';
			$this->status_badge( (string) $item->post_status );
			echo '</td>';

			echo '<td>' . esc_html( $this->linked_cell( (string) $item->gg_invoice_linked_type, (int) $item->gg_invoice_linked_id ) ) . '</td>';
			echo '<td>' . esc_html( $this->format_datetime( (string) $item->post_date, false ) ) . '</td>';

			echo '<td>';
			Ui::row_actions( $this->row_actions_html( $item, $edit_url ) );
			echo '</td>';
			echo '</tr>';
		}

		Ui::table_close();
		Ui::bulk_bar( [ 'void' => __( 'Mark Void', 'gather-grove-booking' ) ], 'action' );
		Ui::pager( $total, self::PER_PAGE, $paged, $pager_url );
		echo '</form>';

		Ui::card_close();
		Ui::page_close();

		// Select-all for the bulk checkboxes: the heading's checkbox drives
		// every row's. Scoped to this table by id.
		echo '<script>(function(){var t=document.getElementById("gg-booking-invoices-table");if(!t){return;}var a=t.querySelector(".gg-booking-table__select-all");if(!a){return;}a.addEventListener("change",function(){t.querySelectorAll(".gg-booking-table__select").forEach(function(c){c.checked=a.checked;});});})();</script>';
	}

	/**
	 * The status views above the list. Same query args as before — each tab
	 * is page + invoice_status, so a tab clears the search and client filter.
	 */
	private function render_status_tabs( string $current, string $list_url ): void {
		echo '<ul class="subsubsub">';
		$tabs = [];
		foreach ( self::STATUS_TABS as $slug => $label ) {
			$tabs[] = sprintf(
				'<li><a href="%s"%s>%s</a></li>',
				esc_url( add_query_arg( 'invoice_status', $slug, $list_url ) ),
				$current === $slug ? ' class="current"' : '',
				esc_html( $label )
			);
		}
		echo wp_kses( implode( ' | ', $tabs ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '</ul>';
	}

	/**
	 * The client's display name, or a muted "Unknown" when the user is gone.
	 */
	private function client_cell( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			Ui::muted( __( 'Unknown', 'gather-grove-booking' ) );

			return;
		}
		echo esc_html( $user->display_name );
	}

	/**
	 * The invoice status pill.
	 */
	private function status_badge( string $post_status ): void {
		Ui::badge( Invoice::status_label( $post_status ), self::STATUS_VARIANTS[ $post_status ] ?? 'neutral' );
	}

	/**
	 * What the invoice is linked to. Plain text; the caller escapes.
	 */
	private function linked_cell( string $type, int $id ): string {
		if ( '' === $type || $id <= 0 ) {
			return '—';
		}

		if ( 'booking' === $type ) {
			return sprintf(
				/* translators: %d: booking ID number */
				__( 'Booking #%d', 'gather-grove-booking' ),
				$id
			);
		}

		if ( 'enrollment' === $type ) {
			return Invoice::enrollment_link_label( $id );
		}

		if ( 'rental' === $type ) {
			return sprintf(
				/* translators: %d: rental request number */
				__( 'Space rental #%d', 'gather-grove-booking' ),
				$id
			);
		}

		if ( 'seats' === $type ) {
			return sprintf(
				/* translators: %d: booking ID number */
				__( 'Added seats on booking #%d', 'gather-grove-booking' ),
				$id
			);
		}

		$post = get_post( $id );
		if ( ! $post ) {
			return ucfirst( $type ) . ' #' . $id . ' (deleted)';
		}

		return ucfirst( $type ) . ': ' . html_entity_decode( get_the_title( $post ) );
	}

	/**
	 * A UTC DB datetime in the studio's timezone and format, or the raw
	 * value when it cannot be parsed. Plain text; the caller escapes.
	 */
	private function format_datetime( string $utc, bool $with_time ): string {
		$format = (string) SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		if ( $with_time ) {
			$format .= ' ' . (string) SettingsManager::get( 'general.time_format', 'g:i a' );
		}

		try {
			return DateTimeHelper::wp_format( DateTimeHelper::to_local(
				DateTimeHelper::from_db( $utc ),
				DateTimeHelper::get_site_timezone()
			), $format );
		} catch ( \Throwable $e ) {
			return $utc;
		}
	}

	/**
	 * The row's inline actions: View, Send (when sendable) and Copy URL (when
	 * a payment link exists). Already-escaped markup for {@see Ui::row_actions()}.
	 * The Send + Copy buttons keep the classes and data attributes
	 * invoice-admin.js reads.
	 */
	private function row_actions_html( object $item, string $edit_url ): string {
		$actions = [];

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

		return implode( '', $actions );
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

		Ui::page_open( __( 'Create Invoice', 'gather-grove-booking' ) );
		echo '<a class="gg-booking-back-link" href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'Back to Invoices', 'gather-grove-booking' ) . '</a>';
		Ui::card_open( '', '', '', 'gg-booking-form-card', 'gg-booking-invoice-create-form' );
		?>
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

				<div class="gg-booking-form-actions">
					<button type="button" id="gg-booking-invoice-save-draft" class="button button-primary"
						data-nonce="<?php echo esc_attr( $nonce ); ?>">
						<?php esc_html_e( 'Save Draft', 'gather-grove-booking' ); ?>
					</button>
					<button type="button" id="gg-booking-invoice-save-and-send" class="button"
						data-nonce="<?php echo esc_attr( $nonce ); ?>">
						<?php esc_html_e( 'Save & Send', 'gather-grove-booking' ); ?>
					</button>
					<span id="gg-booking-invoice-create-feedback" class="gg-booking-form-actions__feedback" aria-live="polite"></span>
				</div>
		<?php
		Ui::card_close();
		Ui::page_close();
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

		$user     = get_userdata( $invoice->gg_invoice_client_id );
		$nonce    = wp_create_nonce( 'gather_grove_invoice_action' );
		$back     = add_query_arg( 'page', 'gg-booking-invoices', admin_url( 'admin.php' ) );
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );

		$payment_url = (string) $invoice->gg_invoice_stripe_link_url;

		Ui::page_open( sprintf(
			/* translators: %s: invoice number */
			__( 'Invoice %s', 'gather-grove-booking' ),
			(string) $invoice->gg_invoice_number
		) );
		echo '<a class="gg-booking-back-link" href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'Back to Invoices', 'gather-grove-booking' ) . '</a>';

		echo '<div class="gg-booking-detail-grid">';

		// ---- Details ----
		Ui::card_open( __( 'Details', 'gather-grove-booking' ) );
		?>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
						<td><?php $this->status_badge( (string) $invoice->post_status ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Client', 'gather-grove-booking' ); ?></th>
						<td>
							<?php if ( $user ) : ?>
								<?php echo esc_html( $user->display_name ); ?> <?php Ui::muted( $user->user_email ); ?>
							<?php else : ?>
								<?php Ui::muted( __( 'Unknown', 'gather-grove-booking' ) ); ?>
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
							} elseif ( 'enrollment' === $linked_type ) {
								echo esc_html( Invoice::enrollment_link_label( $linked_id ) );
							} elseif ( 'seats' === $linked_type ) {
								echo esc_html( sprintf(
									/* translators: %d: booking ID number */
									__( 'Added seats on booking #%d', 'gather-grove-booking' ),
									$linked_id
								) );
							} elseif ( 'rental' === $linked_type ) {
								echo esc_html( sprintf(
									/* translators: %d: rental request number */
									__( 'Space rental #%d', 'gather-grove-booking' ),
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
		<?php
		Ui::card_close();

		// ---- Timeline ----
		Ui::card_open( __( 'Timeline', 'gather-grove-booking' ) );
		?>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Created', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $this->format_datetime( (string) $invoice->post_date, true ) ); ?></td>
					</tr>
					<?php if ( '' !== (string) $invoice->gg_invoice_sent_at ) : ?>
					<tr>
						<th><?php esc_html_e( 'Sent', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $this->format_datetime( (string) $invoice->gg_invoice_sent_at, true ) ); ?></td>
					</tr>
					<?php endif; ?>
					<?php if ( '' !== (string) $invoice->gg_invoice_paid_at ) : ?>
					<tr>
						<th><?php esc_html_e( 'Paid', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $this->format_datetime( (string) $invoice->gg_invoice_paid_at, true ) ); ?></td>
					</tr>
					<?php endif; ?>
					<tr>
						<th><?php esc_html_e( 'Expires', 'gather-grove-booking' ); ?></th>
						<td><?php echo esc_html( $this->format_datetime( (string) $invoice->gg_invoice_expires_at, true ) ); ?></td>
					</tr>
				</table>
		<?php
		Ui::card_close();

		echo '</div>';

		// ---- Payment link ----
		if ( '' !== $payment_url ) {
			Ui::card_open( __( 'Payment Link', 'gather-grove-booking' ) );
			?>
				<div class="gg-booking-invoice-link-row">
					<input type="text" value="<?php echo esc_attr( $payment_url ); ?>" class="regular-text gg-booking-flex-1" readonly>
					<button type="button" class="button gg-booking-copy-url" data-url="<?php echo esc_attr( $payment_url ); ?>">
						<?php esc_html_e( 'Copy', 'gather-grove-booking' ); ?>
					</button>
				</div>
			<?php
			Ui::card_close();
		}

		// ---- Actions ----
		// The buttons keep the ids, classes and data attributes invoice-admin.js
		// reads (#gg-booking-invoice-gen-link, .gg-booking-send-invoice,
		// #gg-booking-invoice-void, #gg-booking-invoice-detail-feedback).
		Ui::card_open( __( 'Actions', 'gather-grove-booking' ) );
		?>
				<div class="gg-booking-form-actions gg-booking-form-actions--flush">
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

					<?php if ( ! Invoice::can_send( $invoice->post_status ) && ! Invoice::can_void( $invoice->post_status ) ) : ?>
						<?php Ui::muted( __( 'No actions apply to this invoice in its current status.', 'gather-grove-booking' ) ); ?>
					<?php endif; ?>

					<span id="gg-booking-invoice-detail-feedback" class="gg-booking-form-actions__feedback" aria-live="polite"></span>
				</div>
		<?php
		Ui::card_close();
		Ui::page_close();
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

		// Rule 187: the client is told the bill is void (one email — unless
		// voiding released added seats, whose own email already said so).
		\GatherGrove\Booking\Services\AccountNotice::invoice_voided( $invoice_id );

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
