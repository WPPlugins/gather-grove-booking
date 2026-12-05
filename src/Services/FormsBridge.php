<?php
/**
 * The one adapter between Booking and Gather Grove Forms for inline form
 * waivers (#308).
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Everything Booking needs to know about Forms to complete a waiver's form
 * INSIDE checkout, asked in one place so the answer cannot drift between the
 * gate, the form route, the widgets and the admin notice.
 *
 * All Forms traffic stays hook-shaped (rule 152's posture): a version
 * constant, a shortcode, an action and filters — never a Forms class. The
 * Forms 1.33.0 contract this codes against:
 *
 *   - `do_action( 'gather_grove/forms/enqueue_form_assets', $form_uuid )` —
 *     bundle, brand CSS and Turnstile at page render, so a form fetched later
 *     over REST can mount.
 *   - `[gather_grove_form id="…" gg_waiver_id="N" gg_host="checkout"]` —
 *     extra atts become entry context; `gg_host=checkout` suppresses outcome
 *     and payment redirects.
 *   - `gather_grove/forms/entry_lookup` → `{form_uuid, created_at, user_id,
 *     email, context}`.
 *   - `apply_filters( 'gather_grove/forms/form_traits', null, $form_uuid )`
 *     → null (old / absent Forms, or an unknown uuid) or `{payment, redirect,
 *     render_mode, turnstile, status}`. `redirect` is only ever true for a
 *     conversational form; the shortcode renders only `active` forms.
 *     {@see self::form_traits()} is the one place that reads it.
 *
 * 🚨 **Unknown means unavailable.** Forms older than 1.33.0, Forms inactive,
 * a traits helper that does not answer, a form that is missing or archived,
 * or a form that takes a payment: every one of those makes a REQUIRED form
 * waiver impossible to complete inline, and the gate then BLOCKS the booking
 * ("This class needs a waiver we can't show right now…"). It never falls back
 * to a checkbox — a checkbox against a form waiver's introduction would
 * attest to nothing while marking the person compliant (#307).
 */
final class FormsBridge {

	/** Forms release that ships the inline-checkout contract above. */
	public const MIN_INLINE_VERSION = '1.33.0';

	/** Forms' version constant (gather-grove-forms.php). */
	private const VERSION_CONSTANT = 'GATHER_GROVE_FORMS_VERSION';

	/** Forms' public form shortcode. */
	public const SHORTCODE = 'gather_grove_form';

	/** Forms 1.33.0: enqueue a form's assets at page render. */
	public const ENQUEUE_ACTION = 'gather_grove/forms/enqueue_form_assets';

	/**
	 * Forms 1.33.0 (`GatherGrove\Forms\Forms\FormTraits::FILTER`):
	 * `apply_filters( FORM_TRAITS_FILTER, null, $form_uuid )` →
	 * `?array{payment: bool, redirect: bool, render_mode: string, turnstile: bool, status: string}`.
	 */
	public const FORM_TRAITS_FILTER = 'gather_grove/forms/form_traits';

	/** Forms' entry-by-uuid seam (same one IntakeService uses). */
	public const LOOKUP_FILTER = 'gather_grove/forms/entry_lookup';

	/** Why a form waiver cannot be completed inline right now. */
	public const STATUS_OK                = 'ok';
	public const STATUS_FORMS_UNAVAILABLE = 'forms_unavailable';
	public const STATUS_FORM_MISSING      = 'form_missing';
	public const STATUS_FORM_TAKES_PAYMENT = 'form_takes_payment';

	/** @var string|null Test seam: overrides the detected Forms version. */
	private static ?string $version_override = null;

	/** @var bool Has enqueue_for_all_active() already run this request? */
	private static bool $all_active_enqueued = false;

	/** Test seam. Null restores detection. Also forgets the once-per-request enqueue. */
	public static function set_version_for_testing( ?string $version ): void {
		self::$version_override    = $version;
		self::$all_active_enqueued = false;
	}

	/** The active Forms version, or '' when Forms is not loaded. */
	public static function forms_version(): string {
		if ( null !== self::$version_override ) {
			return self::$version_override;
		}

		return defined( self::VERSION_CONSTANT ) ? (string) constant( self::VERSION_CONSTANT ) : '';
	}

