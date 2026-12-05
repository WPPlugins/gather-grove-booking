<?php
/**
 * Gift Cards REDEEM controller (Gift Cards arc — Phase 2).
 *
 * free build). REDEEMING is deliberately UNGATED and registered unconditionally
 * still let its recipients redeem outstanding cards (Own-Your-Data). So this
 * check (mirrors the GiftCardService redeem-path comment).
 *
 * Redemption model = redeem-to-balance (decided 2026-06-22): the holder logs
 * in, submits the code, and the full remaining value is credited to their
 * studio credit balance (rule 126 BalanceService), which they then spend with
 * payment_method='balance'. All the integrity (locking, single-use, audit) is
 * in GiftCardService::redeem(); this controller is the thin web edge.
 *
 * Two routes:
 *   POST /gift-cards/redeem          — authenticated; redeems a code to balance.
 *   GET  /gift-cards/redeem-landing  — public; the email-CTA landing page that
 *                                      mirrors AuthController::verify_email()'s
 *                                      self-contained HTML pattern.
 *
 * @package GatherGrove\Booking\REST\Controllers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\GiftCard;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\GiftCardService;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Uuid;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

final class GiftCardRedeemController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		// Redeem a code to the logged-in client's balance. REST nonce is
		// automatic (rule 13); permission gate requires a logged-in user so we
		// have a gg_clients row to credit.
		register_rest_route(
			self::NAMESPACE,
			'/gift-cards/redeem',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'redeem' ],
				'permission_callback' => static fn (): bool => is_user_logged_in(),
				'args'                => [
					'code' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
					// The landing page's confirm button posts the card's uuid
					// instead of its code, so the bearer code never has to be
					// rendered into HTML (B1). Either handle is accepted.
					'card' => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		// Email-CTA landing page. Public — the link arrives by email, so the
		// recipient just clicks; login (when needed) happens from here. Renders
		// HTML, not JSON, because the consumer is a browser.
		register_rest_route(
			self::NAMESPACE,
			'/gift-cards/redeem-landing',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'redeem_landing' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'card' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		// Printable card (1.182.0). Public for the same reason as the landing:
		// the link arrives by email. Renders HTML for a browser to print.
		register_rest_route(
			self::NAMESPACE,
			'/gift-cards/print',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'print_card' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'card' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * GET /gift-cards/print?card={uuid} — the printable gift card (1.182.0,
	 * docs/gift-cards-everywhere-spec.md D12). Public, like the landing: the
	 * link travels in the gift card email and the admin list.
	 */
	public function print_card( WP_REST_Request $request ): void {
		$this->emit_print_card( (string) $request->get_param( 'card' ) );
		exit; // Renderer wrote the HTML + Content-Type header directly.
	}

	/**
	 * Resolves the handle and writes the printable card. Only a v4 uuid is a
	 * handle (no enumeration by id — B1). Unlike the redeem landing, this page
	 * DOES print the code: a printed card is useless without it. That grants
	 * nothing new — whoever holds the uuid can already redeem the card through
	 * the landing's one-click button, so the uuid is the bearer secret either
	 * way. A pending (unpaid) or void card prints nothing.
	 *
	 * @return int The HTTP status the page was rendered with.
	 */
	public function emit_print_card( string $handle ): int {
		$card = null;
		if ( Uuid::looks_like( $handle ) ) {
			$id = GiftCard::resolve_handle( $handle );
			if ( $id > 0 ) {
				$card = GiftCard::find_by_id( $id );
			}
		}
		if ( null === $card || in_array( (string) $card->status, [ GiftCard::STATUS_PENDING, GiftCard::STATUS_VOID ], true ) ) {
			return $this->render_redeem_landing( null, null === $card ? 404 : 410 );
		}
		return $this->render_print_card( $card );
	}

	/**
	 * Public URL of a card's printable page ('' without a uuid).
	 */
	public static function print_url( object $card ): string {
		if ( empty( $card->uuid ) ) {
			return '';
		}
		return add_query_arg( 'card', rawurlencode( (string) $card->uuid ), rest_url( self::NAMESPACE . '/gift-cards/print' ) );
	}

	/**
	 * Renders the self-contained, print-ready card.
	 */
	private function render_print_card( object $card ): int {
		global $wpdb;

		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$styles      = \GatherGrove\Booking\Admin\Settings\EmailSettings::get_styles();
		$accent      = (string) ( $styles['button_bg_color'] ?? '#4a7c59' );
		$logo_url    = (string) ( $styles['studio_logo_url'] ?? '' );
		$value       = CurrencyHelper::format( (float) $card->initial_value, (string) $card->currency );
		$redeem_url  = add_query_arg( 'card', rawurlencode( (string) $card->uuid ), rest_url( self::NAMESPACE . '/gift-cards/redeem-landing' ) );
		$site_host   = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		// A course gift (rule 253) is a certificate for the course: its name
		// and picture instead of an amount, and the QR opens the course
		// checkout with the code (through the landing, which redirects).
		$is_course    = GiftCard::is_course_gift( $card );
		$course_title = $is_course ? GiftCardService::course_gift_title( $card ) : '';
		$course_image = $is_course ? GiftCardService::course_gift_image( $card ) : '';

		$from = '';
		if ( ! empty( $card->purchaser_client_id ) ) {
			$from = (string) $wpdb->get_var( $wpdb->prepare(
				'SELECT name FROM %i WHERE id = %d LIMIT 1',
				DbTables::clients(),
				(int) $card->purchaser_client_id
			) );
		}
		$to      = (string) ( $card->recipient_name ?? '' );
		$message = (string) ( $card->gift_message ?? '' );

		status_header( 200 );
		wp_register_script( 'gather-grove-qrcode', GATHER_GROVE_PLUGIN_URL . 'assets/js/vendor/qrcode.js', [], '1.4.4', true );
		wp_add_inline_script(
			'gather-grove-qrcode',
			"( function () {
				var btn = document.getElementById( 'gg-print-btn' );
				if ( btn ) { btn.addEventListener( 'click', function () { window.print(); } ); }
				var el = document.getElementById( 'gg-gift-qr' );
				if ( ! el || typeof window.qrcode !== 'function' ) { return; }
				var qr = window.qrcode( 0, 'M' );
				qr.addData( el.getAttribute( 'data-url' ) );
				qr.make();
				el.innerHTML = qr.createSvgTag( { cellSize: 4, margin: 2, scalable: true } );
			} )();"
		);
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
		}
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $is_course ? sprintf( /* translators: 1: course name, 2: studio name */ __( 'Gift certificate: %1$s — %2$s', 'gather-grove-booking' ), $course_title, $studio_name ) : sprintf( /* translators: %s: studio name */ __( 'Gift card — %s', 'gather-grove-booking' ), $studio_name ) ); ?></title>
	<style>
		:root { --gg-accent: <?php echo esc_html( $accent ); ?>; --gg-ink: #26241f; --gg-muted: #6b6760; --gg-paper: #fffdf8; }
		* { box-sizing: border-box; }
		body { margin: 0; padding: 24px 16px 48px; background: #efece6; color: var(--gg-ink); font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
		.gg-print-actions { max-width: 720px; margin: 0 auto 16px; display: flex; gap: 12px; justify-content: flex-end; }
		.gg-print-actions button { background: var(--gg-accent); color: #fff; border: 0; border-radius: 6px; padding: 10px 20px; font-size: 15px; font-weight: 600; cursor: pointer; }
		.gg-print-note { max-width: 720px; margin: 0 auto 12px; padding: 10px 14px; border-radius: 8px; background: #fff4d6; }
		.gg-gift { max-width: 720px; margin: 0 auto; background: var(--gg-paper); border-radius: 14px; overflow: hidden; box-shadow: 0 2px 18px rgba(0,0,0,.08); }
		.gg-gift__band { background: var(--gg-accent); color: #fff; padding: 22px 28px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
		.gg-gift__band img { max-height: 48px; max-width: 180px; background: #fff; border-radius: 6px; padding: 4px 8px; }
		.gg-gift__studio { font-size: 20px; font-weight: 700; }
		.gg-gift__label { font-size: 12px; letter-spacing: .14em; text-transform: uppercase; opacity: .9; }
		.gg-gift__value { font-size: 44px; font-weight: 800; line-height: 1; }
		.gg-gift__body { padding: 24px 28px; display: grid; grid-template-columns: 1fr auto; gap: 24px; align-items: start; }
		.gg-gift__names p { margin: 0 0 6px; }
		.gg-gift__names span { color: var(--gg-muted); font-size: 13px; text-transform: uppercase; letter-spacing: .08em; margin-right: 6px; }
		.gg-gift__message { font-style: italic; margin: 12px 0 0; padding-left: 12px; border-left: 3px solid var(--gg-accent); }
		.gg-gift__code { margin-top: 18px; border: 2px dashed var(--gg-accent); border-radius: 8px; padding: 12px 16px; text-align: center; }
		.gg-gift__code small { display: block; color: var(--gg-muted); font-size: 12px; text-transform: uppercase; letter-spacing: .1em; }
		.gg-gift__code strong { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 24px; letter-spacing: .08em; word-break: break-all; }
		.gg-gift__qr { text-align: center; font-size: 12px; color: var(--gg-muted); }
		.gg-gift__qr svg, .gg-gift__qr img { width: 140px; height: 140px; display: block; margin: 0 auto 6px; }
		.gg-gift__how { border-top: 1px solid #e7e2d8; padding: 18px 28px 24px; }
		.gg-gift__how h2 { font-size: 15px; margin: 0 0 8px; }
		.gg-gift__how ol { margin: 0; padding-left: 20px; }
		.gg-gift__how li { margin-bottom: 4px; }
		.gg-gift--course .gg-gift__value { font-size: 30px; line-height: 1.15; text-align: right; max-width: 60%; }
		.gg-gift__image { display: block; width: 100%; max-height: 260px; object-fit: cover; }
		@media (max-width: 560px) {
			.gg-gift__body { grid-template-columns: 1fr; }
			.gg-gift__value { font-size: 34px; }
		}
		@media print {
			@page { margin: 12mm; }
			body { background: #fff; padding: 0; }
			.gg-print-actions, .gg-print-note { display: none; }
			.gg-gift { box-shadow: none; border: 1px solid #d8d2c6; }
			.gg-gift__band { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
		}
	</style>
</head>
<body>
	<?php if ( GiftCard::STATUS_ACTIVE !== (string) $card->status ) : ?>
		<p class="gg-print-note"><?php echo esc_html( $is_course ? __( 'This gift has already been used.', 'gather-grove-booking' ) : __( 'This gift card has already been added to an account — there is nothing left to redeem.', 'gather-grove-booking' ) ); ?></p>
	<?php endif; ?>
	<div class="gg-print-actions">
		<button type="button" id="gg-print-btn"><?php echo esc_html( $is_course ? __( 'Print this gift certificate', 'gather-grove-booking' ) : __( 'Print this gift card', 'gather-grove-booking' ) ); ?></button>
	</div>

	<div class="gg-gift<?php echo $is_course ? ' gg-gift--course' : ''; ?>">
		<div class="gg-gift__band">
			<div>
				<?php if ( '' !== $logo_url ) : ?>
					<img src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr( $studio_name ); ?>">
				<?php else : ?>
					<div class="gg-gift__studio"><?php echo esc_html( $studio_name ); ?></div>
				<?php endif; ?>
				<div class="gg-gift__label"><?php echo esc_html( $is_course ? __( 'Gift certificate', 'gather-grove-booking' ) : __( 'Gift card', 'gather-grove-booking' ) ); ?></div>
			</div>
			<div class="gg-gift__value"><?php echo esc_html( $is_course ? $course_title : $value ); ?></div>
		</div>
		<?php if ( '' !== $course_image ) : ?>
			<img class="gg-gift__image" src="<?php echo esc_url( $course_image ); ?>" alt="">
		<?php endif; ?>

		<div class="gg-gift__body">
			<div>
				<div class="gg-gift__names">
					<?php if ( '' !== $to ) : ?>
						<p><span><?php esc_html_e( 'To', 'gather-grove-booking' ); ?></span><?php echo esc_html( $to ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $from ) : ?>
						<p><span><?php esc_html_e( 'From', 'gather-grove-booking' ); ?></span><?php echo esc_html( $from ); ?></p>
					<?php endif; ?>
				</div>
				<?php if ( '' !== $message ) : ?>
					<p class="gg-gift__message">&ldquo;<?php echo esc_html( $message ); ?>&rdquo;</p>
				<?php endif; ?>
				<div class="gg-gift__code">
					<small><?php echo esc_html( $is_course ? __( 'Your code', 'gather-grove-booking' ) : __( 'Gift card code', 'gather-grove-booking' ) ); ?></small>
					<strong><?php echo esc_html( (string) $card->code ); ?></strong>
				</div>
			</div>
			<div class="gg-gift__qr">
				<div id="gg-gift-qr" data-url="<?php echo esc_url( $redeem_url ); ?>"></div>
				<?php echo esc_html( $is_course ? __( 'Scan to start your course', 'gather-grove-booking' ) : __( 'Scan to add it to your account', 'gather-grove-booking' ) ); ?>
			</div>
		</div>

		<?php if ( $is_course ) : ?>
		<div class="gg-gift__how">
			<h2><?php esc_html_e( 'How to start your course', 'gather-grove-booking' ); ?></h2>
			<ol>
				<li><?php esc_html_e( 'Scan the code above, or go to the course on our website and choose to sign up.', 'gather-grove-booking' ); ?></li>
				<li><?php esc_html_e( 'Type your code into the "Gift card or promo code" box. The course is already paid for.', 'gather-grove-booking' ); ?></li>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: the course name, 2: the studio's website address */
							__( '%1$s is yours whenever you are ready to begin, at %2$s.', 'gather-grove-booking' ),
							$course_title,
							$site_host
						)
					);
					?>
				</li>
			</ol>
		</div>
		<?php else : ?>
		<div class="gg-gift__how">
			<h2><?php esc_html_e( 'How to use your gift card', 'gather-grove-booking' ); ?></h2>
			<ol>
				<li><?php esc_html_e( 'Scan the code above — or log in (or create a free account) on our website.', 'gather-grove-booking' ); ?></li>
				<li><?php esc_html_e( 'Add the card to your account, or type the code into the "Gift card or promo code" box when you check out.', 'gather-grove-booking' ); ?></li>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: the studio's website address */
							__( 'The value becomes studio credit and applies automatically to classes, class packs, memberships and courses at %s.', 'gather-grove-booking' ),
							$site_host
						)
					);
					?>
				</li>
			</ol>
		</div>
		<?php endif; ?>
	</div>

	<?php wp_print_scripts( 'gather-grove-qrcode' ); ?>
</body>
</html>
		<?php
		return 200;
	}

	/**
	 * POST /gift-cards/redeem — credit the card's remaining value to the
	 * logged-in client's studio balance. All side-effecting logic + locking is
	 * in GiftCardService::redeem(); WP_Errors carry user-facing messages.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function redeem( WP_REST_Request $request ) {
		$code = trim( (string) $request->get_param( 'code' ) );
		if ( '' === $code ) {
			$code = self::code_for_uuid( (string) $request->get_param( 'card' ) );
		}
		if ( '' === $code ) {
			return new WP_Error(
				'gg_gift_card_code_required',
				__( 'Please enter a gift card code.', 'gather-grove-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Ten attempts a minute per account. The code space (~2^60) makes a
		// brute force impractical; this is defence in depth, the same shape
		// as /promo/validate.
		$rl_key   = 'gather_grove_gc_redeem_rl_' . get_current_user_id();
		$attempts = (int) get_transient( $rl_key );
		if ( $attempts >= 10 ) {
			return new WP_Error(
				'gg_gift_card_rate_limited',
				__( 'Too many attempts. Please wait a moment and try again.', 'gather-grove-booking' ),
				[ 'status' => 429 ]
			);
		}
		set_transient( $rl_key, $attempts + 1, MINUTE_IN_SECONDS );

		$client_id = ClientService::get_or_create( get_current_user_id() );

		$result = GiftCardService::redeem( $code, $client_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$amount = (float) $result['amount'];

		return rest_ensure_response( [
			'status'                => 'ok',
			'amount'                => $amount,
			'amount_formatted'      => CurrencyHelper::format( $amount ),
			'new_balance'           => (float) $result['new_balance'],
			'new_balance_formatted' => CurrencyHelper::format( (float) $result['new_balance'] ),
			'message'               => sprintf(
				/* translators: %s: formatted currency amount, e.g. $50.00 */
				__( '%s was added to your account balance.', 'gather-grove-booking' ),
				CurrencyHelper::format( $amount )
			),
		] );
	}

	/**
	 * GET /gift-cards/redeem-landing?card={uuid}
	 *
	 * Resolves the uuid to a card and renders a self-contained HTML landing
	 * (mirrors AuthController::verify_email()). States:
	 *   - invalid / not found / not active / already redeemed → message only.
	 *   - valid + NOT logged in → "log in to add $X" + login button (returns here).
	 *   - valid + logged in     → card value + a one-click redeem button wired
	 *                             to POST /gift-cards/redeem via inline fetch.
	 */
	public function redeem_landing( WP_REST_Request $request ): void {
		$this->emit_redeem_landing( (string) $request->get_param( 'card' ) );
		exit; // Renderer wrote the HTML + Content-Type header directly.
	}

	/**
	 * Resolves the handle and writes the landing HTML. Split from the route
	 * callback (which must exit) so the resolution + status can be asserted.
	 *
	 * Only a v4 uuid is a valid handle. The route is public and the page
	 * reveals the card's value, so a numeric id would make every card on the
	 * install enumerable by walking ?card=1..N (B1). A non-uuid handle is a
	 * 404 before any lookup — it never reaches the database.
	 *
	 * @return int The HTTP status the page was rendered with.
	 */
	public function emit_redeem_landing( string $handle ): int {
		if ( ! Uuid::looks_like( $handle ) ) {
			return $this->render_redeem_landing( null, 404 );
		}

		$card = null;
		$id   = GiftCard::resolve_handle( $handle );
		if ( $id > 0 ) {
			$card = GiftCard::find_by_id( $id );
		}

		// A course gift (rule 253) is opened at its course's checkout, with
		// the code filled in — it never becomes credit.
		if ( GiftCard::is_course_gift( $card ) && GiftCard::STATUS_ACTIVE === (string) $card->status ) {
			$url = GiftCardService::course_gift_url( $card );
			if ( '' !== $url ) {
				wp_safe_redirect( $url );
				return 302;
			}
		}

		return $this->render_redeem_landing( $card );
	}

	/**
	 * Resolves a landing-page uuid to the card's code (server-side only —
	 * the code is the bearer secret and must never round-trip through HTML).
	 * Returns '' for anything that is not a uuid or does not match a row.
	 */
	private static function code_for_uuid( string $uuid ): string {
		$uuid = trim( $uuid );
		if ( ! Uuid::looks_like( $uuid ) ) {
			return '';
		}
		$id = GiftCard::resolve_handle( $uuid );
		if ( $id <= 0 ) {
			return '';
		}
		$card = GiftCard::find_by_id( $id );

		return null !== $card ? (string) $card->code : '';
	}

	/**
	 * Renders the self-contained redeem landing page.
	 *
	 * @param object|null $card         The resolved gg_gift_cards row, or null
	 *                                  when the uuid didn't match.
	 * @param int|null    $force_status Status to send instead of the derived
	 *                                  200/410 (the 404 for a malformed handle).
	 * @return int The HTTP status sent.
	 */
	private function render_redeem_landing( ?object $card, ?int $force_status = null ): int {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );
		$home_url    = home_url( '/' );
		$account_url = (string) SettingsManager::get( 'general.my_account_page_url', '' );

		// Determine the state. validate() re-checks active / not expired /
		// balance > 0 from the row's current status, so we reuse it as the
		// single rule set rather than re-deriving here.
		$state   = 'invalid';
		$balance = 0.0;
		if ( GiftCard::is_course_gift( $card ) ) {
			// Reaching here means it is not openable (used, void, pending) or
			// there is no course checkout to open it at.
			$state = GiftCard::STATUS_REDEEMED === (string) $card->status ? 'redeemed' : 'invalid';
		} elseif ( null !== $card ) {
			$validation = GiftCardService::validate( (string) $card->code );
			if ( is_wp_error( $validation ) ) {
				// 'redeemed' / 'empty' read as "already redeemed"; everything
				// else as a generic invalid link.
				$state = in_array( $validation->get_error_code(), [ 'gg_gift_card_empty' ], true )
					? 'redeemed'
					: 'invalid';
			} else {
				$state   = is_user_logged_in() ? 'redeemable' : 'login';
				$balance = (float) $validation['balance'];
			}
		}

		$is_ok      = in_array( $state, [ 'redeemable', 'login' ], true );
		$accent     = $is_ok ? '#4a7c59' : '#b32d2e';
		$page_title = __( 'Redeem your gift card — Gather Grove', 'gather-grove-booking' );

		switch ( $state ) {
			case 'redeemable':
				$badge   = __( 'Gift card', 'gather-grove-booking' );
				$banner  = sprintf(
					/* translators: %s: formatted gift card value, e.g. $50.00 */
					__( 'Redeem your %s gift card', 'gather-grove-booking' ),
					CurrencyHelper::format( $balance )
				);
				$message = __( 'Add this gift card to your studio credit — it applies automatically at checkout on classes, packs, memberships, courses and appointments.', 'gather-grove-booking' );
				break;

			case 'login':
				$badge   = __( 'Gift card', 'gather-grove-booking' );
				$banner  = sprintf(
					/* translators: %s: formatted gift card value, e.g. $50.00 */
					__( "You've received a %s gift card", 'gather-grove-booking' ),
					CurrencyHelper::format( $balance )
				);
				$message = __( 'Log in (or create your free account) to add this gift card to your balance.', 'gather-grove-booking' );
				break;

			case 'redeemed':
				$badge   = __( 'Already redeemed', 'gather-grove-booking' );
				$banner  = __( 'This gift card has been redeemed', 'gather-grove-booking' );
				$message = sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'There is no remaining balance on this card. If you think this is a mistake, contact %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) );
				break;

			default:
				$badge   = __( 'Invalid link', 'gather-grove-booking' );
				$banner  = __( "We couldn't find that gift card", 'gather-grove-booking' );
				$message = __( "This redeem link isn't valid. It may have been mistyped, or the card may not be active yet. Contact the studio if you need help.", 'gather-grove-booking' );
				break;
		}

		// Login button returns the recipient to this same landing once
		// authenticated, so the page re-renders in the 'redeemable' state.
		// Rebuild from rest_url + the card uuid (robust on subdirectory installs)
		// rather than reflecting the raw request URI.
		$self_url   = ( null !== $card && ! empty( $card->uuid ) )
			? add_query_arg( 'card', rawurlencode( (string) $card->uuid ), rest_url( self::NAMESPACE . '/gift-cards/redeem-landing' ) )
			: home_url( '/' );
		$login_page = (string) SettingsManager::get( 'general.login_page_url', '' );
		$login_url  = '' !== $login_page
			? add_query_arg( 'redirect_to', rawurlencode( $self_url ), $login_page )
			: wp_login_url( $self_url );

		$status = $force_status ?? ( $is_ok ? 200 : 410 );
		status_header( $status );
		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		if ( 'redeemable' === $state ) {
			wp_register_script(
				'gather-grove-redeem-landing',
				GATHER_GROVE_PLUGIN_URL . 'assets/js/gather-grove-redeem-landing.js',
				[ Nonce::HANDLE ],
				GATHER_GROVE_VERSION,
				true
			);
			wp_localize_script(
				'gather-grove-redeem-landing',
				'gatherGroveRedeemLanding',
				[
					'redeemUrl' => esc_url_raw( rest_url( self::NAMESPACE . '/gift-cards/redeem' ) ),
					'nonce'     => Nonce::for_output(),
					'i18n'      => [
						'redeeming'  => __( 'Redeeming…', 'gather-grove-booking' ),
						'redeemed'   => __( 'Gift card redeemed!', 'gather-grove-booking' ),
						'newBalance' => __( 'Your new account balance is ', 'gather-grove-booking' ),
					],
				]
			);
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
		}
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $page_title ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body style="--gg-color-accent: <?php echo esc_attr( $accent ); ?>;">
	<div class="gg-card">
		<span class="gg-badge"><?php echo esc_html( $badge ); ?></span>
		<h1 class="gg-booking-h1"><?php echo esc_html( $banner ); ?></h1>
		<p class="gg-booking-msg" id="gg-redeem-msg"><?php echo esc_html( $message ); ?></p>

		<?php if ( 'redeemable' === $state ) : ?>
			<p id="gg-redeem-actions">
				<button type="button" class="gg-booking-btn" id="gg-redeem-confirm"
					data-card="<?php echo esc_attr( (string) $card->uuid ); ?>">
					<?php
					printf(
						/* translators: %s: formatted gift card value, e.g. $50.00 */
						esc_html__( 'Add %s to my balance', 'gather-grove-booking' ),
						esc_html( CurrencyHelper::format( $balance ) )
					);
					?>
				</button>
				<a class="gg-booking-btn gg-booking-btn--secondary" href="<?php echo esc_url( '' !== $account_url ? $account_url : $home_url ); ?>">
					<?php esc_html_e( 'Go to my account', 'gather-grove-booking' ); ?>
				</a>
			</p>
			<?php wp_print_scripts( 'gather-grove-redeem-landing' ); ?>
		<?php elseif ( 'login' === $state ) : ?>
			<p>
				<a class="gg-booking-btn" href="<?php echo esc_url( $login_url ); ?>">
					<?php esc_html_e( 'Log in to redeem', 'gather-grove-booking' ); ?>
				</a>
			</p>
		<?php else : ?>
			<p>
				<a class="gg-booking-btn" href="<?php echo esc_url( $home_url ); ?>">
					<?php esc_html_e( 'Back to site', 'gather-grove-booking' ); ?>
				</a>
			</p>
		<?php endif; ?>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
		return $status;
	}
}
