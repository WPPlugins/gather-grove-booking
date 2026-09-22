<?php
/**
 * Editor-hint control for Gather Grove Elementor widgets.
 *
 * @package GatherGrove\Booking
 */

declare(strict_types=1);

namespace GatherGrove\Booking\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;

/**
 * The "Show editor hint" toggle + caption helper.
 *
 * Several widgets render a small orienting caption above their editor
 * placeholder ("Editor preview: Logged-Out Button", "Empty state preview", …).
 * It helps a studio know WHICH preview state they're looking at, but it is
 * editor-only chrome that takes layout space — on a small/inline widget (e.g.
 * a Login button set to Icon Only, dropped into a heading) the caption pushes
 * the real element around so the canvas no longer matches the live page.
 *
 * This trait makes that caption suppressible. The toggle defaults to OFF so the
 * editor canvas matches the live look out of the box (WYSIWYG by default);
 * studios who want the orientation labels back flip the one switch. The control
 * has NO front-end effect — the published page never renders the caption.
 *
 * Composed as a trait so the widget stays `final` (rule 145). Booking-local for
 * now (the shared Kit lives in gather-grove-core); fold into the core
 * `EditorPreviewControls` trait at the next planned core re-sync so every
 * sibling plugin's widgets inherit it.
 *
 * @see \GatherGrove\Core\Elementor\Kit\EditorPreviewControls
 */
trait EditorHintControls {

	/**
	 * Register the "Show editor hint" switcher inside the current controls
	 * section (the caller owns start/end_controls_section — register it right
	 * after `gg_register_editor_preview_controls()` in the Content → "Editor
	 * Preview" section). Only widgets that actually emit a caption need to call
	 * this; the helper reads the setting safely whether or not it was registered.
	 */
	protected function gg_register_editor_hint(): void {
		$this->add_control(
			'gg_editor_show_hint',
			[
				'label'        => esc_html__( 'Show editor hint', 'gather-grove-booking' ),
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'gather-grove-booking' ),
				'label_off'    => esc_html__( 'No', 'gather-grove-booking' ),
				'return_value' => 'yes',
				'default'      => '',
				'description'  => esc_html__( 'Editor only — show the small caption naming which preview state you are viewing. Off by default so the canvas matches the live look. No effect on the live page.', 'gather-grove-booking' ),
			]
		);
	}

	/**
	 * Whether the editor caption should render right now: true only when the
	 * studio turned the hint ON. Editor-only callers (placeholder branches) are
	 * the only consumers, so this does not re-check `is_edit_mode()`.
	 *
	 * @param array<string,mixed>|null $settings Optional pre-fetched settings.
	 */
	protected function gg_show_editor_hint( ?array $settings = null ): bool {
		if ( null === $settings ) {
			$settings = $this->get_settings_for_display();
		}
		return 'yes' === ( $settings['gg_editor_show_hint'] ?? '' );
	}

	/**
	 * Build the orienting caption markup, or '' when the hint is off. Returns a
	 * fully-escaped `<div>` so call sites can `echo` it directly. Pass the
	 * already-translated (but not-yet-escaped) state label.
	 *
	 * @param string                   $state_label Human label for the previewed state.
	 * @param array<string,mixed>|null $settings    Optional pre-fetched settings.
	 */
	protected function gg_editor_hint_label( string $state_label, ?array $settings = null ): string {
		if ( ! $this->gg_show_editor_hint( $settings ) ) {
			return '';
		}
		return '<div class="gg-booking-editor-placeholder__preview-label">'
			. esc_html__( 'Editor preview:', 'gather-grove-booking' ) . ' '
			. esc_html( $state_label )
			. '</div>';
	}
}
