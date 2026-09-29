<?php
/**
 * Form-as-Waiver — a completed Forms submission records a waiver signature.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Models\WaiverSignature;
use GatherGrove\Booking\Utilities\Logger;

/**
 * The back half of Form-as-Waiver: when someone completes a form that a waiver
 * delegates to, write the ordinary `gg_waiver_signatures` row.
 *
 * WHY THIS SHAPE. A `ggrove_waiver` renders content and takes exactly one
 * signature — no fields, no initials, no consent choices. A real liability
 * agreement needs all three, which is why Inspire Roots' had to be built in
 * Gather Grove Forms, and why it then had nowhere to appear in the member
 * portal: the Waivers tab is driven by waiver posts, and there were none.
 *
 * So the waiver delegates and this bridge closes the loop. The signature row
 * remains THE compliance fact — what `WaiverService::has_valid_signature()`
 * reads, what the booking gate trusts, what the compliance screen counts — and
 * the entry it points at is the content. Versioning, expiry, the portal badge
 * and the gate therefore all work with no new logic; none of them needed to
 * learn that forms exist.
 *
 * 🚨 **THE SIGNATURE IS WRITTEN ONLY AFTER THE ENTRY COMMITS.**
 * `gather_grove/forms/entry_created` fires post-persistence, which is the whole
 * reason it is the hook used here. A signature recorded for a submission that
 * then failed to save would assert compliance for an agreement with no
 * contents — strictly worse than no record at all, because it looks fine.
 *
 * 🚨 **IDENTITY IS NEVER TAKEN FROM THE SUBMISSION.** A signature is a legal
 * record attached to a person, so this accepts exactly the two credentials the
 * sign endpoint accepts: the verified `child_client_id` that
 * {@see ChildFormLinkBridge} resolved from a signed token, or the session of a
 * logged-in submitter. A typed email address is NOT identity — knowing an
 * address must never be enough to attach a legal record to someone's account,
 * which is the posture {@see \GatherGrove\Booking\REST\Controllers\WaiversController::sign()}
 * already holds and this must not undercut.
 *
 * 🚨 **…BUT THE TYPED EMAIL CAN VETO THE SESSION (1.176.0).** Rob's rule:
 * whoever is signing up is the one signing. The form's signer email (its FIRST
 * email-type field with a value — Forms' own identity rule, `Identity::from_submission()`)
 * names the person the agreement is for; the membership holder on a checkout
 * intake. When that address is not the logged-in account's (trimmed,
 * case-insensitive) and no verified household link names the subject, the
 * session belongs to someone else — a partner's laptop, a front-desk login, a
 * gift buyer filling in the recipient's form — and recording the signature
 * against it would file one person's legal agreement on another person's
 * compliance record. The submission is REFUSED before Forms persists it, via
 * the one pre-persist rejection seam Forms offers
 * (`gather_grove/forms/validate_field`), with a message telling them to sign in
 * as that person. It is never silently re-pointed at the account owning the
 * typed address: an address is still not a credential.
 * {@see self::on_entry_created()} re-checks the same rule, so a submission that
 * reaches persistence some other way records nothing.
 */
final class FormWaiverBridge {

	/**
	 * Context key carrying the verified subject of the submission.
	 *
	 * Read from {@see ChildFormLinkBridge} so the two cannot drift: the bridge
	 * that writes the key and the bridge that reads it name it once, in one
	 * place.
	 */
	private const CONTEXT_CLIENT = ChildFormLinkBridge::CONTEXT_KEY;

	/** Forms' public submission route — the only caller of its submission pipeline. */
	private const SUBMISSION_ROUTE = '/gather-grove/forms/v1/submissions';

	/**
	 * Raw placement context + values of the Forms submission this request is
	 * handling, captured before Forms validates it. `validate_field` hands a
	 * callback one field at a time and no context, and the signer check needs
	 * both: which email field is the signer's (the first one with a value) and
	 * whether a signed household link is present.
	 *
	 * @var array{context: array<string, mixed>, values: array<string, mixed>}|null
	 */
	private ?array $submission = null;

	public function register_hooks(): void {
		add_action( 'gather_grove/forms/entry_created', [ $this, 'on_entry_created' ], 10, 4 );
		add_filter( 'rest_request_before_callbacks', [ $this, 'capture_submission' ], 10, 3 );
		add_filter( 'gather_grove/forms/validate_field', [ $this, 'validate_signer_email' ], 10, 4 );
		add_filter( 'rest_request_after_callbacks', [ $this, 'release_submission' ], 10, 1 );
	}

