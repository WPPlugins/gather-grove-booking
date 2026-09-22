<?php
/**
 * Registers the Booking settings section and fields.
 *
 * Option stored as array in 'gather_grove_booking'.
 * SettingsManager keys: booking.cancellation_window_hours,
 * booking.waitlist_accept_window_hours, booking.guest_booking_enabled,
 * booking.require_payment_at_booking, booking.require_phone,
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
			'cancellation_window_hours',
			esc_html__( 'Cancellation Window (hours)', 'gather-grove-booking' ),
			[ $this, 'render_cancellation_window_field' ],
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
			'require_payment_at_booking',
			esc_html__( 'Require Payment at Booking', 'gather-grove-booking' ),
			[ $this, 'render_require_payment_field' ],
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
	 * Cancellation window number input.
	 */
	public function render_cancellation_window_field(): void {
		$options = $this->get_options();
		$value   = absint( $options['cancellation_window_hours'] ?? 24 );

		printf(
			'<input type="number" id="gg_cancellation_window_hours" name="%s" value="%d" min="0" step="1" class="small-text" />',
			esc_attr( self::OPTION_NAME . '[cancellation_window_hours]' ),
			(int) $value
		);

		echo '<p class="description">' . esc_html__( 'How many hours before a session clients may cancel without penalty. Set to 0 to allow cancellation at any time.', 'gather-grove-booking' ) . '</p>';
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
	 * Require payment at booking checkbox.
	 */
	public function render_require_payment_field(): void {
		$options  = $this->get_options();
		$required = (bool) ( $options['require_payment_at_booking'] ?? true );

		printf(
			'<label><input type="checkbox" id="gg_require_payment_at_booking" name="%s" value="1" %s /> %s</label>',
			esc_attr( self::OPTION_NAME . '[require_payment_at_booking]' ),
			checked( $required, true, false ),
			esc_html__( 'Collect payment before confirming a booking', 'gather-grove-booking' )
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

		return [
			'cancellation_window_hours'    => absint( $input['cancellation_window_hours'] ?? 24 ),
			'registration_close_value'     => absint( $input['registration_close_value'] ?? 0 ),
			'registration_close_unit'      => $reg_close_unit,
			'waitlist_accept_window_hours' => max( 1, absint( $input['waitlist_accept_window_hours'] ?? 12 ) ),
			'guest_booking_enabled'        => ! empty( $input['guest_booking_enabled'] ),
			'require_payment_at_booking'   => ! empty( $input['require_payment_at_booking'] ),
			'require_phone'                => ! empty( $input['require_phone'] ),
			'session_horizon_days'         => max( 30, min( 365, $horizon ) ),
			'instructor_walk_in_mode'      => $walk_in_mode,
			'application_fallback'         => $application_fallback,
			'intake_fallback'              => $intake_fallback,
		];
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
