<?php
/**
 * Schedules booking-driven automations.
 *
 * Phase 1.2 scope:
 *   - inactivity_winback (lifecycle reschedule on every payment_confirmed)
 *
 * Phase 1.4 scope:
 *   - class_full_alert (admin alert when a session crosses the
 *     configured capacity threshold)
 *
 * Phase 1.5 scope:
 *   - comeback_welcome      (immediate, when prior booking > N days ago)
 *   - first_class_in_type   (immediate, when class type is novel for client)
 *   - pre_class_prep        (start_at - N hours, per booking)
 *
 * Hook: gather_grove_booking_payment_confirmed (rule 83)
 *   ($booking_id, $session_id, $client_id, $payment_status)
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Listeners;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationScheduler;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Utilities\Logger;

final class BookingListener {

	public function init(): void {
		add_action( 'gather_grove_booking_payment_confirmed', [ $this, 'on_payment_confirmed' ], 10, 4 );
	}

	/**
	 * @param int    $booking_id
	 * @param int    $session_id
	 * @param int    $client_id     gg_clients.id (rule 35)
	 * @param string $payment_status
	 */
	public function on_payment_confirmed( int $booking_id, int $session_id, int $client_id, string $payment_status ): void {
		if ( $client_id > 0 ) {
			$this->schedule_inactivity_winback( $client_id );
			$this->maybe_schedule_comeback_welcome( $client_id, $booking_id );
			$this->maybe_schedule_first_class_in_type( $client_id, $booking_id, $session_id );
		}

		if ( $booking_id > 0 ) {
			$this->maybe_schedule_pre_class_prep( $booking_id, $session_id );
		}

		if ( $session_id > 0 ) {
			$this->maybe_alert_class_full( $session_id );
		}
	}

	/**
	 * Pushes the client's inactivity timer forward by the configured delay.
	 *
	 * Uses schedule_lifecycle so each booking resets the clock to a single
	 * pending row — no orphaned "old timer" rows linger after the client
	 * comes back. If no delay is configured (somehow), default to 45 days
	 * to match the spec's documented default.
	 */
	private function schedule_inactivity_winback( int $client_id ): void {
		$type = AutomationType::INACTIVITY_WINBACK;

		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$days = AutomationConfig::delay( $type );
		if ( null === $days || $days <= 0 ) {
			$days = 45;
		}

		try {
			$when = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )
				->modify( '+' . $days . ' days' );
		} catch ( \Throwable $e ) {
			Logger::error( 'BookingListener: winback datetime build failed', [ 'error' => $e->getMessage() ] );
			return;
		}

		AutomationScheduler::schedule_lifecycle(
			$type,
			$when,
			[
				'client_id'    => $client_id,
				'related_id'   => $client_id,
				'related_type' => 'client',
			]
		);
	}

	/**
	 * Schedules an admin class_full_alert when this booking pushes the
	 * session at or above the configured capacity threshold.
	 *
	 * Idempotent per session via fixed key — the schedule call returns 0
	 * once an alert row already exists for this session, so subsequent
	 * bookings beyond the threshold do not re-fire.
	 */
	private function maybe_alert_class_full( int $session_id ): void {
		global $wpdb;

		$type = AutomationType::CLASS_FULL_ALERT;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, capacity, seats_taken, status, class_id
				 FROM %i
				 WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session || 'scheduled' !== ( $session->status ?? '' ) ) {
			return;
		}

		$capacity    = (int) ( $session->capacity ?? 0 );
		$seats_taken = (int) ( $session->seats_taken ?? 0 );
		if ( $capacity <= 0 ) {
			return;
		}

		// Threshold via per-class override (capacity_threshold extras key)
		// then global delay value, falling back to 80%.
		$class_id = (int) ( $session->class_id ?? 0 );
		$resolved = AutomationConfig::resolve( $type, $class_id ?: null );
		$threshold = is_int( $resolved['delay'] ?? null ) && $resolved['delay'] > 0
			? (int) $resolved['delay']
			: 80;
		if ( $threshold > 100 ) {
			$threshold = 100;
		}

		$current_pct = (int) floor( ( $seats_taken / $capacity ) * 100 );
		if ( $current_pct < $threshold ) {
			return;
		}

		AutomationScheduler::schedule(
			$type,
			'now',
			[
				'related_id'      => $session_id,
				'related_type'    => 'session',
				'idempotency_key' => $type . ':session_' . $session_id,
				'payload'         => [ 'threshold_pct' => $threshold ],
			]
		);
	}

	/**
	 * Schedules a comeback_welcome row when the client's previous booking
	 * (excluding the current one) is older than the configured threshold.
	 *
	 * Idempotent per (client, current_booking_id) — only the booking that
	 * triggered the comeback gets the email, not every subsequent booking
	 * in the same flow.
	 */
	private function maybe_schedule_comeback_welcome( int $client_id, int $current_booking_id ): void {
		global $wpdb;

		$type = AutomationType::COMEBACK_WELCOME;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$days_threshold = AutomationConfig::delay( $type );
		if ( null === $days_threshold || $days_threshold <= 0 ) {
			$days_threshold = 60;
		}

		$prior = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(created_at)
				 FROM %i
				 WHERE client_id = %d
				   AND id <> %d
				   AND status IN ('confirmed','attended')",
				DbTables::bookings(),
				$client_id,
				$current_booking_id
			)
		);

		if ( empty( $prior ) ) {
			return;
		}

		try {
			$prior_dt = new \DateTimeImmutable( (string) $prior, new \DateTimeZone( 'UTC' ) );
			$now_dt   = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
			$days     = (int) $prior_dt->diff( $now_dt )->days;
		} catch ( \Throwable ) {
			return;
		}

		if ( $days < $days_threshold ) {
			return;
		}

		AutomationScheduler::schedule(
			$type,
			'now',
			[
				'client_id'       => $client_id,
				'related_id'      => $current_booking_id,
				'related_type'    => 'booking',
				'idempotency_key' => $type . ':booking_' . $current_booking_id,
				'payload'         => [ 'days_away' => $days ],
			]
		);
	}

	/**
	 * Schedules a first_class_in_type row when the booked session's class
	 * carries a ggrove_class_type term the client has never previously
	 * attended. "Never previously attended" looks at attended bookings
	 * specifically — booking-without-attending should not consume the
	 * "first class in this type" event.
	 */
	private function maybe_schedule_first_class_in_type( int $client_id, int $booking_id, int $session_id ): void {
		global $wpdb;

		$type = AutomationType::FIRST_CLASS_IN_TYPE;
		if ( ! AutomationConfig::is_enabled( $type ) ) {
			return;
		}

		$class_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT class_id FROM %i WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( $class_id <= 0 ) {
			return;
		}

		$type_terms = wp_get_post_terms( $class_id, 'ggrove_class_type', [ 'fields' => 'ids' ] );
		if ( is_wp_error( $type_terms ) || empty( $type_terms ) ) {
			return;
		}
		$type_terms = array_map( 'intval', $type_terms );

		// One row per (client, taxonomy term) — they can have a "first"
		// in each type independently. Idempotency key uses the term ID.
		// We pick the FIRST term on the class (taxonomy ordering) as the
		// primary type for the email — matches how class archives display.
		$primary_term_id = (int) $type_terms[0];

		$idempotency_key = $type . ':client_' . $client_id . ':term_' . $primary_term_id;
		if ( AutomationScheduler::exists( $idempotency_key ) ) {
			return;
		}

		// Has this client ever attended a class with the same primary
		// type? If yes, this is not their first.
		$prior = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM %i a
				 JOIN %i b ON b.id = a.booking_id
				 JOIN %i s ON s.id = b.session_id
				 JOIN {$wpdb->prefix}term_relationships tr ON tr.object_id = s.class_id
				 JOIN {$wpdb->prefix}term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				 WHERE b.client_id = %d
				   AND a.status = 'attended'
				   AND tt.taxonomy = 'ggrove_class_type'
				   AND tt.term_id = %d",
				DbTables::attendance(),
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
				$primary_term_id
			)
		);

		if ( $prior > 0 ) {
			return;
		}

		$class_post = get_post( $class_id );
		$term       = get_term( $primary_term_id, 'ggrove_class_type' );

		AutomationScheduler::schedule(
			$type,
			'now',
			[
				'client_id'       => $client_id,
				'related_id'      => $booking_id,
				'related_type'    => 'booking',
				'idempotency_key' => $idempotency_key,
				'payload'         => [
					'class_name' => $class_post ? (string) $class_post->post_title : '',
					'type_name'  => $term && ! is_wp_error( $term ) ? (string) $term->name : '',
					'term_id'    => $primary_term_id,
				],
			]
		);
	}

	/**
	 * Schedules a pre_class_prep row at session.start - delay (default
	 * 48 hours). Per-class eligible — ClassMetaBox can override the
	 * delay and the body via post meta.
	 */
	private function maybe_schedule_pre_class_prep( int $booking_id, int $session_id ): void {
		global $wpdb;

		// Need the session's class_id for per-class config resolution.
		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, start_datetime, status
				 FROM %i
				 WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);
		if ( ! $session || 'scheduled' !== ( $session->status ?? '' ) ) {
			return;
		}

		$class_id = (int) ( $session->class_id ?? 0 );
		$type     = AutomationType::PRE_CLASS_PREP;
		if ( ! AutomationConfig::is_enabled( $type, $class_id ?: null ) ) {
			return;
		}

		$hours = AutomationConfig::delay( $type, $class_id ?: null );
		if ( null === $hours || $hours <= 0 ) {
			$hours = 48;
		}

		try {
			$start = new \DateTimeImmutable( (string) $session->start_datetime, new \DateTimeZone( 'UTC' ) );
			$when  = $start->modify( '-' . $hours . ' hours' );
		} catch ( \Throwable $e ) {
			Logger::error( 'BookingListener: pre_class_prep datetime build failed', [ 'error' => $e->getMessage() ] );
			return;
		}

		// If the window already passed (booking made within the prep
		// window), skip — sending "see you in 48 hours" 2 hours before
		// class is awkward.
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		if ( $when <= $now ) {
			return;
		}

		AutomationScheduler::schedule(
			$type,
			$when,
			[
				'related_id'      => $booking_id,
				'related_type'    => 'booking',
				'idempotency_key' => $type . ':booking_' . $booking_id,
			]
		);
	}
}
