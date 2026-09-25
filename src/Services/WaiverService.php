<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\WaiverSignature;

final class WaiverService {

	/**
	 * How long a guest signing credential stays usable (wp.org Round 7).
	 * Long enough to read a waiver and finish checkout, short enough that a
	 * leaked token in a browser history or referrer is dead on arrival.
	 */
	private const SIGN_TOKEN_TTL = HOUR_IN_SECONDS;

	/**
	 * Mints the credential a LOGGED-OUT booker needs to record a signature.
	 *
	 * A signature is a legal record, so the sign endpoint must know that the
	 * caller is the person whose checkout hit the waiver gate — not merely
	 * that they can type an email address. The server issues this token only
	 * from inside a gate response it produced itself (rule 74), after it has
	 * already resolved the client row; the browser echoes it back verbatim.
	 *
	 * The token is a random opaque handle; the client_id it stands for lives
	 * server-side in a transient (wp.org Round 8). Nothing about the account —
	 * not even its numeric id — is readable out of the token itself, and only
	 * this server can mint one (a random 128-bit handle cannot be forged the
	 * way a guessable payload could). The TTL is enforced by the transient's
	 * own expiry. Logged-in signers never need one: their session is the
	 * credential.
	 */
	public static function issue_sign_token( int $client_id ): string {
		if ( $client_id <= 0 ) {
			return '';
		}

		$key = wp_generate_password( 32, false, false );
		set_transient( 'gather_grove_waiver_sign_' . $key, $client_id, self::SIGN_TOKEN_TTL );

		return $key;
	}

	/**
	 * Resolves a signing token back to its client_id, or 0 when the token is
	 * malformed, expired or unknown. Fails closed on every branch.
	 */
	public static function resolve_sign_token( string $token ): int {
		if ( 32 !== strlen( $token ) || ! ctype_alnum( $token ) ) {
			return 0;
		}

		$client_id = absint( get_transient( 'gather_grove_waiver_sign_' . $token ) );

		return $client_id > 0 ? $client_id : 0;
	}

	/**
	 * Swaps the internal `client_id` carried on a BookingService waiver-gate
	 * error for the opaque signing token the browser is allowed to see.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function attach_sign_token( array $data ): array {
		$client_id = absint( $data['client_id'] ?? 0 );
		unset( $data['client_id'] );

		if ( $client_id > 0 ) {
			$data['sign_token'] = self::issue_sign_token( $client_id );
		}

		return $data;
	}

	/**
	 * Returns true if the client has a valid (current version, not expired)
	 * signature for the given waiver.
	 */
	public static function has_valid_signature( int $client_id, int $waiver_id ): bool {
		if ( $client_id <= 0 || $waiver_id <= 0 ) {
			return false;
		}

		$current_version = get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( '' === $current_version ) {
			return false;
		}

		return self::has_valid_signature_row( WaiverSignature::find_latest( $client_id, $waiver_id ), $waiver_id );
	}

