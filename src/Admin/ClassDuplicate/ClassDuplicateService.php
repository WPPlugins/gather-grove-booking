<?php
/**
 * Duplicate Class — clone a ggrove_class (settings, schedule, media) to a draft.
 *
 * Adds a "Duplicate" row action to the Classes list (InterArts feedback —
 * studios build many near-identical classes). Clicking it opens a small modal
 * (admin JS IIFE in gather-grove-admin.js) where the studio picks a title and
 * opts in/out of copying the Schedule + Media; everything else (settings,
 * pricing, booking rules, targeting, description, taxonomy terms) is always
 * copied. The clone is created as a DRAFT so:
 *   - the session generator never runs against it (rule 141 — drafts don't
 *     generate), so no sessions appear until the studio reviews + publishes;
 *   - the studio can rename / re-time / re-image before going live.
 *
 * What is intentionally NOT copied: existing sessions, bookings, attendance —
 * those are runtime data, not part of the class template. Schedule blocks, when
 * copied, get fresh block UUIDs (rule 107) so the clone's future sessions are
 * scoped to its own blocks and can never collide with the source's.
 *
 * @package GatherGrove\Booking\Admin\ClassDuplicate
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\ClassDuplicate;

defined( 'ABSPATH' ) || exit;

use WP_Post;

final class ClassDuplicateService {

	private const POST_TYPE    = 'ggrove_class';
	private const NONCE_PREFIX = 'gather_grove_duplicate_class_';

	/**
	 * Meta keys that define the class's SCHEDULE — skipped when the studio
	 * unchecks "Schedule". Covers both modes: drop-in schedule blocks (+ the
	 * legacy rrule mirror, rule 106) and enrollment course recurrence (rule 109).
	 *
	 * @var string[]
	 */
	private const SCHEDULE_META = [
		'gg_class_schedule_blocks',
		'gg_class_recurrence_rule',
		'gg_class_course_recurrence',
		'gg_class_course_start_date',
		'gg_class_course_schedule_style',
		'gg_class_course_custom_dates',
	];

	/**
	 * Meta keys for the class's MEDIA — skipped when the studio unchecks
	 * "Images & flyer" (rule 118). The native featured image (`_thumbnail_id`)
	 * is handled alongside these in the copy loop.
	 *
	 * @var string[]
	 */
	private const MEDIA_META = [
		'gg_class_flyer_id',
		'gg_class_gallery_ids',
	];

	public function init(): void {
		add_filter( 'post_row_actions', [ $this, 'add_row_action' ], 10, 2 );
		add_action( 'wp_ajax_gather_grove_duplicate_class', [ $this, 'ajax_duplicate' ] );
	}

	/**
	 * Adds the "Duplicate" link to each Classes-list row. The admin JS
	 * (gather-grove-admin.js) intercepts the click to open the modal; the data
	 * attributes carry everything the modal + AJAX call need.
	 *
	 * @param array<string,string> $actions Existing row actions.
	 * @param WP_Post              $post    The row's post.
	 * @return array<string,string>
	 */
	public function add_row_action( array $actions, WP_Post $post ): array {
		if ( self::POST_TYPE !== $post->post_type ) {
			return $actions;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$default_title = sprintf(
			/* translators: %s: the original class title */
			__( '%s (copy)', 'gather-grove-booking' ),
			$post->post_title
		);

		$actions['gg-duplicate-class'] = sprintf(
			'<a href="#" class="gg-duplicate-class" data-id="%1$d" data-title="%2$s" data-nonce="%3$s">%4$s</a>',
			(int) $post->ID,
			esc_attr( $default_title ),
			esc_attr( wp_create_nonce( self::NONCE_PREFIX . $post->ID ) ),
			esc_html__( 'Duplicate', 'gather-grove-booking' )
		);

		return $actions;
	}

	/**
	 * AJAX: clone a class to a draft. Returns the new draft's edit URL so the
	 * studio lands straight in the editor to review/publish.
	 */
	public function ajax_duplicate(): void {
		$source_id = isset( $_POST['source_id'] ) ? absint( wp_unslash( $_POST['source_id'] ) ) : 0;

		check_ajax_referer( self::NONCE_PREFIX . $source_id, 'nonce' );

		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to duplicate this class.', 'gather-grove-booking' ) ], 403 );
		}

		$source = get_post( $source_id );
		if ( ! ( $source instanceof WP_Post ) || self::POST_TYPE !== $source->post_type ) {
			wp_send_json_error( [ 'message' => __( 'Class not found.', 'gather-grove-booking' ) ], 404 );
		}

		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === $title ) {
			$title = sprintf(
				/* translators: %s: the original class title */
				__( '%s (copy)', 'gather-grove-booking' ),
				$source->post_title
			);
		}

		$copy_schedule = ! empty( $_POST['copy_schedule'] );
		$copy_media    = ! empty( $_POST['copy_media'] );

		// Create the draft shell. post_content is the class's rich description
		// (ggrove_class uses the classic editor, rule 21) — always carried.
		$new_id = wp_insert_post(
			[
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => $source->post_content,
				'post_excerpt' => $source->post_excerpt,
				'menu_order'   => $source->menu_order,
			],
			true
		);

		if ( is_wp_error( $new_id ) || 0 === (int) $new_id ) {
			wp_send_json_error( [ 'message' => __( 'Could not create the duplicate.', 'gather-grove-booking' ) ], 500 );
		}
		$new_id = (int) $new_id;

		$this->copy_taxonomies( $source_id, $new_id );
		$this->copy_meta( $source_id, $new_id, $copy_schedule, $copy_media );

		do_action( 'gather_grove_class_duplicated', $new_id, $source_id );

		wp_send_json_success(
			[
				'new_id'   => $new_id,
				'edit_url' => admin_url( 'post.php?post=' . $new_id . '&action=edit' ),
			]
		);
	}

	/**
	 * Copies every ggrove_class taxonomy (type / category / level) from source to
	 * the new draft.
	 */
	private function copy_taxonomies( int $source_id, int $new_id ): void {
		$taxonomies = get_object_taxonomies( self::POST_TYPE );
		foreach ( $taxonomies as $taxonomy ) {
			$term_ids = wp_get_object_terms( $source_id, $taxonomy, [ 'fields' => 'ids' ] );
			if ( is_array( $term_ids ) && ! empty( $term_ids ) ) {
				wp_set_object_terms( $new_id, array_map( 'intval', $term_ids ), $taxonomy );
			}
		}
	}

	/**
	 * Copies post meta from source to the new draft, honoring the Schedule /
	 * Media opt-outs. WP internals (`_*`) are skipped except the featured-image
	 * id, which the Media toggle governs. `gg_class_status` is deliberately NOT
	 * copied so the clone stays a clean draft that won't generate sessions until
	 * the studio configures + publishes it (rule 141). Schedule-block ids are
	 * re-minted (rule 107) when the schedule is copied.
	 */
	private function copy_meta( int $source_id, int $new_id, bool $copy_schedule, bool $copy_media ): void {
		$all_meta = get_post_meta( $source_id );
		if ( ! is_array( $all_meta ) ) {
			return;
		}

		foreach ( $all_meta as $key => $values ) {
			$key = (string) $key;

			// Leave the clone a clean draft (rule 141) — let the studio set status.
			if ( 'gg_class_status' === $key ) {
				continue;
			}

			// WP internals — but `_thumbnail_id` is media, governed below.
			if ( '_thumbnail_id' === $key ) {
				if ( ! $copy_media ) {
					continue;
				}
			} elseif ( str_starts_with( $key, '_' ) ) {
				continue;
			}

			if ( ! $copy_media && in_array( $key, self::MEDIA_META, true ) ) {
				continue;
			}
			if ( ! $copy_schedule && in_array( $key, self::SCHEDULE_META, true ) ) {
				continue;
			}

			foreach ( (array) $values as $raw ) {
				$value = maybe_unserialize( $raw );

				// Mint fresh block UUIDs so the clone's blocks (and the sessions
				// they'll generate once published) never collide with the source.
				if ( $copy_schedule && 'gg_class_schedule_blocks' === $key ) {
					$value = $this->remint_block_ids( (string) $value );
				}

				// wp_slash so add_post_meta's internal unslash restores the value
				// (re-serializing arrays correctly) — the canonical copy idiom.
				add_post_meta( $new_id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Replaces every schedule block's `id` with a fresh UUID (rule 107). Input
	 * and output are the JSON string stored in `gg_class_schedule_blocks`;
	 * returns the input unchanged if it isn't decodable block JSON.
	 */
	private function remint_block_ids( string $blocks_json ): string {
		$blocks = json_decode( $blocks_json, true );
		if ( ! is_array( $blocks ) ) {
			return $blocks_json;
		}

		foreach ( $blocks as &$block ) {
			if ( is_array( $block ) && isset( $block['id'] ) ) {
				$block['id'] = wp_generate_uuid4();
			}
		}
		unset( $block );

		return (string) wp_json_encode( $blocks );
	}
}
