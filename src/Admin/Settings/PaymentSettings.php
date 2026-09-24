<?php
/**
 * Registers the Payment settings section and fields.
 *
 * Settings are stored under the 'gather_grove_payments' option (an array),
 * which maps to SettingsManager keys: payments.stripe_publishable_key,
 * payments.stripe_secret_key, payments.stripe_webhook_secret,
 * payments.active_gateway.
 *
 * This class must be instantiated and init() called inside an admin context
 * (see Admin.php).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

defined( 'ABSPATH' ) || exit;

final class PaymentSettings {

	private const OPTION_NAME = 'gather_grove_payments';
	private const PAGE_SLUG   = 'gg-booking-settings-payments';
	private const SECTION_ID  = 'gg_payments_stripe';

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
			esc_html__( 'Stripe', 'gather-grove-booking' ),
			[ $this, 'render_section_description' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'active_gateway',
			esc_html__( 'Payment Gateway', 'gather-grove-booking' ),
			[ $this, 'render_active_gateway_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'stripe_publishable_key',
			esc_html__( 'Stripe Publishable Key', 'gather-grove-booking' ),
			[ $this, 'render_publishable_key_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'stripe_secret_key',
			esc_html__( 'Stripe Secret Key', 'gather-grove-booking' ),
			[ $this, 'render_secret_key_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'stripe_webhook_secret',
			esc_html__( 'Stripe Webhook Secret', 'gather-grove-booking' ),
			[ $this, 'render_webhook_secret_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'bank_payments_enabled',
			esc_html__( 'Bank Payments (ACH)', 'gather-grove-booking' ),
			[ $this, 'render_bank_payments_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

	}

	// ---------------------------------------------------------------------------
	// Section description
	// ---------------------------------------------------------------------------

	/**
	 * Renders connection status and a getting-started link beneath the Stripe section heading.
	 */
	public function render_section_description(): void {
		$is_connected = ( new \GatherGrove\Booking\Payments\Gateways\StripeGateway() )->is_available();

		$status_color = $is_connected ? '#166534' : '#92400e';
		$status_bg    = $is_connected ? '#dcfce7' : '#fef3c7';
		$status_icon  = $is_connected ? '&#10003;' : '!';
		$status_text  = $is_connected
			? __( 'Stripe is connected and ready to accept payments.', 'gather-grove-booking' )
			: __( 'Stripe is not configured. Booking payments are disabled until keys are saved.', 'gather-grove-booking' );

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

		echo '<p style="margin-bottom:0;">';
		printf(
			wp_kses(
				/* translators: %s: Stripe dashboard URL */
				__( 'Find your API keys in the <a href="%s" target="_blank" rel="noopener">Stripe Dashboard &rarr; Developers &rarr; API keys</a>.', 'gather-grove-booking' ),
				[ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ]
			),
			'https://dashboard.stripe.com/apikeys'
		);
		echo '</p>';
	}

	// ---------------------------------------------------------------------------
	// Field renderers
	// ---------------------------------------------------------------------------

	/**
	 * Renders the active gateway select field.
	 */
	public function render_active_gateway_field(): void {
		$options        = $this->get_options();
		$active_gateway = sanitize_key( $options['active_gateway'] ?? 'stripe' );

		$gateways = [
			'stripe' => esc_html__( 'Stripe', 'gather-grove-booking' ),
		];

		echo '<select id="gg_active_gateway" name="' . esc_attr( self::OPTION_NAME . '[active_gateway]' ) . '">';

		foreach ( $gateways as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $active_gateway, $value, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
	}

	/**
	 * Renders the Stripe publishable key text input.
	 */
	public function render_publishable_key_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['stripe_publishable_key'] ?? '' );

		printf(
			'<input type="text" id="gg_stripe_publishable_key" name="%s" value="%s" class="regular-text" autocomplete="off" />',
			esc_attr( self::OPTION_NAME . '[stripe_publishable_key]' ),
			esc_attr( $value )
		);

		echo '<p class="description">'
			. esc_html__( 'Your Stripe publishable key (pk_test_... or pk_live_...).', 'gather-grove-booking' )
			. '</p>';

		if ( str_starts_with( $value, 'pk_test_' ) ) {
			echo '<p style="margin-top:6px;">
				<span style="display:inline-block;background:#fef3c7;color:#92400e;font-size:11px;font-weight:600;padding:2px 8px;border-radius:10px;">'
				. esc_html__( 'TEST MODE — switch to live keys before going live', 'gather-grove-booking' )
				. '</span>
			</p>';
		}

		echo '<p id="gg-booking-stripe-save-nudge" style="display:none;margin-top:8px;'
			. 'padding:7px 12px;background:#fffbeb;border:1px solid #fcd34d;'
			. 'border-radius:4px;font-size:12px;color:#92400e;max-width:480px;">'
			. esc_html__( 'Save your keys first — the auto-connect button will appear after saving.', 'gather-grove-booking' )
			. '</p>';
	}

	/**
	 * Renders the Stripe secret key password input.
	 *
	 * Uses type="password" so the value is masked in the browser.
	 * The key is never echoed in logs or visible source.
	 */
	public function render_secret_key_field(): void {
		$options = $this->get_options();
		// Show a placeholder when a key is already saved so the value is never
		// re-echoed into the page source.
		$saved   = ! empty( $options['stripe_secret_key'] );

		// value="" always (audit B17): the sanitiser keeps the stored key when
		// the submitted field is empty, so the live sk_… never has to round-trip
		// through the DOM where view-source or any extension could read it.
		printf(
			'<input type="password" id="gg_stripe_secret_key" name="%s" value="" placeholder="%s" class="regular-text" autocomplete="new-password" />',
			esc_attr( self::OPTION_NAME . '[stripe_secret_key]' ),
			esc_attr( $saved ? __( '•••••••• saved — enter a new key to replace it', 'gather-grove-booking' ) : '' )
		);

		echo '<p class="description">'
			. esc_html__( 'Your Stripe secret key. Never share this.', 'gather-grove-booking' )
			. '</p>';
	}

	/**
	 * Renders the Stripe webhook signing secret password input.
	 */
	/**
	 * Whether members may save a US bank account for automatic payments.
	 *
	 * This is a declaration, not a detection. Stripe decides whether the
	 * account can actually take ACH, and asking it costs an API call on a
	 * screen that renders constantly — so the studio tells us once, after
	 * turning ACH on at Stripe's end. Left off, nothing about the member
	 * portal changes, which is the point: a studio that never enables ACH
	 * should not be able to tell this feature shipped.
	 */
	public function render_bank_payments_field(): void {
		$options = $this->get_options();
		$enabled = ! empty( $options['bank_payments_enabled'] );

		printf(
			'<label><input type="checkbox" id="gg_bank_payments_enabled" name="%s" value="1" %s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[bank_payments_enabled]' ),
			checked( $enabled, true, false ),
			esc_html__( 'Let members save a bank account for automatic payments', 'gather-grove-booking' )
		);

		echo '<p class="description">'
			. esc_html__( 'Turn this on only after enabling ACH Direct Debit in your Stripe dashboard — Stripe will refuse to save a bank account otherwise. Bank transfers cost far less than cards on larger amounts, so members who switch save you money on every payment.', 'gather-grove-booking' )
			. '</p>';

		echo '<p class="description">'
			. esc_html__( 'Members who connect through their online banking are ready immediately. Members who type their account numbers by hand are verified by two small deposits, which take one to two business days — Stripe emails them directly to finish that.', 'gather-grove-booking' )
			. '</p>';
	}

	public function render_webhook_secret_field(): void {
		$options = $this->get_options();
		$saved   = ! empty( $options['stripe_webhook_secret'] );

		printf(
			'<input type="password" id="gg_stripe_webhook_secret" name="%s" value="" placeholder="%s" class="regular-text" autocomplete="new-password" />',
			esc_attr( self::OPTION_NAME . '[stripe_webhook_secret]' ),
			esc_attr( $saved ? __( '•••••••• saved — enter a new secret to replace it', 'gather-grove-booking' ) : '' )
		);

		echo '<p class="description">'
			. esc_html__( 'Your Stripe webhook signing secret (whsec_...).', 'gather-grove-booking' )
			. '</p>';

		printf(
			'<p class="description">' .
			/* translators: %s: webhook endpoint URL */
			esc_html__( 'Webhook endpoint URL: %s', 'gather-grove-booking' ) .
			'</p>',
			'<code>' . esc_html( rest_url( 'gather-grove/booking/v1/webhooks/stripe' ) ) . '</code>'
		);

		$is_available = ( new \GatherGrove\Booking\Payments\Gateways\StripeGateway() )->is_available();
		if ( $is_available ) :
			$nonce = wp_create_nonce( 'gather_grove_stripe_connect_webhook' );
			?>
			<div id="gg-booking-stripe-webhook-connect-wrap" style="margin-top:12px;">
				<button
					type="button"
					id="gg-booking-stripe-connect-webhook-btn"
					class="button button-secondary"
					data-nonce="<?php echo esc_attr( $nonce ); ?>"
				>
					<?php esc_html_e( 'Connect Webhook Automatically', 'gather-grove-booking' ); ?>
				</button>
				<span id="gg-booking-stripe-webhook-connect-feedback"
					style="margin-left:10px;font-size:13px;display:none;"></span>
			</div>
			<?php
		endif;

		$options    = get_option( 'gather_grove_payments', [] );
		$has_secret = ! empty( $options['stripe_webhook_secret'] ?? '' );
		if ( $has_secret ) :
			$webhook_url = rest_url( 'gather-grove/booking/v1/webhooks/stripe' );
			?>
			<div style="margin-top:12px;padding:10px 14px;background:#f0fdf4;
				border:1px solid #bbf7d0;border-radius:4px;max-width:600px;">
				<p style="margin:0 0 6px;font-size:13px;color:#166534;font-weight:600;">
					&#10003; <?php esc_html_e( 'Webhook connected.', 'gather-grove-booking' ); ?>
				</p>
				<p style="margin:0;font-size:12px;color:#475569;">
					<?php esc_html_e( 'Endpoint:', 'gather-grove-booking' ); ?>
					<code style="font-size:11px;word-break:break-all;">
						<?php echo esc_html( $webhook_url ); ?>
					</code>
				</p>
			</div>
			<?php
		endif;
	}

	// ---------------------------------------------------------------------------
	// Sanitization
	// ---------------------------------------------------------------------------

	/**
	 * Sanitizes the entire payments option array before it is persisted.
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

		$clean = [
			'active_gateway'          => sanitize_key( $input['active_gateway'] ?? 'stripe' ),
			'stripe_publishable_key'  => sanitize_text_field( $input['stripe_publishable_key'] ?? '' ),
			// If the submitted field is empty (browser masked), preserve the existing value.
			'stripe_secret_key'       => '' !== ( $input['stripe_secret_key'] ?? '' )
				? sanitize_text_field( $input['stripe_secret_key'] )
				: ( $existing['stripe_secret_key'] ?? '' ),
			'stripe_webhook_secret'   => '' !== ( $input['stripe_webhook_secret'] ?? '' )
				? sanitize_text_field( $input['stripe_webhook_secret'] )
				: ( $existing['stripe_webhook_secret'] ?? '' ),
			'bank_payments_enabled'   => ! empty( $input['bank_payments_enabled'] ) ? '1' : '0',
		];

		// Invalidate PaymentManager's cached active gateway after a settings save.
		\GatherGrove\Booking\Payments\PaymentManager::init();

		return $clean;
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Returns the raw payments option array.
	 *
	 * @return array<string, mixed>
	 */
	private function get_options(): array {
		$stored = get_option( self::OPTION_NAME, [] );
		return is_array( $stored ) ? $stored : [];
	}
}
