<?php
/**
 * When the site moves to a new address, tell the studio that instructors'
 * calendar subscriptions need renewing (site identity spec §4, D4, 1.255.0).
 *
 * An instructor's feed link is `home_url( '/gather-grove-booking/calendar/{token}.ics' )`,
 * so after a move the link a calendar app subscribed to still names the old
 * address. The token itself is random (not salt-based) and keeps working at
 * the new address; only the subscription has to be made again. Nothing can be
 * fixed for the instructor, so this is a `todo` row on core's "This site
 * moved" notice, and only when at least one instructor has a feed link.
 *
 * Same shape as `Payments\StripeWebhookSiteMove`: the check runs on
 * `gather_grove/site/url_changed`, the outcome is stored (autoload off) and
 * `gather_grove/site/url_dependents` reports it.
 *
 * @package GatherGrove\Booking\Services\Calendar
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Calendar;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\Logger;

final class InstructorFeedSiteMove {

	/** Core's event (core 0.81.0). */
	public const EVENT = 'gather_grove/site/url_changed';

	/** Core's "what was updated" filter (core 0.85.0). */
	public const FILTER = 'gather_grove/site/url_dependents';

	/** The last move's outcome (autoload off). */
	public const OPTION = 'gather_grove_booking_site_move_calendar';

	public static function register(): void {
		add_action( self::EVENT, [ self::class, 'on_url_changed' ], 10, 2 );
		add_filter( self::FILTER, [ self::class, 'dependents' ], 10, 1 );
	}

	/**
	 * `gather_grove/site/url_changed`.
	 *
	 * @param mixed $old_home The old normalized home URL.
	 * @param mixed $new_home The new normalized home URL.
	 */
	public static function on_url_changed( $old_home, $new_home ): void {
		try {
			if ( ! self::any_feed() ) {
				delete_option( self::OPTION );
				return;
			}

			update_option(
				self::OPTION,
				[
					'status' => 'todo',
					'old'    => (string) $old_home,
					'new'    => (string) $new_home,
					'at'     => gmdate( 'Y-m-d H:i:s' ),
					'detail' => __( 'Instructors who added their class calendar to Google Calendar, Apple Calendar or Outlook need to add it again with their new link, shown on their instructor page. The old link stops updating.', 'gather-grove-booking' ),
				],
				false
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'InstructorFeedSiteMove: could not check calendar feeds', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * Whether any published instructor has a feed link (one indexed query).
	 */
	public static function any_feed(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off existence check on a person's click.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = %s AND m.meta_value <> '' AND p.post_type = 'ggrove_instructor' AND p.post_status = 'publish'
				LIMIT 1",
				InstructorCalendarFeed::TOKEN_META
			)
		);

		return null !== $found;
	}

	/**
	 * `gather_grove/site/url_dependents`: the stored outcome, as a row.
	 *
	 * @param mixed $rows Rows so far.
	 * @return mixed
	 */
	public static function dependents( $rows ) {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || 'todo' !== ( $stored['status'] ?? '' ) ) {
			return $rows;
		}

		$rows   = is_array( $rows ) ? $rows : [];
		$rows[] = [
			'label'   => __( 'Instructors\' calendar subscriptions', 'gather-grove-booking' ),
			'status'  => 'todo',
			'detail'  => (string) ( $stored['detail'] ?? '' ),
			'fix_url' => self::fix_url(),
		];

		return $rows;
	}

	/**
	 * The Instructors list; each instructor's page shows their feed link.
	 */
	public static function fix_url(): string {
		return admin_url( 'edit.php?post_type=ggrove_instructor' );
	}
}
