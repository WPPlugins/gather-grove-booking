<?php
/**
 * The schedule strip Booking contributes to the Communities home.
 *
 * @package GatherGrove\Booking\Integrations\Communities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Communities;

use GatherGrove\Booking\PublicApi\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Communities' shell-and-layouts spec, Appendix A.2 — *"where Skool puts
 * the leaderboard, we put the schedule."* Their right rail ends in a
 * 30-day points leaderboard; A.3 bans that permanently, but the slot is
 * prime real estate and the calm answer is not to leave it empty:
 *
 * > **Next: Vinyasa Flow, Wed 6pm — 4 spots left.**
 *
 * This is the §1.1 moat made visible: a bolt-on community plugin cannot
 * render this row, because it does not know when your classes are.
 *
 * 🔑 **That line above is now what it renders.** This docblock quoted the
 * mockup from the day the strip was written, while the code shipped a titled
 * card with three stacked rows — §2.7.8 measured the gap and called this the
 * surface most worth closing. The rendering caught up to its own
 * documentation; see {@see self::line_html()} and {@see self::styles()}.
 *
 * **Direction of the dependency.** Communities exposes two filters and
 * knows nothing about Booking; Booking answers them and knows nothing
 * about Communities beyond the two filter names. Nothing here loads,
 * queries or fatals when Communities is absent — the filters simply never
 * fire. That is the same posture as {@see Sessions}: the facade is the one
 * question a sibling may ask, and here Booking is the one answering.
 */
final class ScheduleStrip {

	private const SLOTS_FILTER = 'gather_grove/communities/rail_slots';

	private const SLOT_HTML_FILTER = 'gather_grove/communities/rail_slot_html';

	private const SECTION = 'schedule';

	/**
	 * Two filters, both inert until Communities fires them.
	 *
	 * **Moved from the home to the rail in 1.107.0** (Communities shell spec
	 * §2.7.2). The strip used to be a section on the community home; it is
	 * now chrome on every community page, which is where a thing with a
	 * deadline on it belongs. Communities renders the rail on every page it
	 * owns and keeps the slot visible at narrow widths too, so this is a
	 * strict upgrade in reach rather than a relocation.
	 *
	 * ⚠ **Registering on both seams would double the strip on the home page**
	 * — the rail and the home section would each render it — so this moved
	 * rather than added. That is why it needs Communities 1.14.0: an older
	 * Communities fires the home filters this no longer answers, and the
	 * strip would simply not appear.
	 */
	public function register_hooks(): void {
		add_filter( self::SLOTS_FILTER, [ $this, 'add_section' ], 10, 2 );
		add_filter( self::SLOT_HTML_FILTER, [ $this, 'render_section' ], 10, 3 );
	}

	/**
	 * Claim the schedule slot.
	 *
	 * The rail puts slots above the rooms, which preserves the ordering the
	 * home layout got by slotting this in after the hero: the schedule is the
	 * thing with a deadline on it. A room will still be there tomorrow;
	 * Wednesday's 6pm class will not.
	 *
	 * The `landing` skip that used to live here has moved to Communities,
	 * which now empties the rail's slots on a landing-styled home at
	 * `PHP_INT_MAX` — the same "no matter what a filter added" posture §4.2
	 * already applies to the roster. That is the right home for it: the rule
	 * is about *Communities'* front door, and the rail renders on every page
	 * rather than only the one that has a style at all.
	 *
	 * ⚠ Note it could NOT simply be dropped. `home.style` is a site setting,
	 * not a viewer state, so a studio configured to `landing` shows that home
	 * to signed-in members too — and the rail is viewer-scoped, so "logged
	 * out visitors never see a rail" does not cover the case.
	 *
	 * @param list<string> $slots     The ordered slot names.
	 * @param int          $viewer_id WP user id.
	 * @return list<string>
	 */
	public function add_section( $slots, $viewer_id = 0 ): array {
		$slots = is_array( $slots ) ? array_values( $slots ) : [];

		if ( in_array( self::SECTION, $slots, true ) ) {
			return $slots;
		}

		$slots[] = self::SECTION;

		return $slots;
	}

