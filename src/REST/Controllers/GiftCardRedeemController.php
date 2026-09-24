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
		if ( null !== $card ) {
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
				$message = __( 'Add this gift card to your account balance — you can spend it on any class or appointment at checkout.', 'gather-grove-booking' );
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
				$message = __( 'There is no remaining balance on this card. If you think this is a mistake, contact the studio.', 'gather-grove-booking' );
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
