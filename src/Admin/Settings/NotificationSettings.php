<?php
/**
 * Registers the Notification settings section and fields.
 *
 * Option stored as array in 'gather_grove_notifications'.
 * SettingsManager keys: notifications.reminder_hours_before,
 * notifications.from_name, notifications.from_email,
 * notifications.reply_to_email, notifications.admin_alert_recipients
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

defined( 'ABSPATH' ) || exit;

final class NotificationSettings {

	private const OPTION_NAME = 'gather_grove_notifications';
	private const PAGE_SLUG   = 'gg-booking-settings-notifications';
	private const SECTION_ID  = 'gg_notifications_email';

	private const MONTHLY_SECTION_ID = 'gg_notifications_monthly_report';

	private const OPTIN_SECTION_ID = 'gg_notifications_checkout_optin';

	private const ACCOUNT_SECTION_ID = 'gg_notifications_account_updates';

	private const CHANNELS_SECTION_ID = 'gg_notifications_client_channels';

	private const CONTROLS_SECTION_ID = 'gg_notifications_email_controls';

	/**
	 * Registers the admin_init hook. Called by Admin::boot_settings().
	 */
	public function init(): void {
		add_action( 'admin_init', [ $this, 'register' ] );
	}

	/**
	 * Registers the option, section, and fields with the WordPress Settings API.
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
			esc_html__( 'Email Notifications', 'gather-grove-booking' ),
			'__return_false',
			self::PAGE_SLUG
		);

		add_settings_field(
			'from_name',
			esc_html__( 'From Name', 'gather-grove-booking' ),
			[ $this, 'render_from_name_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'from_email',
			esc_html__( 'From Email', 'gather-grove-booking' ),
			[ $this, 'render_from_email_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'reply_to_email',
			esc_html__( 'Reply-To Email', 'gather-grove-booking' ),
			[ $this, 'render_reply_to_email_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'reminder_hours_before',
			esc_html__( 'Reminder Hours Before Session', 'gather-grove-booking' ),
			[ $this, 'render_reminder_hours_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		// Audit B23: MailThrottle reads this but nothing could set it.
		add_settings_field(
			'mail_rate_per_minute',
			esc_html__( 'Outgoing Mail Rate (per minute)', 'gather-grove-booking' ),
			[ $this, 'render_mail_rate_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'admin_alert_recipients',
			esc_html__( 'Admin Alert Recipients', 'gather-grove-booking' ),
			[ $this, 'render_admin_alert_recipients_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'staff_notification_emails',
			esc_html__( 'Staff Notification Recipients', 'gather-grove-booking' ),
			[ $this, 'render_staff_notification_emails_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		// "Keep me posted" on guest checkouts (Services\CheckoutConsent).
		add_settings_section(
			self::OPTIN_SECTION_ID,
			esc_html__( 'Email list sign-up at checkout', 'gather-grove-booking' ),
			[ $this, 'render_optin_section' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'checkout_optin_default',
			esc_html__( '"Keep me posted" box', 'gather-grove-booking' ),
			[ $this, 'render_optin_default_field' ],
			self::PAGE_SLUG,
			self::OPTIN_SECTION_ID
		);

		add_settings_field(
			'checkout_optin_tag',
			esc_html__( 'Add people who tick it to', 'gather-grove-booking' ),
			[ $this, 'render_optin_tag_field' ],
			self::PAGE_SLUG,
			self::OPTIN_SECTION_ID
		);

		// Account updates (rule 187): one switch per email, all on.
		add_settings_section(
			self::ACCOUNT_SECTION_ID,
			esc_html__( 'Account update emails', 'gather-grove-booking' ),
			[ $this, 'render_account_section' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'account_updates',
			esc_html__( 'Email clients when', 'gather-grove-booking' ),
			[ $this, 'render_account_updates_field' ],
			self::PAGE_SLUG,
			self::ACCOUNT_SECTION_ID
		);

		// Client channels (rule 188): per category, the default for Email
		// and In-account, or a lock.
		add_settings_section(
			self::CHANNELS_SECTION_ID,
			esc_html__( 'How clients are reached', 'gather-grove-booking' ),
			[ $this, 'render_channels_section' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'client_channels',
			esc_html__( 'Defaults and locks', 'gather-grove-booking' ),
			[ $this, 'render_channels_field' ],
			self::PAGE_SLUG,
			self::CHANNELS_SECTION_ID
		);

		// Rule 251: every transactional email on / off, plus copies.
		add_settings_section(
			self::CONTROLS_SECTION_ID,
			esc_html__( 'Which emails are sent', 'gather-grove-booking' ),
			[ $this, 'render_controls_section' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'email_controls',
			esc_html__( 'Emails', 'gather-grove-booking' ),
			[ $this, 'render_controls_field' ],
			self::PAGE_SLUG,
			self::CONTROLS_SECTION_ID
		);

		
	}

	public function render_controls_section(): void {
		echo '<p>' . esc_html__( 'Untick an email to stop sending it. "Also send a copy to" sends a hidden copy (Bcc) to those addresses, for example the studio\'s own inbox. Emails without a box are always sent, because people need them to sign in, pay or accept an invitation, or because they have their own setting elsewhere. Reminders and follow-ups are switched on and off under Automations.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Rule 251: one row per transactional email.
	 */
	public function render_controls_field(): void {
		$controls = \GatherGrove\Booking\Notifications\EmailControls::all();
		$base     = self::OPTION_NAME . '[email_controls]';

		echo '<input type="hidden" name="' . esc_attr( self::OPTION_NAME . '[email_controls_present]' ) . '" value="1" />';
		echo '<table class="widefat striped gg-booking-email-controls"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Email', 'gather-grove-booking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Send it', 'gather-grove-booking' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Also send a copy to', 'gather-grove-booking' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( \GatherGrove\Booking\Automations\MessageHandshake::transactional() as $id => $label ) {
			$id       = (string) $id;
			$row      = is_array( $controls[ $id ] ?? null ) ? $controls[ $id ] : [];
			$can_off  = \GatherGrove\Booking\Notifications\EmailControls::can_switch_off( $id );
			$audience = 'staff' === \GatherGrove\Booking\Automations\MessageCatalog::audience( $id )
				? __( 'to staff', 'gather-grove-booking' )
				: __( 'to clients', 'gather-grove-booking' );

			echo '<tr><td>' . esc_html( (string) $label ) . ' <span class="description">(' . esc_html( $audience ) . ')</span></td><td>';
			if ( $can_off ) {
				printf(
					'<label><input type="checkbox" name="%1$s[%2$s][send]" value="1" %3$s /> <span class="screen-reader-text">%4$s</span></label>',
					esc_attr( $base ),
					esc_attr( $id ),
					checked( empty( $row['off'] ), true, false ),
					/* translators: %s: email name */
					esc_html( sprintf( __( 'Send %s', 'gather-grove-booking' ), (string) $label ) )
				);
			} elseif ( \GatherGrove\Booking\Automations\MessageCatalog::is_transactional_toggle( $id ) ) {
				echo '<span class="description">' . esc_html__( 'Its own setting', 'gather-grove-booking' ) . '</span>';
				printf( '<input type="hidden" name="%1$s[%2$s][send]" value="1" />', esc_attr( $base ), esc_attr( $id ) );
			} else {
				echo '<span class="description">' . esc_html__( 'Always sent', 'gather-grove-booking' ) . '</span>';
				printf( '<input type="hidden" name="%1$s[%2$s][send]" value="1" />', esc_attr( $base ), esc_attr( $id ) );
			}
			printf(
				'</td><td><input type="text" class="regular-text" name="%1$s[%2$s][copy_to]" value="%3$s" placeholder="%4$s" /></td></tr>',
				esc_attr( $base ),
				esc_attr( $id ),
				esc_attr( (string) ( $row['copy_to'] ?? '' ) ),
				esc_attr__( 'office@example.com', 'gather-grove-booking' )
			);
		}

		echo '</tbody></table>';
	}

	public function render_channels_section(): void {
		echo '<p>' . esc_html__( 'Every message to a client can arrive by email, in their account (the Inbox on their account page), or both. Clients choose for themselves on their account page. Here you set what each category starts as, or lock it so clients cannot change it.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_channels_field(): void {
		$modes    = \GatherGrove\Booking\Services\ClientChannels::studio_modes();
		$channels = \GatherGrove\Booking\Services\ClientChannels::channel_labels();

		printf( '<input type="hidden" name="%s" value="1" />', esc_attr( self::OPTION_NAME . '[client_channels_present]' ) );
		echo '<table class="widefat striped gg-booking-client-channels" style="max-width:760px;"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Category', 'gather-grove-booking' ) . '</th>';
		foreach ( $channels as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( \GatherGrove\Booking\Services\ClientChannels::categories() as $category => $meta ) {
			echo '<tr><th scope="row">' . esc_html( $meta['label'] ) . '<br><span class="description">' . esc_html( $meta['description'] ) . '</span></th>';
			foreach ( array_keys( $channels ) as $channel ) {
				$name = self::OPTION_NAME . '[client_channels][' . $category . '][' . $channel . ']';
				echo '<td><select name="' . esc_attr( $name ) . '" id="' . esc_attr( 'gg_channels_' . $category . '_' . $channel ) . '">';
				foreach ( \GatherGrove\Booking\Services\ClientChannels::mode_labels( $category, $channel ) as $mode => $mode_label ) {
					printf(
						'<option value="%1$s"%2$s>%3$s</option>',
						esc_attr( $mode ),
						selected( $modes[ $category ][ $channel ] ?? 'on', $mode, false ),
						esc_html( $mode_label )
					);
				}
				echo '</select></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		$essentials = [];
		foreach ( array_keys( \GatherGrove\Booking\Services\ClientChannels::essentials() ) as $id ) {
			$essentials[] = \GatherGrove\Booking\Services\ClientChannels::message_label( $id );
		}
		echo '<p class="description">' . esc_html__( 'Always emailed, whatever is set here or chosen by the client: sign-in and account-security links, receipts, refunds and payment notices, booking and purchase confirmations, waiver notices, and changes to something a client booked or pays for. Their In-account copy follows the settings above.', 'gather-grove-booking' ) . '</p>';
		echo '<details><summary>' . esc_html__( 'The always-emailed messages', 'gather-grove-booking' ) . '</summary><p class="description">' . esc_html( implode( ' · ', $essentials ) ) . '</p></details>';
		echo '<p class="description">' . esc_html__( 'News & offers always follows each client\'s own sign-up: by email only while they are signed up, and in their account starting on only if they are signed up (they can turn it on themselves). You can switch either off for everyone, never force it on.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_account_section(): void {
		echo '<p>' . esc_html__( 'Clients get one short email whenever something changes on their account: money comes back, credit or sessions are added or taken away, or a bill is voided. These are account notices, not newsletters, so they are sent even to people who opted out of news.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_account_updates_field(): void {
		$options = $this->get_options();

		// The hidden marker tells sanitize_options() this form carried the
		// checkboxes, so an unticked box saves as off — and a save from
		// anywhere else leaves them alone.
		printf( '<input type="hidden" name="%s" value="1" />', esc_attr( self::OPTION_NAME . '[account_updates_present]' ) );
		foreach ( \GatherGrove\Booking\Services\AccountNotice::switch_labels() as $id => $label ) {
			$on = ! isset( $options[ $id ] ) || '0' !== (string) $options[ $id ];
			printf(
				'<label style="display:block;margin:0 0 6px;"><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s /> %4$s</label>',
				esc_attr( 'gg_' . $id ),
				esc_attr( self::OPTION_NAME . '[' . $id . ']' ),
				checked( $on, true, false ),
				esc_html( $label )
			);
		}
	}

	public function render_optin_section(): void {
		echo '<p>' . esc_html__( 'Guests who book a class or claim a course without an account see a "Keep me posted about classes and events" box beside their email. Ticked, they get your news; unticked, they only get emails about what they booked.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_optin_default_field(): void {
		$options = $this->get_options();
		$checked = ! isset( $options['checkout_optin_default'] ) || '0' !== (string) $options['checkout_optin_default'];

		printf(
			'<input type="hidden" name="%1$s" value="1" /><label><input type="checkbox" id="gg_checkout_optin_default" name="%2$s" value="1"%3$s /> %4$s</label>',
			esc_attr( self::OPTION_NAME . '[checkout_optin_default_present]' ),
			esc_attr( self::OPTION_NAME . '[checkout_optin_default]' ),
			checked( $checked, true, false ),
			esc_html__( 'Start the box ticked', 'gather-grove-booking' )
		);
	}

	public function render_optin_tag_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['checkout_optin_tag'] ?? \GatherGrove\Booking\Services\CheckoutConsent::DEFAULT_TAG );

		printf(
			'<input type="text" id="gg_checkout_optin_tag" name="%s" value="%s" class="regular-text" maxlength="80" />',
			esc_attr( self::OPTION_NAME . '[checkout_optin_tag]' ),
			esc_attr( $value )
		);
		echo '<p class="description">' . esc_html__( 'The Gather Grove Pulse list (tag) people join when they tick the box — Pulse creates it if it does not exist yet. Everyone is also tagged with where they signed up, e.g. "Free course code: Pottery 101". Without Pulse, the answer is still saved on the client.', 'gather-grove-booking' ) . '</p>';
	}

	// ---------------------------------------------------------------------------
	// Field renderers
	// ---------------------------------------------------------------------------

	/**
	 * From name text field.
	 */
	public function render_from_name_field(): void {
		$options = $this->get_options();
		$value   = sanitize_text_field( $options['from_name'] ?? get_bloginfo( 'name' ) );

		printf(
			'<input type="text" id="gg_from_name" name="%s" value="%s" class="regular-text" />',
			esc_attr( self::OPTION_NAME . '[from_name]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'The name emails are sent from.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * From email address field.
	 */
	public function render_from_email_field(): void {
		$options = $this->get_options();
		$value   = sanitize_email( $options['from_email'] ?? get_option( 'admin_email', '' ) );

		printf(
			'<input type="email" id="gg_from_email" name="%s" value="%s" class="regular-text" />',
			esc_attr( self::OPTION_NAME . '[from_email]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'The email address notifications are sent from.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Reply-to email address field.
	 */
	public function render_reply_to_email_field(): void {
		$options = $this->get_options();
		$value   = sanitize_email( $options['reply_to_email'] ?? '' );

		printf(
			'<input type="email" id="gg_reply_to_email" name="%s" value="%s" class="regular-text" />',
			esc_attr( self::OPTION_NAME . '[reply_to_email]' ),
			esc_attr( $value )
		);

		echo '<p class="description">' . esc_html__( 'Optional. If set, replies to notification emails go here instead of the From address.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Reminder hours-before number input.
	 */
	/**
	 * Cap on bulk email dispatch. 0 = the default (60/min, or the
	 * gather_grove_mail_rate_per_minute filter).
	 */
	public function render_mail_rate_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['mail_rate_per_minute'] ?? 0 );

		printf(
			'<input type="number" id="gg_mail_rate_per_minute" name="%s" value="%d" min="0" max="10000" step="1" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[mail_rate_per_minute]' ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'Maximum emails the plugin sends per minute. 0 uses the default (60). Lower it if your mail provider throttles you.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_reminder_hours_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['reminder_hours_before'] ?? 24 );

		printf(
			'<input type="number" id="gg_reminder_hours_before" name="%s" value="%d" min="1" step="1" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[reminder_hours_before]' ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'How many hours before a session to send the booking reminder email. Reminders go out twice a day, so one can arrive up to 10 hours earlier or 4 hours later than this. A booking made after that point still gets one, as long as the session is more than an hour away.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Comma-separated list of email addresses to receive admin alerts
	 * (class-full, class-under-enrolled, etc.). Falls back to the From
	 * email when blank.
	 */
	public function render_admin_alert_recipients_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['admin_alert_recipients'] ?? '' );

		printf(
			'<input type="text" id="gg_admin_alert_recipients" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[admin_alert_recipients]' ),
			esc_attr( $value ),
			esc_attr__( 'admin@studio.com, owner@studio.com', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'Comma-separated email addresses that receive operational alerts (class-full, low-enrollment). Leave blank to use the From email above. Only the first valid address is used as the primary recipient — for multi-recipient delivery, configure a distribution list at your email provider.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Comma-separated list of email addresses that receive staff
	 * approval/request notifications (booking-approval requests, membership
	 * requests). When blank, every user with the "manage bookings" capability
	 * is notified (the default). When set, these addresses are notified instead
	 * — e.g. route everything to a single shared front-desk inbox rather than
	 * fanning out to every admin and manager. Each address receives its own
	 * copy, so multiple recipients work here.
	 */
	public function render_staff_notification_emails_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['staff_notification_emails'] ?? '' );

		printf(
			'<input type="text" id="gg_staff_notification_emails" name="%s" value="%s" class="regular-text" placeholder="%s" />',
			esc_attr( self::OPTION_NAME . '[staff_notification_emails]' ),
			esc_attr( $value ),
			esc_attr__( 'frontdesk@studio.com', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'Comma-separated email addresses that receive staff approval requests (booking approvals, membership requests). Leave blank to notify every admin and manager (the default). Set this to route those notifications to a shared inbox instead. Each address gets its own copy. The class instructor is always notified of booking-approval requests regardless of this setting.', 'gather-grove-booking' ) . '</p>';
	}

	// ---------------------------------------------------------------------------
	// Sanitization
	// ---------------------------------------------------------------------------

	/**
	 * Sanitizes the notifications options array before it is persisted.
	 *
	 * @param mixed $input  Raw $_POST value for the option.
	 *
	 * @return array<string, mixed>
	 */
	public function sanitize_options( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$clean = [
			'from_name'                 => sanitize_text_field( $input['from_name'] ?? '' ),
			'from_email'                => sanitize_email( $input['from_email'] ?? '' ),
			'reply_to_email'            => sanitize_email( $input['reply_to_email'] ?? '' ),
			'reminder_hours_before'     => max( 1, absint( $input['reminder_hours_before'] ?? 24 ) ),
			'mail_rate_per_minute'      => min( 10000, absint( $input['mail_rate_per_minute'] ?? 0 ) ),
			// Comma-separated email lists: strip non-email tokens, dedup by
			// lowercased address, rejoin the survivors.
			'admin_alert_recipients'    => $this->sanitize_email_list( (string) ( $input['admin_alert_recipients'] ?? '' ) ),
			'staff_notification_emails' => $this->sanitize_email_list( (string) ( $input['staff_notification_emails'] ?? '' ) ),
		];

		// "Keep me posted" (CheckoutConsent). The box default is ON: only the
		// form that rendered it (the `_present` marker) can turn it off; any
		// other save keeps what was stored.
		$stored_optin = $this->get_options();
		$optin        = [
			'checkout_optin_default' => ! empty( $input['checkout_optin_default_present'] )
				? ( ! empty( $input['checkout_optin_default'] ) ? '1' : '0' )
				: ( '0' === (string) ( $stored_optin['checkout_optin_default'] ?? '1' ) ? '0' : '1' ),
			'checkout_optin_tag'     => substr( sanitize_text_field( (string) ( $input['checkout_optin_tag'] ?? ( $stored_optin['checkout_optin_tag'] ?? \GatherGrove\Booking\Services\CheckoutConsent::DEFAULT_TAG ) ) ), 0, 80 ),
		];
		$clean = array_merge( $clean, $optin );

		// Monthly instructor report (1.189.0). Default ON: only a form that
		// rendered the checkbox (the `_present` marker) can turn it off;
		// any other save keeps what was stored.
		$stored = $this->get_options();
		if ( ! empty( $input['monthly_instructor_report_present'] ) ) {
			$clean['monthly_instructor_report'] = ! empty( $input['monthly_instructor_report'] ) ? '1' : '0';
		} elseif ( isset( $input['monthly_instructor_report'] ) ) {
			$clean['monthly_instructor_report'] = ! empty( $input['monthly_instructor_report'] ) && '0' !== (string) $input['monthly_instructor_report'] ? '1' : '0';
		} elseif ( isset( $stored['monthly_instructor_report'] ) ) {
			$clean['monthly_instructor_report'] = '0' === (string) $stored['monthly_instructor_report'] ? '0' : '1';
		}
		// Account updates (rule 187). Default ON, same `_present` contract;
		// an explicit '1' / '0' (AutomationSwitch, Pulse → Messages) wins
		// when the form marker is absent.
		foreach ( array_keys( \GatherGrove\Booking\Services\AccountNotice::switch_labels() ) as $id ) {
			if ( ! empty( $input['account_updates_present'] ) ) {
				$clean[ $id ] = ! empty( $input[ $id ] ) ? '1' : '0';
			} elseif ( isset( $input[ $id ] ) ) {
				$clean[ $id ] = ! empty( $input[ $id ] ) && '0' !== (string) $input[ $id ] ? '1' : '0';
			} elseif ( isset( $stored[ $id ] ) ) {
				$clean[ $id ] = '0' === (string) $stored[ $id ] ? '0' : '1';
			}
		}

		// Client channels (rule 188): the form's grid (the `_present`
		// marker), or a programmatic save carrying the array; otherwise the
		// stored grid is kept — a save from anywhere else never resets it.
		$channels_source = null;
		if ( ! empty( $input['client_channels_present'] ) || ( isset( $input['client_channels'] ) && is_array( $input['client_channels'] ) ) ) {
			$channels_source = $input['client_channels'] ?? [];
		} elseif ( isset( $stored['client_channels'] ) && is_array( $stored['client_channels'] ) ) {
			$channels_source = $stored['client_channels'];
		}
		if ( null !== $channels_source ) {
			$clean = array_merge( $clean, [ 'client_channels' => \GatherGrove\Booking\Services\ClientChannels::sanitize_studio( $channels_source ) ] );
		}

		// Email controls (rule 251): the form's table (the `_present`
		// marker: an unticked box means off), or a programmatic save carrying
		// the array; otherwise the stored map is kept.
		$controls_source = null;
		$controls_form   = ! empty( $input['email_controls_present'] );
		if ( $controls_form ) {
			$controls_source = $input['email_controls'] ?? [];
		} elseif ( isset( $input['email_controls'] ) && is_array( $input['email_controls'] ) ) {
			$controls_source = $input['email_controls'];
		} elseif ( isset( $stored['email_controls'] ) && is_array( $stored['email_controls'] ) ) {
			$controls_source = $stored['email_controls'];
		}
		if ( null !== $controls_source ) {
			$clean = array_merge( $clean, [ 'email_controls' => \GatherGrove\Booking\Notifications\EmailControls::sanitize( $controls_source, $controls_form ) ] );
		}

		if ( array_key_exists( 'monthly_instructor_report_recipients', $input ) ) {
			$clean['monthly_instructor_report_recipients'] = $this->sanitize_email_list( (string) $input['monthly_instructor_report_recipients'] );
		} elseif ( isset( $stored['monthly_instructor_report_recipients'] ) ) {
			$clean['monthly_instructor_report_recipients'] = $this->sanitize_email_list( (string) $stored['monthly_instructor_report_recipients'] );
		}

		return $clean;
	}

	/**
	 * Validates a comma-separated email list: trims tokens, drops anything that
	 * isn't a valid email, dedupes by lowercased address, and rejoins with
	 * ", ". Returns '' for an empty/all-invalid list.
	 */
	private function sanitize_email_list( string $raw ): string {
		if ( '' === trim( $raw ) ) {
			return '';
		}
		$valid = [];
		foreach ( array_map( 'trim', explode( ',', $raw ) ) as $tok ) {
			$email = sanitize_email( $tok );
			if ( '' !== $email && is_email( $email ) ) {
				$valid[ strtolower( $email ) ] = $email;
			}
		}
		return implode( ', ', array_values( $valid ) );
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * @return array<string, mixed>
	 */
	private function get_options(): array {
		$stored = get_option( self::OPTION_NAME, [] );
		return is_array( $stored ) ? $stored : [];
	}
}
