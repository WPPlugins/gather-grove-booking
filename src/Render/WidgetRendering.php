<?php
/**
 * WidgetRendering — the small slice of Elementor's widget API that Booking's
 * render code reads, implemented on a plain settings array (works without
 * Elementor, 1.252.0).
 *
 * Every `src/Render/*Renderer.php` uses this trait. The renderer bodies were
 * moved verbatim out of the Elementor widgets' render() methods, so they still
 * say `$this->get_settings_for_display()`, `$this->get_id()`,
 * `$this->gg_preview_state()` … — this trait answers those calls from the
 * settings array the caller hands in (the widget's own
 * get_settings_for_display(), or a shortcode's attributes merged over the
 * renderer's defaults()), and never touches an Elementor class unless
 * Elementor is actually loaded.
 *
 * The Elementor-coupled helpers from the core Kit traits
 * (EditorPreviewControls, EditorHintControls, BookButtonBehavior) are
 * re-implemented here with the same names and the same answers, guarded by
 * {@see self::is_edit_mode()}; the palette wrapper helpers come straight from
 * core's PaletteControls trait (they are pure).
 *
 * @package GatherGrove\Booking\Render
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render;

defined( 'ABSPATH' ) || exit;

trait WidgetRendering {

	use \GatherGrove\Core\Elementor\Kit\PaletteControls;

	/** @var array<string, mixed> */
	private array $settings = [];

	private string $element_id = '';

	/**
	 * @param array<string, mixed> $settings Display settings (already parsed —
	 *                                       dynamic tags resolved by Elementor,
	 *                                       or shortcode attributes mapped).
	 * @param string               $id       Element id: Elementor's widget id,
	 *                                       or a shortcode instance id.
	 */
	public function __construct( array $settings = [], string $id = '' ) {
		$this->settings   = $settings;
		$this->element_id = $id;
	}

	/**
	 * Renders straight from a settings array merged over {@see defaults()} —
	 * what a shortcode calls. Returns the markup instead of printing it.
	 *
	 * @param array<string, mixed> $settings Overrides for the defaults.
	 */
	public static function render_to_string( array $settings = [], string $id = '' ): string {
		$instance = new self( array_merge( self::defaults(), $settings ), $id );
		ob_start();
		try {
			$instance->render();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		return (string) ob_get_clean();
	}

	/**
	 * Settings by key, or all of them — Elementor's Controls_Stack signature.
	 *
	 * @return mixed
	 */
	public function get_settings_for_display( ?string $key = null ) {
		if ( null === $key ) {
			return $this->settings;
		}
		return $this->settings[ $key ] ?? null;
	}

	/**
	 * Raw settings — identical to the display settings here (nothing to parse).
	 *
	 * @return mixed
	 */
	public function get_settings( ?string $key = null ) {
		return $this->get_settings_for_display( $key );
	}

	public function get_id(): string {
		return $this->element_id;
	}

	/**
	 * Whether we are rendering inside the Elementor editor canvas. Always false
	 * without Elementor (and on every live page).
	 */
	protected static function is_edit_mode(): bool {
		if ( ! did_action( 'elementor/loaded' ) || ! class_exists( '\Elementor\Plugin', false ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return false;
		}
		try {
			$editor = \Elementor\Plugin::$instance->editor ?? null;
			return $editor && $editor->is_edit_mode();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Placeholder image URL for the editor's sample cards: Elementor's own when
	 * it is loaded (unchanged output), else Booking's bundled one.
	 */
	protected static function placeholder_image_src(): string {
		if ( did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Utils', false ) && method_exists( '\Elementor\Utils', 'get_placeholder_image_src' ) ) {
			return (string) \Elementor\Utils::get_placeholder_image_src();
		}
		return GATHER_GROVE_PLUGIN_URL . 'assets/images/placeholder.svg';
	}

	// -------------------------------------------------------------------------
	// Kit helpers — same names and answers as the core / Booking Kit traits.
	// -------------------------------------------------------------------------

	/**
	 * @param array<string,mixed>|null $settings
	 */
	protected function gg_preview_real_data( ?array $settings = null ): bool {
		if ( ! self::is_edit_mode() ) {
			return false;
		}
		$settings ??= $this->get_settings_for_display();
		return 'real' === ( $settings['gg_editor_preview_source'] ?? 'sample' );
	}

	/**
	 * @param array<string,mixed>|null $settings
	 */
	protected function gg_preview_state( ?array $settings = null ): string {
		$settings ??= $this->get_settings_for_display();
		return (string) ( $settings['gg_editor_preview_state'] ?? 'default' );
	}

	/**
	 * @param array<string,mixed>|null $settings
	 */
	protected function gg_interactive_state_class( ?array $settings = null ): string {
		if ( ! self::is_edit_mode() ) {
			return '';
		}
		$settings ??= $this->get_settings_for_display();
		$state      = (string) ( $settings['gg_preview_interactive_state'] ?? '' );
		return in_array( $state, [ 'hover', 'focus', 'selected' ], true ) ? 'gg-force-' . $state : '';
	}

	/**
	 * @param array<string,mixed>|null $settings
	 */
	protected function gg_show_editor_hint( ?array $settings = null ): bool {
		$settings ??= $this->get_settings_for_display();
		return 'yes' === ( $settings['gg_editor_show_hint'] ?? '' );
	}

	/**
	 * @param array<string,mixed>|null $settings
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

	/**
	 * @param array<string,mixed> $settings
	 */
	protected function gg_book_button_is_modal( array $settings, string $key = 'book_button_behavior' ): bool {
		return 'modal' === ( $settings[ $key ] ?? 'modal' );
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	protected function gg_book_button_modal_attr( array $settings, string $key = 'book_button_behavior' ): string {
		return $this->gg_book_button_is_modal( $settings, $key ) ? ' data-gg-modal="1"' : '';
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	protected function gg_maybe_enqueue_booking_modal( array $settings, string $key = 'book_button_behavior' ): void {
		if ( $this->gg_book_button_is_modal( $settings, $key ) ) {
			wp_enqueue_script( 'gather-grove-booking' );
			// The popup's waiver gate can fetch a form waiver (#308); its Forms
			// bundle must already be on the page for it to mount.
			\GatherGrove\Booking\Services\FormsBridge::enqueue_for_all_active();
		}
	}
}
