<?php
/**
 * Sender for pre_class_roster automations.
 *
 * Audience: one instructor teaching the session. AutomationDailySweepJob
 * queues a row per member of the teaching team — the active instructor (sub
 * if is_substitute=1, else the class instructor) plus every co-instructor —
 * and names the target in the payload as `instructor_id`. A row without that
 * payload key predates Team Teaching fan-out and addresses the active
 * instructor, as before.
 *
 * Scheduled by AutomationDailySweepJob for upcoming sessions in the next
 * 26 hours that don't already have a pending roster row. Schedule time:
 * session.start_datetime - delay_minutes (default 60).
 *
 * Skipped at dispatch when:
 *   - the session has been deleted or moved out of 'scheduled' status
 *   - the payload's instructor is no longer teaching it (subbed out, or
 *     dropped from the team after the row was queued)
 *   - no instructor can be resolved (no email on file, no linked WP user)
 *
 * The roster itself is queried at dispatch time (not at schedule time),
 * so late bookings or last-minute cancellations are reflected.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\SessionInstructors;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class PreClassRosterSender extends AutomationSender {

	private string $recipient_email = '';
	private ?int   $user_id         = null;
	private string $instructor_name = '';
	private string $studio_name     = '';
	private string $class_name      = '';
	private string $session_when    = '';
	private string $location_name   = '';
	private int    $session_id      = 0;
	private int    $capacity        = 0;

	/**
	 * @var array<int, array{label:string, value:string}>
	 */
	private array $details = [];

	/**
	 * @var array<int, array{name:string, is_first_time:bool, notes:string, owes_waiver:bool, permissions:list<string>}>
	 */
	private array $attendees = [];

	protected function load_context(): bool {
		global $wpdb;

		$session_id = (int) ( $this->row->related_id ?? 0 );
		if ( $session_id <= 0 ) {
			return false;
		}
		$this->session_id = $session_id;

		$session = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, class_id, location_id, instructor_id, sub_instructor_id,
				        is_substitute, start_datetime, status, capacity
				 FROM %i
				 WHERE id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		if ( ! $session || 'scheduled' !== ( $session->status ?? '' ) ) {
			return false;
		}

		// Team Teaching: the sweep queues one row per teaching instructor and
		// names the target in the payload. Older rows (queued before that, or
		// for a session with no resolvable team) carry no payload and fall
		// back to the active instructor of record.
		$target_instructor_id = (int) ( $this->payload['instructor_id'] ?? 0 );

		if ( $target_instructor_id > 0 ) {
			// for_session() is the actively-teaching set, so a lead who has
			// since been subbed out — or a co who has been removed from the
			// team — no longer matches and the row skips rather than sending
			// someone the roster for a class they are not teaching.
			$team = SessionInstructors::for_session( $session_id );
			if ( ! in_array( $target_instructor_id, $team, true ) ) {
				return false;
			}

			$active_instructor_id = $target_instructor_id;
		} else {
			$active_instructor_id = (int) $session->is_substitute === 1 && ! empty( $session->sub_instructor_id )
				? (int) $session->sub_instructor_id
				: (int) $session->instructor_id;
		}

		$instructor = $this->resolve_instructor( $active_instructor_id );
		if ( null === $instructor ) {
			return false;
		}

		$this->recipient_email = $instructor['email'];
		$this->user_id         = $instructor['user_id'];
		$this->instructor_name = $instructor['name'];
		$this->capacity        = (int) ( $session->capacity ?? 0 );

		$class_post          = $session->class_id    ? get_post( (int) $session->class_id )    : null;
		$location_post       = $session->location_id ? get_post( (int) $session->location_id ) : null;
		$this->class_name    = $class_post    ? (string) $class_post->post_title    : '';
		$this->label_class_id = (int) ( $session->class_id ?? 0 );
		$this->location_name = $location_post ? (string) $location_post->post_title : '';

		// Format session date/time.
		try {
			$tz = DateTimeHelper::get_site_timezone();
			if ( $location_post ) {
				$loc_tz = (string) get_post_meta( (int) $session->location_id, 'gg_location_timezone', true );
				if ( '' !== $loc_tz ) {
					$tz = $loc_tz;
				}
			}
			$dt = DateTimeHelper::to_local( DateTimeHelper::from_db( (string) $session->start_datetime ), $tz );
			$this->session_when = DateTimeHelper::wp_format( $dt, (string) SettingsManager::get( 'general.date_format', 'F j, Y' )
				. ' · '
				. (string) SettingsManager::get( 'general.time_format', 'g:i a' ) );
		} catch ( \Throwable ) {
			$this->session_when = '';
		}

		// Build attendee list — confirmed bookings only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The name comes from the query, not resolve_client(): that is a
				// RECIPIENT resolver and returns null for a client with no email,
				// which is every child in a family account (Inspire Roots,
				// 2026-09-01). Name and address are independent facts; the
				// instructor dashboard resolves them the same way.
				"SELECT b.id, b.client_id, b.guest_name, b.notes,
					COALESCE( NULLIF( u.display_name, '' ), NULLIF( c.name, '' ), NULLIF( b.guest_name, '' ), '' ) AS display_name,
					( SELECT COUNT(*) FROM %i b2 WHERE b2.client_id = b.client_id AND b2.status = 'confirmed' ) AS confirmed_count
				 FROM %i b
				 LEFT JOIN %i c ON c.id = b.client_id
				 LEFT JOIN {$wpdb->users} u ON u.ID = c.user_id
				 WHERE b.session_id = %d
				   AND b.status = 'confirmed'
				 ORDER BY b.created_at ASC",
				DbTables::bookings(),
				DbTables::bookings(),
				DbTables::clients(),
				$session_id
			)
		);

		// Who still owes a signature — the shared live verdict the admin and
		// instructor rosters use (1.188.0), read at dispatch time like the
		// roster itself so a signature collected overnight is not reported.
		$owing_waiver = \GatherGrove\Booking\Services\WaiverComplianceService::owing_client_ids(
			array_map( static fn( object $r ): int => (int) ( $r->client_id ?? 0 ), (array) $rows )
		);

		// Optional permissions that are not a yes (rule 247), same one query
		// the other rosters use: the instructor is the one with the camera.
		$opt_permissions = \GatherGrove\Booking\Services\OptionalConsents::statuses_for_clients(
			array_map( static fn( object $r ): int => (int) ( $r->client_id ?? 0 ), (array) $rows )
		);

		foreach ( (array) $rows as $row ) {
			$client_id = (int) ( $row->client_id ?? 0 );
			$name      = (string) ( $row->display_name ?? '' );

			// First-time flag: this is the client's first ever booking at
			// this studio (not just first attended). Useful for instructors
			// to say hello.
			$is_first = $client_id > 0 && 1 === (int) ( $row->confirmed_count ?? 0 );

			if ( '' === $name ) {
				$name = __( '(name not provided)', 'gather-grove-booking' );
			}

			// The booking-time "⚠ Waiver pending" line is dropped from the
			// notes shown here: it was true when the booking was made and may
			// not be now. The live flag below replaces it.
			$notes = \GatherGrove\Booking\Services\WaiverPendingNotes::strip( (string) ( $row->notes ?? '' ) );

			$this->attendees[] = [
				'name'          => $name,
				'is_first_time' => $is_first,
				'notes'         => (string) $notes,
				'owes_waiver'   => $client_id > 0 && isset( $owing_waiver[ $client_id ] ),
				'permissions'   => array_column(
					\GatherGrove\Booking\Services\OptionalConsents::not_yes_lines( $opt_permissions[ $client_id ] ?? [] ),
					'label'
				),
			];
		}

		$this->studio_name = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return true;
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id;
	}

	protected function get_related_id(): int {
		return $this->session_id;
	}

	protected function get_related_type(): string {
		return 'session';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'pre_class_roster',
			sprintf(
				/* translators: 1: class name 2: session when */
				__( 'Roster for %1$s on %2$s', 'gather-grove-booking' ),
				$this->class_name,
				$this->session_when
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'pre_class_roster', $tokens );
		$count    = count( $this->attendees );
		$fallback = sprintf(
			/* translators: 1: instructor name 2: count 3: class name */
			_n(
				'Hi %1$s — %2$d person is signed up for %3$s. Here is the roster.',
				'Hi %1$s — %2$d people are signed up for %3$s. Here is the roster.',
				$count,
				'gather-grove-booking'
			),
			$this->instructor_name,
			$count,
			$this->class_name
		);

		$details = [
			[ 'label' => LabelHelper::class_singular_for( $this->label_class_id ), 'value' => $this->class_name ],
			[ 'label' => __( 'When', 'gather-grove-booking' ),     'value' => $this->session_when ],
			[ 'label' => __( 'Location', 'gather-grove-booking' ), 'value' => $this->location_name ],
			[ 'label' => __( 'Booked', 'gather-grove-booking' ),   'value' => sprintf( '%d / %d', $count, $this->capacity ) ],
		];

		// Roster lines — added as additional details rows. Keeps the email
		// flat and readable in every client. First-timers prefixed with an
		// asterisk.
		if ( $count > 0 ) {
			$details[] = [ 'label' => '', 'value' => str_repeat( '─', 18 ) ];
			$anyone_owes = false;
			foreach ( $this->attendees as $a ) {
				$prefix = $a['is_first_time'] ? '★ ' : '';
				$value  = $prefix . $a['name'];
				if ( $a['owes_waiver'] ) {
					$value      .= ' — ' . __( '⚠ owes a waiver', 'gather-grove-booking' );
					$anyone_owes = true;
				}
				foreach ( $a['permissions'] ?? [] as $perm_label ) {
					$value .= ' — ' . $perm_label;
				}
				if ( '' !== $a['notes'] ) {
					$value .= ' — ' . $a['notes'];
				}
				$details[] = [ 'label' => __( 'Attendee', 'gather-grove-booking' ), 'value' => $value ];
			}

			// A details row rather than the sign-off, so a studio's custom
			// sign-off text cannot hide it.
			if ( $anyone_owes ) {
				$details[] = [
					'label' => '',
					'value' => __( '⚠ Owes a waiver: they have not signed yet — please collect a signature at the door before class.', 'gather-grove-booking' ),
				];
			}
		}

		$default_signoff = $count > 0
			? __( '★ marks first-time attendees — say hi.', 'gather-grove-booking' )
			: __( 'No one is signed up yet.', 'gather-grove-booking' );

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'pre_class_roster', __( 'Your roster for today', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $fallback,
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'pre_class_roster', '', $tokens ),
			'cta_url'   => $this->template_cta_url( 'pre_class_roster', '' ),
			'extra_info' => $this->template_extra_info( 'pre_class_roster', '', $tokens ),
			'signoff'   => $this->template_signoff( 'pre_class_roster', $default_signoff, $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{instructor_name}' => $this->instructor_name,
			'{class_name}'      => $this->class_name,
			'{session_when}'    => $this->session_when,
			'{location_name}'   => $this->location_name,
			'{count}'           => (string) count( $this->attendees ),
			'{capacity}'        => (string) $this->capacity,
			'{studio_name}'     => $this->studio_name,
		];
	}
}