	/**
	 * The same verdict as {@see has_valid_signature()}, evaluated on a
	 * signature row the caller ALREADY holds.
	 *
	 * The compliance roster batches every signature for a waiver in one query
	 * and the portal's Waivers tab fetches the row to display it — both then
	 * used to call has_valid_signature(), which re-fetched the very same row
	 * per client. This overload is that verdict without the refetch; the
	 * version + expiry rules are identical, and has_valid_signature() itself
	 * delegates here so the two can never disagree.
	 *
	 * @param object|null $sig       Latest signature row (`version_signed`,
	 *                               `signed_at`), or null for "never signed".
	 * @param int         $waiver_id Waiver post whose current version applies.
	 */
	public static function has_valid_signature_row( ?object $sig, int $waiver_id ): bool {
		if ( null === $sig || $waiver_id <= 0 ) {
			return false;
		}

		$current_version = get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( '' === $current_version ) {
			return false;
		}

		if ( ( $sig->version_signed ?? null ) !== $current_version ) {
			return false;
		}

		$valid_for_days = get_post_meta( $waiver_id, 'gg_waiver_valid_for_days', true );
		if ( '' !== $valid_for_days && null !== $valid_for_days ) {
			$signed_ts = strtotime( (string) ( $sig->signed_at ?? '' ) );
			$expiry_ts = $signed_ts + ( (int) $valid_for_days * DAY_IN_SECONDS );
			if ( time() > $expiry_ts ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the list of waiver IDs that must be signed before a client
	 * can book a given class session.
	 *
	 * Checks both the studio-wide waiver (general.studio_waiver_id) and
	 * any class-specific waiver (gg_class_required_waiver on the class post).
	 *
	 * Returns only waivers that are active (gg_waiver_active = '1').
	 *
	 * @return int[]
	 */
	public static function get_required_waiver_ids( int $class_id ): array {
		return self::get_required_waiver_ids_for( $class_id, 'gg_class_required_waiver' );
	}

	/**
	 * Polymorphic variant: pass the meta key explicitly so service-bound
	 * sessions (Appointments arc, rule 127) can resolve their own waiver
	 * via gg_service_required_waiver instead of gg_class_required_waiver.
	 *
	 * @return int[]
	 */
	public static function get_required_waiver_ids_for( int $subject_post_id, string $meta_key ): array {
		$ids = self::studio_waiver_ids();

		$subject_waiver_id = (int) get_post_meta( $subject_post_id, $meta_key, true );
		if ( $subject_waiver_id > 0 && ! in_array( $subject_waiver_id, $ids, true ) ) {
			$ids[] = $subject_waiver_id;
		}

		return array_values( array_filter( $ids, function ( int $id ): bool {
			return '1' === get_post_meta( $id, 'gg_waiver_active', true );
		} ) );
	}

	/**
	 * The waivers that apply to EVERY booking, whatever was booked.
	 *
	 * **A studio may name more than one.** A single slot was fine while a studio
	 * had one liability waiver, and stopped being fine the moment a waiver could
	 * carry a whole agreement: Inspire Roots needs a Family Safety agreement AND
	 * a media-permission consent of every family, and the second is not
	 * class-bound — it concerns everyone enrolled, not whoever happened to book a
	 * particular class. Forcing it onto each class would both be wrong and hide
	 * it from families who had not booked yet.
	 *
	 * 🔑 **Reads the legacy single value transparently.** The setting has always
	 * been one id; an existing site keeps working with no migration, and stops
	 * being a special case the moment it is re-saved. Every caller goes through
	 * here rather than reading the option, so the gate, the portal and the
	 * compliance screen cannot disagree about what "studio-wide" means.
	 *
	 * @return int[]
	 */
	public static function studio_waiver_ids(): array {
		$stored = SettingsManager::get( 'general.studio_waiver_id', 0 );

		$ids = array_map( 'absint', is_array( $stored ) ? $stored : [ $stored ] );

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Does this waiver apply to everyone, regardless of what they booked? */
	public static function is_studio_wide( int $waiver_id ): bool {
		return $waiver_id > 0 && in_array( $waiver_id, self::studio_waiver_ids(), true );
	}

	/**
	 * Returns waiver content suitable for rendering inline in the booking form.
	 *
	 * @return array{id: int, title: string, content: string, version: string, form_backed: bool}|null
	 */
	public static function get_waiver_for_display( int $waiver_id ): ?array {
		$post = get_post( $waiver_id );
		// The publish check matters: this feeds a public REST endpoint, so a
		// draft/private waiver must not be readable by walking ids.
		if ( null === $post || 'ggrove_waiver' !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		return [
			'id'      => $waiver_id,
			'title'   => $post->post_title,
			'content' => apply_filters( 'the_content', $post->post_content ),
			'version' => (string) ( get_post_meta( $waiver_id, 'gg_waiver_version', true ) ?: '' ),
			// 🚨 A consumer MUST NOT render a signature control for a form-backed
			// waiver. Its `content` is an introduction, not the agreement — the
			// clauses, initials and consent choices live in the form. Taking a
			// signature against this text would record an attestation to nothing
			// while making the person look compliant, which for a legally
			// operative agreement is worse than having no portal surface at all.
			'form_backed' => self::is_form_backed( $waiver_id ),
		];
	}

	/**
	 * Returns the required-waiver IDs the client has not (validly) signed for
	 * the given class. Empty array = nothing outstanding. Clients without a
	 * record (id 0) are never gated here — that mirrors the drop-in gate,
	 * where a guest's client row is created before the check runs.
	 *
	 * @return int[]
	 */
	public static function unsigned_waiver_ids_for( int $client_id, int $class_id ): array {
		if ( $client_id <= 0 ) {
			return [];
		}

		$unsigned = [];
		foreach ( self::get_required_waiver_ids( $class_id ) as $wid ) {
			if ( ! self::has_valid_signature( $client_id, $wid ) ) {
				$unsigned[] = $wid;
			}
		}

		return $unsigned;
	}

	/**
	 * Does the studio's guest policy waive the waiver gate for this client?
	 *
	 * `booking.guest_waiver_mode = pending` lets a person who books WITHOUT an
	 * account (a guest row, `is_guest = 1`) through the gate and records them
	 * as owing a signature instead. BookingService Step 2d and the appointment
	 * gate always honoured it; the course and pack rails did not, so the same
	 * guest was waved through a drop-in and stopped at a course. Every
	 * pre-charge rail now asks here (1.188.0).
	 */
	public static function guest_gate_waived( int $client_id ): bool {
		if ( $client_id <= 0 ) {
			return false;
		}

		if ( 'pending' !== (string) SettingsManager::get( 'booking.guest_waiver_mode', 'require' ) ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- single flag read; table via DbTables.
		return 1 === (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT is_guest FROM %i WHERE id = %d', \GatherGrove\Booking\Models\DbTables::clients(), $client_id )
		);
	}

	/**
	 * The waivers a checkout rail must refuse on: {@see unsigned_waiver_ids_for()}
	 * with the studio's guest policy applied. Empty when nothing is owed OR the
	 * guest policy lets this person book now and sign later — in which case the
	 * fulfilment booking is flagged by BookingService Step 2d and the reminder
	 * sweep chases the signature.
	 *
	 * ⚠ Use this on a GATE only. Anything that reports what is owed (guest-seat
	 * notes, emails, rosters) keeps calling unsigned_waiver_ids_for(), because a
	 * waived gate does not mean the waiver is signed.
	 *
	 * @return int[]
	 */
	public static function gate_unsigned_waiver_ids_for( int $client_id, int $class_id ): array {
		if ( self::guest_gate_waived( $client_id ) ) {
			return [];
		}

		return self::unsigned_waiver_ids_for( $client_id, $class_id );
	}

	/**
	 * A client's standing on one waiver, for display: is the latest signature
	 * valid, when was it made, and when does it stop being valid ('' = never).
	 * Dates are UTC 'Y-m-d H:i:s' strings, '' when absent.
	 *
	 * @return array{valid: bool, signed_at: string, valid_until: string}
	 */
	public static function signature_status( int $client_id, int $waiver_id ): array {
		$sig = $client_id > 0 && $waiver_id > 0 ? WaiverSignature::find_latest( $client_id, $waiver_id ) : null;

		$status = [
			'valid'       => self::has_valid_signature_row( $sig, $waiver_id ),
			'signed_at'   => null !== $sig ? (string) ( $sig->signed_at ?? '' ) : '',
			'valid_until' => '',
		];

		$valid_for_days = get_post_meta( $waiver_id, 'gg_waiver_valid_for_days', true );
		if ( '' !== $status['signed_at'] && '' !== $valid_for_days && null !== $valid_for_days && (int) $valid_for_days > 0 ) {
			$signed_ts = strtotime( $status['signed_at'] . ' UTC' );
			if ( false !== $signed_ts ) {
				$status['valid_until'] = gmdate( 'Y-m-d H:i:s', $signed_ts + ( (int) $valid_for_days * DAY_IN_SECONDS ) );
			}
		}

		return $status;
	}

	/**
	 * Builds the standard gg_waiver_required REST error (403) carrying the
	 * waiver content, matching the shape BookingsController returns for the
	 * drop-in flow — every checkout surface renders the same inline signing
	 * flow off this payload (body.data.waivers).
	 *
	 * @param int[] $unsigned_waiver_ids
	 * @param int   $client_id The client the signature must land on. Carries
	 *                         the guest signing credential back to the browser
	 *                         (see issue_sign_token()); 0 for logged-in-only
	 *                         surfaces, which authenticate by session instead.
	 */
	public static function rest_waiver_required_error( array $unsigned_waiver_ids, int $class_id, int $client_id = 0 ): \WP_Error {
		$waivers_for_display = [];
		foreach ( $unsigned_waiver_ids as $wid ) {
			$waiver = self::get_waiver_for_display( (int) $wid );
			if ( null !== $waiver ) {
				// A form-backed waiver cannot be signed inline — completing an
				// agreement with initials and consent choices is not something
				// that happens inside a checkout modal. Send the booker to the
				// form instead, addressed to the client the gate already
				// resolved, so the submission names them.
				//
				// The booking deliberately does NOT auto-resume afterwards: the
				// intercept-and-replay arc assumes signing takes seconds, and
				// pretending a multi-step agreement fits that shape would strand
				// people mid-checkout. They come back and book.
				$waiver['form_url'] = $waiver['form_backed']
					? self::signing_url_for( (int) $wid, $client_id )
					: '';

				$waivers_for_display[] = $waiver;
			}
		}

		return new \WP_Error(
			'gg_waiver_required',
			__( 'Please sign the required waiver(s) before booking.', 'gather-grove-booking' ),
			[
				'status'  => 403,
				'waivers' => $waivers_for_display,
				'data'    => self::attach_sign_token( [
					'waiver_ids' => array_map( 'absint', $unsigned_waiver_ids ),
					'class_id'   => $class_id,
					'client_id'  => $client_id,
				] ),
			]
		);
	}

	/**
	 * Records a signature for a client. Returns the new row ID or 0 on failure.
	 *
	 * @param string $entry_uuid The Forms submission behind this signature, when
	 *                           the waiver delegates to a form. See
	 *                           {@see WaiverSignature::create()}.
	 */
	public static function sign( int $client_id, int $waiver_id, string $version, string $ip, string $entry_uuid = '' ): int {
		$post = get_post( $waiver_id );
		if ( null === $post || 'ggrove_waiver' !== $post->post_type ) {
			return 0;
		}

		$active = get_post_meta( $waiver_id, 'gg_waiver_active', true );
		if ( '1' !== $active ) {
			return 0;
		}

		$current_version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( $version !== $current_version ) {
			return 0;
		}

		return WaiverSignature::create( $client_id, $waiver_id, $version, $ip, 'online', $entry_uuid );
	}

	/* ---------------------------------------------------------------------
	 * Form-as-Waiver — a waiver may delegate its content to a GG Forms form.
	 *
	 * A signed liability agreement IS a waiver; it just happens to need
	 * answers. `ggrove_waiver` renders content and takes exactly one
	 * signature — no fields, no initials, no consent choices — which is why
	 * an agreement like Inspire Roots' had to be built in Forms and then had
	 * nowhere to appear in the portal.
	 *
	 * The waiver DELEGATES rather than the form growing a fourth gate.
	 * Waivers, application gates (rule 152) and intake forms (rule 154) are
	 * already three overlapping mechanisms; a fourth would be one more thing
	 * to keep in sync. Because the signature row is still written the ordinary
	 * way, `has_valid_signature()` needs no change — so the booking gate, the
	 * portal badge, the compliance screen, versioning and expiry all keep
	 * working with no new logic anywhere.
	 * ------------------------------------------------------------------ */

	/**
	 * Signs every waiver a client currently owes that CAN be signed by a plain
	 * agree-and-sign control, and returns how many were recorded.
	 *
	 * 🚨 **A form-backed waiver is skipped, always.** Its agreement — the
	 * clauses, the initials, the consent choices — lives in a form that has not
	 * been filled in; the text a signing surface can show is only an
	 * introduction. Recording a signature against it would attest to nothing
	 * while marking the family compliant, which for a legally operative
	 * agreement is worse than having no signing surface at all.
	 *
	 * This lives here rather than inline in the reminder-page controller so the
	 * rule is reachable by a test. A skip buried in a private method behind an
	 * `exit` is a rule nothing can check, and an unchecked rule is one that
	 * quietly stops holding — which is exactly the failure this method exists to
	 * prevent.
	 *
	 * Delegates each write to {@see self::sign()}, which re-validates that the
	 * waiver is active and the version current (rule 73), so a waiver revised
	 * between a reminder going out and the link being clicked records the
	 * version actually shown, or nothing at all.
	 */
	public static function sign_all_owed( int $client_id, string $ip ): int {
		if ( $client_id <= 0 ) {
			return 0;
		}

		$signed = 0;

		foreach ( WaiverComplianceService::waivers_owed_by( $client_id ) as $waiver_id ) {
			$waiver_id = (int) $waiver_id;

			if ( self::is_form_backed( $waiver_id ) ) {
				continue;
			}

			$version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
			if ( '' === $version ) {
				continue;
			}

			if ( self::sign( $client_id, $waiver_id, $version, $ip ) > 0 ) {
				++$signed;
			}
		}

		return $signed;
	}

	/** The form a waiver delegates its content to, or '' when it has none. */
	public static function form_uuid( int $waiver_id ): string {
		if ( $waiver_id <= 0 ) {
			return '';
		}

		return (string) ( get_post_meta( $waiver_id, 'gg_waiver_form_uuid', true ) ?: '' );
	}

	/** Where that form is embedded. '' when unset. */
	public static function form_page_url( int $waiver_id ): string {
		if ( $waiver_id <= 0 ) {
			return '';
		}

		return (string) ( get_post_meta( $waiver_id, 'gg_waiver_form_page_url', true ) ?: '' );
	}

	/**
	 * Is this waiver signed by completing a form rather than by the ordinary
	 * content+signature modal?
	 *
	 * Requires BOTH the form and the page it lives on. A waiver naming a form
	 * with nowhere to reach it cannot be signed at all, and answering true would
	 * render a "Review & Sign" control that goes nowhere — so an incomplete
	 * configuration reads as an ordinary waiver instead of a broken one.
	 */
	public static function is_form_backed( int $waiver_id ): bool {
		return '' !== self::form_uuid( $waiver_id ) && '' !== self::form_page_url( $waiver_id );
	}

	/**
	 * The reverse lookup: which active, published waivers delegate to this form?
	 *
	 * Answered with a meta query rather than a stored back-reference so the
	 * waiver stays the single writer of the relationship — two ends that can be
	 * edited independently would eventually disagree, and the disagreement would
	 * surface as a family's signature quietly not being recorded.
	 *
	 * Returns a list because nothing stops two waivers naming one form (a studio
	 * duplicating an agreement per programme, say). Each is then satisfied on its
	 * own terms.
	 *
	 * @return int[]
	 */
	public static function waiver_ids_for_form( string $form_uuid ): array {
		if ( '' === $form_uuid ) {
			return [];
		}

		$ids = get_posts( [
			'post_type'        => 'ggrove_waiver',
			'post_status'      => 'publish',
			'posts_per_page'   => 50,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
			'meta_query'       => [
				[
					'key'   => 'gg_waiver_form_uuid',
					'value' => $form_uuid,
				],
			],
		] );

		if ( ! is_array( $ids ) ) {
			return [];
		}

		// An inactive waiver must not take signatures — `sign()` refuses one
		// anyway, but filtering here means the bridge never even tries and the
		// log stays free of failures that are really just a switched-off waiver.
		return array_values( array_filter(
			array_map( 'absint', $ids ),
			static function ( int $id ): bool {
				return '1' === get_post_meta( $id, 'gg_waiver_active', true );
			}
		) );
	}

	/**
	 * The URL a given member should be sent to in order to sign a form-backed
	 * waiver — the form's page, addressed to THEM.
	 *
	 * This is what makes the per-child link reachable by a real person. Without
	 * it {@see ChildFormLinkBridge::form_url()} is a mechanism nobody can get to:
	 * the family opens the plain page, the entry arrives naming no one, and the
	 * signature has no member to land on.
	 *
	 * Returns '' when the waiver is not form-backed or the member cannot be
	 * resolved, so a caller never renders a link that goes nowhere.
	 */
	public static function signing_url_for( int $waiver_id, int $client_id ): string {
		if ( ! self::is_form_backed( $waiver_id ) ) {
			return '';
		}

		return ChildFormLinkBridge::form_url( self::form_page_url( $waiver_id ), $client_id );
	}
}
