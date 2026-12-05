<?php
/**
 * Gather Grove → Permissions report (rule 247 follow-up): for one optional
 * permission, who has authorized, who has not, and who has not answered.
 *
 * The list is everyone with a booking in an upcoming session (the people a
 * camera might meet this month) plus anyone who has ever answered. "Not
 * answered" is never a yes.
 *
 * @package GatherGrove\Booking\Admin\Pages
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\OptionalConsents;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class PermissionsReportPage {

	public const PAGE_SLUG = 'gg-booking-permissions-report';

	private const PER_PAGE = 50;

	/** Same audience as Waiver Compliance: the front desk's roster (rule 169). */
	public const CAP_VIEW = 'gg_manage_clients';

	/** How far ahead "upcoming" reaches. */
	private const HORIZON_DAYS = 60;

	public function render(): void {
		if ( ! current_user_can( self::CAP_VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'gather-grove-booking' ) );
		}

		$active = OptionalConsents::active();

		Ui::page_open(
			__( 'Permissions report', 'gather-grove-booking' ),
			'',
			null,
			__( 'Who has said yes, who has said no and who has not answered, for everyone booked in the next 60 days and anyone who has answered. Only "Authorized" is a yes.', 'gather-grove-booking' ),
			'gg-booking-permissions-report'
		);

		if ( [] === $active ) {
			Ui::empty_state(
				__( 'No active permissions', 'gather-grove-booking' ),
				__( 'Add one under Gather Grove → Permissions, for example "Photos and video".', 'gather-grove-booking' ),
				Ui::page_action( __( 'Add a permission', 'gather-grove-booking' ), admin_url( 'post-new.php?post_type=ggrove_opt_consent' ) )
			);
			Ui::page_close();
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$consent_id = absint( $_GET['consent_id'] ?? 0 );
		$status     = sanitize_key( wp_unslash( $_GET['status'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$ids = array_column( $active, 'id' );
		if ( ! in_array( $consent_id, $ids, true ) ) {
			$consent_id = (int) $ids[0];
		}
		if ( ! in_array( $status, [ '', OptionalConsents::AUTHORIZED, OptionalConsents::DECLINED, OptionalConsents::WITHDRAWN, OptionalConsents::UNANSWERED ], true ) ) {
			$status = '';
		}

		$people   = self::people();
		$statuses = OptionalConsents::statuses_for_clients( array_keys( $people ) );
		$counts   = [
			OptionalConsents::AUTHORIZED => 0,
			OptionalConsents::DECLINED   => 0,
			OptionalConsents::WITHDRAWN  => 0,
			OptionalConsents::UNANSWERED => 0,
		];
		$rows     = [];
		foreach ( $people as $client_id => $name ) {
			$s = $statuses[ $client_id ][ $consent_id ] ?? OptionalConsents::UNANSWERED;
			++$counts[ $s ];
			if ( '' === $status || $status === $s ) {
				$rows[] = [
					'client_id' => $client_id,
					'name'      => $name,
					'status'    => $s,
				];
			}
		}

		$base = [
			'page'       => self::PAGE_SLUG,
			'consent_id' => $consent_id,
		];

		echo '<div class="gg-booking-stats">';
		foreach ( $counts as $key => $count ) {
			Ui::stat(
				OptionalConsents::status_label( $key ),
				(string) $count,
				'',
				add_query_arg( $base + [ 'status' => $key ], admin_url( 'admin.php' ) )
			);
		}
		echo '</div>';

		Ui::card_open( '', '', '', 'gg-booking-card--table' );
		Ui::toolbar_open();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		echo '<label class="screen-reader-text" for="gg-perm-consent">' . esc_html__( 'Permission', 'gather-grove-booking' ) . '</label>';
		echo '<select id="gg-perm-consent" name="consent_id">';
		foreach ( $active as $c ) {
			echo '<option value="' . esc_attr( (string) $c['id'] ) . '"' . selected( $consent_id, $c['id'], false ) . '>' . esc_html( $c['title'] ) . '</option>';
		}
		echo '</select> ';
		echo '<label class="screen-reader-text" for="gg-perm-status">' . esc_html__( 'Answer', 'gather-grove-booking' ) . '</label>';
		echo '<select id="gg-perm-status" name="status">';
		echo '<option value="">' . esc_html__( 'All answers', 'gather-grove-booking' ) . '</option>';
		foreach ( array_keys( $counts ) as $key ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $status, $key, false ) . '>' . esc_html( OptionalConsents::status_label( $key ) ) . '</option>';
		}
		echo '</select> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'gather-grove-booking' ) . '</button>';
		echo '</form>';
		Ui::toolbar_close();

		$total = count( $rows );
		$page  = Ui::page_number();
		$rows  = array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );

		Ui::table_open( [ __( 'Name', 'gather-grove-booking' ), __( 'Answer', 'gather-grove-booking' ) ] );
		if ( [] === $rows ) {
			Ui::empty_row( __( 'Nobody matches.', 'gather-grove-booking' ), 2 );
		}
		$variant = [
			OptionalConsents::AUTHORIZED => 'confirmed',
			OptionalConsents::DECLINED   => 'cancelled',
			OptionalConsents::WITHDRAWN  => 'cancelled',
		];
		foreach ( $rows as $row ) {
			$url = add_query_arg(
				[
					'page'      => 'gg-booking-clients',
					'client_id' => $row['client_id'],
					'tab'       => 'documents',
				],
				admin_url( 'admin.php' )
			);
			echo '<tr><td class="gg-booking-table__primary"><a href="' . esc_url( $url ) . '">' . esc_html( $row['name'] ) . '</a></td><td>';
			Ui::badge( OptionalConsents::status_label( $row['status'] ), $variant[ $row['status'] ] ?? 'neutral' );
			echo '</td></tr>';
		}
		Ui::table_close();
		Ui::pager( $total, self::PER_PAGE, $page, add_query_arg( $base + [ 'status' => $status ], admin_url( 'admin.php' ) ) );
		Ui::card_close();
		Ui::page_close();
	}

	/**
	 * Everyone booked in a session that starts within the horizon, plus
	 * anyone who has ever answered a permission.
	 *
	 * @return array<int, string> client_id => name, ordered by name
	 */
	private static function people(): array {
		global $wpdb;

		$now   = gmdate( 'Y-m-d H:i:s' );
		$until = gmdate( 'Y-m-d H:i:s', time() + self::HORIZON_DAYS * DAY_IN_SECONDS );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, COALESCE( NULLIF( u.display_name, '' ), c.name ) AS name
				 FROM %i c
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE c.id IN (
				 	SELECT b.client_id FROM %i b INNER JOIN %i s ON s.id = b.session_id
				 	WHERE b.status IN ( 'confirmed', 'pending_approval' ) AND s.status = 'scheduled'
				 	  AND s.start_datetime >= %s AND s.start_datetime < %s AND b.client_id IS NOT NULL
				 	UNION
				 	SELECT a.client_id FROM %i a
				 )
				 ORDER BY name ASC
				 LIMIT 5000",
				DbTables::clients(),
				DbTables::bookings(),
				DbTables::sessions(),
				$now,
				$until,
				DbTables::opt_consent_answers()
			)
		);

		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->id ] = '' !== (string) $row->name ? (string) $row->name : __( 'Client', 'gather-grove-booking' );
		}

		return $out;
	}
}
