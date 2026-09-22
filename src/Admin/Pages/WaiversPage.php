<?php
/**
 * Admin page: waiver compliance — "who still owes a signature?".
 *
 * Contains WaiverComplianceListTable (WP_List_Table) and WaiversPage
 * (controller). Follows the same pattern as GiftCardsPage / InvoicesPage.
 *
 * Free-tier studios have waivers too, and a studio that cannot see who is
 * unsigned has no way to act on the one thing a waiver exists for. Reports is
 * also the wrong home: every tab there hangs off a revenue date-range filter,
 * and compliance is roster *state*, not a windowed metric.
 *
 * The bulk reminder is opt-in twice over — select rows, then confirm against a
 * named list of exactly who will be mailed. Nothing here ever sends on a
 * schedule; see {@see \GatherGrove\Booking\Notifications\WaiverReminderEmail}.
 *
 * @package GatherGrove\Booking\Admin\Pages
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\WaiverSignature;
use GatherGrove\Booking\Notifications\WaiverReminderEmail;
use GatherGrove\Booking\Services\WaiverComplianceService;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

// ---------------------------------------------------------------------------
// List Table
// ---------------------------------------------------------------------------

final class WaiverComplianceListTable extends \WP_List_Table {

	private string $date_format;

	/** @var array<int, array<string, mixed>> */
	private array $all_rows;

	/**
	 * @param array<int, array<string, mixed>> $rows Pre-filtered compliance rows.
	 */
	public function __construct( array $rows ) {
		parent::__construct( [
			'singular' => 'waiver_row',
			'plural'   => 'waiver_rows',
			'ajax'     => false,
		] );

		$this->all_rows    = $rows;
		$this->date_format = (string) get_option( 'date_format', 'Y-m-d' );
	}

	public function get_columns(): array {
		return [
			'cb'        => '<input type="checkbox" />',
			'client'    => esc_html__( 'Client', 'gather-grove-booking' ),
			'status'    => esc_html__( 'Status', 'gather-grove-booking' ),
			'reason'    => esc_html__( 'Why', 'gather-grove-booking' ),
			'signed_at' => esc_html__( 'Last signed', 'gather-grove-booking' ),
			'contact'   => esc_html__( 'Contact', 'gather-grove-booking' ),
			'actions'   => esc_html__( 'Actions', 'gather-grove-booking' ),
		];
	}

	public function get_sortable_columns(): array {
		return [];
	}

	/**
	 * Only the reminder. Recording a paper signature is a per-row action —
	 * it asserts that a specific person physically signed, which is not a
	 * thing to do to forty rows at once.
	 */
	protected function get_bulk_actions(): array {
		return [
			'email_reminder' => esc_html__( 'Email a signing link…', 'gather-grove-booking' ),
		];
	}

	public function prepare_items(): void {
		// Rule 66 — always three elements. get_column_info() returns four on
		// WP 5.5+ and silently renders no rows.
		$this->_column_headers = [
			$this->get_columns(),
			[],
			$this->get_sortable_columns(),
		];

		$per_page     = 50;
		$current_page = $this->get_pagenum();
		$total_items  = count( $this->all_rows );

		$this->items = array_slice( $this->all_rows, ( $current_page - 1 ) * $per_page, $per_page );

		$this->set_pagination_args( [
			'total_items' => $total_items,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total_items / $per_page ),
		] );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_cb( $item ): string {
		// A row with no address cannot be mailed, so it cannot be selected for
		// the one bulk action there is — better than accepting the selection
		// and silently dropping it at send time.
		if ( '' === (string) $item['email'] ) {
			return '';
		}

		return sprintf(
			'<input type="checkbox" name="client_ids[]" value="%d" />',
			(int) $item['client_id']
		);
	}

	/**
	 * @param array<string, mixed> $item
	 * @param string               $column_name
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'client':
				$name = (string) $item['name'];
				if ( '' === $name ) {
					$name = sprintf(
						/* translators: %d: client id */
						__( 'Client #%d', 'gather-grove-booking' ),
						(int) $item['client_id']
					);
				}

				$flags = [];
				if ( $item['is_dependent'] ) {
					$flags[] = esc_html__( 'dependent', 'gather-grove-booking' );
				}
				if ( $item['is_guest'] ) {
					$flags[] = esc_html__( 'guest', 'gather-grove-booking' );
				}

				$out = '<strong>' . esc_html( $name ) . '</strong>';
				if ( ! empty( $flags ) ) {
					$out .= ' <span class="gg-booking-muted">(' . esc_html( implode( ', ', $flags ) ) . ')</span>';
				}

				return $out;

			case 'status':
				$colors = [
					WaiverComplianceService::STATUS_SIGNED   => '#2c7a3f',
					WaiverComplianceService::STATUS_OUTDATED => '#b26b00',
					WaiverComplianceService::STATUS_EXPIRED  => '#b26b00',
					WaiverComplianceService::STATUS_NEVER    => '#b32d2e',
				];
				$status = (string) $item['status'];

				return '<span style="color:' . esc_attr( $colors[ $status ] ?? '#2c2c2c' ) . ';font-weight:600;">'
					. esc_html( WaiverComplianceService::status_label( $status ) )
					. '</span>';

			case 'reason':
				return '<span class="gg-booking-muted">'
					. esc_html( WaiverComplianceService::reason_label( (string) $item['reason'] ) )
					. '</span>';

			case 'signed_at':
				if ( '' === (string) $item['signed_at'] ) {
					return '<span class="gg-booking-muted">' . esc_html__( '—', 'gather-grove-booking' ) . '</span>';
				}

				try {
					$local = DateTimeHelper::to_local(
						DateTimeHelper::from_db( (string) $item['signed_at'] ),
						DateTimeHelper::get_site_timezone()
					);
					$when = $local->format( $this->date_format );
				} catch ( \Throwable ) {
					$when = substr( (string) $item['signed_at'], 0, 10 );
				}

				$meta = [];
				if ( '' !== (string) $item['signed_version'] ) {
					/* translators: %s: waiver version string */
					$meta[] = sprintf( __( 'v%s', 'gather-grove-booking' ), (string) $item['signed_version'] );
				}
				if ( 'manual' === (string) $item['method'] ) {
					$meta[] = __( 'on paper', 'gather-grove-booking' );
				}

				return esc_html( $when )
					. ( empty( $meta ) ? '' : ' <span class="gg-booking-muted">' . esc_html( implode( ' · ', $meta ) ) . '</span>' );

			case 'contact':
				$email = (string) $item['email'];
				if ( '' === $email ) {
					return '<span style="color:#b32d2e;">' . esc_html__( 'No email on file', 'gather-grove-booking' ) . '</span>';
				}

				return '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>';

			case 'actions':
				$out = '<button type="button" class="button button-small gg-waiver-manual-sign"'
					. ' data-client-id="' . esc_attr( (string) $item['client_id'] ) . '"'
					. ' data-client-name="' . esc_attr( (string) $item['name'] ) . '">'
					. esc_html__( 'Record paper signature', 'gather-grove-booking' )
					. '</button>';

				$client_url = add_query_arg(
					[ 'page' => 'gg-booking-clients', 'client_id' => (int) $item['client_id'] ],
					admin_url( 'admin.php' )
				);

				$out .= ' <a class="button button-small button-link" href="' . esc_url( $client_url ) . '">'
					. esc_html__( 'Open client', 'gather-grove-booking' )
					. '</a>';

				return $out;
		}

		return '';
	}

	public function no_items(): void {
		esc_html_e( 'Nobody matches this filter — which, on the "owes a signature" view, is the good outcome.', 'gather-grove-booking' );
	}
}

