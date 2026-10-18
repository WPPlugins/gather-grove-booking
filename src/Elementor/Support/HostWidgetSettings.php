<?php
/**
 * Loads a placed widget instance's SAVED settings from the page's Elementor
 * data, so a body-mounted modal popup can inherit the on-page "Modal host"
 * widget's content settings (toggles / labels / button text / success message)
 * — not just its scoped Style CSS, which already matches via the JS
 * wrapper-chain rebuild.
 *
 * Reads `_elementor_data` directly (a stable JSON shape) and finds the element
 * by id, rather than instantiating an Elementor element — no dependency on
 * Elementor's internal element-factory APIs. Shared by BookingFormWidget and
 * AppointmentBookingWidget (both render their modal popup as a headless
 * fragment via the booking-form REST endpoint).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Support;

defined( 'ABSPATH' ) || exit;

final class HostWidgetSettings {

	/**
	 * Returns the saved Elementor settings for one element on a post, or [] when
	 * unresolvable (missing post / element / data). Missing keys are the
	 * caller's responsibility to back-fill (merge over its fragment defaults),
	 * so an untouched control behaves exactly as before.
	 *
	 * @param int    $post_id Post hosting the widget.
	 * @param string $el_id   Elementor element id (caller sanitises).
	 * @return array<string, mixed>
	 */
	/**
	 * The post id of the Elementor DOCUMENT currently rendering — the page, OR
	 * the Theme Builder template, that actually owns the widget being drawn.
	 *
	 * A "Modal host" widget records this on its marker so the booking popup can
	 * (1) load the host's saved settings from the right `_elementor_data` and
	 * (2) rebuild the host's `.elementor-{doc}` CSS wrapper-chain that matches
	 * the generated stylesheet. `get_the_ID()` is WRONG for template hosts: on a
	 * single-Class/Location/etc. Theme Builder template it returns the queried
	 * object (the class), not the template document — so the host's data + CSS
	 * live under a different post id and neither resolves. The current Elementor
	 * document's main id is correct in both cases (on a normal page it equals
	 * `get_the_ID()`); we fall back to `get_the_ID()` only when no document
	 * context is available.
	 */
	public static function current_document_id(): int {
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$documents = \Elementor\Plugin::$instance->documents ?? null;
			$current   = $documents ? $documents->get_current() : null;
			if ( $current ) {
				$doc_id = (int) $current->get_main_id();
				if ( $doc_id > 0 ) {
					return $doc_id;
				}
			}
		}

		return absint( get_the_ID() );
	}

	public static function load( int $post_id, string $el_id ): array {
		if ( $post_id <= 0 || '' === $el_id ) {
			return [];
		}

		// $post_id arrives from an unauthenticated REST param. Only published
		// documents may be read — otherwise this is an anonymous window into
		// draft/private page content via `_elementor_data`.
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return [];
		}

		// A shortcode placement (works without Elementor, 1.252.0): the id is
		// derived from the shortcode's tag + attributes, so find it again in
		// the post content and map its attributes to renderer settings.
		if ( \GatherGrove\Booking\Frontend\Shortcodes\ShortcodeAttributes::is_instance_id( $el_id ) ) {
			$placed = \GatherGrove\Booking\Frontend\Shortcodes\ShortcodeAttributes::find_in_post( $post_id, $el_id, array_keys( \GatherGrove\Booking\Frontend\Shortcodes::all() ) );
			return null === $placed ? [] : \GatherGrove\Booking\Frontend\Shortcodes::settings_for( $placed['tag'], $placed['atts'] );
		}

		$data = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_string( $data ) && '' !== $data ) {
			$data = json_decode( $data, true );
		}
		if ( ! is_array( $data ) ) {
			return [];
		}

		$found = self::find( $data, $el_id );
		return is_array( $found ) ? $found : [];
	}

	/**
	 * Recursively walks an Elementor elements tree for the element whose `id`
	 * matches and returns its `settings` array.
	 *
	 * @param array<int, mixed> $elements Elementor elements data (any depth).
	 * @param string            $el_id    Target element id.
	 * @return array<string, mixed>|null  Settings array, or null when not found.
	 */
	private static function find( array $elements, string $el_id ): ?array {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['id'] ) && (string) $element['id'] === $el_id ) {
				return ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) ? $element['settings'] : [];
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$nested = self::find( $element['elements'], $el_id );
				if ( null !== $nested ) {
					return $nested;
				}
			}
		}
		return null;
	}
}
