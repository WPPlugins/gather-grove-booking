<?php
/**
 * Elementor dynamic tag — outputs the teaching team (lead + co-instructors) for
 * the next upcoming scheduled session of the current class, joined as
 * "Alex, Sam & Jordan" (Team Teaching). Substitute-aware via
 * SessionInstructors::for_session() (rule 51 — the lead slot resolves the
 * active substitute).
 *
 * The lead-only `gg_class_next_session_instructor` tag is kept for back-compat;
 * this is its team-aware sibling.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\SessionInstructors;

defined( 'ABSPATH' ) || exit;

final class ClassNextSessionTeamTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_next_session_team';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Next Session Team', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Maya Thompson & Sam Lee', 'gather-grove-booking' );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = get_the_ID();
		if ( 'ggrove_class' !== get_post_type( $post_id ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post && 'ggrove_class' === $queried->post_type ) {
				$post_id = $queried->ID;
			} else {
				return;
			}
		}

		global $wpdb;
		$session_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE class_id = %d AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				 ORDER BY start_datetime ASC LIMIT 1",
				DbTables::sessions(),
				$post_id
			)
		);

		if ( $session_id <= 0 ) {
			return;
		}

		$ids   = SessionInstructors::for_session( $session_id );
		$names = array_column( SessionInstructors::names_from_ids( $ids ), 'name' );
		$team  = SessionInstructors::join_names( $names );
		if ( '' !== $team ) {
			echo esc_html( $team );
		}
	}
}
