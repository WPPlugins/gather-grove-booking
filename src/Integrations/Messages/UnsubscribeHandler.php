<?php
/**
 * The unsubscribe page for Booking's marketing email when nobody else
 * answers it (rule 180, G5 — "working with or without Pulse").
 *
 * Two links reach here:
 *
 *   - core's `Consent\UnsubscribeLink` (`?gg_unsub=<user>&gg_unsub_token=…`),
 *     the link a member with a WP account gets. Pulse's UnsubscribePage
 *     answers it at `template_redirect` priority 10 and exits; this handler
 *     runs at 20, so it only ever answers when Pulse is inactive (or Pulse's
 *     own core floor is not met). Outcome: core's `Consent::opt_out()` —
 *     the same fact Pulse writes — plus Booking's own flag.
 *   - Booking's guest link (`?gg_booking_unsub=<client>&gg_booking_unsub_token=…`)
 *     for a client with no WP account: Booking's flag on every client row
 *     with that address.
 *
 * Rules (the same as Pulse's page, for the same reasons):
 *   - A bare GET never changes anything — mail scanners prefetch links. It
 *     shows a one-button form that POSTs back to the same signed URL.
 *   - A POST acts at once: that is the RFC 8058 one-click request a mail
 *     client makes from the `List-Unsubscribe-Post` header, with no human.
 *   - A bad token shows the same neutral page and changes nothing.
 *   - The link never expires.
 *
 * @package GatherGrove\Booking\Integrations\Messages
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Messages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Notifications\MarketingMail;
use GatherGrove\Booking\Services\MarketingConsent;

final class UnsubscribeHandler {

	/** After Pulse's page (10), so Pulse answers core's link when it is active. */
	public const PRIORITY = 20;

	/** Core's query vars (Consent\UnsubscribeLink), as literals: the class may be absent. */
	private const VAR_MEMBER = 'gg_unsub';
	private const VAR_TOKEN  = 'gg_unsub_token';

	private static bool $hooked = false;

	private function __construct() {
	}

	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'template_redirect', [ self::class, 'maybe_handle' ], self::PRIORITY );
	}

	/**
	 * Takes over an unsubscribe request and exits; returns otherwise.
	 */
	public static function maybe_handle(): void {
		$page = self::handle_request();
		if ( null === $page ) {
			return;
		}
		nocache_headers();
		wp_die(
			wp_kses( $page['body'], self::allowed_html() ),
			esc_html( $page['title'] ),
			[ 'response' => 200 ]
		);
	}

	/**
	 * The tags the page body uses.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return [
			'h1'     => [],
			'p'      => [],
			'form'   => [ 'method' => true, 'action' => true ],
			'button' => [ 'type' => true ],
		];
	}

	/**
	 * Applies (on POST) and returns the page (`title`, escaped `body`), or
	 * null when the request is not an unsubscribe. Separate from
	 * maybe_handle() (which exits) so it can be tested.
	 *
	 * @return array{title:string, body:string}|null
	 */
	public static function handle_request(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- the signed token IS the authentication; the link is clicked from an email days later.
		$user_id   = isset( $_GET[ self::VAR_MEMBER ] ) ? (int) $_GET[ self::VAR_MEMBER ] : 0;
		$client_id = isset( $_GET[ MarketingMail::VAR_CLIENT ] ) ? (int) $_GET[ MarketingMail::VAR_CLIENT ] : 0;

		if ( $user_id > 0 ) {
			$token = isset( $_GET[ self::VAR_TOKEN ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::VAR_TOKEN ] ) ) : '';
			if ( '' === $token || ! class_exists( MarketingMail::LINK ) ) {
				return null;
			}
			$link  = MarketingMail::LINK;
			$valid = (bool) $link::verify( $user_id, $token );
			return self::respond(
				$valid,
				static fn(): bool => MarketingConsent::opt_out_user( $user_id, 'unsubscribe_link:booking' )
			);
		}

		if ( $client_id > 0 ) {
			$token = isset( $_GET[ MarketingMail::VAR_CLIENT_TOKEN ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ MarketingMail::VAR_CLIENT_TOKEN ] ) ) : '';
			if ( '' === $token ) {
				return null;
			}
			return self::respond(
				MarketingMail::verify_guest( $client_id, $token ),
				static fn(): bool => MarketingConsent::opt_out_client( $client_id, 'unsubscribe_link:booking_guest' )
			);
		}
		// phpcs:enable

		return null;
	}

	/**
	 * GET asks, POST acts; an invalid token changes nothing.
	 *
	 * @param callable(): bool $apply
	 * @return array{title:string, body:string}
	 */
	private static function respond( bool $valid, callable $apply ): array {
		if ( ! $valid ) {
			return self::render(
				__( 'Unsubscribe', 'gather-grove-booking' ),
				'<p>' . esc_html__( 'This link is no longer usable. Please contact the studio and they will update your email preferences.', 'gather-grove-booking' ) . '</p>'
			);
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' === $method ) {
			$apply();
			return self::render(
				__( 'You have been unsubscribed', 'gather-grove-booking' ),
				'<p>' . esc_html__( 'You will no longer receive marketing email from this studio.', 'gather-grove-booking' ) . '</p>'
				. '<p>' . esc_html__( 'You will still receive booking confirmations, class reminders and receipts.', 'gather-grove-booking' ) . '</p>'
			);
		}

		$action = self::current_url();
		return self::render(
			__( 'Unsubscribe', 'gather-grove-booking' ),
			'<form method="post" action="' . esc_url( $action ) . '">'
			. '<p>' . esc_html__( 'Stop all marketing email from this studio?', 'gather-grove-booking' ) . '</p>'
			. '<p><button type="submit">' . esc_html__( 'Unsubscribe', 'gather-grove-booking' ) . '</button></p>'
			. '</form>'
			. '<p>' . esc_html__( 'You will still receive booking confirmations, class reminders and receipts.', 'gather-grove-booking' ) . '</p>'
		);
	}

	/**
	 * The signed URL this request came in on (the form posts back to it).
	 */
	private static function current_url(): string {
		$args = [];
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- see handle_request().
		foreach ( [ self::VAR_MEMBER, self::VAR_TOKEN, 'gg_unsub_scope', 'gg_unsub_from', MarketingMail::VAR_CLIENT, MarketingMail::VAR_CLIENT_TOKEN ] as $var ) {
			if ( isset( $_GET[ $var ] ) ) {
				$args[ $var ] = sanitize_text_field( wp_unslash( (string) $_GET[ $var ] ) );
			}
		}
		// phpcs:enable
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * @return array{title:string, body:string}
	 */
	private static function render( string $title, string $body ): array {
		return [
			'title' => $title,
			'body'  => '<h1>' . esc_html( $title ) . '</h1>' . $body,
		];
	}
}
