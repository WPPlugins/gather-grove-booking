<?php
/**
 * Which hat a viewer is wearing, for the member-facing shell.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Answers core's `gather_grove/portal/viewer_role` — *is this person an
 * instructor?* — and, since core 0.78.0, *do they work the front desk?*
 *
 * 🔑 **Only Booking can answer this, which is why the seam exists.** Being an
 * instructor means holding a linked `ggrove_instructor` post
 * (`gg_instructor_user_id`), and that is Booking's data. Core defaults the role
 * to `member` and offers the filter rather than guessing — so on a site without
 * Booking, instructor-scoped sections stay absent, which is the correct
 * failure rather than a broken one.
 *
 * It is also **not the WordPress role**. A studio owner is an `administrator`
 * and usually teaches nothing; a facilitator is often a `subscriber`. Asking
 * `current_user_can()` here would be the intuitive wrong answer and would hand
 * the staff surface to every admin on the site.
 *
 * Filling this in completes core 0.30.0's nav-menu items: before it, an
 * instructor placing "My Classes" in the studio menu got an item that resolved
 * to nothing on every request.
 */
final class ViewerRole {

	/** Core's `Contract::ROLE_*`, as literals — no load-order dependency on core. */
	public const ROLE_MEMBER     = 'member';
	public const ROLE_INSTRUCTOR = 'instructor';
	/** Core 0.78.0 — staff who don't teach. An older core normalizes it to member. */
	public const ROLE_STAFF = 'staff';

	/** Core's viewer-role seam (core 0.30.0). */
	public const FILTER = 'gather_grove/portal/viewer_role';

	/**
	 * Per-request answers, keyed by user id.
	 *
	 * The shell asks more than once — the strip resolves sections, and every
	 * nav-menu item of ours resolves them again unless core memoizes first —
	 * and each miss is a meta query. Keyed rather than a single scalar because
	 * a request can legitimately ask about two people (an admin previewing).
	 *
	 * @var array<int, string>
	 */
	private static array $memo = [];

	public function register_hooks(): void {
		add_filter( self::FILTER, [ $this, 'answer' ], 10, 2 );
	}

	/**
	 * @param mixed $role      Core's default, which is `member`.
	 * @param mixed $viewer_id WP user id; 0 when logged out.
	 * @return mixed
	 */
	public function answer( $role, $viewer_id = 0 ) {
		$viewer_id = (int) $viewer_id;
		if ( $viewer_id <= 0 || self::ROLE_INSTRUCTOR === $role ) {
			return $role;
		}

		$ours = self::for_viewer( $viewer_id );

		// Only ever upgrade: another host's answer is never taken away.
		return self::ROLE_MEMBER === $ours ? $role : $ours;
	}

	/**
	 * Whether this WP user has an instructor post of their own.
	 *
	 * `post_status` is deliberately unrestricted: a studio that drafts an
	 * instructor profile has still made that person staff, and hiding their own
	 * teaching surface until someone remembers to publish a profile page would
	 * be a confusing way to say so.
	 */
	public static function is_instructor( int $viewer_id ): bool {
		if ( $viewer_id <= 0 ) {
			return false;
		}

		if ( ! isset( self::$memo[ $viewer_id ] ) ) {
			$linked = get_posts(
				[
					'post_type'        => 'ggrove_instructor',
					'post_status'      => 'any',
					'posts_per_page'   => 1,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => false,
					'meta_key'         => 'gg_instructor_user_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Single indexed lookup, memoized per request.
					'meta_value'       => (string) $viewer_id,     // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
				]
			);

			self::$memo[ $viewer_id ] = [] === $linked ? self::ROLE_MEMBER : self::ROLE_INSTRUCTOR;
		}

		return self::ROLE_INSTRUCTOR === self::$memo[ $viewer_id ];
	}

	/**
	 * The role for a viewer, without going through the filter.
	 *
	 * For Booking's own surfaces, which already know the answer is theirs to
	 * give and would otherwise ask a filter to ask themselves.
	 *
	 * 🔑 One hat, most specific first (core 0.78.0): instructor, then staff —
	 * someone who works the Front Desk (`gg_work_front_desk`) — then member.
	 * Unlike "instructor", "staff" IS a capability question: the Front Desk
	 * role is how a studio says "this person works the desk". That makes a
	 * site administrator `staff` too, which is true of a studio owner and
	 * hands them nothing an instructor section would.
	 */
	public static function for_viewer( int $viewer_id ): string {
		if ( self::is_instructor( $viewer_id ) ) {
			return self::ROLE_INSTRUCTOR;
		}

		return $viewer_id > 0 && user_can( $viewer_id, \GatherGrove\Booking\Capabilities::WORK_FRONT_DESK )
			? self::ROLE_STAFF
			: self::ROLE_MEMBER;
	}

	/**
	 * Drop the memo — for tests, and for anything that changes who is looking
	 * mid-request.
	 */
	public static function flush(): void {
		self::$memo = [];
	}
}
