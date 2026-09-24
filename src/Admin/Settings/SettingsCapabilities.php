<?php
/**
 * Who may SAVE each settings tab.
 *
 * @package GatherGrove\Booking\Admin\Settings
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Aligns the capability WordPress demands on save with the one gating the page.
 *
 * ## 🚨 The bug this fixes: a Settings page that opens but cannot save
 *
 * The Settings submenu is registered with `gg_manage_settings`, and every
 * render path re-checks it. So a Gather Grove Admin — who holds that capability
 * and, deliberately, not `manage_options` — could open Settings, edit any
 * field, press Save, and be told *"Sorry, you are not allowed to manage options
 * for this site."*
 *
 * The reason is not in this plugin. Each tab posts to WordPress core's
 * `options.php`, which does:
 *
 *     $capability = apply_filters( "option_page_capability_{$option_page}", 'manage_options' );
 *
 * **`manage_options` is the default, and Booking never filtered it.** So the
 * menu gate said `gg_manage_settings` while the save gate said
 * `manage_options`, and the only capability distinguishing `gg_admin` from
 * `gg_manager` bought exactly nothing — the page rendered and the save died.
 * Found 2026-08-31 while auditing what promoting a manager to `gg_admin` would
 * actually grant: all seven groups rejected the save.
 *
 * ⚠ Registering the filter is therefore not a widening of access. It is what
 * makes the *existing, already-granted* capability mean what the menu has been
 * claiming it means since the page shipped.
 *
 * ## Payments is deliberately absent
 *
 * 🔑 `gather_grove_payments` is **not** in the map, so it keeps core's
 * `manage_options` default. That tab holds `stripe_secret_key` and
 * `stripe_webhook_secret` — live credentials that move real money — and Booking
 * already treats that tier as owner-only: `StripeSettingsAjax` and
 * `FactoryResetPage` are both `manage_options`, the latter documented as
 * "stricter than the rest of the plugin because resetting destroys financial
 * data". A studio's Gather Grove Admin runs the studio; the site owner keeps
 * the keys.
 *
 * ⚠ And because a tab nobody can save must not be a tab they can see —
 * that is the very bug above — `SettingsPage` hides Payments from anyone
 * without `manage_options`. **The two rules are one decision: what is visible
 * is saveable.** Changing one without the other reintroduces the dead-save.
 *
 * @since 1.155.0
 */
final class SettingsCapabilities {

	/**
	 * Settings groups a Gather Grove Admin may save.
	 *
	 * Mirrors `SettingsPage::TAB_SETTINGS` plus `gather_grove_automations`
	 * (a second form inside the Email tab), minus `gather_grove_payments`.
	 *
	 * ⚠ A group missing from this list is not "denied" — it silently falls back
	 * to core's `manage_options`. So adding a settings tab without adding its
	 * group here reproduces the original bug for that tab. `SettingsPage`'s
	 * TAB_SETTINGS and this list are meant to be read together.
	 *
	 * @var list<string>
	 */
	public const SAVEABLE_GROUPS = array(
		'gather_grove_general',
		'gather_grove_booking',
		'gather_grove_notifications',
		'gather_grove_email',
		'gather_grove_automations',
		'gather_grove_brand',
		'gather_grove_integrations',
	);

	/**
	 * The capability the Settings menu, every render path, and now every save
	 * all agree on.
	 */
	public const CAPABILITY = 'gg_manage_settings';

	/**
	 * Groups that stay at core's `manage_options` default — see the class
	 * docblock. Declared rather than merely omitted so the exclusion is
	 * greppable and the reason is attached to it.
	 *
	 * @var list<string>
	 */
	public const OWNER_ONLY_GROUPS = array(
		'gather_grove_payments',
	);

	/**
	 * Registers one `option_page_capability_*` filter per saveable group.
	 */
	public static function register(): void {
		foreach ( self::SAVEABLE_GROUPS as $group ) {
			add_filter(
				'option_page_capability_' . $group,
				static fn (): string => self::CAPABILITY
			);
		}
	}

	/**
	 * Whether the current user may save the given settings group.
	 *
	 * Used by `SettingsPage` to decide which tabs to render, so that visibility
	 * and saveability cannot drift apart.
	 */
	public static function can_save( string $group ): bool {
		$capability = in_array( $group, self::SAVEABLE_GROUPS, true )
			? self::CAPABILITY
			: 'manage_options';

		return current_user_can( $capability );
	}
}