	/**
	 * Render the strip. Returns the incoming value untouched for every
	 * section that is not ours — the seam is shared, and a filter that
	 * swallows other people's sections is a bug that only shows up once
	 * someone else uses it.
	 *
	 * Renders '' when there is nothing on the calendar: an empty panel
	 * saying "no classes" makes a studio look shut, and a studio mid-setup
	 * is exactly who would see it.
	 *
	 * @param string $html      Markup contributed so far.
	 * @param string $section   The slot name being rendered.
	 * @param int    $viewer_id WP user id; 0 when logged out.
	 */
	public function render_section( $html, $section = '', $viewer_id = 0 ): string {
		if ( self::SECTION !== $section ) {
			return (string) $html;
		}

		// Two tiers, member first. Whoever is reading this has somewhere to be
		// more often than the studio has something to announce, and "you're
		// booked" is a better answer than "here is what's on". The fallback is
		// what the strip has always shown.
		//
		// ⚠ The member tier is NOT a filter over the studio rows — see the
		// clamping trap in Sessions::next_booked_for_viewer().
		$session = Sessions::next_booked_for_viewer( (int) $viewer_id, 14 );
		if ( null === $session ) {
			$sessions = Sessions::upcoming_on_the_calendar( (int) $viewer_id, 1, 14 );
			$session  = $sessions[0] ?? null;
		}
		if ( null === $session ) {
			return '';
		}

		$inner = $this->icon_html()
			. $this->line_html( $session )
			. $this->signal_html( $session );

		// The strip named a class and went nowhere — a member reading "Next:
		// Vinyasa Flow, Wed 6pm" and tapping it got nothing. `ggrove_class` and
		// `ggrove_service` are both public post types, so the offering's page is
		// the honest destination — and on the member tier the offering can be a
		// service, so resolve whichever id the row carries.
		//
		// 🚨 **Guard the zero.** This used to be `get_permalink( $class_id ?? 0 )`,
		// and a service session has `class_id = 0` — but `get_permalink( 0 )`
		// does NOT return '': `get_post( 0 )` falls back to the GLOBAL post, so
		// the card linked to whatever page it was sitting on. That is the same
		// trap Sessions::session_title() is explicitly hardened against
		// ("never falling through to the global post"); this call never got the
		// guard. No offering id now means genuinely inert, as the line below
		// always claimed.
		$offering_id = (int) ( $session['class_id'] ?? 0 );
		if ( $offering_id <= 0 ) {
			$offering_id = (int) ( $session['service_id'] ?? 0 );
		}
		$permalink = $offering_id > 0 ? (string) get_permalink( $offering_id ) : '';
		if ( '' !== $permalink ) {
			$inner = '<a class="gg-booking-schedule-strip__link" href="' . esc_url( $permalink ) . '">'
				. $inner
				. '</a>';
		}

		return '<section class="gg-booking-schedule-strip">'
			. $inner
			. $this->styles()
			. '</section>';
	}

	/**
	 * The calendar glyph the strip opens with.
	 *
	 * Drawn for exactly this line: `member-icon-system.md` §4 records that
	 * `calendar` joined the set *"once the mockup was read properly… the
	 * schedule strip opens with a calendar glyph"*. This is slice I3's first
	 * bite — Booking adopting the core set where a member-facing control
	 * already carries a glyph.
	 *
	 * ⚠ **Named as a string with no leading backslash**, for the reason
	 * {@see \GatherGrove\Booking\Frontend\ShellStrip::BAR} documents at
	 * length: core ships its own autoloader using `require`, and a
	 * fully-qualified name written with a `\` gets normalised for
	 * `class_exists()` but not for a `'Class::method'` callable, so the
	 * autoloader fires twice and PHP fatals on redeclare. Calling through
	 * `$icons::get()` off a backslash-free string never builds such a
	 * callable.
	 *
	 * Degrades to no glyph on an older vendored core rather than fatalling:
	 * the line still reads without it.
	 */
	private function icon_html(): string {
		$icons = 'GatherGrove\Core\Brand\Icons';

		if ( ! class_exists( $icons ) ) {
			return '';
		}

		return (string) $icons::get(
			'calendar',
			[
				'size'  => 18,
				'class' => 'gg-booking-schedule-strip__icon',
			]
		);
	}

