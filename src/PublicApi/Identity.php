<?php
/**
 * Cross-plugin identity read facade — the member-photo seam.
 *
 * @package GatherGrove\Booking\PublicApi
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PublicApi;

use GatherGrove\Booking\Models\DbTables;

defined( 'ABSPATH' ) || exit;

/**
 * The identity half of the P3 seam (core ADR 0012 Decision 3): Booking is
 * where a studio actually uploads a person's photo, and it stores that photo
 * in two different places depending on which kind of person they are — an
 * instructor's headshot as post meta on their `ggrove_instructor` CPT, a client's
 * on their row in the clients table. Neither is the WP avatar, so every other
 * plugin in the suite renders a Gravatar mystery-person for people whose
 * photograph is sitting right there in the media library.
 *
 * Siblings may not read `gg_booking_*` tables (ADR 0012 Decision 2), so this
 * class answers the one question they need — "is there a photo for this WP
 * user?" — and owns the storage detail behind it.
 *
 * **Id space:** `$user_id` is the **WP user id** (data-model §2.1), never an
 * internal client id. The instructor link is the deliberate
 * `gg_instructor_user_id` meta, not `post_author` — the same rule the sessions
 * reads follow (data-model §2.3), because a CPT authored by an admin on an
 * instructor's behalf is the common case.
 *
 * Resolution order is instructor-first: a person who teaches AND books has a
 * headshot chosen for public display, which is the better of the two.
 */
final class Identity {

	/**
	 * Per-request memo, keyed by user id. Avatars resolve many times per page
	 * (a roster, a feed, a header pill), and a miss is as worth caching as a
	 * hit — hence the sentinel-free int, where 0 means "asked, none found".
	 *
	 * @var array<int, int>
	 */
	private static array $memo = array();

	/**
	 * Static facade — never instantiated.
	 */
	private function __construct() {
	}

	/**
	 * The attachment id of this member's photo, or 0 when they have none.
	 *
	 * Never returns an id that is not an image: a stale meta value pointing at
	 * a deleted or non-image attachment answers 0, so callers can treat any
	 * non-zero return as renderable.
	 */
	public static function photo_attachment_id( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		if ( isset( self::$memo[ $user_id ] ) ) {
			return self::$memo[ $user_id ];
		}

		$attachment_id = self::instructor_photo_id( $user_id );
		if ( 0 === $attachment_id ) {
			$attachment_id = self::client_photo_id( $user_id );
		}

		if ( $attachment_id > 0 && ! wp_attachment_is_image( $attachment_id ) ) {
			$attachment_id = 0;
		}

		self::$memo[ $user_id ] = $attachment_id;

		return $attachment_id;
	}

	/**
	 * Is this WP user a facilitator right now?
	 *
	 * 🚨 **PUBLISHED and LINKED — never the WP role.** A `ggrove_instructor`
	 * role holder with no published, linked post is not a facilitator, and
	 * that is exactly the state a departed teacher is left in when a studio
	 * deletes their bio page. `audience-rosters-spec.md` §6 records that keying
	 * off the seated role put **drafted people on staff** once already; this
	 * answers the question the role cannot.
	 *
	 * ⚠ Deliberately stricter than {@see self::photo_attachment_id()}, which
	 * accepts drafts on purpose — a draft instructor is a real person with a
	 * real face, but they are not on staff yet. The two questions are different
	 * and the answers must be allowed to differ.
	 *
	 * Consumed by Communities' roster review (member-departure-spec §4.1),
	 * which turns a `false` into a **queue entry**, never into a removal.
	 */
	public static function is_facilitator( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		return array() !== self::published_instructor_ids( $user_id );
	}

	/**
	 * Every WP user id holding a published, linked facilitator record.
	 *
	 * For a consumer reconciling a whole roster in one pass rather than asking
	 * per person — the hourly sweep on the Communities side does exactly that,
	 * and N queries for N instructors is the shape this method exists to avoid.
	 *
	 * @return list<int> Unique WP user ids, unordered.
	 */
	public static function facilitator_user_ids(): array {
		$posts = get_posts(
			[
				'post_type'        => 'ggrove_instructor',
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'meta_key'         => 'gg_instructor_user_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'suppress_filters' => false,
				'no_found_rows'    => true,
			]
		);

		$user_ids = [];
		foreach ( $posts as $post_id ) {
			$linked = (int) get_post_meta( (int) $post_id, 'gg_instructor_user_id', true );
			if ( $linked > 0 ) {
				$user_ids[ $linked ] = $linked;
			}
		}

		return array_values( $user_ids );
	}

	/**
	 * Published, linked instructor posts for this user.
	 *
	 * ⚠ `$exclude_post_id` exists for the announcement path: a status change is
	 * reported *as it happens*, and on a delete the row is still in the
	 * database when the question is asked. Recomputing while pretending one
	 * post is already gone is what lets the hook carry the state the studio
	 * will actually be in — and it matters for the person who has two records.
	 *
	 * @return list<int>
	 */
	public static function published_instructor_ids( int $user_id, int $exclude_post_id = 0 ): array {
		if ( $user_id <= 0 ) {
			return [];
		}

		$posts = get_posts(
			[
				'post_type'        => 'ggrove_instructor',
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'exclude'          => $exclude_post_id > 0 ? [ $exclude_post_id ] : [],
				'meta_key'         => 'gg_instructor_user_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => (string) $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'suppress_filters' => false,
				'no_found_rows'    => true,
			]
		);

		return array_map( 'intval', (array) $posts );
	}

	/**
	 * The headshot on the `ggrove_instructor` post linked to this WP user.
	 * Unpublished instructor posts still answer: a draft instructor is a real
	 * person with a real face, and their room membership does not wait on the
	 * CPT's publish state.
	 */
	private static function instructor_photo_id( int $user_id ): int {
		$posts = get_posts(
			array(
				'post_type'        => 'ggrove_instructor',
				'post_status'      => array( 'publish', 'draft', 'pending', 'private' ),
				'numberposts'      => 1,
				'fields'           => 'ids',
				'meta_key'         => 'gg_instructor_user_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => (string) $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'suppress_filters' => false,
				'no_found_rows'    => true,
			)
		);

		if ( array() === $posts ) {
			return 0;
		}

		return (int) get_post_meta( (int) $posts[0], 'gg_instructor_photo_id', true );
	}

	/**
	 * The photo on this user's client row. `user_id` carries a UNIQUE KEY, so
	 * this is a point read.
	 */
	private static function client_photo_id( int $user_id ): int {
		global $wpdb;

		$clients_t = DbTables::clients();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Facade read; table via DbTables; value parameterized.
		$photo_id = $wpdb->get_var( $wpdb->prepare( "SELECT photo_id FROM %i WHERE user_id = %d", $clients_t, $user_id ) );

		return null === $photo_id ? 0 : (int) $photo_id;
	}
}
