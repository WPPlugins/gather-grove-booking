<?php
/**
 * What makes one of Booking's marketing automations a MARKETING email
 * (rule 180, G5 — Rob, 2026-09-29: in this release).
 *
 * The 13 marketing automation types (AutomationType class `marketing`) used
 * to go out on the transactional stream, untracked, with no unsubscribe. Now
 * each send carries:
 *
 *   - `X-GG-Purpose: marketing` — core's Mail\Router sends it on the
 *     provider's marketing (broadcast) stream with open/click tracking, and
 *     strips the header before it leaves;
 *   - `List-Unsubscribe: <url>` + `List-Unsubscribe-Post:
 *     List-Unsubscribe=One-Click` — the RFC 8058 pair Gmail and Yahoo
 *     require of bulk mail;
 *   - a visible unsubscribe link at the foot of the email.
 *
 * **The link.** For a member with a WP account it is core's own
 * `Consent\UnsubscribeLink` (signed, never expires) — the same link Pulse
 * puts in its mail, so Pulse's unsubscribe page handles it when Pulse is
 * active, and Booking's fallback page ({@see \GatherGrove\Booking\Integrations\Messages\UnsubscribeHandler})
 * when it is not. Either way the outcome is core's `Consent::opt_out()`: the
 * one fact Booking and Pulse both read. When the studio has set its postal
 * address (core `MarketingFooter::is_configured()`), the footer is core's
 * compliant block (sender, address, link, "why you get this"); otherwise a
 * plain Booking line with the same link.
 *
 * A guest client (no WP account) cannot carry core's consent, so their link
 * is Booking's own, signed on the client id, and sets
 * `gg_clients.marketing_opt_in = 0` ({@see \GatherGrove\Booking\Services\MarketingConsent}).
 *
 * 🚨 Operational mail NEVER comes here: no marketing purpose, no unsubscribe
 * link, no tracking. EmailNotification::send() asks mail_purpose() first.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\MarketingConsent;

final class MarketingMail {

	/** Core's header that marks marketing mail (Mail\Router::PURPOSE_HEADER). */
	public const PURPOSE_HEADER = 'X-GG-Purpose';

	/** Core's unsubscribe-link class, by name. */
	public const LINK = 'GatherGrove\\Core\\Consent\\UnsubscribeLink';

	/** Core's marketing footer, by name. */
	public const FOOTER = 'GatherGrove\\Core\\Email\\MarketingFooter';

	/** Core's Email delivery page, by name (its url() is where the address is set). */
	public const DELIVERY_PAGE = 'GatherGrove\\Core\\Mail\\Admin\\EmailDeliveryPage';

	/**
	 * Skip reason: the studio has not set its postal address, which CAN-SPAM
	 * requires in every marketing email (rule 227, audit CS-6).
	 */
	public const REASON_NO_POSTAL_ADDRESS = 'no_postal_address';

	/** Query var: the guest client id on Booking's own link. */
	public const VAR_CLIENT = 'gg_booking_unsub';

	/** Query var: the signature on Booking's own link. */
	public const VAR_CLIENT_TOKEN = 'gg_booking_unsub_token';

	/** The footer ink when core's constant is not there (MarketingFooter::INK). */
	private const INK = '#6b675f';

	private function __construct() {
	}

	/**
	 * Everything a marketing send adds: footer HTML, header lines, and
	 * whether the layout should drop its own "you are receiving this" line
	 * (core's footer already says it).
	 *
	 * @param string   $to        Recipient address.
	 * @param int|null $user_id   Recipient's WP user id, when known.
	 * @param int      $client_id Fallback client id for a guest recipient.
	 * @param string   $source    `<kind>:<id>` naming the send (attribution only).
	 * @return array{html:string, headers:list<string>, hide_footer_note:bool}
	 */
	public static function for_send( string $to, ?int $user_id, int $client_id, string $source ): array {
		$user_id = null !== $user_id && $user_id > 0 ? $user_id : 0;
		$url     = self::unsubscribe_url( $to, $user_id, $client_id, $source );

		$headers = [ self::PURPOSE_HEADER . ': marketing' ];
		if ( '' !== $url ) {
			$headers[] = 'List-Unsubscribe: <' . $url . '>';
			$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
		}

		if ( $user_id > 0 && self::core_footer_ready() ) {
			$footer = self::FOOTER;
			return [
				'html'             => (string) $footer::render( $user_id, 'marketing', 'all', $source ),
				'headers'          => $headers,
				'hide_footer_note' => true,
			];
		}

		return [
			'html'             => '' !== $url ? self::booking_footer( $url ) : '',
			'headers'          => $headers,
			'hide_footer_note' => false,
		];
	}

	/**
	 * The footer as the settings previews should show it, with a link that
	 * goes nowhere.
	 *
	 * @param array<string, mixed> $styles Style bag (unused today; kept for
	 *                                     the footer colour should it follow it).
	 * @return array{html:string, hide_footer_note:bool}
	 */
	public static function preview_footer( array $styles = [] ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( self::core_footer_ready() ) {
			$footer = self::FOOTER;
			$html   = method_exists( $footer, 'preview' ) ? (string) $footer::preview() : '';
			if ( '' !== $html ) {
				return [ 'html' => $html, 'hide_footer_note' => true ];
			}
		}
		return [ 'html' => self::booking_footer( '#' ), 'hide_footer_note' => false ];
	}

	/**
	 * The unsubscribe URL for a recipient: core's signed link for a WP user,
	 * Booking's own signed guest link otherwise, '' when neither can be made.
	 */
	public static function unsubscribe_url( string $to, int $user_id, int $client_id, string $source = '' ): string {
		if ( $user_id > 0 && class_exists( self::LINK ) ) {
			$link = self::LINK;
			$url  = (string) $link::url( $user_id, 'email', 'all', $source );
			if ( '' !== $url ) {
				return $url;
			}
		}

		$guest = MarketingConsent::client_id_for_email( $to );
		$guest = $guest > 0 ? $guest : $client_id;
		return $guest > 0 ? self::guest_url( $guest ) : '';
	}

	/**
	 * Booking's own link for a client with no WP account. Signed with the
	 * site's salts, never expires (an unsubscribe link that stops working is
	 * a compliance failure).
	 */
	public static function guest_url( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}
		return add_query_arg(
			[
				self::VAR_CLIENT       => $client_id,
				self::VAR_CLIENT_TOKEN => self::guest_token( $client_id ),
			],
			home_url( '/' )
		);
	}

	/**
	 * Whether a presented guest token is this client's (constant time).
	 */
	public static function verify_guest( int $client_id, string $token ): bool {
		return $client_id > 0 && '' !== $token && hash_equals( self::guest_token( $client_id ), $token );
	}

	private static function guest_token( int $client_id ): string {
		return wp_hash( $client_id . '|email|gg_booking_unsubscribe' );
	}

	/**
	 * Whether a marketing email may go at all: the studio's postal address is
	 * set (core `MarketingFooter::is_configured()`). No address — or a core
	 * too old to say — means no marketing email (rule 227, audit CS-6).
	 * Operational mail never asks.
	 */
	public static function postal_address_ready(): bool {
		return self::core_footer_ready();
	}

	/**
	 * Where the studio sets the address: core's Email delivery page.
	 */
	public static function address_settings_url(): string {
		if ( class_exists( self::DELIVERY_PAGE ) && method_exists( self::DELIVERY_PAGE, 'url' ) ) {
			$page = self::DELIVERY_PAGE;
			return (string) $page::url();
		}
		return admin_url( 'admin.php?page=gg-booking-settings&tab=email' );
	}

	/**
	 * The plain-words reason a marketing email was not sent.
	 */
	public static function no_address_message(): string {
		return __( 'Not sent: marketing email needs your studio\'s postal address. Add it under Settings → Email delivery → Marketing email details.', 'gather-grove-booking' );
	}

	/**
	 * Whether any marketing automation is switched on (site-wide).
	 */
	public static function marketing_automation_enabled(): bool {
		foreach ( \GatherGrove\Booking\Automations\AutomationType::keys() as $type ) {
			if ( \GatherGrove\Booking\Automations\AutomationType::is_marketing( $type ) && \GatherGrove\Booking\Automations\AutomationConfig::is_enabled( $type ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Core's compliant footer is usable: the class is there and the studio
	 * has set its postal address (without it, core renders an error line).
	 */
	private static function core_footer_ready(): bool {
		if ( ! class_exists( self::FOOTER ) || ! method_exists( self::FOOTER, 'is_configured' ) ) {
			return false;
		}
		$footer = self::FOOTER;
		try {
			return (bool) $footer::is_configured();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Booking's plain footer line with the unsubscribe link.
	 */
	private static function booking_footer( string $url ): string {
		$ink = defined( self::FOOTER . '::INK' ) ? (string) constant( self::FOOTER . '::INK' ) : self::INK;

		// The studio's postal address (CAN-SPAM) — a guest has no member id
		// for core's footer, so Booking prints it here (rule 227).
		$address = '';
		if ( self::core_footer_ready() && method_exists( self::FOOTER, 'address' ) ) {
			$footer  = self::FOOTER;
			$address = trim( (string) $footer::address() );
		}

		return '<div class="gg-booking-unsubscribe" style="margin-top:28px;padding-top:16px;border-top:1px solid #e8e3d8;font:12px/1.6 sans-serif;color:' . esc_attr( $ink ) . ';">'
			. ( '' !== $address ? '<p style="margin:0 0 6px;">' . nl2br( esc_html( $address ) ) . '</p>' : '' )
			. '<p style="margin:0;">'
			. esc_html__( "Don't want these emails?", 'gather-grove-booking' ) . ' '
			. '<a href="' . esc_url( $url ) . '" style="color:' . esc_attr( $ink ) . ';">' . esc_html__( 'Unsubscribe', 'gather-grove-booking' ) . '</a>'
			. ' &middot; '
			. esc_html__( 'Booking confirmations and class reminders will keep arriving.', 'gather-grove-booking' )
			. '</p></div>';
	}
}
