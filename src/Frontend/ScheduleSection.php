<?php
/**
 * The Schedule section Booking contributes to the member-facing shell.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Booking's tab in the suite member-facing shell — *Community · Classroom ·
 * Schedule*, slice P2 of `member-portal-and-community.md`.
 *
 * **A hook subscription only — no coupling to core or to Communities.** The
 * filter name is a string; nothing here requires the class that defines it, so
 * Booking does not need a re-vendored core to participate and stays inert on a
 * site with no shell. Same posture as {@see InstructorClassesTab} toward
 * Booking own dashboard-tab seam, and the same reason: the seam is the
 * contract, not the implementation.
 *
 * 🔑 **D3, answered by what already existed.** The spec asked whether Booking
 * should mint a canonical `/schedule/` route so a section has somewhere to
 * point. It should not, and it does not need to: the starter importer has
 * written `general.schedule_page_url` since long before the shell, pointing at
 * the studio own Schedule page — the one holding the Schedule widget. A
 * GG-owned route would be a SECOND answer to "where is the schedule", and it
 * would take a page the studio already owns, which is the opposite of the
 * frame the whole shell is built on: *a section is a LINK, not an embed.*
 *
 * That also makes this the same shape as Courses `ClassroomSection`, which is
 * worth more than one saved setting: two plugins answering "where does this
 * tab go?" the same way is a pattern, and a third can copy it.
 *
 * **D2, one section and both states.** Schedule means the studio calendar,
 * with the viewer own bookings marked inside it — never a separate "my
 * bookings" tab. A filtered view of a place is not another place, which is the
 * call *switcher is not a filter* already made once.
 */
final class ScheduleSection {

	/**
	 * Core member-facing section filter. Declared as a literal rather than
	 * imported so this file has no load-order or version dependency on core.
	 */
	public const SECTIONS_FILTER = 'gather_grove/portal/sections';

	/**
	 * The surface this belongs on — core `Contract::SURFACE_BAR`, a literal
	 * for the same reason the filter name is.
	 *
	 * Checking it is not optional. A section that skips the check volunteers
	 * itself for every surface the shell ever grows, and the first casualty is
	 * the rooms dropdown — which is exactly how Classroom landed inside a
	 * rooms menu at Courses 1.11.0.
	 */
	public const SURFACE_BAR = 'bar';

	public const SECTION_ID = 'schedule';

	/** Written by the starter importer; editable under Booking settings. */
	public const KEY_SCHEDULE_URL = 'general.schedule_page_url';

	public function register_hooks(): void {
		add_filter( self::SECTIONS_FILTER, [ $this, 'add_section' ], 10, 2 );
	}

	/**
	 * Append the Schedule section.
	 *
	 * **Absent until the studio has somewhere to send people.** A tab is a
	 * promise, and one that lands on a 404 is worse than no tab — so an
	 * install that never ran the starter import and never named a Schedule
	 * page simply has no Schedule tab.
	 *
	 * Logged-out viewers get nothing. That is not a judgement about the
	 * schedule, which is public and *should* be — it is that the shell whole
	 * section list is viewer-scoped, and a bar with one lonely tab on it is a
	 * worse anonymous experience than the sign-in link the shell already
	 * offers.
	 *
	 * @param list<array<string, mixed>> $sections The resolved sections.
	 * @param array<string, mixed>       $context  Surface, viewer, host state.
	 * @return list<array<string, mixed>>
	 */
	public function add_section( $sections, $context = [] ): array {
		$sections = is_array( $sections ) ? array_values( $sections ) : [];

		if ( self::SURFACE_BAR !== ( $context['surface'] ?? '' ) ) {
			return $sections;
		}

		if ( (int) ( $context['viewer_id'] ?? 0 ) <= 0 ) {
			return $sections;
		}

		$url = self::schedule_url();
		if ( '' === $url || SectionPage::already_registered( $sections, self::SECTION_ID ) ) {
			return $sections;
		}

		$sections[] = [
			'id'     => self::SECTION_ID,
			// Not a vocabulary term, deliberately. The registry renames the
			// NOUNS a studio teaches in — classes, instructors, services — and
			// a studio calling its classes Practices still has a schedule.
			'label'  => __( 'Schedule', 'gather-grove-booking' ),
			'url'    => $url,
			'icon'   => '',
			'active' => SectionPage::is_current( $url ),
		];

		return $sections;
	}

	/**
	 * The configured Schedule page, or '' when the studio has not named one.
	 */
	public static function schedule_url(): string {
		return SectionPage::url( self::KEY_SCHEDULE_URL );
	}
}
