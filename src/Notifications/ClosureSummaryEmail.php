<?php
/**
 * The staff summary of a studio closure run (1.202.0, rule 173) — to every
 * manager and admin (StaffRecipients), each time a run finishes (a retry
 * sends a fresh one). Counts, money by where it went, and every session that
 * failed to cancel, with a link to the closure's Retry screen.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\ClosureWindow;
use GatherGrove\Booking\Utilities\CurrencyHelper;

final class ClosureSummaryEmail extends EmailNotification {

	public const KEY = 'closure_summary';

	/**
	 * @param array<string, mixed>                                    $counts   ClosureService::tally() + notified.
	 * @param list<array{session_id:int, label:string, error:string}> $failures
	 * @param list<array{booking_id:int, label:string, error:string}> $manual   Payments to refund by hand.
	 */
	public function __construct(
		private readonly string $email,
		private readonly int $user_id,
		private readonly object $closure,
		private readonly array $counts,
		private readonly array $failures,
		private readonly array $manual = []
	) {}

	/** Staff are not "receiving this because they have a booking". */
	protected function footer_line( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this because you manage bookings for %s.', 'gather-grove-booking' ),
			$studio_name
		);
	}

	public function get_recipient(): string {
		return $this->email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id > 0 ? $this->user_id : null;
	}

	/** @return array<string, string> */
	private function tokens(): array {
		return [
			'{closure_title}' => (string) $this->closure->title,
			'{closure_dates}' => ClosureWindow::label( (string) $this->closure->start_local, (string) $this->closure->end_local, (bool) $this->closure->all_day ),
			'{reason}'        => (string) $this->closure->reason,
			'{session_count}' => (string) (int) ( $this->counts['sessions'] ?? 0 ),
		] + $this->label_tokens();
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.' . self::KEY . '.subject', '' );
		$tokens = $this->tokens();
		if ( '' !== $stored ) {
			return $this->replace_template_tokens( $stored, $tokens );
		}

		$default = ( [] !== $this->failures || [] !== $this->manual )
			? __( 'Closure needs attention: {closure_title} ({closure_dates})', 'gather-grove-booking' )
			: __( 'Closure done: {closure_title} ({closure_dates})', 'gather-grove-booking' );

		return $this->replace_template_tokens( $default, $tokens );
	}

	protected function get_content(): string {
		$tokens      = $this->tokens();
		$stored_body = (string) SettingsManager::get( 'email.templates.' . self::KEY . '.body', '' );
		$intro       = $this->replace_template_tokens(
			'' !== $stored_body ? $stored_body : __( 'The studio closure has finished running. Everyone affected has been emailed once, and the money below has been returned.', 'gather-grove-booking' ),
			$tokens
		);

		return $this->get_template(
			'closure-summary.php',
			[
				'stats'               => self::stats( $this->counts ),
				'failures'            => $this->failures,
				'manual_refunds'      => $this->manual,
				'cancellation_reason' => (string) $this->closure->reason,
				'intro'               => $intro,
				'heading'             => $this->template_heading_for( self::KEY, '{closure_title}', $tokens ),
				'extra_info'          => $this->template_extra_info_for( self::KEY, '', $tokens ),
				'cta_label'           => $this->template_cta_label_for( self::KEY, [] !== $this->failures ? __( 'Retry the failed sessions', 'gather-grove-booking' ) : __( 'View the closure', 'gather-grove-booking' ), $tokens ),
				'cta_url'             => $this->template_cta_url_for(
					self::KEY,
					add_query_arg( [ 'page' => 'gg-booking-closures', 'view' => 'closure', 'id' => (int) $this->closure->id ], admin_url( 'admin.php' ) )
				),
				'signoff'             => $this->template_signoff_for( self::KEY, '', $tokens ),
			]
		);
	}

	/**
	 * The summary's label/value rows — shared with the admin result screen.
	 *
	 * @param array<string, mixed> $counts
	 *
	 * @return list<array{label:string, value:string}>
	 */
	public static function stats( array $counts ): array {
		$money    = (array) ( $counts['money'] ?? [] );
		$notified = (array) ( $counts['notified'] ?? [] );

		$rows = [
			[ 'label' => __( 'Sessions cancelled', 'gather-grove-booking' ), 'value' => (string) (int) ( $counts['sessions'] ?? 0 ) ],
			[ 'label' => __( 'Bookings cancelled', 'gather-grove-booking' ), 'value' => (string) (int) ( $counts['bookings'] ?? 0 ) ],
			[ 'label' => __( 'People affected', 'gather-grove-booking' ), 'value' => (string) (int) ( $counts['people'] ?? 0 ) ],
			[ 'label' => __( 'Refunded to cards', 'gather-grove-booking' ), 'value' => CurrencyHelper::format( (float) ( $money['card'] ?? 0 ) ) ],
			[ 'label' => __( 'Card payments turned into studio credit', 'gather-grove-booking' ), 'value' => CurrencyHelper::format( (float) ( $money['card_to_credit'] ?? 0 ) ) ],
			[ 'label' => __( 'Studio credit returned', 'gather-grove-booking' ), 'value' => CurrencyHelper::format( (float) ( $money['credit'] ?? 0 ) ) ],
			[ 'label' => __( 'Class-pack sessions returned', 'gather-grove-booking' ), 'value' => (string) (int) ( $money['pack_sessions'] ?? 0 ) ],
			[ 'label' => __( 'Session credits returned', 'gather-grove-booking' ), 'value' => (string) (int) ( $money['session_credits'] ?? 0 ) ],
			[ 'label' => __( 'Invoices cancelled', 'gather-grove-booking' ), 'value' => (string) (int) ( $money['invoices_voided'] ?? 0 ) ],
			[ 'label' => __( 'Course dates dropped', 'gather-grove-booking' ), 'value' => (string) (int) ( $counts['course_dates'] ?? 0 ) ],
			[ 'label' => __( 'Waitlist places closed', 'gather-grove-booking' ), 'value' => (string) (int) ( $counts['waitlist_closed'] ?? 0 ) ],
			[ 'label' => __( 'Find-a-sub requests withdrawn', 'gather-grove-booking' ), 'value' => (string) (int) ( $counts['sub_requests'] ?? 0 ) ],
			[
				'label' => __( 'Emails sent', 'gather-grove-booking' ),
				'value' => (string) ( (int) ( $notified['clients'] ?? 0 ) + (int) ( $notified['waitlist'] ?? 0 ) + (int) ( $notified['instructors'] ?? 0 ) ),
			],
		];

		if ( (int) ( $counts['already_cancelled'] ?? 0 ) > 0 ) {
			$rows[] = [ 'label' => __( 'Already cancelled (skipped)', 'gather-grove-booking' ), 'value' => (string) (int) $counts['already_cancelled'] ];
		}
		if ( (int) ( $counts['already_started'] ?? 0 ) > 0 ) {
			$rows[] = [ 'label' => __( 'Already started by the time it ran (left alone)', 'gather-grove-booking' ), 'value' => (string) (int) $counts['already_started'] ];
		}
		if ( (int) ( $counts['refund_failed'] ?? 0 ) > 0 ) {
			$rows[] = [ 'label' => __( 'Payments to refund by hand', 'gather-grove-booking' ), 'value' => (string) (int) $counts['refund_failed'] ];
		}
		if ( (int) ( $counts['failed'] ?? 0 ) > 0 ) {
			$rows[] = [ 'label' => __( 'Sessions that failed to cancel', 'gather-grove-booking' ), 'value' => (string) (int) $counts['failed'] ];
		}

		return $rows;
	}

	protected function get_notification_type(): string {
		return self::KEY;
	}

	protected function get_related_id(): int {
		return (int) $this->closure->id;
	}

	protected function get_related_type(): string {
		return 'closure';
	}
}
