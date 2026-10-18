<?php
/**
 * `[gather_grove_waiver]` — a page where anyone can sign the studio's waiver
 * ahead of time, with no booking involved (1.188.0).
 *
 * Usage:
 *   [gather_grove_waiver]              the studio-wide waiver(s)
 *   [gather_grove_waiver id="123"]     a specific waiver
 *   [gather_grove_waiver id="123,456"] several
 *
 * Signed in: shows where the viewer (and, on a family account, each household
 * member they manage) stands — "✓ You're all set, signed <date>, valid until
 * <date>" — and a signing form for whoever still owes one.
 * Signed out: name + email (+ phone when the studio requires one), the waiver
 * text, an agree box. See {@see WaiverSignAhead} for the identity rules.
 *
 * Server-rendered and posted back to the same page, no JavaScript: the page is
 * most useful as a link in an email or a QR code at the front desk, and a
 * plain form works on every phone that can open it. The POST is handled once
 * on template_redirect — never inside the shortcode callback, because page
 * builders and SEO plugins run `the_content` more than once per request.
 *
 * Spam posture matches the other public forms: per-IP rate limit, honeypot,
 * signed render stamp ({@see SubmissionStamp}). Logged-in submits carry a
 * nonce; logged-out ones deliberately do not, because a page cache would
 * serve a stale nonce and refuse every visitor (the SubmissionStamp docblock).
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Services\WaiverSignAhead;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\RateLimiter;
use GatherGrove\Booking\Utilities\SubmissionStamp;

final class WaiverSignAheadShortcode {

	public const SHORTCODE = 'gather_grove_waiver';

	private const NONCE_ACTION = 'gather_grove_waiver_sign_ahead';

	private const STYLE_HANDLE = 'gather-grove-waiver-sign';

	/**
	 * This request's submission outcome, set by maybe_handle_post() and read
	 * by every render of the shortcode on the page.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $outcome = null;

	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, [ $this, 'render_shortcode' ] );
		add_action( 'template_redirect', [ $this, 'maybe_handle_post' ], 5 );
	}

	/** Test seam: forget the stored outcome between simulated requests. */
	public static function reset(): void {
		self::$outcome = null;
	}

	// -----------------------------------------------------------------------
	// Submission
	// -----------------------------------------------------------------------

	public function maybe_handle_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below for logged-in users; see class docblock for logged-out.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['gg_waiver_sign_ahead'] ) ) {
			return;
		}

		if ( RateLimiter::exceeded( 'waiver_sign_ahead', 10, 600 ) ) {
			self::$outcome = self::error( __( 'Too many attempts. Please wait a few minutes and try again.', 'gather-grove-booking' ) );
			return;
		}

		if ( is_user_logged_in() ) {
			$nonce = isset( $_POST['_gg_waiver_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_gg_waiver_nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
				self::$outcome = self::error( __( 'This page expired. Please reload it and try again.', 'gather-grove-booking' ) );
				return;
			}
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- see above.
		$fields = [
			'waiver_ids'    => isset( $_POST['gg_waiver_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_waiver_ids'] ) ) : '',
			'agree'         => ! empty( $_POST['gg_waiver_agree'] ),
			'honeypot'      => isset( $_POST['gg_waiver_website'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_waiver_website'] ) ) : '',
			'stamp'         => isset( $_POST['gg_waiver_stamp'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_waiver_stamp'] ) ) : '',
			'name'          => isset( $_POST['gg_waiver_name'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_waiver_name'] ) ) : '',
			'email'         => isset( $_POST['gg_waiver_email'] ) ? sanitize_email( wp_unslash( $_POST['gg_waiver_email'] ) ) : '',
			'phone'         => isset( $_POST['gg_waiver_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_waiver_phone'] ) ) : '',
			'for_client_id' => isset( $_POST['gg_waiver_for'] ) ? absint( $_POST['gg_waiver_for'] ) : 0,
		];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		self::$outcome = self::handle_submission( $fields, get_current_user_id() );
	}

	/**
	 * Everything after the request plumbing — public so it can be tested
	 * without faking a page request.
	 *
	 * @param array<string, mixed> $fields Sanitized form fields.
	 * @return array<string, mixed> {ok, message, result?, client_id?, is_new?}
	 */
	public static function handle_submission( array $fields, int $user_id ): array {
		if ( '' !== (string) ( $fields['honeypot'] ?? '' ) ) {
			return self::error( __( 'We could not record your signature. Please try again.', 'gather-grove-booking' ) );
		}

		$elapsed = SubmissionStamp::elapsed( (string) ( $fields['stamp'] ?? '' ) );
		if ( null !== $elapsed && $elapsed < SubmissionStamp::MIN_SECONDS ) {
			return self::error( __( 'Please take a moment to read the waiver before signing.', 'gather-grove-booking' ) );
		}

		if ( empty( $fields['agree'] ) ) {
			return self::error( __( 'Please tick the box to confirm you have read and agree to the waiver.', 'gather-grove-booking' ) );
		}

		$waiver_ids = WaiverSignAhead::resolve_waiver_ids( (string) ( $fields['waiver_ids'] ?? '' ) );
		if ( [] === $waiver_ids ) {
			return self::error( __( 'There is no waiver to sign right now.', 'gather-grove-booking' ) );
		}

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

		$result = $user_id > 0
			? WaiverSignAhead::sign_as_user( $user_id, $waiver_ids, (int) ( $fields['for_client_id'] ?? 0 ), $ip )
			: WaiverSignAhead::sign_as_visitor(
				(string) ( $fields['name'] ?? '' ),
				(string) ( $fields['email'] ?? '' ),
				(string) ( $fields['phone'] ?? '' ),
				$waiver_ids,
				$ip
			);

		if ( is_wp_error( $result ) ) {
			return self::error( $result->get_error_message(), $result->get_error_code() );
		}

		if ( [] !== $result['failed'] ) {
			return self::error(
				__( 'We could not record your signature — the waiver may have just been updated. Please reload the page and sign again.', 'gather-grove-booking' ),
				'gg_sign_failed',
				$result
			);
		}

		return [
			'ok'      => true,
			'message' => '',
			'result'  => $result,
		];
	}

	/**
	 * @param array<string, mixed>|null $result
	 * @return array<string, mixed>
	 */
	private static function error( string $message, string $code = 'gg_waiver_error', ?array $result = null ): array {
		return [
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
			'result'  => $result,
		];
	}

	// -----------------------------------------------------------------------
	// Render
	// -----------------------------------------------------------------------

	/**
	 * @param array<string, string>|string $atts
	 */
	public function render_shortcode( $atts = [] ): string {
		$atts       = shortcode_atts( [ 'id' => '' ], is_array( $atts ) ? $atts : [], self::SHORTCODE );
		$waiver_ids = WaiverSignAhead::resolve_waiver_ids( (string) $atts['id'] );

		if ( [] === $waiver_ids ) {
			// Tell staff why the page is empty; tell visitors nothing.
			return current_user_can( 'gg_manage_bookings' )
				? '<p class="gg-waiver-sign-ahead__notice">' . esc_html__( 'No active waiver to show. Choose a studio-wide waiver under Settings → General → Waivers, or name one with [gather_grove_waiver id="123"].', 'gather-grove-booking' ) . '</p>'
				: '';
		}

		$this->enqueue_styles();

		$outcome = self::$outcome;

		ob_start();
		echo '<div class="gg-waiver-sign-ahead">';

		if ( is_array( $outcome ) && ! $outcome['ok'] ) {
			echo '<p class="gg-waiver-sign-ahead__notice gg-waiver-sign-ahead__notice--error" role="alert">' . esc_html( (string) $outcome['message'] ) . '</p>';
			if ( 'gg_login_required' === ( $outcome['code'] ?? '' ) ) {
				echo '<p><a class="gg-booking-btn gg-booking-btn--primary" href="' . esc_url( wp_login_url( (string) get_permalink() ) ) . '">' . esc_html__( 'Log in to sign', 'gather-grove-booking' ) . '</a></p>';
			}
		}

		if ( is_user_logged_in() ) {
			$this->render_member( $waiver_ids, $outcome );
		} else {
			$this->render_visitor( $waiver_ids, $outcome );
		}

		echo '</div>';

		return (string) ob_get_clean();
	}

	/**
	 * @param int[]                     $waiver_ids
	 * @param array<string, mixed>|null $outcome
	 */
	private function render_member( array $waiver_ids, ?array $outcome ): void {
		$client_id = ClientService::find_by_user_id( get_current_user_id() );

		// Everyone the viewer can sign for: themselves, then (family accounts)
		// the household members they manage — the picker's one reader.
		$people = [
			[
				'client_id' => $client_id,
				'name'      => __( 'You', 'gather-grove-booking' ),
			],
		];
		if ( $client_id > 0 && ClientService::household_enabled() ) {
			foreach ( ClientService::bookable_members( $client_id ) as $member ) {
				$people[] = [
					'client_id' => (int) $member['client_id'],
					'name'      => '' !== $member['name'] ? $member['name'] : __( 'Household member', 'gather-grove-booking' ),
				];
			}
		}

		$owing = [];
		foreach ( $people as $person ) {
			if ( ! $this->all_set( (int) $person['client_id'], $waiver_ids ) ) {
				$owing[] = $person;
			}
		}

		if ( is_array( $outcome ) && $outcome['ok'] ) {
			echo '<p class="gg-waiver-sign-ahead__notice gg-waiver-sign-ahead__notice--success" role="status">' . esc_html__( 'Thank you — your signature is recorded.', 'gather-grove-booking' ) . '</p>';
			$this->render_form_links( (array) ( $outcome['result']['forms'] ?? [] ) );
		}

		// Where everyone stands. Headings only when there is more than one
		// person to tell apart, as on the portal's Waivers tab.
		$show_names = count( $people ) > 1;
		foreach ( $people as $person ) {
			$this->render_status( (int) $person['client_id'], $waiver_ids, $show_names ? (string) $person['name'] : '' );
		}

		if ( [] === $owing ) {
			return;
		}

		$this->form_open( $waiver_ids );
		wp_nonce_field( self::NONCE_ACTION, '_gg_waiver_nonce', false );

		if ( count( $owing ) > 1 || (int) $owing[0]['client_id'] !== $client_id ) {
			echo '<p class="gg-waiver-sign-ahead__field"><label for="gg_waiver_for">' . esc_html__( 'Signing for', 'gather-grove-booking' ) . '</label>';
			echo '<select id="gg_waiver_for" name="gg_waiver_for">';
			foreach ( $owing as $person ) {
				printf(
					'<option value="%d">%s</option>',
					(int) $person['client_id'],
					esc_html( (string) $person['name'] )
				);
			}
			echo '</select></p>';
		}

		$this->render_waiver_texts( $waiver_ids, $client_id );
		$this->form_close( __( 'I have read, understood, and agree to the waiver(s) above.', 'gather-grove-booking' ) );
	}

	/**
	 * @param int[]                     $waiver_ids
	 * @param array<string, mixed>|null $outcome
	 */
	private function render_visitor( array $waiver_ids, ?array $outcome ): void {
		if ( is_array( $outcome ) && $outcome['ok'] ) {
			$result    = (array) $outcome['result'];
			$client_id = (int) ( $result['client_id'] ?? 0 );

			echo '<p class="gg-waiver-sign-ahead__notice gg-waiver-sign-ahead__notice--success" role="status">';
			if ( [] !== (array) ( $result['signed'] ?? [] ) ) {
				echo esc_html__( '✓ You\'re all set — thank you. Your signature is on file, so there is nothing to sign when you book.', 'gather-grove-booking' );
			} else {
				// Nothing new was signed: a current signature was already on
				// file for this email. Dates are deliberately NOT shown to a
				// logged-out visitor — typing an address must not reveal
				// another person's history.
				echo esc_html__( '✓ You\'re all set — there is already a current signature on file for this email address.', 'gather-grove-booking' );
			}
			echo '</p>';

			if ( [] !== (array) ( $result['signed'] ?? [] ) ) {
				$this->render_status( $client_id, array_map( 'intval', (array) $result['signed'] ), '' );
			}
			$this->render_form_links( (array) ( $result['forms'] ?? [] ) );

			return;
		}

		echo '<p class="gg-waiver-sign-ahead__intro">'
			. esc_html__( 'Sign now and you are ready for class — nothing to sign when you book or arrive.', 'gather-grove-booking' )
			. ' <a href="' . esc_url( wp_login_url( (string) get_permalink() ) ) . '">' . esc_html__( 'Have an account? Log in', 'gather-grove-booking' ) . '</a>'
			. '</p>';

		$this->form_open( $waiver_ids );

		$phone_required = ClientService::phone_required();

		$this->text_field( 'gg_waiver_name', __( 'Full name', 'gather-grove-booking' ), 'text', 'name', true );
		$this->text_field( 'gg_waiver_email', __( 'Email', 'gather-grove-booking' ), 'email', 'email', true );
		$this->text_field(
			'gg_waiver_phone',
			$phone_required ? __( 'Phone', 'gather-grove-booking' ) : __( 'Phone (optional)', 'gather-grove-booking' ),
			'tel',
			'tel',
			$phone_required
		);

		$this->render_waiver_texts( $waiver_ids, 0 );
		$this->form_close( __( 'I have read, understood, and agree to the waiver(s) above, and I am signing on my own behalf.', 'gather-grove-booking' ) );
	}

	/**
	 * "✓ Liability Waiver — signed Sep 24, 2026, valid until Sep 24, 2027"
	 * per waiver, or "Not signed yet" / "Needs re-signing".
	 *
	 * @param int[] $waiver_ids
	 */
	private function render_status( int $client_id, array $waiver_ids, string $heading ): void {
		$all_set = $client_id > 0 && $this->all_set( $client_id, $waiver_ids );

		echo '<div class="gg-waiver-sign-ahead__status">';
		if ( '' !== $heading ) {
			echo '<h3 class="gg-waiver-sign-ahead__person">' . esc_html( $heading ) . '</h3>';
		}
		if ( $all_set ) {
			echo '<p class="gg-waiver-sign-ahead__all-set">' . esc_html__( '✓ You\'re all set', 'gather-grove-booking' ) . '</p>';
		}

		echo '<ul class="gg-waiver-sign-ahead__list">';
		foreach ( $waiver_ids as $waiver_id ) {
			$status = WaiverService::signature_status( $client_id, (int) $waiver_id );
			$title  = get_the_title( (int) $waiver_id );

			if ( $status['valid'] ) {
				$line = '' !== $status['valid_until']
					? sprintf(
						/* translators: 1: waiver title, 2: date signed, 3: date the signature expires */
						__( '✓ %1$s — signed %2$s, valid until %3$s', 'gather-grove-booking' ),
						$title,
						$this->format_date( $status['signed_at'] ),
						$this->format_date( $status['valid_until'] )
					)
					: sprintf(
						/* translators: 1: waiver title, 2: date signed */
						__( '✓ %1$s — signed %2$s, no expiry', 'gather-grove-booking' ),
						$title,
						$this->format_date( $status['signed_at'] )
					);
				echo '<li class="gg-waiver-sign-ahead__item gg-waiver-sign-ahead__item--signed">' . esc_html( $line ) . '</li>';
			} else {
				$line = sprintf(
					/* translators: 1: waiver title, 2: "not signed yet" or "needs re-signing" */
					__( '%1$s — %2$s', 'gather-grove-booking' ),
					$title,
					'' !== $status['signed_at']
						? __( 'needs re-signing', 'gather-grove-booking' )
						: __( 'not signed yet', 'gather-grove-booking' )
				);
				echo '<li class="gg-waiver-sign-ahead__item gg-waiver-sign-ahead__item--owed">' . esc_html( $line ) . '</li>';
			}
		}
		echo '</ul></div>';
	}

	/**
	 * @param int[] $waiver_ids
	 */
	private function all_set( int $client_id, array $waiver_ids ): bool {
		if ( $client_id <= 0 ) {
			return false;
		}

		foreach ( $waiver_ids as $waiver_id ) {
			if ( ! WaiverService::has_valid_signature( $client_id, (int) $waiver_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The agreement text. Rendered with wpautop + kses rather than
	 * `the_content`: this runs INSIDE the page's own content pass, and page
	 * builders hook `the_content` to render the current page — applying it to
	 * a second post from within a shortcode invites the builder to render the
	 * page again inside itself.
	 *
	 * @param int[] $waiver_ids
	 */
	private function render_waiver_texts( array $waiver_ids, int $client_id ): void {
		foreach ( $waiver_ids as $waiver_id ) {
			$post = get_post( (int) $waiver_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			echo '<section class="gg-waiver-sign-ahead__waiver">';
			echo '<h3 class="gg-waiver-sign-ahead__title">' . esc_html( get_the_title( $post ) ) . '</h3>';
			echo '<div class="gg-waiver-sign-ahead__text" tabindex="0">' . wp_kses_post( wpautop( (string) $post->post_content ) ) . '</div>';

			// A form-backed waiver is completed as a form, never by the agree
			// box below (WaiverService::sign_all_owed() explains why).
			if ( WaiverService::delegates_to_form( (int) $waiver_id ) ) {
				$url = $client_id > 0 && WaiverService::may_receive_form_link( $client_id )
					? WaiverService::signing_url_for( (int) $waiver_id, $client_id )
					: '';
				echo '<p class="gg-waiver-sign-ahead__form-note">';
				if ( '' !== $url ) {
					echo '<a class="gg-booking-btn gg-booking-btn--secondary" href="' . esc_url( $url ) . '">' . esc_html__( 'Review & Sign', 'gather-grove-booking' ) . '</a>';
				} else {
					echo esc_html__( 'This one is completed as a short form — the link appears once you submit.', 'gather-grove-booking' );
				}
				echo '</p>';
			}
			echo '</section>';
		}
	}

	/**
	 * @param array<int, string> $forms waiver_id => form URL
	 */
	private function render_form_links( array $forms ): void {
		foreach ( $forms as $waiver_id => $url ) {
			if ( '' === (string) $url ) {
				// No link for this visitor (#307: a typed email never earns a
				// per-client link) — the form is completed at checkout instead.
				printf(
					'<p class="gg-waiver-sign-ahead__form-note">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: waiver title */
							__( '%s is completed as a short form when you book.', 'gather-grove-booking' ),
							get_the_title( (int) $waiver_id )
						)
					)
				);
				continue;
			}
			printf(
				'<p class="gg-waiver-sign-ahead__form-note">%s <a class="gg-booking-btn gg-booking-btn--secondary" href="%s">%s</a></p>',
				esc_html(
					sprintf(
						/* translators: %s: waiver title */
						__( '%s is completed as a form:', 'gather-grove-booking' ),
						get_the_title( (int) $waiver_id )
					)
				),
				esc_url( (string) $url ),
				esc_html__( 'Review & Sign', 'gather-grove-booking' )
			);
		}
	}

	/**
	 * @param int[] $waiver_ids
	 */
	private function form_open( array $waiver_ids ): void {
		echo '<form class="gg-waiver-sign-ahead__form" method="post" action="">';
		echo '<input type="hidden" name="gg_waiver_sign_ahead" value="1" />';
		echo '<input type="hidden" name="gg_waiver_ids" value="' . esc_attr( implode( ',', array_map( 'intval', $waiver_ids ) ) ) . '" />';
		echo '<input type="hidden" name="gg_waiver_stamp" value="' . esc_attr( SubmissionStamp::issue() ) . '" />';
		// Honeypot — off-screen, humans leave it empty.
		echo '<p class="gg-booking-hp gg-waiver-sign-ahead__hp" aria-hidden="true"><label>' . esc_html__( 'Website', 'gather-grove-booking' )
			. ' <input type="text" name="gg_waiver_website" value="" tabindex="-1" autocomplete="off" /></label></p>';
	}

	private function form_close( string $agree_label ): void {
		echo '<label class="gg-waiver-sign-ahead__agree"><input type="checkbox" name="gg_waiver_agree" value="1" required /> <span>' . esc_html( $agree_label ) . '</span></label>';
		echo '<p><button type="submit" class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'Sign waiver', 'gather-grove-booking' ) . '</button></p>';
		echo '</form>';
	}

	private function text_field( string $name, string $label, string $type, string $autocomplete, bool $required ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- re-filling the visitor's own input after a failed submit.
		$value = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';

		printf(
			'<p class="gg-waiver-sign-ahead__field"><label for="%1$s">%2$s</label><input type="%3$s" id="%1$s" name="%1$s" value="%4$s" autocomplete="%5$s"%6$s /></p>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $value ),
			esc_attr( $autocomplete ),
			$required ? ' required' : ''
		);
	}

	private function format_date( string $utc ): string {
		if ( '' === $utc ) {
			return '';
		}

		try {
			return DateTimeHelper::to_local( DateTimeHelper::from_db( $utc ), DateTimeHelper::get_site_timezone() )
				->format( (string) SettingsManager::get( 'general.date_format', 'F j, Y' ) );
		} catch ( \Throwable ) {
			return substr( $utc, 0, 10 );
		}
	}

	/**
	 * Booking's stylesheet (buttons, honeypot, tokens),
	 * plus a few layout rules for this page. Enqueued from the render, so on
	 * most pages WordPress prints it in the footer — the Frontend footer
	 * injectors exist for exactly that case.
	 */
	private function enqueue_styles(): void {
		// Registered by Frontend\Assets whether or not Elementor is active
		// (before 1.252.0 only Elementor registered it, so a site without
		// Elementor got this page unstyled).
		\GatherGrove\Booking\Frontend\Assets::register_styles();
		wp_enqueue_style( 'gather-grove-booking' );
		$deps = [ 'gather-grove-booking' ];

		if ( wp_style_is( self::STYLE_HANDLE, 'enqueued' ) ) {
			return;
		}

		wp_register_style( self::STYLE_HANDLE, false, $deps, GATHER_GROVE_VERSION );
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_add_inline_style( self::STYLE_HANDLE, self::css() );
	}

	private static function css(): string {
		return '.gg-waiver-sign-ahead{max-width:720px}'
			. '.gg-waiver-sign-ahead__notice{padding:10px 14px;border-radius:6px;border:1px solid var(--gg-color-border);background:var(--gg-color-surface-raised)}'
			. '.gg-waiver-sign-ahead__notice--error{border-color:var(--gg-color-error);color:var(--gg-color-error)}'
			. '.gg-waiver-sign-ahead__notice--success,.gg-waiver-sign-ahead__all-set{color:var(--gg-color-success);font-weight:600}'
			. '.gg-waiver-sign-ahead__list{list-style:none;margin:0 0 16px;padding:0}'
			. '.gg-waiver-sign-ahead__item{padding:4px 0}'
			. '.gg-waiver-sign-ahead__item--owed{color:var(--gg-color-warning)}'
			. '.gg-waiver-sign-ahead__field{display:flex;flex-direction:column;gap:4px;margin:0 0 12px}'
			. '.gg-waiver-sign-ahead__field input,.gg-waiver-sign-ahead__field select{max-width:100%;font-size:16px}'
			. '.gg-waiver-sign-ahead__text{max-height:360px;overflow:auto;padding:12px 16px;border:1px solid var(--gg-color-border);border-radius:6px;margin-bottom:12px}'
			. '.gg-waiver-sign-ahead__agree{display:flex;gap:8px;align-items:flex-start;margin:12px 0}'
			. '.gg-waiver-sign-ahead__hp{position:absolute!important;left:-9999px!important;width:1px;height:1px;overflow:hidden}';
	}
}
