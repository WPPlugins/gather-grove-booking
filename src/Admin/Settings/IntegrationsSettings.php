<?php
/**
 * Registers the Integrations settings section and fields.
 *
 * Settings are stored under the 'gather_grove_integrations' option (an array),
 * which maps to SettingsManager keys: integrations.zoom_enabled,
 * integrations.zoom_account_id, integrations.zoom_client_id,
 * integrations.zoom_client_secret, integrations.zoom_default_host_email,
 * integrations.zoom_fetch_recordings.
 *
 * Zoom uses a per-studio Server-to-Server OAuth app: the studio creates the
 * app in its own Zoom Marketplace account (no app review needed) and pastes
 * the three credentials here. The plugin mints short-lived access tokens via
 * the account_credentials grant — no user-facing OAuth dance, no central
 * broker; the meetings live in the studio's own Zoom account.
 *
 * This class must be instantiated and init() called inside an admin context
 * (see Admin.php). Secrets follow the PaymentSettings posture: password-type
 * input, preserve-on-empty so the value is never re-echoed into page source.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

defined( 'ABSPATH' ) || exit;

final class IntegrationsSettings {

	private const OPTION_NAME = 'gather_grove_integrations';
	private const PAGE_SLUG   = 'gg-booking-settings-integrations';
	private const SECTION_ID  = 'gg_integrations_zoom';

	/**
	 * Registers settings sections and fields with the WordPress Settings API.
	 */
	public function init(): void {
		add_action( 'admin_init', [ $this, 'register' ] );
	}

	/**
	 * Registers the option, section, and individual fields.
	 */
	public function register(): void {
		register_setting(
			self::OPTION_NAME,
			self::OPTION_NAME,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_options' ],
				'default'           => [],
			]
		);

		add_settings_section(
			self::SECTION_ID,
			esc_html__( 'Zoom Meetings', 'gather-grove-booking' ),
			[ $this, 'render_section_description' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'zoom_enabled',
			esc_html__( 'Enable Zoom Meetings', 'gather-grove-booking' ),
			[ $this, 'render_enabled_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'zoom_account_id',
			esc_html__( 'Zoom Account ID', 'gather-grove-booking' ),
			[ $this, 'render_account_id_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'zoom_client_id',
			esc_html__( 'Zoom Client ID', 'gather-grove-booking' ),
			[ $this, 'render_client_id_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'zoom_client_secret',
			esc_html__( 'Zoom Client Secret', 'gather-grove-booking' ),
			[ $this, 'render_client_secret_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'zoom_fetch_recordings',
			esc_html__( 'Cloud recordings', 'gather-grove-booking' ),
			[ $this, 'render_fetch_recordings_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'zoom_default_host_email',
			esc_html__( 'Default Host Email', 'gather-grove-booking' ),
			[ $this, 'render_default_host_email_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);
	}

	// ---------------------------------------------------------------------------
	// Section description
	// ---------------------------------------------------------------------------

	/**
	 * Renders connection status plus S2S-app setup guidance beneath the
	 * Zoom section heading.
	 */
	public function render_section_description(): void {
		$options      = $this->get_options();
		$is_connected = ! empty( $options['zoom_enabled'] )
			&& ! empty( $options['zoom_account_id'] )
			&& ! empty( $options['zoom_client_id'] )
			&& ! empty( $options['zoom_client_secret'] );

		$status_color = $is_connected ? '#166534' : '#92400e';
		$status_bg    = $is_connected ? '#dcfce7' : '#fef3c7';
		$status_icon  = $is_connected ? '&#10003;' : '!';
		$status_text  = $is_connected
			? __( 'Zoom is configured. Meetings are created automatically for bookings at virtual locations.', 'gather-grove-booking' )
			: __( 'Zoom is not configured. Virtual bookings fall back to each location\'s default meeting URL.', 'gather-grove-booking' );

		printf(
			'<div style="display:flex;align-items:center;gap:10px;padding:12px 16px;background:%s;border-radius:6px;margin-bottom:16px;">
				<span style="font-size:16px;font-weight:700;color:%s;">%s</span>
				<span style="color:%s;font-size:13px;">%s</span>
			</div>',
			esc_attr( $status_bg ),
			esc_attr( $status_color ),
			wp_kses_post( $status_icon ),
			esc_attr( $status_color ),
			esc_html( $status_text )
		);

		echo '<p style="margin-bottom:6px;">';
		printf(
			wp_kses(
				/* translators: %s: Zoom App Marketplace URL */
				__( 'Create a <strong>Server-to-Server OAuth</strong> app in the <a href="%s" target="_blank" rel="noopener">Zoom App Marketplace</a> (Develop &rarr; Build App &rarr; Server-to-Server OAuth), then copy the Account ID, Client ID, and Client Secret below. The app stays private to your own Zoom account — no app review is required.', 'gather-grove-booking' ),
				[
					'a'      => [ 'href' => [], 'target' => [], 'rel' => [] ],
					'strong' => [],
				]
			),
			'https://marketplace.zoom.us/'
		);
		echo '</p>';

		echo '<p style="margin-bottom:0;">';
		printf(
			wp_kses(
				/* translators: %1$s, %2$s, %3$s: Zoom OAuth scope names */
				__( 'On the app\'s Scopes tab, add %1$s, %2$s, and %3$s (or their granular v2 equivalents, e.g. <code>meeting:write:meeting:admin</code>), then activate the app.', 'gather-grove-booking' ),
				[ 'code' => [] ]
			),
			'<code>meeting:write:admin</code>',
			'<code>meeting:read:admin</code>',
			'<code>user:read:admin</code>'
		);
		echo '</p>';
	}

	// ---------------------------------------------------------------------------
	// Field renderers
	// ---------------------------------------------------------------------------

	/**
	 * Renders the master enable checkbox.
	 */
	public function render_enabled_field(): void {
		$options = $this->get_options();
		$enabled = ! empty( $options['zoom_enabled'] );

		printf(
			'<label><input type="hidden" name="%1$s" value="0" />
			<input type="checkbox" id="gg_zoom_enabled" name="%1$s" value="1"%2$s /> %3$s</label>',
			esc_attr( self::OPTION_NAME . '[zoom_enabled]' ),
			checked( $enabled, true, false ),
			esc_html__( 'Automatically create a Zoom meeting when a booking at a virtual location is confirmed.', 'gather-grove-booking' )
		);

		echo '<p class="description">'
			. esc_html__( 'The meeting join link is written to the session, so confirmation emails, reminders, and the client dashboard "Join Online" button all pick it up automatically.', 'gather-grove-booking' )
			. '</p>';
	}

	/**
	 * Renders the cloud-recordings checkbox (off by default).
	 */
	public function render_fetch_recordings_field(): void {
		$options = $this->get_options();
		$on      = ! empty( $options['zoom_fetch_recordings'] );

		printf(
			'<label><input type="hidden" name="%1$s" value="0" />
			<input type="checkbox" id="gg_zoom_fetch_recordings" name="%1$s" value="1"%2$s /> %3$s</label>',
			esc_attr( self::OPTION_NAME . '[zoom_fetch_recordings]' ),
			checked( $on, true, false ),
			esc_html__( 'Add the Zoom cloud recording to the session after it ends.', 'gather-grove-booking' )
		);

		echo '<p class="description">'
			. wp_kses(
				sprintf(
					/* translators: %1$s, %2$s: Zoom OAuth scope names */
					__( 'For sessions whose meeting Booking created and the host recorded to the cloud. The recording link appears in a linked live course lesson, for the people your recording settings allow, and never replaces a link you added yourself. Booking checks for a day after the session, because Zoom takes a while to process recordings. Needs the %1$s scope on your Zoom app (on newer apps, %2$s).', 'gather-grove-booking' ),
					'<code>recording:read:admin</code>',
					'<code>cloud_recording:read:list_recording_files:admin</code>'
				),
				[ 'code' => [] ]
			)
			. '</p>';
	}

	/**
	 * Renders the Zoom Account ID text input.
	 */
	public function render_account_id_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['zoom_account_id'] ?? '' );

		printf(
			'<input type="text" id="gg_zoom_account_id" name="%s" value="%s" class="regular-text" autocomplete="off" />',
			esc_attr( self::OPTION_NAME . '[zoom_account_id]' ),
			esc_attr( $value )
		);

		echo '<p class="description">'
			. esc_html__( 'From your Server-to-Server OAuth app\'s App Credentials page.', 'gather-grove-booking' )
			. '</p>';
	}

	/**
	 * Renders the Zoom Client ID text input.
	 */
	public function render_client_id_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['zoom_client_id'] ?? '' );

		printf(
			'<input type="text" id="gg_zoom_client_id" name="%s" value="%s" class="regular-text" autocomplete="off" />',
			esc_attr( self::OPTION_NAME . '[zoom_client_id]' ),
			esc_attr( $value )
		);
	}

	/**
	 * Renders the Zoom Client Secret password input.
	 *
	 * Matches the Stripe secret-key posture in PaymentSettings (audit B17):
	 * value="" always, with a placeholder saying a secret is on file. The
	 * sanitiser keeps the stored secret when the field comes back empty, so
	 * it never has to round-trip through the DOM. Before 1.272.1 the saved
	 * secret was printed into the field's value, readable in page source.
	 */
	public function render_client_secret_field(): void {
		$options = $this->get_options();
		$saved   = ! empty( $options['zoom_client_secret'] );

		printf(
			'<input type="password" id="gg_zoom_client_secret" name="%s" value="" placeholder="%s" class="regular-text" autocomplete="new-password" />',
			esc_attr( self::OPTION_NAME . '[zoom_client_secret]' ),
			esc_attr( $saved ? __( '•••••••• saved — enter a new secret to replace it', 'gather-grove-booking' ) : '' )
		);

		echo '<p class="description">'
			. esc_html__( 'Your Zoom app\'s Client Secret. Never share this.', 'gather-grove-booking' )
			. '</p>';
	}

	/**
	 * Renders the default host email input.
	 */
	public function render_default_host_email_field(): void {
		$options = $this->get_options();
		$value   = sanitize_email( $options['zoom_default_host_email'] ?? '' );

		printf(
			'<input type="email" id="gg_zoom_default_host_email" name="%s" value="%s" class="regular-text" autocomplete="off" />',
			esc_attr( self::OPTION_NAME . '[zoom_default_host_email]' ),
			esc_attr( $value )
		);

		echo '<p class="description">'
			. esc_html__( 'The Zoom user meetings are created under when an instructor has no Zoom host email of their own. Required — server-to-server apps must name an explicit host user, and the address must belong to a user on your Zoom account. Set a per-instructor host email on the instructor\'s edit screen.', 'gather-grove-booking' )
			. '</p>';
	}

	// ---------------------------------------------------------------------------
	// Sanitization
	// ---------------------------------------------------------------------------

	/**
	 * Sanitizes the entire integrations option array before it is persisted.
	 *
	 * Called by WordPress Settings API before update_option().
	 *
	 * @param mixed $input  Raw $_POST value for the option.
	 *
	 * @return array<string, mixed>
	 */
	public function sanitize_options( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$existing = $this->get_options();

		return [
			'zoom_enabled'            => ! empty( $input['zoom_enabled'] ) ? 1 : 0,
			'zoom_account_id'         => sanitize_text_field( $input['zoom_account_id'] ?? '' ),
			'zoom_client_id'          => sanitize_text_field( $input['zoom_client_id'] ?? '' ),
			// If the submitted field is empty (browser masked), preserve the existing value.
			'zoom_client_secret'      => '' !== ( $input['zoom_client_secret'] ?? '' )
				? sanitize_text_field( $input['zoom_client_secret'] )
				: ( $existing['zoom_client_secret'] ?? '' ),
			'zoom_default_host_email' => sanitize_email( $input['zoom_default_host_email'] ?? '' ),
			'zoom_fetch_recordings'   => ! empty( $input['zoom_fetch_recordings'] ) ? 1 : 0,
		];
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Returns the raw integrations option array.
	 *
	 * @return array<string, mixed>
	 */
	private function get_options(): array {
		$stored = get_option( self::OPTION_NAME, [] );
		return is_array( $stored ) ? $stored : [];
	}
}
