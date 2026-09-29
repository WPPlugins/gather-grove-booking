<?php
/**
 * Per-client form links — carries WHO a form submission is about.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\REST\Controllers\ClientWaiverController;

/**
 * Lets a Gather Grove Forms embed be addressed to a PARTICULAR client — in
 * practice a household dependent — so the resulting entry names the person it
 * is about instead of relying on a free-text name field.
 *
 * The problem it solves: a family agreement built in Forms captures the child's
 * name as typed text. Nothing links that submission to the child's client row,
 * so nothing downstream can file the signed document to the right person, and
 * two children with similar names are indistinguishable. Forms entries carry a
 * scalar `context` passthrough, and that is the seam.
 *
 * ⚠ **THE LINK IS NOT A CREDENTIAL.** It reuses
 * {@see ClientWaiverController}'s token verbatim, and inherits that
 * controller's posture wholesale: the token says only WHICH client the page
 * concerns, and is never treated as proof of who is holding it. On IR's data
 * every dependent has `user_id` NULL and no email — they have no session to
 * authenticate with and never will, so a link is the only way to reach them,
 * which is the same trade `GuestWaiverController` already makes for the same
 * people.
 *
 * Reusing that token rather than minting another is deliberate. Three
 * overlapping link/gate mechanisms already exist (waivers, application gates,
 * intake forms); a fourth token namespace for the same client rows would be one
 * more thing to keep in sync and one more thing to get wrong.
 *
 * **Two hooks, and the split between them is the whole security model:**
 *
 *   1. `gather_grove/forms/render_context` (render) — reads the token off the
 *      page URL and passes it THROUGH into the form's client-side context. What
 *      travels is the opaque token, never a resolved id.
 *   2. `gather_grove/forms/submission_context` (submit) — re-verifies that
 *      token server-side and only then writes the resolved `child_client_id`.
 *
 * Step 1's output is client-editable, so it is treated as untrusted input to
 * step 2. A visitor who rewrites the posted context can only substitute another
 * valid signed token — i.e. a link they already hold — and cannot mint one for
 * an arbitrary client row.
 */
final class ChildFormLinkBridge {

	/** URL / context key naming the client a form embed is addressed to. */
	public const PARAM_CLIENT = 'gg_for';

	/** URL / context key carrying the signed token for PARAM_CLIENT. */
	public const PARAM_TOKEN = 'gg_for_token';

	/** Trusted context key written onto the entry once the token verifies. */
	public const CONTEXT_KEY = 'child_client_id';

	/**
	 * Field keys this bridge will fill, in the order it tries them.
	 *
	 * A form belongs to the studio, so its field keys are the studio's to
	 * choose and Booking cannot know them. What it CAN do is recognise the
	 * names a studio naturally reaches for and fill those; anything else the
	 * studio maps itself through the filter in {@see prefill_values()}.
	 *
	 * Deliberately no bare `email` / `phone` / `name`: those turn up on forms
	 * that have nothing to do with a household, and quietly typing a value
	 * into a field that merely shares a common name is worse than leaving it
	 * blank. Every key here says whose value it wants.
	 *
	 * @var array<string, string[]>
	 */
	private const FIELD_KEY_CANDIDATES = [
		'participant_name'  => [ 'participant_name', 'participant_full_name', 'child_full_name', 'child_name', 'student_name', 'attendee_name' ],
		'participant_first' => [ 'participant_first_name', 'child_first_name', 'student_first_name' ],
		'participant_last'  => [ 'participant_last_name', 'child_last_name', 'student_last_name' ],
		'guardian_name'     => [ 'guardian_name', 'guardian_full_name', 'guardian_1_name', 'parent_name', 'parent_guardian_name' ],
		'guardian_email'    => [ 'guardian_email', 'guardian_1_email', 'parent_email' ],
		'guardian_phone'    => [ 'guardian_phone', 'guardian_1_phone', 'parent_phone' ],
	];

	public function register_hooks(): void {
		add_filter( 'gather_grove/forms/render_context', [ $this, 'filter_render_context' ], 10, 1 );
		add_filter( 'gather_grove/forms/submission_context', [ $this, 'filter_submission_context' ], 10, 1 );
		add_filter( 'gather_grove/forms/render_values', [ $this, 'filter_render_values' ], 10, 3 );
	}

