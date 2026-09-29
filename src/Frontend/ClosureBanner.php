<?php
/**
 * "Studio closed" banner on the client My Account page and the instructor
 * dashboard (1.202.0, rule 173).
 *
 * Shown while a confirmed closure is upcoming (within
 * ClosureService::PORTAL_DAYS_AHEAD days) or in effect. A whole-studio
 * closure shows to everyone who opens the page; a narrower one only to the
 * people whose bookings (or classes) it cancelled. Lifted closures never show.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\ClosureService;

final class ClosureBanner {

	/** The banner for a client (their gg_clients id and WP user id). */
	public static function render_for_client( int $client_id, int $user_id ): void {
		if ( $client_id <= 0 && $user_id <= 0 ) {
			return;
		}
		self::render( ClosureService::portal_notices_for_client( $client_id, $user_id ) );
	}

	/** The banner for an instructor (their ggrove_instructor post id). */
	public static function render_for_instructor( int $instructor_id ): void {
		if ( $instructor_id <= 0 ) {
			return;
		}
		self::render( ClosureService::portal_notices_for_instructor( $instructor_id ) );
	}

	/**
	 * @param list<array{closure_id:int, title:string, dates:string, reason:string}> $notices
	 */
	private static function render( array $notices ): void {
		foreach ( $notices as $notice ) {
			$text = sprintf(
				/* translators: 1: closed dates, 2: the studio's reason (or the closure's title) */
				__( 'Studio closed %1$s — %2$s', 'gather-grove-booking' ),
				$notice['dates'],
				'' !== $notice['reason'] ? $notice['reason'] : $notice['title']
			);

			printf(
				'<div class="gg-booking-notice gg-booking-notice--warning gg-booking-closure-banner" role="status" data-closure-id="%d">%s</div>',
				(int) $notice['closure_id'],
				esc_html( $text )
			);
		}
	}
}
