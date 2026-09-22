<?php
/**
 * Elementor dynamic tag — outputs the full teaching team (lead + co-instructors)
 * for the current ggrove_class post, joined as "Alex, Sam & Jordan" (Team Teaching).
 *
 * The lead-only `gg_class_instructor` tag is kept for back-compat; this tag is
 * the team-aware sibling. A single-instructor class renders identically to the
 * lead-only tag.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Services\SessionInstructors;

defined( 'ABSPATH' ) || exit;

final class ClassTeamTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_class_team';
	}

	public function get_title(): string {
		return esc_html__( 'Class: Teaching Team', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Jane Smith & Sam Lee', 'gather-grove-booking' );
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

		$names = array_column( SessionInstructors::for_class_named( (int) $post_id ), 'name' );
		$team  = SessionInstructors::join_names( $names );
		if ( '' !== $team ) {
			echo esc_html( $team );
		}
	}
}