	/**
	 * Fill in what the studio already knows about the person this link names.
	 *
	 * A family agreement asks for the child's full name in a text box, and the
	 * link that opened it already establishes which child it is about — so the
	 * one question the page can answer for itself was the one a parent had to
	 * type, once per child, from a page that looks identical each time. That is
	 * both a chore and the most reliable way to end up with one child's name on
	 * another child's agreement.
	 *
	 * ⚠ **PRE-FILLED IS NOT VERIFIED, and nothing here is ever read back.**
	 * These land in ordinary inputs the visitor can clear and retype. Which
	 * client the entry is ABOUT continues to come solely from
	 * {@see filter_submission_context()}, which re-verifies the signed token
	 * server-side; a rewritten name changes the words on the page and nothing
	 * about the record. Keep it that way — the moment a stored fact is taken
	 * from one of these fields instead, the token stops being the authority and
	 * the whole arrangement becomes forgeable from a browser.
	 *
	 * Only ever fires for a link carrying a VALID token. An ordinary visit to
	 * the same form page fills nothing, so a form embedded publicly cannot leak
	 * a household's details to whoever happens to open it.
	 *
	 * @param array<string, mixed> $values  Values so far, keyed by field key.
	 * @param object               $form    The Forms form being rendered.
	 * @param array<string, mixed> $context The resolved placement context.
	 * @return array<string, mixed>
	 */
	public function filter_render_values( $values, $form, $context ): array {
		$values = (array) $values;

		// The render half has already verified the token by the time this runs;
		// its presence in the context is what says a valid one was on the URL.
		$context   = (array) $context;
		$client_id = absint( $context[ self::PARAM_CLIENT ] ?? 0 );
		$token     = (string) ( $context[ self::PARAM_TOKEN ] ?? '' );

		if ( $client_id <= 0 || '' === $token ) {
			return $values;
		}

		$prefill = $this->prefill_values( $client_id, $form );
		if ( [] === $prefill ) {
			return $values;
		}

		// Whatever answered before us wins. A studio's own mapping, or another
		// plugin with a better idea of this particular form, should not have to
		// out-prioritise us to be heard.
		return $values + $prefill;
	}

