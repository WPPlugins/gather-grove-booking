<?php
/**
 * NotificationSilencer — detaches NotificationService + AutomationManager
 * listeners during a migration run; restores them after.
 *
 * Discovery is by instance identity (not by hook name list or method name list).
 * For every hook in the global `$wp_filter`, every priority bucket, every
 * registered callable — if the callable is `[obj, method]` where `obj` is
 * `===` one of the silenced service instances, the listener is snapshotted +
 * detached. On completion the snapshot is replayed via `add_action()` to
 * restore the original state.
 *
 * **Why instance identity, not method names?** Refactoring NotificationService
 * to add a new listener (e.g., `add_action( 'gather_grove_*', [ $this, 'new_method' ] )`)
 * must not silently break silencing. With identity-based discovery, new
 * listeners are picked up automatically — no code change here.
 *
 * **Cross-process crash recovery.** The detach snapshot is also persisted to a
 * transient so a long-running migration that crashes mid-flight (PHP fatal,
 * Action Scheduler worker died, server reboot) doesn't leave the studio's
 * notifications permanently muted. An `admin_init` listener checks for stale
 * runs (started > 1 hour, no completion logged) and force-restores.
 *
 * @package GatherGrove\Booking\Integrations\Migration\Support
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Support;

use GatherGrove\Booking\Automations\AutomationManager;
use GatherGrove\Booking\Services\NotificationService;

defined( 'ABSPATH' ) || exit;

final class NotificationSilencer {

	private const SNAPSHOT_TRANSIENT = 'gather_grove_migrate_silenced_hooks';
	private const RUN_START_TRANSIENT = 'gather_grove_migrate_run_started_at';
	private const CRASH_RECOVERY_GRACE = HOUR_IN_SECONDS;

	/**
	 * Service instances to detach from. Compared by `===` (identity).
	 *
	 * @var array<int, object>
	 */
	private array $services;

	/**
	 * Snapshot of detached listeners during an active run. Restored on
	 * run_completed / run_failed / crash recovery.
	 *
	 * Shape: list of [ hook, priority, callable, accepted_args ].
	 *
	 * @var array<int, array{hook:string, priority:int, callable:callable, accepted_args:int}>
	 */
	private array $detached_hooks = array();

	/**
	 * @param NotificationService $notifications The notification service instance to silence.
	 * @param AutomationManager   $automations   The automation manager instance to silence.
	 */
	public function __construct( NotificationService $notifications, AutomationManager $automations ) {
		$this->services = array( $notifications, $automations );
	}

	/**
	 * Wires migration-lifecycle listeners. Called by Registrar::register().
	 */
	public function register_hooks(): void {
		add_action( 'gather_grove/migrate/run_started',   array( $this, 'silence' ),       10 );
		add_action( 'gather_grove/migrate/run_completed', array( $this, 'restore' ),       10 );
		add_action( 'gather_grove/migrate/run_failed',    array( $this, 'restore' ),       10 );
		add_action( 'admin_init',                         array( $this, 'maybe_force_restore_after_crash' ), 10 );
	}

	/**
	 * Detaches every listener whose callable references one of the silenced
	 * service instances, across every WordPress hook + priority.
	 */
	public function silence(): void {
		global $wp_filter;

		$this->detached_hooks = array();

		if ( ! is_array( $wp_filter ) ) {
			return;
		}

		foreach ( $wp_filter as $hook_name => $hook_obj ) {
			if ( ! isset( $hook_obj->callbacks ) || ! is_array( $hook_obj->callbacks ) ) {
				continue;
			}
			foreach ( $hook_obj->callbacks as $priority => $listeners ) {
				if ( ! is_array( $listeners ) ) {
					continue;
				}
				foreach ( $listeners as $listener ) {
					if ( ! isset( $listener['function'] ) || ! is_array( $listener['function'] ) ) {
						continue;
					}
					$obj = $listener['function'][0] ?? null;
					if ( ! is_object( $obj ) ) {
						continue;
					}
					if ( ! $this->is_silenced_service( $obj ) ) {
						continue;
					}

					$this->detached_hooks[] = array(
						'hook'          => (string) $hook_name,
						'priority'      => (int) $priority,
						'callable'      => $listener['function'],
						'accepted_args' => (int) ( $listener['accepted_args'] ?? 1 ),
					);

					remove_action( (string) $hook_name, $listener['function'], (int) $priority );
				}
			}
		}

		// Persist for cross-process recovery. The transient outlives the
		// current request so an Action Scheduler worker that fired silence()
		// in process A can be restored from process B after a crash.
		set_transient( self::SNAPSHOT_TRANSIENT, $this->serializable_snapshot(), 24 * HOUR_IN_SECONDS );
		set_transient( self::RUN_START_TRANSIENT, time(), 24 * HOUR_IN_SECONDS );
	}

	/**
	 * Re-attaches every detached listener using the snapshot.
	 */
	public function restore(): void {
		// Prefer the in-memory snapshot when present (same request).
		$snapshot = ! empty( $this->detached_hooks )
			? $this->detached_hooks
			: $this->rehydrate_snapshot();

		foreach ( $snapshot as $entry ) {
			if ( ! is_array( $entry['callable'] ?? null ) || count( $entry['callable'] ) !== 2 ) {
				continue;
			}
			add_action(
				(string) $entry['hook'],
				$entry['callable'],
				(int) $entry['priority'],
				(int) $entry['accepted_args']
			);
		}

		$this->detached_hooks = array();
		delete_transient( self::SNAPSHOT_TRANSIENT );
		delete_transient( self::RUN_START_TRANSIENT );
	}

	/**
	 * Admin-side safety net for crashed runs. If a snapshot transient exists
	 * AND the recorded start time is older than the grace window, force a
	 * restore — better to send a stray email than to leave notifications
	 * permanently muted.
	 */
	public function maybe_force_restore_after_crash(): void {
		$started_at = get_transient( self::RUN_START_TRANSIENT );
		if ( false === $started_at ) {
			return;
		}
		if ( ( time() - (int) $started_at ) < self::CRASH_RECOVERY_GRACE ) {
			return;
		}
		$this->restore();
	}

	/**
	 * Test helper / introspection: returns the in-memory snapshot count.
	 * (Public for the Silencer integration test only.)
	 */
	public function detached_count(): int {
		return count( $this->detached_hooks );
	}

	/**
	 * Checks whether $obj is one of the configured silenced service instances.
	 */
	private function is_silenced_service( object $obj ): bool {
		foreach ( $this->services as $service ) {
			if ( $obj === $service ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Converts $detached_hooks to a transient-safe shape. Callables containing
	 * object instances can't be serialized cleanly across requests; we store
	 * `[ class_name, method_name ]` instead, and rehydrate by resolving the
	 * class via the Plugin container at restore time.
	 *
	 * @return array<int, array{hook:string, priority:int, class:string, method:string, accepted_args:int}>
	 */
	private function serializable_snapshot(): array {
		$out = array();
		foreach ( $this->detached_hooks as $entry ) {
			$callable = $entry['callable'];
			if ( ! is_array( $callable ) || count( $callable ) !== 2 || ! is_object( $callable[0] ) ) {
				continue;
			}
			$out[] = array(
				'hook'          => $entry['hook'],
				'priority'      => $entry['priority'],
				'class'         => get_class( $callable[0] ),
				'method'        => (string) $callable[1],
				'accepted_args' => $entry['accepted_args'],
			);
		}
		return $out;
	}

	/**
	 * Reads the transient snapshot and re-binds class names to live service
	 * instances via the Plugin container. Returns the same shape as
	 * `$detached_hooks` so `restore()` can re-attach them.
	 *
	 * @return array<int, array{hook:string, priority:int, callable:callable, accepted_args:int}>
	 */
	private function rehydrate_snapshot(): array {
		$raw = get_transient( self::SNAPSHOT_TRANSIENT );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$plugin = \GatherGrove\Booking\Plugin::instance();
		$out    = array();
		foreach ( $raw as $entry ) {
			$class = (string) ( $entry['class'] ?? '' );
			if ( '' === $class || ! $plugin->has( $class ) ) {
				continue;
			}
			$instance = $plugin->get( $class );
			$out[]    = array(
				'hook'          => (string) ( $entry['hook'] ?? '' ),
				'priority'      => (int) ( $entry['priority'] ?? 10 ),
				'callable'      => array( $instance, (string) ( $entry['method'] ?? '' ) ),
				'accepted_args' => (int) ( $entry['accepted_args'] ?? 1 ),
			);
		}
		return $out;
	}
}
