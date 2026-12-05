<?php
/**
 * Admin page: waiver compliance — "who still owes a signature?".
 *
 * The roster renders through Admin\Ui (stat tiles, card, toolbar,
 * purpose-built rows, badges, bulk bar, pager) since 1.159.0; the bulk
 * reminder flow, the CSV export and the paper-signature modal are unchanged.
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

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Models\WaiverReminder;
use GatherGrove\Booking\Notifications\WaiverReminderEmail;
use GatherGrove\Booking\Services\WaiverComplianceService;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Utilities\Csv;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class WaiversPage {

	private const PAGE_SLUG = 'gg-booking-waivers';

	private const PER_PAGE = 50;

	private const TABLE_ID = 'gg-booking-waiver-compliance-table';

	/**
	 * Reminder history for the rows on screen, keyed by client id (1.188.0).
	 *
	 * @var array<int, array{count:int, last:string}>
	 */
	private array $reminders = [];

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

		$total = count( $rows );
		$page  = Ui::page_number();
		$items = array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );

		// Every current filter rides on the pager + the stat-tile links.
		$filter_args = [
			'page'          => self::PAGE_SLUG,
			'waiver_id'     => $waiver_id,
			'status'        => $status,
			's'             => $search,
			'upcoming_only' => $upcoming_only ? 1 : 0,
		];
		$pager_url   = add_query_arg( $filter_args, admin_url( 'admin.php' ) );

		$version    = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
		$valid_days = get_post_meta( $waiver_id, 'gg_waiver_valid_for_days', true );

		Ui::page_open(
			__( 'Waiver Compliance', 'gather-grove-booking' ),
			'',
			null,
			__( 'Who has signed the current version of each active waiver, and who still owes you a signature.', 'gather-grove-booking' ),
			'gg-booking-waivers'
		);

		$this->render_admin_notice();
		$this->render_summary( $summary, $filter_args );

		// Headline state — version + expiry are the two levers that put people
		// on this list, so they belong on it rather than three clicks away.
		$validity = ( '' === $valid_days || null === $valid_days )
			? __( 'forever', 'gather-grove-booking' )
			: sprintf(
				/* translators: %d: number of days */
				_n( '%d day', '%d days', (int) $valid_days, 'gather-grove-booking' ),
				(int) $valid_days
			);

		Ui::card_open(
			(string) get_the_title( $waiver_id ),
			sprintf(
				/* translators: 1: waiver version string, 2: expiry description */
				__( 'Current version: %1$s · Signatures valid: %2$s', 'gather-grove-booking' ),
				'' !== $version ? $version : __( '(none set)', 'gather-grove-booking' ),
				$validity
			),
			Ui::page_action( __( 'Edit waiver', 'gather-grove-booking' ), get_edit_post_link( $waiver_id ) ?: '#' ),
			'gg-booking-card--table'
		);

		// Waiver picker + the filters that decide who is on the roster.
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';

		Ui::toolbar_open();

		if ( count( $waivers ) > 1 ) {
			printf( '<label class="screen-reader-text" for="gg-booking-waiver-filter-waiver">%s</label>', esc_html__( 'Waiver', 'gather-grove-booking' ) );
			echo '<select name="waiver_id" id="gg-booking-waiver-filter-waiver">';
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
		}

		printf( '<label class="screen-reader-text" for="gg-booking-waiver-filter-status">%s</label>', esc_html__( 'Filter by status', 'gather-grove-booking' ) );
		echo '<select name="status" id="gg-booking-waiver-filter-status">';
		foreach ( $this->status_choices() as $value => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $value ),
				selected( $status, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		printf( '<label class="screen-reader-text" for="gg-booking-waiver-search">%s</label>', esc_html__( 'Search name or email', 'gather-grove-booking' ) );
		printf(
			'<input type="search" id="gg-booking-waiver-search" name="s" value="%s" placeholder="%s">',
			esc_attr( $search ),
			esc_attr__( 'Search name or email', 'gather-grove-booking' )
		);

		echo '<label class="gg-booking-toolbar__check"><input type="checkbox" name="upcoming_only" value="1" '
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
		echo '<span class="gg-booking-toolbar__spacer"></span>';
		echo '<a href="' . esc_url( $export_url ) . '" class="button">' . esc_html__( 'Export CSV', 'gather-grove-booking' ) . '</a>';

		Ui::toolbar_close();
		echo '</form>';

		// The roster + the bulk reminder — same field names and nonce render()
		// reads: client_ids[] rows, an `action` select, gg_waiver_nonce for
		// 'gg_waiver_bulk', gg_waiver_action=confirm_reminder.
		echo '<form method="post">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		echo '<input type="hidden" name="waiver_id" value="' . esc_attr( (string) $waiver_id ) . '">';
		echo '<input type="hidden" name="gg_waiver_action" value="confirm_reminder">';
		wp_nonce_field( 'gg_waiver_bulk', 'gg_waiver_nonce' );

		$headings = [
			[ 'check' => true ],
			__( 'Client', 'gather-grove-booking' ),
			__( 'Status', 'gather-grove-booking' ),
			__( 'Why', 'gather-grove-booking' ),
			__( 'Last signed', 'gather-grove-booking' ),
			__( 'Contact', 'gather-grove-booking' ),
			__( 'Actions', 'gather-grove-booking' ),
		];

		Ui::table_open( $headings, null, self::TABLE_ID );

		if ( empty( $items ) ) {
			Ui::empty_row(
				__( 'Nobody matches this filter — which, on the "owes a signature" view, is the good outcome.', 'gather-grove-booking' ),
				count( $headings )
			);
		}

		// One ledger read for the page: who has already been chased for the
		// waiver's CURRENT version, so staff can see the automatic reminders
		// (and their own) before sending another.
		$this->reminders = WaiverReminder::summary_for(
			array_map( static fn( array $i ): int => (int) $i['client_id'], $items ),
			$waiver_id
		);

		foreach ( $items as $item ) {
			$this->render_row( $item );
		}

		Ui::table_close();

		// Only the reminder. Recording a paper signature is a per-row action —
		// it asserts that a specific person physically signed, which is not a
		// thing to do to forty rows at once.
		Ui::bulk_bar(
			[ 'email_reminder' => __( 'Email a signing link…', 'gather-grove-booking' ) ],
			'action'
		);

		Ui::pager( $total, self::PER_PAGE, $page, $pager_url );

		echo '</form>';
		Ui::card_close();

		$this->render_course_holders_owing( $waiver_id );

		$this->render_manual_sign_modal();

		Ui::page_close();

		// Select-all for the bulk checkboxes — scoped to this table's id.
		$js  = '(function(){';
		$js .= "var t=document.getElementById('" . self::TABLE_ID . "');if(!t){return;}";
		$js .= "var all=t.querySelector('.gg-booking-table__select-all');if(!all){return;}";
		$js .= "all.addEventListener('change',function(){";
		$js .= "t.querySelectorAll('.gg-booking-table__select').forEach(function(cb){cb.checked=all.checked;});";
		$js .= '});})();';

		wp_add_inline_script( 'gather-grove-admin', $js );
	}

	/**
	 * One compliance row.
	 *
	 * @param array<string, mixed> $item Compliance row.
	 */
	/**
	 * Course buyers who hold a course but never signed this studio-wide
	 * waiver (rule 245). The roster above lists people with bookings; a
	 * course-only buyer has none, so without this they were invisible here.
	 * They are also asked on My Account until they sign.
	 */
	private function render_course_holders_owing( int $waiver_id ): void {
		if ( ! WaiverService::is_studio_wide( $waiver_id ) ) {
			return;
		}

		$owing = array_values( array_filter(
			\GatherGrove\Booking\Payments\CourseCheckoutWaiver::course_holders_owing(),
			static fn( object $h ): bool => ! WaiverService::has_valid_signature( $h->client_id, $waiver_id )
		) );

		Ui::card_open(
			__( 'Course buyers who haven\'t signed', 'gather-grove-booking' ),
			__( 'People with access to a course who have not signed this waiver. Course checkout asks for it before payment; these bought before that, or somewhere it isn\'t asked (like a front-desk sale). They see a reminder on My Account until they sign.', 'gather-grove-booking' ),
			'',
			'gg-booking-card--table'
		);

		Ui::table_open( [ __( 'Client', 'gather-grove-booking' ), __( 'Email', 'gather-grove-booking' ), __( 'Course package', 'gather-grove-booking' ), __( 'Bought', 'gather-grove-booking' ) ] );
		if ( [] === $owing ) {
			Ui::empty_row( __( 'Every course buyer has signed.', 'gather-grove-booking' ), 4 );
		}
		foreach ( $owing as $holder ) {
			echo '<tr>';
			echo '<td>' . esc_html( '' !== $holder->name ? $holder->name : __( '(no name)', 'gather-grove-booking' ) ) . '</td>';
			echo '<td>' . esc_html( $holder->email ) . '</td>';
			echo '<td>' . esc_html( (string) get_the_title( $holder->package_id ) ) . '</td>';
			echo '<td>' . esc_html( '' !== $holder->purchased_at ? DateTimeHelper::wp_format( DateTimeHelper::utc_to_local( $holder->purchased_at, DateTimeHelper::get_site_timezone() ), DateTimeHelper::date_format() ) : '' ) . '</td>';
			echo '</tr>';
		}
		Ui::table_close();
		Ui::card_close();
	}

	private function render_row( array $item ): void {
		$client_id = (int) $item['client_id'];
		$name      = (string) $item['name'];
		if ( '' === $name ) {
			$name = sprintf(
				/* translators: %d: client id */
				__( 'Client #%d', 'gather-grove-booking' ),
				$client_id
			);
		}

		echo '<tr>';

		// A row with no address cannot be mailed, so it cannot be selected for
		// the one bulk action there is — better than accepting the selection
		// and silently dropping it at send time.
		if ( '' === (string) $item['email'] ) {
			echo '<td class="gg-booking-table__check"></td>';
		} else {
			Ui::row_check(
				'client_ids[]',
				$client_id,
				sprintf(
					/* translators: %s: client name */
					__( 'Select %s', 'gather-grove-booking' ),
					$name
				)
			);
		}

		echo '<td class="gg-booking-table__primary">';
		$this->client_cell( $item, $name );
		echo '</td>';

		echo '<td>';
		$this->status_badge( (string) $item['status'] );
		echo '</td>';

		echo '<td>';
		Ui::muted( WaiverComplianceService::reason_label( (string) $item['reason'] ) );
		$this->reminder_note( $client_id );
		echo '</td>';

		echo '<td>';
		$this->signed_at_cell( $item );
		echo '</td>';

		echo '<td>';
		$this->contact_cell( (string) $item['email'] );
		echo '</td>';

		echo '<td>';
		$this->row_actions( $item );
		echo '</td>';

		echo '</tr>';
	}

	/**
	 * @param array<string, mixed> $item Compliance row.
	 */
	private function client_cell( array $item, string $name ): void {
		$flags = [];
		if ( $item['is_dependent'] ) {
			$flags[] = __( 'dependent', 'gather-grove-booking' );
		}
		if ( $item['is_guest'] ) {
			$flags[] = __( 'guest', 'gather-grove-booking' );
		}

		echo '<strong>' . esc_html( $name ) . '</strong>';

		if ( ! empty( $flags ) ) {
			echo ' ';
			Ui::muted( '(' . implode( ', ', $flags ) . ')' );
		}
	}

	/**
	 * Signed is the good outcome; outdated + expired are recoverable with a
	 * re-sign; never signed is the one that blocks a booking.
	 */
	private function status_badge( string $status ): void {
		$variants = [
			WaiverComplianceService::STATUS_SIGNED   => 'success',
			WaiverComplianceService::STATUS_OUTDATED => 'warning',
			WaiverComplianceService::STATUS_EXPIRED  => 'warning',
			WaiverComplianceService::STATUS_NEVER    => 'error',
		];

		Ui::badge( WaiverComplianceService::status_label( $status ), $variants[ $status ] ?? 'neutral' );
	}

	/**
	 * @param array<string, mixed> $item Compliance row.
	 */
	private function signed_at_cell( array $item ): void {
		if ( '' === (string) $item['signed_at'] ) {
			Ui::muted( __( '—', 'gather-grove-booking' ) );

			return;
		}

		try {
			$local = DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $item['signed_at'] ),
				DateTimeHelper::get_site_timezone()
			);
			$when  = $local->format( (string) get_option( 'date_format', 'Y-m-d' ) );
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

		echo esc_html( $when );

		if ( ! empty( $meta ) ) {
			echo ' ';
			Ui::muted( implode( ' · ', $meta ) );
		}
	}

	/**
	 * "Reminded 2× · last Sep 20" — the ledger for this waiver's current
	 * version, automatic and manual together.
	 */
	private function reminder_note( int $client_id ): void {
		$history = $this->reminders[ $client_id ] ?? null;
		if ( null === $history || $history['count'] <= 0 ) {
			return;
		}

		try {
			$last = DateTimeHelper::i18n_format( DateTimeHelper::to_local(
				DateTimeHelper::from_db( $history['last'] ),
				DateTimeHelper::get_site_timezone()
			), 'M j' );
		} catch ( \Throwable ) {
			$last = substr( $history['last'], 0, 10 );
		}

		echo '<br />';
		Ui::muted(
			sprintf(
				/* translators: 1: number of reminder emails sent, 2: date of the last one */
				__( 'Reminded %1$d× · last %2$s', 'gather-grove-booking' ),
				$history['count'],
				$last
			)
		);
	}

	private function contact_cell( string $email ): void {
		if ( '' === $email ) {
			Ui::badge( __( 'No email on file', 'gather-grove-booking' ), 'error' );
			// The automatic reminder skips these people, so this list is the
			// only place they surface. Say so, rather than let staff assume
			// the daily sweep has it covered.
			echo '<br />';
			Ui::muted( __( 'Not reminded by email — collect in person or record a paper signature.', 'gather-grove-booking' ) );

			return;
		}

		echo '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>';
	}

	/**
	 * Record paper signature (opens the modal; `.gg-waiver-manual-sign` +
	 * data-client-id / data-client-name are what gather-grove-admin.js reads)
	 * and the link through to the client record.
	 *
	 * @param array<string, mixed> $item Compliance row.
	 */
	private function row_actions( array $item ): void {
		$client_url = add_query_arg(
			[ 'page' => 'gg-booking-clients', 'client_id' => (int) $item['client_id'] ],
			admin_url( 'admin.php' )
		);

		Ui::row_actions( sprintf(
			'<button type="button" class="button button-small gg-waiver-manual-sign" data-client-id="%d" data-client-name="%s">%s</button><a href="%s">%s</a>',
			(int) $item['client_id'],
			esc_attr( (string) $item['name'] ),
			esc_html__( 'Record paper signature', 'gather-grove-booking' ),
			esc_url( $client_url ),
			esc_html__( 'Open client', 'gather-grove-booking' )
		) );
	}

	/**
	 * The five-up count tiles; each links to its own status view, keeping the
	 * waiver + upcoming-only filters. Then the number that stops a studio
	 * believing a bulk reminder solved it.
	 *
	 * @param array<string, int>   $summary     From WaiverComplianceService::get_summary().
	 * @param array<string, mixed> $filter_args The current filter query args.
	 */
	private function render_summary( array $summary, array $filter_args ): void {
		$tiles = [
			[ __( 'Owes a signature', 'gather-grove-booking' ), $summary['owing'], 'owing' ],
			[ __( 'Never signed', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_NEVER ], WaiverComplianceService::STATUS_NEVER ],
			[ __( 'Outdated version', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_OUTDATED ], WaiverComplianceService::STATUS_OUTDATED ],
			[ __( 'Expired', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_EXPIRED ], WaiverComplianceService::STATUS_EXPIRED ],
			[ __( 'Signed & current', 'gather-grove-booking' ), $summary[ WaiverComplianceService::STATUS_SIGNED ], WaiverComplianceService::STATUS_SIGNED ],
		];

		echo '<div class="gg-booking-stats">';
		foreach ( $tiles as [ $label, $value, $status ] ) {
			Ui::stat(
				$label,
				number_format_i18n( (int) $value ),
				'',
				add_query_arg(
					array_merge( $filter_args, [ 'status' => $status, 's' => '' ] ),
					admin_url( 'admin.php' )
				)
			);
		}
		echo '</div>';

		if ( $summary['owing_unreachable'] > 0 ) {
			Ui::banner(
				sprintf(
					/* translators: 1: unreachable count, 2: reachable count */
					__( '%1$d of the people who owe a signature have no email address on file, so no reminder can reach them — collect those in person or record a paper signature. The other %2$d can be emailed.', 'gather-grove-booking' ),
					(int) $summary['owing_unreachable'],
					(int) $summary['owing_reachable']
				),
				'warning'
			);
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
		$back     = sprintf( '<a href="%s" class="button">%s</a>', esc_url( $back_url ), esc_html__( 'Back', 'gather-grove-booking' ) );

		Ui::page_open( __( 'Send waiver reminders', 'gather-grove-booking' ), '', null, '', 'gg-booking-waivers' );

		if ( empty( $client_ids ) ) {
			Ui::banner( __( 'No clients were selected.', 'gather-grove-booking' ), 'warning', '', $back );
			Ui::page_close();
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

		echo '<p class="gg-page-intro">' . esc_html__( 'These people will each receive one email with a link to review and sign. Nothing is sent until you confirm.', 'gather-grove-booking' ) . '</p>';

		if ( ! empty( $sendable ) ) {
			Ui::card_open( __( 'Recipients', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );
			Ui::table_open( [
				__( 'Name', 'gather-grove-booking' ),
				__( 'Email', 'gather-grove-booking' ),
			] );
			foreach ( $sendable as $client_id => $email ) {
				$name = \GatherGrove\Booking\Services\ClientService::display_name( (int) $client_id );
				echo '<tr><td class="gg-booking-table__primary"><strong>' . esc_html( $name ) . '</strong></td><td>' . esc_html( $email ) . '</td></tr>';
			}
			Ui::table_close();
			Ui::card_close();
		}

		if ( ! empty( $unsendable ) ) {
			Ui::banner(
				sprintf(
					/* translators: %d: number of clients */
					__( '%d selected client(s) will be skipped — either no email address on file, or nothing outstanding to sign.', 'gather-grove-booking' ),
					count( $unsendable )
				),
				'warning'
			);
		}

		if ( empty( $sendable ) ) {
			echo wp_kses( '<p>' . $back . '</p>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			Ui::page_close();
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
		echo '<p class="submit">';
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
		echo '</p>';
		echo '</form>';
		Ui::page_close();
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

			$ok = $mail->send();
			if ( $ok ) {
				++$sent;
			} else {
				++$failed;
			}

			// Into the same ledger the daily sweep uses: a hand-sent reminder
			// holds the automatic one off for the spacing window.
			WaiverReminder::record( $client_id, $mail->get_waiver_ids(), WaiverReminder::TRIGGER_MANUAL, $ok, $mail->get_recipient() );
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
	 * Streams the current filter as CSV through {@see Csv::stream()}.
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

		$lines = static function () use ( $rows ): \Generator {
			foreach ( $rows as $row ) {
				yield [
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
				];
			}
		};

		Csv::stream(
			sprintf( 'waiver-compliance-%d-%s.csv', $waiver_id, gmdate( 'Y-m-d' ) ),
			[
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
			],
			$lines()
		);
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
		Ui::page_open( __( 'Waiver Compliance', 'gather-grove-booking' ), '', null, '', 'gg-booking-waivers' );
		Ui::empty_state(
			__( 'No active waivers.', 'gather-grove-booking' ),
			__( 'Once you publish a waiver and mark it Active, this screen shows who has signed the current version and who still owes you a signature.', 'gather-grove-booking' ),
			sprintf(
				'<a href="%s" class="button button-primary">%s</a>',
				esc_url( admin_url( 'post-new.php?post_type=ggrove_waiver' ) ),
				esc_html__( 'Create a waiver', 'gather-grove-booking' )
			),
			'📝'
		);
		Ui::page_close();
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
			<div class="gg-modal__content gg-booking-waiver-sign-modal__content">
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

	/**
	 * The send report. Set and read in the same request (the send handler
	 * falls through to the list), so it is a section banner, not a
	 * post-redirect `.notice`.
	 */
	private function render_admin_notice(): void {
		$key    = 'gather_grove_waiver_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) || count( $notice ) !== 2 ) {
			return;
		}

		delete_transient( $key );

		Ui::banner( (string) $notice[1], 'warning' === (string) $notice[0] ? 'warning' : 'success' );
	}
}
