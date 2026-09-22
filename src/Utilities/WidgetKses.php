<?php
/**
 * WidgetKses — escape-on-output helper for Gather Grove widget/admin markup.
 *
 * The Elementor widgets and admin pages build their HTML in render helpers that
 * escape each attribute/value internally (esc_attr / esc_html / esc_url) and
 * return the assembled markup. PluginCheck (which runs PHPCS with
 * --ignore-annotations) can't trace that escaping across the method boundary and
 * flags the `echo` as unescaped. Routing those echoes through this helper makes
 * the escaping happen AT output — clearing the flag — while preserving every
 * tag + attribute the widgets legitimately emit.
 *
 * Why not plain wp_kses_post(): it allows our structural tags + (via
 * _wp_add_global_attributes) data-* and the common aria-* attributes, but it
 * does NOT allow form controls (input/select/option/textarea/button) or inline
 * SVG, which the booking/login/appointment widgets render. allowed() is
 * wp_kses_post's list extended with those, so nothing is stripped.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class WidgetKses {

	/**
	 * Allowed-HTML map: wp_kses_post + form controls + inline SVG.
	 * Memoised per request.
	 *
	 * IMPORTANT: wp_kses honours `data-*` only when it appears in the
	 * element's OWN attribute list (wp_kses_attr_check), and there is no
	 * `aria-*` wildcard at all — core's post allowlist carries both via
	 * _wp_add_global_attributes(). The entries built below REPLACE the core
	 * entry for their element, so $common must re-declare them; omitting
	 * them strips data-action/data-*-id hooks and breaks every JS-driven
	 * button/select rendered through this list (attendance marking, etc.).
	 */
	public static function allowed(): array {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}

		$allowed = wp_kses_allowed_html( 'post' );

		$common = [
			'class'            => true,
			'id'               => true,
			'style'            => true,
			'title'            => true,
			'role'             => true,
			'tabindex'         => true,
			'hidden'           => true,
			'data-*'           => true,
			'aria-controls'    => true,
			'aria-current'     => true,
			'aria-describedby' => true,
			'aria-details'     => true,
			'aria-disabled'    => true,
			'aria-expanded'    => true,
			'aria-hidden'      => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-live'        => true,
			'aria-modal'       => true,
			'aria-pressed'     => true,
			'aria-selected'    => true,
		];

		// Form controls (booking / login / appointment / reset widgets).
		$allowed['form']     = array_merge( $common, [ 'action' => true, 'method' => true, 'enctype' => true, 'novalidate' => true, 'autocomplete' => true ] );
		$allowed['input']    = array_merge( $common, [ 'type' => true, 'name' => true, 'value' => true, 'placeholder' => true, 'checked' => true, 'disabled' => true, 'readonly' => true, 'required' => true, 'min' => true, 'max' => true, 'step' => true, 'minlength' => true, 'maxlength' => true, 'pattern' => true, 'autocomplete' => true, 'inputmode' => true, 'list' => true, 'accept' => true, 'multiple' => true, 'size' => true ] );
		$allowed['select']   = array_merge( $common, [ 'name' => true, 'multiple' => true, 'disabled' => true, 'required' => true, 'size' => true, 'autocomplete' => true ] );
		$allowed['option']   = array_merge( $common, [ 'value' => true, 'selected' => true, 'disabled' => true, 'label' => true ] );
		$allowed['optgroup'] = array_merge( $common, [ 'label' => true, 'disabled' => true ] );
		$allowed['textarea'] = array_merge( $common, [ 'name' => true, 'rows' => true, 'cols' => true, 'placeholder' => true, 'disabled' => true, 'readonly' => true, 'required' => true, 'minlength' => true, 'maxlength' => true, 'wrap' => true ] );
		$allowed['button']   = array_merge( $common, [ 'type' => true, 'name' => true, 'value' => true, 'disabled' => true ] );
		$allowed['label']    = array_merge( $common, [ 'for' => true ] );
		$allowed['fieldset'] = $common;
		$allowed['legend']   = $common;
		$allowed['datalist'] = $common;

		// Inline SVG (icons, leaf marks).
		$svg = array_merge( $common, [
			'viewbox' => true, 'xmlns' => true, 'width' => true, 'height' => true,
			'fill' => true, 'stroke' => true, 'stroke-width' => true,
			'stroke-linecap' => true, 'stroke-linejoin' => true, 'stroke-miterlimit' => true,
			'd' => true, 'cx' => true, 'cy' => true, 'r' => true, 'rx' => true, 'ry' => true,
			'x' => true, 'y' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true,
			'points' => true, 'transform' => true, 'opacity' => true, 'fill-rule' => true,
			'clip-rule' => true, 'preserveaspectratio' => true, 'focusable' => true, 'offset' => true,
			'stop-color' => true, 'gradientunits' => true,
		] );
		foreach ( [ 'svg', 'path', 'g', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'use', 'defs', 'title', 'lineargradient', 'radialgradient', 'stop' ] as $el ) {
			$allowed[ $el ] = $svg;
		}

		return $allowed;
	}

	/**
	 * Allowed-HTML map for oEmbed output: allowed() + <iframe>.
	 *
	 * wp_oembed_get() returns provider HTML — an <iframe> for YouTube /
	 * Vimeo, a <blockquote> + <script> for X — and wp_kses_post() has no
	 * iframe entry, so filtering the embed through allowed() would strip the
	 * player. This list adds the iframe with the attributes those providers
	 * emit; src still passes wp_kses's protocol check (http/https only), and
	 * the provider's <script> is dropped (the blockquote keeps the link).
	 * Memoised per request.
	 */
	public static function embed(): array {
		static $embed = null;
		if ( null !== $embed ) {
			return $embed;
		}

		$embed           = self::allowed();
		$embed['iframe'] = [
			'src'             => true,
			'width'           => true,
			'height'          => true,
			'title'           => true,
			'class'           => true,
			'style'           => true,
			'name'            => true,
			'frameborder'     => true,
			'allow'           => true,
			'allowfullscreen' => true,
			'loading'         => true,
			'referrerpolicy'  => true,
			'sandbox'         => true,
			'scrolling'       => true,
			'marginwidth'     => true,
			'marginheight'    => true,
			'security'        => true,
			'data-*'          => true,
			'aria-label'      => true,
		];

		return $embed;
	}

	/**
	 * Filter pre-built (internally-escaped) markup through wp_kses with the
	 * widget allow-list. Returns the safe HTML for echoing.
	 */
	public static function r( string $html ): string {
		return wp_kses( $html, self::allowed() );
	}
}
