<?php
/**
 * The Account sections Booking contributes to the member-facing shell.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\LabelHelper;

/**
 * Booking's **Account** tab, and the instructor's **My Classes** beside it —
 * slice P3 of `member-portal-and-community.md`.
 *
 * Same posture as {@see ScheduleSection}: hook names as literals, URLs from
 * settings the starter importer already wrote, absent until the studio has
 * named a page. What is new here is the **role**.
 *
 * ## 🔑 This is what P1 was built for
 *
 * The `role` stamp landed in core 0.27.0 explicitly as a PREREQUISITE of this
 * slice, on the stated grounds that *"in the other order the first thing that
 * happens is a member seeing an instructor's surface."* This is the first
 * section that reads it, so it is worth writing down what the two roles mean
 * here:
 *
 * - **Account is for everybody.** An instructor is also a person who books
 *   classes, owns a package and has an invoice history. Their account does not
 *   stop existing because they also teach.
 * - **My Classes is instructor-only**, and it is a genuinely different
 *   surface — other people's rosters, other people's attendance. A member
 *   seeing it is the leak §7.1 named.
 *
 * So an instructor gets **both**, in that order, and a member gets one. That
 * is not a special case; it is what "the same PLACE, wearing a different hat"
 * looks like when one of the hats has its own room.
 *
 * ⚠ **The role is trusted, not re-derived.** Core defaults it to `member`, so
 * a host that forgets to stamp it — or misspells it — resolves to the least
 * privileged answer and the instructor tab simply does not appear. Checking
 * the viewer's own instructor link *here as well* would quietly reverse that:
 * the section would appear on a surface whose host never asked for instructor
 * content. Fail closed, and let the host say who is looking.
 */
final class AccountSection {

	/** Core's member-facing section filter, as a literal — see {@see ScheduleSection}. */
	public const SECTIONS_FILTER = 'gather_grove/portal/sections';

	/** Core's `Contract::SURFACE_BAR`. */
	public const SURFACE_BAR = 'bar';

	/** Core's `Contract::ROLE_INSTRUCTOR`. */
	public const ROLE_INSTRUCTOR = 'instructor';

	public const SECTION_ID            = 'account';
	public const SECTION_ID_INSTRUCTOR = 'instructor-classes';

	/** Both written by the starter importer; editable under Booking settings. */
	public const KEY_ACCOUNT_URL    = 'general.my_account_page_url';
	public const KEY_INSTRUCTOR_URL = 'general.instructor_dashboard_page_url';

	/**
	 * Priority 20 — after {@see ScheduleSection} at 10, so the bar reads
	 * Community · Classroom · Schedule · Account. Account is the settings end
	 * of a navigation bar and belongs last; Schedule is what people came for.
	 */
	public function register_hooks(): void {
		add_filter( self::SECTIONS_FILTER, [ $this, 'add_sections' ], 20, 2 );
	}

	/**
	 * @param list<array<string, mixed>> $sections The resolved sections.
	 * @param array<string, mixed>       $context  Surface, viewer, host state.
	 * @return list<array<string, mixed>>
	 */
	public function add_sections( $sections, $context = [] ): array {
		$sections = is_array( $sections ) ? array_values( $sections ) : [];

		if ( self::SURFACE_BAR !== ( $context['surface'] ?? '' ) ) {
			return $sections;
		}

		if ( (int) ( $context['viewer_id'] ?? 0 ) <= 0 ) {
			return $sections;
		}

		// Instructor first: "my teaching" sits nearer the rest of the studio
		// than "my billing" does, and Account stays the last thing on the bar
		// whichever hat the viewer is wearing.
		if ( self::ROLE_INSTRUCTOR === ( $context['role'] ?? '' ) ) {
			$sections = $this->append(
				$sections,
				self::SECTION_ID_INSTRUCTOR,
				$this->instructor_label(),
				SectionPage::url( self::KEY_INSTRUCTOR_URL )
			);
		}

		return $this->append(
			$sections,
			self::SECTION_ID,
			__( 'Account', 'gather-grove-booking' ),
			SectionPage::url( self::KEY_ACCOUNT_URL )
		);
	}

	/**
	 * Append one section, unless it has no page or is already there.
	 *
	 * @param list<array<string, mixed>> $sections
	 * @return list<array<string, mixed>>
	 */
	private function append( array $sections, string $id, string $label, string $url ): array {
		if ( '' === $url || SectionPage::already_registered( $sections, $id ) ) {
			return $sections;
		}

		$sections[] = [
			'id'     => $id,
			'label'  => $label,
			'url'    => $url,
			'icon'   => '',
			'active' => SectionPage::is_current( $url ),
		];

		return $sections;
	}

	/**
	 * "My Classes" in the studio's own words.
	 *
	 * Unlike Schedule, this one IS a vocabulary term: a studio that teaches
	 * Sessions or Practices calls the instructor's page after the noun it
	 * teaches, and Booking's own instructor dashboard already labels itself
	 * that way. Following it here is what keeps one product from using two
	 * words for one page.
	 */
	private function instructor_label(): string {
		if ( class_exists( LabelHelper::class ) ) {
			return sprintf(
				/* translators: %s: the studio's plural class label (e.g. "Classes"). */
				__( 'My %s', 'gather-grove-booking' ),
				LabelHelper::class_plural()
			);
		}

		return __( 'My Classes', 'gather-grove-booking' );
	}
}
