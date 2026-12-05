<?php
/**
 * Registers the Booking settings section and fields.
 *
 * Option stored as array in 'gather_grove_booking'.
 * SettingsManager keys: booking.cancellation_window_hours,
 * booking.cancel_refund_to, booking.late_cancel_fee_percent (the Refund
 * terms section — rule 184, read only through RefundTerms),
 * booking.waitlist_accept_window_hours, booking.guest_booking_enabled,
 * booking.require_phone,
 * booking.session_horizon_days, booking.instructor_walk_in_mode,
 * booking.application_fallback, booking.intake_fallback
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Settings;

defined( 'ABSPATH' ) || exit;

final class BookingSettings {

	private const OPTION_NAME = 'gather_grove_booking';
	private const PAGE_SLUG   = 'gg-booking-settings-booking';
	private const SECTION_ID  = 'gg_booking_policies';

	/** Rule 184: the refund terms every refund rail reads (RefundTerms). */
	private const TERMS_SECTION_ID = 'gg_booking_refund_terms';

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
			esc_html__( 'Booking Policies', 'gather-grove-booking' ),
			'__return_false',
			self::PAGE_SLUG
		);

		add_settings_field(
			'guest_waiver_mode',
			esc_html__( 'Guests and waivers', 'gather-grove-booking' ),
			[ $this, 'render_guest_waiver_mode_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		// Open balances (rule 238): packs sold part-paid at the desk.
		

		// Refund terms (rule 184). The 1.184.0 window + destination settings
		// moved here unchanged (same keys), joined by the late-cancel fee.
		add_settings_section(
			self::TERMS_SECTION_ID,
			esc_html__( 'Refund terms', 'gather-grove-booking' ),
			[ $this, 'render_refund_terms_intro' ],
			self::PAGE_SLUG
		);

		add_settings_field(
			'cancellation_window_hours',
			esc_html__( 'Cancellation Window (hours)', 'gather-grove-booking' ),
			[ $this, 'render_cancellation_window_field' ],
			self::PAGE_SLUG,
			self::TERMS_SECTION_ID
		);

		add_settings_field(
			'cancel_refund_to',
			esc_html__( 'Refunds for on-time cancels', 'gather-grove-booking' ),
			[ $this, 'render_cancel_refund_to_field' ],
			self::PAGE_SLUG,
			self::TERMS_SECTION_ID
		);

		add_settings_field(
			'late_cancel_fee_percent',
			esc_html__( 'Late cancels', 'gather-grove-booking' ),
			[ $this, 'render_late_cancel_fee_field' ],
			self::PAGE_SLUG,
			self::TERMS_SECTION_ID
		);

		// Audit B23: read by the Book Now / schedule widgets and the bell
		// reminder sweep, but never settable — no field, dropped by the sanitiser.
		add_settings_field(
			'booking_page_id',
			esc_html__( 'Booking Page', 'gather-grove-booking' ),
			[ $this, 'render_booking_page_id_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'reminder_lead_minutes',
			esc_html__( 'In-app Reminder Lead (minutes)', 'gather-grove-booking' ),
			[ $this, 'render_reminder_lead_minutes_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'registration_close',
			esc_html__( 'Registration Closes', 'gather-grove-booking' ),
			[ $this, 'render_registration_close_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'sub_request_space_id',
			esc_html__( 'Sub Requests — Community Space', 'gather-grove-booking' ),
			[ $this, 'render_sub_request_space_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'waitlist_accept_window_hours',
			esc_html__( 'Waitlist Accept Window (hours)', 'gather-grove-booking' ),
			[ $this, 'render_waitlist_window_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'guest_booking_enabled',
			esc_html__( 'Guest Booking', 'gather-grove-booking' ),
			[ $this, 'render_guest_booking_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'require_phone',
			esc_html__( 'Require Phone Number', 'gather-grove-booking' ),
			[ $this, 'render_require_phone_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'session_horizon_days',
			esc_html__( 'Session Generation Horizon (days)', 'gather-grove-booking' ),
			[ $this, 'render_session_horizon_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'instructor_walk_in_mode',
			esc_html__( 'Instructor Walk-in Billing', 'gather-grove-booking' ),
			[ $this, 'render_instructor_walk_in_mode_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'application_fallback',
			esc_html__( 'Application Gates When Forms Is Unavailable', 'gather-grove-booking' ),
			[ $this, 'render_application_fallback_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);

		add_settings_field(
			'intake_fallback',
			esc_html__( 'Intake Fallback', 'gather-grove-booking' ),
			[ $this, 'render_intake_fallback_field' ],
			self::PAGE_SLUG,
			self::SECTION_ID
		);
	}

	// ---------------------------------------------------------------------------
	// Field renderers
	// ---------------------------------------------------------------------------

	/**
	 * How a guest booking behaves when the offering requires a waiver.
	 *
	 * 🔑 The two options are a real policy choice, not a preference. `require` collects
	 * the signature before the seat is held; `pending` takes the booking and records that
	 * the person still owes one, so the front desk can collect it when they walk in.
	 *
	 * Default is `require` — the stricter answer. A studio that has not thought about this
	 * yet should be collecting waivers, not silently skipping them.
	 */
	public function render_guest_waiver_mode_field(): void {
		$options = get_option( self::OPTION_NAME, [] );
		$value   = (string) ( $options['guest_waiver_mode'] ?? 'require' );
		$value   = in_array( $value, [ 'require', 'pending' ], true ) ? $value : 'require';

		$choices = [
			'require' => esc_html__( 'Guests sign before booking', 'gather-grove-booking' ),
			'pending' => esc_html__( 'Guests can book, and are asked when they arrive', 'gather-grove-booking' ),
		];

		echo '<select id="gg_guest_waiver_mode" name="' . esc_attr( self::OPTION_NAME . '[guest_waiver_mode]' ) . '">';
		foreach ( $choices as $key => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<p class="description">'
			. esc_html__( 'Applies only to people booking without an account. Members always sign before booking. "Asked when they arrive" still records the booking and marks the person as owing a waiver, so it shows on their record at check-in — it does not waive anything.', 'gather-grove-booking' )
			. '</p>';
	}

	/**
	 * Cancellation window number input.
	 */
	/**
	 * The page carrying the booking form — the fallback the Book Now button,
	 * schedule and class-card widgets link to when they carry no page of their own.
	 */
	public function render_booking_page_id_field(): void {
		$options = $this->get_options();
		wp_dropdown_pages( [
			'name'              => esc_attr( self::OPTION_NAME . '[booking_page_id]' ),
			'id'                => 'gg_booking_page_id',
			'selected'          => absint( $options['booking_page_id'] ?? 0 ),
			'show_option_none'  => esc_html__( '— None —', 'gather-grove-booking' ),
			'option_none_value' => '0',
		] );
		echo '<p class="description">' . esc_html__( 'Fallback target for Book Now buttons and schedule links that do not set their own booking page.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Lead time for the in-app (bell / push) session reminder. Distinct from
	 * the email reminder's hours-before setting on the Notifications tab.
	 */
	public function render_reminder_lead_minutes_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['reminder_lead_minutes'] ?? 60 );

		printf(
			'<input type="number" id="gg_reminder_lead_minutes" name="%s" value="%d" min="0" max="1440" step="5" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[reminder_lead_minutes]' ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'How many minutes before a session the in-app bell (and push) reminder fires. 0 turns it off. The email reminder has its own lead time under Notifications.', 'gather-grove-booking' ) . '</p>';
	}

	public function render_cancellation_window_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['cancellation_window_hours'] ?? 24 );

		printf(
			'<input type="number" id="gg_cancellation_window_hours" name="%s" value="%d" min="0" step="1" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[cancellation_window_hours]' ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'How many hours before a session clients may cancel and get their payment back. Cancelling later than this is a late cancel (see Late cancels below). Set to 0 to allow on-time cancellation right up to the start.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * The Refund terms section intro: what the terms cover, and the live
	 * plain-language preview clients see (rule 184).
	 */
	public function render_refund_terms_intro(): void {
		echo '<p>' . esc_html__( 'What a client gets back when they cancel a class booking — by card, by invoice or with studio credit. Clients see these terms, in plain words, at checkout, on invoices and in their confirmation email. A class can set its own terms on its edit screen (Refund terms). Courses keep their own whole-course refund rule.', 'gather-grove-booking' ) . '</p>';
		echo '<p class="description"><strong>' . esc_html__( 'Clients currently see:', 'gather-grove-booking' ) . '</strong> ' . esc_html( \GatherGrove\Booking\Services\RefundTerms::describe( \GatherGrove\Booking\Services\RefundTerms::studio() ) ) . '</p>';
	}

	/**
	 * Late cancels (rule 184): nothing back (the default — rule 156), or the
	 * money back minus a fee the studio keeps.
	 */
	public function render_late_cancel_fee_field(): void {
		$options = $this->get_options();
		$fee     = \GatherGrove\Booking\Services\RefundTerms::normalize_fee( $options['late_cancel_fee_percent'] ?? 0 );
		$charges = $fee > 0 && $fee < 100;

		printf(
			'<label style="display:block;margin:0 0 4px;"><input type="radio" name="%1$s" value="none"%2$s> %3$s</label>',
			esc_attr( self::OPTION_NAME . '[late_cancel_mode]' ),
			checked( ! $charges, true, false ),
			esc_html__( 'Late cancels get nothing back', 'gather-grove-booking' )
		);
		printf(
			'<label style="display:block;margin:0 0 4px;"><input type="radio" name="%1$s" value="fee"%2$s> %3$s <input type="number" name="%4$s" value="%5$s" min="1" max="99" step="1" class="small-text" aria-label="%6$s" />%%</label>',
			esc_attr( self::OPTION_NAME . '[late_cancel_mode]' ),
			checked( $charges, true, false ),
			esc_html__( 'Late cancels get their money back minus a late-cancel fee of', 'gather-grove-booking' ),
			esc_attr( self::OPTION_NAME . '[late_cancel_fee_percent]' ),
			esc_attr( $charges ? (string) $fee : '' ),
			esc_attr__( 'Late-cancel fee percent', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'With a fee, a client who cancels inside the window gets back what they paid (card, invoice or studio credit) minus the fee, the same way an on-time refund goes. A class-pack session is still used — it cannot be split. Staff marking Late Cancel on the roster never moves money.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Where a card payment goes when a client cancels before the window
	 * (1.184.0, rule 162; the client's choice since rule 184). Studio-cancelled
	 * classes always refund the card.
	 */
	public function render_cancel_refund_to_field(): void {
		$options = $this->get_options();
		$value   = \GatherGrove\Booking\Services\RefundTerms::normalize_refund_to( (string) ( $options['cancel_refund_to'] ?? 'credit' ) );

		foreach ( \GatherGrove\Booking\Services\RefundTerms::refund_to_labels() as $key => $label ) {
			printf(
				'<label style="display:block;margin:0 0 4px;"><input type="radio" name="%1$s" value="%2$s"%3$s> %4$s</label>',
				esc_attr( self::OPTION_NAME . '[cancel_refund_to]' ),
				esc_attr( $key ),
				checked( $value, $key, false ),
				esc_html( $label )
			);
		}

		echo '<p class="description">' . esc_html__( 'When a client cancels before the cancellation window, their card or paid-invoice payment comes back this way. Class-pack sessions and studio credit always come back. When the studio cancels a class, card and invoice payments are always refunded to the card.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Studio-wide default registration cutoff (relative to each session start).
	 * A value of 0 keeps registration open right up to the session start.
	 * Individual classes can override this on the class edit screen.
	 */
	public function render_registration_close_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['registration_close_value'] ?? 0 );
		$unit    = (string) ( $options['registration_close_unit'] ?? 'hours' );
		$unit    = in_array( $unit, [ 'minutes', 'hours', 'days' ], true ) ? $unit : 'hours';

		printf(
			'<input type="number" id="gg_registration_close_value" name="%s" value="%d" min="0" step="1" class="small-text" /> ',
			esc_attr( self::OPTION_NAME . '[registration_close_value]' ),
			(int) $value
		);

		$units = [
			'minutes' => __( 'minutes', 'gather-grove-booking' ),
			'hours'   => __( 'hours', 'gather-grove-booking' ),
			'days'    => __( 'days', 'gather-grove-booking' ),
		];
		printf( '<select name="%s">', esc_attr( self::OPTION_NAME . '[registration_close_unit]' ) );
		foreach ( $units as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $unit, $key, false ), esc_html( $label ) );
		}
		echo '</select> ' . esc_html__( 'before a session starts', 'gather-grove-booking' );

		echo '<p class="description">' . esc_html__( 'Default deadline for booking/enrolling, measured before each session start. Set to 0 to keep registration open until the session begins. Any class can override this on its edit screen (Registration section).', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Waitlist accept window number input.
	 */
	public function render_waitlist_window_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['waitlist_accept_window_hours'] ?? 12 );

		printf(
			'<input type="number" id="gg_waitlist_accept_window_hours" name="%s" value="%d" min="1" step="1" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[waitlist_accept_window_hours]' ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'How many hours a waitlisted client has to claim an opening before the next person is notified.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Guest booking enabled checkbox.
	 */
	public function render_guest_booking_field(): void {
		$options = $this->get_options();
		$enabled = (bool) ( $options['guest_booking_enabled'] ?? true );

		printf(
			'<label><input type="checkbox" id="gg_guest_booking_enabled" name="%s" value="1" %s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[guest_booking_enabled]' ),
			checked( $enabled, true, false ),
			esc_html__( 'Allow bookings without an account', 'gather-grove-booking' )
		);
	}

	/**
	 * Require phone number checkbox. Defaults ON (for new and existing installs
	 * alike — a missing key resolves to the caller default true everywhere it's
	 * read, and this field renders checked-by-default). When on, a phone number
	 * is required at registration and at booking so studios can reach every
	 * participant about cancellations.
	 */
	public function render_require_phone_field(): void {
		$options  = $this->get_options();
		$required = (bool) ( $options['require_phone'] ?? true );

		printf(
			'<label><input type="checkbox" id="gg_require_phone" name="%s" value="1" %s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[require_phone]' ),
			checked( $required, true, false ),
			esc_html__( 'Require a phone number when participants register and when they book', 'gather-grove-booking' )
		);

		echo '<p class="description">' . esc_html__( 'Useful for reaching participants about class cancellations and changes. Turn off if your studio does not collect phone numbers.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Session generation horizon number input.
	 */
	public function render_session_horizon_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['session_horizon_days'] ?? 180 );

		printf(
			'<input type="number" id="gg_session_horizon_days" name="%s" value="%d" min="30" max="365" step="1" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[session_horizon_days]' ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'How many days in advance to pre-generate sessions via cron. Default: 180.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Instructor walk-in billing mode radio.
	 */
	public function render_instructor_walk_in_mode_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['instructor_walk_in_mode'] ?? 'auto' );
		if ( ! in_array( $value, [ 'auto', 'comp', 'invoice' ], true ) ) {
			$value = 'auto';
		}

		$name = self::OPTION_NAME . '[instructor_walk_in_mode]';

		echo '<fieldset>';
		printf(
			'<label style="display:block;margin-bottom:6px;"><input type="radio" name="%1$s" value="auto" %2$s /> <strong>%3$s</strong> — %4$s</label>',
			esc_attr( $name ),
			checked( $value, 'auto', false ),
			esc_html__( 'Auto (recommended)', 'gather-grove-booking' ),
			esc_html__( 'Use the client\'s package or membership credit if available; otherwise send an invoice for the class drop-in price.', 'gather-grove-booking' )
		);
		printf(
			'<label style="display:block;margin-bottom:6px;"><input type="radio" name="%1$s" value="invoice" %2$s /> <strong>%3$s</strong> — %4$s</label>',
			esc_attr( $name ),
			checked( $value, 'invoice', false ),
			esc_html__( 'Invoice always', 'gather-grove-booking' ),
			esc_html__( 'Never auto-redeem credit. Always generate an invoice at the class drop-in price.', 'gather-grove-booking' )
		);
		printf(
			'<label style="display:block;"><input type="radio" name="%1$s" value="comp" %2$s /> <strong>%3$s</strong> — %4$s</label>',
			esc_attr( $name ),
			checked( $value, 'comp', false ),
			esc_html__( 'Comp always', 'gather-grove-booking' ),
			esc_html__( 'Never charge for walk-ins. Logged as a comp.', 'gather-grove-booking' )
		);
		echo '</fieldset>';

		echo '<p class="description">' . esc_html__( 'Controls how instructor-added walk-ins are billed. Instructors can still choose to override session capacity for any mode.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Application-gate fallback radio (workspace spec §6.4). Governs every
	 * application-gated class / package / service when Gather Grove Forms
	 * cannot answer the state lookup (deactivated, or the gating form was
	 * deleted). Gates fail closed unless the studio opts out.
	 */
	public function render_application_fallback_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['application_fallback'] ?? 'block' );
		if ( ! in_array( $value, [ 'block', 'open' ], true ) ) {
			$value = 'block';
		}

		$name = self::OPTION_NAME . '[application_fallback]';

		echo '<fieldset>';
		printf(
			'<label style="display:block;margin-bottom:6px;"><input type="radio" name="%1$s" value="block" %2$s /> <strong>%3$s</strong> — %4$s</label>',
			esc_attr( $name ),
			checked( $value, 'block', false ),
			esc_html__( 'Block (recommended)', 'gather-grove-booking' ),
			esc_html__( 'Application-gated offerings stay closed until Forms is available again.', 'gather-grove-booking' )
		);
		printf(
			'<label style="display:block;"><input type="radio" name="%1$s" value="open" %2$s /> <strong>%3$s</strong> — %4$s</label>',
			esc_attr( $name ),
			checked( $value, 'open', false ),
			esc_html__( 'Open', 'gather-grove-booking' ),
			esc_html__( 'Treat application-gated offerings as ungated while Forms cannot be reached.', 'gather-grove-booking' )
		);
		echo '</fieldset>';

		echo '<p class="description">' . esc_html__( 'Applies to classes, memberships, and services that require an application (a Gather Grove Forms form). Ignored while Forms is active.', 'gather-grove-booking' ) . '</p>';
	}

	/**
	 * Intake fallback radio (docs/intake-forms-spec.md). Governs every
	 * intake-required class / package / service when Gather Grove Forms
	 * cannot verify submissions (deactivated, or the intake form was
	 * deleted). Intake fails closed unless the studio opts out.
	 */
	public function render_intake_fallback_field(): void {
		$options = $this->get_options();
		$value   = (string) ( $options['intake_fallback'] ?? 'block' );
		if ( ! in_array( $value, [ 'block', 'open' ], true ) ) {
			$value = 'block';
		}

		$name = self::OPTION_NAME . '[intake_fallback]';

		echo '<fieldset>';
		printf(
			'<label style="display:block;margin-bottom:6px;"><input type="radio" name="%1$s" value="block" %2$s /> <strong>%3$s</strong> — %4$s</label>',
			esc_attr( $name ),
			checked( $value, 'block', false ),
			esc_html__( 'Block (recommended)', 'gather-grove-booking' ),
			esc_html__( 'Intake-required bookings stay closed until Forms is available again.', 'gather-grove-booking' )
		);
		printf(
			'<label style="display:block;"><input type="radio" name="%1$s" value="open" %2$s /> <strong>%3$s</strong> — %4$s</label>',
			esc_attr( $name ),
			checked( $value, 'open', false ),
			esc_html__( 'Open', 'gather-grove-booking' ),
			esc_html__( 'Let intake-required bookings through without answers while Forms cannot be reached.', 'gather-grove-booking' )
		);
		echo '</fieldset>';

		echo '<p class="description">' . esc_html__( 'What happens to intake-required bookings when Gather Grove Forms is unavailable: block them (default) or let them through without answers. Ignored while Forms is active.', 'gather-grove-booking' ) . '</p>';
	}

	// ---------------------------------------------------------------------------
	// Sanitization
	// ---------------------------------------------------------------------------

	/**
	 * Sanitizes the booking options array before it is persisted.
	 *
	 * @param mixed $input  Raw $_POST value for the option.
	 *
	 * @return array<string, mixed>
	 */
	/**
	 * Which Community Space a sub request is also posted into.
	 *
	 * Optional, and 0 means "don't". Email and the notification bell are the
	 * channels that actually reach people; the Space post is the scrollable
	 * record of what was asked and by whom. A studio without Communities, or
	 * without a staff room, loses nothing by leaving this empty.
	 */
	public function render_sub_request_space_field(): void {
		$options = get_option( self::OPTION_NAME, [] );
		$value   = absint( $options['sub_request_space_id'] ?? 0 );

		printf(
			'<input type="number" id="gg_sub_request_space_id" name="%s" value="%d" min="0" step="1" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[sub_request_space_id]' ),
			absint( $value )
		);

		echo '<p class="description">'
			. esc_html__( 'Space ID of your staff room. When set, a "needs a sub" post is added there alongside the email and notification. Leave at 0 to skip it.', 'gather-grove-booking' )
			. '</p>';
	}

	public function sanitize_options( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$horizon = absint( $input['session_horizon_days'] ?? 180 );

		$walk_in_mode = (string) ( $input['instructor_walk_in_mode'] ?? 'auto' );
		if ( ! in_array( $walk_in_mode, [ 'auto', 'comp', 'invoice' ], true ) ) {
			$walk_in_mode = 'auto';
		}

		$reg_close_unit = (string) ( $input['registration_close_unit'] ?? 'hours' );
		if ( ! in_array( $reg_close_unit, [ 'minutes', 'hours', 'days' ], true ) ) {
			$reg_close_unit = 'hours';
		}

		$application_fallback = (string) ( $input['application_fallback'] ?? 'block' );
		if ( ! in_array( $application_fallback, [ 'block', 'open' ], true ) ) {
			$application_fallback = 'block';
		}

		$intake_fallback = (string) ( $input['intake_fallback'] ?? 'block' );
		if ( ! in_array( $intake_fallback, [ 'block', 'open' ], true ) ) {
			$intake_fallback = 'block';
		}

		// Unknown values fall back to `require`, the stricter of the two. A typo in a
		// settings payload must never quietly stop collecting waivers.
		$guest_waiver_mode = (string) ( $input['guest_waiver_mode'] ?? 'require' );
		if ( ! in_array( $guest_waiver_mode, [ 'require', 'pending' ], true ) ) {
			$guest_waiver_mode = 'require';
		}

		// Unknown values fall back to `warn`: a typo must never start turning
		// paying clients away.
		$open_balance_policy = (string) ( $input['open_balance_policy'] ?? 'warn' );
		if ( ! in_array( $open_balance_policy, [ 'warn', 'block_purchases', 'block_booking' ], true ) ) {
			$open_balance_policy = 'warn';
		}

		
		// stored `MM-DD`. Off and September 1 on the free build.
		$season_fee = [ 'season_fee_enabled' => false, 'season_fee_amount' => '0.00', 'season_fee_start' => '09-01' ];
		

		
		// back to `warn`, like the open-balance policy above.
		$document_expiry = [ 'document_expiry_policy' => 'warn', 'document_expiry_warn_days' => 30, 'document_expiry_name' => '', 'document_expiry_reminders' => '1' ];
		

		return [
			'guest_waiver_mode'            => $guest_waiver_mode,
			'open_balance_policy'          => $open_balance_policy,
			'cancellation_window_hours'    => absint( $input['cancellation_window_hours'] ?? 24 ),
			'cancel_refund_to'             => \GatherGrove\Booking\Services\RefundTerms::normalize_refund_to( (string) ( $input['cancel_refund_to'] ?? 'credit' ) ),
			// Rule 184: "nothing back" stores 0; a fee is 1–99 (anything else = 0).
			'late_cancel_fee_percent'      => self::sanitize_late_fee( $input ),
			'booking_page_id'              => absint( $input['booking_page_id'] ?? 0 ),
			'reminder_lead_minutes'        => min( 1440, absint( $input['reminder_lead_minutes'] ?? 60 ) ),
			'registration_close_value'     => absint( $input['registration_close_value'] ?? 0 ),
			'sub_request_space_id'         => absint( $input['sub_request_space_id'] ?? 0 ),
			'registration_close_unit'      => $reg_close_unit,
			'waitlist_accept_window_hours' => max( 1, absint( $input['waitlist_accept_window_hours'] ?? 12 ) ),
			'guest_booking_enabled'        => ! empty( $input['guest_booking_enabled'] ),
			'require_phone'                => ! empty( $input['require_phone'] ),
			'session_horizon_days'         => max( 30, min( 365, $horizon ) ),
			'instructor_walk_in_mode'      => $walk_in_mode,
			'application_fallback'         => $application_fallback,
			'intake_fallback'              => $intake_fallback,
		] + $season_fee + $document_expiry;
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * The late-cancel fee from the form: 0 unless "minus a fee" is chosen
	 * with 1–99 (rule 184).
	 *
	 * @param array<string, mixed> $input
	 */
	public static function sanitize_late_fee( array $input ): int {
		if ( 'fee' !== (string) ( $input['late_cancel_mode'] ?? ( isset( $input['late_cancel_fee_percent'] ) ? 'fee' : 'none' ) ) ) {
			return 0;
		}
		$fee = \GatherGrove\Booking\Services\RefundTerms::normalize_fee( $input['late_cancel_fee_percent'] ?? 0 );
		return $fee >= 100 ? 0 : $fee;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function get_options(): array {
		$stored = get_option( self::OPTION_NAME, [] );
		return is_array( $stored ) ? $stored : [];
	}
}
