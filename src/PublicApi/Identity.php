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
	 * Forget the memo — for long-running processes (WP-CLI, cron) and tests
	 * that change a photo mid-request.
	 */
	public static function flush_memo(): void {
		self::$memo = array();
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
