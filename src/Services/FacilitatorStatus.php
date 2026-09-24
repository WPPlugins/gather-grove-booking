<?php
/**
 * Announces when somebody starts or stops being a facilitator.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\PostTypes\InstructorPostType;
use GatherGrove\Booking\PublicApi\Identity;

defined( 'ABSPATH' ) || exit;

/**
 * The signal half of `member-departure-spec.md` §4.1 — the other half of
 * {@see Identity::is_facilitator()}.
 *
 * ## 🔑 A notification of change, carrying no instruction
 *
 * `gather_grove/booking/facilitator_status_changed` says *"this person's staff
 * status is now X"* and nothing else. Communities turns a `false` into a
 * **review queue**, never into a removal, and the reason that boundary lives
 * here rather than there is that this plugin cannot know what a seat means in
 * somebody else's room:
 *
 * - unpublishing a bio page to fix a typo would silently strip a room staff
 *   seat mid-term;
 * - a facilitator who is also a **parent** at the studio belongs in Welcome
 *   Families after they stop teaching — ejecting them from every room because
 *   a staff record went away is wrong, and it is the kind of wrong nobody
 *   notices for a month;
 * - trash is one click, and deletion of a CPT is not reliably deliberate.
 *
 * ⚠ **A domain hook, never the activity bus.** Behaviour rides domain hooks
 * (ecosystem CLAUDE.md, absolute rules); the bus is for things that happened
 * to a member, and this is a fact about a record.
 *
 * ## 🚨 Why one transition hook rather than the four the spec listed
 *
 * §4.1 named `before_delete_post`, `wp_trash_post`, `untrashed_post` and
 * `transition_post_status`. Trashing and untrashing **are** status
 * transitions (`publish` → `trash` → `publish`), so three of those four are
 * one hook wearing three hats — and subscribing to all of them would announce
 * the same change twice. `transition_post_status` covers every publish-state
 * change there is, including the ones nobody listed (`private`, `pending`, a
 * scheduled post going live).
 *
 * Deletion is genuinely separate, and it is a PAIR: the linked user id is only
 * readable **before** the row goes, and the resulting status is only correct
 * **after** it has gone. Hence `before_delete_post` to remember who, and
 * `deleted_post` to announce what — with the recompute excluding the post that
 * has just left, so a person holding two records is answered honestly.
 */
final class FacilitatorStatus {

	/**
	 * User ids captured on `before_delete_post`, keyed by post id, because
	 * `deleted_post` runs after the meta is gone.
	 *
	 * @var array<int, int>
	 */
	private array $pending_deletions = [];

	public function init(): void {
		add_action( 'transition_post_status', [ $this, 'on_transition' ], 10, 3 );
		add_action( 'before_delete_post', [ $this, 'remember_link' ], 5, 1 );
		add_action( 'deleted_post', [ $this, 'on_deleted' ], 10, 1 );
	}

	/**
	 * Any change in or out of `publish` on a linked instructor record.
	 *
	 * @param string   $new_status
	 * @param string   $old_status
	 * @param \WP_Post $post
	 */
	public function on_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || InstructorPostType::POST_TYPE !== $post->post_type ) {
			return;
		}

		// Only the publish boundary is a staff-status change. draft → pending
		// is a studio working on a bio page, and announcing it would teach
		// consumers to ignore this hook.
		if ( ( 'publish' === $new_status ) === ( 'publish' === $old_status ) ) {
			return;
		}

		$user_id = (int) get_post_meta( $post->ID, 'gg_instructor_user_id', true );
		if ( $user_id <= 0 ) {
			// A record nobody is linked to. There is no person to announce.
			return;
		}

		$this->announce( $user_id );
	}

	/**
	 * @param int $post_id
	 */
	public function remember_link( $post_id ): void {
		$post_id = (int) $post_id;
		if ( InstructorPostType::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}

		$user_id = (int) get_post_meta( $post_id, 'gg_instructor_user_id', true );
		if ( $user_id > 0 ) {
			$this->pending_deletions[ $post_id ] = $user_id;
		}
	}

	/**
	 * @param int $post_id
	 */
	public function on_deleted( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( $this->pending_deletions[ $post_id ] ) ) {
			return;
		}

		$user_id = $this->pending_deletions[ $post_id ];
		unset( $this->pending_deletions[ $post_id ] );

		// ⚠ Excluding the deleted post as well, because `deleted_post` can run
		// before the object cache has caught up on some hosts — belt and
		// braces on the one path where being wrong means telling a sibling
		// somebody left when they did not.
		$this->announce( $user_id, $post_id );
	}

	/**
	 * Recompute and tell whoever is listening.
	 *
	 * 🔑 The status is **recomputed, never assumed from the transition**. A
	 * studio that keeps two records for one person — an old bio and a new one
	 * — must not be reported as departed when the old one is unpublished.
	 */
	private function announce( int $user_id, int $exclude_post_id = 0 ): void {
		$is_facilitator = [] !== Identity::published_instructor_ids( $user_id, $exclude_post_id );

		/**
		 * Somebody's facilitator status changed.
		 *
		 * ⚠ A statement of fact, not an instruction. A consumer that removes
		 * people from things on `false` has misread it — see the class
		 * docblock for the three ways that goes wrong.
		 *
		 * @param int  $user_id        WP user id.
		 * @param bool $is_facilitator Whether they hold a published, linked record now.
		 */
		do_action( 'gather_grove/booking/facilitator_status_changed', $user_id, $is_facilitator );
	}
}
