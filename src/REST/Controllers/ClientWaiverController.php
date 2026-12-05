<?php
/**
 * Signing page for a waiver reminder sent to an existing client.
 *
 *   GET  /gather-grove/v1/client-waiver/{uuid|id}?token=… → HTML page
 *        listing every active waiver the client still owes, with a sign form.
 *   POST same route → records the signature(s) and re-renders as signed.
 *
 * (Not `/clients/{uuid}/waiver` — see register_routes() for why the route
 * deliberately stays off the `/clients/` prefix. Build links with
 * {@see self::signing_url()}, never by hand.)
 *
 * The client-scoped sibling of {@see GuestWaiverController}, which is bound
 * to one guest seat on one booking and therefore cannot carry a reminder to
 * somebody who simply never signed.
 *
 * ⚠⚠ THE LINK IS NOT A CREDENTIAL FOR AN ACCOUNT HOLDER. `WaiversController`
 * is explicit that knowing an address must never be enough to attach a legal
 * record to someone's account, and that guest signing tokens are short-lived
 * precisely so a leaked one is dead on arrival. A reminder link, by contrast,
 * has to survive sitting in an inbox for a week. Reconciling those two facts
 * is the whole design of this controller:
 *
 *   - The token identifies WHICH client the page is about. That is all it
 *     does. It is never treated as proof of who is holding the link.
 *   - When the client row has a WP user behind it, the page REFUSES to sign
 *     and asks for a login instead — and then only accepts a session
 *     belonging to that same user. An account holder's signature is only ever
 *     written from their own session, exactly as before.
 *   - Only a client with NO usable account — a household dependent, or a
 *     guest row (`is_guest = 1`) whose owner has never logged in — can sign
 *     straight from the link. That is the same trade `GuestWaiverController`
 *     and the guest checkout already make, and for the same people.
 *
 * So the reminder widens who can be *reached*, not who can be *impersonated*.
 *
 * @package GatherGrove\Booking\REST\Controllers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\REST\Controllers;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\WaiverComplianceService;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Utilities\Logger;

final class ClientWaiverController {

	private const NAMESPACE = 'gather-grove/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			// Deliberately NOT `/clients/{id}/waiver`: the public-route
			// allow-list matches on prefix, so hanging this off `/clients/`
			// would extend anonymous-nonce forgiveness across the whole of
			// ClientsController, which is authenticated for good reason.
			'/client-waiver/(?P<id>[\w-]+)',
			[
				// GET renders the page (email link click); POST is the page's
				// own form submit. Both authenticate inside the callback —
				// there is no login for a dependent or a guest.
				'methods'             => 'GET, POST',
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id'    => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'token' => [
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Mints the link token. Bound to the client row's id + created_at and
	 * namespaced so it cannot collide with the guest-seat or approval tokens
	 * for the same numbers (rule 63).
	 *
	 * `$household` is {@see self::household_binding()} for the row: who may
	 * act for this client right now. '' (a client in no household) keeps the
	 * original id + created_at token, so those links are unchanged.
	 */
	public static function generate_token( int $client_id, string $created_at, string $household = '' ): string {
		$subject = $client_id . '|' . $created_at;
		if ( '' !== $household ) {
			$subject .= '|household:' . $household;
		}

		return wp_hash( $subject . '|client-waiver' );
	}

	/**
	 * The current token for a client row, or '' when the row does not exist.
	 * The only way to mint one for a link — never call generate_token() with
	 * the row's columns yourself, or the household binding is lost.
	 */
	public static function token_for_client( int $client_id ): string {
		$client = $client_id > 0 ? self::find_client( $client_id ) : null;
		if ( null === $client ) {
			return '';
		}

		return self::generate_token( (int) $client->id, (string) $client->created_at, self::household_binding( $client ) );
	}

	public static function verify_token( int $client_id, string $supplied ): bool {
		if ( $client_id <= 0 || '' === $supplied ) {
			return false;
		}

		$expected = self::token_for_client( $client_id );

		return '' !== $expected && hash_equals( $expected, $supplied );
	}

	/**
	 * Who may act for this client today: their household payer, the
	 * household's managers, and the client's own standing in the household
	 * (see household_standing()). Folded into the token so that a link handed
	 * to a payer or manager stops working once that relationship ends — a
	 * manager revoked or unlinked, the client moved out of the household, or
	 * a supported adult withdrawing their consent to be booked for.
	 *
	 * 🚨 The token is a permanent, login-less credential (a dependent signs
	 * waivers and files form entries from it). Without this binding a revoked
	 * manager kept a working link to the child for good. Any change to the
	 * set rotates every link for the household's members, including ones the
	 * payer still holds; they get a fresh one from their next reminder or the
	 * portal.
	 */
	private static function household_binding( object $client ): string {
		global $wpdb;

		$parent_id = (int) ( $client->household_parent_id ?? 0 );
		if ( $parent_id <= 0 ) {
			return '';
		}

		$managers = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE household_parent_id = %d AND household_manager = 1 ORDER BY id',
					DbTables::clients(),
					$parent_id
				)
			)
		);

		return $parent_id . ':' . implode( ',', $managers ) . ':' . self::household_standing( $client );
	}

	/**
	 * The client's own side of the household relationship, in the same terms
	 * ClientService::manageable_client_ids() decides it: a dependent (no
	 * login), a supported adult (consented, §12), a manager, a child with
	 * their own login (under 18 by the birthday on file), or an adult. Any
	 * move between these changes whether a payer or manager may act for the
	 * client, so it has to rotate the token too — most of all a supported
	 * adult turning support off, which is the adult withdrawing consent.
	 */
	private static function household_standing( object $client ): string {
		if ( empty( $client->user_id ) ) {
			return 'dependent';
		}
		if ( 1 === (int) ( $client->household_supported ?? 0 ) ) {
			return 'supported';
		}
		if ( 1 === (int) ( $client->household_manager ?? 0 ) ) {
			return 'manager';
		}
		if ( ClientService::is_minor_by_birthday( (string) ( $client->date_of_birth ?? '' ) ) ) {
			return 'child';
		}

		return 'adult';
	}

	/**
	 * Builds the signing URL for a client row. Returns '' when the client
	 * cannot be resolved, so callers never mail a broken link.
	 */
	public static function signing_url( int $client_id ): string {
		$client = self::find_client( $client_id );
		if ( null === $client ) {
			return '';
		}

		$handle = ! empty( $client->uuid ) ? rawurlencode( (string) $client->uuid ) : (string) $client->id;
		$token  = self::generate_token( (int) $client->id, (string) $client->created_at, self::household_binding( $client ) );

		return rest_url( sprintf( 'gather-grove/v1/client-waiver/%s?token=%s', $handle, rawurlencode( $token ) ) );
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$client = self::resolve_handle( (string) $request->get_param( 'id' ) );
		$token  = (string) $request->get_param( 'token' );

		if ( null === $client || ! self::verify_token( (int) $client->id, $token ) ) {
			$this->render_page(
				'error',
				sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'This signing link is not valid. Please contact %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
				[],
				''
			);
			exit;
		}

		$client_id   = (int) $client->id;
		$account_id  = (int) ( $client->user_id ?? 0 );
		$client_name = (string) ( $client->name ?? '' );
		$signing_url = self::signing_url( $client_id );

		// The account-holder branch. The link says who the page is about; it
		// does not say who is reading it, and for somebody with a login that
		// distinction is the whole protection.
		//
		// A GUEST account (`is_guest = 1` — created by a checkout or a walk-in,
		// never logged into, password never set) is treated like the no-account
		// case (1.188.0). The guest rails already let that row be reached from a
		// typed email; a link that arrived in its inbox is stronger proof than
		// that, and asking someone to "log in" to an account they never knew
		// they had is what made reminders to walk-ins a dead end. The flag flips
		// to 0 on first login (rule 77), after which the login rule applies.
		$is_guest_account = 1 === (int) ( $client->is_guest ?? 0 );

		if ( $account_id > 0 && ! $is_guest_account && get_current_user_id() !== $account_id ) {
			$this->render_page(
				'login',
				is_user_logged_in()
					? __( 'You are signed in as somebody else. Please switch accounts to sign this waiver.', 'gather-grove-booking' )
					: __( 'You have an account with us, so please log in to sign — it keeps your signature attached to the right person.', 'gather-grove-booking' ),
				[],
				'',
				wp_login_url( $signing_url )
			);
			exit;
		}

		if ( 'POST' === $request->get_method() ) {
			$this->record_signatures( $client_id );
		}

		$still_owed = WaiverComplianceService::waivers_owed_by( $client_id );

		if ( empty( $still_owed ) ) {
			$this->render_page(
				'signed',
				$client_name
					? sprintf(
						/* translators: %s: client name */
						__( 'All set, %s — your waiver is signed. See you in class!', 'gather-grove-booking' ),
						$client_name
					)
					: __( 'All set — your waiver is signed. See you in class!', 'gather-grove-booking' ),
				[],
				''
			);
			exit;
		}

		$waivers = [];
		foreach ( $still_owed as $waiver_id ) {
			$display = WaiverService::get_waiver_for_display( (int) $waiver_id );
			if ( null !== $display ) {
				// Address the form at THIS client, so the submission names the
				// person the reminder was sent about — on a family site that is
				// usually a dependent who has no login and could not be resolved
				// any other way.
				$display['form_url'] = $display['form_backed']
					? WaiverService::signing_url_for( (int) $waiver_id, $client_id )
					: '';

				$waivers[] = $display;
			}
		}

		$this->render_page(
			'form',
			$client_name
				? sprintf(
					/* translators: %s: client name */
					__( 'Hi %s — please review and sign the waiver below before your next class.', 'gather-grove-booking' ),
					$client_name
				)
				: __( 'Hi! Please review and sign the waiver below before your next class.', 'gather-grove-booking' ),
			$waivers,
			$signing_url
		);
		exit;
	}

	/**
	 * Signs every waiver the client currently owes. Delegates to
	 * WaiverService::sign(), which re-validates the waiver is active and the
	 * version is current before writing (rule 73) — so a waiver revised
	 * between the email going out and the link being clicked records the
	 * version actually shown on the page, or nothing at all.
	 */
	private function record_signatures( int $client_id ): void {
		// The form-backed skip and the version re-validation both live in the
		// service, so this page and any other signing surface cannot drift apart
		// about what a plain agree-and-sign control is allowed to record.
		$signed = WaiverService::sign_all_owed(
			$client_id,
			isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : ''
		);

		if ( $signed > 0 ) {
			Logger::info( 'Waiver(s) signed via reminder link', [
				'client_id' => $client_id,
				'signed'    => $signed,
			] );
		}
	}

	/**
	 * Resolves a uuid (rule 143) or numeric id to a client row.
	 */
	private static function resolve_handle( string $handle ): ?object {
		global $wpdb;

		$handle = trim( $handle );
		if ( '' === $handle ) {
			return null;
		}

		if ( ctype_digit( $handle ) ) {
			return self::find_client( (int) $handle );
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, uuid, user_id, is_guest, name, created_at FROM %i WHERE uuid = %s LIMIT 1",
				DbTables::clients(),
				$handle
			)
		);

		return $row ?: null;
	}

	private static function find_client( int $client_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, uuid, user_id, is_guest, name, created_at, household_parent_id, household_manager, household_supported, date_of_birth FROM %i WHERE id = %d LIMIT 1",
				DbTables::clients(),
				$client_id
			)
		);

		return $row ?: null;
	}

	/**
	 * Renders the self-contained signing page (mirrors GuestWaiverController —
	 * no theme, no login chrome).
	 *
	 * @param string $state     'form' | 'signed' | 'error' | 'login'
	 * @param string $message   Lead message.
	 * @param array<int, array{title:string, content:string, version:string}> $waivers
	 * @param string $post_url  Form action URL (form state only).
	 * @param string $login_url Login URL (login state only).
	 */
	private function render_page( string $state, string $message, array $waivers, string $post_url, string $login_url = '' ): void {
		$studio_name = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_name', get_bloginfo( 'name' ) );

		status_header( 'error' === $state ? 403 : 200 );

		$accent = 'error' === $state ? '#b32d2e' : '#4a7c59';

		switch ( $state ) {
			case 'form':
				$banner = __( 'Sign your waiver', 'gather-grove-booking' );
				break;
			case 'signed':
				$banner = __( 'Waiver signed', 'gather-grove-booking' );
				break;
			case 'login':
				$banner = __( 'Please log in to sign', 'gather-grove-booking' );
				break;
			default:
				$banner = __( 'Link not valid', 'gather-grove-booking' );
		}

		wp_enqueue_style( 'gather-grove-confirmation', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-confirmation.css', [], GATHER_GROVE_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $banner . ' — ' . $studio_name ); ?></title>
	<?php wp_print_styles( 'gather-grove-confirmation' ); ?>
</head>
<body style="--gg-color-accent: <?php echo esc_attr( $accent ); ?>;">
	<div class="gg-card gg-card--waiver">
		<span class="gg-badge"><?php esc_html_e( 'Waiver', 'gather-grove-booking' ); ?></span>
		<h1 class="gg-booking-h1"><?php echo esc_html( $banner ); ?></h1>
		<p class="gg-booking-msg"><?php echo esc_html( $message ); ?></p>

		<?php if ( 'login' === $state && '' !== $login_url ) : ?>
			<p>
				<a class="gg-booking-btn" href="<?php echo esc_url( $login_url ); ?>">
					<?php esc_html_e( 'Log in to sign', 'gather-grove-booking' ); ?>
				</a>
			</p>
		<?php endif; ?>

		<?php
		if ( 'form' === $state ) :
			// Split the two kinds. A form-backed waiver is completed on its own
			// page and must never appear inside the agree-and-sign block — see
			// record_signatures(), which skips them for the same reason.
			$inline_waivers = [];
			$linked_waivers = [];
			foreach ( $waivers as $waiver ) {
				if ( ! empty( $waiver['form_backed'] ) ) {
					// A form waiver is NEVER in the agree block, link or not
					// (#307): with no form page configured it is completed at
					// checkout instead, and says so below.
					$linked_waivers[] = $waiver;
				} else {
					$inline_waivers[] = $waiver;
				}
			}
			?>

			<?php if ( ! empty( $linked_waivers ) ) : ?>
				<div class="gg-waiver-forms">
					<?php foreach ( $linked_waivers as $waiver ) : ?>
						<div class="gg-waiver-doc">
							<h3><?php echo esc_html( (string) $waiver['title'] ); ?></h3>
							<?php echo wp_kses_post( (string) $waiver['content'] ); ?>
							<p>
								<?php if ( '' !== (string) ( $waiver['form_url'] ?? '' ) ) : ?>
									<a class="gg-booking-btn" href="<?php echo esc_url( (string) $waiver['form_url'] ); ?>">
										<?php esc_html_e( 'Review & Sign', 'gather-grove-booking' ); ?>
									</a>
								<?php else : ?>
									<?php esc_html_e( 'This one is completed as a short form the next time you book.', 'gather-grove-booking' ); ?>
								<?php endif; ?>
							</p>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $inline_waivers ) ) : ?>
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
					<?php
					// ⚠ 1.91.0's lesson, applied to a plain form POST. Core's
					// rest_cookie_check_errors() treats an ABSENT nonce as an
					// anonymous request but rejects a PRESENT-and-invalid one — so
					// a dependent with no login must send none at all, while an
					// account holder (who reached this form via the login branch,
					// and therefore carries a login cookie) MUST send one or their
					// own submit 403s as "Cookie check failed".
					if ( is_user_logged_in() ) {
						wp_nonce_field( 'wp_rest', '_wpnonce', false );
					}
					?>
					<?php foreach ( $inline_waivers as $waiver ) : ?>
						<div class="gg-waiver-doc">
							<h3><?php echo esc_html( (string) $waiver['title'] ); ?></h3>
							<?php echo wp_kses_post( (string) $waiver['content'] ); ?>
						</div>
					<?php endforeach; ?>

					<label class="gg-waiver-agree">
						<input type="checkbox" required>
						<span><?php esc_html_e( 'I have read, understood, and agree to the waiver(s) above, and I am signing on my own behalf.', 'gather-grove-booking' ); ?></span>
					</label>

					<p>
						<button type="submit" class="gg-booking-btn">
							<?php esc_html_e( 'Sign waiver', 'gather-grove-booking' ); ?>
						</button>
					</p>
				</form>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<p class="gg-booking-footer"><?php echo esc_html( $studio_name ); ?> &middot; <?php echo esc_html( gmdate( 'Y' ) ); ?></p>
</body>
</html>
		<?php
	}
}
