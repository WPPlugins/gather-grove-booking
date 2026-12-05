<?php
/**
 * "New enrollment: {name} in {course}" — the studio's heads-up that someone
 * bought (or claimed) a course.
 *
 * Before 1.279.0 nothing told the studio; a $222 sale on chakrabreathing.org
 * would have gone unnoticed until someone opened Booking. Goes to the
 * Notifications → "Admin alert recipients" list (falling back to the From
 * address, then the site admin), one email per address — the same list the
 * class-full and under-enrolled alerts use.
 *
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

final class CourseEnrollmentAlertEmail extends EmailNotification {

	/** The notification type (MessageHandshake / MessageCatalog id). */
	public const TYPE = 'course_enrollment_alert';

	/**
	 * @param string   $recipient    One admin-alert address.
	 * @param string   $buyer_name   Who enrolled.
	 * @param string   $buyer_email  Their email.
	 * @param string[] $courses      Course titles granted.
	 * @param string   $payment_line How it was paid, in words.
	 * @param int      $buyer_user_id WP user id (for the client link), 0 = none.
	 * @param int      $client_package_id The gg_client_packages row (related id).
	 */
	public function __construct(
		private readonly string $recipient,
		private readonly string $buyer_name,
		private readonly string $buyer_email,
		private readonly array $courses,
		private readonly string $payment_line,
		private readonly int $buyer_user_id = 0,
		private readonly int $client_package_id = 0
	) {}

	public function get_recipient(): string {
		return $this->recipient;
	}

	private function who(): string {
		$name = trim( $this->buyer_name );
		return '' !== $name ? $name : $this->buyer_email;
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: 1: student name, 2: course title */
			__( 'New enrollment: %1$s in %2$s', 'gather-grove-booking' ),
			$this->who(),
			CourseWelcomeEmail::what( $this->courses )
		);
	}

	protected function get_content(): string {
		$client_url = $this->buyer_user_id > 0
			? admin_url( 'admin.php?page=gg-booking-clients&view=detail&user_id=' . $this->buyer_user_id )
			: admin_url( 'admin.php?page=gg-booking-clients' );

		return $this->get_template(
			'course-enrollment-alert-email.php',
			array(
				'who'          => $this->who(),
				'buyer_email'  => $this->buyer_email,
				'courses'      => $this->courses,
				'payment_line' => $this->payment_line,
				'client_url'   => $client_url,
			)
		);
	}

	protected function footer_line( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'Sent to the admin alert recipients of %s (Booking → Settings → Notifications).', 'gather-grove-booking' ),
			$studio_name
		);
	}

	protected function get_notification_type(): string {
		return self::TYPE;
	}

	protected function get_related_id(): int {
		return $this->client_package_id;
	}

	protected function get_related_type(): string {
		return 'client_package';
	}
}
