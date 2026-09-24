<?php
/**
 * The email leg of a sub request — the one that reaches people who are not
 * looking at the site.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

/**
 * One class, three moments, two audiences.
 *
 * ## Why this exists
 *
 * Find a Sub shipped in 1.143.0 with a bell and a staff-room post — and no
 * email. The first real request on a production site (an instructor asking
 * for cover three weeks out, at 10:45pm) wrote 36 inbox rows and one room
 * post, and **nobody found out**: the manager learned of it by opening the
 * site's bell days later. A notification that only lives on the site is a
 * notification for people already on the site. The bell stays the fast
 * surface; this is the reliable one.
 *
 * ## Shape
 *
 * `$moment` is one of {@see self::REQUESTED}, {@see self::CLAIMED},
 * {@see self::ESCALATED}; `$audience` is {@see self::TEAM} (an instructor
 * who could cover it, or the asker on claim) or {@see self::MANAGER}. The
 * pairing decides subject, wording and where the button goes: the team is
 * sent to the instructor dashboard, where the Take it button lives; the
 * manager to the admin Sessions page.
 *
 * All context arrives as plain values — no DB reads in here — so the words
 * can be unit-tested and the notifier stays the only thing that knows where
 * a session's facts come from.
 *
 * @since 1.152.0
 */
final class SubRequestEmail extends EmailNotification {

	public const REQUESTED = 'requested';
	public const CLAIMED   = 'claimed';
	public const ESCALATED = 'escalated';

	public const TEAM    = 'team';
	public const MANAGER = 'manager';

	/**
	 * @param string   $moment        One of the moment constants.
	 * @param string   $audience      One of the audience constants.
	 * @param string   $recipient     Email address.
	 * @param int|null $recipient_uid WP user ID when known, for the audit row.
	 * @param int      $request_id    Sub request row — the audit row's related_id.
	 * @param array{
	 *   class:string, when:string, where:string,
	 *   asker:string, taker?:string, hours_out?:int
	 * } $ctx Words for the template.
	 * @param string   $cta_url       Where the button goes.
	 */
	public function __construct(
		private readonly string $moment,
		private readonly string $audience,
		private readonly string $recipient,
		private readonly ?int $recipient_uid,
		private readonly int $request_id,
		private readonly array $ctx,
		private readonly string $cta_url
	) {}

	public function get_recipient(): string {
		return $this->recipient;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->recipient_uid;
	}

	protected function get_notification_type(): string {
		return 'sub_' . $this->moment;
	}

	protected function get_related_id(): int {
		return $this->request_id;
	}

	protected function get_related_type(): string {
		return 'sub_request';
	}

	protected function get_subject(): string {
		$class = (string) ( $this->ctx['class'] ?? '' );
		$when  = (string) ( $this->ctx['when'] ?? '' );

		switch ( $this->moment ) {
			case self::CLAIMED:
				return self::MANAGER === $this->audience
					? sprintf(
						/* translators: 1: instructor covering, 2: class name, 3: instructor who asked. */
						__( '%1$s is covering %2$s for %3$s', 'gather-grove-booking' ),
						(string) ( $this->ctx['taker'] ?? '' ),
						$class,
						(string) ( $this->ctx['asker'] ?? '' )
					)
					: sprintf(
						/* translators: 1: instructor covering, 2: class name. */
						__( '%1$s is covering %2$s for you', 'gather-grove-booking' ),
						(string) ( $this->ctx['taker'] ?? '' ),
						$class
					);

			case self::ESCALATED:
				return sprintf(
					/* translators: 1: class name, 2: hours until it starts. */
					__( 'Still no sub for %1$s — %2$dh away', 'gather-grove-booking' ),
					$class,
					(int) ( $this->ctx['hours_out'] ?? 0 )
				);

			case self::REQUESTED:
			default:
				return self::MANAGER === $this->audience
					? sprintf(
						/* translators: 1: instructor name, 2: class name. */
						__( '%1$s needs a sub for %2$s', 'gather-grove-booking' ),
						(string) ( $this->ctx['asker'] ?? '' ),
						$class
					)
					: sprintf(
						/* translators: 1: class name, 2: date and time. */
						__( 'Can you cover %1$s on %2$s?', 'gather-grove-booking' ),
						$class,
						$when
					);
		}
	}

	/**
	 * The one-paragraph explanation above the details card.
	 */
	public function lead(): string {
		$asker = (string) ( $this->ctx['asker'] ?? '' );
		$taker = (string) ( $this->ctx['taker'] ?? '' );

		switch ( $this->moment ) {
			case self::CLAIMED:
				return self::MANAGER === $this->audience
					? sprintf(
						/* translators: 1: instructor covering, 2: instructor who asked. */
						__( '%1$s has taken the class %2$s asked for cover on. Rosters, calendars and the students\' emails already reflect the change — nothing to do.', 'gather-grove-booking' ),
						$taker,
						$asker
					)
					: sprintf(
						/* translators: %s: instructor covering. */
						__( '%s has taken your class. You are all set — nothing else to do.', 'gather-grove-booking' ),
						$taker
					);

			case self::ESCALATED:
				return self::MANAGER === $this->audience
					? sprintf(
						/* translators: %s: instructor who asked. */
						__( 'Nobody has picked up the class %s asked for cover on. Nothing cancels on its own — this is your cue to decide.', 'gather-grove-booking' ),
						$asker
					)
					: sprintf(
						/* translators: %s: instructor who asked. */
						__( '%s still needs cover for this class and it is getting close. If you can take it, it is one click.', 'gather-grove-booking' ),
						$asker
					);

			case self::REQUESTED:
			default:
				return self::MANAGER === $this->audience
					? sprintf(
						/* translators: %s: instructor who asked. */
						__( '%s has asked the teaching team for cover. The team has been told; you are copied so you can step in if nobody takes it.', 'gather-grove-booking' ),
						$asker
					)
					: sprintf(
						/* translators: %s: instructor who asked. */
						__( '%s needs someone to cover this class. If you can, take it from your dashboard and it becomes yours — first to claim it gets it.', 'gather-grove-booking' ),
						$asker
					);
		}
	}

	/**
	 * The button label, by moment and audience.
	 */
	public function cta_label(): string {
		if ( self::CLAIMED === $this->moment ) {
			return self::MANAGER === $this->audience
				? __( 'Open Sessions', 'gather-grove-booking' )
				: __( 'Open my dashboard', 'gather-grove-booking' );
		}

		return self::MANAGER === $this->audience
			? __( 'Open Sessions', 'gather-grove-booking' )
			: __( 'Take this class', 'gather-grove-booking' );
	}

	protected function get_content(): string {
		return $this->get_template(
			'sub-request.php',
			array(
				'lead'        => $this->lead(),
				'class_name'  => (string) ( $this->ctx['class'] ?? '' ),
				'when'        => (string) ( $this->ctx['when'] ?? '' ),
				'where'       => (string) ( $this->ctx['where'] ?? '' ),
				'asker'       => (string) ( $this->ctx['asker'] ?? '' ),
				'taker'       => (string) ( $this->ctx['taker'] ?? '' ),
				'cta_label'   => $this->cta_label(),
				'cta_url'     => $this->cta_url,
				'studio_name' => (string) SettingsManager::get( 'branding.studio_name', 'Studio' ),
			)
		);
	}
}
