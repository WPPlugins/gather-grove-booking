<?php
/**
 * StatementController — the printable monthly statement (1.275.0, rule 243).
 *
 * GET /gather-grove/v1/statements/monthly?client={gg_clients.id}&month=YYYY-MM
 *
 * Writes a self-contained, print-ready HTML page; the reader saves it as a
 * PDF from the browser (the gift card's pattern, GiftCardRedeemController,
 * Rob 2026-11-06: no PDF library). Cookie-authenticated: the link carries
 * `_wpnonce` (wp_rest), so WordPress's REST cookie check applies (rule 13).
 *
 * @package GatherGrove\Booking\REST\Controllers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\MonthlyStatement;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

final class StatementController {

	private const NAMESPACE = 'gather-grove/v1';
	private const ROUTE     = '/statements/monthly';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'show' ],
				'permission_callback' => [ $this, 'permission' ],
				'args'                => [
					'client' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'month'  => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Logged in, and allowed to see this person (MonthlyStatement::can_view).
	 *
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'Please log in to download a statement.', 'gather-grove-booking' ), [ 'status' => 401 ] );
		}
		if ( ! MonthlyStatement::can_view( get_current_user_id(), (int) $request->get_param( 'client' ) ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You can only download statements for yourself and your family.', 'gather-grove-booking' ), [ 'status' => 403 ] );
		}
		return true;
	}

	/**
	 * Writes the page and stops (the REST server would JSON-encode a return).
	 *
	 * @return WP_Error|void
	 */
	public function show( WP_REST_Request $request ) {
		$data = MonthlyStatement::build( (int) $request->get_param( 'client' ), (string) $request->get_param( 'month' ) );
		if ( null === $data ) {
			return new WP_Error( 'gg_statement_invalid', __( 'That statement could not be found.', 'gather-grove-booking' ), [ 'status' => 404 ] );
		}

		$this->emit( $data );
		exit;
	}

	/**
	 * The statement link for a person and month, nonce included.
	 */
	public static function url( int $client_id, string $month ): string {
		return add_query_arg(
			[
				'client'   => $client_id,
				'month'    => rawurlencode( $month ),
				'_wpnonce' => wp_create_nonce( 'wp_rest' ),
			],
			rest_url( self::NAMESPACE . self::ROUTE )
		);
	}

	/**
	 * The REST endpoint and the fields a plain GET form must send to reach it
	 * (on plain permalinks the route rides in `?rest_route=`, which a GET form
	 * would drop from its action).
	 *
	 * @return array{action: string, hidden: array<string, string>}
	 */
	public static function form_target(): array {
		$url    = rest_url( self::NAMESPACE . self::ROUTE );
		$query  = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$hidden = [];
		if ( '' !== $query ) {
			wp_parse_str( $query, $hidden );
			$url = strtok( $url, '?' );
		}
		$hidden['_wpnonce'] = wp_create_nonce( 'wp_rest' );

		return [
			'action' => (string) $url,
			'hidden' => array_map( 'strval', $hidden ),
		];
	}

	/**
	 * Renders the print-ready statement.
	 *
	 * @param array<string, mixed> $data MonthlyStatement::build().
	 */
	public function emit( array $data ): void {
		$studio   = $data['studio'];
		$totals   = $data['totals'];
		$currency = (string) $totals['currency'];
		$styles   = \GatherGrove\Booking\Admin\Settings\EmailSettings::get_styles();
		$accent   = (string) ( $styles['button_bg_color'] ?? '#4a7c59' );
		$same     = (int) $data['holder']['id'] === (int) $data['attendee']['id'];

		wp_register_script( 'gather-grove-statement-print', false, [], GATHER_GROVE_VERSION, true );
		wp_add_inline_script(
			'gather-grove-statement-print',
			"( function () {
				var btn = document.getElementById( 'gg-print-btn' );
				if ( btn ) { btn.addEventListener( 'click', function () { window.print(); } ); }
			} )();"
		);

		status_header( 200 );
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}

		$title = sprintf(
			/* translators: 1: person's name, 2: month e.g. "October 2026", 3: studio name */
			__( 'Statement — %1$s — %2$s — %3$s', 'gather-grove-booking' ),
			$data['attendee']['name'],
			$data['month_label'],
			$studio['name']
		);
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $title ); ?></title>
	<style>
		:root { --gg-accent: <?php echo esc_html( $accent ); ?>; --gg-ink: #26241f; --gg-muted: #6b6760; --gg-line: #e2ddd2; }
		* { box-sizing: border-box; }
		body { margin: 0; padding: 24px 16px 48px; background: #efece6; color: var(--gg-ink); font: 14px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
		.gg-print-actions { max-width: 820px; margin: 0 auto 12px; display: flex; gap: 12px; align-items: center; justify-content: flex-end; }
		.gg-print-actions span { color: var(--gg-muted); font-size: 13px; }
		.gg-print-actions button { background: var(--gg-accent); color: #fff; border: 0; border-radius: 6px; padding: 10px 20px; font-size: 15px; font-weight: 600; cursor: pointer; }
		.gg-st { max-width: 820px; margin: 0 auto; background: #fff; border-radius: 10px; padding: 32px 36px; box-shadow: 0 2px 18px rgba(0,0,0,.08); }
		.gg-st__head { display: flex; justify-content: space-between; gap: 24px; border-bottom: 3px solid var(--gg-accent); padding-bottom: 16px; margin-bottom: 20px; }
		.gg-st__head img { max-height: 56px; max-width: 200px; display: block; margin-bottom: 6px; }
		.gg-st__studio { font-size: 18px; font-weight: 700; }
		.gg-st__addr { white-space: pre-line; color: var(--gg-muted); }
		.gg-st__doc { text-align: right; }
		.gg-st__doc h1 { margin: 0 0 4px; font-size: 22px; }
		.gg-st__doc p { margin: 0; color: var(--gg-muted); }
		.gg-st__people { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px; }
		.gg-st__people small, .gg-st h2 { display: block; color: var(--gg-muted); font-size: 11px; text-transform: uppercase; letter-spacing: .1em; font-weight: 600; margin: 0 0 4px; }
		.gg-st__people strong { font-size: 15px; }
		.gg-st h2 { margin: 24px 0 8px; font-size: 12px; }
		table { width: 100%; border-collapse: collapse; }
		th, td { text-align: left; padding: 7px 8px; border-bottom: 1px solid var(--gg-line); vertical-align: top; }
		th { font-size: 12px; color: var(--gg-muted); font-weight: 600; }
		td.num, th.num { text-align: right; white-space: nowrap; }
		.gg-st__classes td:nth-child(-n+2) { white-space: nowrap; }
		.gg-st__status { white-space: nowrap; font-weight: 600; }
		.gg-st__status--attended { color: #2f6b3a; }
		.gg-st__status--not_checked_in, .gg-st__status--attended_auto { color: #8a5a00; }
		.gg-st__status--no_show, .gg-st__status--late_cancel { color: #9b2c2c; }
		.gg-st__empty { color: var(--gg-muted); font-style: italic; }
		.gg-st__totals { margin-top: 20px; display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
		.gg-st__totals dl { margin: 0; display: grid; grid-template-columns: 1fr auto; gap: 4px 12px; }
		.gg-st__totals dt { color: var(--gg-muted); }
		.gg-st__totals dd { margin: 0; text-align: right; font-weight: 600; }
		.gg-st__foot { margin-top: 28px; padding-top: 12px; border-top: 1px solid var(--gg-line); color: var(--gg-muted); font-size: 12px; }
		@media (max-width: 600px) { .gg-st { padding: 20px; } .gg-st__head, .gg-st__people, .gg-st__totals { display: block; } .gg-st__doc { text-align: left; margin-top: 12px; } }
		@media print {
			@page { margin: 14mm; }
			body { background: #fff; padding: 0; font-size: 12px; }
			.gg-print-actions { display: none; }
			.gg-st { box-shadow: none; padding: 0; max-width: none; }
			.gg-st__head { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
			tr { page-break-inside: avoid; }
		}
	</style>
</head>
<body>
	<div class="gg-print-actions">
		<span><?php esc_html_e( 'Choose "Save as PDF" in the print window to keep a copy.', 'gather-grove-booking' ); ?></span>
		<button type="button" id="gg-print-btn"><?php esc_html_e( 'Print or save as PDF', 'gather-grove-booking' ); ?></button>
	</div>

	<div class="gg-st">
		<div class="gg-st__head">
			<div>
				<?php if ( '' !== $studio['logo'] ) : ?>
					<img src="<?php echo esc_url( $studio['logo'] ); ?>" alt="<?php echo esc_attr( $studio['name'] ); ?>">
				<?php endif; ?>
				<div class="gg-st__studio"><?php echo esc_html( $studio['name'] ); ?></div>
				<?php if ( '' !== $studio['address'] ) : ?>
					<div class="gg-st__addr"><?php echo esc_html( $studio['address'] ); ?></div>
				<?php endif; ?>
				<?php if ( '' !== $studio['email'] ) : ?>
					<div class="gg-st__addr"><?php echo esc_html( $studio['email'] ); ?></div>
				<?php endif; ?>
			</div>
			<div class="gg-st__doc">
				<h1><?php esc_html_e( 'Monthly statement', 'gather-grove-booking' ); ?></h1>
				<p><?php echo esc_html( $data['month_label'] ); ?></p>
			</div>
		</div>

		<div class="gg-st__people">
			<div>
				<small><?php esc_html_e( 'Attendee', 'gather-grove-booking' ); ?></small>
				<strong><?php echo esc_html( $data['attendee']['name'] ); ?></strong>
				<?php if ( $same && '' !== $data['attendee']['email'] ) : ?>
					<div><?php echo esc_html( $data['attendee']['email'] ); ?></div>
				<?php endif; ?>
			</div>
			<div>
				<small><?php esc_html_e( 'Account holder', 'gather-grove-booking' ); ?></small>
				<strong><?php echo esc_html( $data['holder']['name'] ); ?></strong>
				<?php if ( '' !== $data['holder']['email'] ) : ?>
					<div><?php echo esc_html( $data['holder']['email'] ); ?></div>
				<?php endif; ?>
			</div>
		</div>

		<h2><?php esc_html_e( 'Classes', 'gather-grove-booking' ); ?></h2>
		<?php if ( empty( $data['sessions'] ) ) : ?>
			<p class="gg-st__empty"><?php esc_html_e( 'No classes booked this month.', 'gather-grove-booking' ); ?></p>
		<?php else : ?>
			<table class="gg-st__classes">
				<thead><tr>
					<th><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Time', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Class', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Paid with', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $data['sessions'] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['date'] ); ?></td>
						<td><?php echo esc_html( $row['time'] ); ?></td>
						<td><?php echo esc_html( $row['class'] ); ?></td>
						<td><?php echo esc_html( $row['paid_with'] ); ?></td>
						<td class="gg-st__status gg-st__status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status_label'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( ! empty( $data['packs'] ) ) : ?>
			<h2><?php esc_html_e( 'Packs and memberships used', 'gather-grove-booking' ); ?></h2>
			<table>
				<thead><tr>
					<th><?php esc_html_e( 'Name', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Bought on', 'gather-grove-booking' ); ?></th>
					<th class="num"><?php esc_html_e( 'Classes this month', 'gather-grove-booking' ); ?></th>
					<th class="num"><?php esc_html_e( 'Amount paid', 'gather-grove-booking' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $data['packs'] as $pack ) : ?>
					<tr>
						<td>
							<?php echo esc_html( $pack['name'] ); ?>
							<?php if ( null !== $pack['sessions_total'] && ! $pack['is_membership'] ) : ?>
								<?php
								/* translators: %d: number of classes in the pack */
								echo esc_html( sprintf( _n( '(%d class)', '(%d classes)', (int) $pack['sessions_total'], 'gather-grove-booking' ), (int) $pack['sessions_total'] ) );
								?>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $pack['purchased'] ); ?></td>
						<td class="num"><?php echo esc_html( (string) $pack['used_here'] ); ?></td>
						<td class="num"><?php echo esc_html( CurrencyHelper::format( (float) $pack['paid'], (string) $pack['currency'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Payments and receipts this month', 'gather-grove-booking' ); ?></h2>
		<?php if ( empty( $data['payments'] ) ) : ?>
			<p class="gg-st__empty"><?php esc_html_e( 'No payments this month.', 'gather-grove-booking' ); ?></p>
		<?php else : ?>
			<table>
				<thead><tr>
					<th><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Receipt', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'For', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Method', 'gather-grove-booking' ); ?></th>
					<th class="num"><?php esc_html_e( 'Amount', 'gather-grove-booking' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $data['payments'] as $pay ) : ?>
					<tr>
						<td><?php echo esc_html( $pay['date'] ); ?></td>
						<td><?php echo esc_html( $pay['reference'] ); ?></td>
						<td><?php echo esc_html( $pay['description'] ); ?></td>
						<td><?php echo esc_html( $pay['method'] ); ?></td>
						<td class="num"><?php echo esc_html( CurrencyHelper::format( (float) $pay['amount'], (string) $pay['currency'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<div class="gg-st__totals">
			<dl>
				<dt><?php esc_html_e( 'Classes booked', 'gather-grove-booking' ); ?></dt>
				<dd><?php echo esc_html( (string) $totals['classes'] ); ?></dd>
				<?php foreach ( MonthlyStatement::status_labels() as $key => $label ) : ?>
					<?php if ( ! empty( $totals['counts'][ $key ] ) ) : ?>
						<dt><?php echo esc_html( $label ); ?></dt>
						<dd><?php echo esc_html( (string) $totals['counts'][ $key ] ); ?></dd>
					<?php endif; ?>
				<?php endforeach; ?>
			</dl>
			<dl>
				<dt><?php esc_html_e( 'Paid this month', 'gather-grove-booking' ); ?></dt>
				<dd><?php echo esc_html( CurrencyHelper::format( (float) $totals['paid'], $currency ) ); ?></dd>
				<?php if ( $totals['refunded'] > 0 ) : ?>
					<dt><?php esc_html_e( 'Refunded', 'gather-grove-booking' ); ?></dt>
					<dd>&minus;<?php echo esc_html( CurrencyHelper::format( (float) $totals['refunded'], $currency ) ); ?></dd>
					<dt><?php esc_html_e( 'Net paid', 'gather-grove-booking' ); ?></dt>
					<dd><?php echo esc_html( CurrencyHelper::format( (float) $totals['net'], $currency ) ); ?></dd>
				<?php endif; ?>
			</dl>
		</div>

		<div class="gg-st__foot">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: date and time the statement was made, 2: studio name */
					__( 'Made %1$s from the attendance and payment records of %2$s. "Attended" means the studio recorded the attendee as present; "Booked, not checked in" means the place was booked but no attendance was recorded.', 'gather-grove-booking' ),
					$data['generated_at'],
					$studio['name']
				)
			);
			?>
		</div>
	</div>
	<?php wp_print_scripts( 'gather-grove-statement-print' ); ?>
</body>
</html>
		<?php
	}
}