	/**
	 * Can Forms render a waiver's form inside checkout at all? Forms active,
	 * new enough, its shortcode registered and its lookup seam answering.
	 */
	public static function inline_supported(): bool {
		$version = self::forms_version();
		if ( '' === $version || version_compare( $version, self::MIN_INLINE_VERSION, '<' ) ) {
			return false;
		}

		return shortcode_exists( self::SHORTCODE ) && false !== has_filter( self::LOOKUP_FILTER );
	}

	/**
	 * What Forms says about a form: does it exist (not archived / trashed),
	 * does it take a payment, does any outcome redirect. Null = UNKNOWN (no
	 * traits helper answering — treated exactly like an old Forms).
	 *
	 * @return array{exists: bool, payment: bool, redirect: bool}|null
	 */
	public static function form_traits( string $form_uuid ): ?array {
		$form_uuid = trim( $form_uuid );
		if ( '' === $form_uuid || false === has_filter( self::FORM_TRAITS_FILTER ) ) {
			return null;
		}

		/** Forms 1.33.0 — see {@see self::FORM_TRAITS_FILTER}. */
		$raw = apply_filters( self::FORM_TRAITS_FILTER, null, $form_uuid );

		if ( null === $raw || false === $raw ) {
			// The helper answered and does not know this form.
			return [ 'exists' => false, 'payment' => false, 'redirect' => false ];
		}

		if ( ! is_array( $raw ) ) {
			return null;
		}

		// Forms' shortcode renders only `active` forms, so anything else
		// (archived, draft, …) cannot be shown in checkout.
		$status = strtolower( (string) ( $raw['status'] ?? 'active' ) );
		$exists = ( $raw['exists'] ?? true ) && 'active' === $status;

		return [
			'exists'   => (bool) $exists,
			'payment'  => (bool) ( $raw['payment'] ?? $raw['has_payment'] ?? $raw['takes_payment'] ?? false ),
			'redirect' => (bool) ( $raw['redirect'] ?? $raw['has_redirect'] ?? false ),
		];
	}

	/**
	 * Can this waiver's form be completed inline in checkout right now?
	 * {@see self::STATUS_OK}, or the reason it cannot.
	 */
	public static function waiver_form_status( int $waiver_id ): string {
		$form_uuid = WaiverService::form_uuid( $waiver_id );

		if ( ! self::inline_supported() ) {
			return self::STATUS_FORMS_UNAVAILABLE;
		}

		$traits = self::form_traits( $form_uuid );
		if ( null === $traits ) {
			return self::STATUS_FORMS_UNAVAILABLE;
		}

		if ( ! $traits['exists'] ) {
			return self::STATUS_FORM_MISSING;
		}

		// A waiver form may not carry a payment (owner decision, #308): it
		// would charge inside someone else's checkout. Refused, never run.
		if ( $traits['payment'] ) {
			return self::STATUS_FORM_TAKES_PAYMENT;
		}

		return self::STATUS_OK;
	}

	/** The customer-facing refusal when a required form waiver cannot be shown. */
	public static function unavailable_message(): string {
		return __( 'This class needs a waiver we can\'t show right now. Please contact the studio.', 'gather-grove-booking' );
	}

	/** Staff-facing reason text for a status, for the admin notice / editor. */
	public static function status_label( string $status ): string {
		switch ( $status ) {
			case self::STATUS_FORMS_UNAVAILABLE:
				return sprintf(
					/* translators: %s: minimum Gather Grove Forms version, e.g. 1.33.0 */
					__( 'Gather Grove Forms %s or later is not active, so the form cannot be shown in checkout.', 'gather-grove-booking' ),
					self::MIN_INLINE_VERSION
				);
			case self::STATUS_FORM_MISSING:
				return __( 'The form could not be found — it may have been archived or deleted.', 'gather-grove-booking' );
			case self::STATUS_FORM_TAKES_PAYMENT:
				return __( 'The form takes a payment. A waiver form cannot charge inside a booking, so checkout refuses it.', 'gather-grove-booking' );
			default:
				return '';
		}
	}

