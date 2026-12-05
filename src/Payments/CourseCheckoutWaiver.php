<?php
/**
 * CourseCheckoutWaiver — the studio waiver on the hosted course checkout
 * (rule 245, 1.277.0).
 *
 * @package GatherGrove\Booking\Payments
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\WaiverService;
use GatherGrove\Booking\Utilities\Logger;

/**
 * A course bought through {@see CourseCheckout} asks for the studio-wide
 * waiver(s) BEFORE anything is paid or granted, like a booking does (rule
 * 175: details → waiver → payment).
 *
 * 🐛 chakrabreathing.org, 2026-11-06: the $222 course had one buyer and no
 * signature. Every booking rail ran the waiver gate; this rail, which sells
 * Courses-plugin courses through a hosted Stripe page, never did.
 *
 * WHICH WAIVERS. The studio-wide ones ({@see WaiverService::studio_waiver_ids()},
 * active only). A course has no class, so there is no per-subject waiver.
 *
 * WHERE THEY ARE ASKED. On the review page: an agree-and-sign waiver shows
 * its text and an "I have read and agree" box; a form-backed waiver links to
 * its form (signed-in buyers only — the form records the signature through
 * {@see \GatherGrove\Booking\Services\FormWaiverBridge} for the logged-in
 * submitter; a guest is asked to log in, because an address is not identity).
 * A `confirm=1` link that skips the review page is sent back to it while
 * anything is owed, so no rail — card, studio credit, payment plan, free
 * claim — gets past without the agreement.
 *
 * WHEN THEY ARE RECORDED.
 *   - A signed-in buyer: at the review page's POST, before the charge
 *     ({@see WaiverService::record_agreements()}, the same call the booking
 *     rails make).
 *   - A guest paying by card: carried on the Stripe session
 *     ({@see self::META_WAIVERS}, with the IP they agreed from) and written at
 *     fulfilment, ONLY for a row that fulfilment just created or that is
 *     still a guest row — never onto an existing member's account found by
 *     the email typed into Stripe.
 *   - A guest claiming a free course: kept with the claim
 *     ({@see self::CLAIM_OPTION}) and written when they confirm the email.
 */
final class CourseCheckoutWaiver {

	/** Review-form field: `gg_waiver_agree[<waiver id>] = <version shown>`. */
	public const AGREE_ARG = 'gg_waiver_agree';

	/** Stripe session metadata: `<id>:<version>` pairs, comma-separated. */
	public const META_WAIVERS = 'gg_waivers';

	/** Stripe session metadata: the IP the guest agreed from. */
	public const META_IP = 'gg_waiver_ip';

	/** Agreements waiting for a guest's free claim to be confirmed. */
	public const CLAIM_OPTION = 'gather_grove_course_claim_waivers';

	/**
	 * The studio-wide waivers that are switched on.
	 *
	 * @return int[]
	 */
	public static function required(): array {
		return array_values( array_filter(
			WaiverService::studio_waiver_ids(),
			static fn( int $id ): bool => '1' === get_post_meta( $id, 'gg_waiver_active', true )
		) );
	}

	/**
	 * What this buyer still owes. A signed-in buyer: what they have not
	 * validly signed (nothing when the studio's guest policy waives their
	 * guest row). A guest: everything, unless the studio lets guests sign
	 * later (`booking.guest_waiver_mode = pending`), as the booking rails do.
	 *
	 * @return int[]
	 */
	public static function owed( int $client_id ): array {
		$required = self::required();
		if ( [] === $required ) {
			return [];
		}

		if ( $client_id > 0 ) {
			if ( WaiverService::guest_gate_waived( $client_id ) ) {
				return [];
			}

			return array_values( array_filter(
				$required,
				static fn( int $id ): bool => ! WaiverService::has_valid_signature( $client_id, $id )
			) );
		}

		if ( 'pending' === (string) SettingsManager::get( 'booking.guest_waiver_mode', 'require' ) ) {
			return [];
		}

		return $required;
	}

