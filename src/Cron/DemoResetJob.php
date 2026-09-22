<?php
/**
 * Nightly demo wipe-and-reseed (Demo Mode, Phase 4d).
 *
 * Runs daily via WP-Cron on the gather_grove_demo_nightly_reset hook. Dormant
 * unless the GATHER_GROVE_DEMO_RESET_NIGHTLY wp-config constant opts in
 * (Decision 4.E) — so it only ever fires on the gathergrove.io public demo,
 * never on a customer site (which manages demo data manually via the Purge
 * button so training / staging isn't unexpectedly wiped).
 *
 * When enabled it purges every demo-flagged record (DemoDataService::purge —
 * which also gives real sessions their seats back and sweeps the guest
 * accounts) and then fires `gather_grove_demo_reseed` so the demo-scope
 * seeder restores a fresh sandbox. The seeder is Phase 4c; until it ships the
 * reset is wipe-only, which is correct — gathergrove.io won't enable nightly
 * reset until there's seed content to restore.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\DemoDataService;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Utilities\Logger;

final class DemoResetJob {

	/** The WP-Cron hook name for this job. */
	public const HOOK = 'gather_grove_demo_nightly_reset';

	/**
	 * Action fired after the wipe so the demo-scope seeder (Phase 4c) can
	 * restore a fresh sandbox. No listener until 4c ships (wipe-only).
	 */
	public const RESEED_ACTION = 'gather_grove_demo_reseed';

	/**
	 * Entry point called by the cron hook.
	 */
	public function run(): void {
		$mode = DemoMode::nightly_cleanup_mode();
		if ( 'off' === $mode ) {
			return; // Dormant unless a nightly cleanup mode is selected.
		}

		$purged = DemoDataService::purge();

		// 'reset' = wipe AND reseed the sample studio; 'purge' = wipe only,
		// leaving any curated is_demo=0 content (e.g. a bin/seed showroom) alone.
		if ( 'reset' === $mode ) {
			/**
			 * Fires after the nightly demo purge so a seeder can rebuild the
			 * sandbox. Phase 4c's demo-scope seeder hooks this.
			 */
			do_action( self::RESEED_ACTION );
		}

		Logger::info( 'Demo nightly cleanup complete', [ 'mode' => $mode, 'purged' => $purged ] );
	}
}
