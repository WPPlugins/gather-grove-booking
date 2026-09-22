<?php
/**
 * Elementor dynamic tag — outputs the equipment / amenities list of the
 * current ggrove_room. Stored one-per-line; rendered as an HTML list so studios
 * can style it in a Text Editor or HTML widget.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

defined( 'ABSPATH' ) || exit;

final class RoomEquipmentTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_room_equipment';
	}

	public function get_title(): string {
		return esc_html__( 'Room: Equipment', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	public function get_placeholder(): string {
		return esc_html__( 'Yoga mats, bolsters, blocks', 'gather-grove-booking' );
	}

	protected function register_controls(): void {
		$this->add_control(
			'output_format',
			[
				'label'   => esc_html__( 'Format', 'gather-grove-booking' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'list',
				'options' => [
					'list'  => esc_html__( 'Bulleted list', 'gather-grove-booking' ),
					'comma' => esc_html__( 'Comma-separated', 'gather-grove-booking' ),
				],
			]
		);
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = RoomTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$raw = (string) get_post_meta( $post_id, 'gg_room_equipment', true );
		$items = array_filter(
			array_map( 'trim', preg_split( '/\r\n|\r|\n/', $raw ) ?: [] ),
			static fn( string $line ): bool => '' !== $line
		);

		if ( empty( $items ) ) {
			return;
		}

		if ( 'comma' === (string) $this->get_settings( 'output_format' ) ) {
			echo esc_html( implode( ', ', $items ) );
			return;
		}

		echo '<ul class="gg-room-equipment">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';
	}
}
