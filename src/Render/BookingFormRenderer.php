<?php
/**
 * BookingFormRenderer — the Elementor-free body of BookingFormWidget (works without
 * Elementor, 1.252.0).
 *
 * Moved verbatim out of BookingFormWidget::render() and its helpers. It renders from
 * a plain settings array, so three callers share ONE body: the Elementor widget
 * (passing get_settings_for_display()), the shortcode (passing its attributes
 * over {@see self::defaults()}), and the REST fragment endpoints.
 *
 * Original widget notes:
 * Elementor widget — booking form for a single session.
 *
 * Reads ?session_id=N from the query string, fetches the session + class
 * data, and renders the appropriate form (logged-in / guest / waitlist /
 * payment-required). Submission is handled by frontend JS POSTing to
 * /wp-json/gather-grove/v1/bookings — this widget never processes payment
 * server-side itself.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Elementor\DynamicTags\SiteTagHelper;
use GatherGrove\Booking\Elementor\Support\HostWidgetSettings;
use GatherGrove\Booking\Models\Booking;
use GatherGrove\Booking\Models\Session;
use GatherGrove\Booking\Models\Waitlist;
use GatherGrove\Booking\Frontend\AltPaymentChoice;
use GatherGrove\Booking\Frontend\SlidingAmountField;
use GatherGrove\Booking\Services\ApplicationGateService;
use GatherGrove\Booking\Services\CapacityService;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Booking\Services\PackageService;
use GatherGrove\Booking\Services\SubscribeAndBook;
use GatherGrove\Booking\Services\WaitlistService;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\SlidingBand;

final class BookingFormRenderer {

	use WidgetRendering;

	/**
	 * The settings a shortcode renders with when an attribute is left out —
	 * the widget's own control defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return Defaults\BookingFormDefaults::get();
	}

	/**
	 * Headless-render context, set by render_form_fragment() when the form is
	 * rendered outside Elementor (the booking-form REST endpoint that feeds the
	 * booking modal). Null in normal Elementor page rendering — render() then
	 * reads its inputs from $_GET as before.
	 *
	 * @var array{session_id:int, wl:int, t:string}|null
	 */
	private ?array $fragment_ctx = null;

	/**
	 * Captured during fragment rendering so render_form_fragment() can return
	 * the per-session JS config + packages alongside the HTML. The modal mount
	 * merges this into window.gatherGroveBooking instead of relying on the
	 * page-level inline scripts (a <script> injected via innerHTML never runs).
	 *
	 * @var array{config:array<string,mixed>, packages:array<int,array<string,mixed>>, title:string}|null
	 */
	private ?array $fragment_out = null;

	/**
	 * The placed "Modal host" widget instance's saved content settings, loaded
	 * from the page's Elementor data so the popup mirrors the studio's
	 * configured toggles / labels / button text / success message — not just
	 * its Style CSS (which already matches via the JS wrapper-chain rebuild).
	 * Empty array = no resolvable host → fall back to fragment defaults.
	 *
	 * @var array<string, mixed>
	 */
	private array $fragment_host_settings = [];

	/**
	 * The payment option that pays for just this class ("Pay for this class
	 * — $22.00"). 1.253.1: was "Drop-in", which Italian renders "Lezione
	 * singola" — the same words a studio uses for its one-class pack, so the
	 * picker offered "Lezione singola — 22,00 €" beside a "Lezione singola"
	 * package at 16 €.
	 */
	public static function dropin_option_label(): string {
		return LabelHelper::term_phrase(
			'class_singular',
			__( 'Pay for this class', 'gather-grove-booking' ),
			/* translators: %s: the studio's own singular class label, lowercase (e.g. "session") */
			__( 'Pay for this %s', 'gather-grove-booking' ),
			true
		);
	}

	/**
	 * What the booking form may ask the booker to pay, stamped on the form as
	 * `data-gg-pay` so client copy can match it (1.258.0):
	 *
	 *   'none'     — a free class with no sliding scale and no package that
	 *                covers it: nothing is ever payable, so the waiver-first
	 *                note must not promise a payment step.
	 *   'maybe'    — $0 is possible but so is paying: a sliding scale that
	 *                allows free, or a free class a package covers.
	 *   'required' — a priced class, or a sliding scale whose floor is above $0.
	 *
	 * Pure so it can be pinned without WordPress.
	 *
	 * @param float $price            The drop-in price of the session.
	 * @param bool  $sliding          The class is on a sliding scale (rule 135).
	 * @param bool  $allows_free      The sliding scale allows $0.
	 * @param bool  $packages_offered A package can pay for this class in this build.
	 */
	public static function pay_state( float $price, bool $sliding, bool $allows_free, bool $packages_offered ): string {
		if ( $sliding ) {
			return $allows_free ? 'maybe' : 'required';
		}
		if ( $price > 0.0 ) {
			return 'required';
		}

		return $packages_offered ? 'maybe' : 'none';
	}

	/**
	 * The help line under the seats stepper (rule 130), built from what is
	 * true for this class (1.258.0). Package credits are mentioned only when
	 * a package can actually pay for the class in this build; per-seat price
	 * and refunds only when there is a price (or a sliding scale). A free
	 * class with no packages just says how many seats can be booked.
	 *
	 * @param int  $max              Most seats bookable together.
	 * @param bool $priced           Price > 0, or the class is on a sliding scale.
	 * @param bool $packages_offered A package can pay for this class in this build.
	 */
	public static function seats_hint( int $max, bool $priced, bool $packages_offered ): string {
		if ( $priced && $packages_offered ) {
			/* translators: %d: maximum allowed seats per booking on this session */
			return sprintf( __( 'Book up to %d seats together — the price is per seat, package credits debit per seat, and refunds restore all seats from this booking.', 'gather-grove-booking' ), $max );
		}
		if ( $priced ) {
			/* translators: %d: maximum allowed seats per booking on this session */
			return sprintf( __( 'Book up to %d seats together — the price is per seat, and refunds restore all seats from this booking.', 'gather-grove-booking' ), $max );
		}
		if ( $packages_offered ) {
			/* translators: %d: maximum allowed seats per booking on this session */
			return sprintf( __( 'Book up to %d seats together — package credits debit per seat and refunds restore all seats from this booking.', 'gather-grove-booking' ), $max );
		}

		/* translators: %d: maximum allowed seats per booking on this session */
		return sprintf( __( 'Book up to %d seats together.', 'gather-grove-booking' ), $max );
	}

	/**
	 * Whether any package can pay for this class in this build — true only
	 * stripped from the free one, where this is always false). Targeting is
	 * read with no client (`is_valid` is the class targeting, not
	 * ownership), so a guest and a member get the same answer. Memoised per
	 * class for the request: the form tag and the seats stepper both ask.
	 *
	 * @param int $class_id The ggrove_class post id.
	 */
	private static function packages_offered( int $class_id ): bool {
		static $memo = [];
		if ( isset( $memo[ $class_id ] ) ) {
			return $memo[ $class_id ];
		}

		$offered = false;
		

		$memo[ $class_id ] = $offered;
		return $offered;
	}

	/**
	 * True when a field label is blank or tells the person the field may be
	 * skipped — in English or in the site language (1.253.1: an Italian
	 * studio's default "Telefono (facoltativo)" was kept on a REQUIRED phone
	 * field, so the browser stopped a guest with "Please fill out this field"
	 * under a label that said optional).
	 */
	public static function label_says_optional( string $label ): bool {
		$label = trim( $label );
		if ( '' === $label ) {
			return true;
		}
		if ( $label === __( 'Phone (optional)', 'gather-grove-booking' ) ) {
			return true;
		}
		$words = array_unique(
			[
				'optional',
				/* translators: the word that marks a form field as one the person may leave blank, as in "Phone (optional)" */
				_x( 'optional', 'form field may be left blank', 'gather-grove-booking' ),
			]
		);
		foreach ( $words as $word ) {
			if ( '' !== $word && false !== mb_stripos( $label, $word ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Renders the booking form HTML headlessly (no Elementor editor context),
	 * for the booking-form REST endpoint that feeds the booking modal. The
	 * gate logic (enrollment / membership / waiver / waitlist-offer / already
	 * booked) and all sub-renderers are reused verbatim from render() — modal
	 * hosting is a render mode, not a fork.
	 *
	 * @param int    $session_id Resolved gg_sessions.id.
	 * @param int    $wl_id      Waitlist row id for a signed offer (0 = none).
	 * @param string $wl_token   Signed offer token paired with $wl_id.
	 * @param int    $host_post  Post ID hosting the placed "Modal host" widget (0 = none).
	 * @param string $host_el    Elementor element id of that widget (loads its saved content settings).
	 * @return array{html:string, title:string, config:array<string,mixed>, packages:array<int,array<string,mixed>>}
	 */
	public static function render_form_fragment( int $session_id, int $wl_id = 0, string $wl_token = '', int $host_post = 0, string $host_el = '' ): array {
		$widget               = new static();
		$widget->fragment_ctx = [
			'session_id' => $session_id,
			'wl'         => $wl_id,
			't'          => $wl_token,
		];
		$widget->fragment_host_settings = HostWidgetSettings::load( $host_post, $host_el );
		$widget->fragment_out = [
			'config'   => [],
			'packages' => [],
			'title'    => '',
		];

		// The buffer opens and closes on one straight-line path. render() runs
		// third-party template code, so the catch discards the buffer before
		// rethrowing — a throw can never leak an open buffer into the REST
		// response.
		ob_start();
		try {
			$widget->render();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		$html = (string) ob_get_clean();

		$out = $widget->fragment_out ?? [ 'config' => [], 'packages' => [], 'title' => '' ];

		return [
			'html'     => $html,
			'title'    => (string) ( $out['title'] ?? '' ),
			'config'   => (array) ( $out['config'] ?? [] ),
			'packages' => (array) ( $out['packages'] ?? [] ),
		];
	}

	/**
	 * Default Form-settings values for headless rendering, mirroring the
	 * Elementor control defaults in register_content_controls(). Used when the
	 * widget renders outside an Elementor data context (no saved settings).
	 *
	 * @return array<string, mixed>
	 */
	private function fragment_default_settings(): array {
		return [
			// The modal header already shows the class name as the dialog
			// heading, so the form's own title would just duplicate it.
			'form_title'            => __( 'Complete Your Booking', 'gather-grove-booking' ),
			'show_title'            => '',
			'show_session_summary'  => 'yes',
			'show_phone'            => 'yes',
			'show_notes'            => 'yes',
			'show_promo_code'       => 'yes',
			'guest_booking_allowed' => SettingsManager::get( 'booking.guest_booking_enabled', true ) ? 'yes' : '',
			'success_message'       => __( 'Your booking is confirmed! Check your email for details and to set up your account.', 'gather-grove-booking' ),
			// No redirect in modal mode — the modal closes and the schedule
			// fragment refreshes instead (see the schedule modal handler).
			'redirect_on_success'   => '',
			'success_redirect_url'  => [ 'url' => '', 'is_external' => false, 'nofollow' => false ],
			'label_first_name'      => __( 'First Name', 'gather-grove-booking' ),
			'label_last_name'       => __( 'Last Name', 'gather-grove-booking' ),
			'label_email'           => __( 'Email Address', 'gather-grove-booking' ),
			'label_phone'           => __( 'Phone (optional)', 'gather-grove-booking' ),
			'label_notes'           => __( 'Notes (optional)', 'gather-grove-booking' ),
			'submit_button_text'    => __( 'Confirm Booking', 'gather-grove-booking' ),
		];
	}

	/**
	 * Modal-host marker. Renders nothing visible — just a hidden node carrying
	 * the per-instance Style scope so the body-mounted booking popup can rebuild
	 * this widget's {{WRAPPER}} chain around the fetched form and inherit its
	 * Style CSS. Mirrors AppointmentBookingWidget::render_modal_host().
	 *
	 * {{WRAPPER}} expands to EITHER `.elementor-element-{id} …` (short form) OR
	 * `.elementor-{post} .elementor-element.elementor-element-{id} …` (long
	 * form) depending on the Elementor build, so we hand the JS both halves:
	 * data-gg-style-scope = the element-id class, data-gg-style-doc = the
	 * document wrapper class. See gg-booking-booking-core.js → openBookingModal().
	 */
	private function render_modal_host(): void {
		// NOT routed through gg_widget_wrapper_open(): hidden JS mount, not a palette-bearing surface.
		// data-gg-host-el / -post let the modal JS pass this widget's identity to
		// the booking-form REST endpoint so the popup inherits its saved content
		// settings (toggles / labels / button text / success message), not just CSS.
		// Document id = the page OR Theme Builder template that owns this widget,
		// NOT get_the_ID() (which is the queried class/location on a template and
		// would point the popup's settings-load + CSS scope at the wrong post).
		echo wp_kses( sprintf(
			'<div class="gg-booking-widget-inner gg-booking-booking-modal-host" data-gg-booking-host="1" data-gg-style-scope="elementor-element-%1$s" data-gg-style-doc="elementor-%2$d" data-gg-host-el="%1$s" data-gg-host-post="%2$d" hidden aria-hidden="true"></div>',
			esc_attr( (string) $this->get_id() ),
			(int) HostWidgetSettings::current_document_id()
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
	}

	private function render_editor_placeholder( bool $is_host = false ): void {
		$settings = $this->get_settings_for_display();
		$state    = $this->gg_preview_state( $settings );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		// Modal-host mode shows the form placeholder so the Style tab is usable
		// in-canvas; a small note tells the studio this instance is invisible on
		// the live page and only skins the "Book" popup.
		if ( $is_host ) {
			echo '<p class="gg-booking-host-note">' . esc_html__( 'Modal host — invisible on the live page. Style this form to skin the "Book" popup that opens from a Schedule or Sessions List on the same page.', 'gather-grove-booking' ) . '</p>';
		}
		// Force-state preview class (gg-force-hover / -focus) on the wrapper that
		// surrounds EVERY preview state, so descendant fields/buttons (form,
		// enrollment, gate, waitlist) show the state without interaction. Editor
		// only — the Kit builders pair their state selectors with a .gg-force-*
		// ancestor variant; empty on Normal / off the editor.
		$wrapper_class = trim( 'gg-booking-booking-form-wrapper ' . $this->gg_interactive_state_class( $settings ) );
		echo '<div class="' . esc_attr( $wrapper_class ) . '">';

		// Live-preview state switcher (rule 117). The booking form has several
		// mutually-exclusive states a studio can't otherwise see in the editor
		// (enrollment panel, gates, waitlist). The Content → Editor Preview
		// control picks which one renders here so each is styleable. The front
		// end is unaffected — it resolves the real state at request time.
		if ( 'form' !== $state ) {
			switch ( $state ) {
				case 'enrollment':
					$this->render_preview_enrollment();
					break;
				case 'members':
					$this->render_preview_gate( 'members' );
					break;
				case 'login':
					$this->render_preview_gate( 'login' );
					break;
				case 'waitlist':
					$this->render_preview_waitlist( $settings );
					break;
			}
			echo '</div>'; // .gg-booking-booking-form-wrapper
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		$show_title   = ( $settings['show_title'] ?? 'yes' ) === 'yes';
		$form_title   = sanitize_text_field( $settings['form_title'] ?? '' );
		$show_summary = ( $settings['show_session_summary'] ?? 'yes' ) === 'yes';
		$show_phone   = ( $settings['show_phone'] ?? 'yes' ) === 'yes';
		$show_notes   = ( $settings['show_notes'] ?? 'yes' ) === 'yes';
		$show_promo   = ( $settings['show_promo_code'] ?? 'yes' ) === 'yes';

		echo '<div class="gg-booking-booking-form">';

		// Form title. Fallback honours the studio's Classes label override
		// (rule 124) so "Book a Class" becomes "Book a Gathering" without
		// the studio touching the widget Title field.
		if ( $show_title ) {
			$display_title = ! empty( $form_title )
				? $form_title
				: sprintf(
					/* translators: %s: singular label e.g. "Class" or "Gathering" */
					__( 'Book a %s', 'gather-grove-booking' ),
					LabelHelper::class_singular()
				);
			echo '<h2 class="gg-booking-booking-form__title">' . esc_html( $display_title ) . '</h2>';
		}

		// Session summary.
		if ( $show_summary ) {
			echo '<div class="gg-booking-booking-form__summary">';
			echo '<strong>' . esc_html__( 'Sunrise Vinyasa', 'gather-grove-booking' ) . '</strong><br>';
			echo esc_html__( 'Monday · 7:00 AM · 60 min · Studio A', 'gather-grove-booking' );
			echo '</div>';
		}

		// First/Last name row.
		$first_label = (string) ( $settings['label_first_name'] ?? __( 'First Name', 'gather-grove-booking' ) );
		$last_label  = (string) ( $settings['label_last_name'] ?? __( 'Last Name', 'gather-grove-booking' ) );

		echo '<div class="gg-booking-booking-form__row--names">';

		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label">' . esc_html( $first_label ) . '</label>';
		echo '<input type="text" class="gg-booking-booking-form__input" value="' . esc_attr__( 'Jane', 'gather-grove-booking' ) . '" disabled>';
		echo '</div>';

		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label">' . esc_html( $last_label ) . '</label>';
		echo '<input type="text" class="gg-booking-booking-form__input" value="' . esc_attr__( 'Smith', 'gather-grove-booking' ) . '" disabled>';
		echo '</div>';

		echo '</div>';

		// Remaining fields — labels honour the studio's Field Label overrides
		// so the editor preview tracks the controls (rule 117).
		$dummy_fields = [
			[ (string) ( $settings['label_email'] ?? __( 'Email Address', 'gather-grove-booking' ) ), 'email', 'jane@example.com', true ],
			[ (string) ( $settings['label_phone'] ?? __( 'Phone (optional)', 'gather-grove-booking' ) ), 'text', '(555) 123-4567', $show_phone ],
			[ (string) ( $settings['label_notes'] ?? __( 'Notes (optional)', 'gather-grove-booking' ) ), 'text', '', $show_notes ],
		];

		foreach ( $dummy_fields as $field ) {
			if ( ! $field[3] ) {
				continue;
			}
			echo '<div class="gg-booking-booking-form__field">';
			echo '<label class="gg-booking-booking-form__label">' . esc_html( $field[0] ) . '</label>';
			echo '<input type="' . esc_attr( $field[1] ) . '" class="gg-booking-booking-form__input" value="' . esc_attr( $field[2] ) . '" disabled>';
			echo '</div>';
		}

		// Group booking seats stepper preview (v0.7.65). Always visible in
		// the editor regardless of class-level config so studios can style
		// the surface; renders conditionally on the live frontend.
		echo '<div class="gg-booking-booking-form__field gg-booking-form__field--group">';
		echo '<label class="gg-booking-booking-form__label">' . esc_html__( 'Number of seats', 'gather-grove-booking' ) . '</label>';
		echo '<input type="number" class="gg-booking-booking-form__input gg-booking-form__input--group-size" value="2" min="1" max="4" disabled />';
		echo '<p class="gg-booking-form__help">' . esc_html__( 'Book up to 4 seats together.', 'gather-grove-booking' ) . '</p>';
		// Me + Guests: one guest row previewed so studios can style the
		// inputs; live rows are cloned per extra seat by initGuestFields().
		echo '<div class="gg-booking-form__guests">';
		echo '<p class="gg-booking-form__label" style="margin-bottom:4px;">' . esc_html__( 'Who are the other seats for?', 'gather-grove-booking' ) . '</p>';
		echo '<div class="gg-booking-form__guest-row" style="display:flex;gap:8px;margin:6px 0;flex-wrap:wrap;">';
		echo '<input type="text" class="gg-booking-booking-form__input" style="flex:1 1 45%;" placeholder="' . esc_attr__( 'Seat 2 — guest name (required)', 'gather-grove-booking' ) . '" disabled />';
		echo '<input type="email" class="gg-booking-booking-form__input" style="flex:1 1 45%;" placeholder="' . esc_attr__( 'Guest email (optional)', 'gather-grove-booking' ) . '" disabled />';
		echo '</div>';
		echo '</div>';
		echo '</div>';

		// Family Accounts member selector preview. Shown in the editor so studios
		// can style it (unless the picker toggle is off); renders on the frontend
		
		// SWITCHER off-value is '' not 'no' — test the explicit 'yes' (see the
		// matching guard in render() so the editor preview honours the toggle).
		if ( 'yes' === ( $settings['show_household_selector'] ?? 'yes' ) ) {
			\GatherGrove\Booking\Frontend\HouseholdSelector::render_editor_sample( true );
		}

		// Payment options dropdown.
		echo '<div class="gg-booking-booking-payment-options">';
		echo '<label>' . esc_html__( 'Payment Method', 'gather-grove-booking' ) . '</label>';
		echo '<select class="gg-booking-select" disabled>';
		echo '<optgroup label="' . esc_attr__( 'Your Credits', 'gather-grove-booking' ) . '">';
		echo '<option>' . esc_html__( 'Monthly Unlimited — Unlimited sessions', 'gather-grove-booking' ) . '</option>';
		echo '</optgroup>';
		echo '<optgroup label="' . esc_attr__( 'Pay Now', 'gather-grove-booking' ) . '">';
		echo '<option>' . esc_html( sprintf( /* translators: %s: sample price */ __( 'Drop-in — %s', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site( 18.00 ) ) ) . '</option>';
		echo '</optgroup>';
		echo '</select>';
		echo '</div>';

		// Promo code row.
		if ( $show_promo ) {
			echo '<div class="gg-booking-promo-row">';
			echo '<div class="gg-booking-promo-input-wrap">';
			echo '<input type="text" class="gg-booking-input gg-booking-promo-input" placeholder="' . esc_attr__( 'Gift card or promo code', 'gather-grove-booking' ) . '" disabled>';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-promo-apply-btn" disabled>' . esc_html__( 'Apply', 'gather-grove-booking' ) . '</button>';
			echo '</div>';
			echo '</div>';
		}

		// Stripe card placeholder.
		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label">' . esc_html__( 'Card Details', 'gather-grove-booking' ) . '</label>';
		echo '<div class="gg-booking-booking-form__input gg-booking-booking-form__input--card">' . esc_html__( '•••• •••• •••• 4242', 'gather-grove-booking' ) . '</div>';
		echo '</div>';

		// For someone else toggle.
		echo '<div class="gg-booking-for-someone-wrapper">';
		echo '<label class="gg-booking-toggle-label">';
		echo '<input type="checkbox" disabled>';
		echo '<span>' . esc_html__( 'Send this as a gift to someone else', 'gather-grove-booking' ) . '</span>';
		echo '</label>';
		echo '</div>';

		// T&Cs.
		echo '<div class="gg-booking-tnc-wrapper">';
		echo '<label class="gg-booking-tnc-label">';
		echo '<input type="checkbox" disabled>';
		echo '<span>' . esc_html__( 'I agree to the Terms & Conditions', 'gather-grove-booking' ) . '</span>';
		echo '</label>';
		echo '</div>';

		// Cancellation policy.
		echo '<div class="gg-booking-cancellation-policy">';
		echo esc_html__( 'Cancellations made less than 24 hours before class start are non-refundable. Please cancel in advance to release your spot for other students.', 'gather-grove-booking' );
		echo '</div>';

		// Submit button — mirrors the live render's label override.
		$submit_label = (string) ( $settings['submit_button_text'] ?? __( 'Confirm Booking', 'gather-grove-booking' ) );
		echo '<button type="button" class="gg-booking-booking-form__submit gg-booking-btn gg-booking-btn--primary" disabled>' . esc_html( $submit_label ) . '</button>';

		echo '</div>'; // gg-booking-booking-form
		echo '</div>'; // gg-booking-booking-form-wrapper
		echo '</div>'; // gg-booking-widget-inner
	}

	/**
	 * Editor-only preview of the enrollment-panel state (rule 117 live preview).
	 * Mirrors render_enrollment_panel()'s markup with sample data so the
	 * Enrollment Panel style controls act on a visible surface in the canvas.
	 */
	private function render_preview_enrollment(): void {
		echo '<div class="gg-booking-enrollment-panel">';
		echo '<div class="gg-booking-enrollment-panel__header">';
		echo '<h3 class="gg-booking-enrollment-panel__title">' . esc_html__( 'Beginner Pottery — 6-Week Course', 'gather-grove-booking' ) . '</h3>';
		echo '<p class="gg-booking-enrollment-panel__subtitle">' . esc_html__( '6-session course', 'gather-grove-booking' ) . '</p>';
		echo '</div>';
		echo '<div class="gg-booking-enrollment-panel__price">';
		echo '<span class="gg-booking-enrollment-panel__price-label">' . esc_html__( 'Course Price', 'gather-grove-booking' ) . '</span>';
		echo '<span class="gg-booking-enrollment-panel__price-value">$240.00</span>';
		echo '</div>';
		echo '<p class="gg-booking-enrollment-panel__note">' . esc_html__( 'Open enrollment — you can join after the course has started. Full course price applies.', 'gather-grove-booking' ) . '</p>';
		echo '<div class="gg-booking-enrollment-form">';
		// Sample PWYW input so the field is visible to style in the editor
		// when a studio enables Pay-What-You-Want on an enrollment course
		// (rule 135). The published page only renders this when the toggle is on.
		echo '<div class="gg-booking-form-row gg-booking-form__field--pwyw">';
		echo '<label>' . esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Amount (%s)', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site_symbol() ) ) . '</label>';
		echo '<input type="number" class="gg-booking-form__input--pwyw" value="240.00" step="0.01" min="0.50" disabled>';
		echo '<p class="gg-booking-form__help">' . esc_html( sprintf( /* translators: %s: sample amount */ __( 'Pay %s or more for the whole course.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site( 120.00 ) ) ) . '</p>';
		echo '</div>';
		echo '<div class="gg-booking-enrollment-form__actions">';
		// Not disabled: the live button's :disabled state uses cursor:wait
		// ("loading"), which is misleading on a static style preview.
		echo '<button type="button" class="gg-booking-button gg-booking-button--primary">' . esc_html__( 'Enroll in this course', 'gather-grove-booking' ) . '</button>';
		echo '</div>';
		echo '</div>';
		echo '</div>'; // .gg-booking-enrollment-panel
	}

	/**
	 * Editor-only preview of a gate state (rule 117 live preview). Mirrors
	 * render_membership_gate() / render_login_gate() markup so the shared
	 * gate CSS is visible while styling. The live page resolves the real gate.
	 *
	 * @param string $type 'members' | 'login'
	 */
	private function render_preview_gate( string $type ): void {
		if ( 'login' === $type ) {
			echo '<div class="gg-booking-membership-gate gg-booking-membership-gate--login" role="region">';
			echo '<div class="gg-booking-membership-gate__icon" aria-hidden="true">&#128274;</div>';
			echo '<h3 class="gg-booking-membership-gate__title">' . esc_html__( 'Log In to Book', 'gather-grove-booking' ) . '</h3>';
			echo '<p class="gg-booking-membership-gate__message">' . esc_html__( 'Booking requires an account. Please log in or create one to continue.', 'gather-grove-booking' ) . '</p>';
			echo '<div class="gg-booking-membership-gate__actions">';
			echo '<a class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'Log In', 'gather-grove-booking' ) . '</a>';
			echo '<a class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'Create account', 'gather-grove-booking' ) . '</a>';
			echo '</div>';
			echo '</div>';
			return;
		}

		echo '<div class="gg-booking-membership-gate gg-booking-membership-gate--members" role="region">';
		echo '<div class="gg-booking-membership-gate__icon" aria-hidden="true">&#9733;</div>';
		echo '<h3 class="gg-booking-membership-gate__title">' . esc_html__( 'Membership Required', 'gather-grove-booking' ) . '</h3>';
		// Sample plan link (non-navigating) so the new __plan-link style previews.
		echo '<p class="gg-booking-membership-gate__message">';
		printf(
			/* translators: %s: sample membership plan name */
			esc_html__( 'This class is reserved for members on the %s plan.', 'gather-grove-booking' ),
			'<a class="gg-booking-membership-gate__plan-link" href="#">' . esc_html__( 'Unlimited Membership', 'gather-grove-booking' ) . '</a>'
		);
		echo '</p>';
		echo '<div class="gg-booking-membership-gate__actions">';
		echo '<a class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'View Memberships', 'gather-grove-booking' ) . '</a>';
		echo '<a class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'My Account', 'gather-grove-booking' ) . '</a>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Editor-only preview of the waitlist-join state (rule 117 live preview).
	 * The waitlist form reuses the shared Fields / Typography controls plus the
	 * secondary button style, so this sample lets studios see that surface.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_preview_waitlist( array $settings ): void {
		$first = (string) ( $settings['label_first_name'] ?? __( 'First Name', 'gather-grove-booking' ) );
		$last  = (string) ( $settings['label_last_name'] ?? __( 'Last Name', 'gather-grove-booking' ) );
		$email = (string) ( $settings['label_email'] ?? __( 'Email Address', 'gather-grove-booking' ) );

		echo '<div class="gg-booking-booking-form">';
		echo '<div class="gg-booking-notice gg-booking-notice--info">' . esc_html__( "This class is full. Join the waitlist and we'll notify you if a spot opens up.", 'gather-grove-booking' ) . '</div>';
		echo '<div class="gg-booking-booking-form__row--names">';
		echo '<div class="gg-booking-booking-form__field"><label class="gg-booking-booking-form__label">' . esc_html( $first ) . '</label><input type="text" class="gg-booking-booking-form__input" value="' . esc_attr__( 'Jane', 'gather-grove-booking' ) . '" disabled></div>';
		echo '<div class="gg-booking-booking-form__field"><label class="gg-booking-booking-form__label">' . esc_html( $last ) . '</label><input type="text" class="gg-booking-booking-form__input" value="' . esc_attr__( 'Smith', 'gather-grove-booking' ) . '" disabled></div>';
		echo '</div>';
		echo '<div class="gg-booking-booking-form__field"><label class="gg-booking-booking-form__label">' . esc_html( $email ) . '</label><input type="email" class="gg-booking-booking-form__input" value="jane@example.com" disabled></div>';
		echo '<button type="button" class="gg-booking-booking-form__submit gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'Join Waitlist', 'gather-grove-booking' ) . '</button>';
		echo '</div>'; // .gg-booking-booking-form
	}

	/**
	 * @param array<string, mixed>                                       $settings
	 * @param array{first_name?:string,last_name?:string,email?:string}  $prefill  Optional overrides (used when the visitor arrived with a valid waitlist offer token).
	 */
	private function render_booking_fields( array $settings, array $prefill = [] ): void {
		global $wpdb;

		$is_logged_in = is_user_logged_in();
		$user         = $is_logged_in ? wp_get_current_user() : null;

		// Pre-fill phone from gg_clients for logged-in users.
		$phone = '';
		if ( $is_logged_in && $user ) {
			$client_row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT phone FROM %i WHERE user_id = %d",
					DbTables::clients(),
					(int) $user->ID
				)
			);
			$phone = $client_row && ! empty( $client_row->phone ) ? (string) $client_row->phone : '';
		}

		$first_name = $user ? (string) get_user_meta( (int) $user->ID, 'first_name', true ) : '';
		$last_name  = $user ? (string) get_user_meta( (int) $user->ID, 'last_name', true ) : '';

		// Token-verified waitlist offer overrides — applied last so they win
		// over blank user meta for guests arriving via the email link.
		if ( ! empty( $prefill['first_name'] ) ) {
			$first_name = (string) $prefill['first_name'];
		}
		if ( ! empty( $prefill['last_name'] ) ) {
			$last_name = (string) $prefill['last_name'];
		}
		$prefill_email = ! empty( $prefill['email'] ) ? (string) $prefill['email'] : '';

		echo '<div class="gg-booking-booking-form__row--names">';

		// First Name — pre-filled from user meta when available; always editable.
		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label" for="gg-booking-guest-first-name">' . esc_html( (string) ( $settings['label_first_name'] ?? __( 'First Name', 'gather-grove-booking' ) ) ) . '</label>';
		echo '<input type="text" id="gg-booking-guest-first-name" name="guest_first_name" class="gg-booking-booking-form__input" value="' . esc_attr( $first_name ) . '" required />';
		echo '</div>';

		// Last Name — pre-filled from user meta when available; always editable.
		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label" for="gg-booking-guest-last-name">' . esc_html( (string) ( $settings['label_last_name'] ?? __( 'Last Name', 'gather-grove-booking' ) ) ) . '</label>';
		echo '<input type="text" id="gg-booking-guest-last-name" name="guest_last_name" class="gg-booking-booking-form__input" value="' . esc_attr( $last_name ) . '" required />';
		echo '</div>';

		echo '</div>';

		// Email — pre-filled when logged in, or from the waitlist offer row
		// when a valid token unlocked the form. Offer prefill wins so the
		// held-seat match (Step 4b in BookingService) finds the original
		// waitlist row by guest_email regardless of which WP account (if
		// any) is logged in on the device where the email was opened.
		if ( '' !== $prefill_email ) {
			$email_value = $prefill_email;
		} elseif ( $user ) {
			$email_value = (string) $user->user_email;
		} else {
			$email_value = '';
		}
		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label" for="gg-booking-guest-email">' . esc_html( (string) ( $settings['label_email'] ?? '' ) ) . '</label>';
		echo '<input type="email" id="gg-booking-guest-email" name="guest_email" class="gg-booking-booking-form__input" value="' . esc_attr( $email_value ) . '" required />';
		echo '</div>';

		// Phone — pre-filled from gg_clients for logged-in users. When the studio
		// has booking.require_phone on (default), the field is always shown and
		// required (the requirement overrides the widget's Show Phone toggle —
		// otherwise hiding the field would make every booking fail server-side).
		$require_phone = (bool) SettingsManager::get( 'booking.require_phone', true );
		if ( $require_phone || 'yes' === ( $settings['show_phone'] ?? 'yes' ) ) {
			$phone_label = (string) ( $settings['label_phone'] ?? '' );
			if ( $require_phone && self::label_says_optional( $phone_label ) ) {
				// The default label reads "Phone (optional)" — swap it for a plain
				// required label, but keep any custom label that doesn't say so.
				$phone_label = __( 'Phone', 'gather-grove-booking' );
			}
			echo '<div class="gg-booking-booking-form__field">';
			echo '<label class="gg-booking-booking-form__label" for="gg-booking-guest-phone">' . esc_html( $phone_label ) . '</label>';
			printf(
				'<input type="tel" id="gg-booking-guest-phone" name="guest_phone" class="gg-booking-booking-form__input" value="%s"%s />',
				esc_attr( $phone ),
				$require_phone ? ' required' : ''
			);
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_notes'] ?? 'yes' ) ) {
			echo '<div class="gg-booking-booking-form__field">';
			echo '<label class="gg-booking-booking-form__label" for="gg-booking-notes">' . esc_html( (string) ( $settings['label_notes'] ?? '' ) ) . '</label>';
			echo '<textarea id="gg-booking-notes" name="notes" class="gg-booking-booking-form__input" rows="3"></textarea>';
			echo '</div>';
		}

		// "Keep me posted" (Services\CheckoutConsent) — guests only; a member
		// manages this in their account. Starts the way the studio set it.
		if ( ! $is_logged_in ) {
			echo '<div class="gg-booking-booking-form__field gg-booking-booking-form__field--optin">';
			echo '<input type="hidden" name="' . esc_attr( \GatherGrove\Booking\Services\CheckoutConsent::FIELD_PRESENT ) . '" value="1" />';
			echo '<label class="gg-booking-tnc-label">';
			echo '<input type="checkbox" id="gg-booking-marketing-opt-in" name="' . esc_attr( \GatherGrove\Booking\Services\CheckoutConsent::FIELD ) . '" value="1"' . checked( \GatherGrove\Booking\Services\CheckoutConsent::default_checked(), true, false ) . '>';
			echo '<span>' . esc_html__( 'Keep me posted about classes and events', 'gather-grove-booking' ) . '</span>';
			echo '</label>';
			echo '</div>';
		}
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function render_waitlist_form( int $session_id, array $settings ): void {
		$is_logged_in = is_user_logged_in();
		$user         = $is_logged_in ? wp_get_current_user() : null;

		echo '<input type="hidden" name="session_id" value="' . esc_attr( (string) $session_id ) . '" />';
		echo '<input type="hidden" name="action_type" value="waitlist" />';

		$wl_first = $user ? (string) get_user_meta( (int) $user->ID, 'first_name', true ) : '';
		$wl_last  = $user ? (string) get_user_meta( (int) $user->ID, 'last_name', true ) : '';

		echo '<div class="gg-booking-booking-form__row--names">';

		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label" for="gg-booking-wl-first-name">' . esc_html( (string) ( $settings['label_first_name'] ?? __( 'First Name', 'gather-grove-booking' ) ) ) . '</label>';
		echo '<input type="text" id="gg-booking-wl-first-name" name="guest_first_name" class="gg-booking-booking-form__input" value="' . esc_attr( $wl_first ) . '" required />';
		echo '</div>';

		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label" for="gg-booking-wl-last-name">' . esc_html( (string) ( $settings['label_last_name'] ?? __( 'Last Name', 'gather-grove-booking' ) ) ) . '</label>';
		echo '<input type="text" id="gg-booking-wl-last-name" name="guest_last_name" class="gg-booking-booking-form__input" value="' . esc_attr( $wl_last ) . '" required />';
		echo '</div>';

		echo '</div>';

		echo '<div class="gg-booking-booking-form__field">';
		echo '<label class="gg-booking-booking-form__label" for="gg-booking-wl-email">' . esc_html( (string) ( $settings['label_email'] ?? '' ) ) . '</label>';
		echo '<input type="email" id="gg-booking-wl-email" name="guest_email" class="gg-booking-booking-form__input" value="' . esc_attr( $user ? $user->user_email : '' ) . '" required />';
		echo '</div>';

		echo '<button type="submit" class="gg-booking-booking-form__submit gg-booking-btn gg-booking-btn--secondary">';
		echo esc_html__( 'Join Waitlist', 'gather-grove-booking' );
		echo '</button>';
	}

	/**
	 * "You're booked (N seats) — Add seats" (rule 182). Replaces the old dead
	 * end — an already-booked viewer was only offered "send this as a gift".
	 * The offer (seats left, price, household members, packs, credit, packs
	 * to buy) is rendered as JSON for the add-seats panel in the booking JS;
	 * when seats cannot be added the reason is said plainly instead. The gift
	 * toggle below stays for booking a friend their own seat.
	 *
	 * `?gg_add_seats=1` (the My Account "Add seats" link) opens the panel.
	 */
	private function render_add_seats( int $session_id, int $client_id ): void {
		$booking_id = \GatherGrove\Booking\Services\AddSeats::booking_for( $session_id, $client_id );
		$offer      = $booking_id > 0
			? \GatherGrove\Booking\REST\Controllers\SeatsController::options_for( $booking_id, $client_id )
			: [ 'ok' => false, 'seats' => 1, 'message' => '' ];
		$seats      = max( 1, (int) ( $offer['seats'] ?? 1 ) );

		echo '<div class="gg-booking-notice gg-booking-notice--info gg-booking-add-seats" style="margin-bottom:16px;"';
		if ( ! empty( $offer['ok'] ) ) {
			$offer['i18n'] = self::add_seats_i18n();
			echo ' data-gg-add-seats="' . esc_attr( (string) wp_json_encode( $offer ) ) . '"';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a UI hint, nothing is changed.
			echo ! empty( $_GET['gg_add_seats'] ) ? ' data-open="1"' : '';
		}
		echo '>';
		echo '<strong>' . wp_kses(
			sprintf(
				/* translators: %s: number of seats on the booking, wrapped in a span */
				_n( 'You\'re booked (%s seat).', 'You\'re booked (%s seats).', $seats, 'gather-grove-booking' ),
				'<span data-gg-add-seats-count>' . (int) $seats . '</span>'
			),
			[ 'span' => [ 'data-gg-add-seats-count' => [] ] ]
		) . '</strong> ';

		if ( ! empty( $offer['ok'] ) ) {
			echo esc_html__( 'Bringing someone? Add seats to your booking.', 'gather-grove-booking' ) . ' ';
			echo '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-add-seats__open" data-gg-add-seats-open>' . esc_html__( 'Add seats', 'gather-grove-booking' ) . '</button>';
			echo '<div class="gg-booking-add-seats__panel" hidden></div>';
			// Added seats follow the class's refund terms (rule 184).
			echo wp_kses_post( \GatherGrove\Booking\Services\RefundTerms::render_html( \GatherGrove\Booking\Services\RefundTerms::class_for_session( $session_id ) ) );
		} elseif ( '' !== (string) ( $offer['message'] ?? '' ) ) {
			echo esc_html( (string) $offer['message'] ) . ' ';
		}
		echo '<div class="gg-booking-add-seats__feedback" role="status" style="display:none;"></div>';
		echo '<p style="margin:8px 0 0;">' . esc_html__( 'To book someone their own seat as a gift instead, use the form below.', 'gather-grove-booking' ) . '</p>';
		echo '</div>';
	}

	/** Translated strings for the add-seats panel (rule 182). @return array<string, string> */
	private static function add_seats_i18n(): array {
		return [
			'howMany'        => __( 'How many more seats?', 'gather-grove-booking' ),
			'who'            => __( 'Who is coming?', 'gather-grove-booking' ),
			'aGuest'         => __( 'A guest', 'gather-grove-booking' ),
			'guestName'      => __( 'Guest name', 'gather-grove-booking' ),
			'required'       => __( 'required', 'gather-grove-booking' ),
			'guestEmail'     => __( 'Guest email (optional)', 'gather-grove-booking' ),
			'promo'          => __( 'Promo code (optional)', 'gather-grove-booking' ),
			'submit'         => __( 'Add seats', 'gather-grove-booking' ),
			'noCharge'       => __( 'No charge for these seats.', 'gather-grove-booking' ),
			/* translators: %s: pack name */
			'usePack'        => __( 'Use my %s', 'gather-grove-booking' ),
			'left'           => __( 'left', 'gather-grove-booking' ),
			/* translators: %s: available studio credit */
			'useCredit'      => __( 'Studio credit (%s available)', 'gather-grove-booking' ),
			/* translators: %s: number of session credits left */
			'useSessionCredits' => __( 'Use session credits (%s left)', 'gather-grove-booking' ),
			'perSeat'        => __( 'Amount per seat', 'gather-grove-booking' ),
			/* translators: %s: amount */
			'payCard'        => __( 'Pay %s by card', 'gather-grove-booking' ),
			/* translators: 1: amount, 2: card label, e.g. "Visa •• 4242" */
			'paySaved'       => __( 'Pay %1$s with my card on file (%2$s)', 'gather-grove-booking' ),
			/* translators: %s: amount */
			'payInvoice'     => __( 'Send me an invoice for %s (seats held until it\'s paid)', 'gather-grove-booking' ),
			/* translators: 1: pack name, 2: pack price */
			'buyPack'        => __( 'Buy the %1$s (%2$s) and use it', 'gather-grove-booking' ),
			'noWay'          => sprintf(
				/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone */
				__( 'There is no way to pay for these seats online. Please contact %s.', 'gather-grove-booking' ),
				LabelHelper::studio_ref( 'the' )
			),
			'nameNeeded'     => __( 'Each guest needs a name.', 'gather-grove-booking' ),
			'choosePay'      => __( 'Please choose how to pay for the extra seats.', 'gather-grove-booking' ),
			'added'          => __( 'Seats added.', 'gather-grove-booking' ),
			'packOnly'       => __( 'Your pack is ready, but we couldn\'t add the seats.', 'gather-grove-booking' ),
			'failed'         => __( 'The seats could not be added. Please try again.', 'gather-grove-booking' ),
			'signNow'        => __( 'Sign the waiver', 'gather-grove-booking' ),
			'authFailed'     => __( 'Card authentication failed.', 'gather-grove-booking' ),
			'cardIncomplete' => __( 'Please complete your card details.', 'gather-grove-booking' ),
			'cardNotReady'   => __( 'Card field is not ready.', 'gather-grove-booking' ),
			'network'        => __( 'Network error. Please try again.', 'gather-grove-booking' ),
		];
	}

	/**
	 * Renders the group-booking seats stepper (v0.7.65, rule 130).
	 *
	 * Visible only when the class has gg_class_allow_group_booking=1 AND
	 * the session has ≥2 contiguous seats available. Capped by
	 * min( class max, actual seats available ). Below the input, a small
	 * `data-unit-price` attribute lets future JS compute a live total —
	 * for now the server side computes the authoritative total during
	 * booking submission.
	 *
	 * When group booking is disabled OR the session is at/near capacity,
	 * a hidden input with value=1 keeps the form payload shape stable.
	 */
	private function render_seats_stepper( object $session ): void {
		$class_id        = (int) ( $session->class_id ?? 0 );
		$allow_group     = '1' === (string) get_post_meta( $class_id, 'gg_class_allow_group_booking', true );
		$class_max       = max( 1, (int) get_post_meta( $class_id, 'gg_class_max_group_size', true ) );
		$seats_available = max( 0, (int) ( $session->capacity ?? 0 ) - (int) ( $session->seats_taken ?? 0 ) );
		$effective_max   = min( $class_max, $seats_available );

		// Bail to hidden-input when group booking is disabled or the
		// session can't support a 2-seat group anyway.
		if ( ! $allow_group || $effective_max < 2 ) {
			echo '<input type="hidden" name="group_size" value="1" />';
			return;
		}

		$unit_price = (float) ( $session->class_price ?? 0 );

		echo '<div class="gg-booking-booking-form__field gg-booking-form__field--group">';
		echo '<label class="gg-booking-booking-form__label" for="gg-booking-group-size">';
		echo esc_html__( 'Number of seats', 'gather-grove-booking' );
		echo '</label>';
		echo '<input type="number"';
		echo ' id="gg-booking-group-size"';
		echo ' name="group_size"';
		echo ' class="gg-booking-booking-form__input gg-booking-form__input--group-size"';
		echo ' value="1"';
		echo ' min="1"';
		echo ' max="' . esc_attr( (string) $effective_max ) . '"';
		echo ' step="1"';
		echo ' data-unit-price="' . esc_attr( (string) $unit_price ) . '"';
		echo ' />';

		// Built from what is true here (1.258.0): a free class with no
		// packages has no credits to debit and nothing to refund.
		echo '<p class="gg-booking-form__help">';
		echo esc_html(
			self::seats_hint(
				(int) $effective_max,
				$unit_price > 0.0 || ClassPrice::is_pwyw( $class_id ),
				self::packages_offered( $class_id )
			)
		);
		echo '</p>';

		// Me + Guests (rule 130 extension): per-seat guest identity. JS
		// populates one name(+email) row per extra seat whenever the stepper
		// goes above 1 — seat 1 is always the booker. Names go onto the
		// class roster; an email gets the guest their own confirmation +
		// waiver signing link.
		echo '<div class="gg-booking-form__guests" data-gg-guests hidden>';
		echo '<p class="gg-booking-form__label" style="margin-bottom:4px;">';
		echo esc_html__( 'Who are the other seats for?', 'gather-grove-booking' );
		echo '</p>';
		echo '<p class="gg-booking-form__help" style="margin-top:0;">';
		echo esc_html__( 'Guests appear on the class roster by name. Add an email and we\'ll send them the details (and the waiver to sign, if one is required).', 'gather-grove-booking' );
		echo '</p>';
		echo '<div class="gg-booking-form__guest-rows" data-gg-guest-rows></div>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Family Accounts (Phase 1) — the "Who is this for?" member selector.
	 * Delegates to the shared renderer so the markup matches the appointment
	 * widget exactly. No-op for guests / solo clients / gated studios.
	 */
	private function render_member_selector( int $current_client_id, array $gate = [] ): void {
		// Multi-select (checkboxes) on the booking form — a payer can register
		// several household members for one class in a single submit (spec §3.1).
		// A membership-restricted class the household may book (1.262.0): the
		// people in the list without a qualifying plan, "Myself" included, are
		// greyed out with where to get one, rather than offered and refused.
		$membership_gate = 'access_granted' === ( $gate['gate_type'] ?? '' )
			? [
				'ids'   => (array) ( $gate['required_ids'] ?? [] ),
				'plans' => (array) ( $gate['required_plan_links'] ?? [] ),
			]
			: [];
		\GatherGrove\Booking\Frontend\HouseholdSelector::render( $current_client_id, true, $membership_gate );
	}

	/**
	 * Renders the at-a-glance session summary card above the form.
	 */
	private function render_session_summary( object $session ): void {
		echo '<div class="gg-booking-booking-form__summary">';

		echo '<strong>' . esc_html( (string) $session->class_name ) . '</strong><br />';

		try {
			$start_dt    = DateTimeHelper::from_db( (string) $session->start_datetime );
			$start_local = DateTimeHelper::to_local( $start_dt, DateTimeHelper::get_site_timezone() );
			$date_format = (string) get_option( 'date_format', 'F j, Y' );
			$time_format = (string) get_option( 'time_format', 'g:i a' );
			echo esc_html( DateTimeHelper::wp_format( $start_local, $date_format . ' · ' . $time_format ) );
		} catch ( \Throwable $e ) {
			echo esc_html( (string) $session->start_datetime );
		}

		if ( ! empty( $session->instructor_name ) ) {
			// Respect the studio's custom Instructor label (rule 124): per-instructor
			// → global → "Instructor". `instructor_id` rides on the session row (s.*).
			$instructor_label = LabelHelper::instructor_singular_for( (int) ( $session->instructor_id ?? 0 ) );
			echo '<br />' . esc_html( $instructor_label . ':' ) . ' ' . esc_html( (string) $session->instructor_name );
		}

		if ( ! empty( $session->location_name ) ) {
			echo '<br />' . esc_html__( 'Location:', 'gather-grove-booking' ) . ' ' . esc_html( (string) $session->location_name );
		}

		$price = (float) ( $session->class_price ?? 0 );
		if ( $price > 0 ) {
			$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
			echo '<br /><strong>' . esc_html__( 'Price:', 'gather-grove-booking' ) . '</strong> ' . esc_html( CurrencyHelper::format( $price, $currency ) );
		}

		echo '</div>';
	}

	/**
	 * Alt payment methods (docs/alt-payment-methods-spec.md §4) — "How would
	 * you like to pay?" under the payment select. Nothing at all when the
	 * studio has no method on. See Frontend\AltPaymentChoice.
	 */
	private function render_alt_payment_choice( float $dropin_price, bool $pwyw_enabled, bool $stripe_available ): void {
		echo wp_kses( AltPaymentChoice::html( $dropin_price, $pwyw_enabled, $stripe_available ), AltPaymentChoice::ALLOWED_HTML );
	}

	/**
	 * Renders the payment method as a grouped <select> dropdown.
	 *
	 * Groups: Your Credits, Buy a Pack, Subscribe (memberships startable in-flow), Pay Now (drop-in).
	 *
	 * @param object[]   $packages               Result from PackageService::get_available_packages_for_class().
	 * @param float      $dropin_price           Drop-in price for the session's class.
	 * @param float      $viewer_balance         Signed-in viewer's studio credit (rule 126).
	 * @param bool       $is_logged_in           Guests have no client row to debit.
	 * @param bool       $class_allows_overdraft Class permits book-now-pay-later against balance.
	 * @param bool       $pwyw_enabled           Class lets the booker name their own amount (rule 135).
	 * @param float      $pwyw_min               Studio's PWYW minimum; Stripe's $0.50 floor still applies above $0.
	 * @param float      $pwyw_max               Studio's PWYW ceiling; 0 means no cap.
	 * @param array|null $member_price           Resolved member-pricing discount, or null when none applies.
	 * @param bool       $pwyw_allow_free        Class accepts a genuine $0 (rule 135); floors the input at 0.
	 * @param int        $viewer_client_id       Viewer's gg_clients.id (0 for guests).
	 * @param float      $pwyw_suggested         Pre-fill for the amount input — ClassPrice::suggested() (1.259.0).
	 * @param string     $pwyw_note              The studio's note under the input — ClassPrice::note() (1.259.0).
	 */
	private function render_payment_options( array $packages, float $dropin_price, float $viewer_balance = 0.00, bool $is_logged_in = false, bool $class_allows_overdraft = false, bool $pwyw_enabled = false, float $pwyw_min = 0.0, float $pwyw_max = 0.0, ?array $member_price = null, bool $pwyw_allow_free = false, int $viewer_client_id = 0, float $pwyw_suggested = 0.0, string $pwyw_note = '' ): void {
		echo '<div class="gg-booking-booking-payment-options" data-dropin-price="' . esc_attr( (string) $dropin_price ) . '">';
		echo '<label for="gg-booking-payment-select">' . esc_html__( 'Payment Method', 'gather-grove-booking' ) . '</label>';
		echo '<select id="gg-booking-payment-select" class="gg-booking-select" name="gg_payment_method">';

		// Group 1 — Your Credits (owned + valid packages + studio balance).
		$owned_valid = array_filter( $packages, function ( $p ) {
			return $p->is_owned && $p->is_valid;
		} );

		// Pay-with-balance options (Stage 2.C + 2.D, rule 126):
		//   - Stage 2.C: viewer's balance ≥ price → show option.
		//   - Stage 2.D: class has the "book now, pay later" toggle on
		//     → show option even when balance < price (or balance <= 0).
		// Both require a logged-in client (guests have no row to debit)
		// and a non-zero booking price (free sessions don't need it).
		$has_full_coverage   = $viewer_balance > 0.00 && $viewer_balance >= $dropin_price;
		$has_partial_balance = $viewer_balance > 0.00 && $viewer_balance < $dropin_price;
		$show_balance_option = $is_logged_in
			&& $dropin_price > 0.00
			&& ( $has_full_coverage || $class_allows_overdraft );

		// Split payment (rule 126 + rule 85): when the viewer's balance covers
		// only PART of the price, offer "balance + card" — debit the available
		// credit and charge the remainder to a card in one checkout. This is the
		// default for a partial balance (the overdraft "pay later" option below
		// still appears as a second choice when the class allows it). Needs a
		// configured gateway to charge the remainder.
		$stripe_available  = null !== \GatherGrove\Booking\Payments\PaymentManager::get_active();
		$show_split_option = $is_logged_in
			&& $dropin_price > 0.00
			&& $has_partial_balance
			&& $stripe_available;

		if ( ! empty( $owned_valid ) || $show_balance_option || $show_split_option ) {
			echo '<optgroup label="' . esc_attr__( 'Your Credits', 'gather-grove-booking' ) . '">';

			foreach ( $owned_valid as $pkg ) {
				// Rule 168: sessions_remaining is the total across every pack
				// the client holds of this package; the server spends them
				// FIFO, so the option is one line per package, not per pack.
				$pack_count     = (int) ( $pkg->pack_count ?? 1 );
				$sessions_label = null === $pkg->sessions_remaining
					? esc_html__( 'Unlimited', 'gather-grove-booking' )
					: ( $pack_count > 1
						? sprintf(
							/* translators: 1: sessions remaining across all packs, 2: number of packs (always 2 or more) */
							esc_html( _n( '%1$d session remaining across %2$d packs', '%1$d sessions remaining across %2$d packs', (int) $pkg->sessions_remaining, 'gather-grove-booking' ) ),
							(int) $pkg->sessions_remaining,
							$pack_count
						)
						: sprintf(
							/* translators: %d: number of sessions remaining */
							esc_html( _n( '%d session remaining', '%d sessions remaining', (int) $pkg->sessions_remaining, 'gather-grove-booking' ) ),
							(int) $pkg->sessions_remaining
						) );

				printf(
					'<option value="package" data-package-id="%d" data-client-package-id="%d" data-is-owned="1" data-price="0" selected>%s &mdash; %s</option>',
					absint( $pkg->package_id ),
					absint( $pkg->client_package_id ?? 0 ),
					esc_html( $pkg->package_post->post_title ),
					esc_html( $sessions_label )
				);
			}

			// Split option first — it's the default when the balance is partial.
			if ( $show_split_option ) {
				$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
				// Same split math the server runs (incl. the Stripe $0.50 floor) so
				// the label and the actual charge always agree.
				$portions     = \GatherGrove\Booking\REST\Controllers\BookingsController::split_portions( $dropin_price, $viewer_balance );
				$balance_fmt  = CurrencyHelper::format( $portions['balance'], $currency );
				$card_portion = (float) $portions['card'];
				$card_fmt     = CurrencyHelper::format( $card_portion, $currency );

				$label = sprintf(
					/* translators: 1: balance applied, 2: amount charged to the card now */
					__( 'Use %1$s balance + card (%2$s due now)', 'gather-grove-booking' ),
					$balance_fmt,
					$card_fmt
				);

				// data-balance (1.223.0): the booking JS re-splits the total
				// after a promo code with the same math (ggCreditPortions).
				printf(
					'<option value="balance_and_card" data-package-id="0" data-client-package-id="0" data-is-owned="0" data-price="%s" data-card-due="%s" data-balance="%s"%s>%s</option>',
					esc_attr( (string) $dropin_price ),
					esc_attr( (string) $card_portion ),
					esc_attr( (string) round( $viewer_balance, 2 ) ),
					empty( $owned_valid ) ? ' selected' : '',
					esc_html( $label )
				);
			}

			if ( $show_balance_option ) {
				$currency      = (string) SettingsManager::get( 'general.currency', 'USD' );
				$balance_fmt   = CurrencyHelper::format( $viewer_balance, $currency );
				$shortfall     = max( 0.00, $dropin_price - $viewer_balance );
				$shortfall_fmt = CurrencyHelper::format( $shortfall, $currency );

				// A studio that is a name ("Alana") reads "Credit balance with
				// Alana", not "Alana credit balance".
				$studio_is_name = \GatherGrove\Booking\Utilities\LabelHelper::studio_is_name();
				if ( $has_full_coverage ) {
					$label = sprintf(
						$studio_is_name
							? /* translators: 1: formatted balance amount, 2: the studio's name (e.g. "Alana") */ __( 'Credit balance with %2$s (%1$s available)', 'gather-grove-booking' )
							: /* translators: 1: formatted balance amount, 2: the studio's word for itself (e.g. "Studio") */ __( '%2$s credit balance (%1$s available)', 'gather-grove-booking' ),
						$balance_fmt,
						\GatherGrove\Booking\Utilities\LabelHelper::studio_singular()
					);
				} elseif ( $viewer_balance > 0.00 ) {
					$label = sprintf(
						$studio_is_name
							? /* translators: 1: balance available, 2: amount that will be owed after booking, 3: the studio's name (e.g. "Alana") */ __( 'Credit balance with %3$s (%1$s available — %2$s due after booking)', 'gather-grove-booking' )
							: /* translators: 1: balance available, 2: amount that will be owed after booking, 3: the studio's word for itself (e.g. "Studio") */ __( '%3$s credit balance (%1$s available — %2$s due after booking)', 'gather-grove-booking' ),
						$balance_fmt,
						$shortfall_fmt,
						\GatherGrove\Booking\Utilities\LabelHelper::studio_singular()
					);
				} else {
					$label = sprintf(
						/* translators: %s: amount that will be owed after booking */
						__( 'Book now, pay later (%s due)', 'gather-grove-booking' ),
						$shortfall_fmt
					);
				}

				printf(
					'<option value="balance" data-package-id="0" data-client-package-id="0" data-is-owned="1" data-price="%s" data-balance="%s"%s>%s</option>',
					esc_attr( (string) $dropin_price ),
					esc_attr( (string) round( $viewer_balance, 2 ) ),
					empty( $owned_valid ) ? ' selected' : '',
					esc_html( $label )
				);
			}

			echo '</optgroup>';
		}

		// Group 2 — Buy a Pack (not owned, valid, paid). Memberships are
		// excluded: they're recurring subscriptions, and this optgroup feeds
		// purchase-and-book's one-time PaymentIntent path, which would sell
		// the membership as a self-exhausting pack with no renewal (the
		// server now rejects that with gg_membership_requires_subscription
		// anyway). Owned memberships still surface under "Your Credits".
		//
		// Gated on a configured gateway for the same reason the Subscribe
		// group is (SubscribeAndBook::REASON_NO_GATEWAY): purchase-and-book
		// needs a payment_method_id or payment_intent_id, and with no gateway
		// the widget never mounts a card Element to produce one — so the
		// option would be selectable but unbuyable. Packs have no resolver of
		// their own, so the check lives here. Owned credits and the drop-in
		// group are deliberately NOT gated: a studio with no gateway still
		// takes bookings and settles at the door.
		$purchasable = array_filter( $packages, function ( $p ) {
			return ! $p->is_owned && $p->is_valid && (float) $p->price > 0
				&& 'membership' !== (string) $p->type;
		} );

		if ( $stripe_available && ! empty( $purchasable ) ) {
			echo '<optgroup label="' . esc_attr__( 'Buy a Pack', 'gather-grove-booking' ) . '">';

			foreach ( $purchasable as $pkg ) {
				printf(
					'<option value="package" data-package-id="%d" data-client-package-id="0" data-is-owned="0" data-price="%s">%s &mdash; %s</option>',
					absint( $pkg->package_id ),
					esc_attr( (string) $pkg->price ),
					esc_html( $pkg->package_post->post_title ),
					esc_html( CurrencyHelper::site( (float) $pkg->price ) )
				);
			}
			echo '</optgroup>';
		}

		// Group 2b — Subscribe (subscribe-and-book, 1.147.0). Unowned, valid
		// memberships the viewer can START from here in one flow — a real
		// Stripe subscription through the same rail as the Memberships page
		// (POST /memberships/subscribe-and-book), never purchase-and-book's
		// one-time intent (rule 41). Logged-in viewers only; the resolver
		// (SubscribeAndBook::verdict) is the same one the endpoint enforces,
		// so nothing offered here is refused there. memberships-and-packs
		
		
		

		// Group 3 — Pay Now (drop-in).
		echo '<optgroup label="' . esc_attr__( 'Pay Now', 'gather-grove-booking' ) . '">';
		if ( $pwyw_enabled ) {
			// Sliding scale (v0.7.70, rule 135). The option names the band —
			// "Pay for this class — sliding scale ($10.00 – $30.00)" — and the
			// actual chosen amount lives in the <input> rendered below the
			// select. Same band wording as every listing (SlidingBand). Uses
			// dropin_option_label() like the fixed-price option (1.253.1).
			printf(
				'<option value="dropin" data-package-id="0" data-price="%s" data-pwyw="1"%s>%s</option>',
				esc_attr( (string) $dropin_price ),
				empty( $owned_valid ) ? ' selected' : '',
				esc_html(
					sprintf(
						/* translators: 1: the pay-for-this-class option label (e.g. "Pay for this class"), 2: the sliding-scale band (e.g. "$10.00 – $30.00" or "Up to $30.00") */
						__( '%1$s — sliding scale (%2$s)', 'gather-grove-booking' ),
						self::dropin_option_label(),
						SlidingBand::label( $pwyw_min, $pwyw_max, $pwyw_allow_free, CurrencyHelper::site_currency() )
					)
				)
			);
		} elseif ( $dropin_price > 0 && null !== $member_price ) {
			// Member pricing (Membership Benefits arc — Phase 1). The viewer owns
			// a package that discounts this class's drop-in price. Show the
			// member price (data-price drives the JS charge preview; the server
			// re-derives it authoritatively, best-of against any promo).
			printf(
				'<option value="dropin" data-package-id="0" data-price="%1$s" data-member-price="1"%2$s>%3$s &mdash; %4$s (%5$s)</option>',
				esc_attr( number_format( (float) $member_price['final_price'], 2, '.', '' ) ),
				empty( $owned_valid ) ? ' selected' : '',
				esc_html( self::dropin_option_label() ),
				esc_html( CurrencyHelper::site( (float) $member_price['final_price'] ) ),
				esc_html__( 'member price', 'gather-grove-booking' )
			);
		} elseif ( $dropin_price > 0 ) {
			printf(
				'<option value="dropin" data-package-id="0" data-price="%s"%s>%s &mdash; %s</option>',
				esc_attr( (string) $dropin_price ),
				empty( $owned_valid ) ? ' selected' : '',
				esc_html( self::dropin_option_label() ),
				esc_html( CurrencyHelper::site( (float) $dropin_price ) )
			);
		} else {
			printf(
				'<option value="dropin" data-package-id="0" data-price="0"%s>%s</option>',
				empty( $owned_valid ) ? ' selected' : '',
				esc_html__( 'Free drop-in', 'gather-grove-booking' )
			);
		}
		echo '</optgroup>';

		echo '</select>';

		$this->render_alt_payment_choice( $dropin_price, $pwyw_enabled, $stripe_available );

		// Sliding-scale amount input (v0.7.70 / rule 135). Rendered as a
		// sibling of the select; JS shows/hides it with the active payment
		// option. Since 1.259.0 the markup is SlidingAmountField's — shared
		// with the enrollment panel — pre-filled with the class's suggested
		// amount (ClassPrice::suggested(), always inside the band), with the
		// studio's note beneath it and a live "× seats = total" line.
		if ( $pwyw_enabled ) {
			echo wp_kses(
				SlidingAmountField::html( SlidingAmountField::SCOPE_SEAT, $pwyw_min, $pwyw_max, $pwyw_allow_free, $pwyw_suggested, $pwyw_note ),
				SlidingAmountField::ALLOWED_HTML
			);
		}

		echo '</div>';
	}

	/**
	 * Resolves whether the current viewer can book a given class.
	 *
	 * Returns a descriptor with one of four gate_types:
	 *   - 'none'                — no restriction configured
	 *   - 'login_required'      — restricted, viewer is a guest
	 *   - 'membership_required' — restricted, viewer lacks qualifying plan
	 *   - 'access_granted'      — restricted, viewer holds qualifying plan
	 *
	 * @param int $class_id ggrove_class post ID.
	 * @param int $user_id  WP user ID (0 for guests).
	 *
	 * @return array{can_access: bool, gate_type: string, required_plans: string[], required_ids: int[]}
	 */
	private function check_membership_access( int $class_id, int $user_id ): array {
		
		// restriction in the free WordPress.org build (the ggrove_class membership
		// field + PackageService are stripped), so the gate is always open there.
					return [
				'can_access'     => true,
				'gate_type'      => 'none',
				'required_plans' => [],
				'required_ids'   => [],
				'required_plan_links' => [],
			];
		

		$required_raw = get_post_meta( $class_id, 'gg_class_membership_required', true );
		$required_ids = [];

		if ( is_array( $required_raw ) ) {
			$required_ids = array_map( 'intval', $required_raw );
		} elseif ( is_string( $required_raw ) && '' !== $required_raw ) {
			$decoded = json_decode( $required_raw, true );
			if ( is_array( $decoded ) ) {
				$required_ids = array_map( 'intval', $decoded );
			} else {
				$maybe = maybe_unserialize( $required_raw );
				if ( is_array( $maybe ) ) {
					$required_ids = array_map( 'intval', $maybe );
				}
			}
		}

		$required_ids = array_values( array_filter( $required_ids ) );

		// Resolve plan names now so the caller can render them. Skip deleted
		// or non-package posts so a stale meta value doesn't break the gate.
		// Also collect id↔name pairs so the gate can deep-link each plan to the
		// Memberships page (ggrove_package has no public single — never link its own
		// permalink; see [membership-gate-signpost-decision]).
		$required_plans      = [];
		$required_plan_links = [];
		foreach ( $required_ids as $pid ) {
			$post = get_post( $pid );
			if ( $post instanceof \WP_Post && 'ggrove_package' === $post->post_type && 'publish' === $post->post_status ) {
				$name                  = html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$required_plans[]      = $name;
				$required_plan_links[] = [ 'id' => (int) $post->ID, 'name' => $name ];
			}
		}

		if ( empty( $required_ids ) ) {
			return [
				'can_access'     => true,
				'gate_type'      => 'none',
				'required_plans' => [],
				'required_ids'   => [],
				'required_plan_links' => [],
			];
		}

		if ( $user_id <= 0 ) {
			return [
				'can_access'     => false,
				'gate_type'      => 'login_required',
				'required_plans' => $required_plans,
				'required_ids'   => $required_ids,
				'required_plan_links' => $required_plan_links,
			];
		}

		
		// strips it from the free build (where required_ids is always empty —
		// the membership-required field is stripped — so this is unreachable).
		// Household-scoped, not user-scoped: on a family-accounts site the parent
		// holds the WP account and the CHILDREN hold the memberships, so asking
		// about the viewer alone walled off every payer (1.75.2 follow-up).
		// BookingService step 2c still checks the actual member being booked.
		

		return [
			'can_access'     => false,
			'gate_type'      => 'membership_required',
			'required_plans' => $required_plans,
			'required_ids'   => $required_ids,
			'required_plan_links' => $required_plan_links,
		];
	}

	/**
	 * Builds the plan-list HTML for the membership-gate message: each required
	 * plan deep-links to the Memberships page anchored to that plan
	 * (memberships_page_url#gg-package-{id}). Falls back to bold plain text when
	 * no Memberships page is configured — ggrove_package has no public single, so its
	 * own permalink is never used (see membership-gate-signpost decision). Joined
	 * with a localized "or".
	 *
	 * @param array{required_plan_links?: array<int, array{id:int,name:string}>, required_plans?: string[]} $gate
	 */
	private function membership_plans_html( array $gate ): string {
		$links           = (array) ( $gate['required_plan_links'] ?? [] );
		$memberships_url = (string) SettingsManager::get( 'general.memberships_page_url', '' );

		// No id↔name pairs (shouldn't happen when plans exist) → bold names.
		if ( empty( $links ) ) {
			$plans = (array) ( $gate['required_plans'] ?? [] );
			return '<strong>' . esc_html( implode( ' ' . __( 'or', 'gather-grove-booking' ) . ' ', $plans ) ) . '</strong>';
		}

		$parts = [];
		foreach ( $links as $plan ) {
			$name = (string) ( $plan['name'] ?? '' );
			$id   = (int) ( $plan['id'] ?? 0 );
			if ( '' === $name ) {
				continue;
			}
			if ( '' !== $memberships_url && $id > 0 ) {
				$url     = $memberships_url . '#gg-package-' . $id;
				$parts[] = '<a class="gg-booking-membership-gate__plan-link" href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			} else {
				$parts[] = '<strong>' . esc_html( $name ) . '</strong>';
			}
		}

		return implode( ' ' . esc_html__( 'or', 'gather-grove-booking' ) . ' ', $parts );
	}

	/**
	 * Renders the membership gate panel in place of the booking form.
	 *
	 * @param array{gate_type:string,required_plans:string[]} $gate
	 * @param object                                          $session Session row (for class name).
	 */

	/**
	 * True when the viewer explicitly asked for the single-session drop-in
	 * form on an enrollment-mode class (`?gg_dropin=1`).
	 *
	 * Read-only presentation toggle with no side effects, so no nonce — the
	 * authoritative check lives in BookingService::create_booking() Step 2b-2
	 * (rule 112), which re-reads the class meta and rejects the booking when
	 * the studio never opted in.
	 */
	private function dropin_requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['gg_dropin'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['gg_dropin'] ) );
	}

	/**
	 * The URL the panel's drop-in / return links hang off, WITHOUT `gg_dropin`.
	 *
	 * On a page render this is simply the current URL: the links toggle
	 * `gg_dropin` on the page the visitor is already looking at, and
	 * `add_query_arg`/`remove_query_arg` keep the rest of the query string
	 * (notably `session_id`) intact.
	 *
	 * In FRAGMENT mode they cannot. The booking modal / calendar popover fetches
	 * `/gather-grove/v1/booking-form` and injects the returned HTML into
	 * whatever page the visitor is on, so "the current URL" during that render
	 * is the REST route itself — and both links pointed at it. Following one
	 * left the checkout and showed raw JSON; on iOS Safari, a `booking-form.json`
	 * download prompt. The modal has no page of its own to toggle, so point at
	 * the studio's configured booking page carrying this session's public handle
	 * (rule 143) instead. No booking page configured → empty string, and the
	 * callers omit the link rather than render a broken one.
	 *
	 * Keyed on `fragment_ctx` (set only by render_form_fragment()) rather than
	 * on REST_REQUEST: the fragment is the thing that has no page, and any
	 * future caller that renders one gets the right links for free.
	 *
	 * @param object $session Session row being rendered (carries the uuid handle).
	 */
	private function panel_base_url( object $session ): string {
		if ( null === $this->fragment_ctx ) {
			return remove_query_arg( 'gg_dropin' );
		}

		$booking_page = trim( SiteTagHelper::resolve_page_url( 'general.booking_page_url', 'booking.booking_page_id' ) );
		if ( '' === $booking_page ) {
			return '';
		}

		$handle = trim( (string) ( $session->uuid ?? '' ) );
		if ( '' === $handle ) {
			$handle = (string) (int) ( $session->id ?? 0 );
		}

		return '0' !== $handle && '' !== $handle
			? add_query_arg( 'session_id', $handle, $booking_page )
			: $booking_page;
	}

	/**
	 * Panel base URL with `gg_dropin=1` added — switches the widget to the
	 * single-session booking form. Empty when there is nowhere valid to send
	 * the visitor (see panel_base_url()).
	 *
	 * @param object $session Session row being rendered.
	 */
	private function dropin_url( object $session ): string {
		$base = $this->panel_base_url( $session );

		return '' !== $base ? add_query_arg( 'gg_dropin', '1', $base ) : '';
	}

	/**
	 * Renders the "back to the full course" link shown above the booking form
	 * when the viewer switched into drop-in mode, so the choice is reversible
	 * without relying on the browser Back button.
	 *
	 * @param object $session  Session row being rendered.
	 * @param int    $class_id Enrollment-mode class the session belongs to.
	 */
	private function render_dropin_return_link( object $session, int $class_id ): void {
		$return_url = $this->panel_base_url( $session );
		if ( '' === $return_url ) {
			return;
		}

		$course_price = (float) get_post_meta( $class_id, 'gg_class_course_price', true );
		?>
		<p class="gg-booking-enrollment-panel__dropin gg-booking-enrollment-panel__dropin--return">
			<a class="gg-booking-enrollment-panel__dropin-link"
				href="<?php echo esc_url( $return_url ); ?>">
				<?php
				if ( $course_price > 0 ) {
					printf(
						/* translators: %s: full course price, already formatted */
						esc_html__( '← Enroll in the full course instead — %s', 'gather-grove-booking' ),
						esc_html( CurrencyHelper::site( (float) $course_price ) )
					);
				} else {
					esc_html_e( '← Enroll in the full course instead', 'gather-grove-booking' );
				}
				?>
			</a>
		</p>
		<?php
	}

	/**
	 * Renders the guest-booking login gate in place of the form when guest
	 * booking is disabled for a logged-out viewer (rule 138). Reuses the
	 * membership-gate "login" styling so the surface stays consistent; the
	 * "Log In" button carries data-gg-login to open the chained-login modal
	 * (rule 148), with the href as the no-JS fallback.
	 */
	private function render_login_gate( object $session ): void {
		$login_url_cfg = (string) SettingsManager::get( 'general.login_page_url', '' );
		$login_url     = '' !== $login_url_cfg
			? add_query_arg( 'redirect_to', rawurlencode( (string) get_permalink() ), $login_url_cfg )
			: wp_login_url( (string) get_permalink() );

		$class_label = isset( $session->class_name ) && '' !== (string) $session->class_name
			? html_entity_decode( (string) $session->class_name, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			: '';

		echo '<div class="gg-booking-membership-gate gg-booking-membership-gate--login" role="region" aria-labelledby="gg-booking-gate-heading">';
		echo '<div class="gg-booking-membership-gate__icon" aria-hidden="true">&#128274;</div>';
		echo '<h3 id="gg-booking-gate-heading" class="gg-booking-membership-gate__title">' . esc_html__( 'Log In to Book', 'gather-grove-booking' ) . '</h3>';

		echo '<p class="gg-booking-membership-gate__message">';
		if ( '' !== $class_label ) {
			printf(
				/* translators: %s: class name */
				esc_html__( 'Booking %s requires an account. Please log in or create one to continue.', 'gather-grove-booking' ),
				'<strong>' . esc_html( $class_label ) . '</strong>'
			);
		} else {
			esc_html_e( 'Booking requires an account. Please log in or create one to continue.', 'gather-grove-booking' );
		}
		echo '</p>';

		echo '<div class="gg-booking-membership-gate__actions">';
		echo '<a href="' . esc_url( $login_url ) . '" data-gg-login="1" class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'Log In', 'gather-grove-booking' ) . '</a>';
		// data-gg-register opens the same chained modal on the register view
		// (rule 148) so a logged-out visitor can create an account in-flow.
		echo '<a href="' . esc_url( $login_url ) . '" data-gg-register="1" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'Create account', 'gather-grove-booking' ) . '</a>';
		echo '</div>';
		echo '</div>';
	}

	private function render_membership_gate( array $gate, object $session ): void {
		$gate_type = (string) ( $gate['gate_type'] ?? '' );
		$plans     = (array) ( $gate['required_plans'] ?? [] );

		$memberships_url = (string) SettingsManager::get( 'general.memberships_page_url', '' );
		$my_account_url  = (string) SettingsManager::get( 'general.my_account_page_url', '' );
		$login_url_cfg   = (string) SettingsManager::get( 'general.login_page_url', '' );
		$login_url       = '' !== $login_url_cfg
			? add_query_arg( 'redirect_to', rawurlencode( (string) get_permalink() ), $login_url_cfg )
			: wp_login_url( (string) get_permalink() );

		$class_label = isset( $session->class_name ) && '' !== (string) $session->class_name
			? html_entity_decode( (string) $session->class_name, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
			: '';

		if ( 'login_required' === $gate_type ) {
			echo '<div class="gg-booking-membership-gate gg-booking-membership-gate--login" role="region" aria-labelledby="gg-booking-gate-heading">';
			echo '<div class="gg-booking-membership-gate__icon" aria-hidden="true">&#128274;</div>';
			echo '<h3 id="gg-booking-gate-heading" class="gg-booking-membership-gate__title">' . esc_html__( 'Members Only Class', 'gather-grove-booking' ) . '</h3>';

			if ( ! empty( $plans ) ) {
				echo '<p class="gg-booking-membership-gate__message">';
				echo wp_kses( sprintf(
					/* translators: 1: class name, 2: list of membership plan names */
					esc_html__( '%1$s is available to holders of the %2$s membership.', 'gather-grove-booking' ),
					'<strong>' . esc_html( $class_label ) . '</strong>',
					$this->membership_plans_html( $gate )
				), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
				echo '</p>';
			} else {
				echo '<p class="gg-booking-membership-gate__message">' . esc_html__( 'This class is available to members only. Please log in to continue.', 'gather-grove-booking' ) . '</p>';
			}

			echo '<div class="gg-booking-membership-gate__actions">';
			// data-gg-login opens the chained login modal (GGLogin, PR-B); the
			// href is the JS-off / no-modal fallback. On success the page
			// reloads so the gate re-evaluates with the authenticated viewer.
			echo '<a href="' . esc_url( $login_url ) . '" data-gg-login="1" class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'Log In', 'gather-grove-booking' ) . '</a>';
			// data-gg-register opens the same modal on the register view (rule
			// 148). A new account doesn't grant membership, but the visitor
			// needs one before they can buy a plan, so offer it here too.
			echo '<a href="' . esc_url( $login_url ) . '" data-gg-register="1" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'Create account', 'gather-grove-booking' ) . '</a>';
			if ( '' !== $memberships_url ) {
				echo '<a href="' . esc_url( $memberships_url ) . '" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'View Memberships', 'gather-grove-booking' ) . '</a>';
			}
			echo '</div>';
			echo '</div>';
			return;
		}

		// membership_required
		echo '<div class="gg-booking-membership-gate gg-booking-membership-gate--members" role="region" aria-labelledby="gg-booking-gate-heading">';
		echo '<div class="gg-booking-membership-gate__icon" aria-hidden="true">&#9733;</div>';
		echo '<h3 id="gg-booking-gate-heading" class="gg-booking-membership-gate__title">' . esc_html__( 'Membership Required', 'gather-grove-booking' ) . '</h3>';

		if ( ! empty( $plans ) ) {
			echo '<p class="gg-booking-membership-gate__message">';
			echo wp_kses( sprintf(
				/* translators: 1: class name, 2: list of membership plan names */
				esc_html__( '%1$s is reserved for members on the %2$s plan.', 'gather-grove-booking' ),
				'<strong>' . esc_html( $class_label ) . '</strong>',
				$this->membership_plans_html( $gate )
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '</p>';
		} else {
			echo '<p class="gg-booking-membership-gate__message">' . esc_html__( 'This class is reserved for members with a qualifying plan.', 'gather-grove-booking' ) . '</p>';
		}

		
		// let the blocked (logged-in) viewer ask for access right here instead
		// of dead-ending. Rides the existing /memberships/request endpoint +
		// Membership Requests admin queue. Renders exactly one plan's request
		// UI (the first approval-gated one — classes gated by a status pass
		// carry a single required plan in practice).
		$request_rendered  = false;
		$all_access_only   = false;
		

		echo '<div class="gg-booking-membership-gate__actions">';
		// When every required plan is an access pass, the shop page doesn't
		// list it — "View Memberships" would signpost to nothing. The request
		// panel (or the studio's contact channels) is the path in.
		if ( '' !== $memberships_url && ! $all_access_only ) {
			echo '<a href="' . esc_url( $memberships_url ) . '" class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'View Memberships', 'gather-grove-booking' ) . '</a>';
		}
		if ( '' !== $my_account_url && ! $request_rendered ) {
			echo '<a href="' . esc_url( $my_account_url ) . '" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'My Account', 'gather-grove-booking' ) . '</a>';
		}
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Renders the class-level application gate panel (workspace spec §5.1) —
	 * shown instead of the booking form / enrollment panel while the viewer
	 * has no approved application for this class.
	 *
	 * @param array{state: string, apply_url: string} $cta ApplicationGateService::cta() view model.
	 */
	/**
	 * The pre-booking intake step inside the booking form (spec §4.4). Same
	 * contract as AppointmentBookingWidget::render_intake_step() with the
	 * booking-form class namespace: renders the class's Forms intake form via
	 * its shortcode with the class_id placement hint; pre-satisfied
	 * (collapsed) when the viewer already holds an unconsumed submission;
	 * unavailable notice when Forms is offline and the fallback blocks.
	 *
	 * @param array{form_uuid: string, page_url: string, hint_att: string, blocked: bool, satisfied_entry_uuid: string} $config
	 */
	private function render_intake_step( array $config, int $class_id ): void {
		if ( $config['blocked'] ) {
			echo '<div class="gg-booking-notice gg-booking-notice--error">';
			echo esc_html(
				sprintf(
					/* translators: 1: the studio's word for a class, lowercase (e.g. "class"), 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( 'Booking is temporarily unavailable — this %1$s requires a short intake form and forms are offline. Please contact %2$s.', 'gather-grove-booking' ),
					mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_singular() ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				)
			);
			echo '</div>';
			return;
		}

		$satisfied = '' !== $config['satisfied_entry_uuid'];

		printf(
			'<div class="gg-booking-intake%s" data-intake-form-uuid="%s" data-intake-entry-uuid="%s">',
			$satisfied ? ' is-complete' : '',
			esc_attr( $config['form_uuid'] ),
			esc_attr( $config['satisfied_entry_uuid'] )
		);

		echo '<p class="gg-booking-booking-form__label gg-booking-intake-heading">' . esc_html__( 'Before you book', 'gather-grove-booking' ) . '</p>';

		printf(
			'<p class="gg-booking-intake-status"%s>%s</p>',
			$satisfied ? '' : ' style="display:none;"',
			esc_html__( '✓ Thanks — your answers are in.', 'gather-grove-booking' )
		);

		printf( '<div class="gg-booking-intake-form"%s>', $satisfied ? ' style="display:none;"' : '' );
		if ( shortcode_exists( 'gather_grove_form' ) ) {
			// Forms' shortcode output is fully escaped by Forms' renderers.
			echo do_shortcode(
				sprintf(
					'[gather_grove_form id="%s" %s="%d"]',
					esc_attr( $config['form_uuid'] ),
					sanitize_key( $config['hint_att'] ),
					$class_id
				)
			); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered form markup from Forms' own renderer.
		} elseif ( '' !== $config['page_url'] ) {
			printf(
				'<p><a class="gg-booking-btn gg-booking-btn--secondary" href="%s">%s</a></p>',
				esc_url( $config['page_url'] ),
				esc_html__( 'Answer the intake questions', 'gather-grove-booking' )
			);
		}
		echo '</div>';

		echo '</div>';
	}

	private function render_application_gate( array $cta ): void {
		echo '<div class="gg-booking-membership-gate gg-booking-membership-gate--application" role="region" aria-labelledby="gg-booking-gate-heading">';
		echo '<div class="gg-booking-membership-gate__icon" aria-hidden="true">&#128221;</div>';
		echo '<h3 id="gg-booking-gate-heading" class="gg-booking-membership-gate__title">' . esc_html__( 'Application Required', 'gather-grove-booking' ) . '</h3>';
		$this->render_application_cta_block( $cta );
		echo '</div>';
	}

	/**
	 * The shared application-state block (Apply CTA / received notice /
	 * closed notice), used by the class gate panel and the membership gate's
	 * two-tier supersession. 'apply' covers 'none' AND 'declined' — Forms
	 * owns the re-apply rules (duplicate guard / block_reapply), the widget
	 * just offers the link.
	 *
	 * @param array{state: string, apply_url: string} $cta ApplicationGateService::cta() view model.
	 */
	private function render_application_cta_block( array $cta ): void {
		$state = (string) ( $cta['state'] ?? 'apply' );

		if ( 'pending' === $state ) {
			echo '<p class="gg-booking-membership-gate__request-state">' . esc_html__( 'Your application has been received — we\'ll email you once it\'s reviewed.', 'gather-grove-booking' ) . '</p>';
			return;
		}

		if ( 'blocked' === $state ) {
			echo '<p class="gg-booking-membership-gate__message">' . esc_html( sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'This offering requires an approved application, and applications are currently unavailable. Please contact %s.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ) ) . '</p>';
			return;
		}

		echo '<p class="gg-booking-membership-gate__message">' . esc_html__( 'This offering requires an approved application before you can book it.', 'gather-grove-booking' ) . '</p>';
		$apply_url = (string) ( $cta['apply_url'] ?? '' );
		if ( '' !== $apply_url ) {
			echo '<div class="gg-booking-membership-gate__actions">';
			echo '<a href="' . esc_url( $apply_url ) . '" class="gg-booking-btn gg-booking-btn--primary">' . esc_html__( 'Apply', 'gather-grove-booking' ) . '</a>';
			echo '</div>';
		}
	}

	/**
	 * Returns a session row joined to its class, instructor, and location.
	 */
	private function fetch_session( int $session_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*,
					p.post_title AS class_name,
					pm_price.meta_value AS class_price,
					ip.post_title AS instructor_name,
					lp.post_title AS location_name
				FROM %i s
				INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
				LEFT JOIN {$wpdb->postmeta} pm_price
					ON p.ID = pm_price.post_id AND pm_price.meta_key = 'gg_class_price_dropin'
				LEFT JOIN {$wpdb->posts} ip ON s.instructor_id = ip.ID
				LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
				WHERE s.id = %d",
				DbTables::sessions(),
				$session_id
			)
		);

		return $row ?: null;
	}

	public function render(): void {
		$is_fragment = null !== $this->fragment_ctx;
		$is_editor   = ! $is_fragment && self::is_edit_mode();

		// Modal-host mode (rule 122 modal-styling convention). On the live page
		// render only a hidden marker carrying this widget's Style scope so a
		// Schedule / Sessions List "Book" popup on the same page is skinned by
		// this widget instance (gg-booking-booking-core.js → openBookingModal()
		// rebuilds the {{WRAPPER}} chain around the fetched form). Fragment mode
		// is the popup content itself, so it always renders the form regardless.
		// In the editor we show the styleable form placeholder so the Style tab
		// has something to act on in-canvas.
		if ( ! $is_fragment && 'host' === (string) ( $this->get_settings_for_display( 'render_mode' ) ?? 'inline' ) ) {
			if ( $is_editor ) {
				$this->render_editor_placeholder( true );
			} else {
				\GatherGrove\Booking\Services\FormsBridge::enqueue_for_all_active();
				$this->render_modal_host();
			}
			return;
		}

		if ( $is_editor ) {
			$this->render_editor_placeholder();
			return;
		}

		// Inline form waivers (#308): a waiver's form is fetched over REST
		// when the gate asks for it, so Forms' assets must already be here.
		\GatherGrove\Booking\Services\FormsBridge::enqueue_for_all_active();

		if ( $is_fragment ) {
			$settings = $this->fragment_default_settings();
			// Inherit the placed "Modal host" widget's content settings (toggles,
			// labels, button text, success message) so the popup mirrors what the
			// studio configured on the page — its Style CSS already matches via the
			// JS wrapper-chain rebuild. Two modal-specific overrides are forced
			// AFTER the merge: the title (the dialog header already shows the class
			// name, so an in-form title would duplicate it) and redirect-on-success
			// (the modal closes + refreshes the schedule instead of navigating).
			if ( ! empty( $this->fragment_host_settings ) ) {
				// Whitelist the merge to keys the fragment defaults define, so a
				// crafted host_post/host_el pair can't inject arbitrary settings
				// into the fragment render (mirrors AppointmentBookingWidget).
				$settings                        = array_merge( $settings, array_intersect_key( $this->fragment_host_settings, $settings ) );
				$settings['show_title']          = '';
				$settings['redirect_on_success'] = '';
			}
		} else {
			$settings = $this->get_settings_for_display();
		}

		// `?session_id=` accepts either the legacy auto-increment id OR
		// the new uuid public handle (Session D alignment work).
		// Session::resolve_handle resolves both to an int row id. In fragment
		// mode the controller has already resolved it to an int.
		$session_id = $is_fragment
			? (int) $this->fragment_ctx['session_id']
			: ( isset( $_GET['session_id'] ) ? Session::resolve_handle( sanitize_text_field( wp_unslash( $_GET['session_id'] ) ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-booking-form-wrapper">';

		if ( 0 === $session_id ) {
			echo '<div class="gg-booking-notice">';
			echo esc_html__( 'Please select a class from the schedule to book.', 'gather-grove-booking' );
			echo '</div>';
			echo '</div>'; // .gg-booking-booking-form-wrapper
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		$session = $this->fetch_session( $session_id );

		if ( null === $session ) {
			echo '<div class="gg-booking-notice gg-booking-notice--error">';
			echo esc_html__( 'Session not found.', 'gather-grove-booking' );
			echo '</div>';
			echo '</div>'; // .gg-booking-booking-form-wrapper
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		// In fragment mode, surface the class name so the modal dialog gets an
		// accessible heading (aria-labelledby) without the form having to
		// re-render its own title.
		if ( $is_fragment && null !== $this->fragment_out ) {
			$this->fragment_out['title'] = (string) ( $session->class_name ?? '' );
		}

		// Guest-booking gate. When the viewer is not logged in and this
		// placement disallows guest booking (the control defaults to the global
		// booking.guest_booking_enabled setting), show a login gate instead of
		// the form. Server-side enforcement of the global setting lives in
		// BookingsController::create_booking (rule 138 — UI hide pairs with a
		// server check). Logged-in viewers always pass.
		if ( ! is_user_logged_in() && 'yes' !== ( $settings['guest_booking_allowed'] ?? 'yes' ) ) {
			$this->render_login_gate( $session );
			echo '</div>'; // .gg-booking-booking-form-wrapper
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		
		// class replaces the booking form — including the enrollment panel
		// below — with an Apply / application-received / closed panel until
		// the viewer's Forms application for this class is approved. UI only;
		// server-side enforcement lives in BookingService Step 2c-2 (drop-ins)
		// and EnrollmentService::is_eligible (enrollments) — rule 138 pairing.
		

		
		// When the resolved session belongs to an enrollment-mode class, the
		// booking form is replaced with a course-level "Enroll in this course"
		// panel — even single-session drop-in attempts go through enrollment,
		// unless the class explicitly allowed alongside drop-ins. The panel
		// handles its own Stripe flow independently of the per-session booking
		
		// stripped from the free WordPress.org build; no class can be in
		// enrollment mode there (the Class editor's enrollment option is
		// stripped too), so the booking form renders normally below.
		//
		// Alongside-drop-in (rule 112 escape (a), rule 155): enrollment stays
		// the default and prominent CTA, but the panel offers a "drop in to
		// this session" link that reloads with ?gg_dropin=1. On that request we
		// fall through to the standard booking form, which prices the seat from
		// `gg_class_price_dropin` (see fetch_session()) and reuses the whole
		// existing per-session Stripe flow — no duplicated payment surface.
		// BookingService::create_booking() independently re-checks the same
		// meta, so a hand-typed ?gg_dropin=1 on a course that never opted in
		// still fails closed with error_code='enrollment_required'.
		

		// Membership-restricted class gate. Renders an informational panel
		// instead of the booking form when the current viewer cannot book.
		$gate = $this->check_membership_access( (int) $session->class_id, get_current_user_id() );
		if ( ! $gate['can_access'] ) {
			$this->render_membership_gate( $gate, $session );
			echo '</div>'; // .gg-booking-booking-form-wrapper
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		$is_bookable = CapacityService::is_session_bookable( $session_id );

		// Held-seat override: when a waitlist-notified client arrives from the
		// offer email, WaitlistService::promote_next() has already incremented
		// seats_taken to hold the seat for them, so CapacityService sees the
		// session as full. Without this override the widget would render the
		// waitlist form again (which has no payment UI) and the re-submission
		// would succeed via BookingService's held-seat path but land in
		// payment_status='pending' until BookingCleanupJob sweeps it.
		//
		// Two unlock paths:
		//   1. Logged-in user has a 'notified' row tied to their gg_clients.id
		//   2. Visitor arrived with a valid signed offer token in the URL
		//      (?wl={waitlist_id}&t={hash}) — used for guests and for users
		//      who are not logged in on the device where they opened the
		//      email. Token issuance + verification live in WaitlistService
		//      and bind to notified_at so re-promotions invalidate old tokens.
		$has_waitlist_offer   = false;
		$offer_prefill        = [];
		$session_in_future    = 'scheduled' === $session->status
			&& strtotime( (string) $session->start_datetime ) > time();

		if ( ! $is_bookable && $session_in_future && is_user_logged_in() ) {
			$viewer_client_id = ClientService::get_or_create( get_current_user_id() );
			if ( $viewer_client_id > 0 ) {
				global $wpdb;
				$has_waitlist_offer = (bool) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT 1 FROM %i
						 WHERE session_id = %d
						   AND client_id  = %d
						   AND status     = 'notified'
						 LIMIT 1",
						DbTables::waitlist(),
						$session_id,
						$viewer_client_id
					)
				);
				if ( $has_waitlist_offer ) {
					$is_bookable = true;
				}
			}
		}

		// Token path is restricted to logged-out visitors. If the viewer is
		// logged in as the offer recipient, Check 1 above already unlocked
		// the form. If they're logged in as a different person, we don't
		// want to bind an offer from email B to account A — they should
		// log out and re-click the link, or book normally.
		if ( ! $has_waitlist_offer && $session_in_future && ! is_user_logged_in() ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended — read-only token check; write path re-validates server-side.
			// `?wl=` accepts the legacy auto-increment id OR the new uuid
			// (Session D alignment). The signed token in `?t=` is bound
			// to the int id + created_at, so resolution to an int id is
			// the only path forward — Waitlist::resolve_handle does both.
			$token_wl_id = $is_fragment
				? (int) $this->fragment_ctx['wl']
				: ( isset( $_GET['wl'] ) ? Waitlist::resolve_handle( sanitize_text_field( wp_unslash( $_GET['wl'] ) ) ) : 0 );
			$token_str   = $is_fragment
				? (string) $this->fragment_ctx['t']
				: ( isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '' );
			// phpcs:enable
			if ( $token_wl_id > 0 && '' !== $token_str ) {
				$offer_row = null;
					
					
					
					
				if ( $offer_row && (int) $offer_row->session_id === $session_id ) {
					$has_waitlist_offer = true;
					$is_bookable        = true;

					// Resolve prefill from the row. When the row has a client_id,
					// look up the canonical email/name on the WP user so the
					// prefill matches what the server will Step-1b resolve to.
					$prefill_email = (string) ( $offer_row->guest_email ?? '' );
					$prefill_name  = (string) ( $offer_row->guest_name  ?? '' );

					if ( ! empty( $offer_row->client_id ) ) {
						global $wpdb;
						$client = $wpdb->get_row(
							$wpdb->prepare(
								"SELECT c.email, c.name, u.user_email, u.display_name
								 FROM %i c
								 LEFT JOIN {$wpdb->prefix}users u ON u.ID = c.user_id
								 WHERE c.id = %d",
								DbTables::clients(),
								(int) $offer_row->client_id
							)
						);
						if ( $client ) {
							if ( ! empty( $client->user_email ) ) {
								$prefill_email = (string) $client->user_email;
							} elseif ( ! empty( $client->email ) ) {
								$prefill_email = (string) $client->email;
							}
							if ( '' === $prefill_name ) {
								$prefill_name = (string) ( $client->display_name ?? $client->name ?? '' );
							}
						}
					}

					$name_parts    = explode( ' ', trim( $prefill_name ), 2 );
					$offer_prefill = [
						'first_name' => $name_parts[0] ?? '',
						'last_name'  => $name_parts[1] ?? '',
						'email'      => $prefill_email,
					];
				}
			}
		}

		// Stamp the logged-in user's own email onto the form so JS can detect
		// when the user has typed someone else's email into the waitlist field
		// (used to surface the "waitlist is for yourself only" notice).
		// Waiver FIRST (#313, rule 175): mark a class that requires a waiver so
		// the JS puts it between the details and payment (GET waivers/owed).
		$waiver_first = [] !== \GatherGrove\Booking\Services\WaiverService::get_required_waiver_ids( (int) $session->class_id );
		// data-gg-pay (1.258.0): none | maybe | required — lets the
		// waiver-first note stop promising a payment step on a free class.
		$pay_class_id = (int) $session->class_id;
		$pay_price    = (float) ( $session->class_price ?? 0 );
		$pay_sliding  = ClassPrice::is_pwyw( $pay_class_id );
		$pay_state    = self::pay_state(
			$pay_price,
			$pay_sliding,
			ClassPrice::allows_free( $pay_class_id ),
			// Only asked when it can change the answer (a free, fixed class).
			! $pay_sliding && $pay_price <= 0.0 && self::packages_offered( $pay_class_id )
		);
		echo '<form id="gg-booking-booking-form" class="gg-booking-booking-form" data-session-id="' . esc_attr( (string) $session_id ) . '"'
			. ' data-gg-pay="' . esc_attr( $pay_state ) . '"'
			. ( $waiver_first ? ' data-gg-waiver-first="1"' : '' )
			. ( is_user_logged_in() ? ' data-current-user-email="' . esc_attr( (string) wp_get_current_user()->user_email ) . '"' : '' ) . '>';

		// Honeypot — hidden off-screen via .gg-booking-hp; humans don't fill it, bots do.
		// Server-side rejection lives in BookingsController::create_booking().
		// Covers both the main booking form and the waitlist-join form (they
		// share this single <form> element, branching by action_type input).
		echo '<input type="text" name="gg_check" value="" tabindex="-1" autocomplete="off" aria-hidden="true" class="gg-booking-hp" />';

		// Signed render-time stamp backing the controller's time-trap. See
		// SubmissionStamp — safe behind a page cache, since an aged stamp only
		// ever passes.
		printf(
			'<input type="hidden" name="gg_ts" value="%s" />',
			esc_attr( \GatherGrove\Booking\Utilities\SubmissionStamp::issue() )
		);

		if ( ( $settings['show_title'] ?? 'yes' ) === 'yes' && ! empty( $settings['form_title'] ) ) {
			echo '<h2 class="gg-booking-booking-form__title">' . esc_html( (string) $settings['form_title'] ) . '</h2>';
		}

		if ( 'yes' === ( $settings['show_session_summary'] ?? '' ) ) {
			$this->render_session_summary( $session );
		}

		if ( $has_waitlist_offer ) {
			echo '<div class="gg-booking-notice gg-booking-notice--success" style="margin-bottom:16px;">';
			echo esc_html__( 'A spot opened up for you! Complete your booking below to claim it.', 'gather-grove-booking' );
			echo '</div>';
		}

		if ( ! $is_bookable ) {
			echo '<div class="gg-booking-notice gg-booking-notice--warning">';
			echo esc_html__( 'This session is full. Join the waitlist below.', 'gather-grove-booking' );
			echo '</div>';
			// Hidden by default. JS shows it only when a logged-in user types a
			// different email than their own into the waitlist email field —
			// that's the only signal we have that they think they're adding
			// someone else.
			echo '<p id="gg-booking-waitlist-self-only-note" class="gg-booking-form__waitlist-note" style="display:none;margin:0 0 16px;font-size:13px;color:var(--gg-color-text-muted);">';
			echo esc_html( sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Waitlist sign-ups are for yourself only — to add someone else, please contact %s directly.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ) );
			echo '</p>';
			$this->render_waitlist_form( $session_id, $settings );
			echo '<div class="gg-booking-booking-form__feedback"></div>';
			echo '</form>';
			echo '<div id="gg-booking-success" class="gg-booking-notice gg-booking-notice--success" style="display:none;"></div>';
			echo '<div id="gg-booking-errors" class="gg-booking-notice gg-booking-notice--error" style="display:none;"></div>';
			echo '</div>'; // .gg-booking-booking-form-wrapper
			echo '</div>'; // .gg-booking-widget-inner
			return;
		}

		// Resolve the logged-in user's gg_clients.id once — reused for both
		// available-packages lookup and the already-booked duplicate check.
		$current_client_id  = 0;
		$is_already_booked  = false;
		if ( is_user_logged_in() && $session_id > 0 ) {
			global $wpdb;
			$current_client_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE user_id = %d",
					DbTables::clients(),
					get_current_user_id()
				)
			);
			if ( $current_client_id > 0 ) {
				$is_already_booked = Booking::exists_for_session_and_client(
					$session_id,
					$current_client_id
				);
			}
		}

		// Fetch available packages for logged-in users. memberships-and-packs
		
		// WordPress.org build and no packages exist there, so the payment
		// options fall back to drop-in / balance / Stripe only.
		$packages = [];
		

		// Already-booked notice — when the logged-in user has a confirmed
		// booking for this session, force the form into for-someone mode so
		// they can book a friend instead of bouncing off the server-side
		// duplicate guard. The toggle is locked so they can't uncheck it
		// (unchecking would just produce the duplicate error on submit).
		if ( $is_already_booked ) {
			$this->render_add_seats( $session_id, $current_client_id );
		}

		$this->render_booking_fields( $settings, $offer_prefill );

		// Group booking seats stepper (v0.7.65, rule 130). Renders only when
		// the class has gg_class_allow_group_booking enabled AND at least 2
		// seats remain on this session — single-seat sessions don't need a
		// stepper. Capped by min( class max, seats actually available ).
		// When the class doesn't allow group booking, a hidden input keeps
		// the form payload shape stable.
		$this->render_seats_stepper( $session );

		// Stripe Elements card mount point — JS will populate.
		$dropin_price = (float) ( $session->class_price ?? 0 );
		$pub_key      = (string) SettingsManager::get( 'payments.stripe_publishable_key', '' );
		// Pay-What-You-Want (v0.7.70): card needed even when dropin_price=0
		// if PWYW is enabled, because the chosen amount can be > 0. Read
		// the flag here so $needs_card reflects the runtime payment shape.
		$pwyw_enabled_for_card = (bool) get_post_meta( (int) $session->class_id, 'gg_class_pwyw_enabled', true );
		$needs_card   = ( $dropin_price > 0 || $pwyw_enabled_for_card ) && '' !== $pub_key;

		// Resolve the viewer's studio credit balance — only relevant when
		// logged in. Guests can't pay with balance (no client row to debit).
		$viewer_balance = $current_client_id > 0
			? \GatherGrove\Booking\Services\BalanceService::get_balance( $current_client_id )
			: 0.00;

		// Stage 2.D: per-class "book now, pay later" toggle. When on,
		// the balance option is offered even when balance < price.
		$class_allows_overdraft = (bool) get_post_meta( (int) $session->class_id, 'gg_class_allow_balance_overdraft', true );

		// Pay-What-You-Want (v0.7.70 / rule 135). When on, the booking
		// form renders a chosen-amount input alongside the dropin payment
		// option. Min/max stored regardless of toggle state; we only read
		// the bounds when actually rendering the input.
		$pwyw_enabled = (bool) get_post_meta( (int) $session->class_id, 'gg_class_pwyw_enabled', true );
		$pwyw_min     = $pwyw_enabled ? (float) get_post_meta( (int) $session->class_id, 'gg_class_pwyw_min', true ) : 0.0;
		$pwyw_max     = $pwyw_enabled ? (float) get_post_meta( (int) $session->class_id, 'gg_class_pwyw_max', true ) : 0.0;

		// Family Accounts (Phase 1, spec §3.1): "Who is this for?" member
		// selector — renders only for a logged-in payer with ≥1 household member
		// and the feature unlocked. Default = Myself, so the common case is
		// untouched. Sits above payment options; the booking JS hides the seats
		// stepper + forces single-seat when a member is chosen. Studio can hide the
		// whole picker via the "Show Family/Household Picker" toggle. The SWITCHER's
		// off-value is '' (empty), NOT 'no' — test the explicit 'yes' so toggling
		// off actually hides the picker (was `'no' !== …`, which is always true for
		// the empty off-value, so the toggle never hid anything).
		if ( 'yes' === ( $settings['show_household_selector'] ?? 'yes' ) ) {
			$this->render_member_selector( $current_client_id, $gate );
		}

		// Member pricing (Membership Benefits arc — Phase 1). If the logged-in
		// viewer owns a package that discounts this class's drop-in price, resolve
		// it now so the drop-in option shows the member price. PWYW classes let
		// the booker name their own amount, so member pricing does not apply there.
		
		
		
		// from the free build — matching the package fetch above. PWYW classes
		// let the booker name their own amount, so member pricing never applies.
		$member_price = null;
		

		// Always render payment options — JS will populate dynamically for
		// guests after email entry.
		// Sliding scale (1.259.0): the suggested amount pre-fills the input and
		// the studio's note sits under it — both from ClassPrice, so the form
		// and the server's blank-amount fallback agree.
		$pwyw_suggested = $pwyw_enabled ? ClassPrice::suggested( (int) $session->class_id, $dropin_price ) : 0.0;
		$pwyw_note      = $pwyw_enabled ? ClassPrice::note( (int) $session->class_id, $pwyw_suggested ) : '';
		$this->render_payment_options( $packages ?? [], $dropin_price, $viewer_balance, $current_client_id > 0, $class_allows_overdraft, $pwyw_enabled, $pwyw_min, $pwyw_max, $member_price, ClassPrice::allows_free( (int) $session->class_id ), $current_client_id, $pwyw_suggested, $pwyw_note );

		// Membership-suggestion signpost (v1.19.0): on a NON-restricted class that
		// a membership would cover, tell the viewer such a membership exists. They
		// would otherwise never learn it from the booking flow. Memberships the
		// viewer can start IN-FLOW (subscribe-and-book, 1.147.0) render as a
		// "Subscribe" payment option instead and are left out of the signpost;
		// everything else (guests, approval pending, invoiced, bands) keeps
		// the pointer to the Memberships page. No-op in the free build.
		

		// Buy for someone else toggle — shown regardless of packages, but only
		// to a logged-in viewer: the server refuses an anonymous gift (it
		// minted accounts for arbitrary emails past the waiver gate), so a
		// guest must not be offered a switch that fails on submit.
		// When the user is already booked for this session, the toggle is
		// pre-checked and disabled so they cannot revert to a self-booking
		// that the server would reject.
		if ( is_user_logged_in() ) :
		echo '<div class="gg-booking-for-someone-wrapper">';
		echo '<label class="gg-booking-toggle-label">';
		printf(
			'<input type="checkbox" id="gg-booking-for-someone"%s%s>',
			$is_already_booked ? ' checked' : '',
			$is_already_booked ? ' disabled' : ''
		);
		echo '<span>' . esc_html__( 'Send this as a gift to someone else', 'gather-grove-booking' ) . '</span>';
		echo '</label>';
		echo '<p class="gg-booking-field-hint gg-booking-for-someone-hint" style="font-size:12px;margin:4px 0 0;color:var(--gg-color-text-muted);">'
			. esc_html__( 'The booking goes to this person and they get the confirmation. Attending yourself and bringing guests? Use the number-of-seats option instead.', 'gather-grove-booking' )
			. '</p>';

		printf(
			'<div id="gg-booking-recipient" style="display:%s;margin-top:12px;">',
			$is_already_booked ? 'block' : 'none'
		);

		echo '<div class="gg-booking-form-row">';
		echo '<label for="gg-booking-recipient-name">' . esc_html__( 'Recipient Name', 'gather-grove-booking' ) . '</label>';
		echo '<input type="text" id="gg-booking-recipient-name" class="gg-booking-input" placeholder="' . esc_attr__( 'Their full name', 'gather-grove-booking' ) . '">';
		echo '</div>';

		echo '<div class="gg-booking-form-row">';
		echo '<label for="gg-booking-recipient-email">' . esc_html__( 'Recipient Email', 'gather-grove-booking' ) . '</label>';
		echo '<input type="email" id="gg-booking-recipient-email" class="gg-booking-input" placeholder="' . esc_attr__( 'their@email.com', 'gather-grove-booking' ) . '">';
		echo '<div id="gg-booking-recipient-status" style="font-size:12px;margin-top:4px;color:var(--gg-color-text-muted);"></div>';
		echo '<p id="gg-booking-new-account-notice" class="gg-booking-field-hint" style="display:none;color:var(--gg-color-accent);font-size:12px;margin-top:6px;">'
			. esc_html__( 'A new account will be created automatically for this person.', 'gather-grove-booking' )
			. '</p>';
		echo '</div>';

		echo '</div>'; // #gg-booking-recipient
		echo '</div>'; // .gg-booking-for-someone-wrapper
		endif;

		// Promo code row — visible only when drop-in or purchase-to-book is
		// selected (JS toggles). Rendered above card details so a code that
		// zeroes out the total hides the card field before the user enters it.
		if ( ( $settings['show_promo_code'] ?? 'yes' ) === 'yes' ) {
			echo '<div class="gg-booking-promo-row" id="gg-booking-promo-row" style="display:none;">';
			echo '<div class="gg-booking-promo-input-wrap">';
			echo '<input type="text" id="gg-booking-promo-code-input" placeholder="' . esc_attr__( 'Gift card or promo code', 'gather-grove-booking' ) . '" autocomplete="off" class="gg-booking-input gg-booking-promo-input" />';
			echo '<button type="button" id="gg-booking-promo-apply-btn" class="gg-booking-btn gg-booking-btn--secondary gg-booking-promo-apply-btn">' . esc_html__( 'Apply', 'gather-grove-booking' ) . '</button>';
			echo '</div>';
			echo '<div id="gg-booking-promo-feedback" class="gg-booking-promo-feedback"></div>';
			echo '<div id="gg-booking-promo-summary" class="gg-booking-promo-summary" style="display:none;"></div>';
			echo '</div>';
		}

		
		// class's intake form renders inline before the payment fields; the
		// booking JS listens for Forms' gg-forms:submitted event, captures the
		// entry uuid, and sends it with the booking payload (guests included —
		// possession is the proof). Rule 138: UX only; BookingService Step
		// 2c-3 enforces server-side. Dispatched via Forms' shortcode (never
		// Forms classes — rule 152).
		

		// Optional permissions (rule 247): photo / video and the like, per
		// person being booked. Never required; the JS fills it per the
		// "Who is this for?" choice and the server records answers only after
		// the booking is made.
		\GatherGrove\Booking\Frontend\OptionalConsentFields::render( 'gg-booking-opt-consents' );

		// Stripe card element container — always rendered when Stripe is
		// configured; JS toggles visibility based on the selected payment method.
		if ( '' !== $pub_key ) {
			echo '<div id="gg-booking-card-wrapper" class="gg-booking-booking-form__field"' . ( $needs_card ? '' : ' style="display:none;"' ) . '>';
			echo '<label class="gg-booking-booking-form__label" for="gg-booking-card-element">' . esc_html__( 'Card Details', 'gather-grove-booking' ) . '</label>';
			echo '<div id="gg-booking-card-element" class="gg-booking-booking-form__input gg-booking-booking-form__input--card"></div>';
			echo '<div id="gg-booking-card-errors" class="gg-booking-notice gg-booking-notice--error" style="display:none;" role="alert"></div>';
			echo '</div>';
		}

		// Hidden config inputs consumed by JS.
		echo '<input type="hidden" id="gg-booking-session-id" name="session_id" value="' . esc_attr( (string) $session_id ) . '" />';
		echo '<input type="hidden" name="payment_required" value="' . esc_attr( '' !== $pub_key ? '1' : '0' ) . '" />';
		if ( 'yes' === ( $settings['redirect_on_success'] ?? '' ) ) {
			$redirect = $settings['success_redirect_url']['url'] ?? '';
			echo '<input type="hidden" name="redirect_url" value="' . esc_url( (string) $redirect ) . '" />';
		}

		echo '<button type="submit" class="gg-booking-booking-form__submit gg-booking-btn gg-booking-btn--primary">';
		echo esc_html( (string) ( $settings['submit_button_text'] ?? __( 'Confirm Booking', 'gather-grove-booking' ) ) );
		echo '</button>';

		// Refund terms (rule 184): what a cancel will actually return, in plain
		// words, for this class — the same text the confirmation email states.
		// Covers a pack bought here too (purchase-and-book books this class).
		echo wp_kses_post( \GatherGrove\Booking\Services\RefundTerms::render_html( (int) ( $session->class_id ?? 0 ) ) );

		// The studio's own cancellation policy text, after the terms.
		$cancellation_policy = SettingsManager::get( 'general.cancellation_policy', '' );
		if ( ! empty( $cancellation_policy ) ) {
			echo '<div class="gg-booking-cancellation-policy">';
			echo wp_kses_post( $cancellation_policy );
			echo '</div>';
		}

		// Terms & Conditions checkbox from settings.
		$tnc_type     = SettingsManager::get( 'general.tnc_type', 'none' );
		$tnc_label    = SettingsManager::get( 'general.tnc_label', __( 'I agree to the Terms & Conditions', 'gather-grove-booking' ) );
		$tnc_required = SettingsManager::get( 'general.tnc_required', '0' );
		$tnc_text     = SettingsManager::get( 'general.tnc_text', '' );
		$tnc_url      = SettingsManager::get( 'general.tnc_url', '' );

		if ( 'none' !== $tnc_type ) {
			if ( 'url' === $tnc_type && ! empty( $tnc_url ) ) {
				$tnc_label_html = sprintf(
					'%s &mdash; <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
					esc_html( $tnc_label ),
					esc_url( $tnc_url ),
					esc_html__( 'Read our Terms & Conditions', 'gather-grove-booking' )
				);
			} elseif ( 'text' === $tnc_type && ! empty( $tnc_text ) ) {
				$tnc_label_html = sprintf(
					'%s &mdash; <a href="#" class="gg-booking-tnc-modal-trigger">%s</a>',
					esc_html( $tnc_label ),
					esc_html__( 'Read our Terms & Conditions', 'gather-grove-booking' )
				);
			} else {
				$tnc_label_html = esc_html( $tnc_label );
			}

			echo '<div class="gg-booking-tnc-wrapper">';
			echo '<label class="gg-booking-tnc-label">';
			echo '<input type="checkbox" id="gg_tnc_accepted" name="gg_tnc_accepted" value="1"';
			if ( '1' === $tnc_required ) {
				echo ' required';
			}
			echo '>';
			echo '<span>' . wp_kses( $tnc_label_html, [
				'a' => [
					'href'   => [],
					'target' => [],
					'rel'    => [],
					'class'  => [],
				],
			] ) . '</span>';
			echo '</label>';
			echo '</div>';

			// T&C modal for text type.
			if ( 'text' === $tnc_type && ! empty( $tnc_text ) ) {
				// T&C content mounts into the shared GGModal primitive (GGModal
				// owns the overlay + header + close X), so it's cohesive with every
				// other GG popup. Rendered into a hidden host; bindTncModal() in
				// gather-grove-booking-core.js moves it in on the trigger click.
				echo '<div id="gg-booking-tnc-host" hidden>';
				echo '<div id="gg-booking-tnc-fields" data-gg-title="' . esc_attr__( 'Terms & Conditions', 'gather-grove-booking' ) . '">';
				echo '<div class="gg-booking-modal__body gg-booking-tnc-body">';
				echo wp_kses_post( wpautop( $tnc_text ) );
				echo '</div>';
				echo '<div class="gg-booking-modal__footer">';
				echo '<button type="button" class="gg-booking-btn gg-booking-btn--primary" id="gg-booking-tnc-accept">';
				echo esc_html__( 'I Accept', 'gather-grove-booking' );
				echo '</button>';
				echo '</div>';
				echo '</div></div>';
			}
		}

		echo '<div class="gg-booking-booking-form__feedback" data-success-message="' . esc_attr( (string) ( $settings['success_message'] ?? '' ) ) . '"></div>';

		echo '</form>';

		echo '<div id="gg-booking-success" class="gg-booking-notice gg-booking-notice--success" style="display:none;"></div>';
		echo '<div id="gg-booking-errors" class="gg-booking-notice gg-booking-notice--error" style="display:none;"></div>';

		// Build the packages payload once (shared by both render modes).
		$packages_payload = [];
		if ( ! empty( $packages ) ) {
			$packages_payload = array_map(
				function ( $pkg ) {
					return [
						'package_id'         => $pkg->package_id,
						'is_owned'           => $pkg->is_owned,
						'is_valid'           => $pkg->is_valid,
						'client_package_id'  => $pkg->client_package_id,
						'sessions_remaining' => $pkg->sessions_remaining,
						'price'              => $pkg->price,
					];
				},
				$packages
			);
		}

		// Per-session drop-in info merged into the booking JS config.
		$dropin_config = [
			'dropinPrice'    => $dropin_price,
			'dropinLabel'    => self::dropin_option_label(),
			'sessionClassId' => (int) ( $session->class_id ?? 0 ),
			'isLoggedIn'     => is_user_logged_in(),
			'myAccountUrl'   => esc_url( (string) SettingsManager::get( 'general.my_account_page_url', '' ) ),
			'restUrl'        => esc_url_raw( rest_url( 'gather-grove/booking/v1/' ) ),
			'nonce'          => Nonce::for_output(),
			'i18n'           => [
				'yourCredits'       => __( 'Your Credits', 'gather-grove-booking' ),
				'buyAPackage'       => __( 'Buy a Package', 'gather-grove-booking' ),
				'subscribe'         => __( 'Subscribe', 'gather-grove-booking' ),
				'availablePackages' => __( 'Available Packages', 'gather-grove-booking' ),
				'payNow'            => __( 'Pay Now', 'gather-grove-booking' ),
				'free'              => __( 'Free', 'gather-grove-booking' ),
				// Family Accounts (Phase 2) — funding picker group labels.
				'credits'           => __( 'Credits', 'gather-grove-booking' ),
				'useOn'             => __( 'use on', 'gather-grove-booking' ),
				'accountBalance'    => __( 'Account Balance', 'gather-grove-booking' ),
				'buyFor'            => __( 'buy for', 'gather-grove-booking' ),
				'buyForYourself'    => __( 'buy for yourself', 'gather-grove-booking' ),
			],
		];

		if ( $is_fragment ) {
			// Fragment mode: hand the config + packages back to
			// render_form_fragment() for the REST envelope. The modal mount
			// merges them into window.gatherGroveBooking — inline <script>
			// tags don't execute when the HTML is injected via innerHTML.
			if ( null !== $this->fragment_out ) {
				$this->fragment_out['config']   = $dropin_config;
				$this->fragment_out['packages'] = $packages_payload;
			}
		} else {
			// Page mode: emit the packages JSON + the per-session config as an
			// inline script positioned 'before' the gather-grove-booking.js
			// <script> tag so window.gatherGroveBooking is fully populated
			// before the IIFE runs (rule 36).
			if ( ! empty( $packages_payload ) ) {
				wp_add_inline_script(
					'gather-grove-booking',
					'window.gatherGroveBookingPackages = ' . wp_json_encode( $packages_payload ) . ';',
					'before'
				);
			}
			// i18n is merged key by key (1.253.1): a shallow Object.assign
			// replaced the page-level booking i18n with this per-session
			// handful, so the waiver step and pack labels fell back to English.
			wp_add_inline_script(
				'gather-grove-booking',
				'( function ( c ) { var p = window.gatherGroveBooking || {}; c.i18n = Object.assign( {}, p.i18n || {}, c.i18n || {} ); window.gatherGroveBooking = Object.assign( p, c ); } )( ' . wp_json_encode( $dropin_config ) . ' );',
				'before'
			);
		}

		echo '</div>'; // .gg-booking-booking-form-wrapper
		echo '</div>'; // .gg-booking-widget-inner
	}
}
