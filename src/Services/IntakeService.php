<?php
/**
 * Pre-booking intake forms — the required-answers gate (docs/intake-forms-spec.md).
 *
 * A Booking offering — a class, a package, or an appointment service — can
 * declare "requires an intake form" by storing a GG Forms form uuid; the
 * booking/purchase then additionally requires a COMPLETED submission of that
 * form in the same flow. Nobody is screened, approved, or made to wait (that
 * is the application gate, {@see ApplicationGateService}); the studio is
 * simply guaranteed the answers before the session.
 *
 * The proof of submission is possession of the entry uuid: Forms returns it
 * to the submitting browser, Booking's intake step passes it back on the
 * booking payload, and the gate verifies it through Forms' read-only seam —
 *
 *     apply_filters( 'gather_grove/forms/entry_lookup', null, $entry_uuid )
 *         → ?{ entry_uuid, form_uuid, form_id, created_at, user_id, email, context }
 *
 * — matching the summary's form_uuid against the subject's configured form.
 * Because possession, not identity, is the proof, the gate works for guests
 * with no WP account (unlike the application gate's user-meta redemption
 * stash, kickoff D6). A secondary identity path
 * ({@see self::satisfied_by_identity()}, Forms' `entry_search` seam) covers
 * the hosted course-checkout rail and lets a logged-in booker who already
 * submitted skip re-entry.
 *
 * Consumption is per-transaction and Booking-side: a verified uuid is
 * recorded on the completed row (`gg_bookings.intake_entry_uuid` /
 * `gg_client_packages.intake_entry_uuid`) and a recorded uuid can never
 * satisfy another booking. A failed booking (capacity, card decline) records
 * nothing, so the uuid stays valid for the retry/replay.
 *
 * All Forms traffic is hook-shaped (filter names + payloads, never Forms
 * classes — rule 152's posture); Forms being inactive leaves the filters
 * unanswered and the gate applies the studio-wide fallback
 * (`booking.intake_fallback`, 'block' default / 'open').
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use WP_Error;

final class IntakeService {

	public const TYPE_CLASS   = 'class';
	public const TYPE_PACKAGE = 'package';
	public const TYPE_SERVICE = 'service';

	public const META_CLASS_FORM   = 'gg_class_intake_form';
	public const META_PACKAGE_FORM = 'gg_package_intake_form';
	public const META_SERVICE_FORM = 'gg_service_intake_form';

	public const META_CLASS_PAGE   = 'gg_class_intake_page_url';
	public const META_PACKAGE_PAGE = 'gg_package_intake_page_url';
	public const META_SERVICE_PAGE = 'gg_service_intake_page_url';

	public const FALLBACK_BLOCK = 'block';
	public const FALLBACK_OPEN  = 'open';

	/** Forms' read-only entry-by-uuid seam (Forms v1.10 §1). Name only — never a Forms class. */
	public const LOOKUP_FILTER = 'gather_grove/forms/entry_lookup';

	/** Forms' read-only latest-entry-by-identity seam (Forms v1.10 §1). */
	public const SEARCH_FILTER = 'gather_grove/forms/entry_search';

	/**
	 * Per-surface wiring: the owning post type, the intake metas, and the
	 * scalar placement hint the rendered form shortcode carries (stored in
	 * the entry's context; `entry_search` matches on it). Deliberately the
	 * same hint keys as the application gate so one form page serves both.
	 *
	 * @var array<string, array{post_type: string, form_meta: string, page_meta: string, hint: string}>
	 */
	private const SURFACES = [
		self::TYPE_CLASS   => [
			'post_type' => 'ggrove_class',
			'form_meta' => self::META_CLASS_FORM,
			'page_meta' => self::META_CLASS_PAGE,
			'hint'      => 'class_id',
		],
		self::TYPE_PACKAGE => [
			'post_type' => 'ggrove_package',
			'form_meta' => self::META_PACKAGE_FORM,
			'page_meta' => self::META_PACKAGE_PAGE,
			'hint'      => 'package_id',
		],
		self::TYPE_SERVICE => [
			'post_type' => 'ggrove_service',
			'form_meta' => self::META_SERVICE_FORM,
			'page_meta' => self::META_SERVICE_PAGE,
			'hint'      => 'service_id',
		],
	];

	// ---------------------------------------------------------------------------
	// Gate configuration reads
	// ---------------------------------------------------------------------------

	/**
	 * The intake types this service knows, for callers iterating surfaces.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array_keys( self::SURFACES );
	}

	/**
	 * The scalar placement hint attribute for a type ('class_id' etc.).
	 */
	public static function hint_att( string $type ): string {
		return self::SURFACES[ $type ]['hint'] ?? '';
	}

	/**
	 * The intake form uuid for a target ('' = no intake). Validates the post
	 * exists under the surface's post type so a stale id can't gate anything.
	 * Stored scalar — never an array (the 1.93.0 required-waiver array-cast
	 * lesson).
	 */
	public static function form_uuid( string $type, int $post_id ): string {
		$surface = self::SURFACES[ $type ] ?? null;
		if ( null === $surface || $post_id <= 0 || $surface['post_type'] !== get_post_type( $post_id ) ) {
			return '';
		}
		$uuid = get_post_meta( $post_id, $surface['form_meta'], true );
		return is_string( $uuid ) ? trim( $uuid ) : '';
	}

	/**
	 * Does this offering require an intake submission?
	 */
	public static function is_required( string $type, int $post_id ): bool {
		return '' !== self::form_uuid( $type, $post_id );
	}

	/**
	 * The studio page hosting the intake form standalone (the hosted-rail
	 * redirect target + a no-JS fallback destination), e.g. a page carrying
	 * `[gather_grove_form id="<uuid>" service_id="64"]`. '' = none configured.
	 */
	public static function intake_page_url( string $type, int $post_id ): string {
		$surface = self::SURFACES[ $type ] ?? null;
		if ( null === $surface || $post_id <= 0 ) {
			return '';
		}
		return (string) get_post_meta( $post_id, $surface['page_meta'], true );
	}

	/**
	 * The studio-wide fallback when Forms cannot answer (inactive / seam
	 * unregistered): 'block' (default) or 'open'.
	 */
	public static function fallback(): string {
		$fallback = (string) SettingsManager::get( 'booking.intake_fallback', self::FALLBACK_BLOCK );
		return self::FALLBACK_OPEN === $fallback ? self::FALLBACK_OPEN : self::FALLBACK_BLOCK;
	}

	/**
	 * Is the Forms lookup seam present to verify entries? The filter
	 * registration is the contract (Forms ≥ 1.10 registers it at boot); the
	 * class_exists is a belt-and-braces secondary signal.
	 */
	public static function forms_active(): bool {
		return has_filter( self::LOOKUP_FILTER )
			|| class_exists( '\GatherGrove\Forms\Entries\EntryLookup' );
	}

	// ---------------------------------------------------------------------------
	// Verification
	// ---------------------------------------------------------------------------

	/**
	 * The single gate resolution every enforcement seat calls: does this
	 * booking/purchase attempt satisfy the target's intake requirement?
	 *
	 *   - `pass` + entry_uuid '' — no intake required (or Forms absent with
	 *     fallback 'open'); nothing to record.
	 *   - `pass` + entry_uuid    — satisfied; the caller records the uuid on
	 *     the completed row (consumption).
	 *   - `fail` + error_code 'intake_required' + reason — refuse; the REST
	 *     layer maps this to {@see self::rest_intake_required_error()}.
	 *
	 * Resolution order: the presented uuid (possession proof, guest-safe),
	 * then the identity path ({@see self::satisfied_by_identity()}) so a
	 * booker who already submitted — on the intake page, or in a flow that
	 * lost the uuid — is not asked twice for an unconsumed entry.
	 *
	 * @param string                               $entry_uuid Client-presented entry uuid ('' = none).
	 * @param array{email: string, user_id: int}   $identity   Booker identity for the fallback search.
	 *
	 * @return array{status: 'pass'|'fail', entry_uuid: string, error_code?: string, reason?: string}
	 */
	public static function resolve( string $type, int $post_id, string $entry_uuid, array $identity ): array {
		if ( ! self::is_required( $type, $post_id ) ) {
			return [
				'status'     => 'pass',
				'entry_uuid' => '',
			];
		}

		if ( ! self::forms_active() ) {
			if ( self::FALLBACK_OPEN === self::fallback() ) {
				return [
					'status'     => 'pass',
					'entry_uuid' => '',
				];
			}
			return [
				'status'     => 'fail',
				'entry_uuid' => '',
				'error_code' => 'intake_required',
				'reason'     => sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'This booking requires a short intake form, and forms are currently unavailable. Please contact %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
			];
		}

		$entry_uuid = trim( $entry_uuid );
		if ( '' !== $entry_uuid && null !== self::verify_entry( $entry_uuid, $type, $post_id ) ) {
			return [
				'status'     => 'pass',
				'entry_uuid' => $entry_uuid,
			];
		}

		$found = self::satisfied_by_identity( $type, $post_id, $identity );
		if ( '' !== $found ) {
			return [
				'status'     => 'pass',
				'entry_uuid' => $found,
			];
		}

		return [
			'status'     => 'fail',
			'entry_uuid' => '',
			'error_code' => 'intake_required',
			'reason'     => __( 'Please answer a few quick questions before completing this booking.', 'gather-grove-booking' ),
		];
	}

	/**
	 * Verify a presented entry uuid against the target's configured intake
	 * form via Forms' lookup seam: the entry must exist (completed — Forms
	 * never answers partials/spam), belong to the CONFIGURED form, and not
	 * already be consumed by another booking/purchase. Returns Forms' entry
	 * summary, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function verify_entry( string $entry_uuid, string $type, int $post_id ): ?array {
		$form_uuid = self::form_uuid( $type, $post_id );
		if ( '' === $form_uuid || '' === trim( $entry_uuid ) ) {
			return null;
		}

		/** This filter is documented in {@see self::LOOKUP_FILTER}. */
		$summary = apply_filters( self::LOOKUP_FILTER, null, trim( $entry_uuid ) );
		if ( ! is_array( $summary ) || (string) ( $summary['form_uuid'] ?? '' ) !== $form_uuid ) {
			return null;
		}

		if ( self::is_entry_consumed( trim( $entry_uuid ) ) ) {
			return null;
		}

		return $summary;
	}

	/**
	 * The identity path: the booker's latest unconsumed submission of the
	 * target's intake form, matched on the surface's scalar hint so a form
	 * shared across offerings only satisfies the one it was filled in for.
	 * Returns the entry uuid, or '' when none.
	 *
	 * @param array{email: string, user_id: int} $identity
	 */
	public static function satisfied_by_identity( string $type, int $post_id, array $identity ): string {
		$form_uuid = self::form_uuid( $type, $post_id );
		if ( '' === $form_uuid ) {
			return '';
		}
		if ( '' === (string) ( $identity['email'] ?? '' ) && (int) ( $identity['user_id'] ?? 0 ) <= 0 ) {
			return '';
		}

		/** This filter is documented in {@see self::SEARCH_FILTER}. */
		$summary = apply_filters(
			self::SEARCH_FILTER,
			null,
			$form_uuid,
			$identity,
			[ self::hint_att( $type ) => (string) $post_id ]
		);

		if ( ! is_array( $summary ) ) {
			return '';
		}

		$entry_uuid = (string) ( $summary['entry_uuid'] ?? '' );
		if ( '' === $entry_uuid || self::is_entry_consumed( $entry_uuid ) ) {
			return '';
		}

		return $entry_uuid;
	}

	/**
	 * Has this entry already been recorded against a completed booking or
	 * package purchase? Consumption is per-transaction: each booking needs a
	 * fresh submission.
	 */
	public static function is_entry_consumed( string $entry_uuid ): bool {
		if ( '' === $entry_uuid ) {
			return false;
		}

		global $wpdb;

		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE intake_entry_uuid = %s LIMIT 1',
				DbTables::bookings(),
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from DbTables.
				$entry_uuid
			)
		);
		if ( null !== $found ) {
			return true;
		}

		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE intake_entry_uuid = %s LIMIT 1',
				DbTables::client_packages(),
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from DbTables.
				$entry_uuid
			)
		);
		return null !== $found;
	}

	// ---------------------------------------------------------------------------
	// Surfaces
	// ---------------------------------------------------------------------------

	/**
	 * What a booking surface needs to run the intake step, or null when the
	 * target needs none (not required, or Forms absent with fallback 'open').
	 *
	 *   - `blocked` true: Forms absent + fallback 'block' — the surface
	 *     renders an unavailable notice (the server gate refuses regardless).
	 *   - `satisfied_entry_uuid`: a pre-existing unconsumed submission by
	 *     this identity — the surface may skip the step and send this uuid
	 *     with the payload.
	 *
	 * @param array{email: string, user_id: int} $identity
	 * @return array{form_uuid: string, page_url: string, hint_att: string, blocked: bool, satisfied_entry_uuid: string}|null
	 */
	public static function frontend_config( string $type, int $post_id, array $identity ): ?array {
		if ( ! self::is_required( $type, $post_id ) ) {
			return null;
		}

		if ( ! self::forms_active() ) {
			if ( self::FALLBACK_OPEN === self::fallback() ) {
				return null;
			}
			return [
				'form_uuid'            => '',
				'page_url'             => '',
				'hint_att'             => self::hint_att( $type ),
				'blocked'              => true,
				'satisfied_entry_uuid' => '',
			];
		}

		return [
			'form_uuid'            => self::form_uuid( $type, $post_id ),
			'page_url'             => self::intake_page_url( $type, $post_id ),
			'hint_att'             => self::hint_att( $type ),
			'blocked'              => false,
			'satisfied_entry_uuid' => self::satisfied_by_identity( $type, $post_id, $identity ),
		];
	}

	/**
	 * The 403 the REST layer answers an unsatisfied intake with. `data.intake`
	 * carries what the frontend needs to recover inline (reveal/render the
	 * form, then replay the payload with `intake_entry_uuid` attached).
	 */
	public static function rest_intake_required_error( string $type, int $post_id, string $reason = '' ): WP_Error {
		return new WP_Error(
			'gg_intake_required',
			'' !== $reason ? $reason : __( 'Please answer a few quick questions before completing this booking.', 'gather-grove-booking' ),
			[
				'status' => 403,
				'intake' => [
					'type'      => $type,
					'id'        => $post_id,
					'form_uuid' => self::form_uuid( $type, $post_id ),
					'page_url'  => self::intake_page_url( $type, $post_id ),
					'hint_att'  => self::hint_att( $type ),
				],
			]
		);
	}
}
