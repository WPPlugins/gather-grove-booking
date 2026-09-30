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
			// Since #307/#308 this is {@see self::delegates_to_form()}: a form
			// with no page is still a form waiver, completed inline at checkout.
			'form_backed' => self::delegates_to_form( $waiver_id ),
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
	 * @param string $message  Refusal text; '' = the standard one. The
	 *                         appointment rail passes BookingService's own.
	 */
	public static function rest_waiver_required_error( array $unsigned_waiver_ids, int $class_id, int $client_id = 0, string $message = '', array $entry_refusals = [] ): \WP_Error {
		$waivers_for_display = [];
		$unavailable         = [];
		foreach ( $unsigned_waiver_ids as $wid ) {
			$waiver = self::get_waiver_for_display( (int) $wid );
			if ( null === $waiver ) {
				continue;
			}

			if ( $waiver['form_backed'] ) {
				// #308: a form waiver is completed INLINE — the checkout fetches
				// the form (GET /waivers/{id}/form), waits for the submission
				// and replays with `waiver_entries`. When that cannot happen
				// (Forms off / too old, form gone, form takes a payment) the
				// booking is BLOCKED; it never falls back to a checkbox.
				$status = FormsBridge::waiver_form_status( (int) $wid );
				if ( FormsBridge::STATUS_OK !== $status ) {
					$unavailable[ (int) $wid ] = $status;
					continue;
				}

				$waiver['form_uuid'] = self::form_uuid( (int) $wid );
			}

			// 🚨 #307: the emailed/portal link carries a PERMANENT per-client
			// credential (gg_for_token). It is handed out only to a request
			// that is authenticated as that client, or as someone who manages
			// them — never to a guest checkout, where the client row was
			// resolved from a typed email. Checkout itself no longer needs it:
			// the form is completed inline.
			$waiver['form_url'] = $waiver['form_backed'] && self::may_receive_form_link( $client_id )
				? self::signing_url_for( (int) $wid, $client_id )
				: '';

			$waivers_for_display[] = $waiver;
		}

		if ( [] !== $unavailable ) {
			return self::rest_waiver_unavailable_error( $unavailable );
		}

		$data = [
			'waiver_ids' => array_map( 'absint', $unsigned_waiver_ids ),
			'class_id'   => $class_id,
			'client_id'  => $client_id,
		];
		if ( [] !== $entry_refusals ) {
			// Why a presented form entry was not accepted, per waiver id — the
			// checkout's loop guard shows this instead of the form again.
			$data['entry_refusals'] = array_map( 'sanitize_key', $entry_refusals );
		}

		return new \WP_Error(
			'gg_waiver_required',
			'' !== $message ? $message : __( 'Please sign the required waiver(s) before booking.', 'gather-grove-booking' ),
			[
				'status'  => 403,
				'waivers' => $waivers_for_display,
				'data'    => self::attach_sign_token( $data ),
			]
		);
	}

	/**
	 * The refusal when a required form waiver cannot be shown in checkout
	 * (#308, owner decision: block, never the checkbox). Logged with the
	 * waiver and form so staff can find it; the live admin notice
	 * ({@see \GatherGrove\Booking\Admin\Notices\WaiverFormUnavailableNotice})
	 * names them too.
	 *
	 * @param array<int, string> $unavailable waiver_id => FormsBridge status.
	 */
	public static function rest_waiver_unavailable_error( array $unavailable ): \WP_Error {
		foreach ( $unavailable as $waiver_id => $status ) {
			\GatherGrove\Booking\Utilities\Logger::warning( 'Form waiver could not be shown in checkout — booking blocked', [
				'waiver_id' => (int) $waiver_id,
				'form_uuid' => self::form_uuid( (int) $waiver_id ),
				'status'    => $status,
			] );
		}

		return new \WP_Error(
			'gg_waiver_unavailable',
			FormsBridge::unavailable_message(),
			[
				'status'     => 403,
				'waiver_ids' => array_map( 'absint', array_keys( $unavailable ) ),
			]
		);
	}

	/* ---------------------------------------------------------------------
	 * Inline form waivers (#308) — redeeming a Forms entry at checkout.
	 * ------------------------------------------------------------------ */

	/**
	 * Entry-context key carrying the email a guest typed at checkout, set by
	 * GET /waivers/{id}/form. See {@see self::entry_refusal()}.
	 */
	public const SIGNER_EMAIL_CONTEXT = 'gg_signer_email';

	/** How old a presented form entry may be (owner decision, #308). */
	public const FORM_ENTRY_MAX_AGE = DAY_IN_SECONDS;

	/** At most this many entries are considered per request. */
	private const MAX_ENTRIES = 10;

	/**
	 * `waiver_entries` off a request, normalised to
	 * `[ [ 'waiver_id' => int, 'entry_uuid' => string ], … ]`. Anything
	 * malformed is dropped; the browser is never trusted to shape it.
	 *
	 * @param mixed $raw
	 * @return array<int, array{waiver_id: int, entry_uuid: string}>
	 */
	public static function normalize_form_entries( $raw ): array {
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : [];
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$waiver_id  = absint( $item['waiver_id'] ?? 0 );
			$entry_uuid = strtolower( trim( sanitize_text_field( (string) ( $item['entry_uuid'] ?? '' ) ) ) );
			if ( $waiver_id <= 0 || ! preg_match( '/^[a-f0-9-]{8,64}$/', $entry_uuid ) ) {
				continue;
			}
			$out[ $waiver_id ] = [ 'waiver_id' => $waiver_id, 'entry_uuid' => $entry_uuid ];
			if ( count( $out ) >= self::MAX_ENTRIES ) {
				break;
			}
		}

		return array_values( $out );
	}

	/**
	 * `waiver_agreements` off a request, normalised to
	 * `[ [ 'waiver_id' => int, 'version' => string ], … ]` (≤ 10, one per
	 * waiver). Garbage dropped.
	 *
	 * @param mixed $raw
	 * @return array<int, array{waiver_id: int, version: string}>
	 */
	public static function normalize_agreements( $raw ): array {
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : [];
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$waiver_id = absint( $item['waiver_id'] ?? 0 );
			$version   = substr( sanitize_text_field( (string) ( $item['version'] ?? '' ) ), 0, 64 );
			if ( $waiver_id <= 0 || '' === $version ) {
				continue;
			}
			$out[ $waiver_id ] = [ 'waiver_id' => $waiver_id, 'version' => $version ];
			if ( count( $out ) >= self::MAX_ENTRIES ) {
				break;
			}
		}

		return array_values( $out );
	}

	/**
	 * Record the agree-and-sign waivers a checkout's WAIVER-FIRST step
	 * collected, BEFORE the gate reads signatures (1.205.0, #313, rule 175).
	 *
	 * Why at the booking POST and not from the sign endpoint: a guest reads and
	 * agrees before payment, but has no client row yet — and creating an
	 * account before the checkout commits is exactly what we don't do. The
	 * agreement therefore travels on the checkout request and is written here,
	 * against the client the rail has just resolved (the typed-email guest
	 * row, the session member, or a `book_for` member the rail already
	 * authorised with can_manage()). That is the same person the 403 → sign
	 * token → sign fallback would have signed for, with the same authority,
	 * one round trip earlier.
	 *
	 * Each is recorded only when the waiver is published, active, does NOT
	 * delegate to a form (a form waiver is satisfied only by its entry, rule
	 * 174), and the version the person was shown is still the current one — a
	 * waiver revised mid-checkout records nothing and the gate's 403 shows the
	 * new text. A waiver already validly signed is skipped.
	 *
	 * @param mixed $raw_agreements `waiver_agreements` as posted.
	 * @return int[] Waiver ids signed now.
	 */
	public static function record_agreements( int $client_id, $raw_agreements ): array {
		$signed = [];
		if ( $client_id <= 0 ) {
			return $signed;
		}

		foreach ( self::normalize_agreements( $raw_agreements ) as $agreement ) {
			$waiver_id = $agreement['waiver_id'];
			$post      = get_post( $waiver_id );
			if ( null === $post || 'ggrove_waiver' !== $post->post_type || 'publish' !== $post->post_status
				|| '1' !== get_post_meta( $waiver_id, 'gg_waiver_active', true )
				|| self::delegates_to_form( $waiver_id )
				|| self::has_valid_signature( $client_id, $waiver_id )
			) {
				continue;
			}

			// 🚨 Only the text that exists NOW. A stale (revised mid-checkout)
			// or forged version is skipped here, explicitly — never written —
			// and the gate's ordinary 403 then shows the current text. (sign()
			// refuses a mismatch too; this keeps the rule visible at the seam
			// that takes client input.)
			if ( $agreement['version'] !== (string) get_post_meta( $waiver_id, 'gg_waiver_version', true ) ) {
				continue;
			}

			$ip = sanitize_text_field( wp_unslash( (string) ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) ) );
			// sign() re-checks active + the version (defence in depth).
			if ( self::sign( $client_id, $waiver_id, $agreement['version'], $ip ) > 0 ) {
				$signed[] = $waiver_id;
			}
		}

		if ( [] !== $signed ) {
			\GatherGrove\Booking\Utilities\Logger::info( 'Waiver(s) agreed before payment, recorded at checkout', [
				'client_id'  => $client_id,
				'waiver_ids' => $signed,
			] );
		}

		return $signed;
	}

	/**
	 * The waivers the waiver-first step should show for a checkout, in the
	 * 403's `waivers[]` shape (1.205.0, #313). Read-only, no side effects.
	 *
	 * 🚨 A GUEST (request not authenticated) gets the subject's required
	 * waivers WITHOUT any lookup — no email is taken — so this can never be
	 * used to learn whether someone has signed. A signed-in person gets only
	 * what they (or a `book_for` member they can_manage()) still owe; with
	 * nothing owed the checkout shows no extra step.
	 *
	 * @param int[] $required_ids The subject's required waiver ids.
	 * @return array{waivers: array<int, array<string, mixed>>, blocked: bool, message: string}
	 */
	public static function owed_for_checkout( array $required_ids, int $book_for_client_id = 0 ): array {
		$user_id = self::authenticated_user_id();

		if ( $user_id > 0 ) {
			$client_id = ClientService::find_by_user_id( $user_id );
			if ( $client_id > 0 && $book_for_client_id > 0 && $book_for_client_id !== $client_id
				&& ClientService::household_enabled() && ClientService::can_manage( $client_id, $book_for_client_id )
			) {
				$client_id = $book_for_client_id;
			}
			if ( $client_id > 0 ) {
				$required_ids = array_values( array_filter(
					$required_ids,
					static fn( $wid ): bool => ! self::has_valid_signature( $client_id, (int) $wid )
				) );
			}
		} elseif ( 'pending' === (string) SettingsManager::get( 'booking.guest_waiver_mode', 'require' ) ) {
			// Guests book now and sign later under this policy (the gate lets
			// them through), so checkout asks nothing.
			return [ 'waivers' => [], 'blocked' => false, 'message' => '' ];
		}

		$waivers = [];
		foreach ( $required_ids as $wid ) {
			$display = self::get_waiver_for_display( (int) $wid );
			if ( null === $display ) {
				continue;
			}
			if ( $display['form_backed'] ) {
				if ( FormsBridge::STATUS_OK !== FormsBridge::waiver_form_status( (int) $wid ) ) {
					// Same verdict the gate would give — say so BEFORE payment.
					return [ 'waivers' => [], 'blocked' => true, 'message' => FormsBridge::unavailable_message() ];
				}
				$display['form_uuid'] = self::form_uuid( (int) $wid );
			}
			$display['form_url'] = '';
			$waivers[]           = $display;
		}

		return [ 'waivers' => $waivers, 'blocked' => false, 'message' => '' ];
	}

	/**
	 * Who is presenting form entries on this request: the account it
	 * AUTHENTICATED as ({@see self::authenticated_user_id()}), else the email
	 * the guest typed at checkout.
	 *
	 * @return array{user_id: int, email: string}
	 */
	public static function entry_identity( string $guest_email ): array {
		$user_id = self::authenticated_user_id();

		return [
			'user_id' => $user_id,
			'email'   => $user_id > 0 ? '' : strtolower( trim( sanitize_email( $guest_email ) ) ),
		];
	}

	/**
	 * Redeem the Forms entries a checkout presents as signatures for
	 * `$client_id`, BEFORE the waiver gate runs. Called by every rail
	 * (BookingService Step 2d — drop-ins and appointments —, purchase-and-book,
	 * subscribe-and-book, enrollment, the appointment bundle).
	 *
	 * Each entry is accepted only when ALL hold (possession of the uuid is the
	 * proof of submission, the rest binds it to this waiver and this person):
	 *   1. the waiver is published, active and delegates to a form;
	 *   2. Forms knows the entry and it belongs to THAT form;
	 *   3. its context names this waiver (`gg_waiver_id`);
	 *   4. it is less than 24h old;
	 *   5. no signature has been recorded from it yet;
	 *   6. identity: a signed-in request must be the entry's submitter
	 *      (`user_id`) AND be, or manage, the client being signed for; a guest's
	 *      typed email must equal the entry's email (case-insensitive).
	 * The entry is never looked up by email — only by the uuid presented.
	 *
	 * A waiver the client already holds a valid signature for is skipped (a
	 * member's own submission was recorded on `entry_created` already).
	 *
	 * @param array<int, array{waiver_id: int, entry_uuid: string}> $entries Normalised.
	 * @param array{user_id: int, email: string}                     $identity {@see self::entry_identity()}.
	 * @return array{signed: int[], refused: array<int, string>} refused = waiver_id => reason code.
	 */
	public static function redeem_form_entries( int $client_id, array $entries, array $identity ): array {
		$result = [ 'signed' => [], 'refused' => [] ];
		if ( $client_id <= 0 || [] === $entries ) {
			return $result;
		}

		foreach ( self::normalize_form_entries( $entries ) as $entry ) {
			$waiver_id = $entry['waiver_id'];

			if ( self::has_valid_signature( $client_id, $waiver_id ) ) {
				continue;
			}

			$reason = self::entry_refusal( $client_id, $waiver_id, $entry['entry_uuid'], $identity );
			if ( '' === $reason ) {
				$version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
				$ip      = sanitize_text_field( wp_unslash( (string) ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) ) );
				$row_id  = self::sign( $client_id, $waiver_id, $version, $ip, $entry['entry_uuid'] );
				if ( $row_id > 0 ) {
					$result['signed'][] = $waiver_id;
					\GatherGrove\Booking\Utilities\Logger::info( 'Form waiver redeemed at checkout', [
						'waiver_id'  => $waiver_id,
						'client_id'  => $client_id,
						'entry_uuid' => $entry['entry_uuid'],
					] );
					continue;
				}
				$reason = 'sign_failed';
			}

			$result['refused'][ $waiver_id ] = $reason;
			\GatherGrove\Booking\Utilities\Logger::warning( 'Form waiver entry refused at checkout', [
				'waiver_id'  => $waiver_id,
				'client_id'  => $client_id,
				'entry_uuid' => $entry['entry_uuid'],
				'reason'     => $reason,
			] );
		}

		return $result;
	}

	/**
	 * Why an entry cannot sign this waiver for this client, or '' when it can.
	 * See {@see self::redeem_form_entries()} for the rules.
	 *
	 * @param array{user_id?: int, email?: string} $identity
	 */
	private static function entry_refusal( int $client_id, int $waiver_id, string $entry_uuid, array $identity ): string {
		$post = get_post( $waiver_id );
		if ( null === $post || 'ggrove_waiver' !== $post->post_type || 'publish' !== $post->post_status
			|| '1' !== get_post_meta( $waiver_id, 'gg_waiver_active', true )
			|| ! self::delegates_to_form( $waiver_id )
		) {
			return 'not_form_waiver';
		}

		if ( false === has_filter( FormsBridge::LOOKUP_FILTER ) ) {
			return 'forms_unavailable';
		}

		/** Forms' entry lookup — see {@see IntakeService::LOOKUP_FILTER}. */
		$summary = apply_filters( FormsBridge::LOOKUP_FILTER, null, $entry_uuid );
		if ( ! is_array( $summary ) ) {
			return 'not_found';
		}

		if ( (string) ( $summary['form_uuid'] ?? '' ) !== self::form_uuid( $waiver_id ) ) {
			return 'form_mismatch';
		}

		$context = is_array( $summary['context'] ?? null ) ? $summary['context'] : [];
		if ( absint( $context['gg_waiver_id'] ?? 0 ) !== $waiver_id ) {
			return 'waiver_mismatch';
		}

		$created = strtotime( (string) ( $summary['created_at'] ?? '' ) . ' UTC' );
		if ( false === $created || $created < time() - self::FORM_ENTRY_MAX_AGE || $created > time() + HOUR_IN_SECONDS ) {
			return 'expired';
		}

		if ( null !== WaiverSignature::find_by_entry_uuid( $entry_uuid ) ) {
			return 'already_redeemed';
		}

		$user_id = (int) ( $identity['user_id'] ?? 0 );
		if ( $user_id > 0 ) {
			if ( (int) ( $summary['user_id'] ?? 0 ) !== $user_id ) {
				return 'identity_mismatch';
			}
			$actor_client_id = ClientService::find_by_user_id( $user_id );
			if ( $actor_client_id <= 0 ) {
				return 'identity_mismatch';
			}
			if ( $actor_client_id !== $client_id
				&& ! ( ClientService::household_enabled() && ClientService::can_manage( $actor_client_id, $client_id ) )
			) {
				return 'identity_mismatch';
			}
			// A household link on the entry names whom it is about; it must be
			// the person being booked, so one child's agreement never signs
			// for a sibling.
			$named = absint( $context[ ChildFormLinkBridge::CONTEXT_KEY ] ?? 0 );
			if ( $named > 0 && $named !== $client_id ) {
				return 'identity_mismatch';
			}
			return '';
		}

		// Guest. The signer email is the entry's email-field value when the form
		// has one (what the person actually typed on the agreement), else the
		// `gg_signer_email` the form route put in the entry's context from the
		// checkout email — a waiver form need not ask for an email at all
		// (The Paeony's does not). Either way it must equal the email typed at
		// THIS checkout, and an empty one is refused.
		//
		// Why a context value is enough: holding the random entry uuid —
		// returned by Forms only to the submitting browser — is the real proof
		// of submission, exactly as for intake forms (rule 154). The email
		// binding only stops an entry being moved to a different identity, and
		// a context value is no weaker than the typed checkout email it is
		// compared against, which is itself only typed.
		$email        = strtolower( trim( (string) ( $identity['email'] ?? '' ) ) );
		$entry_email  = strtolower( trim( (string) ( $summary['email'] ?? '' ) ) );
		$signer_email = '' !== $entry_email
			? $entry_email
			: strtolower( trim( (string) ( $context[ self::SIGNER_EMAIL_CONTEXT ] ?? '' ) ) );
		if ( '' === $email || '' === $signer_email || $email !== $signer_email ) {
			return 'email_mismatch';
		}

		return '';
	}

	/**
	 * The WP user this REST request was AUTHENTICATED as, captured before any
	 * callback ran.
	 *
	 * Several guest rails (enrollment, pack purchase, the appointment bundle)
	 * create an account from the typed email and then `wp_set_current_user()`
	 * to it so receipts reach the buyer. After that, `is_user_logged_in()` is
	 * true for a person who never proved anything — so any "is this request
	 * the client?" question that matters for a credential or a legal record
	 * must ask what the request authenticated as, not what the session says
	 * now. Null = not captured (a direct call outside a REST dispatch), in
	 * which case the live session is the answer.
	 */
	private static ?int $request_user_id = null;

	/**
	 * `rest_pre_dispatch` (priority 0): remember who the request authenticated
	 * as. Pass-through filter.
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public static function capture_request_user( $result ) {
		self::$request_user_id = get_current_user_id();

		return $result;
	}

	/** Test seam: forget the captured request user. */
	public static function reset_request_user_for_testing(): void {
		self::$request_user_id = null;
	}

	/** See {@see self::$request_user_id}. 0 = a logged-out request. */
	public static function authenticated_user_id(): int {
		return null !== self::$request_user_id ? self::$request_user_id : get_current_user_id();
	}

	/**
	 * May this request be handed a LONG-LIVED per-client form link
	 * ({@see ChildFormLinkBridge::form_url()}) for `$client_id`?
	 *
	 * Only when the request authenticated as that client, or as someone who
	 * manages them (a guardian booking for a dependent). A guest checkout never
	 * qualifies: its client row came from a typed email (#307).
	 */
	public static function may_receive_form_link( int $client_id ): bool {
		$user_id = self::authenticated_user_id();
		if ( $client_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		$actor_client_id = ClientService::find_by_user_id( $user_id );
		if ( $actor_client_id <= 0 ) {
			return false;
		}

		if ( $actor_client_id === $client_id ) {
			return true;
		}

		return ClientService::household_enabled() && ClientService::can_manage( $actor_client_id, $client_id );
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

			if ( self::delegates_to_form( $waiver_id ) ) {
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
	 * Does this waiver delegate its agreement to a Gather Grove Forms form?
	 *
	 * 🔑 THE predicate for everything that decides HOW a waiver may be
	 * satisfied: the checkout gates, the sign endpoint's refusal (409
	 * `gg_waiver_form_required`), bulk signing and every agree-and-sign
	 * surface. It asks only whether a form is named — the form PAGE is
	 * optional and matters only for emailed / portal links
	 * ({@see self::signing_url_for()}). A waiver naming a form is never
	 * signed by a checkbox, whether or not it also names a page.
	 */
	public static function delegates_to_form( int $waiver_id ): bool {
		return '' !== self::form_uuid( $waiver_id );
	}

	/**
	 * Can this form waiver be reached by a LINK — does it name both a form and
	 * the page that form is embedded on?
	 *
	 * ⚠ Not the "how is it signed" question — that is
	 * {@see self::delegates_to_form()}. Before #307 a waiver naming a form but
	 * no page read as an ORDINARY waiver, so the sign endpoint and bulk signing
	 * would record a checkbox signature against its introduction. Now the page
	 * only decides whether an emailed / portal link can be built; without one
	 * the form is completed inline at checkout.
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
