<?php
/**
 * Interactive product tour (v0.7.71 / rule 136).
 *
 * Complement to the existing OnboardingNotice checklist — the notice tells
 * studios WHAT to set up; this tour shows them WHERE to find each part.
 * Lightweight 5-step tooltip walkthrough that highlights admin menu items
 * and links out to the relevant config pages.
 *
 * State machine:
 *   `pending`   — default. CTA visible on the OnboardingNotice.
 *   `completed` — admin walked through all steps. CTA hidden for them.
 *   `dismissed` — admin closed the tour midway. CTA hidden for them too;
 *                 can be relaunched from Settings → General.
 *
 * State is **per-user** via user meta (`gg_onboarding_tour_state`),
 * mirroring the OnboardingNotice's `gg_onboarding_dismissed` pattern. On
 * multi-admin sites every admin gets their own walkthrough so a new
 * collaborator joining later still sees the same first-run guidance the
 * studio owner saw. The restart link in Settings → General resets the
 * **current** admin's state only — never touches anyone else's.
 *
 * Refactored from installation-wide to per-user in v0.7.72-beta. The
 * legacy `gather_grove_general[onboarding_tour_state]` setting is left
 * in place harmlessly; nothing reads it anymore.
 *
 * Tour content (the step copy + target selectors) is defined in
 * gather-grove-onboarding.js — keeping it client-side avoids a
 * wp_localize_script payload, and tour steps are inert content that
 * doesn't need i18n more than the .pot scanner would catch from PHP.
 *
 * Tour steps point at admin menu items via stable wp-admin selectors
 * (`#toplevel_page_gg-dashboard` etc.). Step transitions navigate the
 * studio between admin pages; the JS re-resumes the tour on page load
 * by reading the `gg_tour_step` URL param.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

final class OnboardingTour {

	public const STATE_PENDING   = 'pending';
	public const STATE_COMPLETED = 'completed';
	public const STATE_DISMISSED = 'dismissed';

	private const ALLOWED_STATES = [
		self::STATE_PENDING,
		self::STATE_COMPLETED,
		self::STATE_DISMISSED,
	];

	// Per-user state key (v0.7.72). Mirrors the gg_onboarding_dismissed
	// user-meta pattern used by OnboardingNotice so both onboarding
	// surfaces store their per-admin state in the same shape.
	private const USER_META_KEY  = 'gather_grove_onboarding_tour_state';
	private const AJAX_ACTION    = 'gather_grove_admin_onboarding_tour';
	private const NONCE_ACTION   = 'gather_grove_onboarding_tour';

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ $this, 'handle_state_save' ] );
		add_action( 'admin_init', [ $this, 'handle_restart_link' ] );
	}

	/**
	 * Reads the current admin's tour state from user meta. Falls back
	 * to pending when the meta is empty (the natural "never been
	 * touched" state) or when the stored value is somehow not in the
	 * allowed list. Always returns a state for the *current* logged-in
	 * user — callers expecting the studio-owner's state on a
	 * background context should accept that they'll get the executing
	 * user's view.
	 */
	public static function get_state(): string {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return self::STATE_PENDING;
		}

		$state = (string) get_user_meta( $user_id, self::USER_META_KEY, true );

		return in_array( $state, self::ALLOWED_STATES, true ) ? $state : self::STATE_PENDING;
	}

	/**
	 * Writes a new state value for the current admin. Validates against
	 * the allowed list so malformed AJAX input can't smuggle arbitrary
	 * strings into user meta. Per-user — never touches other admins'
	 * state.
	 */
	public static function set_state( string $state ): void {
		if ( ! in_array( $state, self::ALLOWED_STATES, true ) ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		// Pending = the default; storing an empty / absent value keeps
		// new admins on the pending path naturally. Deleting on reset
		// also avoids accumulating "pending" meta rows for every user
		// who logs in once.
		if ( self::STATE_PENDING === $state ) {
			delete_user_meta( $user_id, self::USER_META_KEY );
			return;
		}
		update_user_meta( $user_id, self::USER_META_KEY, $state );
	}

	/**
	 * Convenience — returns true when the tour CTA should still be
	 * surfaced for the current admin (i.e., they haven't completed or
	 * dismissed it). Per-user, so different admins on the same site
	 * see the CTA independently.
	 */
	public static function should_show_cta(): bool {
		return self::STATE_PENDING === self::get_state();
	}

	/**
	 * AJAX handler for state saves. Accepted payload:
	 *   - state: 'completed' | 'dismissed' (pending isn't writable from
	 *     the client — only the restart link resets back to pending).
	 *   - nonce: standard nonce from the tour JS context.
	 *
	 * Returns the resolved state so the JS can confirm before hiding the
	 * tour UI.
	 */
	public function handle_state_save(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		$requested = isset( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
		// Only completed / dismissed accepted from the client. Pending is
		// the default + restart-only state.
		if ( ! in_array( $requested, [ self::STATE_COMPLETED, self::STATE_DISMISSED ], true ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Invalid tour state.', 'gather-grove-booking' ) ],
				400
			);
		}

		self::set_state( $requested );

		wp_send_json_success( [ 'state' => self::get_state() ] );
	}

	/**
	 * Handles the `?gg_restart_onboarding_tour=1` link from Settings →
	 * General. Verifies the nonce, resets the **current admin's** state
	 * back to pending (per-user — never touches other admins), and
	 * redirects to Dashboard with the tour auto-starting on arrival.
	 */
	public function handle_restart_link(): void {
		if ( empty( $_GET['gg_restart_onboarding_tour'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}

		self::set_state( self::STATE_PENDING );

		$redirect = add_query_arg(
			[
				'page'         => 'gg-booking-dashboard',
				'gg_tour_auto' => '1',
			],
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Builds the URL that the Settings → General "Run product tour"
	 * link points at. Single source so the URL stays consistent if the
	 * restart hook ever moves.
	 */
	public static function restart_url(): string {
		return wp_nonce_url(
			admin_url( 'admin.php?page=gg-booking-settings&gg_restart_onboarding_tour=1' ),
			self::NONCE_ACTION
		);
	}

	/**
	 * Renders the "Run product tour" CTA on Settings → General, mirroring
	 * the sibling OnboardingNotice::render_reset_link() layout so the two
	 * onboarding controls feel like a matched pair.
	 */
	public static function render_restart_link(): void {
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}
		?>
		<p style="margin:12px 0 20px;font-size:13px;">
			<a href="<?php echo esc_url( self::restart_url() ); ?>" class="button button-secondary">
				<?php esc_html_e( 'Run the product tour', 'gather-grove-booking' ); ?>
			</a>
			<span style="color:#646970;margin-left:8px;">
				<?php esc_html_e( 'Re-launches the 5-step interactive tour that highlights where the key controls live in wp-admin.', 'gather-grove-booking' ); ?>
			</span>
		</p>
		<?php
	}

	/**
	 * Returns the JS bootstrap config — passed to wp_localize_script so
	 * the tour engine has the AJAX URL, the nonce, and the initial
	 * state without needing a round-trip on load.
	 */
	public static function get_js_config(): array {
		return [
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'action'     => self::AJAX_ACTION,
			'nonce'      => wp_create_nonce( self::NONCE_ACTION ),
			'state'      => self::get_state(),
			'autoStart'  => isset( $_GET['gg_tour_auto'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['gg_tour_auto'] ) ),
			'restartUrl' => self::restart_url(),
		];
	}
}
