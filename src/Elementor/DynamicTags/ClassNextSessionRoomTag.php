<?php
/**
 * Elementor dynamic tag — outputs the Room name for the class's next
 * upcoming scheduled session, joining gg_sessions → wp_posts on
 * room_id. Empty when there is no future session, the session has no
 * room assigned, or the room post has been deleted.
 *
 * Pairs with the existing next-session tags
 * (gg_class_next_session_date, _time, _instructor, _location, etc.) so
 * studios can compose a full "next session" detail block in
 * Theme Builder templates.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;

final class ClassNextSessionRoomTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session_room';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session Room', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Studio A', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'empty_text',
			[
				'label'   => esc_html__( 'Empty Text', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => '',
			]
		);
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = $this->resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		global $wpdb;
		$room_name = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT rp.post_title
				 FROM %i s
				 INNER JOIN {$wpdb->posts} rp ON rp.ID = s.room_id
				 WHERE s.class_id = %d
				   AND s.status = 'scheduled'
				   AND s.start_datetime > UTC_TIMESTAMP()
				   AND s.room_id IS NOT NULL
				 ORDER BY s.start_datetime ASC
				 LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( null === $room_name || '' === $room_name ) {
			echo esc_html( (string) $this->get_settings( 'empty_text' ) );
			return;
		}

		echo esc_html( (string) $room_name );
	}

	private function resolve_post_id(): int {
		$post_id = (int) get_the_ID();
		if ( $post_id && 'ggrove_class' === get_post_type( $post_id ) ) {
			return $post_id;
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		return 0;
	}
}
