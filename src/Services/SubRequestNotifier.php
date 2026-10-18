<?php
/**
 * Who hears about a sub request, and where.
 *
 * Three surfaces, deliberately ranked:
 *
 *   1. **The notification bell** — every other instructor gets an inbox row the
 *      moment cover is asked for. This is the surface an instructor already
 *      checks, so it is the one most likely to actually produce a taker.
 *   2. **Email** — the reliable fallback, because a bell only helps someone who
 *      opens the site that day and a class on Tuesday cannot wait for that.
 *      ⚠ 1.143.0 shipped WITHOUT this leg. The first real request on a
 *      production site wrote 36 inbox rows and one room post and nobody was
 *      told — the manager found it days later by opening the bell. Added in
 *      1.152.0; see {@see SubRequestEmail}.
 *   3. **The Facilitators Room** — the scrollable record of what was asked and
 *      by whom (wired separately; it is the archive, not the alarm).
 *
 * The manager is told at BOTH ends — request and claim — because the whole
 * point of the feature is that she stops being the switchboard without also
 * losing visibility. She asked to still be told once a sub is found.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Frontend\AccountSection;
use GatherGrove\Booking\Frontend\SectionPage;
use GatherGrove\Booking\Notifications\InstructorBookingEmail;
use GatherGrove\Booking\Notifications\SubRequestEmail;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class SubRequestNotifier {

	/**
	 * The escalation rung from which the manager is emailed too. Rungs are
	 * {@see SubRequestService::ESCALATION_HOURS} = [120, 72, 24, 4].
	 */
	public const MANAGER_EMAIL_FROM_HOURS = 72;

	/** Element id of the dashboard's "needs a sub" list — the claim links' target. */
	public const BOARD_ANCHOR = 'gg-sub-requests';

	public function register_hooks(): void {
		add_action( 'gather_grove_sub_requested', array( $this, 'on_requested' ), 10, 3 );
		add_action( 'gather_grove_sub_claimed', array( $this, 'on_claimed' ), 10, 4 );
		add_action( 'gather_grove_sub_escalated', array( $this, 'on_escalated' ), 10, 3 );
	}

	/**
	 * Cover has been asked for — tell the whole teaching team.
	 *
	 * @param int $request_id    Sub request row.
	 * @param int $session_id    Session needing cover.
	 * @param int $instructor_id ggrove_instructor post ID of the asker.
	 */
	public function on_requested( int $request_id, int $session_id, int $instructor_id ): void {
		$ctx = $this->context( $session_id );
		if ( null === $ctx ) {
			return;
		}

		$asker = get_the_title( $instructor_id );
		$title = sprintf(
			/* translators: 1: instructor name, 2: class name. */
			__( '%1$s needs a sub for %2$s', 'gather-grove-booking' ),
			$asker,
			$ctx['class']
		);
		$body = sprintf(
			/* translators: 1: date and time, 2: location. */
			__( '%1$s · %2$s — take it from your dashboard.', 'gather-grove-booking' ),
			$ctx['when'],
			$ctx['where']
		);

		$inbox      = new NotificationInboxService();
		$recipients = $this->other_instructor_user_ids( $instructor_id );
		$take_url   = $this->dashboard_url( $ctx['url'] );

		foreach ( $recipients as $user_id ) {
			$inbox->add(
				$user_id,
				'instructor.sub_requested',
				$title,
				array(
					'body'       => $body,
					'url'        => $take_url,
					// One row per person per request, however many times the
					// escalation ladder re-broadcasts.
					'dedupe_key' => 'sub_requested:' . $request_id . ':' . $user_id,
				)
			);
		}

		// The manager is told too, so she can step in if nobody bites — but
		// deliberately NOT asked to solve it. That is the entire point.
		foreach ( $this->manager_user_ids() as $user_id ) {
			$inbox->add(
				$user_id,
				'admin.sub_requested',
				$title,
				array(
					'body'       => $body,
					'url'        => $ctx['url'],
					'dedupe_key' => 'sub_requested_admin:' . $request_id . ':' . $user_id,
				)
			);
		}

		$this->post_to_staff_room( $ctx, $asker );

		$ctx['asker'] = $asker;
		$plan         = self::plan_email( $this->instructor_emails( $instructor_id ), $this->manager_emails() );
		$sent         = $this->send_emails( SubRequestEmail::REQUESTED, SubRequestEmail::TEAM, $plan['team'], $request_id, $ctx )
			+ $this->send_emails( SubRequestEmail::REQUESTED, SubRequestEmail::MANAGER, $plan['managers'], $request_id, $ctx );

		Logger::info(
			'Sub request broadcast',
			array(
				'request_id'           => $request_id,
				'session_id'           => $session_id,
				'instructors_notified' => count( $recipients ),
				'emails_sent'          => $sent,
			)
		);
	}

	/**
	 * Drops a note in the studio's staff room, when one is configured.
	 *
	 * Strictly the archive, never the alarm — a room only helps someone who
	 * goes and looks, which is exactly why the bell and the email carry the
	 * actual notification. This is the scrollable record of what was asked and
	 * by whom.
	 *
	 * Entirely optional and entirely defensive: no Communities, no configured
	 * space, or a repository that has moved, and this quietly does nothing.
	 * A staff room going missing must never stop a sub request going out.
	 *
	 * @param array{class:string,when:string,where:string,url:string} $ctx
	 * @param string                                                  $asker Instructor name.
	 */
	private function post_to_staff_room( array $ctx, string $asker ): void {
		$space_id = (int) SettingsManager::get( 'booking.sub_request_space_id', 0 );
		if ( $space_id <= 0 ) {
			return;
		}

		$repo_class = '\\GatherGrove\\Communities\\Posts\\PostsRepository';
		if ( ! class_exists( $repo_class ) ) {
			return;
		}

		global $wpdb;

		$content = sprintf(
			/* translators: 1: instructor name, 2: class name, 3: date and time, 4: location. */
			__( "🙋 %1\$s needs a sub for **%2\$s** — %3\$s%4\$s.\n\nIf you can cover it, take it from your dashboard or the notification and it becomes yours.", 'gather-grove-booking' ),
			$asker,
			$ctx['class'],
			$ctx['when'],
			'' !== $ctx['where'] ? ' · ' . $ctx['where'] : ''
		);

		try {
			$repo = new $repo_class( $wpdb );
			// Posted as the studio owner rather than the asking instructor —
			// the instructor may not be a member of the staff room, and a post
			// attributed to a non-member reads as broken.
			$author = (int) apply_filters( 'gather_grove/booking/sub_request_room_author', self::studio_author_id() );
			if ( $author <= 0 ) {
				return;
			}
			$repo->create_post( $space_id, $author, $content );
		} catch ( \Throwable $e ) {
			Logger::warning(
				'Sub request staff-room post failed (notification still sent)',
				array(
					'space_id' => $space_id,
					'error'    => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * A user id to attribute the staff-room post to — the first administrator.
	 */
	private static function studio_author_id(): int {
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
				'number' => 1,
			)
		);

		return is_array( $admins ) && ! empty( $admins ) ? (int) $admins[0] : 0;
	}

	/**
	 * Somebody took it — close the loop for the asker and the manager.
	 *
	 * Clients are NOT notified from here: writing the substitute columns
	 * already triggers SubstituteAssignedClientSender, and a second path would
	 * mean two "your teacher changed" emails for one change.
	 *
	 * @param int $request_id  Sub request row.
	 * @param int $session_id  Session now covered.
	 * @param int $claimed_by  ggrove_instructor post ID of the volunteer.
	 * @param int $requested_by ggrove_instructor post ID of the asker.
	 */
	public function on_claimed( int $request_id, int $session_id, int $claimed_by, int $requested_by ): void {
		$ctx = $this->context( $session_id );
		if ( null === $ctx ) {
			return;
		}

		$taker = get_the_title( $claimed_by );
		$title = sprintf(
			/* translators: 1: instructor name, 2: class name. */
			__( '%1$s is covering %2$s', 'gather-grove-booking' ),
			$taker,
			$ctx['class']
		);
		$body = sprintf(
			/* translators: %s: date and time. */
			__( '%s — you are all set, nothing else to do.', 'gather-grove-booking' ),
			$ctx['when']
		);

		$inbox = new NotificationInboxService();

		$asker_user = $this->user_id_for_instructor( $requested_by );
		if ( $asker_user > 0 ) {
			$inbox->add(
				$asker_user,
				'instructor.sub_claimed',
				$title,
				array(
					'body'       => $body,
					'url'        => $ctx['url'],
					'dedupe_key' => 'sub_claimed:' . $request_id,
				)
			);
		}

		foreach ( $this->manager_user_ids() as $user_id ) {
			$inbox->add(
				$user_id,
				'admin.sub_claimed',
				$title,
				array(
					'body'       => sprintf(
						/* translators: 1: date and time, 2: the instructor who asked. */
						__( '%1$s — covering for %2$s.', 'gather-grove-booking' ),
						$ctx['when'],
						get_the_title( $requested_by )
					),
					'url'        => $ctx['url'],
					'dedupe_key' => 'sub_claimed_admin:' . $request_id . ':' . $user_id,
				)
			);
		}

		$ctx['asker'] = (string) get_the_title( $requested_by );
		$ctx['taker'] = $taker;

		$asker_email = InstructorBookingEmail::resolve_recipient_email( $requested_by );
		$plan        = self::plan_email(
			'' !== $asker_email ? array( ( $asker_user > 0 ? $asker_user : 'i' . $requested_by ) => $asker_email ) : array(),
			$this->manager_emails()
		);
		$this->send_emails( SubRequestEmail::CLAIMED, SubRequestEmail::TEAM, $plan['team'], $request_id, $ctx );
		$this->send_emails( SubRequestEmail::CLAIMED, SubRequestEmail::MANAGER, $plan['managers'], $request_id, $ctx );
	}

	/**
	 * A rung of the escalation ladder fired and the class is still uncovered.
	 *
	 * @param int $request_id    Sub request row.
	 * @param int $session_id    Session still needing cover.
	 * @param int $hours_out     Which rung fired.
	 */
	public function on_escalated( int $request_id, int $session_id, int $hours_out ): void {
		$ctx = $this->context( $session_id );
		if ( null === $ctx ) {
			return;
		}

		$title = sprintf(
			/* translators: 1: class name, 2: hours until it starts. */
			__( 'Still no sub for %1$s — %2$dh away', 'gather-grove-booking' ),
			$ctx['class'],
			$hours_out
		);

		$inbox    = new NotificationInboxService();
		$take_url = $this->dashboard_url( $ctx['url'] );

		// Re-shout to the team; a fresh dedupe key per rung so the later,
		// louder rungs are not swallowed as duplicates of the first.
		foreach ( $this->other_instructor_user_ids( 0 ) as $user_id ) {
			$inbox->add(
				$user_id,
				'instructor.sub_escalated',
				$title,
				array(
					'body'       => sprintf( '%s · %s', $ctx['when'], $ctx['where'] ),
					'url'        => $take_url,
					'dedupe_key' => 'sub_escalated:' . $request_id . ':' . $hours_out . ':' . $user_id,
				)
			);
		}

		// The manager's copy is the one that matters at the sharp end — the
		// last rung is her cue to decide, since nothing here cancels anything.
		foreach ( $this->manager_user_ids() as $user_id ) {
			$inbox->add(
				$user_id,
				'admin.sub_escalated',
				$title,
				array(
					'body'       => sprintf(
						/* translators: %s: date, time and location. */
						__( '%s — nobody has picked this up yet.', 'gather-grove-booking' ),
						$ctx['when'] . ' · ' . $ctx['where']
					),
					'url'        => $ctx['url'],
					'dedupe_key' => 'sub_escalated_admin:' . $request_id . ':' . $hours_out . ':' . $user_id,
				)
			);
		}

		// Email: the team on every rung (each rung is a fresh, louder ask);
		// the manager from 72h in — the 120h rung is the team's problem still,
		// and copying her on it would train her to skim the ones that matter.
		$ctx['asker']     = $this->asker_name( $request_id );
		$ctx['hours_out'] = $hours_out;
		$plan             = self::plan_email(
			$this->instructor_emails( 0 ),
			$hours_out <= self::MANAGER_EMAIL_FROM_HOURS ? $this->manager_emails() : array()
		);
		$this->send_emails( SubRequestEmail::ESCALATED, SubRequestEmail::TEAM, $plan['team'], $request_id, $ctx );
		$this->send_emails( SubRequestEmail::ESCALATED, SubRequestEmail::MANAGER, $plan['managers'], $request_id, $ctx );
	}

	// -----------------------------------------------------------------------
	// Internals
	// -----------------------------------------------------------------------

	/**
	 * Class name, local date/time, location and link for a session.
	 *
	 * @return array{class:string,when:string,where:string,url:string}|null
	 */
	private function context( int $session_id ): ?array {
		global $wpdb;

		$s = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT class_id, location_id, start_datetime FROM %i WHERE id = %d',
				DbTables::sessions(),
				$session_id
			)
		);

		if ( null === $s ) {
			return null;
		}

		$class_id = (int) $s->class_id;

		return array(
			'class' => $class_id > 0 ? (string) get_the_title( $class_id ) : __( 'a class', 'gather-grove-booking' ),
			'when'  => DateTimeHelper::i18n_format( DateTimeHelper::to_local(
				DateTimeHelper::from_db( (string) $s->start_datetime ),
				DateTimeHelper::get_site_timezone()
			), 'D M j, g:ia' ),
			'where' => (int) $s->location_id > 0 ? (string) get_the_title( (int) $s->location_id ) : '',
			'url'   => $class_id > 0 ? (string) get_permalink( $class_id ) : home_url( '/instructor/' ),
		);
	}

	/**
	 * WP user ids for every published instructor except the excluded one.
	 *
	 * Instructors without a linked account are silently absent — they have no
	 * inbox to write to. That gap is real and worth watching: on this studio
	 * five instructors currently have no account at all.
	 *
	 * @return int[]
	 */
	private function other_instructor_user_ids( int $exclude_instructor_id ): array {
		$ids = array();

		$posts = get_posts(
			array(
				'post_type'   => 'ggrove_instructor',
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		foreach ( $posts as $post_id ) {
			if ( (int) $post_id === $exclude_instructor_id ) {
				continue;
			}
			$user_id = (int) get_post_meta( (int) $post_id, 'gg_instructor_user_id', true );
			if ( $user_id > 0 ) {
				$ids[ $user_id ] = $user_id;
			}
		}

		return array_values( $ids );
	}

	private function user_id_for_instructor( int $instructor_id ): int {
		return $instructor_id > 0
			? (int) get_post_meta( $instructor_id, 'gg_instructor_user_id', true )
			: 0;
	}

	/**
	 * Managers and admins who should keep visibility.
	 *
	 * @return int[]
	 */
	private function manager_user_ids(): array {
		return array_map( 'intval', array_keys( $this->manager_emails() ) );
	}

	/**
	 * Managers and admins with somewhere to send mail — minus the host's
	 * own system accounts. Delegates to {@see StaffRecipients::manager_emails()},
	 * which (since 1.189.0) includes `gg_admin` — this inline query used to
	 * ask for `administrator` + `gg_manager` only, so a studio owner holding
	 * Booking's own admin role never heard about a sub request.
	 *
	 * @return array<int, string> user ID → email.
	 */
	private function manager_emails(): array {
		return StaffRecipients::manager_emails();
	}

	/**
	 * Every published instructor who can be emailed, except one.
	 *
	 * Resolves through {@see InstructorBookingEmail::resolve_recipient_email()}
	 * — the one resolver that decides whether an instructor is reachable —
	 * so an instructor with `gg_instructor_email` but NO linked account
	 * (five of them on the first production site) gets the email even though
	 * they can never get the bell. Keyed by user ID where there is one, else
	 * `i{instructor_id}`, so {@see self::plan_email()} can dedupe against the
	 * manager list by user.
	 *
	 * @return array<int|string, string>
	 */
	private function instructor_emails( int $exclude_instructor_id ): array {
		$out   = array();
		$posts = get_posts(
			array(
				'post_type'   => 'ggrove_instructor',
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		foreach ( $posts as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id === $exclude_instructor_id ) {
				continue;
			}
			$email = InstructorBookingEmail::resolve_recipient_email( $post_id );
			if ( '' === $email ) {
				continue;
			}
			$user_id     = (int) get_post_meta( $post_id, 'gg_instructor_user_id', true );
			$key         = $user_id > 0 ? $user_id : 'i' . $post_id;
			$out[ $key ] = $email;
		}

		return $out;
	}

	/**
	 * Who gets which email — one message per person, the team's version first.
	 *
	 * Pure so it can be pinned: a manager who also teaches (the studio owner
	 * usually does) appears in BOTH lists and must not get two emails for one
	 * request. The team version wins because it carries the ask; the
	 * manager version only carries the FYI. Dedupe is by address, lower-cased,
	 * because the same person can be two users.
	 *
	 * @param array<int|string, string> $team     key → email.
	 * @param array<int, string>        $managers user ID → email.
	 * @return array{team: array<int|string, string>, managers: array<int, string>}
	 */
	public static function plan_email( array $team, array $managers ): array {
		$seen     = array();
		$team_out = array();
		$mgr_out  = array();

		foreach ( $team as $key => $email ) {
			$norm = strtolower( trim( (string) $email ) );
			if ( '' === $norm || isset( $seen[ $norm ] ) ) {
				continue;
			}
			$seen[ $norm ]    = true;
			$team_out[ $key ] = (string) $email;
		}

		foreach ( $managers as $uid => $email ) {
			$norm = strtolower( trim( (string) $email ) );
			if ( '' === $norm || isset( $seen[ $norm ] ) ) {
				continue;
			}
			$seen[ $norm ]   = true;
			$mgr_out[ $uid ] = (string) $email;
		}

		return array(
			'team'     => $team_out,
			'managers' => $mgr_out,
		);
	}

	/**
	 * A hosting platform's own administrator account — never a person to notify.
	 * Kept as a stable entry point; the rule lives in StaffRecipients.
	 */
	public static function is_system_account( string $login, string $email ): bool {
		return StaffRecipients::is_system_account( $login, $email );
	}

	/**
	 * Sends one email per recipient; returns how many were handed to the mailer.
	 *
	 * A send that throws is logged and skipped — one bad address must never
	 * stop the other twenty-seven from going out.
	 *
	 * @param array<int|string, string> $recipients key → email.
	 * @param array<string, mixed>      $ctx        Words for the template.
	 */
	private function send_emails( string $moment, string $audience, array $recipients, int $request_id, array $ctx ): int {
		$cta  = SubRequestEmail::MANAGER === $audience
			? admin_url( 'admin.php?page=gg-booking-sessions' )
			: $this->dashboard_url( (string) ( $ctx['url'] ?? '' ) );
		$sent = 0;

		foreach ( $recipients as $key => $email ) {
			try {
				$ok = ( new SubRequestEmail(
					$moment,
					$audience,
					$email,
					is_int( $key ) && $key > 0 ? $key : null,
					$request_id,
					$ctx,
					$cta
				) )->send();
				if ( $ok ) {
					++$sent;
				}
			} catch ( \Throwable $e ) {
				Logger::warning(
					'Sub request email failed',
					array(
						'moment' => $moment,
						'to'     => $email,
						'error'  => $e->getMessage(),
					)
				);
			}
		}

		return $sent;
	}

	/**
	 * Where the Take it button lives — the instructor dashboard when the
	 * studio has set one, otherwise wherever the bell row already pointed.
	 */
	private function dashboard_url( string $fallback ): string {
		return self::claim_url( SectionPage::url( AccountSection::KEY_INSTRUCTOR_URL ), $fallback );
	}

	/**
	 * The link an instructor follows to take a class: the dashboard's
	 * "needs a sub" list, anchored so a phone lands on the button.
	 *
	 * ⚠ Never the class page. That is the PUBLIC sign-up page — it has no way
	 * to claim anything, and an instructor sent there reads "Take this class"
	 * as "enrol in it" (Anthony, 2026-10-12). Only with no dashboard configured
	 * at all does this fall back, because some link beats a dead button.
	 */
	public static function claim_url( string $dashboard, string $fallback ): string {
		return '' !== $dashboard ? $dashboard . '#' . self::BOARD_ANCHOR : $fallback;
	}

	/**
	 * The name of whoever raised a request, from its row.
	 */
	private function asker_name( int $request_id ): string {
		global $wpdb;

		$instructor_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT requested_by FROM %i WHERE id = %d',
				DbTables::sub_requests(),
				$request_id
			)
		);

		return $instructor_id > 0 ? (string) get_the_title( $instructor_id ) : '';
	}
}
