<?php
/**
 * Booking → Reports.
 *
 * Since 1.242.0 the page draws the suite's core Reports hub, filtered to
 * Booking's sections (ADR 0018 phase 2; the sections are \GatherGrove\Booking\Reports\Sections):
 *
 *  - On a Booking-only site (no Gather Grove menu) this page IS the hub:
 *    `Hub::render( [ 'module' => 'booking' ] )`.
 *  - On a suite site the menu item stays, and opening it lands on Gather
 *    Grove → Reports, Money group (spec §11.2), so muscle memory survives
 *    and there is one page.
 *
 * Two screens stay Booking's own, as views of this page: Monthly hours
 * (`view=monthly-hours`: the per-instructor drill-down, the payroll CSV and
 * "Send this report to me now"), and the redirects that keep 1.237.0
 * member-list links (`view=members`) opening the hub's member list.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Reports\HubBridge;
use GatherGrove\Booking\Services\Reports\MonthlyInstructorReport;
use GatherGrove\Booking\Utilities\Csv;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class ReportsPage {

	/** admin-post actions for the Monthly hours view. */
	private const MONTHLY_CSV_ACTION  = 'gather_grove_monthly_hours_csv';
	private const MONTHLY_SEND_ACTION = 'gather_grove_monthly_hours_send';

	public function init(): void {
		// Monthly instructor hours (1.189.0): CSV download + "send this
		// report to me now". admin-post, so both work from a plain link/form.
		
	}

	/**
	 * `load-{page}`: before any output, send a visitor where this page now
	 * lives — the hub under Gather Grove → Reports on a suite site, or the
	 * hub's member list for a 1.237.0 member-list link.
	 */
	public function load(): void {
		if ( ! current_user_can( 'gg_view_reports' ) || ! HubBridge::available() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$request = wp_unslash( $_GET );
		$view    = sanitize_key( (string) ( $request['view'] ?? '' ) );
		$range   = self::range_args( $request );

		
		

		if ( '' !== $view ) {
			return; // Monthly hours, drawn below.
		}

		// On a suite site the hub lives under Gather Grove → Reports: Money,
		// unless the link already names a group (a link from the hub itself).
		if ( HubBridge::PAGE !== \GatherGrove\Core\Reports\Hub::page_slug() ) {
			$group = sanitize_key( (string) ( $request['group'] ?? '' ) );
			$keep  = array_intersect_key( $request, array_flip( [ 'section', 'f', 'orderby', 'order', 'paged', 'from', 'to' ] ) );
			$this->redirect( HubBridge::url( '' !== $group ? $group : 'money', $range + $keep ) );
		}
	}

	/**
	 * Redirect and stop; a seam for tests.
	 */
	private function redirect( string $url ): void {
		if ( (bool) apply_filters( 'gather_grove_booking_reports_redirect', true, $url ) ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * The 1.240.1 page's range args (range, date_from, date_to), in the
	 * hub's names (range, from, to).
	 *
	 * @param array<string, mixed> $request Query args.
	 * @return array<string, string>
	 */
	private static function range_args( array $request ): array {
		$args = [];
		if ( ! empty( $request['range'] ) ) {
			$args['range'] = sanitize_key( (string) $request['range'] );
		}
		foreach ( [ 'date_from' => 'from', 'date_to' => 'to' ] as $from => $to ) {
			if ( ! empty( $request[ $from ] ) ) {
				$args[ $to ] = sanitize_text_field( (string) $request[ $from ] );
			}
		}

		return $args;
	}

	public function render(): void {
		if ( ! current_user_can( 'gg_view_reports' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gather-grove-booking' ) );
		}

		// Monthly hours view (1.189.0) — its own screen under Reports.
		

		if ( ! HubBridge::available() ) {
			// Only reachable if an older core copy wins arbitration; Booking
			// itself ships the hub (core 0.76+).
			Ui::page_open( __( 'Reports', 'gather-grove-booking' ) );
			Ui::empty_state( __( 'Reports need the latest Gather Grove core. Update your Gather Grove plugins to see them.', 'gather-grove-booking' ), '', '', '', true );
			Ui::page_close();
			return;
		}

		\GatherGrove\Core\Reports\Hub::render( [ 'module' => 'booking' ] );
	}

	// ---------------------------------------------------------------------
	// Monthly hours view (1.189.0)
	// ---------------------------------------------------------------------
}