	/**
	 * The line itself — *"Next: **Vinyasa Flow**, Wed 6pm"*.
	 *
	 * 🔑 **One session, not three, and that is the whole slice.** The shipped
	 * version was a titled card with three stacked rows: shell spec §2.7.8
	 * measures it as *"three times the height for the same information"*,
	 * reading as a panel rather than a strip. The mockup's copy is singular —
	 * *"Next:"* — the full list is one tap away on the Schedule section, and
	 * three-within-fourteen-days was an arbitrary window rather than
	 * "your week". Rendering one everywhere also avoids a second rendering,
	 * which is how two surfaces drift.
	 *
	 * 🔑 **One translatable sentence, not four concatenated fragments.** A
	 * language that puts the time before the class name, or drops the comma,
	 * can only do so if the whole sentence is one string with placeholders.
	 * Both values are escaped *before* interpolation, so the markup in the
	 * template is the only unescaped part — which is the translated string
	 * itself, and that is trusted.
	 *
	 * @param array{id:int,title:string,start_datetime:string,instructor_id:int,spots_left:int|null,viewer_booked:bool} $session One facade row.
	 */
	private function line_html( array $session ): string {
		$title = '' === $session['title'] ? __( 'A class', 'gather-grove-booking' ) : $session['title'];

		return '<p class="gg-booking-schedule-strip__line">'
			. sprintf(
				/* translators: 1: the class name, in bold. 2: when it is, e.g. "Wed 6pm", "Today 6pm". */
				__( 'Next: %1$s, %2$s', 'gather-grove-booking' ),
				'<strong class="gg-booking-schedule-strip__what">' . esc_html( $title ) . '</strong>',
				'<span class="gg-booking-schedule-strip__when">' . esc_html( $this->when( $session['start_datetime'] ) ) . '</span>'
			)
			. '</p>';
	}

	/**
	 * "Wed 6pm" — near enough to read at a glance, in the site's timezone.
	 *
	 * Today and tomorrow are named rather than dated, because "Today 6pm"
	 * is the version of that sentence a person acts on.
	 *
	 * @param string $start_utc A UTC `DATETIME` string from the sessions table.
	 */
	private function when( string $start_utc ): string {
		// The column is a UTC DATETIME with no zone marker, so it must be
		// told it is UTC before it becomes a timestamp — read as server-local
		// it silently lands hours out, which is the classic version of this
		// bug and the kind that only shows up for studios not on UTC.
		$stamp = strtotime( $start_utc . ' UTC' );
		if ( false === $stamp ) {
			return '';
		}

		// wp_date() renders in the SITE's timezone, which is what a member
		// reading "6pm" means by it.
		$time = wp_date( (string) get_option( 'time_format', 'g:ia' ), $stamp );
		$day  = wp_date( 'Y-m-d', $stamp );

		if ( wp_date( 'Y-m-d' ) === $day ) {
			/* translators: %s: a time of day, e.g. "6:00 pm". */
			return sprintf( __( 'Today %s', 'gather-grove-booking' ), $time );
		}
		if ( wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) === $day ) {
			/* translators: %s: a time of day, e.g. "6:00 pm". */
			return sprintf( __( 'Tomorrow %s', 'gather-grove-booking' ), $time );
		}