	/**
	 * Forgets the captured submission once its request has been handled, so a
	 * later dispatch in the same process (an embedded REST call, a test) can
	 * never be judged against it. Pass-through filter.
	 *
	 * @param mixed $response
	 * @return mixed
	 */
	public function release_submission( $response ) {
		$this->submission = null;

		return $response;
	}

	/**
	 * Remembers the raw context + values of a Forms submission request.
	 *
	 * Pass-through filter — the response is returned untouched.
	 *
	 * @param mixed            $response
	 * @param array|mixed      $handler
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public function capture_submission( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && self::SUBMISSION_ROUTE === $request->get_route() ) {
			$context = $request->get_param( 'context' );
			$values  = $request->get_param( 'values' );

			$this->submission = [
				'context' => is_array( $context ) ? $context : [],
				'values'  => is_array( $values ) ? $values : [],
			];
		}

		return $response;
	}

	/**
	 * Pre-persist half of the signer rule: refuses a waiver-backed submission
	 * whose signer email is not the logged-in account's.
	 *
	 * Runs on Forms' per-field validation filter, and acts only on the form's
	 * signer email field, so the error lands beside the address that caused it
	 * and Forms returns its ordinary 422 without writing an entry.
	 *
	 * @param \WP_Error|null       $error   The field's own result so far.
	 * @param mixed                $cleaned Sanitized value.
	 * @param array<string, mixed> $field   The field's schema entry.
	 * @param object|mixed         $form    Forms' Form (duck-typed).
	 * @return \WP_Error|null
	 */
	public function validate_signer_email( $error, $cleaned, $field, $form ) {
		if ( $error instanceof \WP_Error || ! is_array( $field ) || 'email' !== ( $field['type'] ?? '' ) ) {
			return $error;
		}

		$form_uuid = self::form_uuid_of( $form );
		if ( '' === $form_uuid || [] === WaiverService::waiver_ids_for_form( $form_uuid ) ) {
			return $error;
		}

		$submission = $this->submission ?? [ 'context' => [], 'values' => [] ];
		$field_id   = (string) ( $field['id'] ?? '' );
		$values     = $submission['values'];
		if ( [] === $values ) {
			// Nothing captured (a non-REST caller): judge this field on its own value.
			$values = [ $field_id => $cleaned ];
		}

		if ( '' === $field_id || self::signer_email_field_id( $form, $values ) !== $field_id ) {
			return $error;
		}

		if ( self::raw_context_has_verified_link( $submission['context'] ) ) {
			return $error;
		}

		$refusal = self::signer_refusal( is_string( $cleaned ) ? $cleaned : '', $form_uuid, 'validation' );

		return $refusal ?? $error;
	}

	/**
	 * @param object|mixed         $form       Forms' Form object (duck-typed —
	 *                                         Booking takes no dependency on the
	 *                                         Forms classes, only on the hook).
	 * @param string               $entry_uuid
	 * @param array<string, mixed> $sanitized  Validated values, keyed by field id.
	 * @param array<string, mixed> $context    Placement context as persisted.
	 */
	public function on_entry_created( $form, $entry_uuid, $sanitized, $context ): void {
		$entry_uuid = sanitize_text_field( (string) $entry_uuid );
		$context    = is_array( $context ) ? $context : [];

		if ( '' === $entry_uuid ) {
			return;
		}

		$form_uuid = self::form_uuid_of( $form );
		if ( '' === $form_uuid ) {
			return;
		}

		$waiver_ids = WaiverService::waiver_ids_for_form( $form_uuid );
		if ( [] === $waiver_ids ) {
			// The overwhelmingly common case: an ordinary form submission on a
			// site that also happens to run waivers. Costs one meta query and
			// stops here.
			return;
		}

		$client_id = $this->resolve_subject( $context );

		// Signer rule, re-checked at persistence (1.176.0). A subject named by a
		// verified household link is who the link says; a subject taken from the
		// session is only the signer when the typed signer email agrees.
		if ( $client_id > 0 && absint( $context[ self::CONTEXT_CLIENT ] ?? 0 ) <= 0 ) {
			$typed = self::signer_email_from_values( $form, is_array( $sanitized ) ? $sanitized : [] );
			if ( null !== self::signer_refusal( $typed, $form_uuid, 'entry_created', $entry_uuid ) ) {
				return; // Nothing recorded for anyone; the refusal logged why.
			}
		}

		if ( $client_id <= 0 && 'checkout' === ( $context['gg_host'] ?? '' ) && absint( $context['gg_waiver_id'] ?? 0 ) > 0 ) {
			// #308: a guest completed the form INSIDE checkout. Nobody to record
			// it against yet — the checkout's replay redeems it
			// (WaiverService::redeem_form_entries()) once the booking resolves
			// the guest's client row. Expected, not a lost signature.
			return;
		}

		if ( $client_id <= 0 ) {
			// A form-backed waiver was completed and there is no one to record it
			// against — the family reached the plain page rather than their link,
			// or submitted while logged out. The submission itself is safe in
			// Forms; what is lost is the compliance record, and that silence is
			// exactly what would otherwise be discovered a year later.
			Logger::warning( 'Form-as-Waiver: no subject resolved for a submission against a waiver-backed form', [
				'entry_uuid' => $entry_uuid,
				'form_uuid'  => $form_uuid,
				'waiver_ids' => $waiver_ids,
			] );
			return;
		}

		foreach ( $waiver_ids as $waiver_id ) {
			$this->record_signature( (int) $waiver_id, $client_id, $entry_uuid );
		}
	}

