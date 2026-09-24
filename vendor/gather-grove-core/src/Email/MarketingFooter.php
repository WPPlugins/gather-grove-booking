<?php
/**
 * MarketingFooter — the identification block every marketing send carries.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Email;

use GatherGrove\Core\Consent\Consent;
use GatherGrove\Core\Consent\UnsubscribeLink;
use GatherGrove\Core\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the sender identification and unsubscribe block required on
 * marketing mail, and reports whether the studio has configured what it needs.
 *
 * `pulse-spec-draft.md` §6.5 requires this to be **injected by the engine**,
 * not authored by the studio, on the reasoning that the legal exposure is the
 * studio's but the failure is ours: *"a studio that has to remember a footer
 * will not have one."*
 *
 * ## Marketing only
 *
 * A booking confirmation is not marketing and must not carry an unsubscribe
 * link — offering to stop a member's class reminders is a support fire, and
 * `Consent` refuses to honour it anyway. Callers pass the purpose and this
 * class returns an empty string for transactional mail rather than trusting
 * the caller to have branched first.
 *
 * ## The address is a hard gate, not a nag
 *
 * A physical mailing address is required by CAN-SPAM on every commercial
 * message. {@see is_configured()} is what System Status reads, and what the
 * broadcast composer's send gate checks — the studio cannot send marketing
 * until it is set. That is deliberately stricter than a warning: the whole
 * point of generating the footer is that the compliant path is the only path.
 */
final class MarketingFooter {

	/**
	 * Settings key holding the studio's physical mailing address.
	 *
	 * ## 🚨 This moved out of the `email` group, and it had to
	 *
	 * It used to be `email.marketing_postal_address`, which
	 * `Settings\SettingsManager` stores in the option `gather_grove_email`.
	 * **Booking owns that option**, registers it with `register_setting()`,
	 * and its `sanitize_options()` rebuilds the array from an **allowlist**.
	 *
	 * ⚠ `update_option()` runs `sanitize_option()` on *every* write, not only
	 * on writes that come through the Settings API. So core wrote the address,
	 * Booking's sanitizer dropped the key it did not recognise, and nothing
	 * persisted — on **every site with Booking active**, which is every Gather
	 * Grove studio.
	 *
	 * 🚨 And it looked like it worked. `SettingsManager` caches the group for
	 * the request, so the screen that saved it read its own cache back and
	 * showed the value it had just failed to store. Measured on a live dev
	 * site: written, absent from the database, and still reported as saved.
	 *
	 * 🔑 `marketing` is a group **no plugin registers**, so nothing can
	 * sanitise it out from underneath us. Before adding any settings key here,
	 * check the group is not one Booking claims — `general`, `booking`,
	 * `notifications`, `email`, `brand`, `style`, `branding`, `payments`,
	 * `integrations`, `automation` are all spoken for.
	 */
	public const SETTING_ADDRESS = 'marketing.postal_address';

	/** Settings key holding the sender name shown in the footer. */
	public const SETTING_SENDER = 'marketing.sender_name';

	/**
	 * Where these two lived before the move.
	 *
	 * ⚠ Read as a fallback, never written. On a Booking site nothing can ever
	 * have been stored there — proven, not assumed — but a studio running Pulse
	 * without Booking could have set one by hand, and losing a compliance
	 * setting in a silent rename is exactly the failure this whole class exists
	 * to prevent.
	 */
	private const LEGACY = array(
		self::SETTING_ADDRESS => 'email.marketing_postal_address',
		self::SETTING_SENDER  => 'email.marketing_sender_name',
	);

	/**
	 * The footer's ink — the address, the small print, and the unsubscribe link.
	 *
	 * 🔑 A constant so `MarketingFooterContrastTest` can measure it against the
	 * backgrounds `Email\Styles` actually paints. It was a literal, and it was
	 * a literal that failed WCAG AA — see {@see render()}.
	 */
	public const INK = '#6b675f';

	/** The sender name, one step darker than the ink it sits above. */
	public const INK_STRONG = '#5d574e';

	/** The hairline above the block. Decorative, so no contrast minimum. */
	public const RULE = '#e8e3d8';

	/**
	 * Whether the studio has configured everything a marketing send needs.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		return '' !== self::address();
	}

	/**
	 * What is missing, for a System Status row or a send-gate message.
	 *
	 * @return array<int, string> Human-readable, translated. Empty when ready.
	 */
	public static function missing(): array {
		$missing = array();

		if ( '' === self::address() ) {
			$missing[] = __( 'A physical mailing address for marketing email', 'gather-grove-core' );
		}

		return $missing;
	}

	/**
	 * The studio's configured postal address, or ''.
	 */
	public static function address(): string {
		return self::read( self::SETTING_ADDRESS );
	}

	/**
	 * A setting, falling back to the key it used to live under.
	 */
	private static function read( string $key ): string {
		$settings = SettingsManager::for( 'gather_grove' );
		$value    = $settings->get( $key, '' );
		$value    = is_string( $value ) ? trim( $value ) : '';

		if ( '' !== $value ) {
			return $value;
		}

		$legacy = $settings->get( self::LEGACY[ $key ], '' );

		return is_string( $legacy ) ? trim( $legacy ) : '';
	}

