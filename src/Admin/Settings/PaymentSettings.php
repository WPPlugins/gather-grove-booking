<?php
/**
 * Registers the Payment settings section and fields.
 *
 * Settings are stored under the 'gather_grove_payments' option (an array),
 * which maps to SettingsManager keys: payments.stripe_publishable_key,
 * payments.stripe_secret_key, payments.stripe_webhook_secret,
 * payments.active_gateway, the payments.alt_* keys of the "Other ways to
 * pay" section (docs/alt-payment-methods-spec.md §2), read through
 * Services\AltPayments, and payments.bill_household_children_to_payer
 * (docs/household-payer-billing-spec.md §3.2), read through
 * ClientService::bills_household_children_to_payer().
 *
 * This class must be instantiated and init() called inside an admin context
 * (see Admin.php).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

use GatherGrove\Booking\Services\AltPayments;

defined( 'ABSPATH' ) || exit;

final class PaymentSettings {

	private const OPTION_NAME = 'gather_grove_payments';
	private const PAGE_SLUG   = 'gg-booking-settings-payments';
	private const SECTION_ID  = 'gg_payments_stripe';
	private const ALT_SECTION = 'gg_payments_alt';
	private const HOUSEHOLD_SECTION = 'gg_payments_household';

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

		// Chargebacks Stripe reported (rule 214): the recent ones, any status.
		add_settings_field(
			'stripe_disputes',
			esc_html__( 'Chargebacks', 'gather-grove-booking' ),
			[ $this, 'render_disputes_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		// Other ways to pay — Venmo, Zelle, Other (alt payment methods).
		add_settings_section(
			self::ALT_SECTION,
			esc_html__( 'Other ways to pay', 'gather-grove-booking' ),
			[ $this, 'render_alt_section_description' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'alt_venmo',
			esc_html__( 'Venmo', 'gather-grove-booking' ),
			[ $this, 'render_alt_venmo_field' ],
			self::PAGE_SLUG,
			self::ALT_SECTION
		);

		add_settings_field(
			'alt_zelle',
			esc_html__( 'Zelle', 'gather-grove-booking' ),
			[ $this, 'render_alt_zelle_field' ],
			self::PAGE_SLUG,
			self::ALT_SECTION
		);

		add_settings_field(
			'alt_other',
			esc_html__( 'Other', 'gather-grove-booking' ),
			[ $this, 'render_alt_other_field' ],
			self::PAGE_SLUG,
			self::ALT_SECTION
		);

		add_settings_field(
			'alt_in_person',
			esc_html__( 'Pay in person', 'gather-grove-booking' ),
			[ $this, 'render_alt_in_person_field' ],
			self::PAGE_SLUG,
			self::ALT_SECTION
		);

		add_settings_field(
			'alt_release_hours',
			esc_html__( 'Unpaid seats', 'gather-grove-booking' ),
			[ $this, 'render_alt_release_field' ],
			self::PAGE_SLUG,
			self::ALT_SECTION
		);

		// Rule 252: the same ways to pay for a class pack bought online.
		add_settings_field(
			'alt_packs',
			esc_html__( 'Class packs', 'gather-grove-booking' ),
			[ $this, 'render_alt_packs_field' ],
			self::PAGE_SLUG,
			self::ALT_SECTION
		);

		
	}

	// ---------------------------------------------------------------------------
	// Household billing (docs/household-payer-billing-spec.md §3.2, 1.240.0)
	// ---------------------------------------------------------------------------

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

	/**
	 * The recent chargebacks (access & money spec §3.5, rule 214): who, how
	 * much, Stripe's status, respond-by, a link to each in Stripe. Read-only —
	 * the answer to a dispute is given in Stripe.
	 */
	public function render_disputes_field(): void {
		$rows = \GatherGrove\Booking\Services\Disputes::recent( 20 );
		if ( [] === $rows ) {
			echo '<p class="description">' . esc_html__( 'No chargebacks. If a client disputes a payment with their bank, it shows here and you get an email with the date to respond by.', 'gather-grove-booking' ) . '</p>';
			return;
		}

		$statuses = [
			'warning_needs_response' => __( 'Inquiry — needs your answer', 'gather-grove-booking' ),
			'warning_under_review'   => __( 'Inquiry — under review', 'gather-grove-booking' ),
			'warning_closed'         => __( 'Inquiry closed', 'gather-grove-booking' ),
			'needs_response'         => __( 'Needs your answer', 'gather-grove-booking' ),
			'under_review'           => __( 'Under review', 'gather-grove-booking' ),
			'won'                    => __( 'Won', 'gather-grove-booking' ),
			'lost'                   => __( 'Lost', 'gather-grove-booking' ),
			'prevented'              => __( 'Prevented', 'gather-grove-booking' ),
		];
		?>
		<table class="widefat striped" style="max-width:900px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Client', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'For', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Amount', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Respond by', 'gather-grove-booking' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php $ctx = \GatherGrove\Booking\Services\Disputes::describe( $row ); ?>
					<tr>
						<td><?php echo esc_html( $ctx['who'] ); ?></td>
						<td><?php echo esc_html( $ctx['what'] ); ?></td>
						<td><?php echo esc_html( $ctx['amount'] ); ?></td>
						<td><?php echo esc_html( $statuses[ (string) $row->status ] ?? ucfirst( str_replace( '_', ' ', (string) $row->status ) ) ); ?></td>
						<td><?php echo esc_html( in_array( (string) $row->status, \GatherGrove\Booking\Services\Disputes::OPEN_STATUSES, true ) ? $ctx['due'] : '' ); ?></td>
						<td><a href="<?php echo esc_url( \GatherGrove\Booking\Services\Disputes::dashboard_url( $row ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in Stripe', 'gather-grove-booking' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	// ---------------------------------------------------------------------------
	// Other ways to pay (alt payment methods)
	// ---------------------------------------------------------------------------

	/**
	 * Explains what turning a method on does to the booking form.
	 */
	public function render_alt_section_description(): void {
		echo '<p style="max-width:680px;">'
			. esc_html__( 'Let people book a paid drop-in class and pay you another way instead of by card — even when Stripe is connected. They see how to pay right after booking (a Venmo button on a phone, a QR code on a computer) and in their confirmation email. The booking shows as owed until you mark it paid on the Bookings list or the attendance roster.', 'gather-grove-booking' )
			. '</p>';
		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Nothing checks that the money arrived — these apps do not tell your website. Match each payment to its booking by the note and mark it paid.', 'gather-grove-booking' )
			. '</p>';
		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Payment notes look like "Sewing 101 · Oct 9 · #1234": the class, the date and the booking number — never the person\'s name or email, because Venmo shows notes publicly by default.', 'gather-grove-booking' )
			. '</p>';
	}

	public function render_alt_in_person_field(): void {
		$options = $this->get_options();

		$this->render_alt_toggle( 'alt_in_person_enabled', __( 'Let people choose to pay when they arrive', 'gather-grove-booking' ), $options );

		printf(
			'<p style="margin-top:8px;"><label for="gg_alt_in_person_label">%s</label><br /><input type="text" id="gg_alt_in_person_label" name="%s" value="%s" class="regular-text" maxlength="%d" placeholder="%s" /></p>',
			esc_html__( 'What it is called', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[alt_in_person_label]' ),
			esc_attr( (string) ( $options['alt_in_person_label'] ?? '' ) ),
			(int) AltPayments::MAX_IN_PERSON_LABEL,
			esc_attr__( 'Pay in person', 'gather-grove-booking' )
		);

		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Offered beside the card even when Stripe is connected. The booking is held as owed, the person is told the amount is due when they arrive, and you mark it paid in cash or by check. These seats are never released automatically.', 'gather-grove-booking' )
			. '</p>';
	}

	public function render_alt_venmo_field(): void {
		$options = $this->get_options();

		$this->render_alt_toggle( 'alt_venmo_enabled', __( 'Accept Venmo', 'gather-grove-booking' ), $options );

		printf(
			'<p style="margin-top:8px;"><label for="gg_alt_venmo_username">%s</label><br /><span style="opacity:.7;">@</span><input type="text" id="gg_alt_venmo_username" name="%s" value="%s" class="regular-text" autocomplete="off" placeholder="your-studio" /></p>',
			esc_html__( 'Venmo username', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[alt_venmo_username]' ),
			esc_attr( (string) ( $options['alt_venmo_username'] ?? '' ) )
		);

		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Venmo keeps personal profiles for personal payments. Use a Venmo Business profile for your classes — it has its own @username and works the same way here.', 'gather-grove-booking' )
			. '</p>';
	}

	public function render_alt_zelle_field(): void {
		$options = $this->get_options();

		$this->render_alt_toggle( 'alt_zelle_enabled', __( 'Accept Zelle', 'gather-grove-booking' ), $options );

		printf(
			'<p style="margin-top:8px;"><label for="gg_alt_zelle_recipient">%s</label><br /><input type="text" id="gg_alt_zelle_recipient" name="%s" value="%s" class="regular-text" autocomplete="off" /></p>',
			esc_html__( 'Email or US phone number your Zelle is enrolled with', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[alt_zelle_recipient]' ),
			esc_attr( (string) ( $options['alt_zelle_recipient'] ?? '' ) )
		);

		$qr_id  = absint( $options['alt_zelle_qr_id'] ?? 0 );
		$qr_url = $qr_id > 0 ? (string) wp_get_attachment_image_url( $qr_id, 'thumbnail' ) : '';

		echo '<p style="margin:12px 0 4px;">' . esc_html__( 'Zelle QR code (optional)', 'gather-grove-booking' ) . '</p>';
		printf(
			'<div class="gg-booking-media-picker"><input type="hidden" name="%s" value="%s" /><div class="gg-booking-media-picker__preview">%s</div><div class="gg-booking-media-picker__actions"><button type="button" class="button gg-booking-media-picker__set">%s</button> <button type="button" class="button-link gg-booking-media-picker__remove"%s>%s</button></div></div>',
			esc_attr( self::OPTION_NAME . '[alt_zelle_qr_id]' ),
			esc_attr( (string) $qr_id ),
			'' !== $qr_url ? '<img src="' . esc_url( $qr_url ) . '" alt="" />' : '',
			$qr_id ? esc_html__( 'Replace QR code', 'gather-grove-booking' ) : esc_html__( 'Upload QR code', 'gather-grove-booking' ),
			$qr_id ? '' : ' style="display:none;"',
			esc_html__( 'Remove', 'gather-grove-booking' )
		);

		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Your bank app can show a Zelle QR code for your account — save it as an image and upload it here. It fills in who to pay, not the amount, so people still type the amount themselves. Zelle has no payment link, so there is no one-tap button.', 'gather-grove-booking' )
			. '</p>';
	}

	public function render_alt_other_field(): void {
		$options = $this->get_options();

		$this->render_alt_toggle( 'alt_other_enabled', __( 'Accept another way', 'gather-grove-booking' ), $options );

		printf(
			'<p style="margin-top:8px;"><label for="gg_alt_other_label">%s</label><br /><input type="text" id="gg_alt_other_label" name="%s" value="%s" class="regular-text" maxlength="%d" placeholder="%s" /></p>',
			esc_html__( 'What it is called', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[alt_other_label]' ),
			esc_attr( (string) ( $options['alt_other_label'] ?? '' ) ),
			(int) AltPayments::MAX_OTHER_LABEL,
			esc_attr__( 'Cash App', 'gather-grove-booking' )
		);

		printf(
			'<p><label for="gg_alt_other_instructions">%s</label><br /><textarea id="gg_alt_other_instructions" name="%s" rows="3" class="large-text" maxlength="%d">%s</textarea></p>',
			esc_html__( 'Instructions', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[alt_other_instructions]' ),
			(int) AltPayments::MAX_OTHER_INSTRUCTIONS,
			esc_textarea( (string) ( $options['alt_other_instructions'] ?? '' ) )
		);

		printf(
			'<p><label for="gg_alt_other_link">%s</label><br /><input type="url" id="gg_alt_other_link" name="%s" value="%s" class="large-text" placeholder="https://cash.app/$yourstudio/{amount}" /></p>',
			esc_html__( 'Payment link (optional)', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[alt_other_link]' ),
			esc_attr( (string) ( $options['alt_other_link'] ?? '' ) )
		);

		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Must start with https://. {amount} is replaced with the price and {note} with the class name and booking number — for example https://cash.app/$yourstudio/{amount} or https://paypal.me/yourstudio/{amount}.', 'gather-grove-booking' )
			. '</p>';
	}

	/** Rule 252: whether a pack bought online can be paid these ways, and how it waits. */
	public function render_alt_packs_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['alt_packs'] ?? AltPayments::PACKS_OFF );
		$choices = [
			AltPayments::PACKS_OFF    => __( 'Card only (as before)', 'gather-grove-booking' ),
			AltPayments::PACKS_HELD   => __( 'Also these ways: the pack waits until you mark it paid', 'gather-grove-booking' ),
			AltPayments::PACKS_USABLE => __( 'Also these ways: the pack can be used right away, with the balance owing', 'gather-grove-booking' ),
		];

		printf( '<select name="%s">', esc_attr( self::OPTION_NAME . '[alt_packs]' ) );
		foreach ( $choices as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $value, $key, false ), esc_html( $label ) );
		}
		echo '</select>';

		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Lets people buying a class pack online choose one of the ways turned on above (in person, Venmo, Zelle or your Other option, for example a bank transfer) instead of a card. Either way the pack shows under Reports → Open balances until you record the payment. Memberships stay card or bank debit only.', 'gather-grove-booking' )
			. '</p>';
	}

	public function render_alt_release_field(): void {
		$options = $this->get_options();
		$hours   = AltPayments::sanitize_release_hours( $options['alt_release_hours'] ?? AltPayments::DEFAULT_RELEASE_HOURS );
		if ( $hours <= 0 ) {
			$hours = AltPayments::DEFAULT_RELEASE_HOURS;
		}

		$this->render_alt_toggle( 'alt_release_enabled', __( 'Release Venmo / Zelle / Other seats that are still unpaid', 'gather-grove-booking' ), $options );

		printf(
			'<p style="margin-top:8px;"><input type="number" min="1" max="%s" step="1" name="%s" value="%s" placeholder="%s" class="small-text" /> %s</p>',
			esc_attr( (string) AltPayments::MAX_RELEASE_HOURS ),
			esc_attr( self::OPTION_NAME . '[alt_release_hours]' ),
			esc_attr( (string) $hours ),
			esc_attr( (string) AltPayments::DEFAULT_RELEASE_HOURS ),
			esc_html__( 'hours before the class starts', 'gather-grove-booking' )
		);

		echo '<p class="description" style="max-width:680px;">'
			. esc_html__( 'Off by default: the seat is held until you mark it paid or cancel it. When on, a Venmo / Zelle / Other booking still unpaid at that point is cancelled, the person is emailed, and the seat goes to the waitlist. Pay-in-person and pay-at-the-door bookings are never released.', 'gather-grove-booking' )
			. '</p>';
	}

	/**
	 * One "Accept …" checkbox for an alt method.
	 *
	 * @param array<string, mixed> $options Stored option array.
	 */
	private function render_alt_toggle( string $key, string $label, array $options ): void {
		printf(
			'<label><input type="checkbox" name="%s" value="1" %s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[' . $key . ']' ),
			checked( ! empty( $options[ $key ] ) && '0' !== (string) $options[ $key ], true, false ),
			esc_html( $label )
		);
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
			// Household payer billing (1.240.0). The field renders only where
			// it applies, so a save from a screen without it (the presence
			// marker absent) keeps what is stored — default on.
			'bill_household_children_to_payer' => ! empty( $input['bill_household_children_to_payer_present'] )
				? ( ! empty( $input['bill_household_children_to_payer'] ) ? '1' : '0' )
				: ( '0' === (string) ( $existing['bill_household_children_to_payer'] ?? '1' ) ? '0' : '1' ),
		];

		$clean = array_merge( $clean, $this->sanitize_alt_options( $input ) );

		// Invalidate PaymentManager's cached active gateway after a settings save.
		\GatherGrove\Booking\Payments\PaymentManager::init();

		return $clean;
	}

	/**
	 * Sanitises the "Other ways to pay" fields.
	 *
	 * A method switched on without what it needs (a valid Venmo username, a
	 * Zelle email / phone, an Other label) is saved switched OFF with a
	 * settings error, rather than saved on and silently never offered.
	 *
	 * @param array<string, mixed> $input Raw submitted option array.
	 * @return array<string, mixed>
	 */
	private function sanitize_alt_options( array $input ): array {
		$raw = static fn( string $key ): string => is_scalar( $input[ $key ] ?? '' ) ? (string) wp_unslash( (string) ( $input[ $key ] ?? '' ) ) : '';

		$venmo_raw  = $raw( 'alt_venmo_username' );
		$venmo      = AltPayments::sanitize_venmo_username( $venmo_raw );
		$zelle_raw  = $raw( 'alt_zelle_recipient' );
		$zelle      = AltPayments::sanitize_zelle_recipient( $zelle_raw );
		$label      = AltPayments::sanitize_other_label( $raw( 'alt_other_label' ) );
		$link_raw   = $raw( 'alt_other_link' );
		$link       = AltPayments::sanitize_link_template( $link_raw );
		$qr_id      = absint( $input['alt_zelle_qr_id'] ?? 0 );
		if ( $qr_id > 0 && ! wp_attachment_is_image( $qr_id ) ) {
			$qr_id = 0;
		}

		$venmo_on = ! empty( $input['alt_venmo_enabled'] );
		$zelle_on = ! empty( $input['alt_zelle_enabled'] );
		$other_on = ! empty( $input['alt_other_enabled'] );

		if ( '' !== trim( $venmo_raw ) && '' === $venmo ) {
			add_settings_error( self::OPTION_NAME, 'gg_alt_venmo_username', __( 'That Venmo username doesn\'t look right — it should be 5–30 letters, numbers, hyphens or underscores.', 'gather-grove-booking' ) );
		}
		if ( $venmo_on && '' === $venmo ) {
			$venmo_on = false;
			add_settings_error( self::OPTION_NAME, 'gg_alt_venmo_off', __( 'Venmo was left off: add your Venmo username to turn it on.', 'gather-grove-booking' ) );
		}
		if ( '' !== trim( $zelle_raw ) && '' === $zelle ) {
			add_settings_error( self::OPTION_NAME, 'gg_alt_zelle_recipient', __( 'Zelle needs the email address or 10-digit US phone number your Zelle is enrolled with.', 'gather-grove-booking' ) );
		}
		if ( $zelle_on && '' === $zelle ) {
			$zelle_on = false;
			add_settings_error( self::OPTION_NAME, 'gg_alt_zelle_off', __( 'Zelle was left off: add the email or phone number your Zelle is enrolled with.', 'gather-grove-booking' ) );
		}
		if ( $other_on && '' === $label ) {
			$other_on = false;
			add_settings_error( self::OPTION_NAME, 'gg_alt_other_off', __( 'The "Other" payment option was left off: give it a name, such as Cash App.', 'gather-grove-booking' ) );
		}
		if ( '' !== trim( $link_raw ) && '' === $link ) {
			add_settings_error( self::OPTION_NAME, 'gg_alt_other_link', __( 'The payment link was not saved: it must start with https:// and may only use {amount} and {note} after the website address.', 'gather-grove-booking' ) );
		}

		return [
			'alt_venmo_enabled'      => $venmo_on ? '1' : '0',
			'alt_venmo_username'     => $venmo,
			'alt_zelle_enabled'      => $zelle_on ? '1' : '0',
			'alt_zelle_recipient'    => $zelle,
			'alt_zelle_qr_id'        => $qr_id,
			'alt_other_enabled'      => $other_on ? '1' : '0',
			'alt_other_label'        => $label,
			'alt_other_instructions' => AltPayments::sanitize_other_instructions( $raw( 'alt_other_instructions' ) ),
			'alt_other_link'         => $link,
			'alt_in_person_enabled'  => ! empty( $input['alt_in_person_enabled'] ) ? '1' : '0',
			'alt_in_person_label'    => AltPayments::sanitize_other_label( $raw( 'alt_in_person_label' ) ),
			'alt_release_enabled'    => ! empty( $input['alt_release_enabled'] ) ? '1' : '0',
			// Blank or 0 → the 24-hour default (spec §6).
			'alt_release_hours'      => AltPayments::sanitize_release_hours( $input['alt_release_hours'] ?? 0 ) ?: AltPayments::DEFAULT_RELEASE_HOURS,
			// Rule 252: packs bought online may be paid these ways too.
			'alt_packs'              => in_array( (string) ( $input['alt_packs'] ?? '' ), [ AltPayments::PACKS_HELD, AltPayments::PACKS_USABLE ], true )
				? (string) $input['alt_packs']
				: AltPayments::PACKS_OFF,
		];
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
