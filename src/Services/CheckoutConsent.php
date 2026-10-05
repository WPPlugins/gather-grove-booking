<?php
/**
 * "Keep me posted about classes and events" on guest checkouts.
 *
 * Rob's decision C (Unreleased). A guest who books or claims a course without
 * an account is asked once, beside their email, whether they want the
 * studio's news. The box starts the way the studio set it (Settings →
 * Notifications → "Email list sign-up at checkout", default ticked).
 *
 *   - Ticked → `gg_clients.marketing_opt_in = 1` and core's marketing consent
 *     granted ({@see MarketingConsent::set_subscribed()} — the same fact
 *     Pulse reads). It is the person's own act, so it also brings back a
 *     guest who had unsubscribed, exactly as a ticked Pulse form does.
 *   - Unticked → the contact is kept for transactional mail only: a row this
 *     checkout CREATED is written opted out (the column defaults to 1, and
 *     core's default for email marketing is yes, so silence would opt them
 *     in). An existing row is left alone — an unticked box on a form anyone
 *     can type an address into must never unsubscribe somebody else.
 *
 * Either way the contact is handed to Pulse on
 * `gather_grove/booking/contact_captured` (docs/booking-contract.md §
 * "contact_captured"): Pulse files the person under a source tag ("Free
 * course code: Pottery 101") and, when they said yes, the studio's chosen
 * marketing list tag. Booking never reaches into Pulse; without Pulse the
 * hook simply has no listener and the consent above still stands.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class CheckoutConsent {

	/** The public action Pulse (or anything) listens on. */
	public const HOOK = 'gather_grove/booking/contact_captured';

	/** Request field: the checkbox. */
	public const FIELD = 'marketing_opt_in';

	/** Request field: says the checkbox was on the form (so unticked = no). */
	public const FIELD_PRESENT = 'marketing_opt_in_present';

	/** Default list tag when the studio has not named one. */
	public const DEFAULT_TAG = 'Newsletter';

	private function __construct() {
	}

	/** Whether the box starts ticked (studio setting, default yes). */
	public static function default_checked(): bool {
		return '0' !== (string) SettingsManager::get( 'notifications.checkout_optin_default', '1' );
	}

	/** The Pulse list (tag) people who tick the box join. */
	public static function list_tag(): string {
		$tag = trim( (string) SettingsManager::get( 'notifications.checkout_optin_tag', self::DEFAULT_TAG ) );
		return '' !== $tag ? $tag : self::DEFAULT_TAG;
	}

	/**
	 * The answer a request carries: true / false, or null when the form had
	 * no box (an older cached page) — the caller then records nothing.
	 *
	 * @param mixed $value   The checkbox value (absent when unticked).
	 * @param mixed $present The presence marker.
	 */
	public static function answer( mixed $value, mixed $present ): ?bool {
		$ticked = null !== $value && '' !== $value && false !== $value && '0' !== (string) $value && 'false' !== (string) $value;
		if ( $ticked ) {
			return true;
		}
		$was_shown = null !== $present && '' !== (string) $present && '0' !== (string) $present;
		return $was_shown ? false : null;
	}

	/**
	 * Record a guest's answer and hand the contact to Pulse.
	 *
	 * @param int    $client_id gg_clients.id the checkout resolved.
	 * @param string $email     The address typed.
	 * @param string $name      The name typed ('' when none).
	 * @param bool   $opted_in  Whether the box was ticked.
	 * @param string $source    Where they came from, e.g. "Free course code: Pottery 101".
	 * @param bool   $created   Whether this checkout created the client row.
	 * @param string $surface   'course_free_code' | 'course_checkout' | 'guest_booking'.
	 */
	public static function record( int $client_id, string $email, string $name, bool $opted_in, string $source, bool $created, string $surface ): void {
		$email = sanitize_email( $email );
		if ( $client_id <= 0 || '' === $email ) {
			return;
		}

		if ( $opted_in || $created ) {
			MarketingConsent::set_subscribed( $client_id, $opted_in, 'checkout:' . $surface );
		}

		$user = get_user_by( 'email', $email );

		/**
		 * A guest checkout captured a contact (Booking's own guest rails).
		 *
		 * @param array{
		 *     email: string, name: string, user_id: int, client_id: int,
		 *     marketing: bool, source: string, list_tag: string,
		 *     created: bool, surface: string
		 * } $contact `list_tag` is '' when they did not tick the box.
		 */
		do_action(
			self::HOOK,
			array(
				'email'     => $email,
				'name'      => trim( $name ),
				'user_id'   => $user instanceof \WP_User ? (int) $user->ID : 0,
				'client_id' => $client_id,
				'marketing' => $opted_in,
				'source'    => $source,
				'list_tag'  => $opted_in ? self::list_tag() : '',
				'created'   => $created,
				'surface'   => $surface,
			)
		);
	}
}
