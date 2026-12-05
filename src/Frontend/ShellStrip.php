<?php
/**
 * The suite section strip, on Booking own member-facing pages.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the shell section strip above Booking member-facing pages — the
 * **return trip** (Communities shell spec §2.7.6, slice P2).
 *
 * ## What this fixes
 *
 * The bar put Community · Classroom · Schedule one click from anywhere *inside
 * Communities*. It was never one click **back**: a section is a link, so the
 * page a tab points at is an ordinary theme-owned page with no GG chrome on
 * it, and the way back was whatever the studio nav happened to offer. Sections
 * were reachable from one surface, and "reachable from every shell surface"
 * was half true.
 *
 * Booking rendering the strip is what makes it whole — and it is also the
 * second consumer that earned core `Portal\Shell\Bar` its promotion out of
 * Communities.
 *
 * ## Two rules it does not break
 *
 * 🔑 **It stays a strip, never a takeover.** Communities owns its documents;
 * Booking is theme-embedded, and that is a feature rather than an accident.
 * So this prepends a chrome-less nav to the content and leaves the theme
 * header, the page, and the Elementor widgets on it exactly as they were.
 * Nothing here seizes the document.
 *
 * 🔑 **Only pages Gather Grove created.** Auto-injection is scoped by the
 * `_gg_starter_page_key` meta the starter importer stamps, so the strip
 * appears on the Schedule and My Account pages GG built and never on a page a
 * studio made itself. A plugin that decided on its own to add navigation to
 * someone hand-built page has stopped being a piece built into their website.
 * For those, {@see self::SHORTCODE} places it deliberately.
 *
 * Both halves degrade to nothing: no core `Bar`, no strip; no sections, no
 * strip. Absent, never dead.
 */
final class ShellStrip {

	/**
	 * Core member-facing strip renderer, named as a string so this file has no
	 * load-order or version dependency on core — the same posture
	 * {@see ScheduleSection} takes toward the filter name.
	 *
	 * ⚠ **No leading backslash, and that is not cosmetic.** Core ships its own
	 * `spl_autoload_register` using `require`, not `require_once` (it is the
	 * arbitrated copy, so it expects to be the only one loading these). A
	 * fully-qualified name written with a leading `\` gets normalised for
	 * `class_exists()` but not for a `'Class::method'` callable string, so the
	 * autoloader fires a SECOND time for a class it already declared and PHP
	 * fatals on redeclare. Referencing it as `$bar::method()` off a
	 * backslash-free string avoids building such a callable at all.
	 */
	private const BAR = 'GatherGrove\Core\Portal\Shell\Bar';

	/** For studios whose member pages are their own, not the starter ones. */
	public const SHORTCODE = 'gg_shell_sections';

	/**
	 * The handle the studio's brand actually rides on.
	 *
	 * 🚨 **This is slice S4's class of bug, and the strip was an instance of
	 * it.** Booking emits `:root { --gg-color-*: … }` as inline styles attached
	 * to `gather-grove-booking` — and both injectors
	 * ({@see Frontend::inject_elementor_globals()} at priority 20,
	 * {@see Frontend::inject_style_defaults()} at 25) bail unless that handle is
	 * *enqueued*. But it is only enqueued on
	 * `elementor/frontend/after_enqueue_styles`, i.e. Elementor-rendered pages.
	 *
	 * So on a page the studio built themselves — exactly where
	 * {@see self::SHORTCODE} is meant to be used — the tokens were never
	 * defined, and every `var(--gg-color-x, #hex)` in the strip dead-fell to the
	 * Gather Grove hex. The strip ignored the studio's brand and looked like a
	 * CSS bug rather than a delivery one.
	 *
	 * ⚠ **A literal in a fallback is a default that cannot be overridden by a
	 * studio who never set the variable.** The fix is not to remove the
	 * fallbacks — they are correct when nothing is configured — but to make sure
	 * the variable is *defined* wherever GG paints.
	 */
	private const TOKENS_HANDLE = 'gather-grove-booking';

	/**
	 * Starter pages that are part of the member journey, and therefore want a
	 * way back into the rest of the suite.
	 *
	 * Deliberately NOT every starter page. `booking` is a checkout flow and
	 * `login` / `register` / `password-reset` are pre-identity, where the
	 * sections resolve to nothing anyway — listing them would only advertise
	 * an intent the shell cannot honour.
	 *
	 * @var list<string>
	 */
	private const MEMBER_PAGE_KEYS = [
		'schedule',
		'my_account',
		'instructor_dashboard',
		'memberships',
	];

	/**
	 * Guards against a second render when a page runs `the_content` twice —
	 * Elementor does exactly this on some templates, and two navigation strips
	 * on one page is a bug a studio notices immediately.
	 */
	private bool $rendered = false;

