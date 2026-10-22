<?php
/**
 * Shortcodes — the registry of Booking's page shortcodes (works without
 * Elementor, 1.252.0).
 *
 * Each client-facing surface that is an Elementor widget is ALSO a shortcode,
 * rendered by the same `src/Render/*Renderer.php` body, so a studio building
 * with WPBakery, Gutenberg, Divi or a classic theme gets the same schedule,
 * checkout, account page and login as an Elementor studio:
 *
 *     [gather_grove_schedule view="list"]
 *     [gather_grove_booking_form]
 *     [gather_grove_account]
 *
 * {@see self::schema()} enumerates every shortcode's attribute schema (see
 * {@see Shortcodes\ShortcodeAttributes}) — the single description a page
 * builder mapping (a WPBakery vc_map() layer) or the user docs are built from.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Frontend\Shortcodes\ShortcodeAttributes;

final class Shortcodes {

	/**
	 * tag => shortcode class (each with attributes() and render_shortcode()).
	 *
	 * A class that is not in this build is skipped.
	 *
	 * @return array<string, class-string>
	 */
	public static function all(): array {
		$map = [
			'gather_grove_schedule'       => Shortcodes\ScheduleShortcode::class,
			'gather_grove_booking_form'   => Shortcodes\BookingFormShortcode::class,
			'gather_grove_account'        => Shortcodes\AccountShortcode::class,
			'gather_grove_login'          => Shortcodes\LoginShortcode::class,
			'gather_grove_password_reset' => Shortcodes\PasswordResetShortcode::class,
			'gather_grove_instructor_dashboard' => Shortcodes\InstructorDashboardShortcode::class,
			'gather_grove_services'       => Shortcodes\ServicesShortcode::class,
			'gather_grove_sessions'       => Shortcodes\SessionsListShortcode::class,
			'gather_grove_instructor'     => Shortcodes\InstructorProfileShortcode::class,
		];

		// Memberships & packs: the shop shortcode file is not part of every build.
		
		// Space rentals (rule 232): the request-form shortcode file is not part of every build.
		
		// Gift cards for sale: the purchase shortcode file is not part of every build.
		

		return array_filter( $map, 'class_exists' );
	}

	/**
	 * Registers every shortcode. Called once from Plugin at boot.
	 */
	public static function register_hooks(): void {
		self::register();
	}

	/**
	 * add_shortcode() for every entry in {@see all()}.
	 */
	public static function register(): void {
		foreach ( self::all() as $tag => $class ) {
			add_shortcode( $tag, [ $class, 'render_shortcode' ] );
		}
	}

	/**
	 * Every shortcode's attribute schema, keyed by tag.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function schema(): array {
		$out = [];
		foreach ( self::all() as $tag => $class ) {
			$out[ $tag ] = $class::attributes();
		}
		// Shortcodes registered elsewhere, described here so the schema is
		// the whole list.
		$out[ \GatherGrove\Booking\Frontend\AppointmentEmbed::SHORTCODE ] = \GatherGrove\Booking\Frontend\AppointmentEmbed::attributes();
		
		return $out;
	}

	/**
	 * Renders a shortcode placement from its tag and raw attributes — used by
	 * REST fragments re-rendering a placement they found in a page.
	 *
	 * @param array<string, mixed> $atts
	 * @return array<string, mixed> The renderer settings the placement implies.
	 */
	public static function settings_for( string $tag, array $atts ): array {
		$class = self::all()[ $tag ] ?? null;
		if ( null === $class ) {
			return [];
		}
		$schema = $class::attributes();
		return ShortcodeAttributes::to_settings( $schema, ShortcodeAttributes::parse( $schema, $atts, $tag ) );
	}
}
