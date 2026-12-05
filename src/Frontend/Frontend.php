<?php
/**
 * Frontend subsystem bootstrapper.
 *
 * Wires up the rewrite rules + query vars + template intercepts that
 * serve the public invoice view and the first-time instructor setup
 * landing page, the `wp_loaded` handler for private document
 * downloads, and the `wp_enqueue_scripts`-time CSS variable injection
 * that bridges Elementor Kit globals + studio Style settings into the
 * plugin's `--gg-*` cascade. Elementor widget rendering owns its own
 * asset loading via `get_script_depends()`; this file does not
 * register shortcodes today (see CHANGELOG 0.7.79-beta).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\Services\Calendar\BookingInvite;
use GatherGrove\Booking\Services\Calendar\EnrollmentInvite;
use GatherGrove\Booking\Services\Calendar\InstructorCalendarFeed;
use GatherGrove\Booking\Services\InstructorSetupService;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Seo\ClassSchema;
use GatherGrove\Booking\Seo\SeoManager;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Core\Brand\ElementorGlobals;

final class Frontend {

	/**
	 * Brand → Typography keys and the `--gg-brand-font-*` variable each one
	 * also sets, so the studio's font survives any tokens.css printed later.
	 */
	private const BRAND_FONT_VARS = [
		'font_base'    => '--gg-brand-font-body',
		'font_heading' => '--gg-brand-font-heading',
	];

	/**
	 * Guards {@see inject_style_defaults()} against emitting twice when it fires
	 * on more than one enqueue hook in the same request (e.g. both
	 * `wp_enqueue_scripts` and Elementor's `after_enqueue_styles`).
	 */
	private bool $studio_style_injected = false;

	/**
	 * Same once-guard for {@see inject_elementor_globals()}, which now also
	 * retries from wp_footer (see init()).
	 */
	private bool $elementor_globals_injected = false;

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'init',               [ $this, 'register_rewrite_rules' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'inject_elementor_globals' ], 20 );
		// Studio Style overrides (v0.7.67, rule 132) — runs AFTER the
		// Elementor globals so the studio's values cascade above them
		// naturally. Browser CSS picks the last-defined :root value.
		add_action( 'wp_enqueue_scripts', [ $this, 'inject_style_defaults' ], 25 );
		// The Elementor editor preview iframe enqueues the front stylesheet via
		// `elementor/frontend/after_enqueue_styles` (see ElementorManager), which
		// can land AFTER wp_enqueue_scripts:25 — so the studio override's
		// `wp_style_is()` guard would miss and the canvas would fall through to
		// Elementor's own globals (the Brand tab wouldn't recolor Inherit widgets
		// in the editor, only on the front end). Re-running here, right after the
		// handle is enqueued (our enqueue_styles is on the same hook at default
		// priority), guarantees the override reaches the canvas too. The
		// $studio_style_injected guard keeps it to a single emit per request.
		add_action( 'elementor/frontend/after_enqueue_styles', [ $this, 'inject_style_defaults' ], 20 );
		// The stylesheet is no longer enqueued page-wide (rule 4): a widget in
		// a Theme Builder template or a nested template enqueues it at RENDER
		// via get_style_depends(), after every hook above has run. WordPress
		// prints late-enqueued styles from the footer, so both injectors get
		// one more chance here — the once-guards keep each to a single emit.
		add_action( 'wp_footer', [ $this, 'inject_elementor_globals' ], 1 );
		add_action( 'wp_footer', [ $this, 'inject_style_defaults' ], 2 );

		// Same cascade injected into admin so GG admin pages (and GG
		// CPT edit screens) pick up the studio's brand + Style overrides
		// instead of falling through to the hardcoded GG defaults only.
		// The inject methods are context-aware via is_admin() — they
		// attach inline CSS to `gather-grove-admin` instead of
		// `gather-grove-booking` when called from this hook. The v0.7.82
		// untouched-Elementor-kit guard inside inject_elementor_globals
		// carries over unchanged. (rule 132 cascade is now: Studio Style
		// → Elementor Globals → GG defaults, applied to BOTH contexts.)
		add_action( 'admin_enqueue_scripts', [ $this, 'inject_elementor_globals' ], 20 );
		add_action( 'admin_enqueue_scripts', [ $this, 'inject_style_defaults' ], 25 );
		// Runs before the render handlers below (default priority 10) so a
		// legacy `gather-grove/…` URL 301s to its `gather-grove-booking/…`
		// canonical form before any template output.
		add_action( 'template_redirect',  [ $this, 'maybe_redirect_legacy_public_urls' ], 1 );
		add_action( 'template_redirect',  [ $this, 'maybe_render_public_invoice' ] );
		add_action( 'template_redirect',  [ $this, 'maybe_render_instructor_setup' ] );
		// Both .ics endpoints run at priority 5 — BEFORE core's
		// redirect_canonical(), which is registered on template_redirect at
		// priority 10 and, because core's default-filters.php loads before any
		// plugin, sits ahead of us in that bucket. Left at 10 it 301s
		// `…/{token}.ics` → `…/{token}.ics/` before either handler is reached.
		// Calendar clients treat the URL as an opaque file path and some will
		// not follow the hop; the ones that do pay a needless round trip on
		// every poll. (This also fixes the instructor feed, which had shipped
		// with the redirect since 1.61 — Google follows it, so it went unseen.)
		add_action( 'template_redirect',  [ $this, 'maybe_render_calendar_feed' ], 5 );
		add_action( 'template_redirect',  [ $this, 'maybe_render_booking_invite' ], 5 );
		add_action( 'template_redirect',  [ $this, 'maybe_render_enrollment_invite' ], 5 );
		add_action( 'template_redirect',  [ $this, 'maybe_render_manage_booking' ], 5 );
		add_action( 'admin_post_nopriv_gather_grove_instructor_setup', [ $this, 'handle_instructor_setup_submit' ] );
		add_action( 'admin_post_gather_grove_instructor_setup',        [ $this, 'handle_instructor_setup_submit' ] );
		add_filter( 'query_vars',         [ $this, 'add_query_vars' ] );
		add_action( 'wp_loaded',          [ $this, 'handle_document_download' ] );

		// Body class hook for the StarterPageImporter pages (v0.7.99).
		// The importer writes `_gg_starter_page_key` postmeta on each
		// created page; this filter reads it and appends a body class
		// that CSS uses to target the card chrome. Reliable WP-native
		// route — Elementor's container `css_classes` setting silently
		// dropped on nested containers, so we drive the styling layer
		// ourselves via body class + descendant selectors.
		add_filter( 'body_class',         [ $this, 'add_starter_page_body_class' ] );

		// Stop the Schedule widget's instructor/location/room filter params from
		// 404ing a page. See unhijack_schedule_filter_vars().
		add_filter( 'request',            [ $this, 'unhijack_schedule_filter_vars' ] );

		// Hide the WP admin bar on the frontend for customer-facing GG roles.
		add_filter( 'show_admin_bar',     [ $this, 'maybe_hide_admin_bar' ] );

		( new SeoManager() )->init();
		( new ClassSchema() )->init();
	}

	/**
	 * Hides the WordPress admin bar on the frontend for Gather Grove clients,
	 * instructors and Front Desk staff (rule 199) — the studio's customers, who use the frontend My Account /
	 * Instructor dashboards, not wp-admin. The bar is noise (and a wp-admin
	 * entry point) for them.
	 *
	 * Studio staff keep the bar: WP admins/editors (`manage_options`) and GG
	 * admins/managers (`gg_manage_bookings`) do back-office work. Non-GG users
	 * (e.g. plain WP subscribers on the marketing site) are left untouched so
	 * this stays scoped to the booking audience.
	 *
	 * @param bool $show Whether the admin bar should show.
	 * @return bool
	 */
	public function maybe_hide_admin_bar( bool $show ): bool {
		if ( ! is_user_logged_in() ) {
			return $show;
		}

		if ( current_user_can( 'manage_options' ) || current_user_can( 'gg_manage_bookings' ) ) {
			return $show;
		}

		$roles = (array) wp_get_current_user()->roles;
		if ( array_intersect( [ 'gg_client', 'gg_instructor', 'gg_front_desk' ], $roles ) ) {
			return false;
		}

		return $show;
	}

	/**
	 * Frees the Schedule widget's filter GET params from the CPT query-var
	 * namespace so they don't 404 the page they're applied to.
	 *
	 * The Schedule widget filters by `?ggrove_instructor=`, `?ggrove_location=`, and
	 * `?ggrove_room=` — but those are ALSO the public query vars WordPress registers
	 * for the ggrove_instructor / ggrove_location / ggrove_room CPTs. So navigating to a
	 * normal page (e.g. the Schedule page from an instructor profile's "View
	 * Full Schedule" link) with `?ggrove_instructor=575` makes WP try to resolve a
	 * ggrove_instructor *single* named "575" and return a 404.
	 *
	 * The Schedule widget reads these as **numeric post IDs** straight from
	 * `$_GET`; a real CPT ugly-permalink uses the post **slug**, so a numeric
	 * value never matched a CPT single anyway (it always 404'd). WordPress
	 * expands `?ggrove_instructor=575` into `post_type=ggrove_instructor` + `name=575`,
	 * so when the value is all digits we drop the CPT var AND the `post_type` /
	 * `name` it injected — the underlying page/route resolves normally, and
	 * `$_GET` is untouched so the widget still reads the filter.
	 *
	 * @param array<string,mixed> $query_vars Parsed public query vars.
	 * @return array<string,mixed>
	 */
	public function unhijack_schedule_filter_vars( array $query_vars ): array {
		foreach ( [ 'ggrove_instructor', 'ggrove_location', 'ggrove_room' ] as $var ) {
			if ( ! isset( $query_vars[ $var ] ) || ! ctype_digit( (string) $query_vars[ $var ] ) ) {
				continue;
			}

			unset( $query_vars[ $var ] );

			// Only clear post_type/name if THIS CPT var injected them.
			if ( ( $query_vars['post_type'] ?? '' ) === $var ) {
				unset( $query_vars['post_type'], $query_vars['name'] );
			}
		}

		return $query_vars;
	}

	/**
	 * Appends body classes for one-click starter pages so the
	 * `.gg-starter-page` card CSS rules in `gather-grove-booking.css` can
	 * target the inner Elementor container reliably.
	 *
	 * Adds two classes when a page carries the `_gg_starter_page_key`
	 * postmeta (set by StarterPageImporter):
	 *   - `gg-starter-page` (broad selector for all starter pages)
	 *   - `gg-starter-page--{key}` (per-page variant for width tier:
	 *      schedule = wide, my_account/instructor_dashboard/memberships
	 *      = medium, booking/login/password_reset = narrow).
	 *
	 * Theme Builder templates (ggrove_class CPT singles, ggrove_instructor
	 * profile singles) render via Elementor Pro's location resolver —
	 * the body is the singular post, not the elementor_library template,
	 * so they never carry `_gg_starter_page_key`. They instead get a
	 * DISTINCT `gg-starter-template` (+ `gg-starter-template--{cpt}`)
	 * class on the matching CPT single, which scopes the §7.2 hero-band
	 * CSS without pulling in the page-only card-chrome structural rules.
	 * The class is harmless on studios who replaced our template — the
	 * hero CSS only activates against the `gg-starter-hero` elements our
	 * importer emits, which only exist when our template rendered.
	 *
	 * @param array<int, string> $classes Existing body classes.
	 * @return array<int, string>
	 */
	public function add_starter_page_body_class( array $classes ): array {
		// Theme Builder template singles (class/instructor today; service +
		// location land with §7.3). Scoped class only — no card chrome.
		if ( is_singular( [ 'ggrove_class', 'ggrove_instructor', 'ggrove_service', 'ggrove_location' ] ) ) {
			$cpt       = (string) get_post_type();
			$classes[] = 'gg-starter-template';
			$classes[] = 'gg-starter-template--' . sanitize_html_class( str_replace( '_', '-', $cpt ) );

			return $classes;
		}

		// CPT archives (§7.3 T3/T4). The archive starter templates carry the
		// same `gg-starter-hero` band as the singles, so they reuse the
		// `gg-starter-template` scope (the hero CSS only activates against our
		// emitted markup — harmless if the studio replaced the template). An
		// extra `--archive-{cpt}` modifier is available for archive-only tweaks.
		if ( is_post_type_archive( [ 'ggrove_class', 'ggrove_instructor', 'ggrove_service', 'ggrove_location' ] ) ) {
			$obj       = get_queried_object();
			$cpt       = ( $obj instanceof \WP_Post_Type ) ? (string) $obj->name : (string) get_post_type();
			$classes[] = 'gg-starter-template';
			$classes[] = 'gg-starter-template--archive';
			if ( '' !== $cpt ) {
				$classes[] = 'gg-starter-template--archive-' . sanitize_html_class( str_replace( '_', '-', $cpt ) );
			}

			return $classes;
		}

		if ( ! is_singular( 'page' ) ) {
			return $classes;
		}

		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 ) {
			return $classes;
		}

		$key = (string) get_post_meta( $post_id, '_gg_starter_page_key', true );
		if ( '' === $key ) {
			return $classes;
		}

		// Normalize key to a CSS-safe slug (sanitize_html_class strips
		// underscores → hyphens implicitly).
		$slug = sanitize_html_class( str_replace( '_', '-', $key ) );

		$classes[] = 'gg-starter-page';
		if ( '' !== $slug ) {
			$classes[] = 'gg-starter-page--' . $slug;
		}

		return $classes;
	}

	// ---------------------------------------------------------------------------
	// Private document download
	// ---------------------------------------------------------------------------

	/**
	 * Streams a private client document. Fires on wp_loaded so headers
	 * can be sent cleanly before any template output.
	 */
	public function handle_document_download(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['gg_download_doc'] ) ) {
			return;
		}

		$doc_id = absint( $_GET['gg_download_doc'] );
		$nonce  = sanitize_text_field( wp_unslash( $_GET['nonce'] ?? '' ) );

		if ( ! wp_verify_nonce( $nonce, 'gather_grove_download_doc_' . $doc_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'gather-grove-booking' ) );
		}

		if ( ! self::can_download_document( $doc_id ) ) {
			wp_die( esc_html__( 'You do not have permission to download this file.', 'gather-grove-booking' ) );
		}

		// Every look at a client document is recorded (rule 240).
		$doc = \GatherGrove\Booking\Models\ClientDocument::find( $doc_id );
		if ( null !== $doc ) {
			\GatherGrove\Booking\Services\DocumentAccessLog::record( \GatherGrove\Booking\Services\DocumentAccessLog::ACTION_VIEW, $doc_id, (int) $doc->client_id, (string) $doc->original_name );
		}

		\GatherGrove\Booking\Services\DocumentService::stream( $doc_id );
	}

	/**
	 * Decides whether the current viewer may download a given client document.
	 *
	 * Staff keep the blanket capability. Everyone else is judged against the
	 * HOUSEHOLD, not against themselves: a document filed on a dependent is a
	 * document their guardian has to be able to open, and a dependent is a
	 * client row with `user_id` NULL by design (§8.4) while the parent is the
	 * one signed in. Scoping this to the viewer's own client id alone would
	 * hand every family an unopenable file — the same viewer-scoped blind spot
	 * that produced empty portals in 1.75.2, 1.77.0, 1.79.0 and 1.83.0.
	 *
	 * `find_by_user_id()` rather than `get_or_create()` deliberately: an
	 * authorisation check must never provision a client row as a side effect.
	 */
	private static function can_download_document( int $doc_id ): bool {
		if ( current_user_can( 'gg_manage_bookings' ) ) {
			return true;
		}

		if ( ! is_user_logged_in() || $doc_id <= 0 ) {
			return false;
		}

		$doc = \GatherGrove\Booking\Models\ClientDocument::find( $doc_id );
		if ( null === $doc ) {
			return false;
		}

		$viewer_client_id = \GatherGrove\Booking\Services\ClientService::find_by_user_id( get_current_user_id() );
		if ( $viewer_client_id <= 0 ) {
			return false;
		}

		return \GatherGrove\Booking\Services\ClientService::can_manage( $viewer_client_id, (int) $doc->client_id );
	}

	// ---------------------------------------------------------------------------
	// Public invoice view
	// ---------------------------------------------------------------------------

	/**
	 * 301-redirects legacy `gather-grove/…` public URLs to their canonical
	 * `gather-grove-booking/…` form (v1.0 rename). Triggered by the
	 * `gg_legacy_url` query var set on the legacy rewrite rules; preserves the
	 * invoice access token so emailed/bookmarked links keep validating.
	 *
	 * Runs at template_redirect priority 1, ahead of the public-invoice and
	 * instructor-setup render handlers.
	 */
	public function maybe_redirect_legacy_public_urls(): void {
		$legacy = (string) get_query_var( 'gg_legacy_url', '' );

		if ( 'invoice' === $legacy ) {
			$number = (string) get_query_var( 'gg_invoice_number', '' );
			if ( '' === $number ) {
				return;
			}
			$target = home_url( '/gather-grove-booking/invoice/' . rawurlencode( $number ) . '/' );

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public token-validated link, no state change here.
			$token = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
			if ( '' !== $token ) {
				$target = add_query_arg( 'token', rawurlencode( $token ), $target );
			}
		} elseif ( 'welcome' === $legacy ) {
			$user_id = (int) get_query_var( 'gg_instr_setup_user', 0 );
			$token   = (string) get_query_var( 'gg_instr_setup_token', '' );
			if ( $user_id <= 0 || '' === $token ) {
				return;
			}
			$target = home_url(
				sprintf( '/gather-grove-booking/welcome/%d/%s/', $user_id, rawurlencode( $token ) )
			);
		} else {
			return;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * Registers the rewrite rules for public invoice + instructor-welcome URLs.
	 *
	 * v1.0 rename: the canonical prefix is now `gather-grove-booking/`. The
	 * legacy `gather-grove/` rules are kept and flagged with `gg_legacy_url`
	 * so `maybe_redirect_legacy_public_urls()` can 301 them to the canonical
	 * form — emailed/bookmarked invoice + welcome links issued before 1.0
	 * keep working. Bump `GATHER_GROVE_REWRITE_VERSION` whenever these change
	 * so `Upgrader::maybe_flush_rewrite_rules()` rebuilds WP's rule cache.
	 */
	public function register_rewrite_rules(): void {
		// --- Canonical (v1.0+) ------------------------------------------------
		add_rewrite_rule(
			'^gather-grove-booking/invoice/([A-Za-z0-9-]+)/?$',
			'index.php?gg_invoice_number=$matches[1]',
			'top'
		);

		// First-time instructor setup landing — token-protected, single-use.
		add_rewrite_rule(
			'^gather-grove-booking/welcome/([0-9]+)/([A-Za-z0-9]+)/?$',
			'index.php?gg_instr_setup_user=$matches[1]&gg_instr_setup_token=$matches[2]',
			'top'
		);

		// Per-instructor ICS subscribe feed — the 128-bit token is the auth
		// (Google Calendar fetches this unauthenticated). No trailing-slash
		// variant: calendar clients treat the URL as an opaque file path.
		add_rewrite_rule(
			'^gather-grove-booking/calendar/([a-f0-9]{32})\.ics$',
			'index.php?gg_calendar_token=$matches[1]',
			'top'
		);

		// Per-booking calendar invite, linked from the confirmation emails.
		// The id is in the URL beside its HMAC so the lookup is direct; see
		// Services\Calendar\BookingInvite for the auth model and for why the
		// invite is linked rather than attached.
		add_rewrite_rule(
			'^gather-grove-booking/invite/([0-9]+)/([a-f0-9]{32})\.ics$',
			'index.php?gg_invite_booking=$matches[1]&gg_invite_token=$matches[2]',
			'top'
		);

		// Per-enrollment calendar invite — every date of a course in one
		// document, linked from the enrollment confirmation (rule 157). A
		// distinct path segment from the per-booking invite above so the two
		// rules cannot shadow each other; see
		// Services\Calendar\EnrollmentInvite.
		add_rewrite_rule(
			'^gather-grove-booking/course-invite/([0-9]+)/([a-f0-9]{32})\.ics$',
			'index.php?gg_invite_enrollment=$matches[1]&gg_invite_token=$matches[2]',
			'top'
		);

		// "Manage booking" page linked from appointment emails — reschedule or
		// cancel without logging in. The id sits beside its HMAC, as for the
		// invites; see Services\ManageLink.
		add_rewrite_rule(
			'^gather-grove-booking/manage/([0-9]+)/([a-f0-9]{32})/?$',
			'index.php?gg_manage_booking=$matches[1]&gg_manage_token=$matches[2]',
			'top'
		);

		// --- Legacy (pre-1.0) → 301-redirected to the canonical form ----------
		// The `gg_legacy_url` flag tells maybe_redirect_legacy_public_urls()
		// which canonical URL to send the visitor to (preserving the token).
		add_rewrite_rule(
			'^gather-grove/invoice/([A-Za-z0-9-]+)/?$',
			'index.php?gg_invoice_number=$matches[1]&gg_legacy_url=invoice',
			'top'
		);
		add_rewrite_rule(
			'^gather-grove/welcome/([0-9]+)/([A-Za-z0-9]+)/?$',
			'index.php?gg_instr_setup_user=$matches[1]&gg_instr_setup_token=$matches[2]&gg_legacy_url=welcome',
			'top'
		);
	}

	/**
	 * Registers custom query vars.
	 *
	 * @param string[] $vars Existing query vars.
	 * @return string[]
	 */
	public function add_query_vars( array $vars ): array {
		$vars[] = 'gg_invoice_number';
		$vars[] = 'gg_instr_setup_user';
		$vars[] = 'gg_instr_setup_token';
		$vars[] = 'gg_legacy_url';
		$vars[] = 'gg_calendar_token';
		$vars[] = 'gg_manage_booking';
		$vars[] = 'gg_manage_token';
		$vars[] = 'gg_invite_booking';
		$vars[] = 'gg_invite_enrollment';
		$vars[] = 'gg_invite_token';
		return $vars;
	}

	/**
	 * Serves the tokenized per-instructor ICS feed
	 * (/gather-grove-booking/calendar/{token}.ics).
	 *
	 * Public by design — Google Calendar polls it unauthenticated; the
	 * 128-bit random token IS the credential (same posture as the public
	 * invoice + waitlist-offer links). Unknown or revoked tokens 404.
	 */
	public function maybe_render_calendar_feed(): void {
		$token = (string) get_query_var( 'gg_calendar_token', '' );

		if ( '' === $token ) {
			return;
		}

		$instructor_id = InstructorCalendarFeed::find_instructor_by_token( $token );

		if ( $instructor_id <= 0 ) {
			wp_die(
				esc_html__( 'Calendar not found.', 'gather-grove-booking' ),
				esc_html__( 'Not Found', 'gather-grove-booking' ),
				[ 'response' => 404 ]
			);
		}

		$ics = InstructorCalendarFeed::feed_for( $instructor_id );

		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="gather-grove-calendar.ics"' );
		header( 'Cache-Control: max-age=900' ); // Matches the 15-minute transient.

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar payload, not HTML; content is RFC 5545-escaped by IcsBuilder.
		echo $ics;
		exit;
	}

	/**
	 * Serves the per-booking calendar invite
	 * (/gather-grove-booking/invite/{booking_id}/{token}.ics).
	 *
	 * Linked from the booking + appointment confirmation emails. Public by
	 * design — the recipient clicks it from their inbox, often on a phone
	 * where they are not logged in — with the HMAC token as the credential,
	 * the same posture as the public invoice and instructor-feed links.
	 *
	 * A wrong token, an unknown booking and a demo booking all 404
	 * identically, so the endpoint is not an oracle for which booking ids
	 * exist. A cancelled booking (valid token) is served as
	 * STATUS:CANCELLED so re-opening the link removes the event.
	 */
	public function maybe_render_booking_invite(): void {
		$booking_id = (int) get_query_var( 'gg_invite_booking', 0 );
		$token      = (string) get_query_var( 'gg_invite_token', '' );

		if ( $booking_id <= 0 || '' === $token ) {
			return;
		}

		$ics = BookingInvite::verify_token( $booking_id, $token )
			? BookingInvite::ics_for( $booking_id )
			: '';

		if ( '' === $ics ) {
			wp_die(
				esc_html__( 'Calendar invite not found.', 'gather-grove-booking' ),
				esc_html__( 'Not Found', 'gather-grove-booking' ),
				[ 'response' => 404 ]
			);
		}

		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="booking-' . $booking_id . '.ics"' );
		// Private to the one recipient and it can go stale on cancellation —
		// keep it out of shared caches (Varnish sits in front of these sites).
		header( 'Cache-Control: private, no-store' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar payload, not HTML; content is RFC 5545-escaped by IcsBuilder.
		echo $ics;
		exit;
	}

	/**
	 * Serves the per-enrollment calendar invite
	 * (/gather-grove-booking/course-invite/{enrollment_id}/{token}.ics).
	 *
	 * One document carrying every date of a course, linked from the
	 * enrollment confirmation email (rule 157). Same public-by-design posture
	 * and same failure shape as the per-booking invite above: a wrong token,
	 * an unknown enrollment, and an enrollment whose children have all been
	 * cancelled 404 identically, so the endpoint is not an oracle for which
	 * enrollment ids exist.
	 */
	public function maybe_render_enrollment_invite(): void {
		$enrollment_id = (int) get_query_var( 'gg_invite_enrollment', 0 );
		$token         = (string) get_query_var( 'gg_invite_token', '' );

		if ( $enrollment_id <= 0 || '' === $token ) {
			return;
		}

		$ics = EnrollmentInvite::verify_token( $enrollment_id, $token )
			? EnrollmentInvite::ics_for( $enrollment_id )
			: '';

		if ( '' === $ics ) {
			wp_die(
				esc_html__( 'Calendar invite not found.', 'gather-grove-booking' ),
				esc_html__( 'Not Found', 'gather-grove-booking' ),
				[ 'response' => 404 ]
			);
		}

		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="course-' . $enrollment_id . '.ics"' );
		header( 'Cache-Control: private, no-store' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar payload, not HTML; content is RFC 5545-escaped by IcsBuilder.
		echo $ics;
		exit;
	}

	/**
	 * The emailed "Manage booking" page (appointments-parity §4.3): the
	 * appointment, a new-time picker and a cancel button, for whoever holds
	 * the link. A bad or unknown token is the same 404 as a missing booking.
	 */
	public function maybe_render_manage_booking(): void {
		$booking_id = (int) get_query_var( 'gg_manage_booking', 0 );
		if ( $booking_id <= 0 ) {
			return;
		}
		$token = (string) get_query_var( 'gg_manage_token', '' );

		$booking = \GatherGrove\Booking\Services\ManageLink::verify( $booking_id, $token )
			? \GatherGrove\Booking\Services\AppointmentReschedule::load( $booking_id )
			: null;
		if ( null === $booking || (int) $booking->service_id <= 0 ) {
			wp_die(
				esc_html__( 'This link is no longer valid.', 'gather-grove-booking' ),
				esc_html__( 'Not Found', 'gather-grove-booking' ),
				[ 'response' => 404 ]
			);
		}

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );

		$view = \GatherGrove\Booking\Services\ManageLink::view( $booking, current_user_can( 'gg_manage_bookings' ) );
		$view['token'] = $token;

		include GATHER_GROVE_PLUGIN_DIR . 'templates/manage-booking.php';
		exit;
	}

	/**
	 * Intercepts requests for public invoice URLs and renders the template.
	 */
	public function maybe_render_public_invoice(): void {
		$invoice_number = get_query_var( 'gg_invoice_number', '' );

		if ( '' === $invoice_number ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );

		$invoice = Invoice::find_by_number( $invoice_number );

		if ( ! $invoice ) {
			wp_die(
				esc_html__( 'Invoice not found.', 'gather-grove-booking' ),
				esc_html__( 'Not Found', 'gather-grove-booking' ),
				[ 'response' => 404 ]
			);
		}

		if ( '' === $token || ! InvoiceService::validate_token( $invoice->id, $token ) ) {
			wp_die(
				esc_html__( 'Invalid or expired link.', 'gather-grove-booking' ),
				esc_html__( 'Access Denied', 'gather-grove-booking' ),
				[ 'response' => 403 ]
			);
		}

		$template_path = GATHER_GROVE_PLUGIN_DIR . 'templates/invoice-public.php';

		if ( ! file_exists( $template_path ) ) {
			wp_die( esc_html__( 'Template not found.', 'gather-grove-booking' ) );
		}

		// Prepare variables for the template.
		$studio_name  = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'branding.studio_name',
			(string) get_bloginfo( 'name' )
		);
		$logo_id      = (int) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_logo_id', 0 );
		$logo_url     = $logo_id > 0 ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$payment_url  = (string) $invoice->gg_invoice_stripe_link_url;
		$is_paid      = InvoicePostType::STATUS_PAID === $invoice->post_status;
		$is_expired   = InvoicePostType::STATUS_EXPIRED === $invoice->post_status;
		$is_void      = InvoicePostType::STATUS_VOID === $invoice->post_status;
		$currency     = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' );
		// Rule 184: the refund terms of what it bills, and what has come back.
		$refund_terms    = \GatherGrove\Booking\Services\RefundTerms::notice_for_invoice( $invoice );
		$refunded_amount = (float) get_post_meta( (int) $invoice->id, 'gg_invoice_refunded_amount', true );
		$refunded_to     = (string) get_post_meta( (int) $invoice->id, 'gg_invoice_refunded_to', true );

		include $template_path;
		exit;
	}

	/**
	 * Reads Elementor's active Kit globals and injects them as CSS custom
	 * properties on the gather-grove stylesheet handle so our --gg-* fallback
	 * chain picks up --e-global-color-* and --e-global-typography-*-font-family
	 * even on pages where Elementor's own stylesheet may not have loaded.
	 */
	public function inject_elementor_globals(): void {
		// Pick the right stylesheet handle for the current context.
		// In admin, our overrides hang off `gather-grove-admin`; on the
		// public site they hang off `gather-grove-booking`. Either way
		// the :root block is the same — only the host stylesheet differs.
		if ( $this->elementor_globals_injected ) {
			return;
		}

		$handle = is_admin() ? 'gather-grove-admin' : 'gather-grove-booking';

		if ( ! wp_style_is( $handle, 'enqueued' ) ) {
			return;
		}

		$this->elementor_globals_injected = true;

		try {
			// The active-kit read, the untouched-kit guard (so an uncustomized
			// kit's stock palette can't override GG defaults), the `--e-global-*`
			// emission and sanitization all live in core now — Brand\ElementorGlobals,
			// the §7 cascade tier-2 source (core 0.14.0). Booking owns only the
			// stylesheet handle + enqueue here.
			$css = ElementorGlobals::inline_css();
			if ( '' !== $css ) {
				wp_add_inline_style( $handle, $css );
			}
		} catch ( \Throwable $e ) {
			Logger::error(
				'Failed to inject Elementor globals',
				[ 'error' => $e->getMessage() ]
			);
		}
	}

	/**
	 * Injects the studio's Style settings (v0.7.67, rule 132) as inline
	 * `--gg-*` overrides on `:root`. Runs at priority 25 — AFTER
	 * `inject_elementor_globals` at 20 — so studio values sit later in
	 * source order and win the CSS cascade naturally without needing
	 * `!important`.
	 *
	 * Blank settings are skipped; the var falls through to the existing
	 * `--gg-color-*: var(--e-global-*, hardcoded)` chain defined in
	 * gather-grove-booking.css. Field registry is the single source of truth in
	 * `BrandSettingsPage::fields()` (core) — adding a new COLOR var there auto-surfaces it
	 * here as `--gg-color-{key}` without touching this method.
	 *
	 * The widget CSS converged onto the categorized `--gg-color-*` / `--gg-type-*`
	 * vocabulary (token-vocab convergence), so the studio override emits those
	 * names. Most color keys map to `--gg-color-{key}`; the irregular historical
	 * flat names + the two typography families are remapped explicitly below
	 * (mirror of core `Brand\Palettes::FLAT_MAP`).
	 */
	public function inject_style_defaults(): void {
		if ( $this->studio_style_injected ) {
			return;
		}

		$handle = is_admin() ? 'gather-grove-admin' : 'gather-grove-booking';

		// Not enqueued yet in this context — let a later hook (e.g. Elementor's
		// after_enqueue_styles in the preview iframe) catch it. Do NOT set the
		// guard, so the retry can still emit.
		if ( ! wp_style_is( $handle, 'enqueued' ) ) {
			return;
		}

		// core#136: the label for a primary FILL. Asked before the empty-option
		// return below, because a site with an empty Brand tab still paints the
		// Kit's Primary — and that is exactly the light-primary case.
		$on_primary = $this->on_primary_line();

		$stored = get_option( 'gather_grove_style', [] );
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			if ( '' !== $on_primary ) {
				wp_add_inline_style( $handle, ":root {\n{$on_primary}\n}\n" );
			}
			$this->studio_style_injected = true;
			return;
		}

		$fields = \GatherGrove\Core\Brand\Admin\BrandSettingsPage::fields();
		$lines  = [];

		// Irregular stored-key → canonical var-name remaps (Booking's historical
		// flat names + the typography families). Regular color keys fall through
		// to `--gg-color-{key}` below. Mirror of core Brand\Palettes::FLAT_MAP.
		$canonical = [
			'primary_dark' => '--gg-color-secondary',
			'text_light'   => '--gg-color-text-muted',
			'font_base'    => '--gg-type-body',
			'font_heading' => '--gg-type-heading',
		];

		foreach ( $stored as $key => $raw ) {
			if ( ! isset( $fields[ $key ] ) || '' === trim( (string) $raw ) ) {
				continue;
			}

			$css_name = $canonical[ $key ] ?? '--gg-color-' . str_replace( '_', '-', $key );

			if ( 'color' === $fields[ $key ]['type'] ) {
				$value = sanitize_hex_color( (string) $raw );
				if ( null === $value || '' === $value ) {
					continue;
				}
				$lines[] = "\t{$css_name}: {$value};";
				continue;
			}

			// Typography — strip CSS-breakout characters so a stored font
			// value can't terminate the declaration or open a new rule
			// (defence in depth; the value originates from an admin field).
			$value = $this->sanitize_css_value( (string) $raw );
			if ( '' === $value ) {
				continue;
			}
			$lines[] = "\t{$css_name}: {$value};";

			// Also set the brand-font variable every tokens.css reads FIRST
			// (`--gg-type-body: var(--gg-brand-font-body, …)`). A tokens.css
			// printed after this block — core's, enqueued for Forms — redefines
			// --gg-type-* at :root and used to put Montserrat back
			// (breathingpresence.com, 2026-11-09); through this variable the
			// studio's font wins whatever order the stylesheets print in.
			if ( isset( self::BRAND_FONT_VARS[ $key ] ) ) {
				$lines[] = "\t" . self::BRAND_FONT_VARS[ $key ] . ": {$value};";
			}
		}

		if ( '' !== $on_primary ) {
			$lines[] = $on_primary;
		}

		if ( empty( $lines ) ) {
			$this->studio_style_injected = true;
			return;
		}

		$css = ":root {\n" . implode( "\n", $lines ) . "\n}\n";
		wp_add_inline_style( $handle, $css );
		$this->studio_style_injected = true;
	}

	/**
	 * `--gg-color-on-primary` as a declaration line, or '' when the suite's
	 * pale label already reads on this site's primary (core#136).
	 *
	 * Core answers (`StyleBridge::on_primary()`, core 0.90.0), so Booking and
	 * every plugin that goes through `inline_vars()` agree. ⚠ Guarded: the
	 * loader may hand this request an older core copy without the method, and
	 * then the CSS falls back to the surface label exactly as before.
	 */
	private function on_primary_line(): string {
		if ( ! class_exists( \GatherGrove\Core\Brand\StyleBridge::class )
			|| ! method_exists( \GatherGrove\Core\Brand\StyleBridge::class, 'on_primary' ) ) {
			return '';
		}

		$ink = sanitize_hex_color( ( new \GatherGrove\Core\Brand\StyleBridge() )->on_primary() );

		return ( null === $ink || '' === $ink ) ? '' : "\t--gg-color-on-primary: {$ink};";
	}

	/**
	 * Sanitize a value destined for a CSS declaration.
	 *
	 * `sanitize_text_field()` removes tags and newlines but leaves the
	 * CSS-significant characters ( ; { } < > \ @ ) intact — those would let
	 * an admin-supplied font family / weight value break out of its
	 * declaration and inject an arbitrary rule. We strip them here. The
	 * characters a legitimate font value needs (letters, digits, spaces,
	 * commas, quotes, hyphens, periods, parentheses) are preserved.
	 */
	private function sanitize_css_value( string $value ): string {
		$value = sanitize_text_field( $value );

		return trim( str_replace( [ ';', '{', '}', '<', '>', '\\', '@' ], '', $value ) );
	}

	// ---------------------------------------------------------------------------
	// First-time instructor setup
	// ---------------------------------------------------------------------------

	/**
	 * Renders the instructor first-time setup form when the public welcome
	 * URL matches. Token is verified against `_gg_instructor_setup_token`
	 * user meta — if it doesn't match (or the user is no longer pending),
	 * the request 404s rather than leaking that the user exists.
	 */
	public function maybe_render_instructor_setup(): void {
		$user_id = (int) get_query_var( 'gg_instr_setup_user', 0 );
		$token   = (string) get_query_var( 'gg_instr_setup_token', '' );

		if ( $user_id <= 0 || '' === $token ) {
			return;
		}

		if ( ! InstructorSetupService::is_pending( $user_id )
			|| ! InstructorSetupService::verify_token( $user_id, $token )
		) {
			wp_die(
				esc_html( sprintf( /* translators: %s: the studio with its determiner (e.g. "your studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'This setup link is invalid or has already been used. Please ask %s for a new welcome email.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'your' ) ) ),
				esc_html__( 'Setup Link Expired', 'gather-grove-booking' ),
				[ 'response' => 410 ]
			);
		}

		$user   = get_userdata( $user_id );
		$studio = (string) get_bloginfo( 'name' );
		$error  = isset( $_GET['err'] ) ? sanitize_text_field( wp_unslash( $_GET['err'] ) ) : '';
		$action = esc_url( admin_url( 'admin-post.php' ) );
		$nonce  = wp_create_nonce( 'gather_grove_instructor_setup_' . $user_id );

		// Inline render — keeping the welcome page completely self-contained
		// so studios don't have to add a page or shortcode for the link to
		// work out of the box.
		nocache_headers();
		status_header( 200 );
		wp_enqueue_style( 'gather-grove-instructor-setup', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-instructor-setup.css', [], GATHER_GROVE_VERSION );

		?><!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<meta name="robots" content="noindex,nofollow">
			<title><?php
				printf(
					/* translators: %s: studio name */
					esc_html__( 'Welcome to %s', 'gather-grove-booking' ),
					esc_html( $studio )
				);
			?></title>
			<?php wp_print_styles( 'gather-grove-instructor-setup' ); ?>
		</head>
		<body>
			<div class="gg-booking-setup-card">
				<h1><?php
					printf(
						/* translators: %s: studio name */
						esc_html__( 'Welcome to %s', 'gather-grove-booking' ),
						esc_html( $studio )
					);
				?></h1>
				<p class="gg-booking-lead"><?php esc_html_e( 'Pick the username and password you\'ll use to sign in. You can change your display name and contact details later from your profile.', 'gather-grove-booking' ); ?></p>

				<?php if ( '' !== $error ) : ?>
					<p class="gg-booking-error"><?php echo esc_html( $error ); ?></p>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( $action ); ?>" autocomplete="off">
					<input type="hidden" name="action" value="gather_grove_instructor_setup">
					<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $user_id ); ?>">
					<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $nonce ); ?>">

					<label for="gg-booking-username"><?php esc_html_e( 'Username', 'gather-grove-booking' ); ?></label>
					<input type="text" id="gg-booking-username" name="username" value="<?php echo esc_attr( $user ? $user->user_login : '' ); ?>" required minlength="3" pattern="[A-Za-z0-9_.\-]+">
					<p class="gg-booking-help"><?php esc_html_e( 'Letters, numbers, dashes, dots and underscores. This is what you\'ll type to log in.', 'gather-grove-booking' ); ?></p>

					<div class="gg-booking-row">
						<div>
							<label for="gg-booking-first"><?php esc_html_e( 'First Name', 'gather-grove-booking' ); ?></label>
							<input type="text" id="gg-booking-first" name="first_name" value="<?php echo esc_attr( $user ? $user->first_name : '' ); ?>">
						</div>
						<div>
							<label for="gg-booking-last"><?php esc_html_e( 'Last Name', 'gather-grove-booking' ); ?></label>
							<input type="text" id="gg-booking-last" name="last_name" value="<?php echo esc_attr( $user ? $user->last_name : '' ); ?>">
						</div>
					</div>

					<label for="gg-booking-pass"><?php esc_html_e( 'Password', 'gather-grove-booking' ); ?></label>
					<input type="password" id="gg-booking-pass" name="password" required minlength="8" autocomplete="new-password">
					<p class="gg-booking-help"><?php esc_html_e( 'At least 8 characters.', 'gather-grove-booking' ); ?></p>

					<label for="gg-booking-pass2"><?php esc_html_e( 'Confirm Password', 'gather-grove-booking' ); ?></label>
					<input type="password" id="gg-booking-pass2" name="password_confirm" required minlength="8" autocomplete="new-password">

					<button type="submit"><?php esc_html_e( 'Activate My Account', 'gather-grove-booking' ); ?></button>
				</form>
			</div>
		</body>
		</html>
		<?php
		exit;
	}

	/**
	 * Processes the welcome form submission. Validates nonce + token, applies
	 * the username/password/name changes, then logs the instructor in and
	 * routes them to the configured post-login destination.
	 */
	public function handle_instructor_setup_submit(): void {
		$user_id = absint( $_POST['user_id'] ?? 0 );
		$token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );

		if ( $user_id <= 0 || '' === $token ) {
			wp_die( esc_html__( 'Invalid request.', 'gather-grove-booking' ) );
		}

		check_admin_referer( 'gather_grove_instructor_setup_' . $user_id );

		$base_url = InstructorSetupService::setup_url( $user_id, $token );

		$username  = sanitize_user( wp_unslash( $_POST['username'] ?? '' ), true );
		$first     = sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) );
		$last      = sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) );
		$password  = (string) wp_unslash( $_POST['password'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- password must not be altered
		$confirm   = (string) wp_unslash( $_POST['password_confirm'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- password must not be altered

		if ( $password !== $confirm ) {
			wp_safe_redirect( add_query_arg( 'err', rawurlencode( __( 'Passwords do not match.', 'gather-grove-booking' ) ), $base_url ) );
			exit;
		}

		$result = InstructorSetupService::complete(
			$user_id,
			$token,
			$username,
			$first,
			$last,
			'',
			$password
		);

		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'err', rawurlencode( $result->get_error_message() ), $base_url ) );
			exit;
		}

		// Sign the instructor in through WordPress's normal authentication
		// pipeline (so login/security plugins observe the event) using the
		// credentials they just chose — rather than setting the auth cookie
		// directly. They land on their dashboard without re-typing anything.
		$instructor = get_userdata( $user_id );
		if ( $instructor instanceof \WP_User ) {
			wp_signon(
				[
					'user_login'    => $instructor->user_login,
					'user_password' => $password,
					'remember'      => true,
				],
				is_ssl()
			);
		}

		$dashboard = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get(
			'general.instructor_dashboard_page_url',
			(string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.my_account_page_url', home_url( '/' ) )
		);

		wp_safe_redirect( $dashboard ?: home_url( '/' ) );
		exit;
	}
}
