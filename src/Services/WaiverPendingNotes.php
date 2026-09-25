<?php
/**
 * The "⚠ Waiver pending" note: stamped when a booking is let through without
 * a signature, cleared the moment the signature arrives.
 *
 * BookingService Step 2d writes the note on every path that bypasses the
 * waiver gate on purpose — admin booking, walk-in, gifted seat, membership
 * auto-enrolment, a guest under `guest_waiver_mode = pending`, a named guest
 * seat. Until 1.188.0 only the guest-seat link ever took the note back off,
 * so a client who signed through the portal, a reminder link or the
 * sign-ahead page kept a roster note announcing a waiver they had already
 * signed. The note is now cleared on {@see WaiverSignature::create()}'s
 * `gather_grove_booking_waiver_signed` action, which every signing route
 * passes through.
 *
 * Only UPCOMING bookings are cleared. A past booking's note records that the
 * person attended owing a signature, which stays true after they sign.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\Logger;

final class WaiverPendingNotes {

	/** The text every pending note carries, whatever its context label. */
	public const MARKER = 'Waiver pending';

	public static function register(): void {
		add_action( 'gather_grove_booking_waiver_signed', [ self::class, 'on_signed' ], 20, 2 );
	}

	/**
	 * @param int $client_id gg_clients.id that just signed.
	 * @param int $waiver_id Waiver signed (unused — every pending booking is
	 *                       re-evaluated, since one signature can complete a
	 *                       set the booking needed).
	 */
	public static function on_signed( $client_id, $waiver_id = 0 ): void {
		unset( $waiver_id );

		try {
			self::clear_for_client( (int) $client_id );
		} catch ( \Throwable $e ) {
			// A notes clean-up must never make recording a signature fail.
			Logger::error( 'WaiverPendingNotes: clean-up after signing failed', [
				'client_id' => (int) $client_id,
				'error'     => $e->getMessage(),
			] );
		}
	}

	/**
	 * Removes every line carrying $marker from a notes blob. Returns null
	 * when nothing is left, so the column goes back to "no notes" rather
	 * than an empty string.
	 */
	public static function strip( string $notes, string $marker = self::MARKER ): ?string {
		$kept = array_filter(
			preg_split( '/\r\n|\r|\n/', $notes ) ?: [],
			static fn( string $line ): bool => ! str_contains( $line, $marker )
		);

		return empty( $kept ) ? null : implode( "\n", $kept );
	}

	/**
	 * Clears the pending note from each of the client's upcoming bookings
	 * whose subject no longer needs any unsigned waiver. A booking that still
	 * owes one (they signed the studio waiver but not the class's own) keeps
	 * its note.
	 *
	 * @return int Bookings updated.
	 */
	public static function clear_for_client( int $client_id ): int {
		global $wpdb;

		if ( $client_id <= 0 ) {
			return 0;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.notes, s.class_id, s.service_id
				 FROM %i b
				 INNER JOIN %i s ON s.id = b.session_id
				 WHERE b.client_id = %d
				   AND b.notes LIKE %s
				   AND s.start_datetime >= UTC_TIMESTAMP()",
				DbTables::bookings(),
				DbTables::sessions(),
				$client_id,
				'%' . $wpdb->esc_like( self::MARKER ) . '%'
			)
		);

		$updated = 0;

		foreach ( (array) $rows as $row ) {
			$service_id = (int) ( $row->service_id ?? 0 );
			$required   = $service_id > 0
				? WaiverService::get_required_waiver_ids_for( $service_id, 'gg_service_required_waiver' )
				: WaiverService::get_required_waiver_ids_for( (int) ( $row->class_id ?? 0 ), 'gg_class_required_waiver' );

			foreach ( $required as $wid ) {
				if ( ! WaiverService::has_valid_signature( $client_id, (int) $wid ) ) {
					continue 2;
				}
			}

			$wpdb->update(
				DbTables::bookings(),
				[
					'notes'      => self::strip( (string) $row->notes ),
					'updated_at' => current_time( 'mysql', true ),
				],
				[ 'id' => (int) $row->id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);
			++$updated;
		}

		if ( $updated > 0 ) {
			Logger::info( 'Cleared "Waiver pending" notes after signing', [
				'client_id' => $client_id,
				'bookings'  => $updated,
			] );
		}

		return $updated;
	}
}
