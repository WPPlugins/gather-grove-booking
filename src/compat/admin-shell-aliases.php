<?php
/**
 * Back-compat aliases — old Booking Admin Shell namespace → gather-grove-core.
 *
 * The Admin Shell infrastructure moved out of GatherGrove\Booking\Admin\Shell\
 * and into gather-grove-core (GatherGrove\Core\Admin\Shell\) in ADR 0001
 * Phase 2. All first-party Booking code references the core classes directly;
 * these class_alias() shims exist only so any straggling reference to the old
 * Booking class names (a sibling plugin, a snippet, a cached opcode path) keeps
 * resolving for at least one major cycle, per ADR 0001's migration contract.
 *
 * Wired to gather_grove/core/loaded (fired by Core::boot() at plugins_loaded:0),
 * so the core classes are autoloadable by the time we alias them — and the
 * aliases exist before the host boots (10) or any module registers (20).
 *
 * REMOVE at the next major: these are a deprecation bridge, not a contract.
 *
 * @package GatherGrove\Booking
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'gather_grove/core/loaded',
	static function (): void {
		// old Booking class (alias)  =>  real core class (target).
		$aliases = [
			'GatherGrove\\Booking\\Admin\\Shell\\Contract'                       => 'GatherGrove\\Core\\Admin\\Shell\\Contract',
			'GatherGrove\\Booking\\Admin\\Shell\\Registry'                       => 'GatherGrove\\Core\\Admin\\Shell\\Registry',
			'GatherGrove\\Booking\\Admin\\Shell\\Bootstrap'                      => 'GatherGrove\\Core\\Admin\\Shell\\Bootstrap',
			'GatherGrove\\Booking\\Admin\\Shell\\Menu'                           => 'GatherGrove\\Core\\Admin\\Shell\\Menu',
			'GatherGrove\\Booking\\Admin\\Shell\\DashboardShellPage'             => 'GatherGrove\\Core\\Admin\\Shell\\DashboardShellPage',
			'GatherGrove\\Booking\\Admin\\Shell\\IntegrationsPage'               => 'GatherGrove\\Core\\Admin\\Shell\\IntegrationsPage',
			'GatherGrove\\Booking\\Admin\\Shell\\SettingsPage'                   => 'GatherGrove\\Core\\Admin\\Shell\\SettingsPage',
			'GatherGrove\\Booking\\Admin\\Shell\\DashboardWidget'                => 'GatherGrove\\Core\\Admin\\Shell\\DashboardWidget',
			'GatherGrove\\Booking\\Admin\\Shell\\Rest\\DashboardController'      => 'GatherGrove\\Core\\Admin\\Shell\\Rest\\DashboardController',
			'GatherGrove\\Booking\\Admin\\Shell\\Exceptions\\InvalidModuleException' => 'GatherGrove\\Core\\Admin\\Shell\\Exceptions\\InvalidModuleException',
		];

		foreach ( $aliases as $alias => $target ) {
			// Skip if the alias name is already taken or the core target is
			// somehow absent — never fatal on a back-compat bridge.
			if ( ! class_exists( $alias, false ) && ! interface_exists( $alias, false ) && class_exists( $target ) ) {
				class_alias( $target, $alias );
			}
		}
	},
	0
);