	/**
	 * Writes one signature, idempotently.
	 *
	 * The guard asks whether THIS ENTRY already produced a signature, not merely
	 * whether the member has a valid one. The distinction matters in both
	 * directions: a re-fired hook must not write a second row, and a member
	 * re-signing a new version legitimately holds an earlier valid signature that
	 * must not suppress the new one.
	 */
	private function record_signature( int $waiver_id, int $client_id, string $entry_uuid ): void {
		if ( null !== WaiverSignature::find_by_entry_uuid( $entry_uuid ) ) {
			return;
		}

		$version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( '' === $version ) {
			Logger::warning( 'Form-as-Waiver: waiver has no version, signature not recorded', [
				'waiver_id'  => $waiver_id,
				'entry_uuid' => $entry_uuid,
			] );
			return;
		}

		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ) );

		$row_id = WaiverService::sign( $client_id, $waiver_id, $version, $ip, $entry_uuid );

		if ( 0 === $row_id ) {
			Logger::error( 'Form-as-Waiver: signature write failed', [
				'waiver_id'  => $waiver_id,
				'client_id'  => $client_id,
				'entry_uuid' => $entry_uuid,
				'version'    => $version,
			] );
			return;
		}

		/**
		 * Fires after a form submission has been recorded as a waiver signature.
		 *
		 * The seam a PDF/evidence renderer listens on: at this point the entry,
		 * the definition it was pinned against, the member it concerns and the
		 * compliance record all exist and agree.
		 *
		 * @param int    $waiver_id
		 * @param int    $client_id  The member the signature was recorded for.
		 * @param string $entry_uuid The submission behind it.
		 * @param int    $row_id     The new gg_waiver_signatures row.
		 */
		do_action( 'gather_grove_booking_waiver_signed_via_form', $waiver_id, $client_id, $entry_uuid, $row_id );
	}

	/**
	 * Who this submission is about.
	 *
	 * Two accepted credentials, in priority order, mirroring the sign endpoint:
	 *
	 *   1. `child_client_id` — already verified server-side by
	 *      {@see ChildFormLinkBridge::filter_submission_context()}, which strips
	 *      any client-supplied value BEFORE checking the signed token. On a
	 *      family site this is the normal path: the subject is a dependent with
	 *      `user_id` NULL who can never log in, and the link is the only way to
	 *      name them.
	 *   2. The logged-in submitter's own client row — an adult signing for
	 *      themselves from the plain page.
	 *
	 * There is deliberately no third branch. Resolving by a submitted email would
	 * let anyone who knows an address attach a legal record to that person's
	 * account.
	 *
	 * @param array<string, mixed> $context
	 */
	private function resolve_subject( array $context ): int {
		$child_client_id = absint( $context[ self::CONTEXT_CLIENT ] ?? 0 );
		if ( $child_client_id > 0 ) {
			return $child_client_id;
		}

		if ( ! is_user_logged_in() ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table from DbTables; user id parameterized.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE user_id = %d',
				DbTables::clients(),
				get_current_user_id()
			)
		);
	}

	/**
	 * The refusal for a signer email that is not the logged-in account's, or
	 * null when the session may sign.
	 *
	 * Null (the pre-1.176.0 behaviour stands) when no email was typed, or when
	 * nobody is logged in — a logged-out submission has no session subject to
	 * mis-file and records nothing anyway.
	 *
	 * @param string $stage 'validation' | 'entry_created' (log tag).
	 */
	private static function signer_refusal( string $typed_email, string $form_uuid, string $stage, string $entry_uuid = '' ): ?\WP_Error {
		$typed = strtolower( trim( $typed_email ) );
		if ( '' === $typed || ! is_user_logged_in() ) {
			return null;
		}

		$user = wp_get_current_user();
		if ( strtolower( trim( (string) $user->user_email ) ) === $typed ) {
			return null;
		}

		Logger::warning( 'Form-as-Waiver: signer email is not the logged-in account — signature refused', [
			'stage'      => $stage,
			'form_uuid'  => $form_uuid,
			'entry_uuid' => $entry_uuid,
			'user_id'    => (int) $user->ID,
		] );

		$display_email = sanitize_email( $typed );

		return new \WP_Error(
			'gg_waiver_signer_mismatch',
			sprintf(
				/* translators: 1: the logged-in person's name, 2: the email address typed on the agreement */
				__( 'You\'re signed in as %1$s. This agreement is for %2$s — sign out and sign in as that person to sign it.', 'gather-grove-booking' ),
				'' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_email,
				'' !== $display_email ? $display_email : $typed
			),
			[ 'status' => 422 ]
		);
	}

	/**
	 * The id of the form's signer email field: the first `email`-type field
	 * whose value is non-empty — Forms' `Identity::from_submission()` rule, so
	 * the address Booking treats as the signer is the one Forms records as the
	 * submitter. '' when the form has no filled email field.
	 *
	 * @param object|mixed         $form
	 * @param array<string, mixed> $values Values keyed by field id.
	 */
	private static function signer_email_field_id( $form, array $values ): string {
		foreach ( self::email_field_ids( $form ) as $field_id ) {
			$value = $values[ $field_id ] ?? '';
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return $field_id;
			}
		}

		return '';
	}

	/**
	 * The signer email typed on a submission ('' when none).
	 *
	 * @param object|mixed         $form
	 * @param array<string, mixed> $values Values keyed by field id.
	 */
	private static function signer_email_from_values( $form, array $values ): string {
		$field_id = self::signer_email_field_id( $form, $values );

		return '' === $field_id ? '' : trim( (string) $values[ $field_id ] );
	}

	/**
	 * Ids of the form's email-type fields, in schema order.
	 *
	 * @param object|mixed $form
	 * @return string[]
	 */
	private static function email_field_ids( $form ): array {
		if ( ! is_object( $form ) || ! method_exists( $form, 'schema' ) ) {
			return [];
		}

		$schema = $form->schema();
		$fields = is_array( $schema ) && isset( $schema['fields'] ) && is_array( $schema['fields'] ) ? $schema['fields'] : [];

		$ids = [];
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && 'email' === ( $field['type'] ?? '' ) && '' !== (string) ( $field['id'] ?? '' ) ) {
				$ids[] = (string) $field['id'];
			}
		}

		return $ids;
	}

	/**
	 * Whether the RAW (pre-filter) submission context carries a household link
	 * whose signed token verifies — the same check
	 * {@see ChildFormLinkBridge::filter_submission_context()} makes when it
	 * promotes the link to the trusted `child_client_id`, which only happens
	 * after Forms has validated the fields.
	 *
	 * @param array<string, mixed> $context
	 */
	private static function raw_context_has_verified_link( array $context ): bool {
		$client_id = absint( $context[ ChildFormLinkBridge::PARAM_CLIENT ] ?? 0 );
		$token     = sanitize_text_field( (string) ( $context[ ChildFormLinkBridge::PARAM_TOKEN ] ?? '' ) );

		return $client_id > 0
			&& '' !== $token
			&& \GatherGrove\Booking\REST\Controllers\ClientWaiverController::verify_token( $client_id, $token );
	}

	/**
	 * The submitted form's uuid.
	 *
	 * Duck-typed on purpose. Booking must not take a hard dependency on the Forms
	 * classes — the whole integration is hook-shaped — so this asks the object
	 * whether it can answer rather than type-hinting something that may not be
	 * loaded.
	 *
	 * @param object|mixed $form
	 */
	private static function form_uuid_of( $form ): string {
		if ( is_object( $form ) && method_exists( $form, 'uuid' ) ) {
			return sanitize_text_field( (string) $form->uuid() );
		}

		return '';
	}
}
