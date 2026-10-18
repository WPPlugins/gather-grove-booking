<?php
/**
 * Notifies the original instructor they are back
 * on a session after a substitute was cleared.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

final class SubstituteClearedEmail extends EmailNotification {

	private string $recipient_email = '';
	private string $instructor_name = '';
	private string $class_name      = '';
	private string $formatted_date  = '';
	private string $location_name   = '';
	private string $attendance_url  = '';

	public function __construct(
		private readonly int $session_id,
		private readonly int $instructor_id
	) {
		$this->load();
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_subject(): string {
		$stored = (string) SettingsManager::get( 'email.templates.substitute_cleared.subject', '' );
		if ( '' !== $stored ) {
			return $this->replace_placeholders( $stored );
		}

		return sprintf(
			/* translators: %s: class name */
			__( 'You\'re back on: %s', 'gather-grove-booking' ),
			$this->class_name
		);
	}

	protected function get_content(): string {
		$studio_name = (string) SettingsManager::get( 'branding.studio_name', 'Studio' );

		$stored_body = (string) SettingsManager::get( 'email.templates.substitute_cleared.body', '' );
		$intro       = '' !== $stored_body ? $this->replace_placeholders( $stored_body ) : '';

		$tokens = [
			'{instructor_name}' => $this->instructor_name,
			'{class_name}'      => $this->class_name,
			'{session_date}'    => $this->formatted_date,
		];
		// Custom Labels (rule 124) so CTA / heading defaults and studio-typed
		// text can say {class_label_singular} etc.
		$tokens += $this->label_tokens();

		return $this->get_template(
			'substitute-cleared.php',
			[
				'instructor_name' => $this->instructor_name,
				'class_name'      => $this->class_name,
				'session_date'    => $this->formatted_date,
				'location_name'   => $this->location_name,
				'attendance_url'  => $this->attendance_url,
				'studio_name'     => $studio_name,
				'intro'           => $intro,
				'heading'         => $this->template_heading_for( 'substitute_cleared', '', $tokens ),
				'extra_info' => $this->template_extra_info_for( 'substitute_cleared', '', $tokens ),
				'cta_label'  => $this->template_cta_label_for( 'substitute_cleared', __( 'View {class_label_singular} Roster', 'gather-grove-booking' ), $tokens ),
				'cta_url'    => $this->template_cta_url_for( 'substitute_cleared', $this->attendance_url ),
				'signoff'         => $this->template_signoff_for( 'substitute_cleared', '', $tokens ),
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
			[ '{instructor_name}', '{class_name}', '{session_date}' ],
			[ $this->instructor_name, $this->class_name, $this->formatted_date ],
			$text
		);
	}

	protected function get_notification_type(): string {
		return 'substitute_cleared';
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
				'SubstituteClearedEmail: session not found.',
				[ 'session_id' => $this->session_id ]
			);
			return;
		}

		$this->class_name      = $session->class_name    ?? '';
		$this->location_name   = $session->location_name ?? '';
		$this->instructor_name = (string) get_the_title( $this->instructor_id );

		$this->recipient_email = (string) get_post_meta(
			$this->instructor_id,
			'gg_instructor_email',
			true
		);

		if ( empty( $this->recipient_email ) ) {
			$user_id = (int) get_post_meta(
				$this->instructor_id,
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
				'SubstituteClearedEmail: no email for original instructor — skipped.',
				[ 'instructor_id' => $this->instructor_id ]
			);
		}
	}
}