	/**
	 * What the buyer agreed to on this request, and what is still missing.
	 * Only a POST from the review page counts. A form-backed waiver can never
	 * be agreed here — it is satisfied only by the signature its form records.
	 *
	 * @param int[] $owed From {@see self::owed()}.
	 * @return array{agreed: array<int, array{waiver_id:int, version:string}>, missing: int[]}
	 */
	public static function from_request( array $owed, bool $from_review_post ): array {
		$posted = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only here; CourseCheckout checks the review nonce before any account change.
		if ( $from_review_post && isset( $_POST[ self::AGREE_ARG ] ) && is_array( $_POST[ self::AGREE_ARG ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value sanitized below.
			foreach ( wp_unslash( $_POST[ self::AGREE_ARG ] ) as $id => $version ) {
				if ( is_scalar( $version ) ) {
					$posted[ absint( $id ) ] = substr( sanitize_text_field( (string) $version ), 0, 64 );
				}
			}
		}

		$agreed  = [];
		$missing = [];
		foreach ( $owed as $waiver_id ) {
			$current = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
			if ( ! WaiverService::delegates_to_form( $waiver_id )
				&& isset( $posted[ $waiver_id ] )
				&& '' !== $current
				&& $posted[ $waiver_id ] === $current
			) {
				$agreed[] = [
					'waiver_id' => $waiver_id,
					'version'   => $current,
				];
				continue;
			}
			$missing[] = $waiver_id;
		}

		return [
			'agreed'  => $agreed,
			'missing' => $missing,
		];
	}

	/**
	 * The waivers as the review page shows them.
	 *
	 * @param int[] $owed
	 * @return array<int, array{id:int, title:string, content:string, version:string, form_backed:bool, form_url:string, checked:bool}>
	 */
	public static function view( array $owed, int $client_id ): array {
		$checked = self::from_request( $owed, true )['agreed'];
		$checked = array_column( $checked, 'version', 'waiver_id' );

		$out = [];
		foreach ( $owed as $waiver_id ) {
			$display = WaiverService::get_waiver_for_display( $waiver_id );
			if ( null === $display ) {
				continue;
			}
			$display['form_url'] = '';
			if ( $display['form_backed'] && $client_id > 0 ) {
				$display['form_url'] = WaiverService::signing_url_for( $waiver_id, $client_id );
				if ( '' === $display['form_url'] ) {
					$display['form_url'] = WaiverService::form_page_url( $waiver_id );
				}
			}
			$display['checked'] = isset( $checked[ $waiver_id ] );
			$out[]              = $display;
		}

		return $out;
	}

	/**
	 * Package statuses that still mean "holds the course". Cancelled,
	 * refunded and failed-first-payment rows do not.
	 */
	private const HOLDING_STATUSES = [ 'active', 'pending', 'exhausted', 'past_due', 'expired' ];

	/**
	 * Clients who hold a course-granting package (from any rail — this one,
	 * the shop, the desk, an import), newest purchase first.
	 *
	 * @param int[] $client_ids Narrow to these; [] = everyone.
	 * @return array<int, object{client_id:int, name:string, email:string, package_id:int, purchased_at:string}>
	 */
	public static function course_holders( array $client_ids = [] ): array {
		global $wpdb;

		$client_ids = array_values( array_filter( array_map( 'absint', $client_ids ) ) );
		$statuses   = implode( ',', self::HOLDING_STATUSES );
		$only       = implode( ',', $client_ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- read-only report; GG tables via %i, core tables from $wpdb.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cp.client_id, MAX( cp.package_id ) AS package_id, MAX( cp.created_at ) AS purchased_at,
				        c.name, COALESCE( NULLIF( c.email, '' ), u.user_email, '' ) AS email
				 FROM %i cp
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = cp.package_id AND pm.meta_key = %s AND pm.meta_value IN ( 'single', 'library_full' )
				 INNER JOIN %i c ON c.id = cp.client_id AND c.is_demo = 0
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE FIND_IN_SET( cp.status, %s )
				   AND ( %s = '' OR FIND_IN_SET( cp.client_id, %s ) )
				 GROUP BY cp.client_id, c.name, email
				 ORDER BY purchased_at DESC",
				\GatherGrove\Booking\Models\DbTables::client_packages(),
				\GatherGrove\Booking\Services\ProductAccess::META_COURSE_TIER,
				\GatherGrove\Booking\Models\DbTables::clients(),
				$statuses,
				$only,
				$only
			)
		);

		return array_map(
			static fn( object $r ): object => (object) [
				'client_id'    => (int) $r->client_id,
				'name'         => (string) $r->name,
				'email'        => (string) $r->email,
				'package_id'   => (int) $r->package_id,
				'purchased_at' => (string) $r->purchased_at,
			],
			(array) $rows
		);
	}

	/**
	 * Course holders who still owe the studio waiver — the admin list for
	 * people who bought before this check existed (or through a rail that
	 * skips it, like a desk sale).
	 *
	 * @return array<int, object>
	 */
	public static function course_holders_owing(): array {
		if ( [] === self::required() ) {
			return [];
		}

		return array_values( array_filter(
			self::course_holders(),
			static fn( object $h ): bool => [] !== self::owed( $h->client_id )
		) );
	}

	/** Does this client hold a course and still owe the studio waiver? */
	public static function owes_for_course( int $client_id ): bool {
		return $client_id > 0
			&& [] !== self::owed( $client_id )
			&& [] !== self::course_holders( [ $client_id ] );
	}

	/**
	 * A signed-in buyer's agreements, written now (before the charge).
	 *
	 * @param array<int, array{waiver_id:int, version:string}> $agreed
	 */
	public static function record_now( int $client_id, array $agreed ): void {
		if ( $client_id > 0 && [] !== $agreed ) {
			WaiverService::record_agreements( $client_id, $agreed );
		}
	}

	/**
	 * A guest's agreements, for the Stripe session.
	 *
	 * @param array<int, array{waiver_id:int, version:string}> $agreed
	 * @return array<string, string>
	 */
	public static function metadata( array $agreed ): array {
		if ( [] === $agreed ) {
			return [];
		}

		$pairs = array_map(
			static fn( array $a ): string => $a['waiver_id'] . ':' . $a['version'],
			$agreed
		);

		return [
			self::META_WAIVERS => substr( implode( ',', $pairs ), 0, 450 ),
			self::META_IP      => self::ip(),
		];
	}

	/**
	 * After a guest's paid checkout resolved their row: write what they
	 * agreed to — only onto a row this checkout just CREATED. Never onto a row
	 * that already existed for the email typed into Stripe, member or guest:
	 * an address is not a credential, and a walk-in guest's record must not
	 * carry a stranger's signature with the stranger's IP (security audit
	 * 2026-11-19, L-B2). They are asked to sign when they log in.
	 *
	 * @param array<string, mixed> $metadata Session metadata.
	 */
	public static function record_from_metadata( array $metadata, int $client_id, bool $new_account ): void {
		$raw = (string) ( $metadata[ self::META_WAIVERS ] ?? '' );
		if ( '' === $raw || $client_id <= 0 ) {
			return;
		}

		if ( ! $new_account ) {
			Logger::info( 'CourseCheckoutWaiver: guest agreement not recorded on an existing client row', [ 'client_id' => $client_id ] );
			return;
		}

		self::sign_pairs( $client_id, self::parse( $raw ), (string) ( $metadata[ self::META_IP ] ?? '' ) );
	}

	/**
	 * Keep a guest's agreements with their free claim until they confirm it.
	 *
	 * @param array<int, array{waiver_id:int, version:string}> $agreed
	 */
	public static function stash_for_claim( int $claim_id, array $agreed ): void {
		if ( $claim_id <= 0 || [] === $agreed ) {
			return;
		}

		$all              = self::claims();
		$all[ $claim_id ] = [
			'agreed' => $agreed,
			'ip'     => self::ip(),
			'at'     => time(),
		];
		update_option( self::CLAIM_OPTION, self::prune( $all ), false );
	}

	/** The claim was confirmed: write its agreements onto the buyer's row. */
	public static function record_for_claim( int $claim_id, int $client_id ): void {
		$all = self::claims();
		if ( ! isset( $all[ $claim_id ] ) ) {
			return;
		}

		$entry = $all[ $claim_id ];
		unset( $all[ $claim_id ] );
		update_option( self::CLAIM_OPTION, $all, false );

		if ( $client_id > 0 ) {
			self::sign_pairs( $client_id, (array) $entry['agreed'], (string) $entry['ip'] );
		}
	}

	/**
	 * @param array<int, array{waiver_id:int, version:string}> $pairs
	 */
	private static function sign_pairs( int $client_id, array $pairs, string $ip ): void {
		$ip     = '' !== $ip ? $ip : '0.0.0.0';
		$signed = [];
		foreach ( $pairs as $pair ) {
			$waiver_id = (int) ( $pair['waiver_id'] ?? 0 );
			$version   = (string) ( $pair['version'] ?? '' );
			if ( $waiver_id <= 0 || WaiverService::delegates_to_form( $waiver_id ) || WaiverService::has_valid_signature( $client_id, $waiver_id ) ) {
				continue;
			}
			// sign() refuses an inactive waiver or a version revised since.
			if ( WaiverService::sign( $client_id, $waiver_id, $version, $ip ) > 0 ) {
				$signed[] = $waiver_id;
			}
		}

		if ( [] !== $signed ) {
			Logger::info( 'Waiver(s) agreed at course checkout, recorded at fulfilment', [
				'client_id'  => $client_id,
				'waiver_ids' => $signed,
			] );
		}
	}

	/**
	 * @return array<int, array{waiver_id:int, version:string}>
	 */
	private static function parse( string $raw ): array {
		$out = [];
		foreach ( explode( ',', $raw ) as $pair ) {
			$bits = explode( ':', $pair, 2 );
			if ( 2 === count( $bits ) && absint( $bits[0] ) > 0 && '' !== $bits[1] ) {
				$out[] = [
					'waiver_id' => absint( $bits[0] ),
					'version'   => sanitize_text_field( $bits[1] ),
				];
			}
		}

		return $out;
	}

	/** @return array<int, array<string, mixed>> */
	private static function claims(): array {
		$all = get_option( self::CLAIM_OPTION, [] );

		return is_array( $all ) ? $all : [];
	}

	/**
	 * Drop stashes older than a week (a claim link expires well before).
	 *
	 * @param array<int, array<string, mixed>> $all
	 * @return array<int, array<string, mixed>>
	 */
	private static function prune( array $all ): array {
		$cutoff = time() - WEEK_IN_SECONDS;

		return array_filter( $all, static fn( $e ): bool => is_array( $e ) && (int) ( $e['at'] ?? 0 ) >= $cutoff );
	}

	private static function ip(): string {
		return substr( sanitize_text_field( wp_unslash( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ) ), 0, 45 );
	}
}