// ---------------------------------------------------------------------------
// Page controller
// ---------------------------------------------------------------------------

final class WaiversPage {

	private const PAGE_SLUG = 'gg-booking-waivers';

	/** Viewing the roster. Same bar as the Clients list it sits beside. */
	private const CAP_VIEW = 'gg_manage_clients';

	/** Writing a signature record / mailing clients. Matches DocumentsAjax. */
	private const CAP_ACT = 'gg_manage_bookings';

	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_export_waiver_compliance', [ $this, 'export_csv' ] );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP_VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		$waivers = WaiverComplianceService::active_waivers();

		if ( empty( $waivers ) ) {
			$this->render_empty_state();
			return;
		}

		$waiver_id = absint( $_GET['waiver_id'] ?? 0 );
		if ( $waiver_id <= 0 || ! $this->is_active_waiver( $waiver_id, $waivers ) ) {
			$waiver_id = (int) $waivers[0]->ID;
		}

		// Bulk reminder: step 1 collects a selection and shows a named
		// confirmation; step 2 actually sends. The handlers verify nonce +
		// capability again themselves; nothing is READ from the POST body
		// here unless the list form's nonce (step 1) or the confirmation
		// form's nonce (step 2) verifies.
		$action = '';
		$bulk   = '';
		$nonce  = isset( $_POST['gg_waiver_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_waiver_nonce'] ) ) : '';
		if ( '' !== $nonce && ( wp_verify_nonce( $nonce, 'gg_waiver_bulk' ) || wp_verify_nonce( $nonce, 'gg_waiver_send' ) ) ) {
			$action = sanitize_key( $_POST['gg_waiver_action'] ?? '' );

			// The list form always carries gg_waiver_action, so gate the confirm
			// step on the bulk dropdown too — otherwise pressing "Apply" with no
			// action chosen walks into the send flow.
			$bulk = sanitize_key( $_POST['action'] ?? '' );
			if ( 'email_reminder' !== $bulk ) {
				$bulk = sanitize_key( $_POST['action2'] ?? '' );
			}
		}
		if ( 'confirm_reminder' === $action && 'email_reminder' !== $bulk ) {
			$action = '';
		}

		if ( 'confirm_reminder' === $action ) {
			$this->render_reminder_confirmation( $waiver_id );
			return;
		}

		if ( 'send_reminder' === $action ) {
			$this->handle_send_reminders( $waiver_id );
			// Falls through to the list, with a notice.
		}

		$this->render_list( $waiver_id, $waivers );
	}

	// -----------------------------------------------------------------------
	// List
	// -----------------------------------------------------------------------

	/**
	 * @param \WP_Post[] $waivers
	 */
	private function render_list( int $waiver_id, array $waivers ): void {
		$status        = sanitize_key( $_GET['status'] ?? 'owing' );
		$search        = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$upcoming_only = ! empty( $_GET['upcoming_only'] );

		$summary = WaiverComplianceService::get_summary( $waiver_id, $upcoming_only );
		$rows    = WaiverComplianceService::get_rows( $waiver_id, [
			'status'        => 'all' === $status ? '' : $status,
			'search'        => $search,
			'upcoming_only' => $upcoming_only,
		] );

		$table = new WaiverComplianceListTable( $rows );
		$table->prepare_items();

		$version    = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
		$valid_days = get_post_meta( $waiver_id, 'gg_waiver_valid_for_days', true );

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Waiver Compliance', 'gather-grove-booking' ) . '</h1>';
		echo '<hr class="wp-header-end">';

		$this->render_admin_notice();

		// Waiver picker + the two settings that decide who has to re-sign.
		echo '<form method="get" style="margin:12px 0;">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';

		if ( count( $waivers ) > 1 ) {
			echo '<select name="waiver_id" style="margin-right:8px;">';
			foreach ( $waivers as $waiver ) {
				printf(
					'<option value="%d" %s>%s</option>',
					(int) $waiver->ID,
					selected( $waiver_id, (int) $waiver->ID, false ),
					esc_html( (string) $waiver->post_title )
				);
			}
			echo '</select>';
		} else {
			echo '<input type="hidden" name="waiver_id" value="' . esc_attr( (string) $waiver_id ) . '">';
			echo '<strong style="margin-right:8px;">' . esc_html( (string) get_the_title( $waiver_id ) ) . '</strong>';
		}

		echo '<select name="status" style="margin-right:8px;">';
		foreach ( $this->status_choices() as $value => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $value ),
				selected( $status, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="'
			. esc_attr__( 'Search name or email', 'gather-grove-booking' ) . '" style="margin-right:8px;">';

		echo '<label style="margin-right:8px;"><input type="checkbox" name="upcoming_only" value="1" '
			. checked( $upcoming_only, true, false ) . '> '
			. esc_html__( 'Only people with an upcoming session', 'gather-grove-booking' ) . '</label>';

		submit_button( __( 'Filter', 'gather-grove-booking' ), 'secondary', '', false );

		$export_url = wp_nonce_url(
			add_query_arg(
				[
					'action'        => 'gather_grove_export_waiver_compliance',
					'waiver_id'     => $waiver_id,
					'status'        => $status,
					's'             => $search,
					'upcoming_only' => $upcoming_only ? 1 : 0,
				],
				admin_url( 'admin-ajax.php' )
			),
			'gg_waiver_compliance_export'
		);
		echo ' <a href="' . esc_url( $export_url ) . '" class="button">' . esc_html__( 'Export CSV', 'gather-grove-booking' ) . '</a>';
		echo '</form>';

		// Headline state — version + expiry are the two levers that put people
		// on this list, so they belong on it rather than three clicks away.
		echo '<p class="gg-booking-muted" style="margin:6px 0 4px;">';
		printf(
			/* translators: 1: waiver version string, 2: expiry description */
			esc_html__( 'Current version: %1$s · Signatures valid: %2$s', 'gather-grove-booking' ),
			'<strong>' . esc_html( '' !== $version ? $version : __( '(none set)', 'gather-grove-booking' ) ) . '</strong>',
			'<strong>' . esc_html(
				( '' === $valid_days || null === $valid_days )
					? __( 'forever', 'gather-grove-booking' )
					: sprintf(
						/* translators: %d: number of days */
						_n( '%d day', '%d days', (int) $valid_days, 'gather-grove-booking' ),
						(int) $valid_days
					)
			) . '</strong>'
		);
		echo ' &middot; <a href="' . esc_url( get_edit_post_link( $waiver_id ) ?: '#' ) . '">'
			. esc_html__( 'Edit waiver', 'gather-grove-booking' ) . '</a>';
		echo '</p>';

		$this->render_summary_bar( $summary );

		echo '<form method="post">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		echo '<input type="hidden" name="waiver_id" value="' . esc_attr( (string) $waiver_id ) . '">';
		echo '<input type="hidden" name="gg_waiver_action" value="confirm_reminder">';
		wp_nonce_field( 'gg_waiver_bulk', 'gg_waiver_nonce' );
		$table->display();
		echo '</form>';

		$this->render_manual_sign_modal();

		echo '</div>';
	}

	/**
	 * @param array<string, int> $summary
	 */
	private function render_summary_bar( array $summary ): void {
		$cards = [
			[ __( 'Owes a signature', 'gather-grove-booking' ), $summary['owing'], '#b32d2e' ],
			[ __( 'Never signed', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_NEVER ], '#b32d2e' ],
			[ __( 'Outdated version', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_OUTDATED ], '#b26b00' ],
			[ __( 'Expired', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_EXPIRED ], '#b26b00' ],
			[ __( 'Signed &amp; current', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_SIGNED ], '#2c7a3f' ],
		];

		echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:12px 0 4px;">';
		foreach ( $cards as [ $label, $value, $color ] ) {
			echo '<div style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:10px 16px;min-width:120px;">';
			echo '<div style="font-size:22px;font-weight:700;color:' . esc_attr( $color ) . ';">' . esc_html( (string) $value ) . '</div>';
			echo '<div class="gg-booking-muted" style="font-size:12px;">' . wp_kses_post( $label ) . '</div>';
			echo '</div>';
		}
		echo '</div>';

		// The number that stops a studio believing a bulk reminder solved it.
		if ( $summary['owing_unreachable'] > 0 ) {
			echo '<div class="notice notice-warning inline" style="margin:10px 0;"><p>';
			printf(
				/* translators: 1: unreachable count, 2: reachable count */
				esc_html__( '%1$d of the people who owe a signature have no email address on file, so no reminder can reach them — collect those in person or record a paper signature. The other %2$d can be emailed.', 'gather-grove-booking' ),
				(int) $summary['owing_unreachable'],
				(int) $summary['owing_reachable']
			);
			echo '</p></div>';
		}
	}

	/**
	 * @return array<string, string>
	 */
	private function status_choices(): array {
		return [
			'owing'                                  => __( 'Owes a signature', 'gather-grove-booking' ),
			WaiverComplianceService::STATUS_NEVER    => __( 'Never signed', 'gather-grove-booking' ),
			WaiverComplianceService::STATUS_OUTDATED => __( 'Outdated version', 'gather-grove-booking' ),
			WaiverComplianceService::STATUS_EXPIRED  => __( 'Expired', 'gather-grove-booking' ),
			WaiverComplianceService::STATUS_SIGNED   => __( 'Signed & current', 'gather-grove-booking' ),
			'all'                                    => __( 'Everyone', 'gather-grove-booking' ),
		];
	}

	// -----------------------------------------------------------------------
	// Bulk reminder — two explicit steps
	// -----------------------------------------------------------------------

	/**
	 * Step 1. Names every person who would be mailed before anything is sent.
	 * A count alone is not consent — "email 43 clients" is impossible to sanity
	 * check, and the cost of getting it wrong is a mailshot you cannot recall.
	 */
	private function render_reminder_confirmation( int $waiver_id ): void {
		check_admin_referer( 'gg_waiver_bulk', 'gg_waiver_nonce' );

		if ( ! current_user_can( self::CAP_ACT ) ) {
			wp_die( esc_html__( 'You do not have permission to email clients.', 'gather-grove-booking' ) );
		}

		$client_ids = array_map( 'absint', (array) ( $_POST['client_ids'] ?? [] ) );
		$client_ids = array_values( array_filter( $client_ids ) );

		$back_url = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'waiver_id' => $waiver_id ],
			admin_url( 'admin.php' )
		);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Send waiver reminders', 'gather-grove-booking' ) . '</h1>';

		if ( empty( $client_ids ) ) {
			echo '<div class="notice notice-warning"><p>'
				. esc_html__( 'No clients were selected.', 'gather-grove-booking' )
				. '</p></div>';
			echo '<a href="' . esc_url( $back_url ) . '" class="button">' . esc_html__( 'Back', 'gather-grove-booking' ) . '</a>';
			echo '</div>';
			return;
		}

		$sendable   = [];
		$unsendable = [];

		foreach ( $client_ids as $client_id ) {
			$mail = new WaiverReminderEmail( $client_id );
			if ( $mail->is_sendable() ) {
				$sendable[ $client_id ] = $mail->get_recipient();
			} else {
				$unsendable[] = $client_id;
			}
		}

		echo '<p>' . esc_html__( 'These people will each receive one email with a link to review and sign. Nothing is sent until you confirm.', 'gather-grove-booking' ) . '</p>';

		if ( ! empty( $sendable ) ) {
			echo '<table class="widefat striped" style="max-width:640px;margin-bottom:16px;"><tbody>';
			foreach ( $sendable as $client_id => $email ) {
				$name = \GatherGrove\Booking\Services\ClientService::display_name( (int) $client_id );
				echo '<tr><td><strong>' . esc_html( $name ) . '</strong></td><td>' . esc_html( $email ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		if ( ! empty( $unsendable ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			printf(
				/* translators: %d: number of clients */
				esc_html__( '%d selected client(s) will be skipped — either no email address on file, or nothing outstanding to sign.', 'gather-grove-booking' ),
				count( $unsendable )
			);
			echo '</p></div>';
		}

		if ( empty( $sendable ) ) {
			echo '<a href="' . esc_url( $back_url ) . '" class="button">' . esc_html__( 'Back', 'gather-grove-booking' ) . '</a>';
			echo '</div>';
			return;
		}

		echo '<form method="post">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		echo '<input type="hidden" name="waiver_id" value="' . esc_attr( (string) $waiver_id ) . '">';
		echo '<input type="hidden" name="gg_waiver_action" value="send_reminder">';
		foreach ( array_keys( $sendable ) as $client_id ) {
			echo '<input type="hidden" name="client_ids[]" value="' . esc_attr( (string) $client_id ) . '">';
		}
		wp_nonce_field( 'gg_waiver_send', 'gg_waiver_nonce' );
		printf(
			'<button type="submit" class="button button-primary">%s</button> ',
			esc_html(
				sprintf(
					/* translators: %d: number of emails */
					_n( 'Send %d email', 'Send %d emails', count( $sendable ), 'gather-grove-booking' ),
					count( $sendable )
				)
			)
		);
		echo '<a href="' . esc_url( $back_url ) . '" class="button">' . esc_html__( 'Cancel', 'gather-grove-booking' ) . '</a>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Step 2. Sends, then reports honestly — including failures, which
	 * otherwise look identical to success from the admin's side.
	 */
	private function handle_send_reminders( int $waiver_id ): void {
		check_admin_referer( 'gg_waiver_send', 'gg_waiver_nonce' );

		if ( ! current_user_can( self::CAP_ACT ) ) {
			wp_die( esc_html__( 'You do not have permission to email clients.', 'gather-grove-booking' ) );
		}

		$client_ids = array_map( 'absint', (array) ( $_POST['client_ids'] ?? [] ) );
		$client_ids = array_values( array_filter( $client_ids ) );

		$sent    = 0;
		$failed  = 0;
		$skipped = 0;

		foreach ( $client_ids as $client_id ) {
			$mail = new WaiverReminderEmail( $client_id );

			if ( ! $mail->is_sendable() ) {
				++$skipped;
				continue;
			}

			if ( $mail->send() ) {
				++$sent;
			} else {
				++$failed;
			}
		}

		Logger::info( 'Waiver reminders sent from the compliance screen.', [
			'waiver_id' => $waiver_id,
			'sent'      => $sent,
			'failed'    => $failed,
			'skipped'   => $skipped,
			'actor'     => get_current_user_id(),
		] );

		$this->set_admin_notice(
			$failed > 0 ? 'warning' : 'success',
			sprintf(
				/* translators: 1: sent count, 2: failed count, 3: skipped count */
				__( 'Waiver reminders: %1$d sent, %2$d failed, %3$d skipped.', 'gather-grove-booking' ),
				$sent,
				$failed,
				$skipped
			)
		);
	}

	// -----------------------------------------------------------------------
	// CSV
	// -----------------------------------------------------------------------

	/**
	 * Streams the current filter as CSV (rule 59's pattern — php://output +
	 * fputcsv, no temp file).
	 */
	public function export_csv(): void {
		if ( ! check_admin_referer( 'gg_waiver_compliance_export' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'gather-grove-booking' ) );
		}

		if ( ! current_user_can( self::CAP_VIEW ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gather-grove-booking' ) );
		}

		$waiver_id     = absint( $_GET['waiver_id'] ?? 0 );
		$status        = sanitize_key( $_GET['status'] ?? 'owing' );
		$search        = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$upcoming_only = ! empty( $_GET['upcoming_only'] );

		$rows = WaiverComplianceService::get_rows( $waiver_id, [
			'status'        => 'all' === $status ? '' : $status,
			'search'        => $search,
			'upcoming_only' => $upcoming_only,
		] );

		$filename = sprintf( 'waiver-compliance-%d-%s.csv', $waiver_id, gmdate( 'Y-m-d' ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		// php://output is an in-memory response stream, not a file on disk —
		// WP_Filesystem does not apply to CSV downloads.
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		fputcsv( $out, [
			__( 'Client ID', 'gather-grove-booking' ),
			__( 'Name', 'gather-grove-booking' ),
			__( 'Email', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Why', 'gather-grove-booking' ),
			__( 'Last signed', 'gather-grove-booking' ),
			__( 'Version signed', 'gather-grove-booking' ),
			__( 'Method', 'gather-grove-booking' ),
			__( 'Bookings', 'gather-grove-booking' ),
			__( 'Dependent', 'gather-grove-booking' ),
		] );

		foreach ( $rows as $row ) {
			fputcsv( $out, [
				$row['client_id'],
				$row['name'],
				$row['email'],
				WaiverComplianceService::status_label( (string) $row['status'] ),
				WaiverComplianceService::reason_label( (string) $row['reason'] ),
				$row['signed_at'],
				$row['signed_version'],
				$row['method'],
				$row['booking_count'],
				$row['is_dependent'] ? 'yes' : 'no',
			] );
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream, not a file.
		exit;
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * @param \WP_Post[] $waivers
	 */
	private function is_active_waiver( int $waiver_id, array $waivers ): bool {
		foreach ( $waivers as $waiver ) {
			if ( (int) $waiver->ID === $waiver_id ) {
				return true;
			}
		}

		return false;
	}

	private function render_empty_state(): void {
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Waiver Compliance', 'gather-grove-booking' ); ?></h1>
			<hr class="wp-header-end">
			<div class="gg-empty-state">
				<span class="gg-empty-state__icon" aria-hidden="true">📝</span>
				<h3 class="gg-empty-state__title"><?php esc_html_e( 'No active waivers.', 'gather-grove-booking' ); ?></h3>
				<p class="gg-empty-state__description">
					<?php esc_html_e( 'Once you publish a waiver and mark it Active, this screen shows who has signed the current version and who still owes you a signature.', 'gather-grove-booking' ); ?>
				</p>
				<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=ggrove_waiver' ) ); ?>" class="button button-primary">
					<?php esc_html_e( 'Create a waiver', 'gather-grove-booking' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * The per-row paper-signature modal. Posts to the existing
	 * `gather_grove_manual_waiver_sign` handler on DocumentsAjax rather than
	 * duplicating a second writer for the same record.
	 */
	private function render_manual_sign_modal(): void {
		if ( ! current_user_can( self::CAP_ACT ) ) {
			return;
		}
		?>
		<div id="gg-waiver-manual-sign-modal" class="gg-modal" style="display:none;">
			<div class="gg-modal__content" style="max-width:460px;">
				<h2><?php esc_html_e( 'Record a paper signature', 'gather-grove-booking' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Use this when someone signed on paper or their waiver is held elsewhere. It records a signature against the current version, marked as collected manually — it does not email anyone.', 'gather-grove-booking' ); ?>
				</p>
				<p><strong id="gg-waiver-manual-sign-name"></strong></p>
				<input type="hidden" id="gg-waiver-manual-sign-client" value="0">
				<input type="hidden" id="gg-waiver-manual-sign-waiver" value="<?php echo esc_attr( (string) absint( $_GET['waiver_id'] ?? 0 ) ); ?>">
				<?php wp_nonce_field( 'gather_grove_documents_nonce', 'gg_waiver_manual_sign_nonce' ); ?>
				<p>
					<button type="button" class="button button-primary" id="gg-waiver-manual-sign-confirm">
						<?php esc_html_e( 'Record signature', 'gather-grove-booking' ); ?>
					</button>
					<button type="button" class="button" id="gg-waiver-manual-sign-cancel">
						<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
					</button>
				</p>
			</div>
		</div>
		<?php
	}

	private function set_admin_notice( string $type, string $message ): void {
		set_transient( 'gather_grove_waiver_notice_' . get_current_user_id(), [ $type, $message ], 60 );
	}

	private function render_admin_notice(): void {
		$key    = 'gather_grove_waiver_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) || count( $notice ) !== 2 ) {
			return;
		}

		delete_transient( $key );

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( (string) $notice[0] ),
			esc_html( (string) $notice[1] )
		);
	}
}
