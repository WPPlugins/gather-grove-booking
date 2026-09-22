<?php
/**
 * Getting Started onboarding checklist.
 *
 * Dismissible admin notice shown on all Gather Grove screens that walks a
 * new studio owner through the five steps required to reach a working
 * booking page:
 *
 *   1. Studio Name & Timezone (inline editor — saves blogname + timezone_string)
 *   2. Create a Location
 *   3. Create a Class
 *   4. Connect Stripe
 *   5. Set up your studio pages
 *
 * Packages, taxonomies (Categories/Types/Levels), promo codes, waivers, and
 * the email/automations subsystem are surfaced separately as a "Configure
 * for launch" panel that appears once the five core steps are complete —
 * those are level-2 features, not blockers for a first booking.
 *
 * The notice auto-hides when all five steps are complete, and can be
 * dismissed permanently via the user meta flag 'gather_grove_onboarding_dismissed'.
 * Requires the gg_manage_settings capability — matches the Settings page.
 *
 * Studio owners can re-open the checklist via the "Show Getting Started
 * again" link rendered on the Settings → General tab. That sets a second
 * user meta flag ('gather_grove_onboarding_force_show') which overrides both the
 * dismissed flag AND the auto-hide-when-complete behaviour, so testers
 * and owners who have finished setup can still revisit the checklist.
 * Dismissing the notice clears both flags.
 *
 * Shares the is_gg_screen() screen-scoping logic with
 * StripeNotConfiguredNotice but uses user meta (not a transient) for
 * dismissal because this is a one-time welcome, not a recurring warning.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\StarterPageImporter;

final class OnboardingNotice {

	private const USER_META_KEY       = 'gather_grove_onboarding_dismissed';
	private const FORCE_SHOW_META_KEY = 'gather_grove_onboarding_force_show';
	private const NONCE_ACTION        = 'gather_grove_dismiss_onboarding';
	private const SHOW_NONCE_ACTION   = 'gather_grove_show_onboarding';
	private const SAVE_BASICS_ACTION  = 'gather_grove_save_studio_basics';

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init',   [ $this, 'handle_dismiss' ] );
		add_action( 'admin_init',   [ $this, 'handle_show' ] );
		add_action( 'wp_ajax_' . self::SAVE_BASICS_ACTION, [ $this, 'handle_save_basics' ] );
	}

	/**
	 * Renders the notice when the viewer is on a GG screen, has the
	 * required capability, has not dismissed it, and has at least one
	 * step left to complete.
	 */
	public function maybe_render(): void {
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}

		if ( ! $this->is_gg_screen() ) {
			return;
		}

		$user_id    = get_current_user_id();
		$force_show = $user_id > 0 && '1' === (string) get_user_meta( $user_id, self::FORCE_SHOW_META_KEY, true );

		// Dismissed — but force-show overrides so owners and testers can
		// revisit the checklist after the first run.
		if ( ! $force_show && $user_id > 0 && '1' === (string) get_user_meta( $user_id, self::USER_META_KEY, true ) ) {
			return;
		}

		$steps = $this->get_steps();

		// All done — auto-hide unless force-show is set.
		$remaining = array_filter( $steps, static fn( array $s ) => ! $s['done'] );
		if ( empty( $remaining ) && ! $force_show ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg( 'gather_grove_dismiss_onboarding', '1' ),
			self::NONCE_ACTION
		);

		$all_done          = empty( $remaining );
		$show_basics_form  = ! $steps[0]['done'];

		?>
		<div class="notice notice-info gg-booking-onboarding-notice">
			<?php if ( $all_done ) : ?>
				<strong style="font-size:15px;">
					<?php esc_html_e( '🌿 Gather Grove — setup complete', 'gather-grove-booking' ); ?>
				</strong>
				<p style="margin:8px 0 12px;color:#646970;">
					<?php esc_html_e( "You're all set. Dismiss this notice when you're done reviewing — it won't come back unless you open it from Settings → General.", 'gather-grove-booking' ); ?>
				</p>
			<?php else : ?>
				<strong style="font-size:15px;">
					<?php esc_html_e( "🌿 Welcome to Gather Grove — let's get you set up", 'gather-grove-booking' ); ?>
				</strong>
				<p style="margin:8px 0 12px;color:#646970;">
					<?php esc_html_e( 'Complete these steps to reach your first live booking page.', 'gather-grove-booking' ); ?>
				</p>
			<?php endif; ?>
			<ol style="margin:0;padding-left:20px;line-height:2;">
				<?php foreach ( $steps as $step ) : ?>
					<li>
						<?php if ( $step['done'] ) : ?>
							<span aria-hidden="true" style="color:#00a32a;font-weight:bold;">&#10003;</span>
							<s style="color:#646970;"><?php echo esc_html( $step['label'] ); ?></s>
						<?php else : ?>
							<span aria-hidden="true" style="color:#c3c4c7;">&#9675;</span>
							<a href="<?php echo esc_url( $step['url'] ); ?>"><?php echo esc_html( $step['label'] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>

			<?php if ( $show_basics_form ) : ?>
				<?php $this->render_studio_basics_form(); ?>
			<?php endif; ?>

			<?php if ( $all_done ) : ?>
				<?php $this->render_configure_for_launch(); ?>
			<?php endif; ?>

			<p style="margin:14px 0 0;">
				<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button button-secondary button-small">
					<?php esc_html_e( 'Hide this checklist', 'gather-grove-booking' ); ?>
				</a>
				<span style="color:#646970;font-size:12px;margin-left:8px;">
					<?php esc_html_e( "You can re-open it anytime from Settings → General.", 'gather-grove-booking' ); ?>
				</span>
			</p>
		</div>
		<?php
	}

	/**
	 * Renders the inline Studio Name + Timezone editor. Shown only while
	 * step 1 is incomplete. Saves both via the SAVE_BASICS_ACTION AJAX
	 * handler — page reloads on success so the checklist re-evaluates and
	 * the form vanishes once the step ticks over to done.
	 */
	private function render_studio_basics_form(): void {
		$current_name = (string) get_option( 'blogname', '' );
		$current_tz   = (string) get_option( 'timezone_string', '' );

		// WordPress falls back to gmt_offset when no IANA string is stored;
		// preserve that pre-selected option so the dropdown shows the user's
		// existing offset (e.g. "UTC-5") if they configured it that way.
		if ( '' === $current_tz ) {
			$gmt_offset = (string) get_option( 'gmt_offset', '' );
			if ( '' !== $gmt_offset && '0' !== $gmt_offset ) {
				$current_tz = 'UTC' . ( 0 <= (float) $gmt_offset ? '+' : '' ) . $gmt_offset;
			}
		}

		$nonce = wp_create_nonce( self::SAVE_BASICS_ACTION );

		?>
		<div id="gg-booking-onboarding-studio-basics" style="margin-top:14px;padding:14px 16px;background:#f6f7f7;border-radius:6px;border:1px solid #dcdcde;">
			<strong style="display:block;margin-bottom:10px;font-size:13px;">
				<?php esc_html_e( 'Studio basics', 'gather-grove-booking' ); ?>
			</strong>
			<div style="display:grid;grid-template-columns:140px 1fr;gap:10px 12px;align-items:center;max-width:560px;">
				<label for="gg-booking-ob-blogname" style="font-size:13px;">
					<?php esc_html_e( 'Studio name', 'gather-grove-booking' ); ?>
				</label>
				<input type="text" id="gg-booking-ob-blogname" class="regular-text" value="<?php echo esc_attr( $current_name ); ?>" style="margin:0;" />

				<label for="gg-booking-ob-timezone" style="font-size:13px;">
					<?php esc_html_e( 'Timezone', 'gather-grove-booking' ); ?>
				</label>
				<select id="gg-booking-ob-timezone" style="max-width:340px;">
					<?php echo wp_timezone_choice( $current_tz, get_user_locale() ); ?>
				</select>
			</div>
			<p style="margin:12px 0 0;display:flex;align-items:center;gap:10px;">
				<button type="button" id="gg-booking-ob-save-basics" class="button button-primary" data-nonce="<?php echo esc_attr( $nonce ); ?>">
					<?php esc_html_e( 'Save studio basics', 'gather-grove-booking' ); ?>
				</button>
				<span id="gg-booking-ob-feedback" style="font-size:13px;"></span>
			</p>
		</div>
		<?php
		$action_js        = self::SAVE_BASICS_ACTION;
		$saving_js        = __( 'Saving…', 'gather-grove-booking' );
		$saved_js         = __( 'Saved — refreshing…', 'gather-grove-booking' );
		$save_failed_js   = __( 'Save failed.', 'gather-grove-booking' );
		$network_error_js = __( 'Network error.', 'gather-grove-booking' );

		ob_start();
		?>
( function () {
	var btn = document.getElementById( 'gg-booking-ob-save-basics' );
	if ( ! btn ) return;
	var fb       = document.getElementById( 'gg-booking-ob-feedback' );
	var nameInp  = document.getElementById( 'gg-booking-ob-blogname' );
	var tzSel    = document.getElementById( 'gg-booking-ob-timezone' );
	var ajaxUrl  = ( window.ajaxurl ) || ( window.gatherGroveAdmin && window.gatherGroveAdmin.ajaxUrl );

	btn.addEventListener( 'click', function () {
		if ( ! ajaxUrl ) return;
		btn.disabled    = true;
		fb.textContent  = <?php echo wp_json_encode( $saving_js ); ?>;
		fb.style.color  = '#646970';

		var body = new URLSearchParams( {
			action:    <?php echo wp_json_encode( $action_js ); ?>,
			blogname:  nameInp.value,
			timezone:  tzSel.value,
			_wpnonce:  btn.getAttribute( 'data-nonce' ) || ''
		} );

		fetch( ajaxUrl, {
			method:      'POST',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body:        body.toString(),
			credentials: 'same-origin'
		} )
		.then( function ( r ) { return r.json(); } )
		.then( function ( d ) {
			if ( d && d.success ) {
				fb.textContent = <?php echo wp_json_encode( $saved_js ); ?>;
				fb.style.color = '#00a32a';
				setTimeout( function () { window.location.reload(); }, 500 );
			} else {
				btn.disabled   = false;
				fb.textContent = ( d && d.data && d.data.message ) || <?php echo wp_json_encode( $save_failed_js ); ?>;
				fb.style.color = '#d63638';
			}
		} )
		.catch( function () {
			btn.disabled   = false;
			fb.textContent = <?php echo wp_json_encode( $network_error_js ); ?>;
			fb.style.color = '#d63638';
		} );
	} );
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
		?>
		<?php
	}

	/**
	 * Renders the "Configure for launch" card grid that appears once the
	 * five core steps are complete. Each card surfaces an optional next-
	 * step area (packages, taxonomies, promo codes, waivers, automations,
	 * email styling) with a one-line rationale and a deep link.
	 */
	private function render_configure_for_launch(): void {
		$cards = [
			[
				'title' => __( 'Packages & memberships', 'gather-grove-booking' ),
				'desc'  => __( 'Sell drop-in passes, class packs, and recurring memberships so clients can buy ahead.', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit.php?post_type=ggrove_package' ),
				'cta'   => __( 'Manage packages', 'gather-grove-booking' ),
			],
			[
				'title' => __( 'Class categories', 'gather-grove-booking' ),
				'desc'  => __( 'Group classes by program (e.g. Yoga, Pilates) so clients can filter the schedule.', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit-tags.php?taxonomy=ggrove_class_category&post_type=ggrove_class' ),
				'cta'   => __( 'Add categories', 'gather-grove-booking' ),
			],
			[
				'title' => __( 'Class types', 'gather-grove-booking' ),
				'desc'  => __( 'Tag class formats (e.g. Vinyasa, Reformer) so clients can browse by style.', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit-tags.php?taxonomy=ggrove_class_type&post_type=ggrove_class' ),
				'cta'   => __( 'Add types', 'gather-grove-booking' ),
			],
			[
				'title' => __( 'Class levels', 'gather-grove-booking' ),
				'desc'  => __( 'Specify difficulty (Beginner, All Levels, Advanced) so clients self-select.', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit-tags.php?taxonomy=ggrove_class_level&post_type=ggrove_class' ),
				'cta'   => __( 'Add levels', 'gather-grove-booking' ),
			],
			[
				'title' => __( 'Promo codes', 'gather-grove-booking' ),
				'desc'  => __( 'Run discounts, comp codes, and limited-time campaigns.', 'gather-grove-booking' ),
				'url'   => admin_url( 'admin.php?page=gg-booking-promo-codes' ),
				'cta'   => __( 'Create a code', 'gather-grove-booking' ),
			],
			[
				'title' => __( 'Waivers', 'gather-grove-booking' ),
				'desc'  => __( 'Require digital signatures before clients can book risk-related classes.', 'gather-grove-booking' ),
				'url'   => admin_url( 'edit.php?post_type=ggrove_waiver' ),
				'cta'   => __( 'Add a waiver', 'gather-grove-booking' ),
			],
			[
				'title' => __( 'Email design & templates', 'gather-grove-booking' ),
				'desc'  => __( 'Customize the look, tone, and content of every automated email.', 'gather-grove-booking' ),
				'url'   => admin_url( 'admin.php?page=gg-booking-settings&tab=email' ),
				'cta'   => __( 'Open email settings', 'gather-grove-booking' ),
			],
			[
				'title' => __( 'Automations', 'gather-grove-booking' ),
				'desc'  => __( 'Send reminders, follow-ups, milestones, and win-back emails on autopilot.', 'gather-grove-booking' ),
				'url'   => admin_url( 'admin.php?page=gg-booking-settings&tab=email' ),
				'cta'   => __( 'Configure automations', 'gather-grove-booking' ),
			],
		];

		?>
		<div class="gg-booking-configure-launch">
			<strong style="display:block;margin-bottom:6px;font-size:14px;">
				<?php esc_html_e( 'Configure for launch', 'gather-grove-booking' ); ?>
			</strong>
			<p style="margin:0 0 14px;color:#646970;font-size:13px;">
				<?php esc_html_e( "Optional next steps that round out your studio. Skip anything you don't need yet.", 'gather-grove-booking' ); ?>
			</p>
			<div style="display:grid;grid-template-columns:repeat( auto-fit, minmax( 260px, 1fr ) );gap:12px;">
				<?php foreach ( $cards as $card ) : ?>
					<div style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px;display:flex;flex-direction:column;">
						<strong style="display:block;margin-bottom:6px;font-size:13px;color:#1d2327;">
							<?php echo esc_html( $card['title'] ); ?>
						</strong>
						<p style="margin:0 0 12px;color:#646970;font-size:12px;line-height:1.5;flex:1;">
							<?php echo esc_html( $card['desc'] ); ?>
						</p>
						<p style="margin:0;">
							<a href="<?php echo esc_url( $card['url'] ); ?>" class="button button-secondary" style="font-size:12px;">
								<?php echo esc_html( $card['cta'] ); ?>
							</a>
						</p>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Handles the dismiss action — sets a per-user meta flag and clears
	 * any force-show override so dismissing the re-shown notice goes back
	 * to hidden as expected.
	 */
	public function handle_dismiss(): void {
		if ( empty( $_GET['gather_grove_dismiss_onboarding'] ) ) {
			return;
		}

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::USER_META_KEY, '1' );
			delete_user_meta( $user_id, self::FORCE_SHOW_META_KEY );
		}

		$redirect = remove_query_arg( [ 'gather_grove_dismiss_onboarding', '_wpnonce' ] );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handles the "show again" action — clears the dismissed flag and
	 * sets the force-show flag so the notice renders on the next page
	 * even if all five steps are already complete.
	 */
	public function handle_show(): void {
		if ( empty( $_GET['gather_grove_show_onboarding'] ) ) {
			return;
		}

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}

		check_admin_referer( self::SHOW_NONCE_ACTION );

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			delete_user_meta( $user_id, self::USER_META_KEY );
			update_user_meta( $user_id, self::FORCE_SHOW_META_KEY, '1' );
		}

		$redirect = remove_query_arg( [ 'gather_grove_show_onboarding', '_wpnonce' ] );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Saves studio name (blogname) and timezone via AJAX. Accepts both
	 * IANA names ("America/New_York") and the manual UTC offsets that
	 * wp_timezone_choice() emits ("UTC-5"), mirroring core's General
	 * Settings logic so timezone_string and gmt_offset stay mutually
	 * exclusive.
	 */
	public function handle_save_basics(): void {
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		check_ajax_referer( self::SAVE_BASICS_ACTION );

		$name = isset( $_POST['blogname'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['blogname'] ) ) : '';
		$tz   = isset( $_POST['timezone'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['timezone'] ) ) : '';

		if ( '' === $name ) {
			wp_send_json_error( [ 'message' => __( 'Studio name is required.', 'gather-grove-booking' ) ], 400 );
		}

		if ( '' === $tz ) {
			wp_send_json_error( [ 'message' => __( 'Please choose a timezone.', 'gather-grove-booking' ) ], 400 );
		}

		// IANA name (e.g. America/New_York) — set string, clear offset.
		if ( in_array( $tz, timezone_identifiers_list(), true ) ) {
			update_option( 'blogname',        $name );
			update_option( 'timezone_string', $tz );
			update_option( 'gmt_offset',      0 );
			wp_send_json_success();
		}

		// Manual offset (e.g. "UTC-5", "UTC+5.5", "UTC") — set offset, clear string.
		if ( 'UTC' === $tz || preg_match( '/^UTC([+-]?\d+(\.\d+)?)$/', $tz, $m ) ) {
			$offset = isset( $m[1] ) ? (float) $m[1] : 0.0;
			update_option( 'blogname',        $name );
			update_option( 'timezone_string', '' );
			update_option( 'gmt_offset',      $offset );
			wp_send_json_success();
		}

		wp_send_json_error( [ 'message' => __( 'Invalid timezone.', 'gather-grove-booking' ) ], 400 );
	}

	/**
	 * Renders a small "Show Getting Started again" link for placement on
	 * the Settings → General tab. Public so SettingsPage can call it.
	 * Outputs nothing if the viewer lacks the required capability.
	 */
	public static function render_reset_link(): void {
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}

		$user_id    = get_current_user_id();
		$force_show = $user_id > 0 && '1' === (string) get_user_meta( $user_id, self::FORCE_SHOW_META_KEY, true );
		$base       = admin_url( 'admin.php?page=gg-booking-settings&tab=general' );

		// Toggle: when the checklist is currently force-shown, this button
		// HIDES it again (so there's an obvious off-switch right where the
		// studio turned it on); otherwise it shows it.
		if ( $force_show ) {
			$url   = wp_nonce_url( add_query_arg( 'gather_grove_dismiss_onboarding', '1', $base ), self::NONCE_ACTION );
			$label = __( 'Hide Getting Started checklist', 'gather-grove-booking' );
			$note  = __( 'Hides the welcome notice again.', 'gather-grove-booking' );
		} else {
			$url   = wp_nonce_url( add_query_arg( 'gather_grove_show_onboarding', '1', $base ), self::SHOW_NONCE_ACTION );
			$label = __( 'Show Getting Started checklist', 'gather-grove-booking' );
			$note  = __( 'Re-opens the five-step welcome notice on every Gather Grove admin page.', 'gather-grove-booking' );
		}

		?>
		<p style="margin:12px 0 20px;font-size:13px;">
			<a href="<?php echo esc_url( $url ); ?>" class="button button-secondary">
				<?php echo esc_html( $label ); ?>
			</a>
			<span style="color:#646970;margin-left:8px;">
				<?php echo esc_html( $note ); ?>
			</span>
		</p>
		<?php
	}

	/**
	 * Builds the five-step checklist with live completion status.
	 *
	 * @return array<int, array{label:string, done:bool, url:string}>
	 */
	private function get_steps(): array {
		$settings_url = admin_url( 'admin.php?page=gg-booking-settings' );

		return [
			[
				'label' => __( 'Studio name & timezone', 'gather-grove-booking' ),
				'done'  => $this->is_studio_basics_set(),
				// Anchor jumps to the inline form rendered below the OL.
				'url'   => '#gg-booking-onboarding-studio-basics',
			],
			[
				'label' => __( 'Create a Location', 'gather-grove-booking' ),
				'done'  => $this->has_published_post( 'ggrove_location' ),
				'url'   => admin_url( 'post-new.php?post_type=ggrove_location' ),
			],
			[
				'label' => __( 'Create a Class', 'gather-grove-booking' ),
				'done'  => $this->has_published_post( 'ggrove_class' ),
				'url'   => admin_url( 'post-new.php?post_type=ggrove_class' ),
			],
			[
				'label' => __( 'Connect Stripe', 'gather-grove-booking' ),
				'done'  => '' !== (string) SettingsManager::get( 'payments.stripe_secret_key', '' ),
				'url'   => add_query_arg( 'tab', 'payments', $settings_url ),
			],
			[
				'label' => __( 'Set up your studio pages', 'gather-grove-booking' ),
				'done'  => $this->all_core_page_urls_set(),
				'url'   => admin_url( 'admin.php?page=gg-booking-dashboard' ),
			],
		];
	}

	/**
	 * True when the studio has set both a non-default site title and an
	 * explicit timezone (either an IANA string or a non-zero gmt_offset).
	 * Sites installed before plugin activation that already configured
	 * these in WP General Settings auto-pass.
	 */
	private function is_studio_basics_set(): bool {
		$blog_name = trim( (string) get_option( 'blogname', '' ) );
		if ( '' === $blog_name ) {
			return false;
		}

		// "Just another WordPress site" is the canonical fresh-install
		// tagline, but blogname's own default is whatever the installer
		// chose — usually the site title prompt. Treat empty as the only
		// hard fail; any non-empty title counts as a deliberate choice.

		$tz_string = (string) get_option( 'timezone_string', '' );
		if ( '' !== $tz_string ) {
			return true;
		}

		// gmt_offset alone counts as "set" only when the studio explicitly
		// picked a non-zero offset (zero == default UTC == not configured).
		$gmt_offset = (string) get_option( 'gmt_offset', '' );
		return '' !== $gmt_offset && '0' !== $gmt_offset && 0.0 !== (float) $gmt_offset;
	}

	/**
	 * True when all five core studio-page URLs are populated AND each one
	 * resolves to a currently-published WP page. The Login URL is excluded
	 * because it is an optional override — the frontend falls back to
	 * wp-login.php when empty. Login presence alone shouldn't unblock the
	 * checklist. Verifying live-page existence (not just URL presence)
	 * means deleting a page re-opens this step so the studio can re-run
	 * the importer from the Dashboard card.
	 */
	private function all_core_page_urls_set(): bool {
		$keys = [
			'general.booking_page_url',
			'general.schedule_page_url',
			'general.my_account_page_url',
			'general.instructor_dashboard_page_url',
			'general.memberships_page_url',
		];

		foreach ( $keys as $k ) {
			$url = (string) SettingsManager::get( $k, '' );
			if ( ! StarterPageImporter::url_points_to_published_page( $url ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * True when at least one published post of the given type exists.
	 */
	private function has_published_post( string $post_type ): bool {
		$existing = get_posts( [
			'post_type'        => $post_type,
			'post_status'      => 'publish',
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		] );

		return ! empty( $existing );
	}

	/**
	 * Returns true when the current screen belongs to Gather Grove.
	 * Mirrors StripeNotConfiguredNotice::is_gg_screen() so the notice
	 * appears in the same places.
	 */
	private function is_gg_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		$screen_id  = (string) ( $screen->id ?? '' );
		$post_type  = (string) ( $screen->post_type ?? '' );
		$gg_screens = [ 'gg-booking-dashboard', 'gg-booking-sessions', 'gg-booking-bookings', 'gg-booking-clients', 'gg-booking-settings', 'gg-booking-attendance', 'gg-booking-reports', 'gg-booking-invoices', 'gg-booking-promo-codes' ];

		if ( false !== strpos( $screen_id, 'gather-grove-booking' ) ) {
			return true;
		}

		foreach ( $gg_screens as $slug ) {
			if ( false !== strpos( $screen_id, $slug ) ) {
				return true;
			}
		}

		return in_array( $post_type, [ 'ggrove_class', 'ggrove_instructor', 'ggrove_location', 'ggrove_package', 'ggrove_waiver' ], true );
	}
}
