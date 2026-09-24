<?php
/**
 * Aliases Booking's two dashboard-tab filters onto core's re-homed contract.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * The P4 alias: anything registered on core's `gather_grove/portal/tabs` also
 * reaches Booking's client and instructor dashboards.
 *
 * ## Why an alias and not a replacement
 *
 * Booking's `client_dashboard_tabs` / `instructor_dashboard_tabs` have been the
 * member-facing tab contract since 1.64.0, and they **work**. The only thing
 * wrong with them was the namespace: Communities hard-coded a
 * `gather_grove/booking/…` filter name, which sits badly against *"Communities
 * works Booking-absent"* (shell spec §2.5.1). The contract did not need
 * inventing, only re-homing.
 *
 * So the old names stay live and this bridges into them. Three things that
 * buys, all of which a hard swap would have cost:
 *
 * - **Nothing breaks.** Third-party and studio registrations on the Booking
 *   names keep working, including ones nobody here knows about.
 * - **Booking still owns its own screen.** The widget validates, rejects
 *   shadowed ids and sorts *after* this filter runs, so a sibling cannot use
 *   the neutral name to smuggle a panel past checks the old name enforced.
 * - **No widget change at all.** The seam was already a filter; that is the
 *   whole reason this is one small class.
 *
 * ## 🔑 Role is the whole reason there are two callbacks
 *
 * The two dashboards ARE the two roles — a facilitator lives in the instructor
 * dashboard, a member in the client one. So each Booking filter maps to one
 * `Contract` role, and core stamps it into the context. That is what lets a
 * sibling register one callback and scope it, instead of the two callbacks the
 * old pair of filters forced on everybody.
 *
 * Guarded with `class_exists` and inert without core's `Portal\Shell\Tabs`:
 * the dashboards render exactly as they did, from the old filters alone.
 */
final class PortalTabsBridge {

	/** Booking's client-portal tab seam (ADR 0005). */
	public const CLIENT_FILTER = 'gather_grove/booking/client_dashboard_tabs';

	/** Booking's instructor-portal twin (1.64.0). */
	public const INSTRUCTOR_FILTER = 'gather_grove/booking/instructor_dashboard_tabs';

	/**
	 * Core's tab registry, named as a string so this file has no load-order or
	 * version dependency on core. ⚠ No leading backslash — see
	 * {@see ShellStrip} for the redeclare-fatal that habit prevents.
	 */
	private const TABS = 'GatherGrove\Core\Portal\Shell\Tabs';

	/** Core's `Contract::ROLE_*`, as literals for the same reason. */
	private const ROLE_MEMBER     = 'member';
	private const ROLE_INSTRUCTOR = 'instructor';

	/**
	 * Priority 20 — after the siblings that still register on the old names
	 * directly, so those keep their place and the neutral-filter tabs join a
	 * list that already exists rather than starting one.
	 */
	public function register_hooks(): void {
		add_filter( self::CLIENT_FILTER, [ $this, 'add_member_tabs' ], 20 );
		add_filter( self::INSTRUCTOR_FILTER, [ $this, 'add_instructor_tabs' ], 20 );
	}

	/**
	 * @param mixed $tabs The accumulating tab entries.
	 * @return mixed
	 */
	public function add_member_tabs( $tabs ) {
		return $this->merge( $tabs, self::ROLE_MEMBER );
	}

	/**
	 * @param mixed $tabs The accumulating tab entries.
	 * @return mixed
	 */
	public function add_instructor_tabs( $tabs ) {
		return $this->merge( $tabs, self::ROLE_INSTRUCTOR );
	}

	/**
	 * Resolve the neutral contract for one role and append what is new.
	 *
	 * The already-present check is by **id**, and it matters in both
	 * directions: a sibling mid-migration may register the same panel on both
	 * the old name and the new one for a release, and neither the studio nor
	 * the sibling should see it twice while that is true.
	 *
	 * ⚠ The host's own list is deliberately NOT passed into `for_role()`. Core
	 * would de-duplicate and re-sort it, quietly taking ownership of an
	 * ordering the widget already applies — and two sorts disagreeing about a
	 * tie is a rendering bug nobody can find.
	 *
	 * @param mixed $tabs
	 * @return mixed
	 */
	private function merge( $tabs, string $role ) {
		if ( ! is_array( $tabs ) || ! class_exists( self::TABS ) ) {
			return $tabs;
		}

		$seen = [];
		foreach ( $tabs as $existing ) {
			if ( is_array( $existing ) && isset( $existing['id'] ) ) {
				$seen[ (string) $existing['id'] ] = true;
			}
		}

		$registry = self::TABS;
		foreach ( $registry::for_role( $role ) as $tab ) {
			if ( isset( $seen[ $tab['id'] ] ) ) {
				continue;
			}
			$tabs[] = $tab;
		}

		return $tabs;
	}
}
