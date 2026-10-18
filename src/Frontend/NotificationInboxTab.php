<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\NotificationInboxService;
use GatherGrove\Booking\Utilities\DateTimeHelper;

/**
 * The portal Inbox — one tab, registered on BOTH dashboard seams.
 *
 * A notification recipient might live in either portal (a parent in the
 * client dashboard, a facilitator in the instructor dashboard, a dual-role
 * human in both), so the same panel registers on the client seam AND the
 * instructor seam. The client widget merges externals with its native tabs
 * by order, so 2 slots Inbox right after Bookings; the instructor widget
 * renders externals after its native pair, where 2 puts Inbox first.
 *
 * The tab label carries the unread count ("Inbox (3)") — computed at filter
 * time, one indexed COUNT per dashboard render, and the cheapest possible
 * "something is waiting for you" signal short of chrome the widgets don't
 * have. Dismiss / mark-all-read behaviour lives in gather-grove-booking-core.js
 * against the NotificationsController routes.
 *
 * 'inbox' is not a reserved slug on either seam, and this class must stay
 * the only registrant of it (first valid registrant wins nothing — the
 * widgets render duplicate ids as duplicate panels).
 */
final class NotificationInboxTab {

	public function register_hooks(): void {
		add_filter( 'gather_grove/booking/client_dashboard_tabs', [ $this, 'register_tab' ] );
		add_filter( 'gather_grove/booking/instructor_dashboard_tabs', [ $this, 'register_tab' ] );
	}

	/**
	 * @param array<int, array{id:string,label:string,order:int,render:callable}> $tabs
	 * @return array<int, array{id:string,label:string,order:int,render:callable}>
	 */
	public function register_tab( array $tabs ): array {
		// Both seams fire for logged-in dashboards, but the filter also runs
		// for guest fallbacks on some paths — an unresolved viewer gets no tab
		// rather than an inbox that renders empty-for-the-wrong-reason.
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return $tabs;
		}

		$unread = ( new NotificationInboxService() )->unread_count( $user_id );
		$label  = __( 'Inbox', 'gather-grove-booking' );
		if ( $unread > 0 ) {
			$label = sprintf(
				/* translators: %d: unread notification count. */
				__( 'Inbox (%d)', 'gather-grove-booking' ),
				$unread
			);
		}

		$tabs[] = [
			'id'     => 'inbox',
			'label'  => $label,
			'order'  => 2,
			'render' => [ $this, 'render' ],
		];
		return $tabs;
	}

	/**
	 * Panel HTML for the current viewer.
	 */
	public function render(): string {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '';
		}

		$service = new NotificationInboxService();
		$rows    = $service->list_for( $user_id );
		$unread  = $service->unread_count( $user_id );

		$html = '<div class="gg-booking-inbox" data-gg-inbox>';
		$html .= '<div class="gg-booking-inbox__header">';
		$html .= '<h2 class="gg-booking-inbox__heading">' . esc_html__( 'Inbox', 'gather-grove-booking' ) . '</h2>';
		if ( $unread > 0 ) {
			$html .= '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-inbox__read-all" data-gg-notif-read-all>'
				. esc_html__( 'Mark all read', 'gather-grove-booking' )
				. '</button>';
		}
		$html .= '</div>';

		if ( [] === $rows ) {
			$html .= '<p class="gg-booking-inbox__empty">' . esc_html__( 'You’re all caught up.', 'gather-grove-booking' ) . '</p>';
			$html .= '</div>';
			return $html;
		}

		$timezone = DateTimeHelper::get_site_timezone();

		$html .= '<ul class="gg-booking-inbox__list">';
		foreach ( $rows as $row ) {
			$is_unread = null === $row->read_at;
			$url       = (string) ( $row->url ?? '' );

			$html .= '<li class="gg-booking-inbox__item' . ( $is_unread ? ' gg-booking-inbox__item--unread' : '' ) . '" data-gg-notif data-id="' . esc_attr( (string) $row->id ) . '">';

			// THE WHOLE ROW is the link, not just the title text. A notification
			// is one thing to open, and a two-word title inside a full-width row
			// is a target you have to aim at — a studio owner reported simply not
			// being able to click a message, which is what that reads as.
			//
			// Where there is no url the row still becomes a control, because
			// marking something read is worth doing on its own: without it the
			// only per-row verb was Dismiss, i.e. "I have read this" and "destroy
			// this" were the same button.
			if ( '' !== $url ) {
				$html .= '<a class="gg-booking-inbox__main" href="' . esc_url( $url ) . '">';
			} else {
				$html .= '<span class="gg-booking-inbox__main">';
			}

			$html .= '<span class="gg-booking-inbox__title">' . esc_html( (string) $row->title ) . '</span>';

			$body = (string) ( $row->body ?? '' );
			if ( '' !== $body ) {
				$html .= '<span class="gg-booking-inbox__body">' . esc_html( $body ) . '</span>';
			}

			try {
				$when = DateTimeHelper::i18n_format( DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $row->created_at ), $timezone ), 'M j, g:i a' );
				$html .= '<span class="gg-booking-inbox__time">' . esc_html( $when ) . '</span>';
			} catch ( \Throwable $e ) {
				// A malformed timestamp costs the time line, never the row.
				unset( $e );
			}

			$html .= '' !== $url ? '</a>' : '</span>';
			$html .= '<button type="button" class="gg-booking-inbox__dismiss" data-gg-notif-dismiss data-id="' . esc_attr( (string) $row->id ) . '" aria-label="' . esc_attr__( 'Dismiss notification', 'gather-grove-booking' ) . '">&times;</button>';
			$html .= '</li>';
		}
		$html .= '</ul>';
		$html .= '</div>';

		return $html;
	}
}
