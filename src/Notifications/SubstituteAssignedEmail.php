<?php
/**
 * Notifies a substitute instructor they have been
 * assigned to cover a session.
 *
 * Fired on the gather_grove_substitute_assigned
 * action hook by NotificationService.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\LocationAddress;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class SubstituteAssignedEmail extends EmailNotification {

	private string $recipient_email   = '';
	private string $sub_name          = '';
	private string $original_name     = '';
	private string $class_name        = '';
	private string $formatted_date    = '';
	private string $location_name     = '';
	private string $location_address  = '';
	private int    $sub_instructor_id = 0;
	private int    $original_id       = 0;
	private string $attendance_url    = '';

	public function __construct(
		private readonly int $session_id,
		private readonly int $substitute_instructor_id,
		private readonly int $original_instructor_id
	) {
		$this->sub_instructor_id = $substitute_instructor_id;
		$this->original_id       = $original_instructor_id;
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.substitute_assigned.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		return $this->subject_with_labels(
			sprintf(
				/* translators: %s: class name */
				__( 'You\'re covering {class_label_with_article}: %s', 'gather-grove-booking' ),
				$this->class_name
			),
			$this->label_tokens()
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );

		$stored_body = (string) SettingsManager::get( 'email.templates.substitute_assigned.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = [
			'{instructor_name}'          => $this->sub_name,
			'{class_name}'               => $this->class_name,
			'{session_date}'             => $this->formatted_date,
			'{original_instructor_name}' => $this->original_name,
		];
		// Custom Labels (rule 124) so CTA / heading defaults and studio-typed
		// text can say {class_label_singular} etc.
		$tokens += $this->label_tokens();

		return $this->get_template(
			'substitute-assigned.php',
			[
				'sub_name'         => $this->sub_name,
				'original_name'    => $this->original_name,
				'class_name'       => $this->class_name,
				'session_date'     => $this->formatted_date,
				'location_name'    => $this->location_name,
				'location_address' => $this->location_address,
				'attendance_url'   => $this->attendance_url,
				'studio_name'      => $studio_name,
				'intro'            => $intro,
				'heading'          => $this->template_heading_for( 'substitute_assigned', '', $tokens ),
				'extra_info'       => $this->template_extra_info_for( 'substitute_assigned', '', $tokens ),
				'cta_label'        => $this->template_cta_label_for( 'substitute_assigned', __( 'View {class_label_singular} Roster', 'gather-grove-booking' ), $tokens ),
				'cta_url'          => $this->template_cta_url_for( 'substitute_assigned', $this->attendance_url ),
				'signoff'          => $this->template_signoff_for( 'substitute_assigned', '', $tokens ),
			]
		);
	}

	/**
	 * Replaces {placeholder} tokens in a subject or body template.
	 */
	private function replace_placeholders( string $text ): string {
		// Stored subject/body may use the label tokens the Placeholders hint
		// lists ({class_label_singular} …) — resolve them like the defaults do.
		$text = $this->replace_template_tokens( $text, $this->label_tokens() );
		return str_replace(
			[ '{instructor_name}', '{class_name}', '{session_date}', '{original_instructor_name}' ],
			[ $this->sub_name, $this->class_name, $this->formatted_date, $this->original_name ],
			$text
		);
	}

	protected function get_notification_type(): string {
		return 'substitute_assigned';
	}

	protected function get_related_id(): int {
		return $this->session_id;
	}

	protected function get_related_type(): string {
		return 'session';
	}

	private function load(): void {
		global $wpdb;

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*,
				    p.post_title  AS class_name,
				    lp.post_title AS location_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p  ON s.class_id    = p.ID
				 LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				 WHERE s.id = %d",
				DbTables::sessions(),
				$this->session_id
			)
		);

		if ( ! $session ) {
			Logger::error(
				'SubstituteAssignedEmail: session not found.',
				[ 'session_id' => $this->session_id ]
			);
			return;
		}

		$this->class_name    = $session->class_name    ?? '';
		$this->location_name = $session->location_name ?? '';
		$this->location_address = LocationAddress::single_line( (int) ( $session->location_id ?? 0 ) );

		// Resolve sub instructor email and name.
		$this->sub_name        = (string) get_the_title( $this->sub_instructor_id );
		$this->recipient_email = (string) get_post_meta(
			$this->sub_instructor_id,
			'gg_instructor_email',
			true
		);

		if ( empty( $this->recipient_email ) ) {
			$user_id = (int) get_post_meta(
				$this->sub_instructor_id,
				'gg_instructor_user_id',
				true
			);
			if ( $user_id ) {
				$user = get_user_by( 'id', $user_id );
				if ( $user ) {
					$this->recipient_email = $user->user_email;
				}
			}
		}

		// Resolve original instructor name.
		$this->original_name = (string) get_the_title( $this->original_id );

		// Format session date in location timezone (fallback: site timezone).
		$tz_string = (string) get_post_meta(
			(int) $session->location_id,
			'gg_location_timezone',
			true
		) ?: DateTimeHelper::get_site_timezone();

		try {
			$dt = DateTimeHelper::to_local(
				DateTimeHelper::from_db( $session->start_datetime ),
				$tz_string
			);
			$this->formatted_date = DateTimeHelper::i18n_format( $dt, 'l, F j \a\t g:i A' );
		} catch ( \Throwable ) {
			$this->formatted_date = (string) $session->start_datetime;
		}

		$this->attendance_url = add_query_arg(
			[
				'page'       => 'gg-booking-attendance',
				'session_id' => $this->session_id,
			],
			admin_url( 'admin.php' )
		);

		if ( empty( $this->recipient_email ) ) {
			Logger::info(
				'SubstituteAssignedEmail: no email for sub instructor — skipped.',
				[ 'sub_instructor_id' => $this->sub_instructor_id ]
			);
		}
	}
}
