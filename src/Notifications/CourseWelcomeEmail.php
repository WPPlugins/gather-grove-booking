<?php
/**
 * "You're in: {course}" — the buyer's email after a course purchase.
 *
 * Before 1.279.0 a course bought on the course checkout sent the buyer
 * nothing (a free claim got only its confirm link; a card buyer at most the
 * generic "Purchase confirmed" receipt, and a payment plan or studio credit
 * not even that). Found in chakrabreathing.org's Awaken Your Magick go-live
 * test, 2026-11-14. This is the welcome AND the receipt: for a course
 * package NotificationService sends it instead of PurchaseReceiptEmail, so
 * nobody gets two.
 *
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

final class CourseWelcomeEmail extends EmailNotification {

	/** The notification type (MessageHandshake / MessageCatalog id). */
	public const TYPE = 'course_welcome';

	/**
	 * @param string   $email        Buyer's email (the TO address).
	 * @param string   $name         Buyer's display name ('' = nameless greeting).
	 * @param string[] $courses      Course titles the package grants (at least one).
	 * @param string   $course_url   Where "Go to your course" leads.
	 * @param string   $payment_line How it was paid, in words ('' = say nothing).
	 * @param int      $user_id      Buyer's WP user id (audit log / inbox), 0 = none.
	 * @param int      $client_package_id The gg_client_packages row (related id).
	 */
	public function __construct(
		private readonly string $email,
		private readonly string $name,
		private readonly array $courses,
		private readonly string $course_url,
		private readonly string $payment_line,
		private readonly int $user_id = 0,
		private readonly int $client_package_id = 0
	) {}

	public function get_recipient(): string {
		return $this->email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id > 0 ? $this->user_id : null;
	}

	/** "Awaken Your Magick", or "Awaken Your Magick and 2 more". */
	public static function what( array $courses ): string {
		$courses = array_values( array_filter( array_map( 'strval', $courses ) ) );
		if ( array() === $courses ) {
			return __( 'your course', 'gather-grove-booking' );
		}
		$more = count( $courses ) - 1;
		if ( $more <= 0 ) {
			return $courses[0];
		}
		return sprintf(
			/* translators: 1: first course title, 2: how many more courses */
			_n( '%1$s and %2$d more', '%1$s and %2$d more', $more, 'gather-grove-booking' ),
			$courses[0],
			$more
		);
	}

	protected function get_subject(): string {
		return sprintf(
			/* translators: %s: course title */
			__( 'You\'re in: %s', 'gather-grove-booking' ),
			self::what( $this->courses )
		);
	}

	protected function get_content(): string {
		$what   = self::what( $this->courses );
		$tokens = array(
			'{client_name}' => $this->name,
			'{course_name}' => $what,
		);

		return $this->get_template(
			'course-welcome-email.php',
			array(
				'client_name'  => $this->name,
				'courses'      => $this->courses,
				'what'         => $what,
				'course_url'   => $this->course_url,
				'payment_line' => $this->payment_line,
				'login_url'    => wp_login_url( $this->course_url ),
				'heading'      => $this->template_heading_for( self::TYPE, __( 'Welcome — your course is ready', 'gather-grove-booking' ), $tokens ),
				'signoff'      => $this->template_signoff_for( self::TYPE, '', $tokens ),
			)
		);
	}

	protected function footer_line( string $studio_name ): string {
		return sprintf(
			/* translators: %s: studio name */
			__( 'You are receiving this email because you enrolled in a course at %s.', 'gather-grove-booking' ),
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
