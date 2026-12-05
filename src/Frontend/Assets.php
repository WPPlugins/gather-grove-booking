<?php
/**
 * Front-end asset registrar — every Booking script and stylesheet handle,
 * registered on `wp_enqueue_scripts` whether or not Elementor is active.
 *
 * Until 1.252.0 these handles were registered only from Elementor's
 * `elementor/frontend/after_register_*` hooks (ElementorManager), so a site
 * without Elementor had no booking script, no stylesheet and no
 * `gatherGroveBooking` config: the shortcodes rendered markup that nothing
 * styled or drove. Now this class owns the handles; ElementorManager's asset
 * hooks delegate here, so the widgets and the shortcodes share ONE set of
 * handles (same names as before — nothing that depends on them moves).
 *
 * Registration is idempotent per request: whichever caller runs first
 * (wp_enqueue_scripts:1, or Elementor's after_register_* hook) registers, the
 * other is a no-op. Nothing is ENQUEUED globally (rule 4): a widget declares
 * its handles through get_script_depends()/get_style_depends(), a shortcode
 * calls {@see enqueue()} when it renders, and {@see enqueue_for_content()}
 * puts the stylesheet in the <head> when the queried post carries a Booking
 * shortcode.
 *
 * @package GatherGrove\Booking\Frontend
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Frontend;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\REST\Nonce;
use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class Assets {

	/** Handle for the canonical design-tokens stylesheet (assets/css/tokens/tokens.css). */
	public const TOKENS_HANDLE = 'gg-booking-tokens';

	/** The shared widget/shortcode stylesheet. */
	public const STYLE = 'gather-grove-booking';

	/** The shared core script (window.gatherGrove, GGModal, GGLogin). */
	public const CORE_SCRIPT = 'gather-grove-booking-core';

	/** window.ggFormatMoney — money in the site's language (assets/js/gg-money.js). */
	public const MONEY_SCRIPT = 'gather-grove-money';

	private static bool $scripts_registered = false;

	private static bool $styles_registered = false;

	/**
	 * Hooks the registrar. Called once from Plugin at boot, Elementor or not.
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', [ self::class, 'register' ], 1 );
		add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue_for_content' ], 15 );
	}

	/**
	 * Registers every script and stylesheet handle (never enqueues).
	 */
	public static function register(): void {
		self::register_scripts();
		self::register_styles();
	}

	/**
	 * Enqueues the shared stylesheet + core script plus the given handles.
	 * A shortcode calls this when it renders — the shortcode counterpart of a
	 * widget's get_script_depends()/get_style_depends().
	 *
	 * @param list<string> $scripts Extra script handles.
	 * @param list<string> $styles  Extra style handles.
	 */
	public static function enqueue( array $scripts = [], array $styles = [] ): void {
		self::register();
		wp_enqueue_style( self::STYLE );
		foreach ( $styles as $style ) {
			wp_enqueue_style( $style );
		}
		wp_enqueue_script( self::CORE_SCRIPT );
		foreach ( $scripts as $script ) {
			wp_enqueue_script( $script );
		}
	}

	/**
	 * Puts the stylesheet in the <head> when the queried post carries a
	 * Booking shortcode, so a classic-theme page never flashes unstyled and
	 * the brand injectors (Frontend, wp_enqueue_scripts:20/25) find the
	 * handle enqueued. A shortcode rendered from somewhere this cannot see (a
	 * widget area, a builder template) still enqueues at render; the sheet then
	 * prints in the footer and the injectors retry there.
	 */
	public static function enqueue_for_content(): void {
		$post = get_post();
		if ( ! is_singular() || ! $post instanceof \WP_Post ) {
			return;
		}
		if ( self::content_has_booking_shortcode( (string) $post->post_content ) ) {
			wp_enqueue_style( self::STYLE );
			wp_enqueue_script( self::CORE_SCRIPT );
		}
	}

	/**
	 * Whether a post body names any `[gather_grove_…]` Booking shortcode.
	 * Pure — unit-testable.
	 */
	public static function content_has_booking_shortcode( string $content ): bool {
		return false !== strpos( $content, '[gather_grove_' );
	}

	/**
	 * Registers (but does not enqueue) Gather Grove frontend scripts so that
	 * widgets can declare them via get_script_depends() and shortcodes can
	 * enqueue them by handle.
	 */
	public static function register_scripts(): void {
		if ( self::$scripts_registered ) {
			return;
		}
		self::$scripts_registered = true;

		wp_register_script( 'stripe-js', 'https://js.stripe.com/v3/', [], null, true );

		// window.ggFormatMoney (1.253.0) — a dependency of every script that
		// prints a price, so "22,00 €" on an Italian site matches the PHP side.
		self::register_money_script();

		// Generic modal host (Modal Arc, Phase 3a). A dependency of the core
		// booking script so window.GGModal is available wherever booking /
		// schedule / appointment JS runs.
		wp_register_script(
			'gather-grove-modal',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-modal.js',
			[ Nonce::HANDLE ],
			GATHER_GROVE_VERSION,
			true
		);

		// Inline form-waiver step (#308): window.GGWaiverFormStep, shared by
		// the class flow, the appointment widget and the portal's Review &
		// Sign modal. Small, config-free; rides along with the core script.
		wp_register_script(
			'gather-grove-waiver-form',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-waiver-form.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		// Optional permissions fieldset (rule 247): window.GGOptionalConsents,
		// shared by the class booking form and the Package Shop's membership
		// checkout. Config-free like the waiver step: callers pass restUrl +
		// nonce, the markup carries its own translated strings.
		wp_register_script(
			'gather-grove-opt-consents',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-opt-consents.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		// Late-cancel "what happens to the money?" prompt (rule 187) — the
		// instructor dashboard roster declares it; the admin registers its own.
		wp_register_script(
			'gather-grove-late-cancel-money',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-late-cancel-money.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		// Client notification channels grid (rule 188) — the account
		// dashboard's Notifications panel declares it. Config-free: the
		// panel carries its REST url + nonce as data attributes.
		wp_register_script(
			'gather-grove-notification-channels',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-notification-channels.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);

		wp_register_script(
			'gather-grove-booking-core',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gather-grove-booking-core.js',
			[ Nonce::HANDLE, 'gather-grove-modal', 'gather-grove-waiver-form', 'gather-grove-opt-consents', self::MONEY_SCRIPT ],
			GATHER_GROVE_VERSION,
			true
		);
		// Localised at REGISTRATION so the config rides along whenever the
		// handle reaches the page — by a widget's get_script_depends() at
		// render, not only by the page-level enqueue below.
		//
		// Alt payment methods (docs/alt-payment-methods-spec.md §4): the pay
		// panel draws a QR code client-side with the vendored qrcode.js — a
		// dependency only when the studio takes Venmo / Zelle / Other, so no
		// other page pays for it (rule 4). Same handle + file as the gift-card
		// print page; WordPress keeps the first registration.
		wp_register_script( 'gather-grove-qrcode', GATHER_GROVE_PLUGIN_URL . 'assets/js/vendor/qrcode.js', [], '1.4.4', true );
		$booking_deps = [ Nonce::HANDLE, 'gather-grove-booking-core', 'stripe-js', self::MONEY_SCRIPT ];
		if ( [] !== array_intersect( \GatherGrove\Booking\Services\AltPayments::enabled_methods(), \GatherGrove\Booking\Services\AltPayments::REMOTE_METHODS ) ) {
			$booking_deps[] = 'gather-grove-qrcode';
		}
		wp_register_script(
			'gather-grove-booking',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gather-grove-booking.js',
			$booking_deps,
			GATHER_GROVE_VERSION,
			true
		);

		// FullCalendar v6 — bundled locally (assets/js/vendor/) rather than
		// served from a CDN. WordPress.org requires all non-core scripts to
		// ship inside the plugin, not be called remotely.
		wp_register_script(
			'fullcalendar',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/vendor/fullcalendar.min.js',
			[],
			'6.1.20',
			true
		);

		// FullCalendar's locale pack (month / weekday names, toolbar buttons,
		// "all-day" …) — the official locales-all bundle of the same release,
		// ~25 KB. A calendar depends on it only when the site is not in
		// English ({@see fullcalendar_deps()}), so English pages never load it.
		wp_register_script(
			'fullcalendar-locales',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/vendor/fullcalendar-locales-all.min.js',
			[ 'fullcalendar' ],
			'6.1.20',
			true
		);

		wp_register_script(
			'gather-grove-calendar',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-schedule-calendar.js',
			array_merge( [ Nonce::HANDLE ], self::fullcalendar_deps() ),
			GATHER_GROVE_VERSION,
			true
		);

		// Class Discovery widget — live filtering of the class browse grid.
		// Depends on the core script so window.GGModal is available for the
		// opt-in card Book button (the core's delegated a[data-gg-modal] handler).
		wp_register_script(
			'gather-grove-discovery',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-discovery.js',
			[ Nonce::HANDLE, 'gather-grove-booking-core' ],
			GATHER_GROVE_VERSION,
			true
		);

		// Login widget — AJAX submit + modal. Declared as a script_depend on
		// LoginWidget so it only ships when a login widget is actually
		// rendered on the page.
		wp_register_script(
			'gather-grove-login',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-login.js',
			[ Nonce::HANDLE ],
			GATHER_GROVE_VERSION,
			true
		);

		wp_localize_script(
			'gather-grove-login',
			'gatherGroveLoginConfig',
			[
				'restUrl'     => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/login' ) ),
				// Register endpoint for the inline sign-up panel (LoginWidget
				// "Enable Sign-Up"). Same controller as the GGLogin modal, but
				// the widget renders its OWN panels so its styling applies.
				'registerUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/register' ) ),
				// Magic-link request endpoint (LoginWidget "Sign-in Method",
				// ADR 0013). The link ITSELF lands on /auth/magic — a browser
				// flow the JS never touches.
				'magicRequestUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/magic-request' ) ),
				'nonce'       => Nonce::for_output(),
				'i18n'        => [
					// Plain __() — JS writes via textContent so pre-escaped
					// entities would render literally (rule 92).
					'genericError' => __( 'Login failed. Please try again.', 'gather-grove-booking' ),
					'networkError' => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					'loginTitle'   => __( 'Log In', 'gather-grove-booking' ),
					'close'        => __( 'Close', 'gather-grove-booking' ),
					'phoneRequired' => __( 'Please enter a phone number.', 'gather-grove-booking' ),
					// Two-factor code step (rule 244).
					'twoFactorLabel'    => __( 'Authentication code', 'gather-grove-booking' ),
					'twoFactorFallback' => __( 'Trouble with the code? Use the standard login page.', 'gather-grove-booking' ),
				],
			]
		);

		// Appointment Booking widget — slot picker + booking form, plus the
		// modal host (Modal Arc PR-A2). Declared as a script_depend on
		// AppointmentBookingWidget so it only ships when an appointment-booking
		// widget is rendered. Depends on stripe-js for the Stripe Elements path
		// and gather-grove-modal so window.GGModal is loaded for the modal host.
		wp_register_script(
			'gather-grove-appointment-booking',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-appointment-booking.js',
			// gather-grove-booking-core carries the shared waiver-sign modal flow
			// (bindWaiverSignButtons) + the window.gatherGrove config the gate's
			// "Review & Sign" buttons need, so depend on it explicitly.
			[ Nonce::HANDLE, 'stripe-js', 'gather-grove-modal', 'gather-grove-booking-core', self::MONEY_SCRIPT ],
			GATHER_GROVE_VERSION,
			true
		);

		
		// picker + Stripe card. Declared as a script_depend on
		
		// only when the widget is on the page. Reads window.gatherGroveBooking
		// (localized below alongside the booking + appointment handles).
		
		

		

		// Services Showcase widget (Modal Arc PR-A2) — card grid that dispatches
		// open-appointment-modal events to the appointment modal host. Depends
		// on the modal host so window.GGModal exists for the isOpen() sync.
		// Declared as a script_depend on ServicesShowcaseWidget so it only
		// ships when a showcase widget is on the page.
		wp_register_script(
			'gather-grove-services-showcase',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-services-showcase.js',
			[ Nonce::HANDLE, 'gather-grove-modal' ],
			GATHER_GROVE_VERSION,
			true
		);

		// Password Reset widget — submits to /auth/reset-request and
		// /auth/reset (AuthController). Declared as a script_depend on
		// PasswordResetWidget so it only ships when the widget is on
		// the page.
		wp_register_script(
			'gather-grove-reset',
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-booking-reset.js',
			[ Nonce::HANDLE ],
			GATHER_GROVE_VERSION,
			true
		);

		wp_localize_script(
			'gather-grove-reset',
			'gatherGroveResetConfig',
			[
				'resetRequestUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/reset-request' ) ),
				'resetUrl'        => esc_url_raw( rest_url( 'gather-grove/booking/v1/auth/reset' ) ),
				'nonce'           => Nonce::for_output(),
				'i18n'            => [
					'genericError' => __( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
					'networkError' => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					'mismatch'     => __( 'Passwords don\'t match. Please try again.', 'gather-grove-booking' ),
					'tooShort'     => __( 'Password must be at least 8 characters.', 'gather-grove-booking' ),
					'success'      => __( 'Success.', 'gather-grove-booking' ),
				],
			]
		);

		// 🚨 LAST, after every handle above exists. wp_localize_script() on a
		// handle that is not yet registered returns false and attaches nothing —
		// 1.162.0 called this before the booking handles were registered, so
		// `gatherGroveBooking` never reached the schedule page and the booking
		// script bailed on its first line. AssetLocalizeOrderTest pins this.
		self::localize_core_config();
	}

	/**
	 * The FullCalendar handles a calendar script depends on: the bundle, plus
	 * its locale pack when the site language is not English (1.253.0).
	 *
	 * @return list<string>
	 */
	public static function fullcalendar_deps(): array {
		$locale = strtolower( \GatherGrove\Booking\Utilities\CurrencyHelper::locale() );
		if ( 'en' === $locale || str_starts_with( $locale, 'en_' ) || str_starts_with( $locale, 'en-' ) ) {
			return [ 'fullcalendar' ];
		}
		return [ 'fullcalendar', 'fullcalendar-locales' ];
	}

	/**
	 * Registers `gather-grove-money` (window.ggFormatMoney) with the site's
	 * locale + currency printed before it as window.ggMoney. Idempotent and
	 * public: the course checkout / balance / review scripts register outside
	 * this class and depend on the handle too.
	 */
	public static function register_money_script(): string {
		if ( wp_script_is( self::MONEY_SCRIPT, 'registered' ) ) {
			return self::MONEY_SCRIPT;
		}
		wp_register_script(
			self::MONEY_SCRIPT,
			GATHER_GROVE_PLUGIN_URL . 'assets/js/gg-money.js',
			[],
			GATHER_GROVE_VERSION,
			true
		);
		wp_add_inline_script(
			self::MONEY_SCRIPT,
			'window.ggMoney = ' . wp_json_encode( \GatherGrove\Booking\Utilities\CurrencyHelper::js_config() ) . ';',
			'before'
		);
		return self::MONEY_SCRIPT;
	}

	/**
	 * Registers the frontend stylesheet (and the tokens sheet it builds on).
	 */
	public static function register_styles(): void {
		if ( self::$styles_registered ) {
			return;
		}
		self::$styles_registered = true;

		// Canonical GG design tokens (--gg-color-primary-strong, --gg-color-surface-raised,
		// spacing/radius/shadow). The widget stylesheet authors against them, so it
		// must never load without them (issue #177: hover states and the account
		// popover collapsed to transparent on pages where Communities was not
		// loading its own copy). Sibling plugins ship the same file; reuse whichever
		// handle is already registered so the tokens are printed once.
		$tokens = self::TOKENS_HANDLE;
		// Courses 1.39.0 and Communities 1.75.0 renamed their handles to the full
		// prefix; the old names are kept for sites still running earlier versions.
		foreach ( [ 'gather-grove-communities-tokens', 'gg-communities-tokens', 'gather-grove-courses-tokens', 'gg-courses-tokens' ] as $sibling ) {
			if ( wp_style_is( $sibling, 'registered' ) ) {
				$tokens = $sibling;
				break;
			}
		}
		if ( self::TOKENS_HANDLE === $tokens && ! wp_style_is( $tokens, 'registered' ) ) {
			wp_register_style(
				$tokens,
				GATHER_GROVE_PLUGIN_URL . 'assets/css/tokens/tokens.css',
				[],
				GATHER_GROVE_VERSION
			);
		}

		wp_register_style(
			'gather-grove-booking',
			GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-booking.css',
			[ $tokens ],
			GATHER_GROVE_VERSION
		);
	}

	/**
	 * The `gatherGrove` config object, attached to the registered core handle,
	 * and the `gatherGroveBooking` config on the booking / appointment / gift
	 * card handles. Canonical i18n array for the booking scripts (rule 92).
	 */
	private static function localize_core_config(): void {
		wp_localize_script(
			'gather-grove-booking-core',
			'gatherGrove',
			[
				'restUrl' => esc_url_raw( rest_url( 'gather-grove/booking/v1/' ) ),
				'nonce'   => Nonce::for_output(),
				// Publishable by design — it is safe in page source, and the
				// portal's save-a-card flow (1.77.0) needs it wherever the
				// dashboard renders. Stripe.js itself is still enqueued only
				// by the widget that needs it (rule 4).
				'stripePublishableKey' => (string) SettingsManager::get( 'payments.stripe_publishable_key', '' ),
				'i18n'    => [
					'cancelConfirm'        => esc_html__( 'Cancel this booking?', 'gather-grove-booking' ),
					// Payment methods (1.77.0). Written via textContent, so
					// plain __() per rule 92 for anything with an apostrophe.
					'removeCardConfirm'    => __( 'Remove this payment method?', 'gather-grove-booking' ),
					'stripeUnavailable'    => __( 'Card payments are not available right now. Please try again later.', 'gather-grove-booking' ),
					// Bank accounts (1.102.0). collectBankAccountForSetup is
					// absent on older Stripe.js, so this is reachable.
					'bankUnavailable'      => __( 'Adding a bank account is not available in this browser. Please try a different one, or add a card instead.', 'gather-grove-booking' ),
					'billingChangeError'   => __( 'We could not save that. Please try again.', 'gather-grove-booking' ),
					'payAheadStarting'     => __( 'Opening secure payment…', 'gather-grove-booking' ),
					'payAheadError'        => __( 'We could not start the payment. Please try again.', 'gather-grove-booking' ),
					'rateChangeError'      => __( 'We could not save that. Please try again.', 'gather-grove-booking' ),
					'rateChangeInvalid'    => __( 'Please enter an amount.', 'gather-grove-booking' ),
					'genericError'         => __( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
					'cancelError'          => esc_html__( 'Cancellation failed. Please try again.', 'gather-grove-booking' ),
					// Client's-choice refund terms (rule 184) — textContent, plain __().
					'refundChoiceCredit'   => __( 'Studio credit for my next class', 'gather-grove-booking' ),
					'refundChoiceCard'     => __( 'A refund to my card', 'gather-grove-booking' ),
					'refundChoiceConfirm'  => __( 'Cancel booking', 'gather-grove-booking' ),
					'refundChoiceKeep'     => __( 'Keep it', 'gather-grove-booking' ),
					// Staff late-cancel money prompt (rule 187) — textContent, plain __().
					'lateMoney'            => \GatherGrove\Booking\Services\LateCancelMoney::i18n(),
					'saving'               => esc_html__( 'Saving…', 'gather-grove-booking' ),
					'saveProfile'          => esc_html__( 'Save Profile', 'gather-grove-booking' ),
					'profileSaved'         => esc_html__( 'Profile saved!', 'gather-grove-booking' ),
					'profileError'         => esc_html__( 'Something went wrong.', 'gather-grove-booking' ),
					'photoUploadError'     => esc_html__( 'Photo upload failed.', 'gather-grove-booking' ),
					'leaveWaitlistConfirm' => esc_html__( 'Leave the waitlist for this class?', 'gather-grove-booking' ),
					'leaving'              => esc_html__( 'Leaving…', 'gather-grove-booking' ),
					'leaveWaitlistError'   => esc_html__( 'Could not leave the waitlist. Please try again.', 'gather-grove-booking' ),
						// Instructor self-cancel (Instructor Dashboard).
						'cancelClassConfirm'   => esc_html__( 'Cancel this class? Booked clients will be notified. This cannot be undone.', 'gather-grove-booking' ),
						'cancelled'            => esc_html__( 'Cancelled', 'gather-grove-booking' ),
						// Instructor Message Class form (Instructor Dashboard).
						'sending'              => esc_html__( 'Sending…', 'gather-grove-booking' ),
						'messageMissingFields' => esc_html__( 'Subject and message are required.', 'gather-grove-booking' ),
					// Waiver signing modal (written via textContent in core.js —
					// plain __() per rule 92; kept apostrophe-free regardless).
					'waiverAgree'          => __( 'I have read and agree to this waiver.', 'gather-grove-booking' ),
					'waiverSign'           => __( 'Agree & Sign', 'gather-grove-booking' ),
					'waiverSigning'        => __( 'Signing…', 'gather-grove-booking' ),
					'waiverSigned'         => __( 'Signed', 'gather-grove-booking' ),
					'waiverResign'         => __( 'View / Re-sign', 'gather-grove-booking' ),
					'waiverError'          => __( 'Could not record your signature. Please try again.', 'gather-grove-booking' ),
					// Inline form waivers in the Review & Sign modal (#308).
					'waiverFormInline'        => __( 'Please complete this form. Your booking carries on as soon as you submit it.', 'gather-grove-booking' ),
					'waiverFormLoading'       => __( 'Loading the form…', 'gather-grove-booking' ),
					'waiverFormBack'          => __( 'Back', 'gather-grove-booking' ),
					'waiverFormUnavailable'   => __( 'This class needs a waiver we can\'t show right now. Please contact the studio.', 'gather-grove-booking' ),
					'waiverFormRefused'       => __( 'We couldn\'t accept that form for this booking. Please go back and try again, or contact the studio.', 'gather-grove-booking' ),
					'waiverFormEmailMismatch' => __( 'The email on the form has to match the email you are booking with. Go back, check both, and try again.', 'gather-grove-booking' ),
					'waiverFormExpired'       => __( 'That form was filled in too long ago. Please go back and book again to fill it in fresh.', 'gather-grove-booking' ),
					'waiverFormNotFound'      => __( 'We couldn\'t find your form submission. Please go back and complete the form again.', 'gather-grove-booking' ),
				// Waiver FIRST (#313): details → waiver → payment.
				'waiverFirstNote'         => __( 'Next: read and sign the waiver. Payment comes after.', 'gather-grove-booking' ),
				'waiverFirstContinue'     => __( 'Continue to waiver', 'gather-grove-booking' ),
				'waiverAgreeContinue'     => __( 'Agree & continue', 'gather-grove-booking' ),
					// Waiver FIRST (#313): details → waiver → payment.
					'waiverFirstNote'         => __( 'Next: read and sign the waiver. Payment comes after.', 'gather-grove-booking' ),
					'waiverFirstNoteFree'     => __( 'Next: read and sign the waiver, then confirm your booking.', 'gather-grove-booking' ),
					'waiverFirstContinue'     => __( 'Continue to waiver', 'gather-grove-booking' ),
					'waiverAgreeContinue'     => __( 'Agree & continue', 'gather-grove-booking' ),
					'waiverFormDone'          => __( 'Thanks — your form is in.', 'gather-grove-booking' ),
					// Approval-gated membership request flow. Plain __() per rule 92
					// — all written via textContent.
					'membershipRequestTitle'  => __( 'Request membership', 'gather-grove-booking' ),
					'membershipRequestIntro'  => sprintf( /* translators: %s: the studio with its determiner (e.g. "The studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Request this membership. %s will review it and email you — you won’t be charged until it’s approved.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the', true ) ),
					'pwywBandHint'            => __( 'Sliding scale: ', 'gather-grove-booking' ),
					'pwywAgreedHint'          => __( 'Leave blank to pay your agreed rate.', 'gather-grove-booking' ),
					'membershipRequestNote'   => sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Anything you’d like %s to know? (optional)', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
					'membershipRequestPhone'  => __( 'Phone number', 'gather-grove-booking' ),
					'membershipRequestSubmit' => __( 'Submit request', 'gather-grove-booking' ),
					'membershipRequestDone'   => __( 'Your request has been submitted.', 'gather-grove-booking' ),
					// 1.253.0 — copy core.js used to hard-code in English
					// (household panel, roster, instructor tools, memberships,
					// gift-card redeem). Plain __(): textContent, or escaped
					// by ggCoreH() before an innerHTML template (rule 92).
					'close'                        => __( 'Close', 'gather-grove-booking' ),
					'full'                         => __( 'Full', 'gather-grove-booking' ),
					'saved'                        => __( 'Saved.', 'gather-grove-booking' ),
					'turnedOff'                    => __( 'Turned off.', 'gather-grove-booking' ),
					'connectionError'              => __( 'Connection error. Please try again.', 'gather-grove-booking' ),
					'networkErrorRetry'            => __( 'Network error. Please try again.', 'gather-grove-booking' ),
					'requestFailed'                => __( 'Request failed. Please try again.', 'gather-grove-booking' ),
					'bookingFormLoadError'         => __( 'Sorry — the booking form could not load. Please try again.', 'gather-grove-booking' ),
					'cancelMembership'             => __( 'Cancel Membership', 'gather-grove-booking' ),
					'cancelMembershipConfirm'      => __( 'Cancel your membership? You will keep access until the end of your current billing period.', 'gather-grove-booking' ),
					'cancelMembershipError'        => __( 'Cancellation failed.', 'gather-grove-booking' ),
					'cancelling'                   => __( 'Cancelling…', 'gather-grove-booking' ),
					'giftCardCodeRequired'         => __( 'Please enter a gift card code.', 'gather-grove-booking' ),
					'giftCardError'                => __( 'Could not redeem that code.', 'gather-grove-booking' ),
					'redeeming'                    => __( 'Redeeming…', 'gather-grove-booking' ),
					'householdAddNeedsNameOrEmail' => __( 'Enter a name to add a dependent, or an email to invite an adult.', 'gather-grove-booking' ),
					'sendingInvitation'            => __( 'Sending invitation…', 'gather-grove-booking' ),
					'adding'                       => __( 'Adding…', 'gather-grove-booking' ),
					/* translators: %s: email address the invitation went to */
					'invitationSentTo'             => __( 'Invitation sent to %s.', 'gather-grove-booking' ),
					'cancelInvitationConfirm'      => __( 'Cancel this invitation?', 'gather-grove-booking' ),
					'resending'                    => __( 'Re-sending…', 'gather-grove-booking' ),
					'invitationResent'             => __( 'Invitation re-sent.', 'gather-grove-booking' ),
					'couldNotResend'               => __( 'Could not re-send.', 'gather-grove-booking' ),
					'invited'                      => __( 'Invited', 'gather-grove-booking' ),
					'resend'                       => __( 'Resend', 'gather-grove-booking' ),
					'cancel'                       => __( 'Cancel', 'gather-grove-booking' ),
					'rename'                       => __( 'Rename', 'gather-grove-booking' ),
					'remove'                       => __( 'Remove', 'gather-grove-booking' ),
					/* translators: %s: date of birth, YYYY-MM-DD */
					'bornOn'                       => __( 'Born %s', 'gather-grove-booking' ),
					'addDob'                       => __( 'Add date of birth', 'gather-grove-booking' ),
					'dependent'                    => __( 'Dependent', 'gather-grove-booking' ),
					'linkedAccount'                => __( 'Linked account', 'gather-grove-booking' ),
					'noUpcomingBookings'           => __( 'No upcoming bookings.', 'gather-grove-booking' ),
					'renamePrompt'                 => __( 'New name for this member:', 'gather-grove-booking' ),
					'dobPrompt'                    => __( 'Date of birth (YYYY-MM-DD). Leave blank to clear:', 'gather-grove-booking' ),
					'dobFormat'                    => __( 'Please use the format YYYY-MM-DD, for example 2018-04-09.', 'gather-grove-booking' ),
					'thisPerson'                   => __( 'this person', 'gather-grove-booking' ),
					'thisMember'                   => __( 'this member', 'gather-grove-booking' ),
					/* translators: %s: the household member's name */
					'grantManagerConfirm'          => __( 'Let %s book, cancel and sign for the children in your household? They will not see or change what you pay.', 'gather-grove-booking' ),
					'letManageChildren'            => __( 'Let them manage children', 'gather-grove-booking' ),
					'removeChildAccess'            => __( 'Remove child access', 'gather-grove-booking' ),
					'canManageChildren'            => __( 'Can manage children', 'gather-grove-booking' ),
					'supportConfirm'               => __( 'Let the adults in your household book classes and appointments for you? You can turn this off again at any time.', 'gather-grove-booking' ),
					'supportStop'                  => __( 'Stop letting them book for me', 'gather-grove-booking' ),
					'supportStart'                 => __( 'Let my household book for me', 'gather-grove-booking' ),
					'supportOn'                    => __( 'The adults in your household can book classes and appointments for you.', 'gather-grove-booking' ),
					'supportOff'                   => __( 'Right now you book for yourself. If you would like the adults in your household to be able to book for you, you can turn that on here — and turn it off again whenever you want.', 'gather-grove-booking' ),
					/* translators: %s: the household member's name */
					'removeMemberConfirm'          => __( 'Remove %s from your household? Their booking history is kept.', 'gather-grove-booking' ),
					'attended'                     => __( 'Attended', 'gather-grove-booking' ),
					'noShow'                       => __( 'No-show', 'gather-grove-booking' ),
					'lateCancel'                   => __( 'Late cancel', 'gather-grove-booking' ),
					'notCheckedIn'                 => __( 'Not checked in', 'gather-grove-booking' ),
					'classCancelFailed'            => __( 'The class could not be cancelled.', 'gather-grove-booking' ),
					'nameEmailRequired'            => __( 'First name and email are required.', 'gather-grove-booking' ),
					'sessionFullOverride'          => __( 'Session is full. Check the override box to proceed.', 'gather-grove-booking' ),
					'addToClass'                   => __( 'Add to Class', 'gather-grove-booking' ),
					'findASub'                     => __( 'Find a Sub', 'gather-grove-booking' ),
					'findSubConfirm'               => __( 'Ask the teaching team to cover this class?', 'gather-grove-booking' ),
					'claimSubConfirm'              => __( 'Take this class? You will be teaching it.', 'gather-grove-booking' ),
					'subRequested'                 => __( 'Sub requested — waiting for a taker', 'gather-grove-booking' ),
					'withdraw'                     => __( 'Withdraw', 'gather-grove-booking' ),
				],
				// Chained login modal (GGLogin, Modal Arc PR-B). Plain __()
				// per rule 92 — written via textContent / escaped innerHTML in
				// core.js. forgotUrl prefers the studio's reset page, else WP's.
				'login'   => [
					'title'            => __( 'Log in to continue', 'gather-grove-booking' ),
					'emailLabel'       => __( 'Username or Email', 'gather-grove-booking' ),
					'emailPlaceholder' => __( 'you@example.com or your username', 'gather-grove-booking' ),
					'passwordLabel'    => __( 'Password', 'gather-grove-booking' ),
					'rememberLabel'    => __( 'Keep me signed in', 'gather-grove-booking' ),
					'submit'           => __( 'Sign In', 'gather-grove-booking' ),
					'forgotText'       => __( 'Forgot password?', 'gather-grove-booking' ),
					'forgotUrl'        => esc_url(
						(string) SettingsManager::get( 'general.password_reset_page_url', '' ) ?: wp_lostpassword_url()
					),
					'genericError'     => __( 'Login failed. Please check your details and try again.', 'gather-grove-booking' ),
					// Two-factor code step (rule 244).
					'twoFactorLabel'    => __( 'Authentication code', 'gather-grove-booking' ),
					'twoFactorFallback' => __( 'Trouble with the code? Use the standard login page.', 'gather-grove-booking' ),
					'networkError'     => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					// In-modal register state (rule 148). registerEnabled turns
					// the "Sign up" toggle + register panel on; toggle texts
					// switch the GGModal between the two views.
					'registerEnabled'  => true,
					'registerToggle'   => __( "Don't have an account? Sign up", 'gather-grove-booking' ),
					'loginToggle'      => __( 'Already have an account? Log in', 'gather-grove-booking' ),
				],
				// Register form strings for the GGLogin register state (rule
				// 148). Plain __() per rule 92 — written via textContent /
				// escaped innerHTML in core.js.
				'register' => [
					'title'            => __( 'Create your account', 'gather-grove-booking' ),
					'nameLabel'        => __( 'Full Name', 'gather-grove-booking' ),
					'namePlaceholder'  => __( 'Jane Smith', 'gather-grove-booking' ),
					'emailLabel'       => __( 'Email', 'gather-grove-booking' ),
					'emailPlaceholder' => __( 'you@example.com', 'gather-grove-booking' ),
					'passwordLabel'    => __( 'Password', 'gather-grove-booking' ),
					'passwordHint'     => __( 'At least 8 characters.', 'gather-grove-booking' ),
					'submit'           => __( 'Create Account', 'gather-grove-booking' ),
					'shortPassword'    => __( 'Password must be at least 8 characters.', 'gather-grove-booking' ),
					'genericError'     => __( 'Sign-up failed. Please check your details and try again.', 'gather-grove-booking' ),
					'networkError'     => __( 'Network error. Please check your connection and try again.', 'gather-grove-booking' ),
					// Phone gate (booking.require_phone, default ON).
					// AuthController::register() refuses a phone-less
					// registration, so the modal MUST render the field whenever
					// the setting is on — without it sign-up is unreachable:
					// the visitor is told to enter a number with nowhere to
					// type one. LoginWidget has read this setting since the
					// gate shipped; GGLogin was never taught to (rule 148 keeps
					// the two renderers separate, so a fix to one misses the
					// other).
					'requirePhone'     => (bool) SettingsManager::get( 'booking.require_phone', true ),
					'phoneLabel'       => __( 'Phone', 'gather-grove-booking' ),
					'phoneRequired'    => __( 'Please enter a phone number.', 'gather-grove-booking' ),
				],
			]
		);

		// Booking JS is registered with stripe-js as a dependency. Localise its
		// own config — wp_localize_script() works on registered (not yet
		// enqueued) handles, and the script will only ship when a widget that
		// declares it (BookingFormWidget) actually renders.
		//
		// The appointment-booking JS reads the SAME window.gatherGroveBooking
		// global. It declares a different handle (gather-grove-appointment-
		// booking), so we localise the identical config onto that handle too —
		// otherwise an appointment-only page (or a modal-host page with no
		// BookingFormWidget) would ship the JS with no restUrl / nonce / Stripe
		// key. Both handles rarely ship together; when they do, the two
		// identical `var gatherGroveBooking` declarations are harmless.
		$booking_js_config = [
			'stripePublishableKey' => (string) SettingsManager::get( 'payments.stripe_publishable_key', '' ),
			'restUrl'              => esc_url_raw( rest_url( 'gather-grove/booking/v1/' ) ),
			'nonce'                => Nonce::for_output(),
			'isLoggedIn'           => is_user_logged_in(),
			// 1.283.0 — the signed-out membership request form: whether it
			// asks for a phone, and the signed render stamp its spam check
			// reads (SubmissionStamp; safe behind a page cache).
			'requestPhoneRequired' => \GatherGrove\Booking\Services\ClientService::phone_required(),
			'guestStamp'           => is_user_logged_in() ? '' : \GatherGrove\Booking\Utilities\SubmissionStamp::issue(),
			'myAccountUrl'         => esc_url( (string) SettingsManager::get( 'general.my_account_page_url', '' ) ),
			// Currency symbol for the few places JS formats money itself (the
			// billing-cadence choices, 1.76.0). Every server-rendered amount
			// still goes through CurrencyHelper; this stops a non-USD studio
			// seeing a hardcoded "$" beside its own real prices.
			'currencySymbol'       => \GatherGrove\Booking\Utilities\CurrencyHelper::symbol(
				(string) SettingsManager::get( 'general.currency', 'USD' )
			),
			// The ISO code itself, lowercased, for Stripe Elements. The deferred
			// -intent Payment Element (1.116.0) is constructed in the browser
			// before any intent exists, so it needs the currency up front to
			// decide which payment methods this studio can actually offer —
			// `currencySymbol` above is for display and cannot answer that.
			'currency'             => strtolower( (string) SettingsManager::get( 'general.currency', 'USD' ) ),
			// The site language as a BCP-47 tag ('it-IT') for Intl.* in the
			// browser — the appointment picker's viewer-zone times (1.253.0).
			'locale'               => \GatherGrove\Booking\Utilities\CurrencyHelper::bcp47(),
			'i18n'                 => [
				// Variable-quantity packs (1.150.0) — the card / modal total line.
				'total'         => __( 'Total', 'gather-grove-booking' ),
				'for'           => _x( 'for', 'as in "Total: $333 for 3 sessions"', 'gather-grove-booking' ),
				'session'       => __( 'session', 'gather-grove-booking' ),
				'sessions'      => __( 'sessions', 'gather-grove-booking' ),
				'submitting'    => __( 'Processing…', 'gather-grove-booking' ),
				'success'       => __( 'Booking confirmed!', 'gather-grove-booking' ),
				// Member-facing copy that names the studio / class follows the
				// studio's own words (Custom Labels + core vocabulary `studio`).
				// Plain __() — written via textContent (rule 92).
				'pendingApproval'           => sprintf(
					/* translators: 1: the studio's word for a class, lowercase (e.g. "class"), 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( 'Booking received — this %1$s requires approval from %2$s. You\'ll get an email as soon as it\'s reviewed.', 'gather-grove-booking' ),
					mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_singular() ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				),
				'householdLinkedNote'       => sprintf(
					/* translators: 1: placeholder token {name} kept literally for the script, 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( '%1$s has been added to your household. Because they have their own account, they choose whether you can book for them — they can turn that on from the Household section of their account, or %2$s can set it up.', 'gather-grove-booking' ),
					'{name}',
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				),
				'enrollmentPendingApproval' => sprintf(
					/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					__( 'Your enrollment request has been received and is awaiting approval from %s. You\'ll get an email as soon as it\'s reviewed — if it can\'t be approved, any payment is refunded in full automatically.', 'gather-grove-booking' ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' )
				),
				'enrollmentCancelConfirm'   => sprintf(
					/* translators: %s: placeholder token {title} kept literally for the script */
					__( 'Cancel your enrollment in "%s"?', 'gather-grove-booking' ),
					'{title}'
				) . "\n\n" . sprintf(
					/* translators: %s: the studio's possessive (e.g. "the studio’s", or "Alana’s" when the studio is a name) */
					__( 'Your remaining sessions will be released and any refund will be issued per %s policy.', 'gather-grove-booking' ),
					\GatherGrove\Booking\Utilities\LabelHelper::studio_possessive( 'the' )
				),
				'waitlistAdded' => __( "You've been added to the waitlist. We'll notify you if a spot opens up.", 'gather-grove-booking' ),
				'redirectingToAccount' => __( 'Taking you to your account page…', 'gather-grove-booking' ),
				'genericError'  => __( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
				'cardError'     => __( 'Please complete your card details.', 'gather-grove-booking' ),
				'waiverAgree'   => __( 'I have read and agree to this waiver.', 'gather-grove-booking' ),
				'waiverSign'    => __( 'Sign & Continue', 'gather-grove-booking' ),
				'signing'       => __( 'Signing…', 'gather-grove-booking' ),
				// Form-as-Waiver, inline (#308): the waiver's form is completed
				// inside checkout (gg-booking-waiver-form.js). Written via
				// textContent — plain __() per rule 92.
				'waiverFormInline'        => __( 'Please complete this form. Your booking carries on as soon as you submit it.', 'gather-grove-booking' ),
				'waiverFormLoading'       => __( 'Loading the form…', 'gather-grove-booking' ),
				'waiverFormBack'          => __( 'Back', 'gather-grove-booking' ),
				'waiverFormUnavailable'   => __( 'This class needs a waiver we can\'t show right now. Please contact the studio.', 'gather-grove-booking' ),
				'waiverFormRefused'       => __( 'We couldn\'t accept that form for this booking. Please go back and try again, or contact the studio.', 'gather-grove-booking' ),
				'waiverFormEmailMismatch' => __( 'The email on the form has to match the email you are booking with. Go back, check both, and try again.', 'gather-grove-booking' ),
				'waiverFormExpired'       => __( 'That form was filled in too long ago. Please go back and book again to fill it in fresh.', 'gather-grove-booking' ),
				'waiverFormNotFound'      => __( 'We couldn\'t find your form submission. Please go back and complete the form again.', 'gather-grove-booking' ),
				// Waiver FIRST (#313) in the class booking popup — read from THIS
				// array (gatherGroveBooking.i18n) by initWaiverFirst(); before
				// 1.253.1 only gatherGrove.i18n carried them, so the popup fell
				// back to English.
				'waiverFirstNote'         => __( 'Next: read and sign the waiver. Payment comes after.', 'gather-grove-booking' ),
				'waiverFirstNoteFree'     => __( 'Next: read and sign the waiver, then confirm your booking.', 'gather-grove-booking' ),
				'waiverFirstContinue'     => __( 'Continue to waiver', 'gather-grove-booking' ),
				'waiverAgreeContinue'     => __( 'Agree & continue', 'gather-grove-booking' ),
				'waiverFormDone'          => __( 'Thanks — your form is in.', 'gather-grove-booking' ),
				// An owned pack in the payment picker (1.253.1 — was English in JS).
				/* translators: %s: sessions left on the pack, e.g. "4 left" */
				'packLeft'                => _x( '%s left', 'sessions remaining on a pack', 'gather-grove-booking' ),
				/* translators: 1: sessions left in total, 2: number of packs, e.g. "5 left across 2 packs" */
				'packLeftAcross'          => _x( '%1$s left across %2$s packs', 'sessions remaining over several packs', 'gather-grove-booking' ),
				'yourCredits'   => __( 'Your Credits', 'gather-grove-booking' ),
				'buyAPackage'   => __( 'Buy a Package', 'gather-grove-booking' ),
				// Subscribe-and-book (1.147.0) — the in-flow membership group.
				'subscribe'     => __( 'Subscribe', 'gather-grove-booking' ),
				'membershipPending' => __( 'Your membership is being set up. Once the first payment settles you can book this class from the schedule.', 'gather-grove-booking' ),
				'payNow'        => __( 'Pay Now', 'gather-grove-booking' ),
				'free'          => __( 'Free', 'gather-grove-booking' ),
				// Alt payment methods — the pay panel shown after booking.
				'altPayTitle'     => __( 'One more step: send your payment', 'gather-grove-booking' ),
				'altPayIntro'     => __( 'Your spot is held. Please pay now so we can confirm it — the same details are in your confirmation email.', 'gather-grove-booking' ),
				'altPayAmount'    => __( 'Amount', 'gather-grove-booking' ),
				'altPayTo'        => __( 'Send to', 'gather-grove-booking' ),
				'altPayNote'      => __( 'Include this note', 'gather-grove-booking' ),
				/* translators: %s: payment method name, e.g. "Venmo" */
				'altPayOpen'      => __( 'Open %s', 'gather-grove-booking' ),
				/* translators: %s: payment method name, e.g. "Venmo" */
				'altPayScan'      => __( 'Scan with your phone camera to pay with %s', 'gather-grove-booking' ),
				'altPayOrLink'    => __( 'Or open the payment page on this device', 'gather-grove-booking' ),
				'altPayZelleQr'   => __( 'Scan in your banking app. It fills in who to pay — enter the amount yourself.', 'gather-grove-booking' ),
				'altPayZelleHow'  => __( 'Open your banking app, choose Zelle, and send the amount above.', 'gather-grove-booking' ),
				'altPayCopy'      => __( 'Copy', 'gather-grove-booking' ),
				'altPayCopied'    => __( 'Copied', 'gather-grove-booking' ),
				'altPayDone'      => __( 'Done', 'gather-grove-booking' ),
				/* translators: %s: amount owed, e.g. "$40.00" */
				'altPayInPerson'  => __( 'You\'re booked — %s due when you arrive.', 'gather-grove-booking' ),
				// Family Accounts (Phase 2) — funding picker group labels.
				'credits'       => __( 'Credits', 'gather-grove-booking' ),
				'useOn'         => __( 'use on', 'gather-grove-booking' ),
				'accountBalance' => __( 'Account Balance', 'gather-grove-booking' ),
				// Studio credit at checkout (1.182.0).
				'useCredit'          => __( 'Use my studio credit', 'gather-grove-booking' ),
				'available'          => __( 'available', 'gather-grove-booking' ),
				/* translators: %s: credit amount applied to the first payment */
				'creditFirstPayment' => __( 'Your credit covers %s of your first payment. Renewals are charged to your card.', 'gather-grove-booking' ),
				/* translators: %s: the total */
				'creditCoversAll'    => __( 'Your credit covers the whole %s — no card needed.', 'gather-grove-booking' ),
				// Seats per use: the seat count changed after a code was applied.
				'promoSeatsChanged'  => __( 'The number of seats changed — apply your code again.', 'gather-grove-booking' ),
				/* translators: 1: credit applied, 2: amount charged to the card */
				'creditSplit'        => __( 'Credit −%1$s · Card %2$s', 'gather-grove-booking' ),
				// Promo code on the credit options (1.223.0) — book now, pay later.
				/* translators: 1: credit applied, 2: amount still owed */
				'creditPayLater'     => __( 'Credit −%1$s · %2$s due after booking', 'gather-grove-booking' ),
				/* translators: %s: amount owed */
				'payLaterDue'        => __( '%s due after booking', 'gather-grove-booking' ),
				// A code refused at checkout (gg_promo_invalid) — Package Shop.
				'promoRefused'       => __( 'That promo code can no longer be used.', 'gather-grove-booking' ),
				'promoRefusedHint'   => __( 'Nothing was charged. Remove the code to continue.', 'gather-grove-booking' ),
				// Promo codes on courses (1.218.0) — the enrollment panel's code box.
				'courseAmountChanged' => __( 'The amount changed — apply your code again.', 'gather-grove-booking' ),
				/* translators: 1: promo code, 2: discount label e.g. "50% off", 3: new total */
				'coursePromoApplied' => __( '%1$s applied — %2$s. New total: %3$s', 'gather-grove-booking' ),
				'coursePromoFree'    => __( 'Your code covers the whole course — no payment needed.', 'gather-grove-booking' ),
				'removeCode'         => __( 'Remove', 'gather-grove-booking' ),
				/* translators: %s: price (already formatted) */
				'enrollFor'          => __( 'Enroll — %s', 'gather-grove-booking' ),
				'enrollFree'         => __( 'Enroll for Free', 'gather-grove-booking' ),
				'buyFor'        => __( 'buy for', 'gather-grove-booking' ),
				'buyForYourself' => __( 'buy for yourself', 'gather-grove-booking' ),
				// Family Accounts (Phase 3) — multi-member booking summary.
				'myself'         => __( 'Myself', 'gather-grove-booking' ),
				'member'         => __( 'member', 'gather-grove-booking' ),
				'multiBooked'    => __( 'Bookings complete:', 'gather-grove-booking' ),
				'bookedShort'    => __( 'booked', 'gather-grove-booking' ),
				'waitlistedShort' => __( 'waitlisted', 'gather-grove-booking' ),
				'waiverNeededMulti' => __( 'needs a waiver — book them on their own to sign it.', 'gather-grove-booking' ),
				// 1.253.0 — copy the booking / appointment / gift-card / enrollment
				// scripts used to hard-code in English, and keys they read that
				// were never provided. Plain __() — textContent, or escaped before
				// an innerHTML template (rule 92).
				'close'                    => __( 'Close', 'gather-grove-booking' ),
				'loading'                  => __( 'Loading…', 'gather-grove-booking' ),
				'promoApply'               => __( 'Apply', 'gather-grove-booking' ),
				'promoApplying'            => __( 'Applying…', 'gather-grove-booking' ),
				'promoChecking'            => __( 'Checking…', 'gather-grove-booking' ),
				'promoApplied'             => _x( 'applied!', 'after a promo code label, e.g. "SUMMER20 applied!"', 'gather-grove-booking' ),
				'promoEach'                => _x( 'each', 'promo discount per person, e.g. "−$5.00 each"', 'gather-grove-booking' ),
				'promoTotal'               => _x( 'total', 'promo discount in all, e.g. "−$15.00 total"', 'gather-grove-booking' ),
				'promoInvalid'             => __( 'Invalid promo code.', 'gather-grove-booking' ),
				'promoApplyError'          => __( 'Could not apply code. Please try again.', 'gather-grove-booking' ),
				// Sliding-scale service (1.285.0): the amount changed under an applied code.
				'promoAmountChanged'       => __( 'The amount changed — apply your code again.', 'gather-grove-booking' ),
				'enterPromo'               => __( 'Enter a promo code.', 'gather-grove-booking' ),
				'checkingEmail'            => __( 'Checking…', 'gather-grove-booking' ),
				'newClientNote'            => __( 'New client — account will be created automatically', 'gather-grove-booking' ),
				/* translators: %s: the client's name or email */
				'existingClient'           => __( 'Existing client: %s', 'gather-grove-booking' ),
				/* translators: %s: seat number (2, 3, …) */
				'seatGuestName'            => __( 'Seat %s — guest name (required)', 'gather-grove-booking' ),
				'guestEmailOptional'       => __( 'Guest email (optional)', 'gather-grove-booking' ),
				'thatPerson'               => __( 'That person', 'gather-grove-booking' ),
				'memberAddPrompt'          => __( 'Enter a name, or an email to link an adult.', 'gather-grove-booking' ),
				'householdAddNameOrEmail'  => __( 'Enter a name, or an email to link an adult.', 'gather-grove-booking' ),
				'memberAdding'             => __( 'Adding…', 'gather-grove-booking' ),
				'adding'                   => __( 'Adding…', 'gather-grove-booking' ),
				'connectionError'          => __( 'Connection error. Please try again.', 'gather-grove-booking' ),
				'networkErrorRetry'        => __( 'Network error. Please try again.', 'gather-grove-booking' ),
				'unexpectedResponse'       => __( 'Unexpected response from the server.', 'gather-grove-booking' ),
				'bookingFormLoadError'     => __( 'Sorry — the booking form could not load. Please try again.', 'gather-grove-booking' ),
				'answerQuestionsBooking'   => __( 'Please answer the questions above before booking.', 'gather-grove-booking' ),
				'answerQuestionsPurchase'  => __( 'Please answer the questions above before purchasing.', 'gather-grove-booking' ),
				'tncRequired'              => __( 'Please accept the Terms & Conditions to continue.', 'gather-grove-booking' ),
				// Membership-restricted class (1.262.0): "Myself" greyed out
				// in "Who is this for?" and nobody chosen, and the 403's
				// next step.
				'chooseMemberToBook'       => __( 'Please choose who this booking is for.', 'gather-grove-booking' ),
				// Package Shop "+ Add a family member" (1.264.0).
				'addMemberFirst'           => __( 'Add a family member below', 'gather-grove-booking' ),
				'addMemberNeedsNameDob'    => __( 'Enter their name and date of birth.', 'gather-grove-booking' ),
				'addMemberFailed'          => __( 'Could not add that family member.', 'gather-grove-booking' ),
				'chooseMemberToBuy'        => __( 'Please add or choose the family member this membership is for.', 'gather-grove-booking' ),
				'getMembership'            => __( 'Get a membership', 'gather-grove-booking' ),
				'agreeTerms'               => __( 'Please agree to the terms before completing your purchase.', 'gather-grove-booking' ),
				'phoneRequired'            => __( 'Please enter a phone number.', 'gather-grove-booking' ),
				'phoneToContinue'          => __( 'Please enter a phone number to continue.', 'gather-grove-booking' ),
				'phoneToBook'              => __( 'Please enter a phone number to book.', 'gather-grove-booking' ),
				'enterEmail'               => __( 'Please enter your email address.', 'gather-grove-booking' ),
				'enterPhone'               => __( 'Please enter a phone number.', 'gather-grove-booking' ),
				'nameEmailToBook'          => __( 'Please enter your name and email to book.', 'gather-grove-booking' ),
				'recipientEmailRequired'   => __( 'Please enter the recipient\'s email.', 'gather-grove-booking' ),
				'stripeUnavailable'        => __( 'Card payments are not available right now. Please try again later.', 'gather-grove-booking' ),
				'paymentNotConfigured'     => __( 'Card payments are not available right now. Please try again later.', 'gather-grove-booking' ),
				'cardErrorRetry'           => __( 'Card error. Please try again.', 'gather-grove-booking' ),
				'cardDetailsBeforeBooking' => __( 'Please complete your card details before booking.', 'gather-grove-booking' ),
				'cardIncomplete'           => __( 'Your card details are incomplete.', 'gather-grove-booking' ),
				'cardNotReady'             => __( 'The card field is not ready yet. Please try again.', 'gather-grove-booking' ),
				'cardNotReadyRefresh'      => __( 'Card field is not ready. Please refresh and try again.', 'gather-grove-booking' ),
				'cardPaymentFailed'        => __( 'Card payment failed.', 'gather-grove-booking' ),
				'paymentInterrupted'       => __( 'Payment confirmation was interrupted. Please try again.', 'gather-grove-booking' ),
				'completePurchase'         => __( 'Complete Purchase', 'gather-grove-booking' ),
				'purchaseSuccess'          => __( 'Purchase successful! Your credits are ready.', 'gather-grove-booking' ),
				'membershipSuccess'        => __( 'You\'re in! Your membership is set up.', 'gather-grove-booking' ),
				'membershipProcessing'     => __( 'Thanks! Your payment is processing. Your membership starts as soon as it clears, and we\'ll email your receipt.', 'gather-grove-booking' ),
				/* translators: %s: the recipient's name or email */
				'purchasedFor'             => __( 'Package purchased for %s! They will receive a welcome email shortly.', 'gather-grove-booking' ),
				'recipientFallback'        => __( 'the recipient', 'gather-grove-booking' ),
				'redirectingShort'         => __( 'Taking you to your account…', 'gather-grove-booking' ),
				'requestSubmitError'       => __( 'Could not submit your request. Please try again.', 'gather-grove-booking' ),
				'packageOnly'              => __( 'Your pack is ready, but we couldn\'t book this class. Use your pack to book another class anytime.', 'gather-grove-booking' ),
				'availablePackages'        => __( 'Available Packages', 'gather-grove-booking' ),
				'unlimited'                => __( 'Unlimited', 'gather-grove-booking' ),
				'sessionsLeft'             => _x( 'left', 'sessions remaining on a pack, e.g. "4 left"', 'gather-grove-booking' ),
				/* translators: {days} is replaced with the number of days the member has to pay */
				'invoiceNote'              => __( 'We\'ll email you an invoice each time. No card is stored, and nothing is charged automatically. You\'ll have {days} days to pay it.', 'gather-grove-booking' ),
				'invoiceNoteDue'           => __( 'We\'ll email you an invoice each time. No card is stored, and nothing is charged automatically.', 'gather-grove-booking' ),
				'ownedCreditTitle'         => __( 'Good news — you already have credit for this class!', 'gather-grove-booking' ),
				'ownedCreditUse'           => _x( 'Use', 'button: use a credit you own', 'gather-grove-booking' ),
				'ownedCreditUseLogin'      => __( 'Log In & Use My Credit', 'gather-grove-booking' ),
				'ownedCreditLogin'         => __( 'Log in to book with it — you’ll come straight back to this booking. Or pay by card if you prefer.', 'gather-grove-booking' ),
				'ownedCreditPayCard'       => __( 'Pay by Card Instead', 'gather-grove-booking' ),
				'membershipRequestTitle'   => __( 'Request membership', 'gather-grove-booking' ),
				'membershipRequestIntro'   => sprintf( /* translators: %s: the studio with its determiner (e.g. "The studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Request this membership. %s will review it and email you — you won’t be charged until it’s approved.', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the', true ) ),
				'membershipRequestNote'    => sprintf( /* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */ __( 'Anything you’d like %s to know? (optional)', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' ) ),
				'membershipRequestPhone'   => __( 'Phone number', 'gather-grove-booking' ),
				'membershipRequestSubmit'  => __( 'Submit request', 'gather-grove-booking' ),
				'membershipRequestDone'    => __( 'Your request has been submitted.', 'gather-grove-booking' ),
				// 1.283.0 — the same request, signed out (name + email).
				'membershipRequestName'    => __( 'Your name', 'gather-grove-booking' ),
				'membershipRequestEmail'   => __( 'Email', 'gather-grove-booking' ),
				'membershipRequestSignIn'  => __( 'Already have an account? Sign in', 'gather-grove-booking' ),
				'membershipRequestNeedName'  => __( 'Please enter your name.', 'gather-grove-booking' ),
				'membershipRequestNeedEmail' => __( 'Please enter a valid email address.', 'gather-grove-booking' ),
				'membershipRequestNeedPhone' => __( 'Please enter a phone number to continue.', 'gather-grove-booking' ),
				'pwywBandHint'             => __( 'Sliding scale: ', 'gather-grove-booking' ),
				'pwywAgreedHint'           => __( 'Leave blank to pay your agreed rate.', 'gather-grove-booking' ),
				// Course enrollment + cancel (the enrollment IIFEs).
				'thisCourse'               => __( 'this course', 'gather-grove-booking' ),
				'enrollmentFailed'         => __( 'Enrollment failed. Please try again.', 'gather-grove-booking' ),
				'enrollmentProcessing'     => __( 'Payment confirmed — your enrollment is processing. You\'ll receive a confirmation email shortly.', 'gather-grove-booking' ),
				'enrolledSuccess'          => __( 'You\'re enrolled!', 'gather-grove-booking' ),
				/* translators: %s: number of sessions booked */
				'enrolledSessions'         => __( 'Sessions booked: %s.', 'gather-grove-booking' ),
				'cancelling'               => __( 'Cancelling…', 'gather-grove-booking' ),
				'cancelEnrollment'         => __( 'Cancel enrollment', 'gather-grove-booking' ),
				'cancellationFailed'       => __( 'Cancellation failed.', 'gather-grove-booking' ),
				'enrollmentCancelled'      => __( 'Enrollment cancelled.', 'gather-grove-booking' ),
				/* translators: %s: refund amount, already formatted (e.g. "22,00 €") */
				'enrollmentRefund'         => __( 'A refund of %s is being processed.', 'gather-grove-booking' ),
				// Appointment booking.
				'serviceLoadError'         => __( 'Could not load this service. Please try again.', 'gather-grove-booking' ),
				'tzStudio'                 => __( 'Times shown in studio time', 'gather-grove-booking' ),
				'tzViewer'                 => __( 'Times shown in your timezone', 'gather-grove-booking' ),
				'tzShowMine'               => __( 'Show my time', 'gather-grove-booking' ),
				'tzShowStudio'             => __( 'Show studio time', 'gather-grove-booking' ),
				'loadingSlots'             => __( 'Loading slots…', 'gather-grove-booking' ),
				'slotsLoadError'           => __( 'Could not load slots.', 'gather-grove-booking' ),
				'slotsNetworkError'        => __( 'Network error loading slots. Please try again.', 'gather-grove-booking' ),
				'noAvailability'           => __( 'No availability on this date.', 'gather-grove-booking' ),
				'pickSlot'                 => __( 'Pick a slot first.', 'gather-grove-booking' ),
				'chooseBundle'             => __( 'Please choose a session bundle.', 'gather-grove-booking' ),
				'chooseAnotherTime'        => __( 'Choose another time', 'gather-grove-booking' ),
				/* translators: %s: booking reference, e.g. "#123" */
				'referenceLabel'           => __( 'Reference: %s', 'gather-grove-booking' ),
				'bundleUnlimited'          => __( 'Your bundle: unlimited sessions remaining', 'gather-grove-booking' ),
				/* translators: 1: number of sessions, 2: the word "session" or "sessions" */
				'bundleRemaining'          => __( 'Your bundle: %1$s %2$s remaining', 'gather-grove-booking' ),
				/* translators: 1: number of sessions, 2: formatted price */
				'bundleSessionsFor'        => __( '%1$s sessions for %2$s', 'gather-grove-booking' ),
				/* translators: 1: number of sessions, 2: the word "session" or "sessions" */
				'bundleSplit'              => __( '1 used for this appointment, %1$s %2$s saved for later', 'gather-grove-booking' ),
				/* translators: %s: formatted credit balance */
				'studioCreditAvailable'    => __( 'Studio credit (%s available)', 'gather-grove-booking' ),
				// Gift card purchase.
				/* translators: 1: smallest amount, 2: largest amount (both formatted) */
				'giftAmountRange'          => __( 'Please choose an amount between %1$s and %2$s.', 'gather-grove-booking' ),
				'giftPurchased'            => __( 'Gift card purchased!', 'gather-grove-booking' ),
				/* translators: %s: recipient email address */
				'giftEmailedTo'            => __( 'We\'ve emailed the code to %s.', 'gather-grove-booking' ),
				/* translators: 1: recipient email, 2: the date it will be sent */
				'giftEmailedOn'            => __( 'We\'ll email it to %1$s on %2$s.', 'gather-grove-booking' ),
				'courseGiftPurchased'      => __( 'Your gift is ready!', 'gather-grove-booking' ),
				'courseGiftPrint'          => __( 'Print the gift certificate', 'gather-grove-booking' ),
				'giftPrint'                => __( 'Print the gift card', 'gather-grove-booking' ),
				/* translators: %s: the gift card code */
				'giftEmailedYouCode'       => __( 'We\'ve emailed you the code: %s', 'gather-grove-booking' ),
				'giftEmailedYou'           => __( 'We\'ve emailed you the code.', 'gather-grove-booking' ),
			],
		];
		wp_localize_script( 'gather-grove-booking', 'gatherGroveBooking', $booking_js_config );
		wp_localize_script( 'gather-grove-appointment-booking', 'gatherGroveBooking', $booking_js_config );
		// Gift Card purchase widget reads the same global (restUrl / nonce /
		// Stripe key / isLoggedIn). Localize onto its handle so an appointment-
		// or booking-form-free page still ships the config.
		wp_localize_script( 'gather-grove-gift-card', 'gatherGroveBooking', $booking_js_config );
	}

	/**
	 * Test seam: forget that the handles were registered this request.
	 */
	public static function reset_for_tests(): void {
		self::$scripts_registered = false;
		self::$styles_registered  = false;
	}
}