	/**
	 * Enqueue Forms' assets for every form waiver in `$waiver_ids`, so the
	 * form fetched later by GET /waivers/{id}/form can mount. No-op when Forms
	 * cannot do inline forms (the gate blocks those anyway).
	 *
	 * @param int[] $waiver_ids
	 */
	public static function enqueue_for_waivers( array $waiver_ids ): void {
		if ( ! self::inline_supported() ) {
			return;
		}

		$done = [];
		foreach ( $waiver_ids as $waiver_id ) {
			$form_uuid = WaiverService::form_uuid( (int) $waiver_id );
			if ( '' === $form_uuid || isset( $done[ $form_uuid ] ) ) {
				continue;
			}
			$done[ $form_uuid ] = true;

			/** Forms 1.33.0 — see {@see self::ENQUEUE_ACTION}. */
			do_action( self::ENQUEUE_ACTION, $form_uuid );
		}
	}

	/**
	 * Enqueue Forms' assets for EVERY active form waiver on the site.
	 *
	 * What the booking widgets call at render. Which waivers a checkout will
	 * need is often unknowable at render time — a modal host books whatever
	 * session is clicked, an appointment picker whatever service is chosen,
	 * and the waiver gate can fire for a studio-wide waiver on any of them —
	 * and a form fetched over REST can only mount if its bundle is already on
	 * the page. Studios run one or two form waivers, so this is at most a
	 * couple of cached asset handles; with none (or no inline-capable Forms)
	 * it is a no-op.
	 */
	public static function enqueue_for_all_active(): void {
		if ( self::$all_active_enqueued || ! self::inline_supported() ) {
			return;
		}
		self::$all_active_enqueued = true;

		$ids = get_posts(
			[
				'post_type'        => 'ggrove_waiver',
				'post_status'      => 'publish',
				'numberposts'      => 20,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'meta_query'       => [
					[
						'key'     => 'gg_waiver_form_uuid',
						'value'   => '',
						'compare' => '!=',
					],
					[
						'key'   => 'gg_waiver_active',
						'value' => '1',
					],
				],
			]
		);

		self::enqueue_for_waivers( array_map( 'intval', (array) $ids ) );
	}

	/**
	 * Widget convenience: enqueue for the studio-wide waivers plus the one a
	 * subject (class / service) requires. `$meta_key` is the subject's
	 * required-waiver meta ('gg_class_required_waiver' /
	 * 'gg_service_required_waiver'); pass 0 for the studio-wide set alone.
	 */
	public static function enqueue_for_subject( int $subject_post_id, string $meta_key ): void {
		$ids = $subject_post_id > 0
			? WaiverService::get_required_waiver_ids_for( $subject_post_id, $meta_key )
			: WaiverService::studio_waiver_ids();

		self::enqueue_for_waivers( $ids );
	}

	/**
	 * Keys of a Forms form's top-level `email` fields, in schema order.
	 * Duck-typed on the Form object (no Forms class dependency).
	 *
	 * @param object|mixed $form
	 * @return string[]
	 */
	public static function email_field_keys( $form ): array {
		if ( ! is_object( $form ) || ! method_exists( $form, 'schema' ) ) {
			return [];
		}
		$schema = $form->schema();
		$fields = is_array( $schema ) && isset( $schema['fields'] ) && is_array( $schema['fields'] ) ? $schema['fields'] : [];

		$keys = [];
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && 'email' === ( $field['type'] ?? '' ) && '' !== (string) ( $field['key'] ?? '' ) ) {
				$keys[] = (string) $field['key'];
			}
		}
		return $keys;
	}

	/**
	 * The shortcode that renders a waiver's form for checkout.
	 *
	 * @param array<string, scalar> $extra_atts Extra entry context (the
	 *        household link for a managed member). Keys are sanitized.
	 */
	public static function checkout_shortcode( int $waiver_id, array $extra_atts = [] ): string {
		$atts = array_merge(
			[
				'id'           => WaiverService::form_uuid( $waiver_id ),
				'gg_waiver_id' => (string) $waiver_id,
				'gg_host'      => 'checkout',
			],
			$extra_atts
		);

		$parts = [];
		foreach ( $atts as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			$parts[] = sprintf( '%s="%s"', $key, esc_attr( (string) $value ) );
		}

		return '[' . self::SHORTCODE . ' ' . implode( ' ', $parts ) . ']';
	}
}
