<?php
/**
 * Pay another way — Venmo, Zelle and a studio-named "Other" method
 * (docs/alt-payment-methods-spec.md).
 *
 * The one reader of the `payments.alt_*` settings and the one builder of what
 * a booker is shown: the Venmo link, the Zelle recipient, the Other
 * instructions. Everything that offers, honours or describes an alt method
 * asks this class, so "enabled" means the same thing on the booking form, in
 * the REST controller, in the email and on the settle buttons.
 *
 * A method is enabled only when its toggle is on AND its required field is
 * valid. A half-filled settings form therefore never offers a Venmo button
 * with nobody to pay.
 *
 * The booking itself rides the pay-at-the-door shape (PayAtDoor::METHOD /
 * STATUS) with `gg_bookings.pay_via` recording which way the booker said
 * they'd pay — see spec §3 for why that is a sub-field, not a new method.
 *
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\CurrencyHelper;

defined( 'ABSPATH' ) || exit;

final class AltPayments {

	public const VENMO     = 'venmo';
	public const ZELLE     = 'zelle';
	public const OTHER     = 'other';
	public const IN_PERSON = 'in_person';

	/** Every alt method, in the order the booker sees them. */
	public const METHODS = [ self::VENMO, self::ZELLE, self::OTHER, self::IN_PERSON ];

	/**
	 * The methods money is SENT by before the class — the ones with a pay
	 * panel, a settle button of their own, and the optional seat release.
	 * Pay in person is none of these: it is pay-at-the-door the booker chose
	 * on purpose (spec §3.1).
	 */
	public const REMOTE_METHODS = [ self::VENMO, self::ZELLE, self::OTHER ];

	/** Rule 252: packs bought online — card only (default), held, or usable now. */
	public const PACKS_OFF    = 'off';
	public const PACKS_HELD   = 'held';
	public const PACKS_USABLE = 'usable';

	/** Longest payment note, all in (spec §4.1). */
	public const NOTE_MAX = 60;

	/** Default hours for the unpaid-seat release, once switched on. */
	public const DEFAULT_RELEASE_HOURS = 24;

	/** Venmo's own username rule: 5–30 letters, digits, hyphens, underscores. */
	private const VENMO_USERNAME_PATTERN = '/^[A-Za-z0-9_-]{5,30}$/';

	public const MAX_OTHER_LABEL        = 40;
	public const MAX_OTHER_INSTRUCTIONS = 500;
	public const MAX_RELEASE_HOURS      = 168;
	public const MAX_IN_PERSON_LABEL    = 40;

	// -------------------------------------------------------------------------
	// Readers
	// -------------------------------------------------------------------------

	/**
	 * The enabled methods, in display order.
	 *
	 * @return string[]
	 */
	public static function enabled_methods(): array {
		return array_values( array_filter( self::METHODS, [ self::class, 'is_enabled' ] ) );
	}

	/** Rule 252: how a pack paid another way waits for its money. */
	public static function packs_mode(): string {
		$mode = (string) SettingsManager::get( 'payments.alt_packs', self::PACKS_OFF );

		return in_array( $mode, [ self::PACKS_HELD, self::PACKS_USABLE ], true ) ? $mode : self::PACKS_OFF;
	}

	/**
	 * The ways a pack bought online may be paid besides a card ([] when the
	 * studio keeps packs card-only or has no method turned on).
	 *
	 * @return string[]
	 */
	public static function pack_methods(): array {
		return self::PACKS_OFF === self::packs_mode() ? [] : self::enabled_methods();
	}

	public static function any_enabled(): bool {
		return [] !== self::enabled_methods();
	}

	/**
	 * Whether a method is on AND has what it needs to be paid.
	 */
	public static function is_enabled( string $method ): bool {
		switch ( $method ) {
			case self::VENMO:
				return self::flag( 'alt_venmo_enabled' ) && '' !== self::venmo_username();
			case self::ZELLE:
				return self::flag( 'alt_zelle_enabled' ) && '' !== self::zelle_recipient();
			case self::OTHER:
				return self::flag( 'alt_other_enabled' ) && '' !== self::other_label();
			case self::IN_PERSON:
				return self::flag( 'alt_in_person_enabled' );
		}
		return false;
	}

	/** Stored Venmo username (no @), or '' when unset / invalid. */
	public static function venmo_username(): string {
		return self::sanitize_venmo_username( (string) SettingsManager::get( 'payments.alt_venmo_username', '' ) );
	}

	/** Stored Zelle email / phone, or '' when unset / invalid. */
	public static function zelle_recipient(): string {
		return self::sanitize_zelle_recipient( (string) SettingsManager::get( 'payments.alt_zelle_recipient', '' ) );
	}

	/** Attachment ID of the studio's Zelle QR image, or 0. */
	public static function zelle_qr_id(): int {
		return absint( SettingsManager::get( 'payments.alt_zelle_qr_id', 0 ) );
	}

	public static function other_label(): string {
		return self::sanitize_other_label( (string) SettingsManager::get( 'payments.alt_other_label', '' ) );
	}

	public static function other_instructions(): string {
		return self::sanitize_other_instructions( (string) SettingsManager::get( 'payments.alt_other_instructions', '' ) );
	}

	/** The Other link template, or '' when unset / not https. */
	public static function other_link_template(): string {
		return self::sanitize_link_template( (string) SettingsManager::get( 'payments.alt_other_link', '' ) );
	}

	/**
	 * Hours before start an unpaid Venmo / Zelle / Other seat is released;
	 * 0 = never. Off unless the studio switches it on; once on, 24 hours
	 * unless it says otherwise.
	 */
	public static function release_hours(): int {
		if ( ! self::flag( 'alt_release_enabled' ) ) {
			return 0;
		}
		$hours = self::sanitize_release_hours( SettingsManager::get( 'payments.alt_release_hours', self::DEFAULT_RELEASE_HOURS ) );
		return $hours > 0 ? $hours : self::DEFAULT_RELEASE_HOURS;
	}

	/** The studio's words for paying in person; "Pay in person" by default. */
	public static function in_person_label(): string {
		$label = self::sanitize_other_label( (string) SettingsManager::get( 'payments.alt_in_person_label', '' ) );
		return '' !== $label ? $label : __( 'Pay in person', 'gather-grove-booking' );
	}

	/** Whether a method sends money ahead (has a pay panel / release). */
	public static function is_remote( string $method ): bool {
		return in_array( $method, self::REMOTE_METHODS, true );
	}

	/**
	 * What the booker calls a method: "Venmo", "Zelle", or the studio's label.
	 */
	public static function label( string $method ): string {
		switch ( $method ) {
			case self::VENMO:
				return __( 'Venmo', 'gather-grove-booking' );
			case self::ZELLE:
				return __( 'Zelle', 'gather-grove-booking' );
			case self::OTHER:
				$label = self::other_label();
				return '' !== $label ? $label : __( 'Other', 'gather-grove-booking' );
			case self::IN_PERSON:
				return self::in_person_label();
		}
		return '';
	}

	/**
	 * A requested alt method if it is real and enabled, else ''.
	 */
	public static function requested( string $raw ): string {
		$method = sanitize_key( $raw );
		return in_array( $method, self::METHODS, true ) && self::is_enabled( $method ) ? $method : '';
	}

	// -------------------------------------------------------------------------
	// Validation (shared by the settings sanitiser and the readers)
	// -------------------------------------------------------------------------

	/**
	 * A Venmo username without its @, or '' when it breaks Venmo's rule.
	 */
	public static function sanitize_venmo_username( string $raw ): string {
		$value = ltrim( trim( sanitize_text_field( $raw ) ), '@' );
		return 1 === preg_match( self::VENMO_USERNAME_PATTERN, $value ) ? $value : '';
	}

	/**
	 * An email address, or a US phone number normalised to its digits.
	 */
	public static function sanitize_zelle_recipient( string $raw ): string {
		$value = trim( sanitize_text_field( $raw ) );
		if ( '' === $value ) {
			return '';
		}
		if ( false !== strpos( $value, '@' ) ) {
			return is_email( $value ) ? strtolower( $value ) : '';
		}
		$digits = (string) preg_replace( '/\D+/', '', $value );
		if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
			$digits = substr( $digits, 1 );
		}
		return 10 === strlen( $digits ) ? $digits : '';
	}

	public static function sanitize_other_label( string $raw ): string {
		$value = trim( sanitize_text_field( $raw ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_OTHER_LABEL ) : substr( $value, 0, self::MAX_OTHER_LABEL );
	}

	public static function sanitize_other_instructions( string $raw ): string {
		$value = trim( sanitize_textarea_field( $raw ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_OTHER_INSTRUCTIONS ) : substr( $value, 0, self::MAX_OTHER_INSTRUCTIONS );
	}

	/**
	 * An https link template, with only {amount} / {note} as placeholders.
	 *
	 * Validated AFTER substituting sample values, so a template whose host is
	 * itself a placeholder (`https://{note}.example`) is refused — the studio
	 * decides where the money goes, never the booker's note.
	 */
	public static function sanitize_link_template( string $raw ): string {
		$value = trim( sanitize_text_field( $raw ) );
		if ( '' === $value ) {
			return '';
		}

		$host_part = (string) preg_replace( '#^https://#i', '', $value );
		$host_part = (string) strtok( $host_part, '/?#' );
		if ( false !== strpos( $host_part, '{' ) ) {
			return '';
		}

		$sample = str_replace( [ '{amount}', '{note}' ], [ '10.00', 'note' ], $value );
		if ( false !== strpos( $sample, '{' ) || false !== strpos( $sample, '}' ) ) {
			return '';
		}

		$parts = wp_parse_url( $sample );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || '' === (string) ( $parts['host'] ?? '' ) ) {
			return '';
		}

		return $value;
	}

	public static function sanitize_release_hours( mixed $raw ): int {
		$hours = is_numeric( $raw ) ? (int) $raw : 0;
		return max( 0, min( self::MAX_RELEASE_HOURS, $hours ) );
	}

	// -------------------------------------------------------------------------
	// Builders
	// -------------------------------------------------------------------------

	/**
	 * The payment memo (spec §4.1) — one string, used verbatim in the pay
	 * panel, the Copy button, the Venmo link, the Other {note} template and
	 * the confirmation email:
	 *
	 *   dated item   "{Item} · {Mon j} · #{id}"     Sewing 101 · Oct 9 · #1234
	 *   undated item "{Item} ({type}) · #{id}"      Beginner Quilting (course) · #1235
	 *
	 * ⚠️ Venmo notes are PUBLIC by default. The note names the thing bought,
	 * never the person: no client name, email or anything else personal.
	 *
	 * Only the item name is ever shortened (with …), so the whole note stays
	 * within NOTE_MAX characters and " · #id" is always intact.
	 *
	 * @param string      $item      Class / service / course / pack title.
	 * @param int         $id        Booking (or purchase) id.
	 * @param string|null $start_utc Session start 'Y-m-d H:i:s' UTC for a dated item, else null.
	 * @param string      $timezone  Zone the date is read in (location, else site).
	 * @param string      $type      Undated kind shown in brackets: course, pack, membership.
	 */
	public static function format_note( string $item, int $id, ?string $start_utc = null, string $timezone = 'UTC', string $type = '' ): string {
		$item = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( $item, ENT_QUOTES, 'UTF-8' ) ) ) );
		if ( '' === $item ) {
			$item = __( 'Booking', 'gather-grove-booking' );
		}

		$middle = '';
		if ( null !== $start_utc && '' !== $start_utc ) {
			try {
				$zone   = new \DateTimeZone( '' !== $timezone ? $timezone : 'UTC' );
				$when   = new \DateTimeImmutable( $start_utc, new \DateTimeZone( 'UTC' ) );
				$middle = ' · ' . \GatherGrove\Booking\Utilities\DateTimeHelper::i18n_format( $when->setTimezone( $zone ), 'M j' );
			} catch ( \Exception $e ) {
				$middle = '';
			}
		} elseif ( '' !== $type ) {
			$middle = ' (' . $type . ')';
		}

		$suffix = $middle . ' · #' . $id;
		$room   = self::NOTE_MAX - self::str_length( $suffix );
		if ( self::str_length( $item ) > $room ) {
			$item = rtrim( self::str_cut( $item, max( 1, $room - 1 ) ) ) . '…';
		}

		return $item . $suffix;
	}

	/** Length in what a person sees as characters (graphemes when intl is there). */
	private static function str_length( string $value ): int {
		if ( function_exists( 'grapheme_strlen' ) ) {
			$len = grapheme_strlen( $value );
			if ( is_int( $len ) ) {
				return $len;
			}
		}
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/** The first $length characters, never splitting an emoji or accent. */
	private static function str_cut( string $value, int $length ): string {
		if ( function_exists( 'grapheme_substr' ) ) {
			$cut = grapheme_substr( $value, 0, $length );
			if ( is_string( $cut ) ) {
				return $cut;
			}
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length, 'UTF-8' ) : substr( $value, 0, $length );
	}

	/**
	 * Venmo's documented web link: opens the app on a phone with the amount
	 * and note filled in; a desktop gets venmo.com. ⚠️ Venmo publishes no
	 * deep-link contract — device-test on iOS and Android (spec §4).
	 */
	public static function venmo_link( string $username, float $amount, string $note ): string {
		if ( '' === $username ) {
			return '';
		}
		return 'https://venmo.com/' . rawurlencode( $username )
			. '?txn=pay&amount=' . rawurlencode( self::amount_string( $amount ) )
			. '&note=' . rawurlencode( $note );
	}

	/**
	 * The Other link with {amount} / {note} filled in, or '' with no template.
	 */
	public static function other_link( string $template, float $amount, string $note ): string {
		if ( '' === $template ) {
			return '';
		}
		return str_replace(
			[ '{amount}', '{note}' ],
			[ rawurlencode( self::amount_string( $amount ) ), rawurlencode( $note ) ],
			$template
		);
	}

	/**
	 * Everything the pay panel and the email show for one method.
	 *
	 * @return array{method: string, label: string, amount: string, amount_formatted: string, currency: string, note: string, recipient: string, link: string, qr_image_url: string, instructions: string}
	 */
	public static function instructions( string $method, float $amount, string $note, string $currency = 'USD' ): array {
		$recipient    = '';
		$link         = '';
		$qr_image_url = '';
		$instructions = '';

		switch ( $method ) {
			case self::VENMO:
				$username  = self::venmo_username();
				$recipient = '' !== $username ? '@' . $username : '';
				$link      = self::venmo_link( $username, $amount, $note );
				break;
			case self::ZELLE:
				$recipient = self::format_zelle_recipient( self::zelle_recipient() );
				$qr_id     = self::zelle_qr_id();
				if ( $qr_id > 0 && function_exists( 'wp_get_attachment_image_url' ) && wp_attachment_is_image( $qr_id ) ) {
					$qr_image_url = (string) wp_get_attachment_image_url( $qr_id, 'medium' );
				}
				break;
			case self::OTHER:
				$instructions = self::other_instructions();
				$link         = self::other_link( self::other_link_template(), $amount, $note );
				break;
			case self::IN_PERSON:
				// No panel, link or QR — the booker simply pays on arrival.
				break;
		}

		return [
			'method'           => $method,
			'label'            => self::label( $method ),
			'amount'           => self::amount_string( $amount ),
			'amount_formatted' => CurrencyHelper::format( $amount, $currency ),
			'currency'         => $currency,
			'note'             => $note,
			'recipient'        => $recipient,
			'link'             => $link,
			'qr_image_url'     => $qr_image_url,
			'instructions'     => $instructions,
		];
	}

	/**
	 * The pay-panel payload for an owed alt-payment booking, or null when the
	 * booking was not booked to be paid another way (or is already paid).
	 *
	 * @return array<string, string>|null
	 */
	public static function for_booking( int $booking_id ): ?array {
		global $wpdb;

		if ( $booking_id <= 0 ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT b.id, b.pay_via, b.payment_method, b.payment_status, b.total_amount, b.amount_paid, b.currency,
				        s.class_id, s.service_id, s.start_datetime, s.location_id
				 FROM %i b
				 LEFT JOIN %i s ON s.id = b.session_id
				 WHERE b.id = %d',
				DbTables::bookings(),
				DbTables::sessions(),
				$booking_id
			)
		);

		if ( ! $row || ! PayAtDoor::is_owed( $row ) ) {
			return null;
		}

		$method = (string) ( $row->pay_via ?? '' );
		if ( ! in_array( $method, self::METHODS, true ) ) {
			return null;
		}

		$amount   = max( 0.0, round( (float) ( $row->total_amount ?? 0 ) - (float) ( $row->amount_paid ?? 0 ), 2 ) );
		$currency = '' !== (string) ( $row->currency ?? '' ) ? (string) $row->currency : (string) SettingsManager::get( 'general.currency', 'USD' );
		$subject  = (int) ( $row->class_id ?? 0 ) > 0 ? (int) $row->class_id : (int) ( $row->service_id ?? 0 );
		$timezone = (int) ( $row->location_id ?? 0 ) > 0 ? (string) get_post_meta( (int) $row->location_id, 'gg_location_timezone', true ) : '';
		if ( '' === $timezone ) {
			$timezone = \GatherGrove\Booking\Utilities\DateTimeHelper::get_site_timezone();
		}
		$note = self::format_note(
			$subject > 0 ? (string) get_the_title( $subject ) : '',
			(int) $row->id,
			'' !== (string) ( $row->start_datetime ?? '' ) ? (string) $row->start_datetime : null,
			$timezone
		);

		return self::instructions( $method, $amount, $note, $currency );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private static function flag( string $key ): bool {
		$value = SettingsManager::get( 'payments.' . $key, '0' );
		return '1' === (string) $value || true === $value;
	}

	private static function amount_string( float $amount ): string {
		return number_format( max( 0.0, $amount ), 2, '.', '' );
	}

	/** "(555) 123-4567" for a stored 10-digit phone; an email as-is. */
	public static function format_zelle_recipient( string $recipient ): string {
		if ( 1 === preg_match( '/^\d{10}$/', $recipient ) ) {
			return sprintf( '(%s) %s-%s', substr( $recipient, 0, 3 ), substr( $recipient, 3, 3 ), substr( $recipient, 6 ) );
		}
		return $recipient;
	}
}
