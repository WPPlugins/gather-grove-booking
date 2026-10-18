<?php
/**
 * Desk notes — a note on a client that everyone working with them can read
 * and write: the Front Desk role on the client card, managers there and on
 * the admin client screen (Front Desk Phase 2, Rob 2026-10-17).
 *
 * WHY A SECOND NOTES FIELD: `internal_notes` is the studio's private record
 * and stays manager-only (`gg_manage_clients`, DeskClientCard). The desk
 * still needs somewhere to leave "shoulder injury — offer blocks" or "pays
 * by bank transfer on the 1st" for the next shift, and the managers need to
 * leave notes the desk will see. One shared field, with who changed it last.
 *
 * screen (free) shows and saves it too.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class DeskNotes {

	/** The longest note kept; more is trimmed (a note, not a file). */
	public const MAX_LENGTH = 2000;

	/**
	 * Saves the note and stamps who changed it. An unchanged note is left
	 * alone, so saving the admin Notes tab doesn't re-stamp it.
	 */
	public static function save( int $client_id, string $text ): bool {
		global $wpdb;

		$text = mb_substr( trim( sanitize_textarea_field( $text ) ), 0, self::MAX_LENGTH );

		$current = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, desk_notes FROM %i WHERE id = %d', DbTables::clients(), $client_id )
		);
		if ( ! $current ) {
			return false;
		}
		if ( (string) ( $current->desk_notes ?? '' ) === $text ) {
			return true;
		}

		$ok = false !== $wpdb->update(
			DbTables::clients(),
			[
				'desk_notes'            => '' === $text ? null : $text,
				'desk_notes_updated_by' => get_current_user_id() ?: null,
				'desk_notes_updated_at' => current_time( 'mysql', true ),
			],
			[ 'id' => $client_id ]
		);

		Logger::info( 'Desk notes updated', [
			'client_id' => $client_id,
			'user_id'   => get_current_user_id(),
			'cleared'   => '' === $text,
		] );

		return $ok;
	}

	/**
	 * The note as the client card shows it, or null when there is none.
	 *
	 * @return array{text: string, updated: string}|null
	 */
	public static function for_card( object $client ): ?array {
		$text = trim( (string) ( $client->desk_notes ?? '' ) );
		if ( '' === $text ) {
			return null;
		}
		return [
			'text'    => $text,
			'updated' => self::updated_label( $client ),
		];
	}

	/**
	 * "Updated by Kelly · Oct 17, 2026", or '' when never stamped.
	 */
	public static function updated_label( object $client ): string {
		$at = (string) ( $client->desk_notes_updated_at ?? '' );
		if ( '' === $at || '' === trim( (string) ( $client->desk_notes ?? '' ) ) ) {
			return '';
		}

		$user = get_userdata( (int) ( $client->desk_notes_updated_by ?? 0 ) );
		$when = wp_date( (string) get_option( 'date_format' ), DateTimeHelper::from_db( $at )->getTimestamp() );

		return $user instanceof \WP_User
			? sprintf(
				/* translators: 1: staff member's name, 2: date */
				__( 'Updated by %1$s · %2$s', 'gather-grove-booking' ),
				$user->display_name,
				$when
			)
			: sprintf(
				/* translators: %s: date */
				__( 'Updated %s', 'gather-grove-booking' ),
				$when
			);
	}
}