	/**
	 * `the_content` priority of the auto-injected strip.
	 *
	 * 🐛 It was 5, and that lost the strip on exactly the pages it is for:
	 * with Elementor active the starter importer builds the member pages as
	 * Elementor builder pages, and `Frontend::apply_builder_in_content()` (9)
	 * replaces their content with the builder output, so the strip went with
	 * it (and `$rendered` was already set, so it never came back). 20 is
	 * after Elementor (9), the Courses player (10), `wpautop` (10) and the
	 * shortcode pass (11), and the same slot as the course-checkout notices
	 * (`CourseCheckout::NOTICE_PRIORITY`, 1.278.3). Prepending still puts the
	 * strip at the top of the page.
	 */
	public const CONTENT_PRIORITY = 20;

	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, [ $this, 'render_shortcode' ] );
		add_filter( 'the_content', [ $this, 'maybe_prepend' ], self::CONTENT_PRIORITY );
		add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue_styles' ] );
	}

	/**
	 * Prepend the strip on a GG-built member page.
	 *
	 * At {@see self::CONTENT_PRIORITY}, after anything that replaces the
	 * content, so a page builder can't discard it.
	 *
	 * @param string $content
	 */
	public function maybe_prepend( $content ): string {
		$content = is_string( $content ) ? $content : '';

		// `is_main_query` + `in_the_loop` matter here and NOT in the enqueue
		// below: `the_content` also runs for posts inside loops and widgets,
		// and a navigation strip inside a card is nonsense. Those two alone
		// don't catch a widget on a builder page (a Posts / Loop Grid runs
		// `the_content` for its own posts while the main loop is open), so the
		// post being rendered must also be the page being viewed. Otherwise the
		// card took the strip and `$rendered` kept it off the page itself.
		if ( $this->rendered || ! in_the_loop() || ! is_main_query() || ! $this->is_member_page()
			|| (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return $content;
		}

		$strip = $this->strip_html();
		if ( '' === $strip ) {
			return $content;
		}

		$this->rendered = true;

		return $strip . $content;
	}

	/**
	 * `[gg_shell_sections]` — the deliberate placement, for a studio whose
	 * Schedule page is one they built.
	 */
	public function render_shortcode(): string {
		$this->rendered = true;

		return $this->strip_html();
	}

	/**
	 * Print the strip stylesheet on pages that will show one.
	 *
	 * Inline rather than a registered stylesheet: it is a dozen rules that
	 * belong to core rather than to Booking, and a file would put Booking in
	 * charge of shipping and versioning someone else CSS.
	 */
	public function maybe_enqueue_styles(): void {
		if ( ! class_exists( self::BAR ) ) {
			return;
		}

		if ( ! $this->is_member_page() && ! $this->post_has_shortcode() ) {
			return;
		}

		$bar = self::BAR;

		// Enqueued EXPLICITLY, not merely declared as a dependency below.
		// `wp_style_is( …, 'enqueued' )` reads the queue, and WordPress resolves
		// dependencies at print time without ever putting them in it — so a
		// dependency alone leaves both brand injectors still bailing. This runs
		// at wp_enqueue_scripts:10, ahead of their 20 and 25.
		wp_enqueue_style( self::TOKENS_HANDLE );

		// And declared as a dependency too, which is what orders the two sheets:
		// the tokens must be defined before the rules that read them.
		wp_register_style( 'gg-portal-shell', false, [ self::TOKENS_HANDLE ], GATHER_GROVE_VERSION );
		wp_enqueue_style( 'gg-portal-shell' );
		wp_add_inline_style( 'gg-portal-shell', (string) $bar::styles() );
	}

	/**
	 * The strip for the current viewer, or '' when there is nothing to show.
	 *
	 * The `role` stamp is what keeps an instructor surface off a member bar
	 * (contract §7.1) — and it defaults to `member` in core, so forgetting it
	 * fails closed rather than open.
	 */
	private function strip_html(): string {
		if ( ! class_exists( self::BAR ) ) {
			return '';
		}

		$viewer_id = get_current_user_id();
		if ( $viewer_id <= 0 ) {
			return '';
		}

		$bar   = self::BAR;
		$strip = (string) $bar::strip_html(
			$viewer_id,
			[ 'role' => ViewerRole::for_viewer( $viewer_id ) ]
		);

		if ( '' === $strip ) {
			return '';
		}

		return '<div class="gg-booking-shell-strip">' . $strip . '</div>';
	}

	/**
	 * Whether this REQUEST is for a GG-built member page.
	 *
	 * ⚠ Deliberately a query-level question, with no `in_the_loop()` in it.
	 * The enqueue below runs on `wp_enqueue_scripts`, which fires *before* the
	 * loop starts — folding the loop check in here made the stylesheet
	 * unconditionally skip itself, and the strip rendered unstyled on every
	 * page that was supposed to have it. The loop checks belong at the
	 * `the_content` call site, which is the only caller that is inside one.
	 *
	 * `get_queried_object_id()` rather than `get_the_ID()` for the same
	 * reason: the latter answers about whatever post is currently being walked.
	 */
	private function is_member_page(): bool {
		if ( ! is_singular( 'page' ) ) {
			return false;
		}

		$key = (string) get_post_meta( get_queried_object_id(), '_gg_starter_page_key', true );

		return in_array( $key, self::MEMBER_PAGE_KEYS, true );
	}

	/**
	 * Whether the current post places the strip itself.
	 */
	private function post_has_shortcode(): bool {
		if ( ! is_singular() ) {
			return false;
		}

		$post = get_post();

		return $post instanceof \WP_Post && has_shortcode( (string) $post->post_content, self::SHORTCODE );
	}
}