	/**
	 * The sender name shown above the address. Falls back to the site name,
	 * which is right far more often than it is wrong.
	 */
	public static function sender_name(): string {
		$value = self::read( self::SETTING_SENDER );

		if ( '' !== $value ) {
			return $value;
		}

		return function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
	}

	/**
	 * The footer HTML for a send.
	 *
	 * @param int    $member_id WP user ID the mail is addressed to.
	 * @param string $purpose   A `Consent::PURPOSE_*` constant. Transactional
	 *                          returns '' — see the class docblock.
	 * @param string $scope     Unsubscribe scope: `UnsubscribeLink::SCOPE_ALL`,
	 *                          or a sequence/broadcast handle.
	 * @return string HTML, or '' when no footer applies.
	 */
	public static function render( int $member_id, string $purpose, string $scope = UnsubscribeLink::SCOPE_ALL ): string {
		if ( Consent::PURPOSE_MARKETING !== $purpose || $member_id <= 0 ) {
			return '';
		}

		$address = self::address();
		$link    = UnsubscribeLink::url( $member_id, Consent::CHANNEL_EMAIL, $scope );

		// No address means the send should never have got here. Returning ''
		// would silently ship a non-compliant email, so say so loudly in the
		// output instead — a studio that sees this in a test send fixes it,
		// and the send gate should have refused before this point anyway.
		if ( '' === $address || '' === $link ) {
			return '<p style="font:12px/1.5 sans-serif;color:#8c4a3f;">'
				. esc_html__( 'This message is missing its required sender address or unsubscribe link. Configure them before sending marketing email.', 'gather-grove-core' )
				. '</p>';
		}

		$sender = self::sender_name();

		/*
		 * ## 🚨 This footer failed WCAG AA, and it is the one part of a
		 * marketing email a reader is legally entitled to act on
		 *
		 * `#8a8279` measures **3.26:1** on the card background Pulse renders
		 * these emails on (`#f5ede0`) and **3.65:1** on the body (`#fefaf7`).
		 * Normal text needs 4.5:1. That applied to the address, and — worse —
		 * to the **unsubscribe link**, the only interactive element in the
		 * block and the one the law requires to be there.
		 *
		 * 🔑 `#6b675f` is not a new colour: it is already the palette's own
		 * `footer_text_color` in `Email\Styles`. It measures 4.84:1 and
		 * 5.42:1 on those two backgrounds. The footer was the only place in
		 * the email chrome not using it.
		 *
		 * ⚠ Found by review, not by a test — and Pulse's own composer refuses
		 * to let a studio publish a button below 4.5:1 while this shipped at
		 * 3.26:1 underneath it. **A gate on what the studio writes is not a
		 * gate on what we append.**
		 */
		$html  = '<div style="margin-top:28px;padding-top:16px;border-top:1px solid ' . self::RULE . ';font:12px/1.6 sans-serif;color:' . self::INK . ';">';
		$html .= '<p style="margin:0 0 6px;">';
		if ( '' !== $sender ) {
			$html .= '<strong style="color:' . self::INK_STRONG . ';">' . esc_html( $sender ) . '</strong><br>';
		}
		$html .= nl2br( esc_html( $address ) );
		$html .= '</p>';
		$html .= '<p style="margin:0;">';
		$html .= '<a href="' . esc_url( $link ) . '" style="color:' . self::INK . ';">' . esc_html__( 'Unsubscribe', 'gather-grove-core' ) . '</a>';
		$html .= ' &middot; ';
		// ⚠ Deliberately noun-free. `vocabulary-spec-draft.md` §3.3 found that
		// ZERO email templates read a studio's renamed labels, so a studio that
		// renames Member → Patron still gets "member" in the body — and §3.1
		// has since decided there is exactly one renameable person-noun. Rather
		// than hardcode the losing side of a decision that just landed, this
		// sentence avoids the noun altogether. It reads better anyway, and it
		// stops being a lie the day the vocabulary work reaches email.
		$html .= esc_html__( 'You are receiving this because you have an account here. Class reminders and booking confirmations are separate and will keep arriving.', 'gather-grove-core' );
		$html .= '</p>';
		$html .= '</div>';

		/**
		 * Filters the marketing footer HTML.
		 *
		 * ⚠ Returning '' or stripping the unsubscribe link makes the send
		 * non-compliant. The filter exists for restyling, not removal.
		 *
		 * @param string $html      The rendered footer.
		 * @param int    $member_id Recipient user ID.
		 * @param string $scope     Unsubscribe scope.
		 */
		return (string) apply_filters( 'gather_grove/email/marketing_footer', $html, $member_id, $scope );
	}

	/**
	 * Headers enabling RFC 8058 one-click unsubscribe.
	 *
	 * Gmail and Yahoo both require these on bulk mail. Merge into the send's
	 * headers; the POST target is handled by the same verified token the
	 * visible link carries.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $purpose   A `Consent::PURPOSE_*` constant.
	 * @return array<int, string> Header lines, empty for transactional mail.
	 */
	public static function headers( int $member_id, string $purpose ): array {
		if ( Consent::PURPOSE_MARKETING !== $purpose || $member_id <= 0 ) {
			return array();
		}

		$link = UnsubscribeLink::url( $member_id, Consent::CHANNEL_EMAIL, UnsubscribeLink::SCOPE_ALL );
		if ( '' === $link ) {
			return array();
		}

		return array(
			'List-Unsubscribe: <' . $link . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
	}
}