	/**
	 * Build the field-key => value map for one addressed client.
	 *
	 * @param int    $client_id The client the link is addressed to.
	 * @param object $form      The Forms form being rendered.
	 * @return array<string, string>
	 */
	private function prefill_values( int $client_id, $form ): array {
		$participant = self::find_client_details( $client_id );
		if ( null === $participant ) {
			return [];
		}

		$known = [
			'participant_name'  => trim( (string) $participant->name ),
			'participant_first' => self::first_name( (string) $participant->name ),
			'participant_last'  => self::last_name( (string) $participant->name ),
			'guardian_name'     => '',
			'guardian_email'    => '',
			'guardian_phone'    => '',
		];

		// The guardian is whoever is signed in and reading the page — NOT the
		// participant's stored household parent. A studio member filling this in
		// on someone's behalf should see their own details, not a family's, and
		// a logged-out visitor holding a link gets none at all.
		$viewer_client_id = get_current_user_id() > 0
			? ClientService::find_by_user_id( get_current_user_id() )
			: 0;

		if ( $viewer_client_id > 0 ) {
			$viewer = self::find_client_details( $viewer_client_id );
			if ( null !== $viewer ) {
				$known['guardian_name']  = trim( (string) $viewer->name );
				$known['guardian_email'] = trim( (string) $viewer->email );
				$known['guardian_phone'] = trim( (string) $viewer->phone );
			}
		}

		$candidates = self::FIELD_KEY_CANDIDATES;

		/**
		 * Filters which form field keys each known value is written to.
		 *
		 * Studios name their fields however they like, and the defaults only
		 * cover the names people reach for unprompted. Map your own here rather
		 * than renaming a live form's fields, which would orphan every entry
		 * already stored against the old keys.
		 *
		 * @param array<string, string[]> $candidates  Known value => candidate field keys.
		 * @param object                  $form        The form being rendered.
		 * @param int                     $client_id   The client the link is addressed to.
		 */
		$candidates = (array) apply_filters(
			'gather_grove/booking/waiver_form_prefill_keys',
			$candidates,
			$form,
			$client_id
		);

		$out = [];
		foreach ( $candidates as $known_key => $field_keys ) {
			$value = (string) ( $known[ $known_key ] ?? '' );
			if ( '' === $value ) {
				continue;
			}
			foreach ( (array) $field_keys as $field_key ) {
				// Every candidate is offered. Forms drops the ones matching no
				// field, so a form using `child_name` and one using
				// `participant_name` are both served without either of them
				// having to be configured.
				$out[ (string) $field_key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * Split a stored display name for forms that ask for the halves separately.
	 * Everything after the first space is the surname — wrong for some names,
	 * and the alternative is leaving the field blank for everyone, which is
	 * wrong for all of them. The visitor can correct it.
	 *
	 * @param string $name The stored display name.
	 */
	private static function first_name( string $name ): string {
		$name = trim( $name );
		if ( '' === $name || false === strpos( $name, ' ' ) ) {
			return $name;
		}

		return trim( (string) substr( $name, 0, (int) strpos( $name, ' ' ) ) );
	}

	/**
	 * The surname half of {@see first_name()} — same trade, same caveat.
	 *
	 * @param string $name The stored display name.
	 */
	private static function last_name( string $name ): string {
		$name = trim( $name );
		if ( '' === $name || false === strpos( $name, ' ' ) ) {
			return '';
		}

		return trim( (string) substr( $name, (int) strpos( $name, ' ' ) + 1 ) );
	}

	/**
	 * Name / email / phone for one client row, or null.
	 *
	 * Separate from {@see find_client()}, which selects only what the token
	 * needs — widening that would hand columns to a security path that has no
	 * business reading them.
	 *
	 * @param int $client_id The client row to read.
	 */
	private static function find_client_details( int $client_id ): ?object {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table from DbTables; id parameterized.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT name, email, phone FROM %i WHERE id = %d',
				DbTables::clients(),
				$client_id
			)
		);

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Builds the per-client form URL a studio sends out.
	 *
	 * Returns '' when the client cannot be resolved, so a caller never mails a
	 * broken link — same contract as {@see ClientWaiverController::signing_url()}.
	 *
	 * @param string $page_url  The page the form is embedded on.
	 * @param int    $client_id The client the link is about (usually a dependent).
	 */
	public static function form_url( string $page_url, int $client_id ): string {
		if ( '' === $page_url ) {
			return '';
		}

		$params = self::link_params( $client_id );
		if ( [] === $params ) {
			return '';
		}

		$params[ self::PARAM_TOKEN ] = rawurlencode( $params[ self::PARAM_TOKEN ] );

		return add_query_arg( $params, $page_url );
	}

	/**
	 * The raw `gg_for` / `gg_for_token` pair addressing a form embed to a
	 * client, or [] when the client does not exist. Used by form_url() and,
	 * as shortcode atts, by the inline checkout form (#308) for a managed
	 * household member — the submit half re-verifies the token exactly as it
	 * does for a link.
	 *
	 * 🚨 A permanent credential: callers must have already decided the
	 * requester may hold it ({@see WaiverService::may_receive_form_link()}).
	 *
	 * @return array<string, int|string>
	 */
	public static function link_params( int $client_id ): array {
		if ( $client_id <= 0 ) {
			return [];
		}

		$client = self::find_client( $client_id );
		if ( null === $client ) {
			return [];
		}

		return [
			self::PARAM_CLIENT => (int) $client->id,
			self::PARAM_TOKEN  => ClientWaiverController::generate_token( (int) $client->id, (string) $client->created_at ),
		];
	}

	/**
	 * Render half: copy the token off the URL into the embed's context so it
	 * rides the submission.
	 *
	 * The token is verified here too, but only so a mistyped or stale link
	 * embeds nothing rather than something that will fail confusingly at
	 * submit. The verification that MATTERS is the one at submit time — this
	 * one is a courtesy, and its output is not trusted by it.
	 *
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public function filter_render_context( $context ): array {
		$context = (array) $context;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page addressing; the token is the authorization and is re-verified server-side at submit.
		$client_id = absint( $_GET[ self::PARAM_CLIENT ] ?? 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		$token = sanitize_text_field( wp_unslash( (string) ( $_GET[ self::PARAM_TOKEN ] ?? '' ) ) );

		if ( $client_id <= 0 || '' === $token ) {
			return $context;
		}

		if ( ! ClientWaiverController::verify_token( $client_id, $token ) ) {
			return $context;
		}

		$context[ self::PARAM_CLIENT ] = $client_id;
		$context[ self::PARAM_TOKEN ]  = $token;

		return $context;
	}

	/**
	 * Submit half: re-verify the token and promote it to the trusted
	 * `child_client_id` the rest of the ecosystem reads.
	 *
	 * The token is stripped from the stored context afterwards. Keeping it
	 * would persist a working link to that client row inside every entry, in a
	 * table that exports, and it has no use once the id is resolved.
	 *
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public function filter_submission_context( $context ): array {
		$context = (array) $context;

		$client_id = absint( $context[ self::PARAM_CLIENT ] ?? 0 );
		$token     = sanitize_text_field( (string) ( $context[ self::PARAM_TOKEN ] ?? '' ) );

		// Never let a client-supplied value reach the trusted key, whether or
		// not a token accompanies it.
		unset( $context[ self::CONTEXT_KEY ], $context[ self::PARAM_TOKEN ] );

		if ( $client_id <= 0 || '' === $token ) {
			unset( $context[ self::PARAM_CLIENT ] );
			return $context;
		}

		if ( ! ClientWaiverController::verify_token( $client_id, $token ) ) {
			unset( $context[ self::PARAM_CLIENT ] );
			return $context;
		}

		$context[ self::CONTEXT_KEY ] = $client_id;
		unset( $context[ self::PARAM_CLIENT ] );

		return $context;
	}

	/**
	 * The client row, or null. Mirrors ClientWaiverController::find_client()
	 * rather than reaching into it — that method is private, and duplicating
	 * one prepared SELECT is cheaper than widening another class's surface.
	 */
	private static function find_client( int $client_id ): ?object {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table from DbTables; id parameterized.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, uuid, created_at FROM %i WHERE id = %d',
				DbTables::clients(),
				$client_id
			)
		);

		return $row instanceof \stdClass ? $row : null;
	}
}