		/* translators: 1: abbreviated weekday, e.g. "Wed", 2: a time of day. */
		return sprintf( __( '%1$s %2$s', 'gather-grove-booking' ), wp_date( \GatherGrove\Booking\Utilities\DateTimeHelper::localized_format( 'D' ), $stamp ), $time );
	}

	/**
	 * The right-hand signal, in priority order: you're in it · it's full ·
	 * it's nearly full · nothing.
	 *
	 * **Scarcity is shown only when it is real.** A "12 spots left" on
	 * every row is noise that trains people to ignore the one row where it
	 * matters, and a studio filling three of twenty seats does not want its
	 * community home advertising the empty seventeen. Under five, or
	 * nothing.
	 *
	 * 🔑 **Urgency gets the chip; reassurance gets quiet text.** "3 spots
	 * left" is the one thing on the line worth interrupting for, so it is the
	 * one thing carrying a fill. *"You're booked"* is the opposite message —
	 * it exists to stop you worrying about the row — so it stays text and does
	 * not compete. That is also why it wins outright below: a member who is
	 * already in the class does not need to be told it is nearly full.
	 *
	 * @param array{spots_left:int|null,viewer_booked:bool} $session One facade row.
	 */
	private function signal_html( array $session ): string {
		if ( $session['viewer_booked'] ) {
			return '<span class="gg-booking-schedule-strip__signal gg-booking-schedule-strip__signal--booked">'
				. esc_html__( "You're booked", 'gather-grove-booking' ) . '</span>';
		}

		$left = $session['spots_left'];
		if ( null === $left ) {
			return '';
		}
		if ( 0 === $left ) {
			return '<span class="gg-booking-schedule-strip__signal gg-booking-schedule-strip__signal--scarce">'
				. esc_html__( 'Full', 'gather-grove-booking' ) . '</span>';
		}
		if ( $left < 5 ) {
			return '<span class="gg-booking-schedule-strip__signal gg-booking-schedule-strip__signal--scarce">'
				. esc_html(
					sprintf(
						/* translators: %d: number of remaining spots, always fewer than five. */
						_n( '%d spot left', '%d spots left', $left, 'gather-grove-booking' ),
						$left
					)
				)
				. '</span>';
		}

		return '';
	}

	/**
	 * Scoped styles, inline.
	 *
	 * Communities' standalone pages are their own documents and never call
	 * `wp_head()`, so neither an enqueued stylesheet nor the shared design
	 * tokens are available there (the `FrontendTokens` rule) — every custom
	 * property needs a literal fallback, and the CSS has to ride the markup.
	 *
	 * 🎯 **A strip, not a card — this is the parity fix.** It used to wear the
	 * 1.9.0 rail-as-cards costume: white surface, soft shadow, uppercase
	 * title. The mockup's is one sand-pale line, and going flat is what
	 * distinguishes it from the room cards stacked beneath it in the rail.
	 * The strip is the one thing in that column that is not a room, and now it
	 * looks like it. It still carries its own ground rather than inheriting a
	 * Communities class, so it reads right in both places the rail puts it —
	 * the desktop column, and full width above the page at narrow widths,
	 * where it wraps rather than truncating.
	 *
	 * 🚨 **The mockup's gold-on-sand-pale does not pass, and is not
	 * reproduced literally.** Gold text on `accent-soft` lands around 3.3:1 at
	 * this size, under the 4.5:1 AA floor — and darkening the gold far enough
	 * to pass turns it brown, losing the thing that made it gold.
	 * `web-styles.md` §"Avoid" already names this family: *sand-on-cream/white
	 * — sand is light*. The fix is the safe pair listed two lines above it,
	 * **forest-on-sand**: the scarcity is a small sand *chip* with forest
	 * text, ~4.8:1. It still reads as the gold accent the mockup wants —
	 * because the chip is the gold — while being legible. Do not "restore" it
	 * to gold text.
	 *
	 * ⚠ Every custom property needs a literal fallback (the `FrontendTokens`
	 * rule, above), which means the fallbacks are also the GG-default palette.
	 * `--gg-color-accent-soft` is `#F5EDE0` on Grove — the sand-pale itself.
	 */
	private function styles(): string {
		return '<style>'
			. '.gg-booking-schedule-strip{display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;'
				. 'background:var(--gg-color-accent-soft,#F5EDE0);color:var(--gg-color-text,#2C2A26);'
				. 'border-radius:var(--gg-radius-lg,12px);padding:0.625rem 0.875rem;font-size:0.9rem;line-height:1.35}'
			// 🚨 The link wraps the icon, line and signal, so it — not the
			// section — is the flex row those three live in. Without this the
			// section has a single child and `margin-left:auto` on __signal
			// pushes against the link's edge instead of the strip's, and the
			// scarcity chip drifts left of where the mockup puts it.
			. '.gg-booking-schedule-strip__link{flex:1 1 auto;display:flex;align-items:center;'
				. 'gap:0.5rem;flex-wrap:wrap;min-width:0;color:inherit;text-decoration:none}'
			// Underline on hover only: a permanently underlined strip reads as
			// body copy with a link in it rather than one tappable card.
			. '.gg-booking-schedule-strip__link:hover .gg-booking-schedule-strip__what,'
				. '.gg-booking-schedule-strip__link:focus-visible .gg-booking-schedule-strip__what'
				. '{text-decoration:underline}'
			. '.gg-booking-schedule-strip__link:focus-visible{outline:2px solid var(--gg-color-primary,#254032);'
				. 'outline-offset:3px;border-radius:var(--gg-radius-md,8px)}'
			. '.gg-booking-schedule-strip__icon{flex:none;color:var(--gg-color-primary,#254032)}'
			. '.gg-booking-schedule-strip__line{margin:0;min-width:0}'
			. '.gg-booking-schedule-strip__what{font-weight:600}'
			// The time is the one part that may recede: the class name is what
			// is being scanned for. Muted rather than a second bold.
			. '.gg-booking-schedule-strip__when{color:var(--gg-color-text-muted,#6B675F)}'
			. '.gg-booking-schedule-strip__signal{margin-left:auto;font-size:0.8rem;white-space:nowrap}'
			// Reassurance: quiet text, no fill, so it never competes with the
			// class name it is reassuring you about.
			. '.gg-booking-schedule-strip__signal--booked{color:var(--gg-color-primary,#254032);font-weight:600}'
			// Urgency: the sanctioned forest-on-sand pair, as a chip.
			. '.gg-booking-schedule-strip__signal--scarce{background:var(--gg-color-accent,#C4A484);'
				. 'color:var(--gg-color-primary-strong,#1A2E1A);font-weight:600;'
				. 'border-radius:999px;padding:0.125rem 0.5rem}'
			. '</style>';
	}
}
