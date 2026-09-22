<?php
/**
 * Recipient-address sanity checks shared by every Gather Grove send path.
 *
 * The one job here is refusing addresses whose domain is reserved by the RFCs
 * as permanently non-resolvable. Mail to those never reaches a mailbox — it
 * bounces off the studio's own MX with an NXDOMAIN and lands in the site
 * owner's inbox instead. A few of those is noise; a roster's worth of them,
 * every day, is a deliverability problem: bounce rate is exactly what SMTP
 * providers score sender reputation on, so a demo dataset can quietly wreck
 * delivery for the studio's real mail.
 *
 * The concrete case this was written for: DemoSeeder builds its sample studio
 * with @demo.gathergrove.test attendees. Demo Mode suppresses GG mail, but its
 * per-record scoping ({@see DemoMode::should_block_gg_mail()}) deliberately
 * lets a NON-demo booking through so a real reservation still confirms on a
 * sandbox site — and a curated showroom seeded with is_demo=0 is not a demo
 * booking by that test. The reminder dispatcher then mailed every seeded
 * attendee for real. Demo Mode is the wrong layer to fix that: the address is
 * undeliverable no matter which mode the site is in, or whether Demo Mode was
 * ever switched on at all.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class MailAddress {

	/**
	 * Reserved TLDs guaranteed never to resolve.
	 *
	 * RFC 6761 §6.2–6.4 (.test, .invalid, .localhost) and RFC 2606 §2 (.example).
	 */
	private const RESERVED_TLDS = [ 'test', 'invalid', 'localhost', 'example' ];

	/** Reserved second-level domains — RFC 2606 §3. */
	private const RESERVED_DOMAINS = [ 'example.com', 'example.net', 'example.org' ];

	/**
	 * Is this address permanently undeliverable?
	 *
	 * Answers false for anything that isn't recognisably an address — a caller
	 * that hands us junk gets the ordinary `is_email()` rejection it already
	 * has, rather than a confusing "reserved domain" refusal.
	 */
	public static function is_undeliverable( string $email ): bool {
		$email = self::unwrap( $email );

		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return false;
		}

		// A trailing dot is a legal fully-qualified form ("host.test.").
		$domain = strtolower( rtrim( substr( $email, $at + 1 ), '.' ) );
		if ( '' === $domain ) {
			return false;
		}

		$undeliverable = false;

		foreach ( self::RESERVED_TLDS as $tld ) {
			if ( $domain === $tld || str_ends_with( $domain, '.' . $tld ) ) {
				$undeliverable = true;
				break;
			}
		}

		if ( ! $undeliverable ) {
			foreach ( self::RESERVED_DOMAINS as $reserved ) {
				if ( $domain === $reserved || str_ends_with( $domain, '.' . $reserved ) ) {
					$undeliverable = true;
					break;
				}
			}
		}

		/**
		 * Filters whether an address is treated as permanently undeliverable.
		 *
		 * The escape hatch for a development site that points a reserved domain
		 * at a local mail catcher (MailHog, Mailpit, Mailtrap) and genuinely
		 * wants those sends to happen. Returning false there restores delivery
		 * without weakening the default, which stays "refuse" — the failure mode
		 * on a production site is bounced mail and a damaged sender reputation.
		 *
		 * @param bool   $undeliverable Whether the address should be refused.
		 * @param string $domain        Lowercased domain, minus any trailing dot.
		 * @param string $email         The address as given.
		 */
		return (bool) apply_filters(
			'gather_grove_booking_mail_undeliverable',
			$undeliverable,
			$domain,
			$email
		);
	}

	/**
	 * Convenience inverse of {@see is_undeliverable()} that also enforces
	 * `is_email()`, for call sites that want one predicate before sending.
	 */
	public static function is_sendable( string $email ): bool {
		$email = self::unwrap( $email );

		return '' !== $email && (bool) is_email( $email ) && ! self::is_undeliverable( $email );
	}

	/**
	 * Splits a wp_mail-style recipient list into [sendable, undeliverable].
	 *
	 * For the handful of call sites that mail several people in one wp_mail()
	 * call and should still reach the reachable ones.
	 *
	 * @param string|string[] $to Comma-joined string or array of addresses.
	 * @return array{0: string[], 1: string[]}
	 */
	public static function partition( $to ): array {
		$list = is_array( $to ) ? $to : explode( ',', (string) $to );

		$sendable       = [];
		$undeliverable  = [];

		foreach ( $list as $address ) {
			$address = trim( (string) $address );
			if ( '' === $address ) {
				continue;
			}

			if ( self::is_undeliverable( $address ) ) {
				$undeliverable[] = $address;
			} else {
				$sendable[] = $address;
			}
		}

		return [ $sendable, $undeliverable ];
	}

	/** Reduces `Display Name <addr@host>` to the bare address. */
	private static function unwrap( string $email ): string {
		$email = trim( $email );

		if ( preg_match( '/<([^>]+)>/', $email, $m ) ) {
			return trim( $m[1] );
		}

		return $email;
	}
}
