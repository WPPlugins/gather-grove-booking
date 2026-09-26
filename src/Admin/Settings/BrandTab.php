<?php
/**
 * Booking → Settings → Brand, after the brand moved into core (ADR 0016).
 *
 * The studio's brand — name, logo, palette, Elementor Variables, colors and
 * fonts — is set in core's Gather Grove → Settings → Brand
 * (`GatherGrove\Core\Brand\Admin\BrandSettingsPage`, core 0.64.0), so any
 * Gather Grove plugin can set it. This tab keeps its URL (old links and
 * bookmarks still land here) and holds the one brand field that is Booking's
 * alone: the Reports chart color.
 *
 * The chart color still lives in `gather_grove_branding` — no migration — and
 * this form posts the same `gather_grove_brand` settings group core registers.
 * Core's sanitisers merge over the stored value, so saving here never clears
 * the studio name, and saving there never clears the chart color. Booking
 * claims its key through `gather_grove/brand/sanitize_extra_key`; an
 * unclaimed key would be dropped.
 *
 * @package GatherGrove\Booking\Admin\Settings
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

use GatherGrove\Core\Brand\Admin\BrandSettingsPage;

defined( 'ABSPATH' ) || exit;

final class BrandTab {

	/** The Settings API page this tab's fields render under. */
	private const PAGE_SLUG = 'gg-booking-settings-brand';

	/** The `gather_grove_branding` key this tab owns. */
	private const CHART_KEY = 'chart_primary_color';

	public const CHART_PRIMARY_FALLBACK = '#254032';

	public function init(): void {
		add_action( 'admin_init', array( $this, 'register' ) );
		add_filter( BrandSettingsPage::FILTER_EXTRA_KEY, array( self::class, 'sanitize_chart_color' ), 10, 4 );
	}

	/** The Reports chart section — the only fields left on this tab. */
	public function register(): void {
		add_settings_section(
			'gg_brand_reports',
			esc_html__( 'Reports chart', 'gather-grove-booking' ),
			array( $this, 'render_reports_intro' ),
			self::PAGE_SLUG
		);
		add_settings_field(
			self::CHART_KEY,
			esc_html__( 'Chart primary color', 'gather-grove-booking' ),
			array( $this, 'render_chart_primary_color_field' ),
			self::PAGE_SLUG,
			'gg_brand_reports'
		);
	}

	/**
	 * Claim the chart color when a brand option is saved. Any other key is
	 * passed through untouched for another claimant.
	 *
	 * @param mixed  $value  Null until a screen claims the key.
	 * @param string $key    The submitted key.
	 * @param mixed  $raw    The submitted value.
	 * @param string $option The option being saved.
	 * @return mixed
	 */
	public static function sanitize_chart_color( $value, $key, $raw, $option ) {
		if ( BrandSettingsPage::OPTION_BRANDING !== $option || self::CHART_KEY !== $key ) {
			return $value;
		}

		$hex = sanitize_hex_color( trim( (string) $raw ) );
		return is_string( $hex ) && '' !== $hex ? $hex : null;
	}

	/**
	 * Where the studio's brand is set now. Same URL on every site: under the
	 * Gather Grove menu, or under Settings on a Booking-only site.
	 */
	public static function core_brand_url(): string {
		return admin_url( 'admin.php?page=gather-grove-settings&tab=' . BrandSettingsPage::MODULE_ID );
	}

	/** The card above the form, pointing at core's Brand screen. */
	public static function render_top(): void {
		// The chart color field's picker, with the same palette as the Email tab's.
		wp_add_inline_script(
			'gather-grove-admin',
			'jQuery( function ( $ ) { if ( $.fn.wpColorPicker ) { $( "#gg_brand_chart_primary_color" ).wpColorPicker( { palettes: '
				. wp_json_encode( \GatherGrove\Booking\Utilities\ClassColorHelper::palette() )
				. ' } ); } } );'
		);

		echo '<div class="notice notice-info inline gg-booking-notice"><p>'
			. esc_html__( 'Your studio name, logo, colors and fonts are shared by every Gather Grove plugin, so they now live in Gather Grove → Settings → Brand.', 'gather-grove-booking' )
			. ' <a class="button" href="' . esc_url( self::core_brand_url() ) . '">'
			. esc_html__( 'Open Brand settings', 'gather-grove-booking' )
			. '</a></p></div>';
	}

	/** Intro: the Reports chart section. */
	public function render_reports_intro(): void {
		echo '<p>' . esc_html__( 'Color used for the Revenue Trend line on the Reports page and the matching trend line in the PNG export. Leave blank to use the default Forest tone.', 'gather-grove-booking' ) . '</p>';
	}

	/** Field: the Reports chart color. */
	public function render_chart_primary_color_field(): void {
		$options = get_option( BrandSettingsPage::OPTION_BRANDING, array() );
		$value   = is_array( $options ) ? (string) ( $options[ self::CHART_KEY ] ?? '' ) : '';

		printf(
			'<input type="text" id="gg_brand_chart_primary_color" name="%1$s" value="%2$s" class="gg-booking-color-picker" data-default-color="%3$s" placeholder="%3$s" />',
			esc_attr( BrandSettingsPage::OPTION_BRANDING . '[' . self::CHART_KEY . ']' ),
			esc_attr( $value ),
			esc_attr( self::CHART_PRIMARY_FALLBACK )
		);
	}
}
