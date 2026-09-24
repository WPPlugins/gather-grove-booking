<?php
/**
 * Cross-plugin household read facade.
 *
 * @package GatherGrove\Booking\PublicApi
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

use GatherGrove\Booking\Services\ActivityEmitter;
use GatherGrove\Booking\Services\ClientService;

defined( 'ABSPATH' ) || exit;

/**
 * Who else is in this person's household — the read Pulse's Household tab needs.
 *
 * ## Why this exists rather than a `wp_gg_member_relationships` table
 *
 * `data-model.md` §2.9 reserved a typed relationship table for Pulse and then
 * **deliberately left it unbuilt** (decided 2026-08-22): Booking already ships a
 * working household model carrying live signed-consent data, and two sources of
 * truth for "who is whose parent" — one of them with consent records in it — is
 * the worse outcome. Pulse reads this instead, and ADR 0012 Decision 2 forbids
 * it reading `gg_booking_*` directly. Hence a facade.
 *
 * ## 🚨 Delegates to `ClientService`, never its own SQL
 *
 * Not fastidiousness. `gg_clients` is **not** fully described by the Installer's
 * `CREATE TABLE` — `name` and `email` are added later by
 * `Upgrader::add_client_base_columns()`. A facade that wrote its own SELECT
 * against the schema as the installer declares it would be reading columns that
 * are not there. `ClientService` is the sanctioned reader (rule 34) and already
 * encodes every rule below; this class translates id spaces and shapes a
 * result.
 *
 * ## Id spaces, and the one that has no id
 *
 * Pulse thinks in **WP user ids**; this model thinks in **`gg_clients.id`**. The
 * translation is not total, and the gap matters:
 *
 * 🚨 **A dependent has no WP user at all.** `user_id IS NULL` is precisely what
 * makes someone a dependent — a child booked for by a parent, with no login, no
 * agency and no row in `wp_users`. So a dependent **cannot be a Pulse member**,
 * cannot be segmented, and cannot be mailed. A consumer that assumed every
 * household member resolves to a member id would silently drop every child in
 * the studio. `user_id` is returned as `null` for exactly those people, and
 * callers must render them as names rather than links.
 *
 * ## What this answers, and what it must not be used for
 *
 * ⚠ **This is the household ADMINISTRATION question — "who is in this family" —
 * not the authorization question.** `ClientService::manageable_client_ids()`
 * answers "whose records may this person act on?", and the two deliberately
 * disagree: no adult ever appears in another adult's manageable set, including
 * the payer's. Conflating them is what produced a one-directional visibility
 * asymmetry that shipped before 1.121.0. **Never use this facade to decide
 * whether somebody may do something.**
 *
 * Guest attendees (`source = 'guest_attendee'`) share the household linkage as a
 * booking artifact and are not household members; `ClientService` excludes them
 * and so does this.
 *
 * ## Ungated, like every other household READER
 *
 * not, so a lapsed studio's existing data stays readable — gating this would
 *
 * @since 1.137.0
 */
final class Household {

	/**
	 * Static facade — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The household context for a WP user.
	 *
	 * `role` is `payer` for the person who owns the household, `member` for
	 * anyone linked to one, and `none` when this person is in no household —
	 * which is the overwhelmingly common case and is not an error.
	 *
	 * `members` is the whole household roster (excluding the payer, who is
	 * reported separately), identical for every person in it, so a consumer can
	 * render the same family from any member's record.
	 *
	 * @param int $member_id WP user id.
	 * @return array{role:string, client_id:int, payer:?array{client_id:int, user_id:?int, name:string}, members:list<array{client_id:int, user_id:?int, name:string, email:string, date_of_birth:string, is_dependent:bool, is_manager:bool, is_supported:bool}>}
	 */
	public static function for_member( int $member_id ): array {
		$none = array(
			'role'      => 'none',
			'client_id' => 0,
			'payer'     => null,
			'members'   => array(),
		);

		if ( $member_id <= 0 || ! class_exists( ClientService::class ) ) {
			return $none;
		}

		$client_id = ClientService::find_by_user_id( $member_id );

		if ( $client_id <= 0 ) {
			return $none;
		}

		// 0 when this person owns the household (or is in none at all); the
		// payer's own client id when they are linked to one.
		$parent_id = ClientService::household_parent_of( $client_id );

		$payer_client_id = $parent_id > 0 ? $parent_id : $client_id;

		$members = ClientService::household_members( $payer_client_id );

		// A payer with nobody linked to them is not in a household — reporting
		// them as one would put an empty Household panel on the record of every
		// solo client in the studio.
		if ( ! $members ) {
			return array(
				'role'      => 'none',
				'client_id' => $client_id,
				'payer'     => null,
				'members'   => array(),
			);
		}

		return array(
			'role'      => $parent_id > 0 ? 'member' : 'payer',
			'client_id' => $client_id,
			'payer'     => self::payer( $payer_client_id ),
			'members'   => $members,
		);
	}

	/**
	 * Whether this WP user is in a household at all.
	 *
	 * A cheaper question than `for_member()` for a consumer deciding whether to
	 * render a panel.
	 *
	 * @param int $member_id WP user id.
	 */
	public static function has_household( int $member_id ): bool {
		return 'none' !== self::for_member( $member_id )['role'];
	}

	/**
	 * The payer's summary row.
	 *
	 * @param int $payer_client_id The household owner's `gg_clients.id`.
	 * @return array{client_id:int, user_id:?int, name:string}
	 */
	private static function payer( int $payer_client_id ): array {
		$user_id = ActivityEmitter::resolve_user_id_from_client_id( $payer_client_id );

		return array(
			'client_id' => $payer_client_id,
			// ⚠ A payer is an adult and therefore normally HAS a login — but
			// `get_or_create_by_email()` can create a client with no WP user, so
			// this is nullable like everyone else's rather than assumed.
			'user_id'   => $user_id > 0 ? $user_id : null,
			'name'      => ClientService::display_name( $payer_client_id ),
		);
	}
}
