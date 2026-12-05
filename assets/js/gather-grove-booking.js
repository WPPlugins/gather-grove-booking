/**
 * Gather Grove — Booking Form JS
 * Version: 0.2.0
 *
 * Loaded only on pages that contain the BookingForm or PackageShop widget.
 *
 * Responsibilities:
 *   - Initialise Stripe Elements when a publishable key is present
 *   - Tokenise card details on submit
 *   - Handle three payment flows: drop-in, owned package credit, purchase-and-book
 *   - POST booking + payment data to the REST API
 *   - Surface success / waitlist / error states inline
 *   - Dispatch a `gg:booking:confirmed` custom event so other widgets
 *     (Schedule) can refresh their seat counts without a page reload
 *   - Package Shop modal: standalone package purchase via Stripe
 */

// Package Shop modal state — the Stripe handles and the applied promo —
// lives on the shared namespace. The old window.ggPackage* / window.ggShop*
// names remain as live aliases (accessors onto the same slots), so anything
// still reading them sees the current value.
( function () {
	var ns = window.gatherGroveBooking;
	if ( ! ns ) {
		return;
	}
	ns.packageShop = ns.packageShop || { stripe: null, elements: null, cardElement: null, promoId: 0, discount: 0 };

	[
		[ 'ggPackageStripe', 'stripe' ],
		[ 'ggPackageElements', 'elements' ],
		[ 'ggPackageCardElement', 'cardElement' ],
		[ 'ggShopPromoId', 'promoId' ],
		[ 'ggShopDiscount', 'discount' ]
	].forEach( function ( pair ) {
		Object.defineProperty( window, pair[ 0 ], {
			configurable: true,
			get: function () { return window.gatherGroveBooking.packageShop[ pair[ 1 ] ]; },
			set: function ( value ) { window.gatherGroveBooking.packageShop[ pair[ 1 ] ] = value; }
		} );
	} );
} )();

( function () {
	'use strict';

	if ( typeof window.gatherGroveBooking === 'undefined' ) {
		return;
	}

	// Snapshot captured at IIFE init. Some fields (restUrl, nonce, isLoggedIn,
	// i18n) are populated via wp_localize_script before this file runs, but
	// per-instance fields (dropinPrice, dropinLabel, session-specific i18n)
	// are attached via a separate inline script. getConfig() always prefers
	// the live window.gatherGroveBooking so late-populated keys are visible.
	var config = window.gatherGroveBooking;

	function getConfig( key, fallback ) {
		var live = window.gatherGroveBooking;
		if ( live && live[ key ] !== undefined ) {
			return live[ key ];
		}
		if ( config && config[ key ] !== undefined ) {
			return config[ key ];
		}
		return fallback !== undefined ? fallback : null;
	}

	// The Stripe card element most recently mounted by initBookingForm().
	// Tracked at module scope so the modal host (Modal Arc, Phase 3a A1c) can
	// unmount it when the booking modal closes — otherwise a re-open would
	// stack orphaned Stripe iframes. On the legacy /book/ page this is set
	// once and never torn down, which is harmless.
	var mountedCardElement = null;

	// Memoised Stripe instance. Each window.Stripe() call appends a hidden
	// controller iframe to <body>; without memoisation, every modal re-open
	// would add another. Reusing one instance keeps the iframe count bounded
	// (Stripe supports many Elements groups off a single instance).
	var stripeInstance = null;

	function getStripe() {
		if ( ! stripeInstance && config.stripePublishableKey && typeof window.Stripe === 'function' ) {
			stripeInstance = window.Stripe( config.stripePublishableKey );
		}
		return stripeInstance;
	}

	function init() {
		initBookingForm();
		initPackageShop();
		initWaitlistSelfOnlyNotice();
		// After a login/register that interrupted a purchase or a pass booking,
		// reopen where the visitor left off (runs post-wiring so the buy buttons
		// and booking links are live).
		maybeResumeAfterLogin();
	}

	// -----------------------------------------------------------------------
	// Modal host bridge (Modal Arc, Phase 3a A1c)
	// -----------------------------------------------------------------------
	// The schedule "Book → modal" flow fetches the form HTML from
	// /gather-grove/v1/booking-form, injects it into the GGModal body, then
	// calls GGBookingForm.mount() to wire Stripe + the submit handler on the
	// freshly-injected form. initBookingForm() queries the form document-wide;
	// a schedule page carries no on-page booking form, so the modal's form is
	// the only one in the DOM and its element IDs stay unique.

	function mountBookingForm() {
		// Start clean so opening a different session (or re-opening) never
		// inherits a stale Stripe mount.
		teardownBookingForm();
		initBookingForm();
		initWaitlistSelfOnlyNotice();
		// Enrollment-mode sessions render the course panel instead of the
		// per-session form; wire it too if it's present (its own IIFE exposes
		// the hook). Each init no-ops when its form is absent.
		if ( window.GGEnrollmentForm && typeof window.GGEnrollmentForm.mount === 'function' ) {
			window.GGEnrollmentForm.mount();
		}
	}

	function teardownBookingForm() {
		if ( mountedCardElement ) {
			try {
				mountedCardElement.unmount();
			} catch ( e ) {}
			mountedCardElement = null;
		}
		if ( window.GGEnrollmentForm && typeof window.GGEnrollmentForm.teardown === 'function' ) {
			window.GGEnrollmentForm.teardown();
		}
	}

	/**
	 * Shows the "waitlist is for yourself only" notice for logged-in users
	 * when they type an email that doesn't match their own. Server renders
	 * the form with data-current-user-email and the note hidden by default.
	 * For guests no email is stamped, so the notice never fires for them.
	 */
	function initWaitlistSelfOnlyNotice() {
		var emailInput = document.getElementById( 'gg-booking-wl-email' );
		var noteEl     = document.getElementById( 'gg-booking-waitlist-self-only-note' );
		var form       = document.getElementById( 'gg-booking-booking-form' );
		if ( ! emailInput || ! noteEl || ! form ) {
			return;
		}

		var ownEmail = ( form.getAttribute( 'data-current-user-email' ) || '' ).trim().toLowerCase();
		if ( ! ownEmail ) {
			return; // Guest user — no comparison possible.
		}

		function update() {
			var typed = ( emailInput.value || '' ).trim().toLowerCase();
			noteEl.style.display = ( typed && typed !== ownEmail ) ? '' : 'none';
		}

		emailInput.addEventListener( 'input', update );
		update();
	}

	/**
	 * Cancels a booking via REST when client-side payment confirmation fails.
	 *
	 * Retries with exponential backoff (1s, 2s, 4s) because the booking is
	 * holding a seat and the server-side sweeper only runs every 5 minutes.
	 * If all retries fail, the sweeper will eventually clean up the pending
	 * booking within 15 minutes.
	 */
	function cancelBookingOnPaymentFailure( bookingId, attempt ) {
		if ( ! bookingId ) {
			return;
		}
		attempt = attempt || 1;
		var maxAttempts = 3;

		fetch(
			getConfig( 'restUrl', '' ) + 'bookings/' + bookingId + '/cancel',
			{
				method:      'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce':   getConfig( 'nonce', '' )
				},
				body: JSON.stringify( {
					reason: 'Payment confirmation failed'
				} )
			}
		)
			.then( function ( response ) {
				if ( response.ok ) {
					return;
				}
				if ( attempt < maxAttempts ) {
					var delay = Math.pow( 2, attempt - 1 ) * 1000;
					setTimeout( function () {
						cancelBookingOnPaymentFailure( bookingId, attempt + 1 );
					}, delay );
				}
			} )
			.catch( function () {
				if ( attempt < maxAttempts ) {
					var delay = Math.pow( 2, attempt - 1 ) * 1000;
					setTimeout( function () {
						cancelBookingOnPaymentFailure( bookingId, attempt + 1 );
					}, delay );
				}
			} );
	}

	// -----------------------------------------------------------------------
	// Promo Code — shared helper
	// -----------------------------------------------------------------------

	function applyPromoCode( codeInput, applyBtn, feedbackEl, context, getAmount, onSuccess, extra ) {
		// extra (optional, 1.218.0): { classId, email } for a checkout outside
		// the booking form (the enrollment panel) whose class and email inputs
		// are not the ones read below. packageId: the pack / membership being
		// bought, so the preview runs the same package + class-limit checks the
		// purchase will (a code limited to one pack, or to Ceramics, answers
		// honestly here instead of showing a discount the purchase drops).
		extra = extra || {};
		var code = codeInput.value.trim();
		if ( ! code ) {
			return;
		}

		applyBtn.disabled = true;
		applyBtn.textContent = ggPackageI18n( 'promoApplying', 'Applying…' );

		// Pull buyer email from the visible email input (logged-in users have
		// it pre-filled, guests enter their own). This lets the server enforce
		// per-client-limit and new-clients-only gates.
		var emailInput = document.getElementById( 'gg-booking-guest-email' )
			|| document.getElementById( 'gg-booking-purchaser-email' )
			|| document.getElementById( 'gg-booking-wl-email' );
		var buyerEmail = emailInput ? emailInput.value.trim() : '';
		if ( typeof extra.email === 'string' && extra.email ) {
			buyerEmail = extra.email;
		}

		// Group-discount codes ("X off when booking N+") gate on the order
		// quantity. Send the current group_size so the preview rejects a 2+ code
		// on a single-seat booking immediately, matching the server gate at
		// submit. No group input (e.g. package purchase) means quantity 1.
		var groupQtyInput = document.querySelector( 'input[name="group_size"]' );
		var quantity = groupQtyInput ? ( parseInt( groupQtyInput.value, 10 ) || 1 ) : 1;
		// A caller that knows its own order size says so (the booking form
		// sends 1 for a pack or membership; the shop modal its pack quantity).
		// The amount is always the WHOLE order for that many seats — the
		// server applies the code's Seats per use to it.
		if ( undefined !== extra.quantity ) {
			quantity = Math.max( 1, parseInt( extra.quantity, 10 ) || 1 );
		}

		fetch( getConfig( 'restUrl', '' ) + 'promo/validate', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce':   getConfig( 'nonce', '' )
			},
			body: JSON.stringify( {
				code:     code,
				context:  context,
				amount:   getAmount(),
				class_id: extra.classId || getConfig( 'sessionClassId', 0 ),
				email:      buyerEmail,
				quantity:   quantity,
				package_id: parseInt( extra.packageId || 0, 10 ) || 0
			} )
		} )
		.then( function ( r ) { return r.json(); } )
		.then( function ( data ) {
			applyBtn.disabled = false;
			applyBtn.textContent = ggPackageI18n( 'promoApply', 'Apply' );
			if ( data && data.kind === 'gift_card' ) {
				handleGiftCardCode( data, codeInput, feedbackEl );
			} else if ( data && data.valid ) {
				onSuccess( data );
			} else {
				var msg = ( data && data.message ) ? data.message : ggPackageI18n( 'promoInvalid', 'Invalid promo code.' );
				feedbackEl.textContent = msg;
				feedbackEl.style.color = '#b91c1c';
			}
		} )
		.catch( function () {
			applyBtn.disabled = false;
			applyBtn.textContent = ggPackageI18n( 'promoApply', 'Apply' );
			feedbackEl.textContent = ggPackageI18n( 'promoApplyError', 'Could not apply code. Please try again.' );
			feedbackEl.style.color = '#b91c1c';
		} );
	}

	/**
	 * The promo box also takes gift cards (1.182.0, docs/gift-cards-everywhere-
	 * spec.md D1). The server redeems the card into the buyer's studio credit
	 * and answers `kind: 'gift_card'`; this shows the result and announces the
	 * new credit so whichever checkout is open can apply it:
	 *   document 'gg:credit-updated' → detail { balance, formatted }.
	 * A logged-out buyer is sent through login first (rule 148) — the credit
	 * needs an account to land in.
	 *
	 * Exposed as window.GGGiftCardCode for the other checkout scripts.
	 */
	function handleGiftCardCode( data, codeInput, feedbackEl ) {
		feedbackEl.textContent = data.message || '';
		if ( data.redeemed ) {
			feedbackEl.style.color = '#166534';
			codeInput.value = '';
			document.dispatchEvent( new CustomEvent( 'gg:credit-updated', {
				detail: { balance: parseFloat( data.new_balance ) || 0, formatted: data.new_balance_formatted || '' }
			} ) );
			return;
		}
		feedbackEl.style.color = '#b91c1c';
		if ( data.login_required ) {
			promptLogin();
		}
	}
	window.GGGiftCardCode = {
		handle: handleGiftCardCode,
		// The shared "Gift card or promo code" request, for checkouts outside
		// this IIFE (the enrollment panel): same endpoint, same handling.
		// opts (1.218.0): { context, classId, email } — the enrollment panel
		// validates promo codes as 'courses' against its own class.
		apply: function ( codeInput, applyBtn, feedbackEl, amount, onPromo, opts ) {
			opts = opts || {};
			applyPromoCode(
				codeInput,
				applyBtn,
				feedbackEl,
				opts.context || 'dropin',
				function () { return amount; },
				onPromo || function () {},
				{ classId: opts.classId || 0, email: opts.email || '' }
			);
		},
		portions: function ( amount, balance ) { return ggCreditPortions( amount, balance ); },
		money: function ( amount ) { return formatMoney( amount ); }
	};

	// -----------------------------------------------------------------------
	// Promo code on the booking form — which ways to pay take one (1.223.0)
	// -----------------------------------------------------------------------

	/** Whether the selected way to pay shows the code box. */
	function ggPromoShowsFor( method, opt ) {
		var isOwned = opt ? opt.dataset.isOwned === '1' : false;
		return method === 'dropin'
			|| method === 'balance'
			|| method === 'balance_and_card'
			|| method === 'subscribe'
			|| ( method === 'package' && ! isOwned );
	}

	/** The /promo/validate context for a way to pay (the server checks the same). */
	function ggPromoContextFor( method, opt ) {
		if ( method === 'subscribe' ) {
			return 'memberships';
		}
		if ( method === 'package' && ! ( opt && opt.dataset.isOwned === '1' ) ) {
			return 'packages';
		}
		return 'dropin';
	}

	/** What an applied code was validated FOR — switching to anything else drops it. */
	function ggPromoKeyFor( method, opt ) {
		var context = ggPromoContextFor( method, opt );
		var pkg     = 'dropin' === context ? 0 : parseInt( ( opt && opt.dataset.packageId ) || '0', 10 ) || 0;
		return context + ':' + pkg;
	}

	/**
	 * Seats in this booking (the group stepper; 1 without one). A code's
	 * discount is for the whole order, so prices are compared as totals.
	 */
	function ggOrderSeats( form ) {
		var input = form ? form.querySelector( 'input[name="group_size"]' ) : null;
		return input ? Math.max( 1, parseInt( input.value, 10 ) || 1 ) : 1;
	}

	/**
	 * Sliding scale (rule 135, 1.259.0): "$15.00 × 3 seats = $45.00" under the
	 * amount input whenever more than one seat is booked, so "per seat" is
	 * never a sum the booker does in their head. Hidden at one seat, when the
	 * amount is not a number, or while the amount field itself is hidden
	 * (a pack or membership pays instead). The server re-derives the charge
	 * (amount × group_size); this line is only what it will be.
	 */
	function ggSlidingSeatsLine( form ) {
		var line = form ? form.querySelector( '[data-gg-seats-total]' ) : null;
		if ( ! line ) {
			return;
		}
		var wrap   = line.closest( '.gg-booking-form__field--pwyw' );
		var input  = wrap ? wrap.querySelector( 'input[name="chosen_amount"]' ) : null;
		var amount = input ? parseFloat( input.value ) : NaN;
		var seats  = ggOrderSeats( form );
		var shown  = seats > 1 && ! isNaN( amount ) && amount >= 0 && ! ( wrap && 'none' === wrap.style.display );
		if ( ! shown ) {
			line.hidden      = true;
			line.textContent = '';
			return;
		}
		var total = Math.round( amount * seats * 100 ) / 100;
		line.textContent = String( line.getAttribute( 'data-template' ) || '%1$s × %2$s seats = %3$s' )
			.replace( '%1$s', formatMoney( amount ) )
			.replace( '%2$s', String( seats ) )
			.replace( '%3$s', formatMoney( total ) );
		line.hidden = false;
	}

	/** The option's price after the applied code (form.ggGetPromoDiscount), for the whole order. */
	function ggPromoFinal( opt, form ) {
		var price    = parseFloat( ( opt && opt.dataset.price ) || '0' ) || 0;
		var seats    = 'dropin' === ggPromoContextFor( opt ? opt.value : 'dropin', opt ) ? ggOrderSeats( form ) : 1;
		var discount = form && form.ggGetPromoDiscount ? ( parseFloat( form.ggGetPromoDiscount() ) || 0 ) : 0;
		return Math.max( 0, Math.round( ( price * seats - discount ) * 100 ) / 100 );
	}

	/** The viewer's credit on a credit option (data-balance), or null when unknown. */
	function ggOptionBalance( opt ) {
		if ( ! opt || undefined === opt.dataset.balance || '' === opt.dataset.balance ) {
			return null;
		}
		var balance = parseFloat( opt.dataset.balance );
		return isNaN( balance ) ? null : balance;
	}

	/**
	 * Whether the card is still needed once a code brought the price to
	 * `finalAmount`; null = leave the card as the method picked it.
	 *   - studio credit / book now, pay later: never;
	 *   - credit + card: only for what the credit does not cover;
	 *   - a membership: always — renewals bill the card;
	 *   - a drop-in card or a pack: while anything is left to pay.
	 */
	function ggPromoNeedsCard( method, opt, finalAmount ) {
		if ( method === 'balance' ) {
			return false;
		}
		if ( method === 'subscribe' ) {
			return null;
		}
		if ( method === 'balance_and_card' ) {
			var balance = ggOptionBalance( opt );
			if ( finalAmount <= 0 ) {
				return false;
			}
			return null === balance ? true : 'balance' !== ggCreditPortions( finalAmount, balance ).mode;
		}
		return finalAmount > 0;
	}

	/**
	 * How credit pays the discounted total on the credit options — the code
	 * comes off first, the credit covers what is left:
	 *   "Your credit covers the whole $15.00 — no card needed."
	 *   "Credit −$10.00 · Card $5.00"
	 *   "Credit −$10.00 · $5.00 due after booking" (book now, pay later)
	 * '' for every other way to pay, or when the credit is unknown.
	 */
	function ggPromoCreditNote( method, opt, finalAmount ) {
		if ( ( method !== 'balance' && method !== 'balance_and_card' ) || finalAmount <= 0 ) {
			return '';
		}
		var balance = ggOptionBalance( opt );
		if ( null === balance ) {
			return '';
		}
		var i18n = getConfig( 'i18n', {} );
		if ( balance >= finalAmount ) {
			return String( i18n.creditCoversAll || 'Your credit covers the whole %s \u2014 no card needed.' )
				.replace( '%s', formatMoney( finalAmount ) );
		}
		if ( method === 'balance_and_card' ) {
			var portions = ggCreditPortions( finalAmount, balance );
			return String( i18n.creditSplit || 'Credit \u2212%1$s \u00b7 Card %2$s' )
				.replace( '%1$s', formatMoney( portions.balance ) )
				.replace( '%2$s', formatMoney( portions.card ) );
		}
		// Book now, pay later: the credit there is spent, the rest is owed.
		var owed = Math.round( ( finalAmount - Math.max( 0, balance ) ) * 100 ) / 100;
		if ( balance > 0 ) {
			return String( i18n.creditPayLater || 'Credit \u2212%1$s \u00b7 %2$s due after booking' )
				.replace( '%1$s', formatMoney( balance ) )
				.replace( '%2$s', formatMoney( owed ) );
		}
		return String( i18n.payLaterDue || '%s due after booking' ).replace( '%s', formatMoney( owed ) );
	}

	// -----------------------------------------------------------------------
	// Booking Form
	// -----------------------------------------------------------------------

	function initBookingForm() {
		var form = document.querySelector( '.gg-booking-booking-form' );
		if ( ! form ) {
			return;
		}

		var paymentRequiredInput = form.querySelector( 'input[name="payment_required"]' );
		var paymentRequired = paymentRequiredInput && paymentRequiredInput.value === '1';

		var stripe = null;
		var cardElement = null;

		if ( paymentRequired && config.stripePublishableKey && typeof window.Stripe === 'function' ) {
			stripe = getStripe();

			// Mount the card element eagerly so it is always ready when the
			// form submits. The wrapper visibility is still controlled by JS
			// (show/hide based on payment method) — but the element itself
			// is mounted immediately rather than waiting for a change event.
			var cardEl = document.getElementById( 'gg-booking-card-element' );
			if ( cardEl ) {
				var elements = stripe.elements();
				cardElement = elements.create( 'card' );
				cardElement.mount( '#gg-booking-card-element' );
				mountedCardElement = cardElement; // for modal teardown (A1c)
				cardElement.on( 'change', function ( event ) {
					var errEl = document.getElementById( 'gg-booking-card-errors' );
					if ( errEl ) {
						errEl.textContent  = event.error ? event.error.message : '';
						errEl.style.display = event.error ? '' : 'none';
					}
				} );
			}
		}

		// Payment select dropdown change handler — show/hide the card wrapper
		// and lazily mount Stripe Elements the first time card details are needed.
		var select = document.getElementById( 'gg-booking-payment-select' );
		if ( select ) {
			// The server-rendered selection is a DEFAULT, not the person's
			// choice — a later refresh may re-decide it (#314).
			select.dataset.ggAutoKey = paymentOptionKey( select.options[ select.selectedIndex ] );
			select.addEventListener( 'change', function () {
				var selectedOpt = this.options[ this.selectedIndex ];
				var method = this.value;
				var price = parseFloat( selectedOpt ? ( selectedOpt.dataset.price || '0' ) : '0' );
				var isOwned = selectedOpt ? selectedOpt.dataset.isOwned === '1' : false;
				// Pay-What-You-Want (rule 135): the option carries
				// data-pwyw="1" so we always need a card on dropin
				// regardless of the fixed-price value (the chosen amount
				// can be > 0 even when the suggested price is 0).
				var isPwyw = selectedOpt ? selectedOpt.dataset.pwyw === '1' : false;

				var cardWrapper = document.getElementById( 'gg-booking-card-wrapper' );

				// Show card when drop-in has a price (fixed OR PWYW), when
				// purchasing a paid package, when starting a membership
				// in-flow (subscribe-and-book — the same mounted card feeds
				// the subscription's payment method), or for a split payment
				// (balance covers part, the card covers the remainder — rule 85).
				var needsCard = ( method === 'dropin' && ( price > 0 || isPwyw ) )
					|| ( method === 'package' && ! isOwned && price > 0 )
					|| ( method === 'subscribe' && price > 0 )
					|| method === 'balance_and_card';

				// Alt payment methods: "How would you like to pay?" belongs to a
				// priced drop-in only. Picking Venmo / Zelle / Other there takes
				// the booking off the card path, so the card field goes away.
				var altPay     = document.getElementById( 'gg-booking-alt-pay' );
				var altVisible = !! altPay && method === 'dropin' && ( price > 0 || isPwyw );
				if ( altPay ) {
					altPay.style.display = altVisible ? '' : 'none';
				}
				if ( altVisible && selectedAltMethod( form ) ) {
					needsCard = false;
				}

				if ( cardWrapper ) {
					cardWrapper.style.display = needsCard ? '' : 'none';
				}

				// PWYW wrapper visibility — only show when dropin is the
				// active payment method AND the class has PWYW configured
				// (data-pwyw on the option).
				var pwywWrapper = document.getElementById( 'gg-booking-pwyw-wrapper' );
				if ( pwywWrapper ) {
					pwywWrapper.style.display = ( method === 'dropin' && isPwyw ) ? '' : 'none';
				}
			} );

			// Alt payment radios re-run the same visibility pass.
			Array.prototype.forEach.call( form.querySelectorAll( 'input[name="gg_alt_method"]' ), function ( radio ) {
				radio.addEventListener( 'change', function () {
					select.dispatchEvent( new Event( 'change' ) );
				} );
			} );

			// Trigger on load to set initial state.
			select.dispatchEvent( new Event( 'change' ) );
		}

		// Promo code state for booking form.
		var appliedPromoId = 0;
		var appliedDiscount = 0;
		// Family Promo (Option A): in multi-member mode the promo resolves to a
		// signed grant token (one redemption, every member discounted) instead of
		// a promo_id. Set by applyFamilyGrant(); spent per member by the server.
		var appliedGrantToken = '';

		var promoRow       = document.getElementById( 'gg-booking-promo-row' );
		var promoCodeInput = document.getElementById( 'gg-booking-promo-code-input' );
		var promoApplyBtn  = document.getElementById( 'gg-booking-promo-apply-btn' );
		var promoFeedback  = document.getElementById( 'gg-booking-promo-feedback' );
		var promoSummary   = document.getElementById( 'gg-booking-promo-summary' );

		// What the applied code was validated for — 'dropin:0',
		// 'packages:<id>', 'memberships:<id>' — and the totals it produced.
		var appliedPromoKey   = '';
		var appliedPromoOrig  = 0;
		var appliedPromoFinal = 0;
		// "Code covers 1 of 3 seats — 2 at full price." (Seats per use).
		var appliedSeatsNote  = '';
		// Family Promo: how many members the grant discounts (Seats per use);
		// the rest of the family books at full price.
		var appliedGrantCovered = 0;

		// Show/hide promo row based on payment method selection. Every way to
		// pay that has a price takes a code (1.223.0): a drop-in card, studio
		// credit (covering it all, or book now, pay later), credit + card, a
		// pack to buy and a membership to start (subscribe-and-book).
		if ( select && promoRow ) {
			select.addEventListener( 'change', function () {
				var selOpt    = this.options[ this.selectedIndex ];
				var showPromo = ggPromoShowsFor( this.value, selOpt );

				promoRow.style.display = showPromo ? '' : 'none';

				// Reset promo state when switching away — or to a purchase the
				// code was not validated for (a drop-in code is re-checked as a
				// membership code before it can discount a membership).
				if ( ! showPromo || ( appliedPromoKey && appliedPromoKey !== ggPromoKeyFor( this.value, selOpt ) ) ) {
					appliedPromoId  = 0;
					appliedDiscount = 0;
					appliedPromoKey = '';
					if ( promoCodeInput ) { promoCodeInput.value = ''; promoCodeInput.disabled = false; }
					if ( promoFeedback ) promoFeedback.textContent = '';
					if ( promoSummary ) { promoSummary.style.display = 'none'; promoSummary.innerHTML = ''; }
					if ( promoApplyBtn ) promoApplyBtn.textContent = ggPackageI18n( 'promoApply', 'Apply' );
					return;
				}

				// Same code, another way to pay it (card ↔ credit): redraw what
				// the code leaves to pay and who pays it.
				renderPromoSummary();
			} );
		}

		/**
		 * The applied code's summary — was / now, and on the credit options how
		 * the discounted total is paid — plus whether the card is still needed.
		 */
		function renderPromoSummary() {
			if ( ! appliedPromoId || ! promoSummary ) {
				return;
			}
			var sel    = document.getElementById( 'gg-booking-payment-select' );
			var opt    = sel ? sel.options[ sel.selectedIndex ] : null;
			var method = sel ? sel.value : 'dropin';

			promoSummary.innerHTML = '<span class="gg-booking-promo-original">' + formatMoney( appliedPromoOrig ) + '</span> <span class="gg-booking-promo-final">' + formatMoney( appliedPromoFinal ) + '</span>';
			if ( appliedSeatsNote ) {
				var seatsEl = document.createElement( 'span' );
				seatsEl.className   = 'gg-booking-promo-seats';
				seatsEl.textContent = ' ' + appliedSeatsNote;
				promoSummary.appendChild( seatsEl );
			}
			var note = ggPromoCreditNote( method, opt, appliedPromoFinal );
			if ( note ) {
				var noteEl = document.createElement( 'span' );
				noteEl.className   = 'gg-booking-promo-credit';
				noteEl.textContent = ' ' + note;
				promoSummary.appendChild( noteEl );
			}
			promoSummary.style.display = '';

			var cardWrapperP = document.getElementById( 'gg-booking-card-wrapper' );
			if ( cardWrapperP ) {
				var needs = ggPromoNeedsCard( method, opt, appliedPromoFinal );
				if ( null !== needs ) {
					cardWrapperP.style.display = needs ? '' : 'none';
				}
			}
		}

		// Wire up promo Apply / Remove button.
		if ( promoApplyBtn && promoCodeInput && promoFeedback ) {
			promoApplyBtn.addEventListener( 'click', function () {
				if ( appliedPromoId > 0 || appliedGrantToken ) {
					// Remove promo (single-mode promo_id OR family grant).
					appliedPromoId    = 0;
					appliedDiscount   = 0;
					appliedGrantToken = '';
					appliedGrantCovered = 0;
					appliedSeatsNote  = '';
					appliedPromoKey   = '';
					promoCodeInput.value       = '';
					promoCodeInput.disabled    = false;
					promoFeedback.textContent  = '';
					promoSummary.style.display = 'none';
					promoSummary.innerHTML     = '';
					promoApplyBtn.textContent  = ggPackageI18n( 'promoApply', 'Apply' );

					// Re-show card if original price requires it.
					var cardWrapperR = document.getElementById( 'gg-booking-card-wrapper' );
					if ( cardWrapperR && select ) {
						select.dispatchEvent( new Event( 'change' ) );
					}
					return;
				}

				// Family Promo (Option A): 2+ household members selected → the
				// code resolves to a single-redemption grant via /promo/family-grant
				// instead of the single-booking /promo/validate path below.
				var memberSel  = form.querySelector( '.gg-booking-member-selector' );
				var msTargets  = memberSel ? collectCheckedTargets( memberSel ) : [];
				if ( msTargets.length >= 2 ) {
					applyFamilyGrant( msTargets.length );
					return;
				}

				var currentSelect = document.getElementById( 'gg-booking-payment-select' );
				var currentOpt    = currentSelect ? currentSelect.options[ currentSelect.selectedIndex ] : null;

				// Context mirrors the selected payment method: purchasing a new
				// package to book → 'packages', starting a membership →
				// 'memberships'; otherwise (card, credit, pay later) drop-in.
				var currentMethod  = currentSelect ? currentSelect.value : 'dropin';
				var promoContext   = ggPromoContextFor( currentMethod, currentOpt );
				// The whole order: a drop-in is priced per seat, a pack or a
				// membership is one purchase (Seats per use — the server says
				// how many of these seats the code covers).
				var orderSeats     = 'dropin' === promoContext ? ggOrderSeats( form ) : 1;
				var unitPrice      = parseFloat( currentOpt ? ( currentOpt.dataset.price || getConfig( 'dropinPrice', 0 ) ) : getConfig( 'dropinPrice', 0 ) );
				// Sliding scale: the code is priced against the amount the
				// booker chose, which is what the server discounts (rule 135).
				var slidingWrapNow = document.getElementById( 'gg-booking-pwyw-wrapper' );
				if ( 'dropin' === promoContext && slidingWrapNow && 'none' !== slidingWrapNow.style.display ) {
					var slidingChosen = parseFloat( ( slidingWrapNow.querySelector( 'input[name="chosen_amount"]' ) || {} ).value );
					if ( ! isNaN( slidingChosen ) && slidingChosen >= 0 ) {
						unitPrice = slidingChosen;
					}
				}

				applyPromoCode(
					promoCodeInput,
					promoApplyBtn,
					promoFeedback,
					promoContext,
					function () {
						return Math.round( unitPrice * orderSeats * 100 ) / 100;
					},
					function ( data ) {
						appliedPromoId  = data.promo_id;
						appliedDiscount = data.discount;
						appliedPromoKey = ggPromoKeyFor( currentMethod, currentOpt );
						promoFeedback.textContent = data.label + ' ' + ggPackageI18n( 'promoApplied', 'applied!' );
						promoFeedback.style.color = '#166534';
						promoCodeInput.disabled   = true;
						promoApplyBtn.textContent = ggPackageI18n( 'removeCode', 'Remove' );

						appliedPromoOrig  = Math.round( unitPrice * orderSeats * 100 ) / 100;
						appliedPromoFinal = parseFloat( data.final_amount ) || 0;
						appliedSeatsNote  = data.seats_note || '';

						// Was / now, how credit pays the discounted total, and
						// the card hidden when nothing is left for it.
						renderPromoSummary();
					},
					{
						packageId: ( 'packages' === promoContext || 'memberships' === promoContext ) && currentOpt ? ( currentOpt.dataset.packageId || 0 ) : 0,
						quantity:  orderSeats
					}
				);
			} );
		}

		/**
		 * Family Promo (Option A): validate a code ONCE for the whole family order
		 * and stash a signed, capped grant token. Each per-member booking then
		 * spends one slot server-side (one redemption, every member discounted).
		 * memberCount is the live count of checked "who is this for?" targets.
		 */
		function applyFamilyGrant( memberCount ) {
			var code = ( promoCodeInput.value || '' ).trim();
			if ( ! code ) {
				return;
			}

			var sessionEl = form.querySelector( 'input[name="session_id"]' );
			var sessionId = sessionEl ? ( parseInt( sessionEl.value, 10 ) || 0 ) : 0;

			// Per-member amount: chosen_amount when PWYW is active, else drop-in.
			var amount = parseFloat( getConfig( 'dropinPrice', 0 ) ) || 0;
			var pwywWrap = document.getElementById( 'gg-booking-pwyw-wrapper' );
			if ( pwywWrap && pwywWrap.style.display !== 'none' ) {
				var chosenEl = form.querySelector( 'input[name="chosen_amount"]' );
				var chosen   = chosenEl ? parseFloat( chosenEl.value ) : NaN;
				// `>= 0` for the same reason as the submit path: a chosen 0 is
				// the real base to price a promo against, not a missing answer.
				if ( ! isNaN( chosen ) && chosen >= 0 ) {
					amount = chosen;
				}
			}

			var i18n = getConfig( 'i18n', {} );
			promoApplyBtn.disabled = true;
			promoFeedback.textContent = i18n.promoChecking || 'Checking…';
			promoFeedback.style.color = '';

			fetch( getConfig( 'restUrl', '' ) + 'promo/family-grant', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': getConfig( 'nonce', '' ) },
				body: JSON.stringify( { code: code, session_id: sessionId, member_count: memberCount, amount: amount } )
			} )
				.then( parseResponse )
				.then( function ( res ) {
					promoApplyBtn.disabled = false;
					if ( ! res.ok || ! res.body || ! res.body.valid ) {
						var msg = ( res.body && res.body.message ) ? res.body.message : ( i18n.promoInvalid || 'Invalid promo code.' );
						promoFeedback.textContent = msg;
						promoFeedback.style.color = '#b91c1c';
						return;
					}
					var d = res.body;
					appliedGrantToken = d.grant;
					// Members the grant discounts; older servers send no count
					// (every member was discounted then).
					appliedGrantCovered = undefined !== d.covered_members ? ( parseInt( d.covered_members, 10 ) || 0 ) : memberCount;
					promoCodeInput.disabled   = true;
					promoApplyBtn.textContent = ggPackageI18n( 'removeCode', 'Remove' );
					promoFeedback.textContent = ( d.label ? d.label + ' ' : '' ) + ( i18n.promoApplied || 'applied!' );
					promoFeedback.style.color = '#166534';
					promoSummary.innerHTML = '−' + formatMoney( Number( d.discount_per_member ) ) + ' '
						+ ( i18n.promoEach || 'each' ) + ' · −' + formatMoney( Number( d.total_discount ) ) + ' '
						+ ( i18n.promoTotal || 'total' );
					if ( d.seats_note ) {
						var famSeats = document.createElement( 'span' );
						famSeats.className   = 'gg-booking-promo-seats';
						famSeats.textContent = ' ' + d.seats_note;
						promoSummary.appendChild( famSeats );
					}
					promoSummary.style.display = '';
				} )
				.catch( function () {
					promoApplyBtn.disabled = false;
					promoFeedback.textContent = i18n.promoInvalid || 'Could not apply promo code.';
					promoFeedback.style.color = '#b91c1c';
				} );
		}

		// Expose promo state getters for handleBookingSubmit.
		form.ggGetPromoId = function () { return appliedPromoId; };
		form.ggGetPromoDiscount = function () { return appliedDiscount; };
		form.ggGetPromoGrant = function () { return appliedGrantToken; };
		form.ggGetPromoGrantCovered = function () { return appliedGrantCovered; };

		/**
		 * Resets all promo state + UI (single-mode promo_id AND family grant).
		 * Called when the member selection changes, since a grant is bound to the
		 * member count at issue time — changing the selection must force re-apply.
		 */
		form.ggResetPromo = function () {
			if ( 0 === appliedPromoId && '' === appliedGrantToken ) {
				return;
			}
			appliedPromoId    = 0;
			appliedDiscount   = 0;
			appliedGrantToken = '';
			appliedGrantCovered = 0;
			appliedSeatsNote  = '';
			appliedPromoKey   = '';
			if ( promoCodeInput ) { promoCodeInput.disabled = false; }
			if ( promoApplyBtn ) { promoApplyBtn.textContent = ggPackageI18n( 'promoApply', 'Apply' ); }
			if ( promoFeedback ) { promoFeedback.textContent = ''; }
			if ( promoSummary ) { promoSummary.style.display = 'none'; promoSummary.innerHTML = ''; }
		};

		// A code is priced for the seats it was applied to (Seats per use):
		// changing the number of seats takes it off, with a word why, so the
		// total shown is never one the server will not charge.
		var seatsInput = form.querySelector( 'input[name="group_size"]' );
		if ( seatsInput ) {
			var seatsAtApply = ggOrderSeats( form );
			var onSeats = function () {
				var now = ggOrderSeats( form );
				if ( now === seatsAtApply ) {
					return;
				}
				seatsAtApply = now;
				if ( appliedPromoId > 0 && 'dropin' === appliedPromoKey.split( ':' )[ 0 ] ) {
					form.ggResetPromo();
					if ( promoCodeInput ) { promoCodeInput.value = ''; }
					if ( promoFeedback ) {
						promoFeedback.textContent = getConfig( 'i18n', {} ).promoSeatsChanged || 'The number of seats changed — apply your code again.';
						promoFeedback.style.color = '';
					}
				}
			};
			seatsInput.addEventListener( 'input', onSeats );
			seatsInput.addEventListener( 'change', onSeats );
		}

		// Sliding scale: a code is priced for the amount it was applied to, so
		// changing the amount takes a drop-in code off — as changing the seats
		// does (1.260.0).
		var slidingAmountForPromo = form.querySelector( '#gg-booking-pwyw-wrapper input[name="chosen_amount"]' );
		if ( slidingAmountForPromo ) {
			slidingAmountForPromo.addEventListener( 'input', function () {
				if ( appliedPromoId > 0 && 'dropin' === appliedPromoKey.split( ':' )[ 0 ] ) {
					form.ggResetPromo();
					if ( promoCodeInput ) { promoCodeInput.value = ''; }
					if ( promoFeedback ) {
						promoFeedback.textContent = getConfig( 'i18n', {} ).courseAmountChanged || 'The amount changed — apply your code again.';
						promoFeedback.style.color = '';
					}
				}
			} );
		}

		// Sliding scale: the live "× seats = total" line (1.259.0).
		var slidingAmount = form.querySelector( '#gg-booking-pwyw-wrapper input[name="chosen_amount"]' );
		if ( slidingAmount && form.querySelector( '[data-gg-seats-total]' ) ) {
			var refreshSeatsLine = function () { ggSlidingSeatsLine( form ); };
			slidingAmount.addEventListener( 'input', refreshSeatsLine );
			slidingAmount.addEventListener( 'change', refreshSeatsLine );
			if ( seatsInput ) {
				seatsInput.addEventListener( 'input', refreshSeatsLine );
				seatsInput.addEventListener( 'change', refreshSeatsLine );
			}
			if ( select ) {
				select.addEventListener( 'change', refreshSeatsLine );
			}
			refreshSeatsLine();
		}

		// Toggle recipient section for booking form.
		var bookingForSomeoneEl = document.getElementById( 'gg-booking-for-someone' );
		if ( bookingForSomeoneEl ) {
			bookingForSomeoneEl.addEventListener( 'change', function () {
				var section = document.getElementById( 'gg-booking-recipient' );
				if ( section ) {
					section.style.display = this.checked ? 'block' : 'none';
				}
			} );
		}

		// Real-time email check for booking form recipient.
		var bookingEmailTimer = null;
		var bookingRecipientEmail = document.getElementById( 'gg-booking-recipient-email' );
		if ( bookingRecipientEmail ) {
			bookingRecipientEmail.addEventListener( 'input', function () {
				clearTimeout( bookingEmailTimer );
				var email    = this.value.trim();
				var statusEl = document.getElementById( 'gg-booking-recipient-status' );

				if ( ! email || email.indexOf( '@' ) === -1 ) {
					if ( statusEl ) {
						statusEl.textContent = '';
					}
					return;
				}

				if ( statusEl ) {
					statusEl.textContent = ggPackageI18n( 'checkingEmail', 'Checking…' );
					statusEl.style.color = '#6b7280';
				}

				bookingEmailTimer = setTimeout( function () {
					fetch(
						getConfig( 'restUrl', '' ) + 'clients/check-email?email=' + encodeURIComponent( email ),
						{
							credentials: 'same-origin',
							headers: { 'X-WP-Nonce': getConfig( 'nonce', '' ) }
						}
					)
						.then( function ( r ) {
							return r.json();
						} )
						.then( function ( data ) {
							var newAccountNotice = document.getElementById( 'gg-booking-new-account-notice' );

							if ( ! data.exists ) {
								if ( statusEl ) {
									statusEl.textContent = ggPackageI18n( 'newClientNote', 'New client \u2014 account will be created automatically' );
									statusEl.style.color = '#2563eb';
									statusEl.style.display = '';
								}
								if ( newAccountNotice ) {
									newAccountNotice.style.display = '';
								}
							} else {
								if ( statusEl ) {
									statusEl.textContent = ggPackageI18n( 'existingClient', 'Existing client: %s' ).replace( '%s', data.name || email );
									statusEl.style.color = '#166534';
									statusEl.style.display = '';
								}
								if ( newAccountNotice ) {
									newAccountNotice.style.display = 'none';
								}
								// Auto-fill name.
								var nameEl = document.getElementById( 'gg-booking-recipient-name' );
								if ( nameEl && ! nameEl.value && data.name ) {
									nameEl.value = data.name;
								}
							}
						} )
						.catch( function () {
							if ( statusEl ) {
								statusEl.textContent = '';
							}
						} );
				}, 600 );
			} );
		}

		// Dynamic package loading based on guest email / logged-in user.
		var guestEmailInput = document.getElementById( 'gg-booking-guest-email' );
		var packageLoadTimer = null;

		if ( guestEmailInput && ! getConfig( 'isLoggedIn', false ) ) {
			guestEmailInput.addEventListener( 'input', function () {
				clearTimeout( packageLoadTimer );
				var email = this.value.trim();
				if ( ! email || email.indexOf( '@' ) === -1 ) {
					return;
				}
				packageLoadTimer = setTimeout( function () {
					loadAvailablePackages( email );
				}, 600 );
			} );

			// Also load on blur for faster response.
			guestEmailInput.addEventListener( 'blur', function () {
				var email = this.value.trim();
				if ( email && email.indexOf( '@' ) !== -1 ) {
					clearTimeout( packageLoadTimer );
					loadAvailablePackages( email );
				}
			} );

			// Autofill robustness (rule 153): browser autofill can populate the
			// field without ever firing 'input' or 'blur', leaving the payment
			// dropdown blind to owned credits. 'change' fires on most autofill
			// implementations; the server-side owned-credit backstop covers the
			// rest.
			guestEmailInput.addEventListener( 'change', function () {
				var email = this.value.trim();
				if ( email && email.indexOf( '@' ) !== -1 ) {
					clearTimeout( packageLoadTimer );
					loadAvailablePackages( email );
				}
			} );
		}

		// Load packages for all users on init.
		// Logged-in: passes null (uses session).
		// Guests: loads all purchasable packages with no email
		// (client_id = 0). When guest enters email, reload to
		// check ownership.
		loadAvailablePackages( null );

		// A gift card typed into the promo box just became credit: re-resolve
		// the funding options (for the selected member, if any) so the credit
		// shows up — and, when it covers the class, is selected (1.182.0).
		document.addEventListener( 'gg:credit-updated', function () {
			var checkedMember = document.querySelector( '.gg-booking-member-selector input:checked' );
			if ( checkedMember ) {
				checkedMember.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} else {
				loadAvailablePackages( null );
			}
		} );

		// Family Accounts (Phase 1) — wire the "Who is this for?" selector +
		// inline add-member control.
		initMemberSelector( form );

		// Me + Guests (rule 130): per-seat guest name/email rows that track
		// the seats stepper.
		initGuestFields( form );

		// Waiver FIRST (#313): details → waiver → payment → confirm.
		initWaiverFirst( form );

		// Optional permissions (rule 247), per person being booked.
		initOptConsents( form );

		// #314: a press on Confirm Booking holds any payment-options refresh
		// the press itself triggered (the email field's blur) until it ends.
		var confirmBtn = form.querySelector( '.gg-booking-booking-form__submit' );
		if ( confirmBtn ) {
			[ 'pointerdown', 'mousedown', 'touchstart' ].forEach( function ( type ) {
				confirmBtn.addEventListener( type, function () {
					paymentRebuildHold.active = true;
				} );
			} );
			[ 'pointerup', 'mouseup', 'touchend', 'pointercancel', 'mouseleave' ].forEach( function ( type ) {
				confirmBtn.addEventListener( type, releasePaymentRebuild );
			} );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			// #314: one click books. A refresh still in flight (the blur that
			// click caused) lands first — with the person's selection kept —
			// then the booking goes, instead of the click being lost to it.
			if ( pendingPackageLoad ) {
				var go = function () {
					handleBookingSubmit( form, stripe, cardElement, paymentRequired );
				};
				var once = false;
				var run  = function () {
					if ( ! once ) {
						once = true;
						paymentRebuildHold.active = false;
						if ( paymentRebuildHold.queued ) {
							var q = paymentRebuildHold.queued;
							paymentRebuildHold.queued = null;
							rebuildPaymentOptions.apply( null, q );
						}
						go();
					}
				};
				pendingPackageLoad.then( run, run );
				setTimeout( run, 4000 );
				return;
			}
			handleBookingSubmit( form, stripe, cardElement, paymentRequired );
		} );
	}

	/**
	 * Waiver FIRST (1.205.0, #313, rule 175). When the class requires a
	 * waiver (data-gg-waiver-first, set by the widget), payment is held back
	 * behind "Continue to waiver" until the owed waivers are read and signed
	 * (window.GGWaiverFormStep.gate). The collected agreements / form entries
	 * ride the FIRST booking POST (form.ggWaiverFirst.apply), so the server
	 * gate passes without a 403. Nothing owed ⇒ no step; preflight failure ⇒
	 * payment shown and the 403 → sign → replay path is the fallback.
	 */
	/**
	 * Optional permissions (rule 247): one block per person the booking is
	 * for, re-drawn when "Who is this for?" changes. Hidden for a gift (the
	 * recipient answers for themselves). Never required — skipping sends
	 * nothing, and the server records answers only after the booking.
	 */
	function initOptConsents( form ) {
		var mount = form.querySelector( '[data-gg-opt-consents]' );
		if ( ! mount || ! window.GGOptionalConsents ) {
			return;
		}

		function sync() {
			var gift = document.getElementById( 'gg-booking-for-someone' );
			if ( gift && gift.checked ) {
				window.GGOptionalConsents.clear( mount );
				return;
			}
			var ms      = form.querySelector( '.gg-booking-member-selector' );
			var checked = ms ? collectCheckedTargets( ms ) : [];
			var targets = checked.map( function ( t ) {
				return { clientId: t.id, name: t.name };
			} );
			window.GGOptionalConsents.render( mount, {
				restUrl: getConfig( 'restUrl', '' ),
				nonce:   getConfig( 'nonce', '' ),
				targets: targets.length ? targets : [ { clientId: 0, name: '' } ]
			} );
		}

		sync();
		var ms = form.querySelector( '.gg-booking-member-selector' );
		if ( ms ) {
			ms.addEventListener( 'change', sync );
		}
		var gift = document.getElementById( 'gg-booking-for-someone' );
		if ( gift ) {
			gift.addEventListener( 'change', sync );
		}
	}

	function initWaiverFirst( form ) {
		if ( '1' !== form.getAttribute( 'data-gg-waiver-first' ) || ! window.GGWaiverFormStep || ! window.GGWaiverFormStep.gate ) {
			return;
		}

		var paymentOptions = form.querySelector( '.gg-booking-booking-payment-options' );
		var submitBtn      = form.querySelector( '.gg-booking-booking-form__submit' );

		function singleTarget() {
			var ms = form.querySelector( '.gg-booking-member-selector' );
			var t  = ms ? collectCheckedTargets( ms ) : [];
			return 1 === t.length && t[ 0 ].id > 0 ? t[ 0 ] : null;
		}

		var gate = window.GGWaiverFormStep.gate( {
			root:    form,
			form:    form,
			anchor:  paymentOptions || submitBtn,
			payment: function () {
				return [
					paymentOptions,
					document.getElementById( 'gg-booking-promo-row' ),
					document.getElementById( 'gg-booking-card-wrapper' ),
					submitBtn
				];
			},
			params: function () {
				var target = singleTarget();
				return {
					context:            'session',
					id:                 parseInt( form.getAttribute( 'data-session-id' ) || '0', 10 ),
					book_for_client_id: target ? target.id : 0
				};
			},
			email: function () {
				return getValue( form, 'guest_email' );
			},
			memberLabel: function () {
				var target = singleTarget();
				return target ? target.name : '';
			},
			isLoggedIn: !! getConfig( 'isLoggedIn', false ),
			// A gift is signed by the recipient at the visit, and each member
			// of a multi-member booking is handled by its own 403 flow.
			skip: function () {
				var gift = document.getElementById( 'gg-booking-for-someone' );
				var ms   = form.querySelector( '.gg-booking-member-selector' );
				return ( gift && gift.checked ) || ( ms && collectCheckedTargets( ms ).length >= 2 );
			},
			validate: function () {
				var fields = form.querySelectorAll( 'input[required], select[required], textarea[required], input[type="email"]' );
				for ( var i = 0; i < fields.length; i++ ) {
					var f = fields[ i ];
					// Payment fields come later; hidden / disabled ones don't apply.
					if ( f.disabled || f.closest( '[data-gg-payment]' ) || f.closest( '[hidden]' ) ) {
						continue;
					}
					if ( typeof f.checkValidity === 'function' && ! f.checkValidity() ) {
						if ( typeof f.reportValidity === 'function' ) {
							f.reportValidity();
						}
						return false;
					}
				}
				return true;
			},
			restUrl: getConfig( 'restUrl', '' ),
			nonce:   getConfig( 'nonce', '' ),
			i18n:    getConfig( 'i18n', {} )
		} );
		form.ggWaiverFirst = gate;

		var emailEl = form.querySelector( '[name="guest_email"]' );
		if ( emailEl ) {
			emailEl.addEventListener( 'change', gate.identityChanged );
		}
		var gift = document.getElementById( 'gg-booking-for-someone' );
		if ( gift ) {
			gift.addEventListener( 'change', gate.identityChanged );
		}
		var ms = form.querySelector( '.gg-booking-member-selector' );
		if ( ms ) {
			ms.addEventListener( 'change', function () {
				gate.refresh().then( gate.identityChanged );
			} );
		}
	}

	/**
	 * Me + Guests (rule 130 extension) — per-seat guest identity.
	 *
	 * Watches the seats stepper and renders one "name (required) + email
	 * (optional)" row per extra seat inside the [data-gg-guest-rows]
	 * container that render_seats_stepper() ships. Seat 1 is always the
	 * booker. The whole block stays hidden at 1 seat, and trimmed rows keep
	 * their typed values when the count shrinks and grows again is not
	 * attempted — fresh rows come back empty.
	 */
	function initGuestFields( form ) {
		var groupInput = form.querySelector( 'input[name="group_size"]' );
		var wrap       = form.querySelector( '[data-gg-guests]' );
		var rowsEl     = form.querySelector( '[data-gg-guest-rows]' );
		if ( ! groupInput || ! wrap || ! rowsEl ) {
			return;
		}

		function buildGuestRow( index ) {
			var row = document.createElement( 'div' );
			row.className = 'gg-booking-form__guest-row';
			row.style.cssText = 'display:flex;gap:8px;margin:6px 0;flex-wrap:wrap;';

			var name = document.createElement( 'input' );
			name.type = 'text';
			name.required = true;
			name.placeholder = ggPackageI18n( 'seatGuestName', 'Seat %s — guest name (required)' ).replace( '%s', String( index + 2 ) );
			name.className = 'gg-booking-booking-form__input';
			name.setAttribute( 'data-gg-guest-name', '' );
			name.style.flex = '1 1 45%';

			var email = document.createElement( 'input' );
			email.type = 'email';
			email.placeholder = ggPackageI18n( 'guestEmailOptional', 'Guest email (optional)' );
			email.className = 'gg-booking-booking-form__input';
			email.setAttribute( 'data-gg-guest-email', '' );
			email.style.flex = '1 1 45%';

			row.appendChild( name );
			row.appendChild( email );
			return row;
		}

		function sync() {
			var seats  = parseInt( groupInput.value, 10 ) || 1;
			var needed = Math.max( 0, seats - 1 );

			wrap.hidden = 0 === needed;

			var rows = rowsEl.querySelectorAll( '.gg-booking-form__guest-row' );
			for ( var i = rows.length - 1; i >= needed; i-- ) {
				rowsEl.removeChild( rows[ i ] );
			}
			for ( var j = rows.length; j < needed; j++ ) {
				rowsEl.appendChild( buildGuestRow( j ) );
			}
		}

		groupInput.addEventListener( 'input', sync );
		groupInput.addEventListener( 'change', sync );
		sync();
	}

	/**
	 * Collects the guest rows into [{name, email}]. Only named rows are
	 * returned — the required attribute on the name inputs enforces
	 * completeness before submit ever fires.
	 */
	function collectGuests( form ) {
		var out  = [];
		var rows = form.querySelectorAll( '.gg-booking-form__guest-row' );
		Array.prototype.forEach.call( rows, function ( row ) {
			var nameEl  = row.querySelector( '[data-gg-guest-name]' );
			var emailEl = row.querySelector( '[data-gg-guest-email]' );
			var name    = nameEl ? nameEl.value.trim() : '';
			if ( name ) {
				out.push( { name: name, email: emailEl ? emailEl.value.trim() : '' } );
			}
		} );
		return out;
	}

	/**
	 * Family Accounts (Phase 2) — member selector behaviour.
	 *
	 * On selecting a member (value > 0): hide the seats stepper (force 1 seat),
	 * and RE-RESOLVE the payment options for the chosen member — the member's own
	 * packs/balance plus the payer's packs/balance to spend on the member (the
	 * "who pays?" picker, §4.2). On "Myself": re-resolve the viewer's own options.
	 * Also wires the inline "+ Add a family member" form to the household REST
	 * endpoints, appending the new member as a selected option.
	 */
	function initMemberSelector( form ) {
		var selector = form.querySelector( '.gg-booking-member-selector' );
		if ( ! selector ) {
			return;
		}

		var stepper    = form.querySelector( '.gg-booking-form__field--group' );
		var groupInput = form.querySelector( 'input[name="group_size"]' );

		selector.addEventListener( 'change', function ( e ) {
			if ( ! e.target || e.target.name !== 'book_for_client_id' ) {
				return;
			}
			syncMemberSelection( selector, stepper, groupInput, form );
		} );

		initMemberAdd( selector, form );
	}

	/**
	 * Family Accounts — collects every checked "who is this for?" target. Returns
	 * [{id, name}] where id 0 = Myself (self booking). In single-select (radio)
	 * mode there is at most one; in multi-select (checkbox) mode there may be many.
	 */
	function collectCheckedTargets( scope ) {
		var out = [];
		var inputs = scope.querySelectorAll( 'input[name="book_for_client_id"]:checked' );
		Array.prototype.forEach.call( inputs, function ( inp ) {
			var id = parseInt( inp.value, 10 ) || 0;
			var nameEl = inp.parentNode ? inp.parentNode.querySelector( '.gg-booking-member-selector__name' ) : null;
			out.push( { id: id, name: nameEl ? ( nameEl.textContent || '' ).trim() : '' } );
		} );
		return out;
	}

	/**
	 * Reacts to a change in the member checkboxes. One target → re-resolve the
	 * per-member funding picker (Phase 2). Two or more → multi-member mode: each
	 * person is booked + paid fresh, so collapse the payment picker to drop-in
	 * (card/free) only and surface the "paid separately" note.
	 */
	function syncMemberSelection( selector, stepper, groupInput, form ) {
		var checked   = collectCheckedTargets( selector );
		var isMulti   = checked.length >= 2;
		var anyMember = checked.some( function ( t ) { return t.id > 0; } );

		// Seats stepper is meaningless once any member is involved (single-seat).
		if ( stepper ) {
			stepper.style.display = anyMember ? 'none' : '';
		}
		if ( anyMember && groupInput ) {
			groupInput.value = '1';
			// Me + Guests: let initGuestFields' sync run so any required
			// guest-name rows are removed — otherwise their required
			// attribute would block the (now single-seat) submit.
			groupInput.dispatchEvent( new Event( 'input' ) );
		}

		var note = selector.querySelector( '.gg-booking-member-selector__multi-note' );
		if ( note ) {
			note.hidden = ! isMulti;
		}

		// Family Promo (Option A): the promo field stays visible in multi mode —
		// applying it there resolves to a single-redemption family grant (every
		// member discounted). A grant is bound to the member count at issue time,
		// so any change to the selection clears an applied promo: the payer
		// re-applies and a fresh grant is issued for the new count.
		if ( form && form.ggResetPromo ) {
			form.ggResetPromo();
		}

		if ( isMulti ) {
			renderFreshOnlyPaymentOptions();
			return;
		}

		// Single target: a member (id>0) re-resolves member-aware funding; Myself
		// / nothing falls back to the viewer's own funding.
		var single = ( checked.length === 1 && checked[0].id > 0 ) ? checked[0] : null;
		loadAvailablePackages( null, single ? single.id : 0, single ? single.name : '' );
	}

	/**
	 * Collapses the payment dropdown to drop-in (card/free) only — used in
	 * multi-member mode, where the per-member pack/balance picker can't apply.
	 * Reuses rebuildPaymentOptions with empty packs/balances (it always appends
	 * the drop-in option and preserves the PWYW flag).
	 */
	function renderFreshOnlyPaymentOptions() {
		var select = document.getElementById( 'gg-booking-payment-select' );
		if ( ! select ) {
			return;
		}
		var cur = select.querySelector( 'option[value="dropin"]' );
		var price = ( cur && cur.dataset.price !== undefined && cur.dataset.price !== '' )
			? parseFloat( cur.dataset.price )
			: parseFloat( getConfig( 'dropinPrice', 0 ) );
		rebuildPaymentOptions( [], price, '', [], '' );
	}

	/**
	 * Wires the inline "+ Add a family member" mini-form: toggle reveal + POST to
	 * the household REST endpoints. An email picks the link-adult path; otherwise
	 * a name (+ optional DOB) creates a login-less dependent. The returned member
	 * is appended to the selector as a new, pre-selected radio.
	 */
	function initMemberAdd( selector, form ) {
		var toggle = selector.querySelector( '.gg-booking-member-add__toggle' );
		var panel  = selector.querySelector( '.gg-booking-member-add__form' );
		var save   = selector.querySelector( '.gg-booking-member-add__save' );
		if ( ! toggle || ! panel || ! save ) {
			return;
		}

		var nameEl     = selector.querySelector( '.gg-booking-member-add__name' );
		var dobEl      = selector.querySelector( '.gg-booking-member-add__dob' );
		var emailEl    = selector.querySelector( '.gg-booking-member-add__email' );
		var feedbackEl = selector.querySelector( '.gg-booking-member-add__feedback' );

		toggle.addEventListener( 'click', function () {
			var open = panel.hasAttribute( 'hidden' );
			if ( open ) {
				panel.removeAttribute( 'hidden' );
			} else {
				panel.setAttribute( 'hidden', '' );
			}
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		} );

		function setFeedback( msg, ok ) {
			if ( ! feedbackEl ) {
				return;
			}
			feedbackEl.textContent = msg || '';
			feedbackEl.className = 'gg-booking-member-add__feedback' + ( ok ? ' gg-booking-member-add__feedback--ok' : '' );
		}

		save.addEventListener( 'click', function () {
			var email = emailEl ? emailEl.value.trim() : '';
			var name  = nameEl ? nameEl.value.trim() : '';
			var dob   = dobEl ? dobEl.value.trim() : '';

			var endpoint, body;
			if ( email ) {
				endpoint = 'household/link';
				body     = { email: email };
			} else if ( name ) {
				endpoint = 'household/members';
				body     = { name: name, date_of_birth: dob };
			} else {
				setFeedback( ( getConfig( 'i18n', {} ).memberAddPrompt || 'Enter a name, or an email to link an adult.' ), false );
				return;
			}

			save.disabled = true;
			setFeedback( ( getConfig( 'i18n', {} ).memberAdding || 'Adding…' ), true );

			fetch( getConfig( 'restUrl', '' ) + endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': getConfig( 'nonce', '' )
				},
				body: JSON.stringify( body )
			} )
				.then( parseResponse )
				.then( function ( result ) {
					save.disabled = false;
					if ( result.ok && result.body && result.body.invite ) {
						// Linking an adult sends an invitation; they join on accept.
						if ( emailEl ) { emailEl.value = ''; }
						setFeedback( result.body.message || '', true );
						return;
					}
					if ( ! result.ok || ! result.body || ! result.body.client_id ) {
						setFeedback(
							( result.body && result.body.message ) ||
							( getConfig( 'i18n', {} ).genericError || 'Could not add that member.' ),
							false
						);
						return;
					}
					addMemberOption( selector, result.body );
					if ( nameEl ) { nameEl.value = ''; }
					if ( dobEl ) { dobEl.value = ''; }
					if ( emailEl ) { emailEl.value = ''; }
					setFeedback( '', true );
					panel.setAttribute( 'hidden', '' );
					toggle.setAttribute( 'aria-expanded', 'false' );
				} )
				.catch( function () {
					save.disabled = false;
					setFeedback( ( getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' ), false );
				} );
		} );
	}

	/**
	 * Explains why an adult who was just linked has NOT appeared as a bookable
	 * option — the one moment a payer would otherwise think the add silently
	 * failed. Says what happened, and what the other person has to do.
	 *
	 * Lives on the selector root rather than in the add-form's feedback slot,
	 * which the caller clears immediately after a successful add. Survives the
	 * collapsed `--empty` state too: that only hides the label and the options.
	 */
	function showLinkedAdultNote( selector, name ) {
		var note = selector.querySelector( '.gg-booking-member-selector__linked-note' );
		if ( ! note ) {
			note = document.createElement( 'p' );
			note.className = 'gg-booking-member-selector__linked-note';
			note.setAttribute( 'role', 'status' );
			selector.appendChild( note );
		}
		var linkedTpl = getConfig( 'i18n', {} ).householdLinkedNote;
		note.textContent = linkedTpl
			? linkedTpl.split( '{name}' ).join( name ? name : ggPackageI18n( 'thatPerson', 'That person' ) )
			: ( name ? name : ggPackageI18n( 'thatPerson', 'That person' ) )
				+ ' has been added to your household. Because they have their own account,'
				+ ' they choose whether you can book for them — they can turn that on from'
				+ ' the Household section of their account, or the studio can set it up.';
	}

	/**
	 * Appends a freshly-added household member to the selector and selects it,
	 * firing a change so the member-state handler runs. Matches the selector's
	 * input type — checkbox on the booking form (multi-select), radio elsewhere.
	 */
	function addMemberOption( selector, member ) {
		var options = selector.querySelector( '.gg-booking-member-selector__options' );
		if ( ! options ) {
			return;
		}

		// 🚨 A LINKED ADULT IS NOT A BOOKING TARGET (1.168.0). Only a dependent,
		// or an adult who has agreed to be booked for, may be offered here —
		// the same rule ClientService::bookable_members() applies server-side.
		// Appending every added member is how the picker used to name people
		// the server then refused with "You don't have permission to book for
		// that person", and doing it in JS would restore that bug for exactly
		// the person who just linked their partner and is watching the page.
		//
		// The member IS still in the household — they simply cannot be booked
		// for until they say so from their own account, which is what the note
		// below tells the payer.
		// `--empty` is deliberately NOT stripped here: nothing bookable was
		// added, so promoting the collapsed control would reveal a "Who is
		// this for?" group whose only option is "Myself".
		if ( ! member.is_dependent && ! member.is_supported ) {
			showLinkedAdultNote( selector, member.name || '' );
			return;
		}

		var isMulti = selector.dataset.multi === '1';
		var label = document.createElement( 'label' );
		label.className = 'gg-booking-member-selector__option';

		var input = document.createElement( 'input' );
		input.type = isMulti ? 'checkbox' : 'radio';
		input.name = 'book_for_client_id';
		input.value = String( parseInt( member.client_id, 10 ) );
		input.setAttribute( 'data-is-dependent', member.is_dependent ? '1' : '0' );
		input.checked = true;

		var nameSpan = document.createElement( 'span' );
		nameSpan.className = 'gg-booking-member-selector__name';
		nameSpan.textContent = member.name || '';

		label.appendChild( input );
		label.appendChild( nameSpan );
		options.appendChild( label );

		// In multi-select (checkbox) mode, uncheck "Myself" so the just-added
		// member is the sole selection — adding a member means "book for them",
		// landing in single mode with the per-member funding picker. The payer can
		// re-check Myself / others for a multi-booking. (Radio mode auto-handles
		// this — selecting the new radio deselects Myself.)
		if ( isMulti ) {
			var selfInput = options.querySelector( 'input[name="book_for_client_id"][value="0"]' );
			if ( selfInput ) {
				selfInput.checked = false;
			}
		}

		// First member added to an empty household → promote out of the collapsed
		// "+ Add" mode so the full "Myself + members" selector reveals (rule:
		// progressive disclosure for solo bookers).
		selector.classList.remove( 'gg-booking-member-selector--empty' );

		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/**
	 * Open the account login flow — the GGLogin modal when present, else a
	 * redirect to the configured login page. Shared by the membership-purchase
	 * gate and the "your pass needs an account" recovery (rule 148).
	 *
	 * @param {Function} [onSuccess] Callback after a modal login. Defaults to a
	 *                               reload so the fresh session + a valid REST
	 *                               nonce are picked up.
	 * @return {boolean} True when a login affordance was actually opened.
	 */
	function promptLogin( onSuccess ) {
		var done = onSuccess || function () { location.reload(); };
		if ( window.GGLogin && typeof window.GGLogin.open === 'function' ) {
			window.GGLogin.open( { onSuccess: done } );
			return true;
		}
		var loginUrl = getConfig( 'loginUrl', '' );
		if ( loginUrl ) {
			window.location.href = loginUrl;
			return true;
		}
		return false;
	}

	/**
	 * When a booking/purchase request comes back needing an authenticated
	 * account — the buyer's WP session or REST nonce lapsed (page left open too
	 * long, or a cache layer dropping the auth cookie), so the request landed as
	 * a guest — open the login flow instead of showing the raw error. Returns
	 * true when it took over the failure.
	 *
	 * @param {Object} result parseResponse() shape: { ok, status, body }.
	 * @return {boolean}
	 */
	function handledAsLoginRequired( result, resumeIntent ) {
		if ( ! result || result.ok ) {
			return false;
		}
		var code = ( result.body && result.body.code ) || '';
		if ( code === 'gg_pass_login_required' || code === 'rest_cookie_invalid_nonce' ) {
			if ( promptLogin() ) {
				if ( resumeIntent ) {
					stashResumeIntent( resumeIntent );
				}
				return true;
			}
		}
		return false;
	}

	// -----------------------------------------------------------------------
	// Resume-after-login — carry the visitor's intent (buy this membership /
	// book with this pass) across the post-login page reload, so once they've
	// signed in they land straight back at the card step with nothing to
	// re-click. Stored in sessionStorage (survives the reload, scoped to the
	// tab), consumed once, and only acted on when we're back on the same page
	// as an authenticated visitor.
	// -----------------------------------------------------------------------
	var GG_RESUME_KEY = 'ggResumeAfterLogin';

	function stashResumeIntent( intent ) {
		try {
			intent.ts   = Date.now();
			intent.path = location.pathname + location.search;
			sessionStorage.setItem( GG_RESUME_KEY, JSON.stringify( intent ) );
		} catch ( e ) {}
	}

	function findBookingLinkForSession( sessionId ) {
		var links = document.querySelectorAll( 'a[data-gg-modal]' );
		for ( var i = 0; i < links.length; i++ ) {
			try {
				var u = new URL( links[ i ].href, window.location.origin );
				if ( u.searchParams.get( 'session_id' ) === String( sessionId ) ) {
					return links[ i ];
				}
			} catch ( e ) {}
		}
		return null;
	}

	function maybeResumeAfterLogin() {
		var raw;
		try {
			raw = sessionStorage.getItem( GG_RESUME_KEY );
			if ( ! raw ) {
				return;
			}
			sessionStorage.removeItem( GG_RESUME_KEY ); // one-shot
		} catch ( e ) {
			return;
		}

		// Only resume for a signed-in visitor (the login actually completed).
		if ( ! getConfig( 'isLoggedIn', false ) ) {
			return;
		}

		var intent;
		try {
			intent = JSON.parse( raw );
		} catch ( e ) {
			return;
		}
		if ( ! intent ) {
			return;
		}
		// Expire stale intents (login abandoned, then a manual visit later).
		if ( intent.ts && ( Date.now() - intent.ts ) > 10 * 60 * 1000 ) {
			return;
		}
		// Only resume on the page the visitor left from.
		if ( intent.path && intent.path !== ( location.pathname + location.search ) ) {
			return;
		}

		// Defer the trigger so every widget's handlers (this IIFE's buy
		// buttons, core.js's booking-modal delegation) are attached first.
		setTimeout( function () {
			if ( intent.kind === 'membership' && intent.packageId ) {
				var id  = String( intent.packageId ).replace( /[^0-9]/g, '' );
				var btn = id && document.querySelector( '.gg-booking-package-buy-btn[data-package-id="' + id + '"]' );
				if ( btn ) {
					btn.click();
				}
			} else if ( intent.kind === 'booking' && intent.sessionId ) {
				var link = findBookingLinkForSession( intent.sessionId );
				if ( link ) {
					link.click();
				}
			}
		}, 200 );
	}

	function handleBookingSubmit( form, stripe, cardElement, paymentRequired ) {
		var submitBtn = form.querySelector( '.gg-booking-booking-form__submit' );
		var feedback = form.querySelector( '.gg-booking-booking-form__feedback' );

		// Waiver FIRST (#313): a submit (Enter key) while the waiver is still
		// owed opens the waiver step instead — payment never comes first.
		if ( form.ggWaiverFirst && form.ggWaiverFirst.pending() ) {
			if ( form.ggWaiverFirst.blockedMessage() ) {
				showInlineError( feedback, form.ggWaiverFirst.blockedMessage() );
			} else {
				form.ggWaiverFirst.start();
			}
			return;
		}

		var select = document.getElementById( 'gg-booking-payment-select' );
		var selectedOption = select ? select.options[ select.selectedIndex ] : null;
		var paymentMethod = select ? select.value : 'dropin';
		var packageId = parseInt( selectedOption ? ( selectedOption.dataset.packageId || '0' ) : '0', 10 );
		var clientPkgId = parseInt( selectedOption ? ( selectedOption.dataset.clientPackageId || '0' ) : '0', 10 );
		var isOwned = selectedOption ? selectedOption.dataset.isOwned === '1' : false;

		// T&C validation — must accept before proceeding.
		var tncCheckbox = document.getElementById( 'gg_tnc_accepted' );
		if ( tncCheckbox && tncCheckbox.required && ! tncCheckbox.checked ) {
			showInlineError( feedback, getConfig( 'i18n', {} ).tncRequired || 'Please accept the Terms & Conditions to continue.' );
			return;
		}

		// Membership-restricted class (1.262.0): "Myself" is greyed out in
		// "Who is this for?" because the viewer has no qualifying membership,
		// and nothing else is ticked. Ask for a choice rather than sending a
		// booking for the viewer the server would refuse. A gift by email is
		// for its recipient, so it is not held here; the server decides.
		var selfGate = form.querySelector( '.gg-booking-member-selector[data-self-unavailable="1"]' );
		var giftBox  = document.getElementById( 'gg-booking-for-someone' );
		if ( selfGate && ! collectCheckedTargets( selfGate ).length && ! ( giftBox && giftBox.checked ) ) {
			showInlineError( feedback, getConfig( 'i18n', {} ).chooseMemberToBook || 'Please choose who this booking is for.' );
			return;
		}

		setSubmitting( submitBtn, true );
		clearFeedback( feedback );
		var prevError = document.getElementById( 'gg-booking-errors' );
		if ( prevError ) {
			prevError.textContent = '';
			prevError.style.display = 'none';
		}

		// Phone validation — required when the studio renders the field as
		// required (booking.require_phone). The server re-enforces; this is UX.
		var phoneInput = form.querySelector( 'input[name="guest_phone"]' );
		if ( phoneInput && phoneInput.hasAttribute( 'required' ) && '' === phoneInput.value.trim() ) {
			setSubmitting( submitBtn, false );
			showInlineError( feedback, getConfig( 'i18n', {} ).phoneRequired || 'Please enter a phone number.' );
			phoneInput.focus();
			return;
		}

		// Pre-booking intake — the step must be complete before we submit.
		// UX only; BookingService Step 2c-3 enforces server-side.
		var intakeStep = form.querySelector( '.gg-booking-intake' );
		if ( intakeStep && ! ( intakeStep.getAttribute( 'data-intake-entry-uuid' ) || '' ) ) {
			setSubmitting( submitBtn, false );
			showInlineError( feedback, ggPackageI18n( 'answerQuestionsBooking', 'Please answer the questions above before booking.' ) );
			intakeStep.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			return;
		}

		var sessionId = parseInt( form.querySelector( 'input[name="session_id"]' ).value, 10 );

		var firstName = getValue( form, 'guest_first_name' );
		var lastName  = getValue( form, 'guest_last_name' );

		// Spam fields. BookingFormWidget has rendered the .gg-booking-hp decoy
		// since 0.7.62 and BookingsController has checked gg_check ever since —
		// but nothing on this side ever READ the field, so the value arrived
		// empty on every request and the honeypot silently passed everything
		// for its entire life. Forwarding it is what makes that check real.
		var hpEl = form.querySelector( '.gg-booking-hp' );
		var tsEl = form.querySelector( 'input[name="gg_ts"]' );

		var formData = {
			session_id: sessionId,
			guest_first_name: firstName,
			guest_last_name: lastName,
			guest_name: ( firstName + ' ' + lastName ).trim(),
			guest_email: getValue( form, 'guest_email' ),
			guest_phone: getValue( form, 'guest_phone' ),
			notes: getValue( form, 'notes' ),
			gg_check: hpEl ? hpEl.value : '',
			gg_ts: tsEl ? tsEl.value : ''
		};

		// "Keep me posted" — guests only (the box is not on a member's form).
		// The presence marker makes an unticked box a "no".
		var optInEl = form.querySelector( 'input[name="marketing_opt_in"]' );
		if ( optInEl ) {
			formData.marketing_opt_in         = optInEl.checked ? 1 : 0;
			formData.marketing_opt_in_present = 1;
		}

		// Pre-booking intake — forward the verified-entry handle.
		if ( intakeStep ) {
			formData.intake_entry_uuid = intakeStep.getAttribute( 'data-intake-entry-uuid' ) || '';
		}

		// Group booking — forward the seats stepper value (rule 130).
		// The stepper renders only when the class allows group bookings;
		// when it's absent (single-seat classes / hidden fallback) the
		// hidden input still ships value=1 from render_seats_stepper().
		var groupSizeInput = form.querySelector( 'input[name="group_size"]' );
		if ( groupSizeInput ) {
			var groupVal = parseInt( groupSizeInput.value, 10 );
			if ( groupVal > 1 ) {
				formData.group_size = groupVal;

				// Me + Guests: named attendees for the extra seats. When any
				// are sent, the server requires exactly group_size - 1 —
				// the required name inputs enforce that before submit.
				var guests = collectGuests( form );
				if ( guests.length ) {
					formData.guests = guests;
				}
			}
		}

		// Pay-What-You-Want chosen amount (rule 135). Only forward when
		// the PWYW input is present AND visible (not display:none); the
		// server falls back to the class drop-in price when chosen_amount
		// is omitted.
		var pwywInput = form.querySelector( 'input[name="chosen_amount"]' );
		var pwywWrapper = document.getElementById( 'gg-booking-pwyw-wrapper' );
		if ( pwywInput && pwywWrapper && pwywWrapper.style.display !== 'none' ) {
			var chosen = parseFloat( pwywInput.value );
			// `>= 0`, not `> 0` — on a free/donation class a typed 0 is an
			// ANSWER ("I am paying nothing"), and dropping it here would make
			// the server fall back to the class price instead. A blank field
			// still parses to NaN and is still omitted, which is the real
			// "I did not choose" case.
			if ( ! isNaN( chosen ) && chosen >= 0 ) {
				formData.chosen_amount = chosen.toFixed( 2 );
			}
		}

		// Include T&C acceptance if checkbox is present.
		if ( tncCheckbox ) {
			formData.tnc_accepted = tncCheckbox.checked ? 1 : 0;
		}

		// Add promo code if applied. Single-mode uses promo_id; multi-member
		// (Family Promo Option A) uses a signed grant token that each per-member
		// booking spends one slot from (carried through submitMultiMember →
		// bookOneFresh). Only one of the two is ever set.
		var promoIdGetter = form.ggGetPromoId;
		if ( promoIdGetter && promoIdGetter() > 0 ) {
			formData.promo_id = promoIdGetter();
		}
		var promoGrantGetter = form.ggGetPromoGrant;
		if ( promoGrantGetter && promoGrantGetter() ) {
			formData.promo_grant = promoGrantGetter();
		}

		// Add recipient data if booking for someone else.
		var bookingForSomeone = document.getElementById( 'gg-booking-for-someone' );
		if ( bookingForSomeone && bookingForSomeone.checked ) {
			formData.recipient_name  = ( document.getElementById( 'gg-booking-recipient-name' ) || {} ).value || '';
			formData.recipient_email = ( document.getElementById( 'gg-booking-recipient-email' ) || {} ).value || '';
			formData.for_someone     = true;
		}

		// Family Accounts (Phase 1) — book for a household member when one is
		// selected. The "Who is this for?" selector defaults to Myself (value 0).
		// When a member is chosen, force single-seat and forward the target; the
		// server is authoritative (gates via can_manage).
		var memberRadio = form.querySelector( 'input[name="book_for_client_id"]:checked' );
		if ( memberRadio && parseInt( memberRadio.value, 10 ) > 0 ) {
			formData.book_for_client_id = parseInt( memberRadio.value, 10 );
			formData.group_size         = 1;
		}

		// Family Accounts (Phase 2) — when the chosen balance option is the
		// payer's own credit spent on a member (owner='payer'), forward the debit
		// target. Server re-validates it (actor + can_manage). Member's-own and
		// self balances carry no data attr / the booked client, so they're left
		// to the server default.
		if ( ( paymentMethod === 'balance' || paymentMethod === 'balance_and_card' ) && selectedOption && selectedOption.dataset.balanceClientId ) {
			var balOwner = parseInt( selectedOption.dataset.balanceClientId, 10 );
			if ( balOwner > 0 ) {
				formData.balance_client_id = balOwner;
			}
		}

		// Family Accounts (Phase 3, spec §3.1) — multi-member: when 2+ "who is this
		// for?" targets are checked, fire a fresh single-seat booking per target
		// (card/free/comp), looping the booking flow. Per-member pack/balance
		// funding is single-select-only, so this path always pays fresh.
		// Alt payment methods: pay a priced drop-in by Venmo / Zelle / Other.
		// The server re-validates and refuses a method the studio doesn't take.
		var altMethod = paymentMethod === 'dropin' ? selectedAltMethod( form ) : '';
		if ( altMethod ) {
			formData.alt_method = altMethod;
		}

		// Waiver FIRST (#313): what was read and signed before payment rides
		// this FIRST request, so the server gate passes without a 403.
		if ( form.ggWaiverFirst ) {
			form.ggWaiverFirst.apply( formData );
		}

		// Optional permissions (rule 247) for the one person booked here; a
		// multi-member booking picks each member's own in bookOneFresh().
		var optMount = form.querySelector( '[data-gg-opt-consents]' );
		if ( optMount && window.GGOptionalConsents && ! formData.for_someone ) {
			var optAnswers = window.GGOptionalConsents.answersFor( optMount, parseInt( formData.book_for_client_id || 0, 10 ) || 0 );
			if ( optAnswers.length ) {
				formData.consent_answers = optAnswers;
			}
		}

		var msSelector = form.querySelector( '.gg-booking-member-selector' );
		var msTargets  = msSelector ? collectCheckedTargets( msSelector ) : [];
		if ( msTargets.length >= 2 ) {
			submitMultiMember( msTargets, formData, form, submitBtn, feedback, stripe, cardElement );
			return;
		}

		if ( paymentMethod === 'balance' ) {
			// Stage 2.C: Pay-with-balance. Server runs the debit atomically
			// inside the booking transaction (BalanceService::debit_within_tx
			// per rule 126). No card needed; server rejects insufficient
			// balance with a clear error.
			formData.payment_method = 'balance';
			postBooking( formData, form, submitBtn, feedback, null, null );
		} else if ( paymentMethod === 'balance_and_card'
			&& form.ggGetPromoId && form.ggGetPromoId() > 0
			&& ! ( formData.group_size > 1 )
			&& false === ggPromoNeedsCard( paymentMethod, selectedOption, ggPromoFinal( selectedOption, form ) ) ) {
			// A code brought the (one-seat) price within the credit, or to
			// nothing: the credit pays it all, so there is no card to tokenise.
			// The server re-derives the same split (and books a $0 total free).
			formData.payment_method = 'balance';
			postBooking( formData, form, submitBtn, feedback, null, null );
		} else if ( paymentMethod === 'balance_and_card' ) {
			// Split payment (rule 85): debit the available balance and charge the
			// card for the remainder, in one checkout. Synchronous-confirm, like
			// purchase-and-book — the server charges the card before booking and
			// auto-refunds it if the booking fails.
			if ( ! stripe || ! cardElement ) {
				showInlineError( feedback, getConfig( 'i18n', {} ).cardError || 'Card details required.' );
				setSubmitting( submitBtn, false );
				return;
			}
			formData.payment_method = 'balance_and_card';
			bookSplitPayment( formData, stripe, cardElement, form, submitBtn, feedback );
		} else if ( paymentMethod === 'package' && isOwned ) {
			// Flow 1: Use existing owned package credit — no card needed.
			bookWithPackage( formData, clientPkgId, form, submitBtn, feedback );
		} else if ( paymentMethod === 'subscribe' ) {
			// Flow 2b: Start a membership, then book (subscribe-and-book,
			// 1.147.0). A real Stripe subscription through the same rail as
			// the Memberships page — never purchase-and-book's one-time
			// intent (rule 41). Card always required: the server only offers
			// memberships whose first payment is charged now.
			if ( ! stripe || ! cardElement ) {
				showInlineError( feedback, getConfig( 'i18n', {} ).cardError || 'Card details required.' );
				setSubmitting( submitBtn, false );
				return;
			}
			stripe.createPaymentMethod( { type: 'card', card: cardElement } )
				.then( function ( result ) {
					if ( result.error ) {
						showInlineError( feedback, result.error.message || getConfig( 'i18n', {} ).cardError );
						setSubmitting( submitBtn, false );
						return;
					}
					subscribeAndBook( formData, packageId, result.paymentMethod.id, stripe, form, submitBtn, feedback );
				} )
				.catch( function () {
					showInlineError( feedback, getConfig( 'i18n', {} ).cardError || 'Card error. Please try again.' );
					setSubmitting( submitBtn, false );
				} );
		} else if ( paymentMethod === 'package' && ! isOwned ) {
			// Flow 2: Purchase package then book.
			var pkgPrice = parseFloat( selectedOption ? ( selectedOption.dataset.price || '0' ) : '0' );

			// Family Accounts (Phase 2) — when buying a pack while registering a
			// member, forward who the new pack is owned by ('member' or 'payer').
			// Server gates via can_manage; absent → owned by the buyer (self).
			if ( selectedOption && selectedOption.dataset.purchaseFor ) {
				formData.purchase_for = selectedOption.dataset.purchaseFor;
			}

			// Subtract applied promo discount — if the promo zeroes out the
			// package price, skip Stripe entirely. Server re-validates and
			// routes to the free branch in purchase_and_book.
			var pkgPromoDiscount = form.ggGetPromoDiscount ? form.ggGetPromoDiscount() : 0;
			var pkgEffectivePrice = pkgPrice - pkgPromoDiscount;
			if ( pkgEffectivePrice < 0 ) {
				pkgEffectivePrice = 0;
			}

			if ( pkgEffectivePrice === 0 ) {
				// Free package (or zeroed out by promo) — no card needed.
				purchaseAndBook( formData, packageId, 'free', null, form, submitBtn, feedback );
			} else {
				// Paid package — card required.
				if ( ! stripe || ! cardElement ) {
					showInlineError( feedback, getConfig( 'i18n', {} ).cardError || 'Card details required.' );
					setSubmitting( submitBtn, false );
					return;
				}
				stripe.createPaymentMethod( { type: 'card', card: cardElement } )
					.then( function ( result ) {
						if ( result.error ) {
							showInlineError( feedback, result.error.message || getConfig( 'i18n', {} ).cardError );
							setSubmitting( submitBtn, false );
							return;
						}
						purchaseAndBook( formData, packageId, result.paymentMethod.id, stripe, form, submitBtn, feedback );
					} )
					.catch( function () {
						// JS-state audit F2: a rejected tokenization promise
						// previously left the form spinning with no message.
						showInlineError( feedback, getConfig( 'i18n', {} ).cardError || 'Card error. Please try again.' );
						setSubmitting( submitBtn, false );
					} );
			}
		} else {
			// Flow 3: Standard drop-in payment — determine whether a card is
			// needed based on the currently selected option's price, not the
			// static paymentRequired flag captured at init.
			var selectedOpt2 = select ? select.options[ select.selectedIndex ] : null;
			var dropinPrice2 = parseFloat(
				selectedOpt2
					? ( selectedOpt2.dataset.price || getConfig( 'dropinPrice', 0 ) )
					: getConfig( 'dropinPrice', 0 )
			);

			// Subtract applied promo discount — if the promo zeroes out the
			// price, skip Stripe tokenisation entirely. The discount is for the
			// whole order, and a code may cover only some of the seats (Seats
			// per use), so the comparison is on the order total.
			var promoDiscount = form.ggGetPromoDiscount ? form.ggGetPromoDiscount() : 0;
			var effectivePrice = dropinPrice2 * ggOrderSeats( form ) - promoDiscount;
			if ( effectivePrice < 0 ) {
				effectivePrice = 0;
			}
			var actuallyNeedsCard = effectivePrice > 0 && stripe && cardElement && ! altMethod;

			if ( actuallyNeedsCard ) {
				stripe.createPaymentMethod( { type: 'card', card: cardElement } )
					.then( function ( result ) {
						if ( result.error ) {
							showInlineError( feedback, result.error.message || getConfig( 'i18n', {} ).cardError );
							setSubmitting( submitBtn, false );
							return;
						}
						formData.payment_method_id = result.paymentMethod.id;
						postBooking( formData, form, submitBtn, feedback, stripe, cardElement );
					} )
					.catch( function () {
						// JS-state audit F2: a rejected tokenization promise
						// previously left the form spinning with no message.
						showInlineError( feedback, getConfig( 'i18n', {} ).cardError || 'Card error. Please try again.' );
						setSubmitting( submitBtn, false );
					} );
				return;
			}
			postBooking( formData, form, submitBtn, feedback, null, null );
		}
	}

	/**
	 * Family Accounts (Phase 3) — books each selected member in turn, fresh
	 * (card/free/comp), then renders a combined summary. Sequential so N card
	 * confirmations (incl. 3DS) don't overlap. Each booking is its own
	 * single-seat row keyed on the member, with its own PaymentIntent/charge.
	 */
	function submitMultiMember( targets, baseFormData, form, submitBtn, feedback, stripe, cardElement ) {
		setSubmitting( submitBtn, true );
		clearFeedback( feedback );
		var prevError = document.getElementById( 'gg-booking-errors' );
		if ( prevError ) {
			prevError.textContent = '';
			prevError.style.display = 'none';
		}

		var price = baseFormData.chosen_amount !== undefined
			? parseFloat( baseFormData.chosen_amount )
			: parseFloat( getConfig( 'dropinPrice', 0 ) );
		var needsCard = price > 0 && !! ( stripe && cardElement ) && ! baseFormData.alt_method;

		var results = [];
		var idx = 0;
		// Seats per use: the grant discounts only its covered members; the
		// rest book at full price without it (the server refuses a grant
		// past its slots rather than charge a surprise).
		var grantLeft = baseFormData.promo_grant
			? ( form.ggGetPromoGrantCovered ? form.ggGetPromoGrantCovered() : targets.length )
			: 0;

		function next() {
			if ( idx >= targets.length ) {
				finishMultiMember( results, form, submitBtn, feedback, {
					baseFormData: baseFormData,
					needsCard:    needsCard,
					stripe:       stripe,
					cardElement:  cardElement
				} );
				return;
			}
			var target = targets[ idx ];
			idx += 1;
			var memberData = baseFormData;
			if ( baseFormData.promo_grant ) {
				if ( grantLeft > 0 ) {
					grantLeft -= 1;
				} else {
					memberData = Object.assign( {}, baseFormData );
					delete memberData.promo_grant;
				}
			}
			bookOneFresh( target, memberData, needsCard, stripe, cardElement ).then( function ( res ) {
				results.push( res );
				next();
			} );
		}

		next();
	}

	/**
	 * Books ONE target fresh and resolves a result object (never rejects), so the
	 * sequential loop can carry on past a single member's failure.
	 */
	function bookOneFresh( target, baseFormData, needsCard, stripe, cardElement ) {
		var i18n  = getConfig( 'i18n', {} );
		var label = target.id > 0 ? ( target.name || i18n.member || 'member' ) : ( i18n.myself || 'Myself' );

		return new Promise( function ( resolve ) {
			var payload = Object.assign( {}, baseFormData );
			payload.group_size     = 1;
			payload.payment_method = 'dropin';
			// Multi-member is an explicit pay-fresh-per-member flow — the
			// owned-credit backstop's 409 (rule 153) would abort a member's leg
			// mid-loop, so acknowledge the card up front.
			payload.acknowledge_card = 1;
			delete payload.promo_id;           // single-mode only; multi uses promo_grant
			// payload.promo_grant (Family Promo Option A) is intentionally KEPT —
			// each member spends one slot from the shared, single-redemption grant.
			delete payload.balance_client_id;
			delete payload.client_package_id;
			delete payload.purchase_for;
			if ( target.id > 0 ) {
				payload.book_for_client_id = target.id;
			} else {
				delete payload.book_for_client_id;
			}
			// #308: this member's form-waiver entries, captured by
			// runMultiMemberWaivers() — per target, never shared.
			if ( target.waiverEntries && target.waiverEntries.length ) {
				payload.waiver_entries = target.waiverEntries;
			} else {
				delete payload.waiver_entries;
			}
			// Rule 247: this member's own optional permissions, never shared.
			var targetConsents = window.GGOptionalConsents
				? window.GGOptionalConsents.answersFor( document.getElementById( 'gg-booking-opt-consents' ), target.id > 0 ? target.id : 0 )
				: [];
			if ( targetConsents.length ) {
				payload.consent_answers = targetConsents;
			} else {
				delete payload.consent_answers;
			}

			function postIt() {
				fetch( getConfig( 'restUrl', '' ) + 'bookings', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': getConfig( 'nonce', '' ) },
					body: JSON.stringify( payload )
				} )
					.then( parseResponse )
					.then( function ( result ) {
						if ( ! result.ok ) {
							var msg = ( result.body && result.body.message ) || ( i18n.genericError || 'Booking failed.' );
							if ( result.body && result.body.code === 'gg_waiver_required' ) {
								msg = i18n.waiverNeededMulti || 'needs a waiver — book them on their own to sign it.';
								// Carry the waiver content + target through so
								// finishMultiMember can render the signing flow and
								// re-book this member — the punt message above stays
								// only as the final fallback.
								var waiverList = result.body.data && result.body.data.waivers;
								if ( waiverList && waiverList.length ) {
									resolve( { name: label, ok: false, message: msg, waiverRequired: true, waivers: waiverList, signToken: waiverSignToken( result.body ), refusals: waiverRefusals( result.body ), target: target } );
									return;
								}
							}
							resolve( { name: label, ok: false, message: msg } );
							return;
						}
						if ( result.body.client_secret && stripe ) {
							stripe.confirmCardPayment( result.body.client_secret, { payment_method: { card: cardElement } } )
								.then( function ( cr ) {
									if ( cr.error ) {
										cancelBookingOnPaymentFailure( result.body.booking_uuid || result.body.booking_id );
										resolve( { name: label, ok: false, message: cr.error.message || ( i18n.genericError || 'Payment failed.' ) } );
										return;
									}
									resolve( { name: label, ok: true, status: result.body.status, bookingId: result.body.booking_id, sessionId: payload.session_id, altPayment: result.body.alt_payment || null } );
								} )
								.catch( function () {
									cancelBookingOnPaymentFailure( result.body.booking_uuid || result.body.booking_id );
									resolve( { name: label, ok: false, message: i18n.genericError || 'Payment failed.' } );
								} );
							return;
						}
						resolve( { name: label, ok: true, status: result.body.status, bookingId: result.body.booking_id, sessionId: payload.session_id, altPayment: result.body.alt_payment || null } );
					} )
					.catch( function () {
						resolve( { name: label, ok: false, message: i18n.genericError || 'Connection error.' } );
					} );
			}

			if ( needsCard ) {
				stripe.createPaymentMethod( { type: 'card', card: cardElement } ).then( function ( r ) {
					if ( r.error ) {
						resolve( { name: label, ok: false, message: r.error.message || ( i18n.cardError || 'Card error.' ) } );
						return;
					}
					payload.payment_method_id = r.paymentMethod.id;
					postIt();
				} ).catch( function () {
					// JS-state audit F5: a REJECTED tokenization promise left
					// this member's promise unsettled — the sequential loop
					// never advanced and the submit button hung forever.
					resolve( { name: label, ok: false, message: i18n.cardError || 'Card error.' } );
				} );
			} else {
				postIt();
			}
		} );
	}

	/**
	 * Renders the combined multi-member outcome. Lists every member's result; if
	 * at least one booked, hides the form + shows the summary in the success area
	 * and fires gg:booking:confirmed (so a host modal / schedule refreshes). If
	 * all failed, keeps the form and shows the errors.
	 */
	function finishMultiMember( results, form, submitBtn, feedback, retryCtx ) {
		// Members blocked only on an unsigned waiver: render the signing flow
		// for each (the guardian signs on their behalf), then re-book just
		// those members. retryCtx is null on the second pass so a member the
		// server still rejects falls through to the summary message instead of
		// looping.
		if ( retryCtx ) {
			var waiverPending = results.filter( function ( r ) { return r.waiverRequired && r.waivers; } );
			if ( waiverPending.length > 0 ) {
				runMultiMemberWaivers( waiverPending, results, form, submitBtn, feedback, retryCtx );
				return;
			}
		}

		setSubmitting( submitBtn, false );
		var i18n = getConfig( 'i18n', {} );

		var booked = results.filter( function ( r ) { return r.ok; } );
		var lines  = results.map( function ( r ) {
			if ( ! r.ok ) {
				return r.name + ' — ' + r.message;
			}
			return r.name + ' — ' + ( r.status === 'waitlisted'
				? ( i18n.waitlistedShort || 'waitlisted' )
				: ( i18n.bookedShort || 'booked' ) );
		} );

		if ( booked.length > 0 ) {
			var formEl = document.getElementById( 'gg-booking-booking-form' ) || form;
			if ( formEl ) {
				formEl.style.display = 'none';
			}
			var successEl = document.getElementById( 'gg-booking-success' );
			if ( successEl ) {
				successEl.style.display = 'block';
				successEl.textContent = ( i18n.multiBooked || 'Bookings complete:' ) + ' ' + lines.join( '; ' );
			}
			// Alt payment methods: one pay panel per booking (each has its own
			// note, so the studio can match every payment to its booking).
			var multiAlt = booked.filter( function ( r ) { return isRemoteAltPayment( r.altPayment ); } );
			multiAlt.forEach( function ( r ) {
				renderAltPayPanel( r.altPayment, successEl, r.name );
			} );
			document.dispatchEvent( new CustomEvent( 'gg:booking:confirmed', {
				detail: { bookingId: booked[0].bookingId, sessionId: booked[0].sessionId, holdOpen: multiAlt.length > 0 }
			} ) );
		} else {
			showInlineError( feedback, lines.join( '; ' ) );
		}
	}

	/**
	 * Multi-member waiver recovery: steps through the unsigned waivers of each
	 * blocked member in turn (the waiver title carries the member's name so
	 * the guardian knows whose signature is being collected), then re-books
	 * exactly those members and re-enters finishMultiMember without retryCtx.
	 */
	function runMultiMemberWaivers( pending, results, form, submitBtn, feedback, ctx ) {
		var formEl = document.getElementById( 'gg-booking-booking-form' ) || form;
		if ( formEl ) {
			formEl.style.display = 'none';
		}

		var container = formEl ? formEl.parentNode : document.body;
		var existing  = document.getElementById( 'gg-booking-waiver-flow' );
		if ( existing ) {
			existing.parentNode.removeChild( existing );
		}

		var flowEl = document.createElement( 'div' );
		flowEl.id  = 'gg-booking-waiver-flow';
		container.appendChild( flowEl );

		var memberIdx = 0;

		function nextMember() {
			if ( memberIdx >= pending.length ) {
				flowEl.parentNode && flowEl.parentNode.removeChild( flowEl );
				if ( formEl ) {
					formEl.style.display = '';
				}
				setSubmitting( submitBtn, true );
				rebook();
				return;
			}
			var entry = pending[ memberIdx ];
			memberIdx += 1;
			if ( entry.target ) {
				entry.target.waiverEntries = entry.target.waiverEntries || [];
			}
			renderWaiverSigningInto( flowEl, entry.waivers, {
				bookForClientId: entry.target && entry.target.id > 0 ? entry.target.id : 0,
				// Each member's gate response carries its own credential.
				signToken:       entry.signToken || '',
				memberLabel:     entry.name,
				waiverEntries:   entry.target ? entry.target.waiverEntries : [],
				entryRefusals:   entry.refusals || {},
				onBack:          function () {
					flowEl.parentNode && flowEl.parentNode.removeChild( flowEl );
					if ( formEl ) {
						formEl.style.display = '';
					}
					setSubmitting( submitBtn, false );
				}
			}, nextMember );
		}

		function rebook() {
			var rebookIdx = 0;

			function nextRebook() {
				if ( rebookIdx >= pending.length ) {
					finishMultiMember( results, form, submitBtn, feedback, null );
					return;
				}
				var entry = pending[ rebookIdx ];
				rebookIdx += 1;
				bookOneFresh( entry.target, ctx.baseFormData, ctx.needsCard, ctx.stripe, ctx.cardElement ).then( function ( res ) {
					var at = results.indexOf( entry );
					if ( at >= 0 ) {
						results[ at ] = res;
					} else {
						results.push( res );
					}
					nextRebook();
				} );
			}

			nextRebook();
		}

		nextMember();
	}

	function bookWithPackage( formData, clientPackageId, form, submitBtn, feedback ) {
		var payload = Object.assign( {}, formData, {
			payment_method: 'package',
			client_package_id: clientPackageId
		} );

		fetch( getConfig( 'restUrl', '' ) + 'bookings', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getConfig( 'nonce', '' )
			},
			body: JSON.stringify( payload )
		} )
			.then( parseResponse )
			.then( function ( result ) {
				// Waiver required — the server returns the waiver content with
				// the 403; render the signing UI, then replay this same
				// package-credit booking (no card is involved, so the replay
				// is a straight re-POST).
				if ( ! result.ok && result.status === 403 ) {
					var errData = result.body;
					if ( errData && errData.code === 'gg_waiver_required' && errData.data && errData.data.waivers && errData.data.waivers.length ) {
						// Carry the server-issued signing credential into the flow;
						// without it a logged-out signer cannot record a signature.
						payload.sign_token = waiverSignToken( errData );
						renderWaiverFlow( errData.data.waivers, payload, form, submitBtn, feedback, null, null, function () {
							// The replay rebuilds its payload from formData, so the
							// form entries (#308) must ride on formData.
							formData.waiver_entries = payload.waiver_entries;
							bookWithPackage( formData, clientPackageId, form, submitBtn, feedback );
						}, waiverRefusals( errData ) );
						return;
					}
				}

				if ( ! result.ok ) {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
					return;
				}
				var status = result.body.status;
				if ( status === 'confirmed' || status === 'waitlisted' ) {
					handleBookingSuccess( result.body, formData, form, submitBtn, feedback );
				} else {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
				}
			} )
			.catch( function () {
				showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	function purchaseAndBook( formData, packageId, paymentMethodId, stripe, form, submitBtn, feedback ) {
		fetch( getConfig( 'restUrl', '' ) + 'packages/purchase-and-book', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getConfig( 'nonce', '' )
			},
			body: JSON.stringify( Object.assign( {}, formData, {
				package_id: packageId,
				payment_method_id: paymentMethodId
			} ) )
		} )
			.then( parseResponse )
			.then( function ( result ) {
				// Waiver required — the purchase-and-book gate fires BEFORE the
				// charge, so the PaymentMethod is still unconsumed: render the
				// signing UI, then replay the purchase with the same token.
				if ( ! result.ok && result.status === 403 ) {
					var errData = result.body;
					if ( errData && errData.code === 'gg_waiver_required' && errData.data && errData.data.waivers && errData.data.waivers.length ) {
						// Carry the server-issued signing credential into the flow;
						// without it a logged-out signer cannot record a signature.
						formData.sign_token = waiverSignToken( errData );
						renderWaiverFlow( errData.data.waivers, formData, form, submitBtn, feedback, stripe, null, function () {
							purchaseAndBook( formData, packageId, paymentMethodId, stripe, form, submitBtn, feedback );
						}, waiverRefusals( errData ) );
						return;
					}
				}

				if ( ! result.ok ) {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
					return;
				}

				if ( result.body.status === 'requires_action' ) {
					stripe.handleCardAction( result.body.client_secret )
						.then( function ( actionResult ) {
							if ( actionResult.error ) {
								showInlineError( feedback, actionResult.error.message || getConfig( 'i18n', {} ).genericError );
								setSubmitting( submitBtn, false );
								return;
							}
							// Retry with confirmed payment intent.
							confirmPurchaseAndBook( formData, result.body.package_id, actionResult.paymentIntent.id, form, submitBtn, feedback );
						} )
						.catch( function () {
							// JS-state audit F2: a rejected 3DS promise (network
							// drop mid-challenge) left the form spinning.
							showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Payment confirmation was interrupted. Please try again.' );
							setSubmitting( submitBtn, false );
						} );
					return;
				}

				// 'package_only' (1.219.0): the pack was bought and kept, only
				// the seat was refused — a success with a warning, never a red
				// error (the card WAS charged, for a pack the buyer now owns).
				if ( result.body.status === 'confirmed' || result.body.status === 'waitlisted' || result.body.status === 'package_only' ) {
					handleBookingSuccess( result.body, formData, form, submitBtn, feedback );
				} else {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
				}
			} )
			.catch( function () {
				showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	/**
	 * Subscribe-and-book (1.147.0): POST /memberships/subscribe-and-book with
	 * the tokenised card. The server starts the subscription through the
	 * Memberships-page rail and books the seat once the first payment has
	 * cleared, answering in purchase-and-book's shape so handleBookingSuccess
	 * is shared. A `requires_action` answer carries the first invoice's client
	 * secret plus the pending client_package_id: confirm the card, then
	 * resubmit with that id (confirmSubscribeAndBook) — the server re-checks
	 * the payment with Stripe before it books.
	 */
	function subscribeAndBook( formData, packageId, paymentMethodId, stripe, form, submitBtn, feedback ) {
		fetch( getConfig( 'restUrl', '' ) + 'memberships/subscribe-and-book', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getConfig( 'nonce', '' )
			},
			body: JSON.stringify( Object.assign( {}, formData, {
				package_id: packageId,
				payment_method_id: paymentMethodId
			} ) )
		} )
			.then( parseResponse )
			.then( function ( result ) {
				// Waiver / intake gates fire BEFORE the subscription exists, so
				// the PaymentMethod is still unconsumed: render the step, then
				// replay with the same token.
				if ( ! result.ok && result.status === 403 ) {
					var errData = result.body;
					if ( errData && errData.code === 'gg_waiver_required' && errData.data && errData.data.waivers && errData.data.waivers.length ) {
						formData.sign_token = waiverSignToken( errData );
						renderWaiverFlow( errData.data.waivers, formData, form, submitBtn, feedback, stripe, null, function () {
							subscribeAndBook( formData, packageId, paymentMethodId, stripe, form, submitBtn, feedback );
						}, waiverRefusals( errData ) );
						return;
					}
					if ( errData && errData.code === 'gg_intake_required' ) {
						resetIntakeStep( form, feedback, errData );
						setSubmitting( submitBtn, false );
						return;
					}
				}

				if ( ! result.ok ) {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
					return;
				}

				if ( result.body.status === 'requires_action' ) {
					// The subscription's first invoice needs the card confirmed
					// (3DS). confirmCardPayment covers both the
					// requires_confirmation and requires_action states a
					// default_incomplete subscription can hand back.
					stripe.confirmCardPayment( result.body.client_secret, { payment_method: paymentMethodId } )
						.then( function ( actionResult ) {
							if ( actionResult.error ) {
								showInlineError( feedback, actionResult.error.message || getConfig( 'i18n', {} ).genericError );
								setSubmitting( submitBtn, false );
								return;
							}
							confirmSubscribeAndBook( formData, result.body.package_id, result.body.client_package_id, form, submitBtn, feedback );
						} )
						.catch( function () {
							showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Payment confirmation was interrupted. Please try again.' );
							setSubmitting( submitBtn, false );
						} );
					return;
				}

				handleSubscribeAndBookResult( result.body, formData, form, submitBtn, feedback );
			} )
			.catch( function () {
				showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	function confirmSubscribeAndBook( formData, packageId, clientPackageId, form, submitBtn, feedback ) {
		fetch( getConfig( 'restUrl', '' ) + 'memberships/subscribe-and-book', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getConfig( 'nonce', '' )
			},
			body: JSON.stringify( Object.assign( {}, formData, {
				package_id: packageId,
				client_package_id: clientPackageId
			} ) )
		} )
			.then( parseResponse )
			.then( function ( result ) {
				if ( ! result.ok ) {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
					return;
				}
				handleSubscribeAndBookResult( result.body, formData, form, submitBtn, feedback );
			} )
			.catch( function () {
				showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	function handleSubscribeAndBookResult( body, formData, form, submitBtn, feedback ) {
		if ( body.status === 'confirmed' || body.status === 'waitlisted' || body.status === 'pending_approval' ) {
			handleBookingSuccess( body, formData, form, submitBtn, feedback );
			return;
		}
		if ( body.status === 'pending' ) {
			// The membership exists but its first payment is still in flight
			// (ACH, or Stripe unreachable): no seat is taken on unsettled
			// money. Not an error — say what happened.
			showInlineError( feedback, body.message || getConfig( 'i18n', {} ).membershipPending || 'Your membership is being set up. Once the first payment settles you can book this class from the schedule.' );
			setSubmitting( submitBtn, false );
			return;
		}
		showInlineError( feedback, body.message || getConfig( 'i18n', {} ).genericError );
		setSubmitting( submitBtn, false );
	}

	function confirmPurchaseAndBook( formData, packageId, paymentIntentId, form, submitBtn, feedback ) {
		fetch( getConfig( 'restUrl', '' ) + 'packages/purchase-and-book', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getConfig( 'nonce', '' )
			},
			body: JSON.stringify( Object.assign( {}, formData, {
				package_id: packageId,
				payment_intent_id: paymentIntentId
			} ) )
		} )
			.then( parseResponse )
			.then( function ( result ) {
				// JS-state audit F6: after a successful 3DS the card HAS been
				// charged — 'waitlisted' (class filled during authentication)
				// and 'pending_approval' (approval-gated class) are non-failure
				// outcomes and must not render as a generic error. Matches the
				// pre-3DS branch of purchaseAndBook.
				// 'package_only' (1.219.0): pack kept, seat refused — see
				// purchaseAndBook.
				if ( result.ok && ( result.body.status === 'confirmed' || result.body.status === 'waitlisted' || result.body.status === 'pending_approval' || result.body.status === 'package_only' ) ) {
					handleBookingSuccess( result.body, formData, form, submitBtn, feedback );
				} else {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
				}
			} )
			.catch( function () {
				showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	/**
	 * Split payment (rule 85): studio-credit / gift-card balance covers part of
	 * the price and the card covers the remainder. Mirrors purchaseAndBook —
	 * tokenise the card, POST /bookings with payment_method='balance_and_card',
	 * handle 3DS via handleCardAction, then resubmit with the confirmed
	 * PaymentIntent id. The server charges the card BEFORE creating the booking
	 * and auto-refunds it if the booking can't be completed.
	 */
	function bookSplitPayment( formData, stripe, cardElement, form, submitBtn, feedback ) {
		stripe.createPaymentMethod( { type: 'card', card: cardElement } )
			.then( function ( result ) {
				if ( result.error ) {
					showInlineError( feedback, result.error.message || getConfig( 'i18n', {} ).cardError );
					setSubmitting( submitBtn, false );
					return;
				}
				var payload = Object.assign( {}, formData, {
					payment_method: 'balance_and_card',
					payment_method_id: result.paymentMethod.id
				} );
				postSplitBooking( payload, stripe, cardElement, form, submitBtn, feedback );
			} )
			.catch( function () {
				// JS-state audit F2: rejected tokenization → unstick the form.
				showInlineError( feedback, getConfig( 'i18n', {} ).cardError || 'Card error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	function postSplitBooking( payload, stripe, cardElement, form, submitBtn, feedback ) {
		fetch( getConfig( 'restUrl', '' ) + 'bookings', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getConfig( 'nonce', '' )
			},
			body: JSON.stringify( payload )
		} )
			.then( parseResponse )
			.then( function ( result ) {
				// Waiver required — the server charged then auto-refunded the
				// card. Render signing UI; the resubmit re-runs the split flow
				// with a fresh card token (the prior one was consumed).
				if ( ! result.ok && result.status === 403 ) {
					var errData = result.body;
					if ( errData && errData.code === 'gg_waiver_required' && errData.data && errData.data.waivers ) {
						// Carry the server-issued signing credential into the flow;
						// without it a logged-out signer cannot record a signature.
						payload.sign_token = waiverSignToken( errData );
						renderWaiverFlow( errData.data.waivers, payload, form, submitBtn, feedback, stripe, cardElement, null, waiverRefusals( errData ) );
						return;
					}
					if ( errData && errData.code === 'gg_intake_required' ) {
						resetIntakeStep( form, feedback, errData );
						setSubmitting( submitBtn, false );
						return;
					}
				}

				if ( ! result.ok ) {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
					return;
				}

				// 3DS/SCA — authenticate, then resubmit with the confirmed PI.
				if ( result.body.status === 'requires_action' ) {
					stripe.handleCardAction( result.body.client_secret )
						.then( function ( actionResult ) {
							if ( actionResult.error ) {
								showInlineError( feedback, actionResult.error.message || getConfig( 'i18n', {} ).genericError );
								setSubmitting( submitBtn, false );
								return;
							}
							var confirmPayload = Object.assign( {}, payload, {
								payment_intent_id: actionResult.paymentIntent.id
							} );
							delete confirmPayload.payment_method_id;
							postSplitBooking( confirmPayload, stripe, cardElement, form, submitBtn, feedback );
						} )
						.catch( function () {
							// JS-state audit F2: a rejected 3DS promise (network
							// drop mid-challenge) left the form spinning.
							showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Payment confirmation was interrupted. Please try again.' );
							setSubmitting( submitBtn, false );
						} );
					return;
				}

				if ( result.body.status === 'confirmed' || result.body.status === 'waitlisted' ) {
					handleBookingSuccess( result.body, payload, form, submitBtn, feedback );
				} else {
					showInlineError( feedback, ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError, result.body );
					setSubmitting( submitBtn, false );
				}
			} )
			.catch( function () {
				showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	/**
	 * Owned-credit backstop panel (rule 153). The server 409'd a card booking
	 * because the booked person already owns a covering pass. Choices:
	 *   - logged-in viewer: book with the pass directly (no card), per credit;
	 *   - guest whose email owns the pass: log in first (resume-intent brings
	 *     them back to this booking), since spending a pass requires an account;
	 *   - either: proceed with the card anyway (acknowledge_card=1 resubmit).
	 * Mirrors renderWaiverFlow's hide-form / panel / restore shape.
	 */
	function renderOwnedCreditPrompt( data, payload, form, submitBtn, feedback, stripe, cardElement ) {
		var i18n    = getConfig( 'i18n', {} );
		var credits = data.credits || [];

		var formEl = document.getElementById( 'gg-booking-booking-form' ) || form;
		if ( formEl ) {
			formEl.style.display = 'none';
		}
		setSubmitting( submitBtn, false );

		var container = formEl ? formEl.parentNode : document.body;
		var existing  = document.getElementById( 'gg-booking-owned-credit-prompt' );
		if ( existing ) {
			existing.parentNode.removeChild( existing );
		}

		var panel = document.createElement( 'div' );
		panel.id  = 'gg-booking-owned-credit-prompt';
		panel.className = 'gg-booking-notice gg-booking-notice--info gg-booking-owned-credit';

		var title = document.createElement( 'h3' );
		title.textContent = i18n.ownedCreditTitle || 'Good news — you already have credit for this class!';
		panel.appendChild( title );

		var list = document.createElement( 'ul' );
		credits.forEach( function ( c ) {
			var li = document.createElement( 'li' );
			li.textContent = c.title + ' — ' + ( c.sessions_remaining === null
				? ( i18n.unlimited || 'Unlimited' )
				: c.sessions_remaining + ' ' + ( i18n.sessionsLeft || 'left' ) );
			list.appendChild( li );
		} );
		panel.appendChild( list );

		function restoreForm() {
			panel.parentNode && panel.parentNode.removeChild( panel );
			if ( formEl ) {
				formEl.style.display = '';
			}
		}

		var actions = document.createElement( 'div' );
		actions.className = 'gg-booking-owned-credit__actions';

		if ( data.login_required ) {
			var note = document.createElement( 'p' );
			note.textContent = i18n.ownedCreditLogin
				|| 'Log in to book with it — you’ll come straight back to this booking. Or pay by card if you prefer.';
			panel.appendChild( note );

			var loginBtn = document.createElement( 'button' );
			loginBtn.type = 'button';
			loginBtn.className = 'gg-booking-btn gg-booking-btn--primary';
			loginBtn.textContent = i18n.ownedCreditUseLogin || 'Log In & Use My Credit';
			loginBtn.addEventListener( 'click', function () {
				stashResumeIntent( { kind: 'booking', sessionId: payload.session_id } );
				if ( ! promptLogin() ) {
					restoreForm();
					showInlineError( feedback, i18n.genericError || 'Could not open the login form.' );
				}
			} );
			actions.appendChild( loginBtn );
		} else {
			credits.forEach( function ( c ) {
				var useBtn = document.createElement( 'button' );
				useBtn.type = 'button';
				useBtn.className = 'gg-booking-btn gg-booking-btn--primary';
				useBtn.textContent = ( i18n.ownedCreditUse || 'Use' ) + ' ' + c.title;
				useBtn.addEventListener( 'click', function () {
					restoreForm();
					setSubmitting( submitBtn, true );
					bookWithPackage( payload, c.client_package_id, form, submitBtn, feedback );
				} );
				actions.appendChild( useBtn );
			} );
		}

		var payBtn = document.createElement( 'button' );
		payBtn.type = 'button';
		payBtn.className = 'gg-booking-btn gg-booking-btn--secondary';
		payBtn.textContent = i18n.ownedCreditPayCard || 'Pay by Card Instead';
		payBtn.addEventListener( 'click', function () {
			restoreForm();
			setSubmitting( submitBtn, true );
			var ackPayload = Object.assign( {}, payload );
			ackPayload.acknowledge_card = 1;
			postBooking( ackPayload, form, submitBtn, feedback, stripe, cardElement );
		} );
		actions.appendChild( payBtn );

		panel.appendChild( actions );
		container.appendChild( panel );
	}

	// --- Pre-booking intake (docs/intake-forms-spec.md §4.4) -----------------
	// The widget pre-renders the subject's intake form in a .gg-booking-intake
	// step; Forms announces every successful submission via the public
	// gg-forms:submitted document event. One delegated listener marks every
	// matching step complete and stores the entry uuid on the element, so the
	// submit path can read it fresh without state plumbing. Server-side
	// verification is authoritative (rule 138) — this is UX.
	document.addEventListener( 'gg-forms:submitted', function ( e ) {
		var d = e && e.detail ? e.detail : {};
		if ( ! d.formUuid || ! d.entryUuid ) { return; }
		document.querySelectorAll( '.gg-booking-intake[data-intake-form-uuid="' + String( d.formUuid ).replace( /"/g, '' ) + '"]' )
			.forEach( function ( el ) {
				el.setAttribute( 'data-intake-entry-uuid', String( d.entryUuid ) );
				el.classList.add( 'is-complete' );
				var status = el.querySelector( '.gg-booking-intake-status' );
				var wrap   = el.querySelector( '.gg-booking-intake-form' );
				if ( status ) { status.style.display = ''; }
				if ( wrap )   { wrap.style.display = 'none'; }
			} );
	} );

	/**
	 * Intake backstop: the server refused for a missing/invalid/consumed
	 * intake entry (stale render, replayed uuid). Re-open the step so the
	 * booker can (re-)submit, then book again.
	 */
	function resetIntakeStep( form, feedback, body ) {
		var el = form ? form.querySelector( '.gg-booking-intake' ) : null;
		showInlineError( feedback, ( body && body.message ) || 'Please answer the intake questions before booking.' );
		if ( ! el ) { return; }
		el.setAttribute( 'data-intake-entry-uuid', '' );
		el.classList.remove( 'is-complete' );
		var status = el.querySelector( '.gg-booking-intake-status' );
		var wrap   = el.querySelector( '.gg-booking-intake-form' );
		if ( status ) { status.style.display = 'none'; }
		if ( wrap )   { wrap.style.display = ''; }
		el.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	}

	function postBooking( payload, form, submitBtn, feedback, stripe, cardElement ) {
		// Track the booking id across the promise chain so the outer catch
		// can release the held seat if anything blows up after the server
		// created the row. If the fetch itself fails (network error before
		// the server saw the request) there's nothing to cancel, and the
		// server-side sweeper will clean up any stuck 'pending' booking
		// within 15 minutes as a backstop.
		var createdBookingId = null;

		fetch( getConfig( 'restUrl', '' ) + 'bookings', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getConfig( 'nonce', '' )
			},
			body: JSON.stringify( payload )
		} )
			.then( parseResponse )
			.then( function ( result ) {
				if ( result.body && result.body.booking_id ) {
					// Prefer the uuid handle: the unauthenticated
					// payment-failure cleanup endpoint no longer accepts
					// enumerable numeric ids (audit D5-1) — the uuid is this
					// browser's proof it created the booking.
					createdBookingId = result.body.booking_uuid || result.body.booking_id;
				}

				// Waiver required — render inline signing UI.
				if ( ! result.ok && result.status === 403 ) {
					var errData = result.body;
					if ( errData && errData.code === 'gg_waiver_required' && errData.data && errData.data.waivers ) {
						// Carry the server-issued signing credential into the flow;
						// without it a logged-out signer cannot record a signature.
						payload.sign_token = waiverSignToken( errData );
						renderWaiverFlow( errData.data.waivers, payload, form, submitBtn, feedback, stripe, cardElement, null, waiverRefusals( errData ) );
						return;
					}
					if ( errData && errData.code === 'gg_intake_required' ) {
						resetIntakeStep( form, feedback, errData );
						setSubmitting( submitBtn, false );
						return;
					}
				}

				// Owned-credit backstop (rule 153): the server spotted that the
				// booked person already owns a pass covering this class and
				// refused to silently charge the card. Offer use-it / log-in /
				// pay-anyway instead of surfacing a raw error.
				if ( ! result.ok && result.status === 409
					&& result.body && result.body.code === 'gg_owned_credit_available'
					&& result.body.data && result.body.data.credits && result.body.data.credits.length ) {
					renderOwnedCreditPrompt( result.body.data, payload, form, submitBtn, feedback, stripe, cardElement );
					return;
				}

				if ( ! result.ok ) {
					// Lapsed session / nonce → the pass arrived unowned; recover
					// with a login prompt, then reopen this session's booking so
					// the pass applies once they're signed back in.
					if ( handledAsLoginRequired( result, { kind: 'booking', sessionId: payload.session_id } ) ) {
						setSubmitting( submitBtn, false );
						return;
					}
					var msg = ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError;
					showInlineError( feedback, msg, result.body );
					setSubmitting( submitBtn, false );
					return;
				}

				var status = result.body.status;

				// If Stripe payment requires confirmation, confirm before showing success.
				if ( result.body.client_secret && stripe ) {
					stripe.confirmCardPayment( result.body.client_secret, {
						payment_method: { card: cardElement }
					} )
						.then( function ( confirmResult ) {
							if ( confirmResult.error ) {
								// Cancel the held booking to release the seat immediately.
								cancelBookingOnPaymentFailure( createdBookingId );
								showInlineError( feedback, confirmResult.error.message || getConfig( 'i18n', {} ).genericError );
								setSubmitting( submitBtn, false );
								return;
							}
							handleBookingSuccess( result.body, payload, form, submitBtn, feedback );
						} )
						.catch( function () {
							// confirmCardPayment itself threw — release the seat.
							cancelBookingOnPaymentFailure( createdBookingId );
							showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
							setSubmitting( submitBtn, false );
						} );
					return;
				}

				if ( status === 'confirmed' || status === 'waitlisted' || status === 'pending_approval' ) {
					handleBookingSuccess( result.body, payload, form, submitBtn, feedback );
					return;
				}

				// Unexpected status — treat as error.
				var fallbackMsg = ( result.body && result.body.message ) || getConfig( 'i18n', {} ).genericError;
				showInlineError( feedback, fallbackMsg );
				setSubmitting( submitBtn, false );
			} )
			.catch( function ( err ) {
				if ( window.console && console.error ) {
					console.error( 'Booking error:', err );
				}
				// If we learned a booking_id before this threw, try to release
				// the seat. If we didn't, the sweeper will clean up.
				if ( createdBookingId ) {
					cancelBookingOnPaymentFailure( createdBookingId );
				}
				showInlineError( feedback, getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.' );
				setSubmitting( submitBtn, false );
			} );
	}

	// -----------------------------------------------------------------------
	// Alt payment methods — Venmo / Zelle / Other (docs/alt-payment-methods-spec.md)
	// -----------------------------------------------------------------------

	/**
	 * The alt method chosen on the form ('venmo' | 'zelle' | 'other'), or ''
	 * for Card / Pay in person or when the choice is hidden.
	 */
	function selectedAltMethod( form ) {
		var altPay = document.getElementById( 'gg-booking-alt-pay' );
		if ( ! altPay || altPay.style.display === 'none' ) {
			return '';
		}
		var scope   = form && form.querySelector ? form : document;
		var checked = scope.querySelector( 'input[name="gg_alt_method"]:checked' );
		return checked && /^(venmo|zelle|other|in_person)$/.test( checked.value ) ? checked.value : '';
	}

	/** Venmo / Zelle / Other send money ahead; Pay in person does not. */
	function isRemoteAltPayment( info ) {
		return !! ( info && /^(venmo|zelle|other)$/.test( String( info.method || '' ) ) );
	}

	/** "You're booked — $40.00 due when you arrive." (Pay in person). */
	function inPersonMessage( info ) {
		var i18n = getConfig( 'i18n', {} );
		return String( i18n.altPayInPerson || 'You\u2019re booked \u2014 %s due when you arrive.' )
			.replace( '%s', String( info.amount_formatted || info.amount || '' ) );
	}

	/** Touch-first device → a tap-to-open button beats a QR code. */
	function isTouchDevice() {
		return !! ( window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches );
	}

	/** Only ever link out to https. The server builds these; this is belt and braces. */
	function safeHttpsUrl( url ) {
		return typeof url === 'string' && /^https:\/\//i.test( url ) ? url : '';
	}

	function altPayText( tag, className, text ) {
		var el = document.createElement( tag );
		if ( className ) {
			el.className = className;
		}
		el.textContent = text;
		return el;
	}

	/** A label / value row with a Copy button (Zelle has no link to prefill). */
	function altPayCopyRow( label, value ) {
		var i18n = getConfig( 'i18n', {} );
		var row  = document.createElement( 'div' );
		row.className = 'gg-booking-alt-pay-panel__row';
		row.appendChild( altPayText( 'span', 'gg-booking-alt-pay-panel__label', label ) );
		row.appendChild( altPayText( 'strong', 'gg-booking-alt-pay-panel__value', value ) );

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			var btn = altPayText( 'button', 'gg-booking-btn gg-booking-btn--secondary gg-booking-btn--sm gg-booking-alt-pay-panel__copy', i18n.altPayCopy || 'Copy' );
			btn.type = 'button';
			btn.addEventListener( 'click', function () {
				navigator.clipboard.writeText( value ).then( function () {
					btn.textContent = i18n.altPayCopied || 'Copied';
					setTimeout( function () {
						btn.textContent = i18n.altPayCopy || 'Copy';
					}, 1500 );
				} ).catch( function () {} );
			} );
			row.appendChild( btn );
		}
		return row;
	}

	/**
	 * A QR code of `url`, drawn locally with the vendored qrcode.js (no data
	 * leaves the site). Null when the library isn't on the page.
	 */
	function altPayQr( url ) {
		if ( typeof window.qrcode !== 'function' || ! url ) {
			return null;
		}
		try {
			var qr = window.qrcode( 0, 'M' );
			qr.addData( url );
			qr.make();
			var box = document.createElement( 'div' );
			box.className = 'gg-booking-alt-pay-panel__qr';
			// The SVG comes from the library, built from an https URL the server made.
			box.innerHTML = qr.createSvgTag( { cellSize: 4, margin: 2, scalable: true } );
			return box;
		} catch ( e ) {
			return null;
		}
	}

	function fillMethodName( template, value ) {
		return String( template || '' ).replace( '%s', value );
	}

	/**
	 * Renders "send your payment" under the success message.
	 *
	 * @param {Object}      info    body.alt_payment from POST /bookings.
	 * @param {HTMLElement} anchor  Success element; the panel follows it.
	 * @param {string}      heading Member name (multi-member), or ''.
	 */
	function renderAltPayPanel( info, anchor, heading ) {
		if ( ! isRemoteAltPayment( info ) ) {
			return;
		}
		var i18n  = getConfig( 'i18n', {} );
		var panel = document.createElement( 'div' );
		panel.className = 'gg-booking-alt-pay-panel gg-booking-alt-pay-panel--' + String( info.method ).replace( /[^a-z]/g, '' );

		var title = i18n.altPayTitle || 'One more step: send your payment';
		panel.appendChild( altPayText( 'h3', 'gg-booking-alt-pay-panel__title', heading ? heading + ' — ' + title : title ) );
		panel.appendChild( altPayText( 'p', 'gg-booking-alt-pay-panel__intro', i18n.altPayIntro || 'Your spot is held. Please pay now so we can confirm it.' ) );

		panel.appendChild( altPayCopyRow( i18n.altPayAmount || 'Amount', String( info.amount_formatted || info.amount || '' ) ) );
		if ( info.recipient ) {
			panel.appendChild( altPayCopyRow( i18n.altPayTo || 'Send to', String( info.recipient ) ) );
		}
		if ( info.note ) {
			panel.appendChild( altPayCopyRow( i18n.altPayNote || 'Include this note', String( info.note ) ) );
		}
		if ( info.instructions ) {
			panel.appendChild( altPayText( 'p', 'gg-booking-alt-pay-panel__instructions', String( info.instructions ) ) );
		}

		var label = String( info.label || '' );
		var link  = safeHttpsUrl( info.link );
		if ( link ) {
			var openBtn = altPayText( 'a', 'gg-booking-btn gg-booking-btn--primary gg-booking-alt-pay-panel__open', fillMethodName( i18n.altPayOpen || 'Open %s', label ) );
			openBtn.href   = link;
			openBtn.target = '_blank';
			openBtn.rel    = 'noopener';

			var qrBox = isTouchDevice() ? null : altPayQr( link );
			if ( qrBox ) {
				// Desktop: the phone does the paying — scan to open the app
				// prefilled; the link stays available as a fallback.
				panel.appendChild( altPayText( 'p', 'gg-booking-alt-pay-panel__scan', fillMethodName( i18n.altPayScan || 'Scan with your phone camera to pay with %s', label ) ) );
				panel.appendChild( qrBox );
				var fallback = altPayText( 'a', 'gg-booking-alt-pay-panel__fallback', i18n.altPayOrLink || 'Or open the payment page on this device' );
				fallback.href   = link;
				fallback.target = '_blank';
				fallback.rel    = 'noopener';
				panel.appendChild( fallback );
			} else {
				panel.appendChild( openBtn );
			}
		} else if ( info.method === 'zelle' ) {
			panel.appendChild( altPayText( 'p', 'gg-booking-alt-pay-panel__how', i18n.altPayZelleHow || 'Open your banking app, choose Zelle, and send the amount above.' ) );
		}

		var qrImage = safeHttpsUrl( info.qr_image_url );
		if ( qrImage ) {
			var img = document.createElement( 'img' );
			img.className = 'gg-booking-alt-pay-panel__qr-image';
			img.src = qrImage;
			img.alt = '';
			panel.appendChild( img );
			panel.appendChild( altPayText( 'p', 'gg-booking-alt-pay-panel__qr-caption', i18n.altPayZelleQr || 'Scan in your banking app. It fills in who to pay — enter the amount yourself.' ) );
		}

		// In a modal the host no longer auto-closes (holdOpen) — give the
		// booker a way out once they've paid.
		if ( anchor && anchor.closest && anchor.closest( '.gg-modal' ) && ! document.querySelector( '.gg-booking-alt-pay-panel__done' ) ) {
			var done = altPayText( 'button', 'gg-booking-btn gg-booking-btn--secondary gg-booking-alt-pay-panel__done', i18n.altPayDone || 'Done' );
			done.type = 'button';
			done.addEventListener( 'click', function () {
				if ( window.GGModal && window.GGModal.close ) {
					window.GGModal.close();
				}
			} );
			panel.appendChild( done );
		}

		var parent = anchor && anchor.parentNode ? anchor.parentNode : document.body;
		var after  = anchor ? anchor.nextSibling : null;
		// Keep panels in booking order: insert after any panel already placed.
		while ( after && after.classList && after.classList.contains( 'gg-booking-alt-pay-panel' ) ) {
			after = after.nextSibling;
		}
		parent.insertBefore( panel, after );
	}

	function handleBookingSuccess( body, payload, form, submitBtn, feedback ) {
		// Hide the form.
		var formEl = document.getElementById( 'gg-booking-booking-form' ) || form;
		if ( formEl ) {
			formEl.style.display = 'none';
		}

		// When booking happened inside the modal (Modal Arc), the modal host
		// drives the next step — it shows the success state, then closes and
		// refreshes the schedule on gg:booking:confirmed. Suppress the page
		// redirect so we don't navigate away from the schedule.
		var inModal = !! ( formEl && formEl.closest && formEl.closest( '.gg-modal' ) );

		// Resolve redirect target first so the success copy can mention it.
		// Priority: widget redirect_url → global my_account_page_url → no redirect.
		var redirectInput = form.querySelector( 'input[name="redirect_url"]' );
		var redirectUrl   = ( ! inModal && redirectInput && redirectInput.value )
			? redirectInput.value
			: ( inModal ? '' : ( getConfig( 'myAccountUrl', '' ) || '' ) );

		// Show success message.
		var successEl   = document.getElementById( 'gg-booking-success' );
		var i18n        = getConfig( 'i18n', {} );
		var packageOnly = body.status === 'package_only';
		var successMessage;
		if ( packageOnly ) {
			// 1.219.0: the pack was bought and kept; only the seat was
			// refused. The server's message says both halves ("Your 8-Class
			// Pack is ready … We couldn't book this class: … "). Shown as a
			// warning, and held on screen (no redirect, no modal auto-close)
			// so it is read.
			successMessage = body.message || i18n.packageOnly ||
				'Your pack is ready, but we couldn\'t book this class. Use your pack to book another class anytime.';
			redirectUrl = '';
		} else if ( body.status === 'waitlisted' ) {
			successMessage = i18n.waitlistAdded ||
				"You've been added to the waitlist. We'll notify you if a spot opens up.";
			if ( redirectUrl ) {
				successMessage += ' ' + ( i18n.redirectingToAccount ||
					'Taking you to your account page…' );
			}
		} else if ( body.status === 'pending_approval' ) {
			// Approval honesty (audit D1 F6): the seat is held and any payment
			// settled, but the studio still confirms it — say so instead of
			// "confirmed" (server message carries the same copy).
			successMessage = body.message || i18n.pendingApproval ||
				"Booking received — this class requires studio approval. You'll get an email as soon as it's reviewed.";
		} else {
			successMessage =
				( feedback && feedback.getAttribute( 'data-success-message' ) ) ||
				i18n.success ||
				'Your booking is confirmed! Check your email for details.';
		}
		if ( successEl ) {
			successEl.style.display = 'block';
			successEl.textContent = successMessage;
			if ( packageOnly ) {
				successEl.classList.remove( 'gg-booking-notice--success' );
				successEl.classList.add( 'gg-booking-notice--warning' );
			}
		}
		setSubmitting( submitBtn, false );

		// Alt payment methods: the booker still has to send the money, so the
		// success state becomes a pay panel — the modal stays open and the page
		// does not redirect away from it.
		var hasAltPayment = isRemoteAltPayment( body.alt_payment );
		if ( hasAltPayment ) {
			renderAltPayPanel( body.alt_payment, successEl, '' );
			redirectUrl = '';
		} else if ( body.alt_payment && body.alt_payment.method === 'in_person' && successEl && body.status === 'confirmed' ) {
			// Pay in person: no panel, link or QR — just what's owed.
			successEl.textContent = inPersonMessage( body.alt_payment );
		}

		// Notify other widgets.
		document.dispatchEvent(
			new CustomEvent( 'gg:booking:confirmed', {
				detail: {
					bookingId: body.booking_id,
					sessionId: payload.session_id,
					holdOpen:  hasAltPayment || packageOnly
				}
			} )
		);

		if ( redirectUrl ) {
			setTimeout( function () {
				window.location.href = redirectUrl;
			}, 2500 );
		}
	}

	// -----------------------------------------------------------------------
	// Waiver signing flow
	// -----------------------------------------------------------------------

	/**
	 * Renders the shared step-through signing UI into a container: each waiver
	 * shows title + content + agree checkbox + Sign & Continue, the signature
	 * POSTs via signWaiver(), and the next waiver follows. onAllSigned() fires
	 * after the last one is done. Also used by the enrollment IIFE (via
	 * window.GGWaiverSigning) and the multi-member flow — signCtx carries the
	 * signer context instead of a booking payload:
	 *   bookForClientId — managed household member to sign for (0 = self)
	 *   signToken — server-issued credential authorising a logged-out signature
	 *   memberLabel — optional name suffixed to the waiver title so a parent
	 *                 signing for several people can tell whose turn it is
	 *   waiverEntries — (#308) caller-owned array; a form waiver's entry is
	 *                 pushed here and the caller's replay sends it as
	 *                 `waiver_entries`. Kept across replays: it is the loop
	 *                 guard's memory of what was already sent.
	 *   entryRefusals — (#308) the 403's data.entry_refusals, {waiverId: code}
	 *   email       — (#308) the guest's typed email (localStorage reuse)
	 *   onBack      — (#308) leave the flow without losing the checkout
	 */
	function renderWaiverSigningInto( flowEl, waivers, signCtx, onAllSigned ) {
		signCtx = signCtx || {};

		// signWaiver() only forwards this for logged-out signers (guest
		// checkout); harmless otherwise.
		var signPayload = {
			sign_token: signCtx.signToken || ''
		};

		// A form waiver (w.form_backed — the waiver delegates to a Gather Grove
		// Forms form) is completed as a form, never by ticking a box here: its
		// `content` is an introduction, not the agreement (#307). Since #308
		// the form is a STEP of this same flow — fetched, filled in place, and
		// the booking carries on when it is submitted.
		var queue     = ( waivers || [] ).filter( function ( w ) { return w && w.id; } );
		var entries   = signCtx.waiverEntries || [];
		var formStep  = window.GGWaiverFormStep;
		var i18n      = getConfig( 'i18n', {} );
		var activeStep = null;

		function leave() {
			if ( activeStep ) {
				activeStep.destroy();
				activeStep = null;
			}
			// A Back starts the next attempt clean; anything the server
			// accepted is already a signature, and a guest's entry is still
			// remembered for reuse.
			entries.length = 0;
			if ( typeof signCtx.onBack === 'function' ) {
				signCtx.onBack();
			}
		}

		function showStopped( message ) {
			flowEl.innerHTML = '';
			var msgEl = document.createElement( 'p' );
			msgEl.className   = 'gg-booking-waiver-form-stopped';
			msgEl.setAttribute( 'role', 'alert' );
			msgEl.textContent = message;
			var backBtn = document.createElement( 'button' );
			backBtn.type        = 'button';
			backBtn.className   = 'gg-booking-btn gg-booking-btn--secondary gg-booking-waiver-form-back';
			backBtn.textContent = i18n.waiverFormBack || 'Back';
			backBtn.addEventListener( 'click', leave );
			flowEl.appendChild( msgEl );
			flowEl.appendChild( backBtn );
			backBtn.focus();
		}

		function showFormWaiver( waiver ) {
			if ( ! formStep ) {
				showStopped( i18n.waiverFormUnavailable || 'This class needs a waiver we can\u2019t show right now. Please contact the studio.' );
				return;
			}

			var isLoggedIn = !! getConfig( 'isLoggedIn', false );
			var decision   = formStep.plan( waiver, entries, { email: signCtx.email || '', isLoggedIn: isLoggedIn } );

			if ( decision.action === 'reused' ) {
				showNextWaiver();
				return;
			}
			if ( decision.action === 'refused' ) {
				// Loop guard: the entry we just sent was refused. Never show
				// the form again automatically — say why, and offer Back.
				showStopped( formStep.refusalMessage( ( signCtx.entryRefusals || {} )[ waiver.id ], i18n ) );
				return;
			}

			activeStep = formStep.render( flowEl, {
				waiver:          waiver,
				restUrl:         getConfig( 'restUrl', '' ),
				nonce:           getConfig( 'nonce', '' ),
				bookForClientId: signCtx.bookForClientId || 0,
				memberLabel:     signCtx.memberLabel || '',
				email:           isLoggedIn ? '' : ( signCtx.email || '' ),
				i18n:            i18n,
				onBack:          leave,
				onSubmitted:     function ( entryUuid ) {
					activeStep = null;
					entries.push( { waiver_id: Number( waiver.id ), entry_uuid: entryUuid, source: 'fresh' } );
					if ( ! isLoggedIn && signCtx.email ) {
						formStep.remember( waiver.id, waiver.form_uuid || '', entryUuid, signCtx.email );
					}
					showNextWaiver();
				}
			} );
		}

		function showNextWaiver() {
			if ( queue.length === 0 ) {
				onAllSigned( entries );
				return;
			}

			var waiver = queue.shift();
			if ( waiver.form_backed ) {
				showFormWaiver( waiver );
				return;
			}
			flowEl.innerHTML = '';

			var titleEl   = document.createElement( 'h3' );
			titleEl.className = 'gg-booking-waiver-title';
			titleEl.textContent = waiver.title + ( signCtx.memberLabel ? ' — ' + signCtx.memberLabel : '' );

			var contentEl = document.createElement( 'div' );
			contentEl.className = 'gg-booking-waiver-content';
			contentEl.innerHTML = waiver.content;

			var checkboxWrap = document.createElement( 'label' );
			checkboxWrap.className = 'gg-booking-waiver-agree-label';

			var checkbox = document.createElement( 'input' );
			checkbox.type      = 'checkbox';
			checkbox.id        = 'gg-booking-waiver-agree-' + waiver.id;
			checkbox.className = 'gg-booking-waiver-agree-checkbox';

			var checkboxText = document.createTextNode(
				' ' + ( getConfig( 'i18n', {} ).waiverAgree || 'I have read and agree to this waiver.' )
			);
			checkboxWrap.appendChild( checkbox );
			checkboxWrap.appendChild( checkboxText );

			var agreeBtn = document.createElement( 'button' );
			agreeBtn.type      = 'button';
			agreeBtn.className = 'gg-booking-btn gg-booking-btn--primary gg-booking-waiver-sign-btn';
			agreeBtn.textContent = getConfig( 'i18n', {} ).waiverSign || 'Sign & Continue';
			agreeBtn.disabled  = true;

			checkbox.addEventListener( 'change', function () {
				agreeBtn.disabled = ! checkbox.checked;
			} );

			var waiverFeedback = document.createElement( 'div' );
			waiverFeedback.className = 'gg-booking-field-feedback';

			agreeBtn.addEventListener( 'click', function () {
				agreeBtn.disabled    = true;
				agreeBtn.textContent = getConfig( 'i18n', {} ).signing || 'Signing\u2026';
				waiverFeedback.textContent = '';

				signWaiver( waiver.id, waiver.version, signCtx.bookForClientId || 0, signPayload )
					.then( function ( result ) {
						if ( result.ok ) {
							showNextWaiver();
						} else {
							agreeBtn.disabled    = false;
							agreeBtn.textContent = getConfig( 'i18n', {} ).waiverSign || 'Sign & Continue';
							waiverFeedback.textContent =
								( result.body && result.body.message ) ||
								( getConfig( 'i18n', {} ).genericError || 'Something went wrong. Please try again.' );
						}
					} )
					.catch( function () {
						agreeBtn.disabled    = false;
						agreeBtn.textContent = getConfig( 'i18n', {} ).waiverSign || 'Sign & Continue';
						waiverFeedback.textContent = getConfig( 'i18n', {} ).genericError || 'Connection error. Please try again.';
					} );
			} );

			flowEl.appendChild( titleEl );
			flowEl.appendChild( contentEl );
			flowEl.appendChild( checkboxWrap );
			flowEl.appendChild( waiverFeedback );
			flowEl.appendChild( agreeBtn );
		}

		showNextWaiver();
	}

	// Shared with the enrollment IIFE (rule 81 keeps the IIFEs self-contained;
	// the signing UI is identical, so it's exposed the way GGHousehold is).
	//
	// The token reader travels WITH it. Exposing the renderer alone left the
	// enrollment IIFE calling a waiverSignToken() that does not exist in its
	// scope, so the moment a course buyer needed to sign, evaluating the
	// arguments threw a ReferenceError before the renderer ever ran: the form
	// was already hidden, the signing panel came up empty, and the .catch()
	// blamed the network. A guest signature cannot be recorded without this
	// token, so the two are one export, not two.
	window.GGWaiverSigning   = renderWaiverSigningInto;
	window.GGWaiverSignToken = waiverSignToken;
	window.GGWaiverRefusals  = waiverRefusals;

	/**
	 * Renders inline waiver signing UI inside the booking form container.
	 * Waivers are shown one at a time; after all are signed the booking is
	 * automatically re-submitted — via `resubmit` when the caller's flow needs
	 * replaying (package credit, purchase-and-book), else through the standard
	 * drop-in dispatch.
	 */
	function renderWaiverFlow( waivers, payload, form, submitBtn, feedback, stripe, cardElement, resubmit, refusals ) {
		var formEl = document.getElementById( 'gg-booking-booking-form' ) || form;
		if ( formEl ) {
			formEl.style.display = 'none';
		}

		var container = formEl ? formEl.parentNode : document.body;
		var existing  = document.getElementById( 'gg-booking-waiver-flow' );
		if ( existing ) {
			existing.parentNode.removeChild( existing );
		}

		var flowEl = document.createElement( 'div' );
		flowEl.id  = 'gg-booking-waiver-flow';
		container.appendChild( flowEl );

		// #308: the replay carries the form entries captured in the flow. They
		// stay on the payload so a second 403 (a refused entry) finds what was
		// already sent — the loop guard's memory.
		var entries = payload.waiver_entries || [];

		renderWaiverSigningInto( flowEl, waivers, {
			bookForClientId: payload.book_for_client_id || 0,
			signToken:       payload.sign_token || '',
			waiverEntries:   entries,
			entryRefusals:   refusals || {},
			email:           payload.guest_email || '',
			onBack:          function () {
				// Back to the checkout, nothing lost: the gate refused BEFORE
				// any seat or charge, and the form fields are untouched.
				delete payload.waiver_entries;
				flowEl.parentNode && flowEl.parentNode.removeChild( flowEl );
				if ( formEl ) {
					formEl.style.display = '';
				}
				setSubmitting( submitBtn, false );
			}
		}, function () {
			if ( entries.length ) {
				payload.waiver_entries = entries;
			} else {
				delete payload.waiver_entries;
			}
			flowEl.parentNode && flowEl.parentNode.removeChild( flowEl );
			if ( formEl ) {
				formEl.style.display = '';
			}
			setSubmitting( submitBtn, true );

			if ( resubmit ) {
				resubmit();
				return;
			}

			if ( payload.payment_method === 'balance_and_card' ) {
				// Split payment: re-run the synchronous charge-then-book flow
				// with a FRESH PaymentMethod — the prior token was consumed and
				// auto-refunded when the waiver gate tripped.
				var splitPayload = Object.assign( {}, payload );
				delete splitPayload.payment_method_id;
				delete splitPayload.payment_intent_id;
				bookSplitPayment( splitPayload, stripe, cardElement, form, submitBtn, feedback );
			} else {
				postBooking( payload, form, submitBtn, feedback, stripe || null, cardElement || null );
			}
		} );
	}

	/**
	 * Pulls the guest signing credential out of a gg_waiver_required body.
	 *
	 * The server mints it alongside the gate refusal and it is the ONLY thing
	 * that authorises a logged-out signature — an email address is not identity.
	 * Booking/enrollment/package gates nest it under data.data; the appointment
	 * gate flattens its payload one level, so accept both shapes.
	 */
	function waiverSignToken( body ) {
		var d = ( body && body.data ) || {};
		return ( d.data && d.data.sign_token ) || d.sign_token || '';
	}

	/**
	 * `entry_refusals` off a gg_waiver_required body (#308): why a form entry
	 * the replay presented was not accepted, {waiverId: code}. Both nestings,
	 * like waiverSignToken().
	 */
	function waiverRefusals( body ) {
		var d = ( body && body.data ) || {};
		return ( d.data && d.data.entry_refusals ) || d.entry_refusals || {};
	}

	/**
	 * Signs a waiver via REST.
	 */
	function signWaiver( waiverId, version, bookForClientId, payload ) {
		// Family Accounts (Phase 1): when the booking is for a managed member, the
		// guardian signs on their behalf — forward book_for_client_id so the
		// signature records against the member (server re-checks can_manage).
		var body = { version: version };
		if ( bookForClientId && parseInt( bookForClientId, 10 ) > 0 ) {
			body.book_for_client_id = parseInt( bookForClientId, 10 );
		}
		// Guest checkout: the booker is not logged in, so the sign endpoint has
		// no WP session to authenticate. Forward the signing token the server
		// issued with the waiver gate — it carries the signer's identity under
		// an HMAC, so the server never has to take our word for who this is.
		if ( ! getConfig( 'isLoggedIn', false ) && payload && payload.sign_token ) {
			body.sign_token = payload.sign_token;
		}
		return fetch(
			getConfig( 'restUrl', '' ) + 'waivers/' + waiverId + '/sign',
			{
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': getConfig( 'nonce', '' )
				},
				body: JSON.stringify( body )
			}
		).then( parseResponse );
	}

	// -----------------------------------------------------------------------
	// Package Shop
	// -----------------------------------------------------------------------

	/**
	 * Approval-gated membership request flow (request first, pay on approval).
	 * Opens a no-charge GGModal form (optional note + phone); POSTs to
	 * /memberships/request. The studio approves/rejects and the buyer is emailed
	 * a link to complete the purchase — no card is collected here.
	 */
	function openMembershipRequest( btn ) {
		var packageId = btn.dataset.packageId;
		var title     = btn.dataset.title || '';
		var i18n      = getConfig( 'i18n', {} );

		if ( ! window.GGModal ) {
			// No modal host: the old path, sign in first (rule 148).
			if ( ! getConfig( 'isLoggedIn', false ) ) {
				promptLogin();
			}
			return;
		}

		// 1.283.0 — signed out, the request asks for a name and email and the
		// account is made behind the scenes. The pop-up used to show only the
		// sign-in form, and a visitor who missed its small "Sign up" link
		// could not ask at all. Signing in stays one tap away.
		var signedOut = ! getConfig( 'isLoggedIn', false );

		var wrap = document.createElement( 'div' );
		wrap.className = 'gg-booking-membership-request';

		var intro = document.createElement( 'p' );
		intro.className = 'gg-booking-membership-request__intro';
		intro.textContent = i18n.membershipRequestIntro || 'Request this membership. The studio will review it and email you — you won’t be charged until it’s approved.';
		wrap.appendChild( intro );

		// One labelled row per field, the shape every other GG modal form
		// uses (.gg-booking-form-row: block label, 4px under it, 12px between
		// rows; .gg-booking-input: full width). Labels used to wrap their
		// inputs inline, so on a phone each label sat flush on the field above
		// and every input took its own width.
		var fieldSeq = 0;
		function addField( labelText, control, modifier ) {
			fieldSeq++;
			var id  = 'gg-membership-request-' + modifier + '-' + packageId + '-' + fieldSeq;
			var row = document.createElement( 'div' );
			row.className = 'gg-booking-form-row gg-booking-membership-request__row';
			var label = document.createElement( 'label' );
			label.setAttribute( 'for', id );
			label.textContent = labelText;
			control.id = id;
			control.className = 'gg-booking-input gg-booking-membership-request__' + modifier;
			row.appendChild( label );
			row.appendChild( control );
			wrap.appendChild( row );
			return control;
		}

		var nameInput = null;
		var emailInput = null;
		var website = null;
		if ( signedOut ) {
			// A text link, not a <button>: themes restyle every button (caps,
			// border, shadow) and this is a way out, not the main action.
			var signInRow = document.createElement( 'p' );
			signInRow.className = 'gg-booking-membership-request__signin-row';
			var signIn = document.createElement( 'a' );
			signIn.href = '#';
			signIn.setAttribute( 'role', 'button' );
			signIn.className = 'gg-booking-membership-request__signin';
			signIn.textContent = i18n.membershipRequestSignIn || 'Already have an account? Sign in';
			signIn.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				if ( window.GGModal && window.GGModal.close ) {
					window.GGModal.close();
				}
				promptLogin();
			} );
			signInRow.appendChild( signIn );
			wrap.appendChild( signInRow );

			nameInput = document.createElement( 'input' );
			nameInput.type = 'text';
			nameInput.autocomplete = 'name';
			nameInput.required = true;
			addField( i18n.membershipRequestName || 'Your name', nameInput, 'name' );

			emailInput = document.createElement( 'input' );
			emailInput.type = 'email';
			emailInput.autocomplete = 'email';
			emailInput.required = true;
			addField( i18n.membershipRequestEmail || 'Email', emailInput, 'email' );

			// Honeypot: hidden from people and screen readers, filled by bots.
			website = document.createElement( 'input' );
			website.type = 'text';
			website.name = 'website';
			website.tabIndex = -1;
			website.autocomplete = 'off';
			website.setAttribute( 'aria-hidden', 'true' );
			website.style.cssText = 'position:absolute;left:-9999px;width:1px;height:1px;opacity:0;';
			wrap.appendChild( website );
		}

		var note = document.createElement( 'textarea' );
		note.rows = 3;
		addField( i18n.membershipRequestNote || 'Anything you’d like the studio to know? (optional)', note, 'note' );

		var phone = document.createElement( 'input' );
		phone.type = 'tel';
		phone.autocomplete = 'tel';
		addField( i18n.membershipRequestPhone || 'Phone number', phone, 'phone' );

		var feedback = document.createElement( 'div' );
		feedback.className = 'gg-booking-field-feedback';
		feedback.setAttribute( 'role', 'alert' );
		wrap.appendChild( feedback );

		var submit = document.createElement( 'button' );
		submit.type = 'button';
		submit.className = 'gg-booking-btn gg-booking-btn--primary gg-booking-btn--full';
		submit.textContent = i18n.membershipRequestSubmit || 'Submit request';
		wrap.appendChild( submit );

		submit.addEventListener( 'click', function () {
			feedback.textContent = '';
			feedback.className = 'gg-booking-field-feedback';

			if ( signedOut ) {
				var problem = '';
				if ( ! nameInput.value.trim() ) {
					problem = i18n.membershipRequestNeedName || 'Please enter your name.';
				} else if ( ! emailInput.value.trim() || ( emailInput.checkValidity && ! emailInput.checkValidity() ) ) {
					problem = i18n.membershipRequestNeedEmail || 'Please enter a valid email address.';
				} else if ( getConfig( 'requestPhoneRequired', false ) && ! phone.value.trim() ) {
					problem = i18n.membershipRequestNeedPhone || 'Please enter a phone number to continue.';
				}
				if ( problem ) {
					feedback.textContent = problem;
					feedback.className = 'gg-booking-field-feedback gg-booking-field-feedback--error';
					return;
				}
			}

			submit.disabled = true;
			var payload = {
				package_id: parseInt( packageId, 10 ),
				note: note.value || '',
				guest_phone: phone.value || ''
			};
			if ( signedOut ) {
				payload.name    = nameInput.value.trim();
				payload.email   = emailInput.value.trim();
				payload.website = website.value || '';
				payload.ts      = getConfig( 'guestStamp', '' );
			}

			fetch(
				getConfig( 'restUrl', '' ) + 'memberships/request',
				{
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': getConfig( 'nonce', '' )
					},
					body: JSON.stringify( payload )
				}
			).then( parseResponse ).then( function ( result ) {
				var status = ( result.body && result.body.status ) || '';
				if ( result.ok && ( status === 'requested' || status === 'exists' || status === 'duplicate' ) ) {
					wrap.innerHTML = '';
					var done = document.createElement( 'p' );
					done.className = 'gg-booking-membership-request__done';
					done.textContent = ( result.body && result.body.message ) || ( i18n.membershipRequestDone || 'Your request has been submitted.' );
					wrap.appendChild( done );
				} else {
					feedback.textContent = ( result.body && result.body.message ) || ( i18n.genericError || 'Something went wrong. Please try again.' );
					feedback.className = 'gg-booking-field-feedback gg-booking-field-feedback--error';
					submit.disabled = false;
				}
			} ).catch( function () {
				feedback.textContent = i18n.genericError || 'Connection error. Please try again.';
				feedback.className = 'gg-booking-field-feedback gg-booking-field-feedback--error';
				submit.disabled = false;
			} );
		} );

		window.GGModal.open( {
			title:   title || ( i18n.membershipRequestTitle || 'Request membership' ),
			width:   'narrow',
			content: wrap
		} );
	}

	/**
	 * Renders the "how would you like to pay?" choices into the package modal
	 * and records the selection on the modal's dataset.
	 *
	 * Reads the lists off the buy button (see PackageShopWidget::render_buy_button),
	 * so opening the modal needs no extra request. Both lists are empty unless
	 * the studio opted in AND there is a genuine choice to make, in which case
	 * the whole section stays hidden — nobody is asked to pick between one
	 * option and nothing.
	 *
	 * @param {HTMLElement} btn   The buy button that was clicked.
	 * @param {HTMLElement} modal The modal state holder.
	 */
	/**
	 * Renders the sliding-scale "choose your amount" field into the package
	 * modal and records the choice on the modal's dataset.
	 *
	 * Reads the band off the buy button's data-pwyw (see
	 * PackageShopWidget::render_buy_button) — empty for a fixed-price
	 * package, in which case the section stays hidden and any stale
	 * chosenAmount from a previous open is cleared. The browser input is
	 * clamped to the band as a courtesy; the server re-validates it
	 * authoritatively on subscribe.
	 *
	 * @param {HTMLElement} btn   The buy button that was clicked.
	 * @param {HTMLElement} modal The modal state holder.
	 */
	function renderPwywChoice( btn, modal ) {
		var section = document.getElementById( 'gg-booking-pwyw-section' );
		var input   = document.getElementById( 'gg-booking-package-pwyw-amount' );
		var hint    = document.getElementById( 'gg-booking-pwyw-band-hint' );
		var priceEl = document.getElementById( 'gg-booking-package-modal-price' );

		if ( ! section || ! input ) {
			return;
		}

		var pwyw = {};
		try {
			pwyw = JSON.parse( btn.dataset.pwyw || '{}' );
		} catch ( e ) {
			pwyw = {};
		}

		// Any package type: memberships resolve chosen_amount in subscribe()/
		// subscribe-for(), one-off packs in purchase()/purchase-for()
		// (PackagesController::resolve_sliding_amount on every path).
		if ( ! pwyw.band ) {
			section.style.display = 'none';
			modal.dataset.chosenAmount = '';
			modal.dataset.pwywBand = '';
			return;
		}

		// The card-visibility checks read this: a band's effective floor is
		// normally never below Stripe's $0.50 minimum, so a band-priced package
		// always charges something even when its headline price is 0 — EXCEPT
		// on a plan that accepts a true $0, where the member may well owe
		// nothing and must not be asked for a card to pay it.
		// The card SURFACE still mounts — the member may well type $500 — but
		// whether a payment method is REQUIRED is decided at submit from the
		// amount actually entered, not from the presence of a band.
		modal.dataset.pwywBand      = '1';
		modal.dataset.pwywAllowFree = pwyw.allowsFree ? '1' : '0';

		var initial = parseFloat( pwyw.suggested ) || parseFloat( pwyw.min ) || 0;
		var i18n    = getConfig( 'i18n', {} );

		// An approval-gated membership may carry a staff-agreed rate, which
		// deliberately never reaches the browser (it is the household's
		// private business — the server re-reads it at subscribe). Start the
		// field BLANK there: an untouched field sends nothing, and the server
		// then bills the agreed rate, falling back to the suggested amount
		// when none was recorded. Pre-filling the suggested amount here used
		// to SEND it too, silently overriding the agreed rate.
		//
		// 🚨 READ `holdsAgreed`, NOT `requiresApproval`. Those two look
		// interchangeable and are not: once staff APPROVE a request, the shop
		// card flips `requires_approval` to "0" so the button can read
		// "Complete Purchase". Keying off it therefore answered "no agreed
		// rate" for exactly the families who had just been given one — the
		// field pre-filled the suggested amount, record() sent it, and the
		// agreed figure lost to it in SlidingScale::amount_for(). PHP now
		// answers the real question on `data-holds-agreed`; the fallback
		// below keeps older cached markup behaving as it did.
		var holdsAgreed = 'membership' === btn.dataset.type
			&& ( undefined !== btn.dataset.holdsAgreed
				? '1' === btn.dataset.holdsAgreed
				: '1' === btn.dataset.requiresApproval );

		input.min   = pwyw.min || 0;
		if ( parseFloat( pwyw.max ) > 0 ) {
			input.max = pwyw.max;
		} else {
			input.removeAttribute( 'max' );
		}

		if ( holdsAgreed ) {
			input.value       = '';
			input.placeholder = initial > 0 ? initial.toFixed( 2 ) : '';
		} else {
			input.value = initial > 0 ? initial.toFixed( 2 ) : '';
			input.removeAttribute( 'placeholder' );
		}

		if ( hint ) {
			hint.textContent = ( i18n.pwywBandHint || 'Sliding scale: ' ) + pwyw.band
				+ ( holdsAgreed
					? ' ' + ( i18n.pwywAgreedHint || 'Leave blank to pay your agreed rate.' )
					: '' );
		}

		function record() {
			var chosen = parseFloat( input.value );
			modal.dataset.chosenAmount = ( ! isNaN( chosen ) && chosen > 0 ) ? String( chosen ) : '';
			// Mirror the choice into the header price so the modal always
			// names the number that will actually be charged.
			if ( priceEl && modal.dataset.chosenAmount ) {
				priceEl.textContent = formatMoney( chosen );
			}
		}

		input.oninput = record;
		if ( holdsAgreed ) {
			// Nothing recorded until the member actually types — blank means
			// "bill the rate we settled on", and that resolution is the
			// server's job.
			modal.dataset.chosenAmount = '';
		} else {
			record();
		}

		section.style.display = 'block';
	}

	function renderBillingOptions( btn, modal ) {
		var section    = document.getElementById( 'gg-booking-package-billing' );
		var cadGroup   = document.getElementById( 'gg-booking-package-cadence-group' );
		var cadWrap    = document.getElementById( 'gg-booking-package-cadence-choices' );
		var colGroup   = document.getElementById( 'gg-booking-package-collection-group' );
		var colWrap    = document.getElementById( 'gg-booking-package-collection-choices' );
		var invoiceNote = document.getElementById( 'gg-booking-package-invoice-note' );

		if ( ! section || ! cadWrap || ! colWrap ) {
			return;
		}

		var cadences   = [];
		var collection = [];
		try {
			cadences   = JSON.parse( btn.dataset.cadences || '[]' );
			collection = JSON.parse( btn.dataset.collection || '[]' );
		} catch ( e ) {
			cadences   = [];
			collection = [];
		}

		cadWrap.innerHTML = '';
		colWrap.innerHTML = '';

		// Defaults are the first entry of each list — the package's own
		// cadence and automatic collection, i.e. today's behaviour.
		modal.dataset.cadence          = cadences.length ? cadences[0].key : '';
		modal.dataset.collectionMethod = collection.length ? collection[0].key : '';

		function buildChoice( name, item, checked, label ) {
			var id  = 'gg-booking-billing-' + name + '-' + item.key;
			var wrap = document.createElement( 'label' );
			wrap.className = 'gg-booking-billing-options__choice';
			wrap.setAttribute( 'for', id );

			var input = document.createElement( 'input' );
			input.type    = 'radio';
			input.name    = 'gg_booking_billing_' + name;
			input.id      = id;
			input.value   = item.key;
			input.checked = checked;

			var text = document.createElement( 'span' );
			text.textContent = label;

			wrap.appendChild( input );
			wrap.appendChild( text );
			return wrap;
		}

		if ( cadences.length > 1 ) {
			cadences.forEach( function ( item, i ) {
				// Show the real money for each rhythm. "Every 2 weeks" on its
				// own invites the assumption that it is half the monthly rate;
				// naming the amount is what stops that.
				var label = item.label;
				if ( item.amount ) {
					label += ' — ' + formatMoney( item.amount ) + ( item.suffix || '' );
				}
				var choice = buildChoice( 'cadence', item, 0 === i, label );
				choice.querySelector( 'input' ).addEventListener( 'change', function () {
					modal.dataset.cadence = this.value;
					syncPackageCardVisibility( modal );
				} );
				cadWrap.appendChild( choice );
			} );
			cadGroup.style.display = 'block';
		} else {
			cadGroup.style.display = 'none';
		}

		if ( collection.length > 1 ) {
			collection.forEach( function ( item, i ) {
				var choice = buildChoice( 'collection', item, 0 === i, item.label );
				choice.querySelector( 'input' ).addEventListener( 'change', function () {
					modal.dataset.collectionMethod = this.value;
					if ( invoiceNote ) {
						var days = parseInt( btn.dataset.invoiceDays || '14', 10 ) || 14;
						// A due day (tuition billing) only governs month-based
						// rhythms; fortnightly keeps the days-to-pay wording.
						var dueNote = btn.dataset.dueNote || '';
						var monthly = -1 !== [ '', 'month', 'quarter' ].indexOf( modal.dataset.cadence || '' );
						invoiceNote.textContent = 'send_invoice' === this.value
							? ( dueNote && monthly
								? ggPackageI18n( 'invoiceNoteDue', 'We\'ll email you an invoice each time. No card is stored, and nothing is charged automatically.' ) + ' ' + dueNote
								: ggPackageI18n( 'invoiceNote', 'We\'ll email you an invoice each time. No card is stored, and nothing is charged automatically. You\'ll have {days} days to pay it.' ).replace( '{days}', days ) )
							: '';
						invoiceNote.style.display = 'send_invoice' === this.value ? 'block' : 'none';
					}
					syncPackageCardVisibility( modal );
				} );
				colWrap.appendChild( choice );
			} );
			colGroup.style.display = 'block';
		} else {
			colGroup.style.display = 'none';
		}

		if ( invoiceNote ) {
			invoiceNote.textContent   = '';
			invoiceNote.style.display = 'none';
		}

		section.style.display = ( cadences.length > 1 || collection.length > 1 ) ? 'block' : 'none';
	}

	/**
	 * Shows the card field only when a card is actually going to be charged.
	 */
	function syncPackageCardVisibility( modal ) {
		var cardWrapper = document.getElementById( 'gg-booking-package-card-wrapper' );
		if ( ! cardWrapper ) {
			return;
		}

		var price     = parseFloat( modal.dataset.price || '0' );
		var needsCard = ( price > 0 || '1' === modal.dataset.pwywBand )
			&& modal.dataset.collectionMethod !== 'send_invoice';

		// Studio credit (1.182.0): a one-off pack the credit fully covers
		// needs no card. A membership always keeps its card — renewals.
		var credit = syncPackageCredit( modal );
		if ( needsCard && credit.covers && ( modal.dataset.packageType || 'class_pack' ) !== 'membership' ) {
			needsCard = false;
		}

		cardWrapper.style.display = needsCard ? 'block' : 'none';

		// Keep the Element's amount in step with the sliding-scale figure and
		// the chosen cadence. Which methods Stripe offers can depend on the
		// amount, so an Element still holding the amount the modal opened with
		// could offer a method the real charge is not eligible for.
		if ( needsCard && window.gatherGroveBooking.packageShop.elements ) {
			try {
				window.gatherGroveBooking.packageShop.elements.update( { amount: ggElementsAmount( modal ) } );
			} catch ( e ) {
				// A closed/torn-down Elements group throws here; the next open
				// rebuilds it with the right amount anyway.
			}
		}
	}

	/**
	 * Credit + card split — the browser twin of BalanceCheckout::portions()
	 * (Stripe's 50¢ floor included) so the summary matches the charge.
	 */
	function ggCreditPortions( amount, balance ) {
		amount = Math.round( amount * 100 ) / 100;
		if ( amount <= 0 || balance <= 0 ) {
			return { mode: 'card', balance: 0, card: Math.max( 0, amount ) };
		}
		if ( balance >= amount ) {
			return { mode: 'balance', balance: amount, card: 0 };
		}
		var bal  = Math.round( balance * 100 ) / 100;
		var card = Math.round( ( amount - bal ) * 100 ) / 100;
		if ( card > 0 && card < 0.5 ) {
			bal  = Math.round( ( bal - ( 0.5 - card ) ) * 100 ) / 100;
			card = 0.5;
		}
		if ( bal <= 0 ) {
			return { mode: 'card', balance: 0, card: amount };
		}
		return { mode: 'split', balance: bal, card: card };
	}

	/** What the modal's package costs right now, after sliding scale + promo. */
	function ggPackageDue( modal ) {
		var price    = parseFloat( modal.dataset.price || '0' );
		var typed    = parseFloat( modal.dataset.chosenAmount );
		var eff      = ( '1' === modal.dataset.pwywBand && ! isNaN( typed ) ) ? typed : price;
		var discount = parseFloat( ( window.gatherGroveBooking.packageShop || {} ).discount || 0 );
		return Math.max( 0, eff - discount );
	}

	/**
	 * Renders the "Use my studio credit" row (1.182.0) and returns how the
	 * credit would apply: { use, portions, covers }. Hidden for gifts (D7),
	 * guests, an invoiced membership, a free total, or no credit.
	 */
	function syncPackageCredit( modal ) {
		var row     = document.getElementById( 'gg-booking-package-credit' );
		var none    = { use: false, portions: null, covers: false };
		if ( ! row ) {
			return none;
		}
		var balance  = parseFloat( row.dataset.balance || '0' );
		var gift     = document.getElementById( 'gg-booking-for-someone-check' );
		var isGift   = gift ? gift.checked : false;
		var due      = ggPackageDue( modal );
		var isMember = ( modal.dataset.packageType || 'class_pack' ) === 'membership';
		var invoiced = modal.dataset.collectionMethod === 'send_invoice';

		if ( balance <= 0 || isGift || due <= 0 || ( isMember && invoiced ) ) {
			row.style.display = 'none';
			return none;
		}
		row.style.display = '';

		var check    = document.getElementById( 'gg-booking-package-use-credit' );
		var labelEl  = document.getElementById( 'gg-booking-package-credit-label' );
		var summary  = document.getElementById( 'gg-booking-package-credit-summary' );
		var use      = check ? check.checked : true;
		var portions = ggCreditPortions( due, balance );

		if ( labelEl ) {
			labelEl.textContent = ggPackageI18n( 'useCredit', 'Use my studio credit' )
				+ ' (' + formatMoney( balance ) + ' ' + ggPackageI18n( 'available', 'available' ) + ')';
		}
		if ( summary ) {
			if ( ! use || portions.mode === 'card' ) {
				summary.textContent = '';
			} else if ( isMember ) {
				summary.textContent = ggPackageI18n( 'creditFirstPayment', 'Your credit covers %s of your first payment. Renewals are charged to your card.' )
					.replace( '%s', formatMoney( portions.balance ) );
			} else if ( portions.mode === 'balance' ) {
				summary.textContent = ggPackageI18n( 'creditCoversAll', 'Your credit covers the whole %s — no card needed.' )
					.replace( '%s', formatMoney( due ) );
			} else {
				summary.textContent = ggPackageI18n( 'creditSplit', 'Credit −%1$s · Card %2$s' )
					.replace( '%1$s', formatMoney( portions.balance ) )
					.replace( '%2$s', formatMoney( portions.card ) );
			}
		}

		return {
			use:      use && portions.mode !== 'card',
			portions: portions,
			covers:   use && portions.mode === 'balance'
		};
	}

	/** The studio's ISO currency, lowercased, as Stripe Elements wants it. */
	function ggElementsCurrency() {
		return ( ( window.gatherGroveBooking && window.gatherGroveBooking.currency ) || 'usd' ).toLowerCase();
	}

	/**
	 * The amount to build the Payment Element with, in minor units.
	 *
	 * Only ever used to decide which payment methods Stripe offers — the
	 * charged amount is resolved server-side (SlidingScale::amount_for), and a
	 * band-priced membership does not know its real figure until the buyer
	 * picks one. Stripe rejects a non-positive amount, so a package that is
	 * free at this point still gets a nominal figure rather than failing to
	 * mount; nothing is charged from it.
	 */
	function ggElementsAmount( modal ) {
		var chosen = parseFloat( modal.dataset.chosenAmount || '0' );
		var listed = parseFloat( modal.dataset.price || '0' );
		var amount = chosen > 0 ? chosen : listed;
		var minor  = Math.round( amount * 100 );

		return minor > 0 ? minor : 100;
	}

	/**
	 * Formats an amount in the studio's currency, the way the site language
	 * writes money (window.ggFormatMoney, gg-money.js — "22,00 €" on an
	 * Italian site). The symbol-glue fallback only runs if gg-money.js is
	 * somehow missing.
	 */
	function formatMoney( amount ) {
		if ( window.ggFormatMoney ) {
			return window.ggFormatMoney( amount );
		}
		var symbol = ( window.gatherGroveBooking && window.gatherGroveBooking.currencySymbol ) || '$';
		return symbol + ( parseFloat( amount ) || 0 ).toFixed( 2 );
	}

	/** Localised string with a hardcoded English fallback. */
	function ggPackageI18n( key, fallback ) {
		var i18n = ( window.gatherGroveBooking && window.gatherGroveBooking.i18n ) || {};
		return i18n[ key ] || fallback;
	}

	/** Escapes text for an innerHTML template (translated copy, a typed name). */
	// Rule 252: paying a pack another way hides the card field.
	function ggSyncPackPayWith() {
		var chosen = document.querySelector( 'input[name="gg_pack_pay_with"]:checked' );
		var other  = !! ( chosen && chosen.value );
		var card   = document.getElementById( 'gg-booking-package-card-wrapper' );
		var hint   = document.getElementById( 'gg-booking-package-pay-with-hint' );
		if ( card ) {
			card.style.display = other ? 'none' : '';
		}
		if ( hint ) {
			hint.hidden = ! other;
		}
	}
	document.addEventListener( 'change', function ( e ) {
		if ( e.target && 'gg_pack_pay_with' === e.target.name ) {
			ggSyncPackPayWith();
		}
	} );

	function ggEscapeHtml( text ) {
		return String( text ).replace( /[&<>"']/g, function ( ch ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ ch ];
		} );
	}

	// -------------------------------------------------------------------------
	// Variable-quantity service packs (1.150.0)
	// -------------------------------------------------------------------------

	/** Clamp a raw quantity into [min, max]; NaN / blank falls to min. */
	function ggClampQty( raw, min, max ) {
		var n = parseInt( raw, 10 );
		if ( isNaN( n ) ) {
			n = min;
		}
		return Math.min( max, Math.max( min, n ) );
	}

	/** "Total: $333.00 for 3 sessions" — one wording for card and modal. */
	function ggQtyTotalText( unitPrice, qty, sessionsPerUnit ) {
		var sessions = qty * sessionsPerUnit;
		var noun     = sessions === 1
			? ggPackageI18n( 'session', 'session' )
			: ggPackageI18n( 'sessions', 'sessions' );
		return ggPackageI18n( 'total', 'Total' ) + ': ' + formatMoney( unitPrice * qty ) + ' ' + ggPackageI18n( 'for', 'for' ) + ' ' + sessions + ' ' + noun;
	}

	/**
	 * Wire a −/+ stepper: clamps the input, greys the buttons at the edges,
	 * and reports every change through onChange(qty). Used by the shop card
	 * and again by the purchase modal.
	 *
	 * @param {HTMLInputElement} input
	 * @param {HTMLElement}      minusBtn
	 * @param {HTMLElement}      plusBtn
	 * @param {number}           min
	 * @param {number}           max
	 * @param {Function}         onChange
	 */
	function ggBindQtyStepper( input, minusBtn, plusBtn, min, max, onChange ) {
		function apply( raw ) {
			var qty = ggClampQty( raw, min, max );
			input.value = String( qty );
			if ( minusBtn ) {
				minusBtn.disabled = qty <= min;
			}
			if ( plusBtn ) {
				plusBtn.disabled = qty >= max;
			}
			onChange( qty );
		}
		input.min = String( min );
		input.max = String( max );
		// Assigned, not addEventListener — the modal stepper is a page-level
		// singleton rebound on every open, and stacked listeners would fire
		// once per open.
		input.onchange = function () { apply( this.value ); };
		input.oninput  = function () { apply( this.value ); };
		if ( minusBtn ) {
			minusBtn.onclick = function () { apply( parseInt( input.value, 10 ) - 1 ); };
		}
		if ( plusBtn ) {
			plusBtn.onclick = function () { apply( parseInt( input.value, 10 ) + 1 ); };
		}
		apply( input.value );
	}

	/** The card steppers: keep each card's total line live. */
	function initPackageQtyControls() {
		document.querySelectorAll( '.gg-booking-package-card__qty' ).forEach( function ( wrap ) {
			var input     = wrap.querySelector( '.gg-booking-package-card__qty-input' );
			var totalEl   = wrap.querySelector( '.gg-booking-package-card__total' );
			var unitPrice = parseFloat( wrap.dataset.unitPrice || '0' );
			var perUnit   = parseInt( wrap.dataset.sessionsPerUnit || '1', 10 ) || 1;
			var min       = parseInt( wrap.dataset.min || '1', 10 ) || 1;
			var max       = Math.max( min, parseInt( wrap.dataset.max || '1', 10 ) || 1 );
			if ( ! input ) {
				return;
			}
			ggBindQtyStepper(
				input,
				wrap.querySelector( '[data-step="-1"]' ),
				wrap.querySelector( '[data-step="1"]' ),
				min,
				max,
				function ( qty ) {
					if ( totalEl ) {
						totalEl.textContent = ggQtyTotalText( unitPrice, qty, perUnit );
					}
				}
			);
		} );
	}

	/**
	 * Modal quantity section. Reads the button's min/max and the card's
	 * current pick, then keeps modal.dataset.price (what Stripe Elements and
	 * the promo check read) equal to unit × qty. A fixed pack hides the
	 * section and sends no quantity at all.
	 *
	 * @param {HTMLElement} btn   The buy button that was clicked.
	 * @param {HTMLElement} modal The modal state holder.
	 */
	function renderQtyChoice( btn, modal ) {
		var section = document.getElementById( 'gg-booking-qty-section' );
		var input   = document.getElementById( 'gg-booking-package-qty' );
		var totalEl = document.getElementById( 'gg-booking-qty-total' );
		var priceEl = document.getElementById( 'gg-booking-package-modal-price' );

		if ( btn.dataset.variableQty !== '1' ) {
			modal.dataset.quantity  = '';
			modal.dataset.unitPrice = '';
			if ( section ) {
				section.style.display = 'none';
			}
			return;
		}

		var unitPrice = parseFloat( btn.dataset.price || '0' );
		var perUnit   = parseInt( btn.dataset.sessionsPerUnit || '1', 10 ) || 1;
		var min       = parseInt( btn.dataset.qtyMin || '1', 10 ) || 1;
		var max       = Math.max( min, parseInt( btn.dataset.qtyMax || '1', 10 ) || 1 );

		// Start from whatever the card's stepper says, so the modal never
		// silently resets a number the buyer already chose.
		var cardInput = document.querySelector( '.gg-booking-package-card__qty[data-package-id="' + btn.dataset.packageId + '"] .gg-booking-package-card__qty-input' );
		var startQty  = ggClampQty( cardInput ? cardInput.value : min, min, max );

		modal.dataset.unitPrice = String( unitPrice );

		function applyQty( qty ) {
			modal.dataset.quantity = String( qty );
			modal.dataset.price    = String( Math.round( unitPrice * qty * 100 ) / 100 );
			if ( priceEl ) {
				priceEl.textContent = formatMoney( unitPrice * qty );
			}
			if ( totalEl ) {
				totalEl.textContent = ggQtyTotalText( unitPrice, qty, perUnit );
			}
			// The Payment Element was built for the previous amount — tell it
			// the new one so the methods it offers match what will be charged.
			if ( window.gatherGroveBooking.packageShop.elements && typeof window.gatherGroveBooking.packageShop.elements.update === 'function' ) {
				window.gatherGroveBooking.packageShop.elements.update( { amount: ggElementsAmount( modal ) } );
			}
			// A promo was validated against the old total; make them re-apply.
			if ( window.gatherGroveBooking.packageShop.promoId > 0 ) {
				var promoApply = document.getElementById( 'gg-booking-promo-apply-btn-modal' );
				if ( promoApply ) {
					promoApply.click();
				}
			}
		}

		if ( ! section || ! input ) {
			modal.dataset.quantity = String( startQty );
			modal.dataset.price    = String( Math.round( unitPrice * startQty * 100 ) / 100 );
			return;
		}

		section.style.display = '';
		input.value = String( startQty );
		ggBindQtyStepper(
			input,
			document.getElementById( 'gg-booking-package-qty-minus' ),
			document.getElementById( 'gg-booking-package-qty-plus' ),
			min,
			max,
			applyQty
		);
	}

	/**
	 * "Who is this for?" and "Buying for someone else?" are two answers to
	 * the same question, so only one may be in play. A household member
	 * chosen in the picker holds the membership themselves (it is not a gift
	 * to a new person), so the gift toggle is hidden — and unticked if it was
	 * ticked, through its own change handler so the recipient fields and the
	 * phone requirement reset with it. Choosing "Myself" brings it back.
	 *
	 * @param {HTMLElement} modal The purchase modal state holder.
	 */
	/**
	 * Optional permissions in the membership checkout (rule 247): asked
	 * for the person the membership is for (the chosen household member, or
	 * the buyer). Not for packs, and not for a gift by email — that person
	 * answers for themselves. Never required; the server records whatever
	 * was picked after the subscription exists.
	 *
	 * @param {HTMLElement} modal The purchase modal state holder.
	 */
	function syncPackageOptConsents( modal ) {
		var mount = document.getElementById( 'gg-booking-package-opt-consents' );
		if ( ! mount || ! window.GGOptionalConsents ) {
			return;
		}
		var gift = document.getElementById( 'gg-booking-for-someone-check' );
		if ( 'membership' !== modal.dataset.packageType || ( gift && gift.checked ) ) {
			window.GGOptionalConsents.clear( mount );
			return;
		}
		var id   = parseInt( modal.dataset.memberClientId || '0', 10 ) || 0;
		var name = '';
		( modal.ggSubjects || [] ).forEach( function ( subject ) {
			// The buyer's own membership needs no "For …" line.
			if ( String( subject.id ) === String( id ) && 'self' !== subject.billing ) {
				name = subject.name || '';
			}
		} );
		window.GGOptionalConsents.render( mount, {
			restUrl: window.gatherGroveBooking ? window.gatherGroveBooking.restUrl : '',
			nonce:   window.gatherGroveBooking ? window.gatherGroveBooking.nonce : '',
			targets: [ { clientId: id, name: name } ]
		} );
	}

	function syncSubjectGiftToggle( modal ) {
		var check         = document.getElementById( 'gg-booking-for-someone-check' );
		var toggleWrapper = document.querySelector( '.gg-booking-for-someone-toggle' );
		var kind          = modal.dataset.subjectBilling || 'self';
		// "Buy for a Household Member" on an owned plan (1.262.0) is always
		// for a member — there is no "Myself" — so the gift toggle never
		// belongs there; the gift by email is its own button on the card.
		var forMember     = 'self' !== kind || '1' === modal.dataset.subjectRequired;

		if ( forMember && check && check.checked && ! check.disabled ) {
			check.checked = false;
			check.dispatchEvent( new Event( 'change' ) );
		}
		if ( toggleWrapper ) {
			toggleWrapper.style.display = forMember ? 'none' : '';
		}
	}

	/**
	 * Fills the purchase modal's start picker (1.266.0) and keeps
	 * `modal.dataset.startSessionId` and the charge note in step with it.
	 * The server re-validates the session; this is the member's choice only.
	 *
	 * @param {HTMLElement} modal   The purchase modal state holder.
	 * @param {Array<{id:number,label:string,note:string}>} choices
	 */
	function fillStartPicker( modal, choices ) {
		var section = document.getElementById( 'gg-booking-start-section' );
		var select  = document.getElementById( 'gg-booking-start-select' );
		var note    = document.getElementById( 'gg-booking-start-note' );

		modal.dataset.startSessionId = '';
		if ( ! section || ! select ) {
			return;
		}

		select.innerHTML = '';
		if ( ! choices.length ) {
			section.style.display = 'none';
			select.onchange       = null;
			return;
		}

		choices.forEach( function ( choice ) {
			var opt         = document.createElement( 'option' );
			opt.value       = String( choice.id );
			opt.textContent = choice.label;
			select.appendChild( opt );
		} );

		function sync() {
			var chosen = null;
			choices.forEach( function ( choice ) {
				if ( String( choice.id ) === select.value ) {
					chosen = choice;
				}
			} );
			modal.dataset.startSessionId = select.value;
			if ( note ) {
				note.textContent   = chosen && chosen.note ? chosen.note : '';
				note.style.display = chosen && chosen.note ? '' : 'none';
			}
		}

		select.selectedIndex  = 0;
		section.style.display = '';
		// Assigned, not added: the modal is reopened for every package.
		select.onchange = sync;
		sync();
	}

	/**
	 * The purchase modal's "+ Add a family member" (1.264.0): creates a
	 * login-less dependent through POST household/members — the endpoint the
	 * class form's control uses — and hands the new member to `onAdded`,
	 * which adds and selects them in "Who is this for?".
	 *
	 * Handlers are ASSIGNED, not added: the modal is a page-level singleton
	 * reopened for every package, and `onAdded` closes over that opening's
	 * subjects, so a stacked listener would write into a stale list.
	 *
	 * @param {{enabled: boolean, openNow: boolean, onAdded: Function}} opts
	 */
	function bindSubjectAdd( opts ) {
		var wrap     = document.getElementById( 'gg-booking-subject-add' );
		var toggle   = document.getElementById( 'gg-booking-subject-add-toggle' );
		var form     = document.getElementById( 'gg-booking-subject-add-form' );
		var save     = document.getElementById( 'gg-booking-subject-add-save' );
		var nameEl   = document.getElementById( 'gg-booking-subject-add-name' );
		var dobEl    = document.getElementById( 'gg-booking-subject-add-dob' );
		var feedback = document.getElementById( 'gg-booking-subject-add-feedback' );
		if ( ! wrap || ! toggle || ! form || ! save || ! nameEl || ! dobEl ) {
			return;
		}

		function setFeedback( msg, ok ) {
			if ( feedback ) {
				feedback.textContent = msg || '';
				feedback.className   = 'gg-booking-member-add__feedback' + ( ok ? ' gg-booking-member-add__feedback--ok' : '' );
			}
		}

		function setOpen( open ) {
			if ( open ) {
				form.removeAttribute( 'hidden' );
			} else {
				form.setAttribute( 'hidden', '' );
			}
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		}

		// Every opening starts clean: nothing typed for the last package
		// carries over to this one.
		nameEl.value  = '';
		dobEl.value   = '';
		save.disabled = false;
		setFeedback( '', true );
		wrap.style.display = opts.enabled ? '' : 'none';
		setOpen( !! ( opts.enabled && opts.openNow ) );

		if ( ! opts.enabled ) {
			toggle.onclick = null;
			save.onclick   = null;
			return;
		}

		toggle.onclick = function () {
			setOpen( form.hasAttribute( 'hidden' ) );
		};

		save.onclick = function () {
			var name = nameEl.value.trim();
			var dob  = dobEl.value.trim();

			// Both, unlike the class form: a child's membership needs the
			// birthday (MembershipCheckoutSubjects::resolve() refuses one
			// without), so asking now saves a refusal at "Complete Purchase".
			if ( ! name || ! dob ) {
				setFeedback( ggPackageI18n( 'addMemberNeedsNameDob', 'Enter their name and date of birth.' ), false );
				return;
			}

			save.disabled = true;
			setFeedback( ggPackageI18n( 'adding', 'Adding…' ), true );

			fetch( getConfig( 'restUrl', '' ) + 'household/members', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce':   getConfig( 'nonce', '' )
				},
				body: JSON.stringify( { name: name, date_of_birth: dob } )
			} )
				.then( function ( r ) {
					return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } );
				} )
				.then( function ( res ) {
					save.disabled = false;
					if ( ! res.ok || ! res.body || ! res.body.client_id ) {
						setFeedback( ( res.body && res.body.message ) || ggPackageI18n( 'addMemberFailed', 'Could not add that family member.' ), false );
						return;
					}
					nameEl.value = '';
					dobEl.value  = '';
					setFeedback( '', true );
					setOpen( false );
					opts.onAdded( {
						client_id: parseInt( res.body.client_id, 10 ),
						name:      String( res.body.name || name )
					} );
				} )
				.catch( function () {
					save.disabled = false;
					setFeedback( ggPackageI18n( 'connectionError', 'Connection error. Please try again.' ), false );
				} );
		};
	}

	function initPackageShop() {
		initPackageQtyControls();

		var buyButtons = document.querySelectorAll( '.gg-booking-package-buy-btn' );
		if ( ! buyButtons.length ) {
			return;
		}

		// Modal open — attach to each buy button.
		buyButtons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				// Approval-gated membership: run the no-charge request flow
				// instead of the Stripe purchase modal (request first, pay on
				// approval). The buyer never sees a card here.
				if ( this.dataset.requiresApproval === '1' ) {
					openMembershipRequest( this );
					return;
				}

				// A membership is a recurring subscription tied to an account, so
				// the buyer must be signed in (the /memberships/subscribe[-for]
				// endpoints are login-gated). Prompt login/registration up front
				// rather than collecting a card the server would then reject
				// (rule 148). Falls through to the modal only if no login
				// affordance exists, so the button is never a dead no-op.
				if ( ( this.dataset.type || '' ) === 'membership' && ! getConfig( 'isLoggedIn', false ) ) {
					if ( promptLogin() ) {
						// Reopen this exact membership's purchase after they sign in.
						stashResumeIntent( { kind: 'membership', packageId: this.dataset.packageId } );
						return;
					}
				}

				var modal = document.getElementById( 'gg-booking-package-purchase-modal' );
				var host  = document.getElementById( 'gg-booking-package-purchase-host' );
				if ( ! modal || ! window.GGModal ) {
					return;
				}

				var packageId  = this.dataset.packageId;
				var price      = parseFloat( this.dataset.price || 0 );
				var title      = this.dataset.title || '';
				var forSomeone = this.dataset.forSomeone === '1';
				// `data-force-for-someone` → `dataset.forceForSomeone` (each
				// hyphen capitalises the next letter). This read
				// `forceForsomeone` until 1.262.0, which is always undefined,
				// so "Buy for Someone Else" opened with the gift box unticked
				// and unlocked — and a buyer who submitted it unticked was
				// told they already own the membership.
				var forcedFor  = this.dataset.forceForSomeone === '1';

				// Set modal data.
				modal.dataset.packageId   = packageId;
				modal.dataset.price       = price;
				modal.dataset.packageType = this.dataset.type || 'class_pack';
				// Rule 252: "How will you pay?" is for class packs only and
				// starts on Card every time the modal opens.
				var payWithBox = document.getElementById( 'gg-booking-package-pay-with' );
				if ( payWithBox ) {
					payWithBox.style.display = 'membership' === modal.dataset.packageType ? 'none' : '';
					var cardChoice = payWithBox.querySelector( 'input[name="gg_pack_pay_with"][value=""]' );
					if ( cardChoice ) {
						cardChoice.checked = true;
					}
					ggSyncPackPayWith();
				}
				modal.dataset.forSomeone  = forSomeone ? '1' : '0';
				// The owned card's "Buy for a Household Member" (1.262.0):
				// the subjects are household members only, so the picker is
				// shown even for one, and the checkout says who it is for
				// rather than quietly choosing the only child.
				var subjectRequired = this.dataset.subjectRequired === '1';
				modal.dataset.subjectRequired = subjectRequired ? '1' : '0';
				// "+ Add a family member" right here (1.264.0): the household
				// payer can add the child without leaving the checkout.
				var canAddMember = this.dataset.canAddMember === '1';

				// "When would you like to start?" (1.266.0): the next sessions
				// of the group, each with what is charged today if the member
				// starts there (a prorated first period). Hidden when the
				// package does not ask.
				var startChoices = [];
				try {
					startChoices = JSON.parse( this.dataset.startSessions || '[]' ) || [];
				} catch ( e ) {
					startChoices = [];
				}
				fillStartPicker( modal, startChoices );

				// Who the membership is for (1.83.0). On a household the approval
				// sits on the child, so a parent may hold several on one package.
				// One subject needs no question asked; two or more must be chosen
				// between, because the server refuses to guess.
				var subjects = [];
				try {
					subjects = JSON.parse( this.dataset.subjects || '[]' ) || [];
				} catch ( e ) {
					subjects = [];
				}

				var subjectSection = document.getElementById( 'gg-booking-subject-section' );
				var subjectSelect  = document.getElementById( 'gg-booking-subject-select' );
				var billingNote    = document.getElementById( 'gg-booking-subject-billing' );

				// Who pays for the chosen member (1.240.0): "Billed to your
				// account" for a household child, a heads-up for someone billed
				// separately, nothing for the viewer's own membership.
				function showSubjectBilling( id ) {
					var chosen = null;
					subjects.forEach( function ( subject ) {
						if ( String( subject.id ) === String( id ) ) {
							chosen = subject;
						}
					} );
					var kind = chosen && chosen.billing ? chosen.billing : 'self';
					// Read by syncSubjectGiftToggle(): a household member's
					// membership is theirs, never a gift.
					modal.dataset.subjectBilling = kind;
					modal.ggSubjects = subjects;
					syncPackageOptConsents( modal );
					if ( ! billingNote ) {
						return;
					}
					var text = 'self' === kind ? '' : ( billingNote.dataset[ kind ] || '' );
					billingNote.textContent   = text;
					billingNote.style.display = text ? '' : 'none';
				}

				// Approved members who cannot be chosen yet (1.240.0, no
				// birthday on file) ride along with an `unavailable` reason:
				// listed greyed out, never selectable, the reason shown below.
				var selectable  = subjects.filter( function ( subject ) { return ! subject.unavailable; } );
				var unavailable = subjects.filter( function ( subject ) { return !! subject.unavailable; } );
				var unavailableNote = document.getElementById( 'gg-booking-subject-unavailable' );
				if ( unavailableNote ) {
					unavailableNote.textContent   = unavailable.map( function ( subject ) { return subject.unavailable; } ).join( ' ' );
					unavailableNote.style.display = unavailable.length ? '' : 'none';
				}

				modal.dataset.memberClientId = selectable.length === 1 ? String( selectable[0].id ) : '';
				showSubjectBilling( modal.dataset.memberClientId );

				if ( subjectSection && subjectSelect ) {
					subjectSelect.innerHTML = '';

					if ( selectable.length > 1 || ( selectable.length && ( unavailable.length || subjectRequired ) ) || canAddMember ) {
						selectable.concat( unavailable ).forEach( function ( subject ) {
							var opt   = document.createElement( 'option' );
							opt.value = String( subject.id );
							opt.textContent = subject.unavailable && unavailableNote && unavailableNote.dataset.option
								? unavailableNote.dataset.option.replace( '%s', subject.name )
								: subject.name;
							opt.disabled    = !! subject.unavailable;
							subjectSelect.appendChild( opt );
						} );

						// "Buy for a Household Member" with nobody added yet:
						// there is no one to preselect, so the select says what
						// to do and the add form opens (bindSubjectAdd below).
						if ( ! selectable.length ) {
							var placeholder = document.createElement( 'option' );
							placeholder.value       = '';
							placeholder.disabled    = true;
							placeholder.textContent = ggPackageI18n( 'addMemberFirst', 'Add a family member below' );
							subjectSelect.insertBefore( placeholder, subjectSelect.firstChild );
						}

						// Preselect the first so the field is never empty, and
						// keep the dataset in step with what is on screen.
						subjectSelect.selectedIndex   = 0;
						modal.dataset.memberClientId  = subjectSelect.value;
						subjectSection.style.display  = '';
						showSubjectBilling( subjectSelect.value );

						// Assigned, not addEventListener — the modal is a
						// page-level singleton reopened many times, and a
						// stacking listener would fire once per open.
						subjectSelect.onchange = function () {
							modal.dataset.memberClientId = this.value;
							showSubjectBilling( this.value );
							syncSubjectGiftToggle( modal );
						};
						modal.dataset.subjectPicker = '1';
					} else {
						subjectSection.style.display = 'none';
						modal.dataset.subjectPicker  = '0';
					}

					bindSubjectAdd( {
						enabled:  canAddMember,
						openNow:  canAddMember && ! selectable.length,
						onAdded:  function ( member ) {
							// A child the payer just added is billed to them —
							// can_add_member() offers this to the payer only.
							var subject = { id: member.client_id, name: member.name, billing: 'you' };
							subjects.push( subject );

							Array.prototype.slice.call( subjectSelect.options ).forEach( function ( opt ) {
								if ( '' === opt.value ) {
									subjectSelect.removeChild( opt );
								}
							} );

							var opt         = document.createElement( 'option' );
							opt.value       = String( subject.id );
							opt.textContent = subject.name;
							subjectSelect.appendChild( opt );
							subjectSelect.value          = opt.value;
							modal.dataset.memberClientId = opt.value;
							showSubjectBilling( opt.value );
							syncSubjectGiftToggle( modal );
						}
					} );
				}

				// Mount the form into the shared GGModal primitive (moves the live
				// fields node out of the hidden host). GGModal owns the title +
				// close (X) chrome, so the popup is cohesive with every other GG
				// modal. onClose rescues the node back to the host BEFORE GGModal
				// clears its body, and unmounts Stripe — so the X / overlay-click /
				// ESC / Cancel button all clean up identically. Stripe is mounted
				// AFTER this (the card element is now in the visible modal DOM —
				// moving an already-mounted Stripe iframe would reload it).
				window.GGModal.open( {
					title:   title,
					width:   'narrow',
					content: modal,
					onClose: function () {
						if ( host ) {
							host.appendChild( modal );
						}
						if ( window.gatherGroveBooking.packageShop.cardElement ) {
							window.gatherGroveBooking.packageShop.cardElement.unmount();
							window.gatherGroveBooking.packageShop.cardElement = null;
						}
						// Drop the Elements group with its Element. It carries
						// the amount and currency the modal opened with, and
						// reusing it for the next package would build that
						// package's payment methods from the previous one's
						// figures.
						window.gatherGroveBooking.packageShop.elements = null;
					}
				} );

				// Set price display.
				var priceEl = document.getElementById( 'gg-booking-package-modal-price' );
				if ( priceEl ) {
					priceEl.textContent = price > 0 ? formatMoney( price ) : ( getConfig( 'i18n', {} ).free || 'Free' );
				}

				// Handle for-someone toggle.
				var forSomeoneCheck  = document.getElementById( 'gg-booking-for-someone-check' );
				var recipientSection = document.getElementById( 'gg-booking-recipient-section' );
				var toggleWrapper    = document.querySelector( '.gg-booking-for-someone-toggle' );

				// The buyer phone is required only when the purchase is theirs;
				// a gift is exempt (server-side too). Set here as well as in the
				// toggle's change handler, because a forced gift ticks the box
				// without a change event.
				var purchaserPhoneEl = document.getElementById( 'gg-booking-purchaser-phone' );

				if ( forcedFor ) {
					// Pre-check and lock toggle.
					if ( forSomeoneCheck ) {
						forSomeoneCheck.checked  = true;
						forSomeoneCheck.disabled = true;
					}
					if ( recipientSection ) {
						recipientSection.style.display = 'block';
					}
					if ( toggleWrapper ) {
						toggleWrapper.style.opacity = '0.6';
					}
					if ( purchaserPhoneEl ) {
						purchaserPhoneEl.removeAttribute( 'required' );
					}
				} else {
					// Reset toggle.
					if ( forSomeoneCheck ) {
						forSomeoneCheck.checked  = false;
						forSomeoneCheck.disabled = false;
					}
					if ( recipientSection ) {
						recipientSection.style.display = 'none';
					}
					if ( toggleWrapper ) {
						toggleWrapper.style.opacity = '1';
					}
					if ( purchaserPhoneEl ) {
						purchaserPhoneEl.setAttribute( 'required', 'required' );
					}
				}
				syncSubjectGiftToggle( modal );

				// Reset promo state.
				window.gatherGroveBooking.packageShop.promoId  = 0;
				window.gatherGroveBooking.packageShop.discount = 0;
				var promoInputM    = document.getElementById( 'gg-booking-promo-code-input-modal' );
				var promoApplyM    = document.getElementById( 'gg-booking-promo-apply-btn-modal' );
				var promoFeedbackM = document.getElementById( 'gg-booking-promo-feedback-modal' );
				var promoSummaryM  = document.getElementById( 'gg-booking-promo-summary-modal' );
				if ( promoInputM ) { promoInputM.value = ''; promoInputM.disabled = false; }
				if ( promoApplyM ) promoApplyM.textContent = ggPackageI18n( 'promoApply', 'Apply' );
				if ( promoFeedbackM ) promoFeedbackM.textContent = '';
				if ( promoSummaryM ) { promoSummaryM.style.display = 'none'; promoSummaryM.innerHTML = ''; }

				// Reset fields.
				var recipientNameEl  = document.getElementById( 'gg-booking-recipient-name' );
				var recipientEmailEl = document.getElementById( 'gg-booking-recipient-email' );
				var statusEl         = document.getElementById( 'gg-booking-recipient-status' );
				var warningEl        = document.getElementById( 'gg-booking-duplicate-warning' );
				var successEl        = document.getElementById( 'gg-booking-package-success' );
				var confirmBtn       = document.getElementById( 'gg-booking-package-confirm' );
				var errEl            = document.getElementById( 'gg-booking-package-card-errors' );

				if ( recipientNameEl ) {
					recipientNameEl.value = '';
				}
				if ( recipientEmailEl ) {
					recipientEmailEl.value = '';
				}
				if ( statusEl ) {
					statusEl.textContent = '';
				}
				if ( warningEl ) {
					warningEl.style.display = 'none';
				}
				if ( successEl ) {
					successEl.style.display = 'none';
				}
				if ( confirmBtn ) {
					confirmBtn.style.display = '';
					confirmBtn.disabled      = false;
					confirmBtn.textContent   = ggPackageI18n( 'completePurchase', 'Complete Purchase' );
				}
				if ( errEl ) {
					errEl.textContent = '';
				}

				// Agreement Terms — populate from the per-package template (if any)
				// and gate the confirm button until the buyer agrees. Server-side
				// enforcement is independent (PackagesController::assert_agreement).
				var agreeSection = document.getElementById( 'gg-booking-package-agreement' );
				var agreeBox     = document.getElementById( 'gg-booking-package-agreement-terms' );
				var agreeCheck   = document.getElementById( 'gg-booking-package-agree-check' );
				var agreeTpl     = document.querySelector( '.gg-booking-package-agreement-tpl[data-package-id="' + packageId + '"]' );
				if ( agreeSection && agreeBox && agreeCheck && agreeTpl ) {
					var termsNode = agreeTpl.querySelector( '.gg-booking-agreement-terms' );
					agreeBox.innerHTML = termsNode ? termsNode.innerHTML : '';
					agreeCheck.checked = false;
					agreeSection.style.display = 'block';
					modal.dataset.agreementRequired = '1';
					modal.dataset.agreementVersion  = agreeTpl.dataset.agreementVersion || '1';
					if ( confirmBtn ) {
						confirmBtn.disabled = true;
					}
				} else {
					if ( agreeSection ) {
						agreeSection.style.display = 'none';
					}
					if ( agreeBox ) {
						agreeBox.innerHTML = '';
					}
					modal.dataset.agreementRequired = '0';
					modal.dataset.agreementVersion  = '';
				}

				// Pre-purchase intake (spec §4.4) — clone the per-package
				// template into the modal, agreement-tpl style. Forms' mount
				// observer re-binds the cloned form; the shared
				// gg-forms:submitted listener marks BOTH copies complete, so
				// the submit path below reads the modal copy's uuid fresh.
				var intakeSection = document.getElementById( 'gg-booking-package-intake' );
				var intakeMount   = document.getElementById( 'gg-booking-package-intake-mount' );
				var intakeTpl     = document.querySelector( '.gg-booking-package-intake-tpl[data-package-id="' + packageId + '"]' );
				if ( intakeSection && intakeMount ) {
					intakeMount.innerHTML = '';
					if ( intakeTpl ) {
						intakeMount.innerHTML = intakeTpl.innerHTML;
						intakeSection.style.display = 'block';
					} else {
						intakeSection.style.display = 'none';
					}
				}

				// How you'd like to pay (1.76.0). Rendered from the button's own
				// data so opening the modal costs no extra request. A package
				// offering no choice supplies empty lists and the whole section
				// stays hidden, which is every package until a studio opts in.
				renderBillingOptions( this, modal );
				renderPwywChoice( this, modal );
				// Variable quantity (1.150.0): after this, modal.dataset.price
				// is unit × qty — the figure Elements and the promo check use.
				renderQtyChoice( this, modal );
				price = parseFloat( modal.dataset.price || price );

				// Show/hide Stripe card. An invoiced membership must NOT mount
				// a card field: asking someone to enter a card and then never
				// charging it is the surest way to make them think they have
				// been charged.
				var cardWrapper = document.getElementById( 'gg-booking-package-card-wrapper' );
				var needsCard   = ( price > 0 || '1' === modal.dataset.pwywBand )
					&& modal.dataset.collectionMethod !== 'send_invoice';
				if ( cardWrapper ) {
					cardWrapper.style.display = needsCard ? 'block' : 'none';
				}

				// Studio credit (1.182.0) applies by default on every open. The
				// Element below still mounts, so unticking the credit brings
				// the card straight back.
				var useCreditOnOpen = document.getElementById( 'gg-booking-package-use-credit' );
				if ( useCreditOnOpen ) {
					useCreditOnOpen.checked = true;
				}
				var creditOnOpen = syncPackageCredit( modal );
				if ( cardWrapper && needsCard && creditOnOpen.covers && ( modal.dataset.packageType || 'class_pack' ) !== 'membership' ) {
					cardWrapper.style.display = 'none';
				}

				// Mount the Stripe Payment Element if needed.
				//
				// 1.116.0 replaced the card-only Element here. A studio that has
				// enabled ACH Direct Debit (or anything else) in its Stripe
				// dashboard now gets those methods offered at checkout instead
				// of card being the only way to complete a membership — which
				// mattered most to programmes billing hundreds a month, where
				// card fees are a real cost to the community rather than a
				// rounding error.
				//
				// Deferred-intent mode: the Element is built before any intent
				// exists, so it takes mode/amount/currency instead of a client
				// secret. `paymentMethodCreation: 'manual'` is what keeps the
				// server contract identical — the browser still hands
				// subscribe()/purchase() a payment_method_id exactly as the card
				// Element did, so nothing downstream had to change.
				if ( needsCard && config.stripePublishableKey && typeof window.Stripe === 'function' ) {
					var stripe = window.Stripe( config.stripePublishableKey );

					// Unmount previous if exists.
					if ( window.gatherGroveBooking.packageShop.cardElement ) {
						window.gatherGroveBooking.packageShop.cardElement.unmount();
					}

					var elements = stripe.elements( {
						mode:                  'payment',
						currency:              ggElementsCurrency(),
						amount:                ggElementsAmount( modal ),
						// Every purchase through this modal is either a
						// subscription or a pack whose method we keep on file,
						// so the mandate the buyer accepts has to cover future
						// off-session charges. Without this an ACH debit is
						// authorised once and every renewal fails.
						setupFutureUsage:      'off_session',
						paymentMethodCreation: 'manual'
					} );

					window.gatherGroveBooking.packageShop.elements    = elements;
					window.gatherGroveBooking.packageShop.cardElement = elements.create( 'payment' );
					window.gatherGroveBooking.packageShop.cardElement.mount( '#gg-booking-package-card-element' );
					window.gatherGroveBooking.packageShop.stripe = stripe;
				}
			} );
		} );

		// Studio credit row (1.182.0): toggling it, or a gift card redeemed in
		// the code box, re-plans the payment and the card field.
		var useCreditEl = document.getElementById( 'gg-booking-package-use-credit' );
		if ( useCreditEl ) {
			useCreditEl.addEventListener( 'change', function () {
				var m = document.getElementById( 'gg-booking-package-purchase-modal' );
				if ( m ) {
					syncPackageCardVisibility( m );
				}
			} );
		}
		document.addEventListener( 'gg:credit-updated', function ( e ) {
			var creditRow = document.getElementById( 'gg-booking-package-credit' );
			var m         = document.getElementById( 'gg-booking-package-purchase-modal' );
			if ( creditRow && e.detail ) {
				creditRow.dataset.balance = String( e.detail.balance );
			}
			if ( useCreditEl ) {
				useCreditEl.checked = true;
			}
			if ( m ) {
				syncPackageCardVisibility( m );
			}
		} );

		// For-someone toggle.
		var forSomeoneCheckEl = document.getElementById( 'gg-booking-for-someone-check' );
		if ( forSomeoneCheckEl ) {
			forSomeoneCheckEl.addEventListener( 'change', function () {
				var mGift = document.getElementById( 'gg-booking-package-purchase-modal' );
				if ( mGift ) {
					syncPackageCardVisibility( mGift );
					// A gift's recipient answers their own permissions.
					syncPackageOptConsents( mGift );
				}
				var recipientSection = document.getElementById( 'gg-booking-recipient-section' );
				if ( recipientSection ) {
					recipientSection.style.display = this.checked ? 'block' : 'none';
				}
				// A gift goes to the recipient typed below, so "Who is this
				// for?" steps aside while it is ticked (the gift endpoint never
				// reads member_client_id) and comes back when it is unticked.
				var subjectSectionGift = document.getElementById( 'gg-booking-subject-section' );
				if ( subjectSectionGift && mGift && '1' === mGift.dataset.subjectPicker ) {
					subjectSectionGift.style.display = this.checked ? 'none' : '';
				}
				// The start picker too (1.266.0): the gift endpoint never reads
				// a start, so a gift membership is enrolled from today.
				var startSectionGift = document.getElementById( 'gg-booking-start-section' );
				var startSelectGift  = document.getElementById( 'gg-booking-start-select' );
				if ( startSectionGift && startSelectGift && startSelectGift.options.length ) {
					startSectionGift.style.display = this.checked ? 'none' : '';
				}
				// Gift purchases are exempt from the buyer phone requirement
				// (server-side too) — relax the field's required flag when
				// "buying for someone else" is ticked.
				var purchaserPhone = document.getElementById( 'gg-booking-purchaser-phone' );
				if ( purchaserPhone ) {
					if ( this.checked ) {
						purchaserPhone.removeAttribute( 'required' );
					} else {
						purchaserPhone.setAttribute( 'required', 'required' );
					}
				}
			} );
		}

		// Agreement checkbox — un-gate the confirm button once the buyer agrees.
		var agreeCheckEl = document.getElementById( 'gg-booking-package-agree-check' );
		if ( agreeCheckEl ) {
			agreeCheckEl.addEventListener( 'change', function () {
				var modal      = document.getElementById( 'gg-booking-package-purchase-modal' );
				var confirmBtn = document.getElementById( 'gg-booking-package-confirm' );
				if ( ! confirmBtn || ! modal || modal.dataset.agreementRequired !== '1' ) {
					return;
				}
				confirmBtn.disabled = ! this.checked;
			} );
		}

		// Cancel button. GGModal provides its own X; onClose (above) handles the
		// node-rescue + Stripe unmount for EVERY dismissal path (X / overlay-click
		// / ESC / this Cancel button), so this just closes the modal.
		var dismissEl = document.getElementById( 'gg-booking-package-dismiss' );
		if ( dismissEl ) {
			dismissEl.addEventListener( 'click', function () {
				if ( window.GGModal ) {
					window.GGModal.close();
				}
			} );
		}

		// Promo code — Package Shop modal.
		var modalPromoApply = document.getElementById( 'gg-booking-promo-apply-btn-modal' );
		if ( modalPromoApply ) {
			modalPromoApply.addEventListener( 'click', function () {
				var inputEl    = document.getElementById( 'gg-booking-promo-code-input-modal' );
				var feedbackEl = document.getElementById( 'gg-booking-promo-feedback-modal' );
				var summaryEl  = document.getElementById( 'gg-booking-promo-summary-modal' );
				var modal      = document.getElementById( 'gg-booking-package-purchase-modal' );
				var pPrice     = parseFloat( modal ? modal.dataset.price : 0 );
				var pType      = modal ? ( modal.dataset.packageType || 'class_pack' ) : 'class_pack';

				if ( window.gatherGroveBooking.packageShop.promoId > 0 ) {
					// Remove promo.
					window.gatherGroveBooking.packageShop.promoId  = 0;
					window.gatherGroveBooking.packageShop.discount = 0;
					inputEl.value          = '';
					inputEl.disabled       = false;
					feedbackEl.textContent = '';
					summaryEl.style.display = 'none';
					summaryEl.innerHTML     = '';
					modalPromoApply.textContent = ggPackageI18n( 'promoApply', 'Apply' );

					var cardWrapperRestore = document.getElementById( 'gg-booking-package-card-wrapper' );
					if ( cardWrapperRestore ) {
						cardWrapperRestore.style.display = pPrice > 0 ? 'block' : 'none';
					}
					if ( modal ) {
						syncPackageCardVisibility( modal );
					}
					return;
				}

				var context = pType === 'membership' ? 'memberships' : 'packages';

				applyPromoCode(
					inputEl,
					modalPromoApply,
					feedbackEl,
					context,
					function () { return pPrice; },
					function ( data ) {
						window.gatherGroveBooking.packageShop.promoId  = data.promo_id;
						window.gatherGroveBooking.packageShop.discount = data.discount;
						feedbackEl.textContent = data.label + ' ' + ggPackageI18n( 'promoApplied', 'applied!' );
						feedbackEl.style.color = '#166534';
						inputEl.disabled       = true;
						modalPromoApply.textContent = ggPackageI18n( 'removeCode', 'Remove' );

						summaryEl.innerHTML = '<span class="gg-booking-promo-original">' + formatMoney( pPrice ) + '</span> <span class="gg-booking-promo-final">' + formatMoney( data.final_amount ) + '</span>';
						// A variable-quantity pack: the code may cover only
						// some of the sessions (Seats per use).
						if ( data.seats_note ) {
							var modalSeats = document.createElement( 'span' );
							modalSeats.className   = 'gg-booking-promo-seats';
							modalSeats.textContent = ' ' + data.seats_note;
							summaryEl.appendChild( modalSeats );
						}
						summaryEl.style.display = '';

						var cardWrapperModal = document.getElementById( 'gg-booking-package-card-wrapper' );
						if ( cardWrapperModal ) {
							cardWrapperModal.style.display = data.final_amount > 0 ? 'block' : 'none';
						}
						if ( modal && data.final_amount > 0 ) {
							syncPackageCardVisibility( modal );
						}
					},
					{
						packageId: modal ? ( modal.dataset.packageId || 0 ) : 0,
						// The pack's quantity (variable-quantity packs; 1 otherwise),
						// never a booking form's seat stepper elsewhere on the page.
						quantity:  modal && modal.dataset.quantity ? ( parseInt( modal.dataset.quantity, 10 ) || 1 ) : 1
					}
				);
			} );
		}

		// Confirm button handler.
		var confirmBtnEl = document.getElementById( 'gg-booking-package-confirm' );
		if ( confirmBtnEl ) {
			confirmBtnEl.addEventListener( 'click', async function () {
				var modal       = document.getElementById( 'gg-booking-package-purchase-modal' );
				var btn         = this;
				var errEl       = document.getElementById( 'gg-booking-package-card-errors' );

				var packageId   = parseInt( modal.dataset.packageId || 0, 10 );
				var price       = parseFloat( modal.dataset.price || 0 );
				var packageType = modal.dataset.packageType || 'class_pack';
				var forSomeone  = document.getElementById( 'gg-booking-for-someone-check' );
				var isForSomeone = forSomeone ? forSomeone.checked : false;

				btn.disabled    = true;
				btn.textContent = ggPackageI18n( 'submitting', 'Processing…' );
				if ( errEl ) {
					errEl.textContent = '';
				}

				try {
					// Agreement gate (mirror of PackagesController::assert_agreement)
					// — block submit until the buyer ticks "I agree". The server
					// re-enforces, so this is UX, not the security boundary.
					if ( modal.dataset.agreementRequired === '1' ) {
						var agreeCheck = document.getElementById( 'gg-booking-package-agree-check' );
						if ( ! agreeCheck || ! agreeCheck.checked ) {
							throw new Error( ggPackageI18n( 'agreeTerms', 'Please agree to the terms before completing your purchase.' ) );
						}
					}

					// "Buy for a Household Member" opened with nobody added
					// yet: without a member the server would start it for the
					// buyer, who already holds it. Ask for the child instead.
					if ( ! isForSomeone && '1' === modal.dataset.subjectRequired && ! modal.dataset.memberClientId ) {
						throw new Error( ggPackageI18n( 'chooseMemberToBuy', 'Please add or choose the family member this membership is for.' ) );
					}

					// Phone gate (self-purchase only; gift buyers are exempt server-side and
					// the field's required flag is relaxed by the for-someone toggle).
					if ( ! isForSomeone ) {
						var purchaserPhoneEl = document.getElementById( 'gg-booking-purchaser-phone' );
						if ( purchaserPhoneEl && purchaserPhoneEl.hasAttribute( 'required' ) && '' === purchaserPhoneEl.value.trim() ) {
							throw new Error( ggPackageI18n( 'phoneToContinue', 'Please enter a phone number to continue.' ) );
						}
					}

					var paymentMethodId = null;
					var discount        = parseFloat( window.gatherGroveBooking.packageShop.discount || 0 );

					// On a sliding scale the LISTED price is not what gets
					// charged — the typed amount is. Reading `price` here asked
					// a family who had deliberately entered 0 for a card
					// anyway, on the one plan where owing nothing is the point.
					// A blank field still falls back to the listed price: the
					// staff-agreed rate never reaches the browser, so the
					// client cannot know it is zero and the server settles it.
					var typedAmount = parseFloat( modal.dataset.chosenAmount );
					var effective   = ( '1' === modal.dataset.pwywBand && ! isNaN( typedAmount ) )
						? typedAmount
						: price;

					var finalPrice = Math.max( 0, effective - discount );

					// An invoiced membership has no card by definition — that is
					// the entire point of the option — so skip the payment-method
					// step rather than failing on a card field that was never
					// mounted. The server enforces the same rule.
					var wantsInvoice = modal.dataset.collectionMethod === 'send_invoice';

					// Studio credit (1.182.0) — never for a gift (D7).
					var creditPlan  = isForSomeone ? { use: false, covers: false } : syncPackageCredit( modal );
					var creditCovers = creditPlan.covers && packageType !== 'membership';

					// Rule 252: paying a class pack another way — no card at all.
					var payWithPick   = document.querySelector( 'input[name="gg_pack_pay_with"]:checked' );
					var payWithChoice = ( payWithPick && packageType !== 'membership' && ! isForSomeone && finalPrice > 0 ) ? payWithPick.value : '';

					// Get Stripe payment method if final price > 0.
					if ( wantsInvoice ) {
						paymentMethodId = '';
					} else if ( payWithChoice ) {
						paymentMethodId = 'pay_later';
					} else if ( creditCovers ) {
						paymentMethodId = '';
					} else if ( finalPrice > 0 ) {
						var stripe      = window.gatherGroveBooking.packageShop.stripe;
						var pmElements  = window.gatherGroveBooking.packageShop.elements;
						if ( ! stripe || ! pmElements ) {
							throw new Error( ggPackageI18n( 'stripeUnavailable', 'Card payments are not available right now. Please try again later.' ) );
						}
						// Deferred-intent Elements must be submitted before a
						// PaymentMethod can be created from them — this is what
						// runs the Element's own validation and, for ACH, the
						// bank-selection flow. Its error is the buyer's to fix,
						// so it surfaces exactly like a card error always did.
						var submitResult = await pmElements.submit();
						if ( submitResult.error ) {
							throw submitResult.error;
						}
						var pm = await stripe.createPaymentMethod( { elements: pmElements } );
						if ( pm.error ) {
							throw pm.error;
						}
						paymentMethodId = pm.paymentMethod.id;
					} else {
						paymentMethodId = 'free';
					}

					var endpoint, body;

					if ( isForSomeone ) {
						var recipientName  = ( document.getElementById( 'gg-booking-recipient-name' ) || {} ).value || '';
						var recipientEmail = ( document.getElementById( 'gg-booking-recipient-email' ) || {} ).value || '';
						var forcePurchase  = ( document.getElementById( 'gg-booking-force-purchase' ) || {} ).checked || false;

						recipientName  = recipientName.trim();
						recipientEmail = recipientEmail.trim();

						if ( ! recipientEmail ) {
							throw new Error( ggPackageI18n( 'recipientEmailRequired', 'Please enter the recipient\'s email.' ) );
						}

						endpoint = packageType === 'membership' ? 'memberships/subscribe-for' : 'packages/purchase-for';
						body = {
							package_id:        packageId,
							payment_method_id: paymentMethodId,
							recipient_name:    recipientName,
							recipient_email:   recipientEmail,
							force:             forcePurchase
						};
						// Variable quantity (1.150.0): the gift carries the
						// unit count too; the server clamps it again.
						if ( modal.dataset.quantity ) {
							body.quantity = parseInt( modal.dataset.quantity, 10 );
						}
						if ( window.gatherGroveBooking.packageShop.promoId > 0 ) {
							body.promo_id = window.gatherGroveBooking.packageShop.promoId;
						}
						// Sliding scale: the gifter's chosen amount, same
						// band field as the self-purchase — subscribe-for and
						// purchase-for both validate it server-side.
						if ( modal.dataset.chosenAmount ) {
							body.chosen_amount = parseFloat( modal.dataset.chosenAmount );
						}
					} else {
						endpoint = packageType === 'membership' ? 'memberships/subscribe' : 'packages/purchase';
						body = {
							package_id:        packageId,
							payment_method_id: paymentMethodId
						};
						if ( payWithChoice ) {
							body.pay_with = payWithChoice;
						} else if ( creditPlan.use ) {
							body.use_balance = true;
						}
						// Variable quantity (1.150.0): only ever set for a pack
						// whose button carried data-variable-qty="1".
						if ( modal.dataset.quantity ) {
							body.quantity = parseInt( modal.dataset.quantity, 10 );
						}
						if ( window.gatherGroveBooking.packageShop.promoId > 0 ) {
							body.promo_id = window.gatherGroveBooking.packageShop.promoId;
						}

						// How they chose to pay. Sent only for memberships —
						// a class pack is a one-off with no cadence to choose.
						if ( packageType === 'membership' ) {
							if ( modal.dataset.cadence ) {
								body.cadence = modal.dataset.cadence;
							}
							if ( modal.dataset.collectionMethod ) {
								body.collection_method = modal.dataset.collectionMethod;
							}
							// Which household member this is for. Omitted for a
							// solo buyer, where the server defaults to them.
							if ( modal.dataset.memberClientId ) {
								body.member_client_id = modal.dataset.memberClientId;
							}
							// The session they chose to start at (1.266.0).
							if ( modal.dataset.startSessionId ) {
								body.start_session_id = parseInt( modal.dataset.startSessionId, 10 );
							}
							// Optional permissions picked for that person
							// (rule 247). Skipped ones send nothing.
							if ( 'membership' === packageType && window.GGOptionalConsents ) {
								var optConsents = window.GGOptionalConsents.answersFor(
									document.getElementById( 'gg-booking-package-opt-consents' ),
									parseInt( modal.dataset.memberClientId || '0', 10 ) || 0
								);
								if ( optConsents.length ) {
									body.consent_answers = optConsents;
								}
							}
						}

						// Sliding scale: the amount chosen, for ANY package
						// type — memberships resolve it in subscribe(), one-off
						// packs in purchase(). Only sent when a band was
						// rendered and the buyer actually entered a number; the
						// server holds it to the band and falls back to
						// agreed/suggested when absent (SlidingScale::amount_for).
						if ( modal.dataset.chosenAmount ) {
							body.chosen_amount = parseFloat( modal.dataset.chosenAmount );
						}

						// Include guest details if not logged in.
						if ( ! getConfig( 'isLoggedIn', false ) ) {
							body.guest_name  = ( document.getElementById( 'gg-booking-purchaser-name' ) || {} ).value || '';
							body.guest_email = ( document.getElementById( 'gg-booking-purchaser-email' ) || {} ).value || '';
						}

						// Forward the buyer's phone (booking.require_phone) — self
						// purchases only; the for-someone branch above omits it.
						var purchaserPhoneVal = ( document.getElementById( 'gg-booking-purchaser-phone' ) || {} ).value;
						if ( purchaserPhoneVal ) {
							body.guest_phone = purchaserPhoneVal.trim();
						}
					}

					// Forward the agreement acknowledgment for both for-self and
					// for-someone flows (the buyer agrees on the recipient's behalf).
					if ( modal.dataset.agreementRequired === '1' ) {
						body.agreed            = true;
						body.agreement_version = modal.dataset.agreementVersion || '';
					}

					// Pre-purchase intake (spec §4.4): the step must be complete
					// before we charge — UX only, the server enforces regardless.
					// Gift purchases are exempt (the recipient answers when they
					// book; server bypasses purchase-for the same way).
					var modalIntake = document.querySelector( '#gg-booking-package-intake-mount .gg-booking-intake' );
					if ( modalIntake && ! isForSomeone ) {
						var modalIntakeUuid = modalIntake.getAttribute( 'data-intake-entry-uuid' ) || '';
						if ( ! modalIntakeUuid ) {
							if ( errEl ) {
								errEl.textContent = ggPackageI18n( 'answerQuestionsPurchase', 'Please answer the questions above before purchasing.' );
							}
							modalIntake.scrollIntoView( { behavior: 'smooth', block: 'center' } );
							btn.disabled    = false;
							btn.textContent = ggPackageI18n( 'completePurchase', 'Complete Purchase' );
							return;
						}
						body.intake_entry_uuid = modalIntakeUuid;
					}

					var response = await fetch( getConfig( 'restUrl', '' ) + endpoint, {
						method:  'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce':   getConfig( 'nonce', '' )
						},
						body: JSON.stringify( body )
					} );

					var data = await response.json();

					if ( data.status === 'duplicate' ) {
						if ( errEl ) {
							errEl.textContent = data.message;
						}
						btn.disabled    = false;
						btn.textContent = ggPackageI18n( 'completePurchase', 'Complete Purchase' );
						return;
					}

					// Intake backstop (spec §4.4): the server refused for a
					// missing/invalid/consumed intake entry. Re-open the step so
					// the buyer can (re-)submit, then purchase again.
					if ( ! response.ok && data && data.code === 'gg_intake_required' ) {
						var staleIntake = document.querySelector( '#gg-booking-package-intake-mount .gg-booking-intake' );
						if ( staleIntake ) {
							staleIntake.setAttribute( 'data-intake-entry-uuid', '' );
							staleIntake.classList.remove( 'is-complete' );
							var siStatus = staleIntake.querySelector( '.gg-booking-intake-status' );
							var siForm   = staleIntake.querySelector( '.gg-booking-intake-form' );
							if ( siStatus ) { siStatus.style.display = 'none'; }
							if ( siForm )   { siForm.style.display = ''; }
							staleIntake.scrollIntoView( { behavior: 'smooth', block: 'center' } );
						}
						if ( errEl ) {
							errEl.textContent = data.message || 'Please answer the intake questions before purchasing.';
						}
						btn.disabled    = false;
						btn.textContent = ggPackageI18n( 'completePurchase', 'Complete Purchase' );
						return;
					}

					// A course package whose buyer still owes the studio waiver
					// (security audit M1): the course checkout's review page asks
					// for it. Nothing was charged; send them there.
					if ( ! response.ok && data && data.code === 'gg_course_checkout_required' && data.data && data.data.checkout_url ) {
						if ( errEl ) {
							errEl.textContent = data.message || '';
						}
						window.location.href = data.data.checkout_url;
						return;
					}

					// The code was refused (gg_promo_invalid) — on every package
					// and membership rail, before anything was charged or a
					// subscription started. Say so beside the code box and keep
					// its Remove button: the buyer removes the code (or fixes it)
					// and presses Complete Purchase again.
					if ( ! response.ok && data && data.code === 'gg_promo_invalid' ) {
						var refusedMsg      = data.message || ( getConfig( 'i18n', {} ).promoRefused || 'That promo code can no longer be used.' );
						var promoFeedbackEl = document.getElementById( 'gg-booking-promo-feedback-modal' );
						if ( promoFeedbackEl ) {
							promoFeedbackEl.textContent = refusedMsg;
							promoFeedbackEl.style.color = '#b91c1c';
						}
						if ( errEl ) {
							errEl.textContent = refusedMsg + ' ' + ( getConfig( 'i18n', {} ).promoRefusedHint || 'Nothing was charged. Remove the code to continue.' );
						}
						btn.disabled    = false;
						btn.textContent = ggPackageI18n( 'completePurchase', 'Complete Purchase' );
						return;
					}

					// The first payment needs confirming (the normal subscription
					// default_incomplete path, any 3DS pack purchase, and every
					// ACH debit). On a clean confirm the charge goes through —
					// remember that, because data.status stays 'requires_action'
					// and must NOT be read as a failure below.
					//
					// 🚨 `confirmCardPayment` was card-only, so it could not
					// confirm the very rails 1.116.0 exists to offer. The generic
					// `confirmPayment` covers card 3DS identically and ACH too.
					// `redirect: 'if_required'` keeps the in-page flow for
					// everything that does not genuinely need to leave the page,
					// so the success handling below still runs.
					//
					// ⚠️ An ACH confirm resolves with the PaymentIntent in
					// `processing`, NOT `succeeded` — the money lands days later.
					// That is a clean confirm and is treated as one: the
					// membership row is already written `pending`, AutoEnroll's
					// sweep covers `pending` so the child is enrolled today, and
					// the invoice webhook flips it `active` on settlement.
					// Credit + card (1.182.0): the card portion is a manual-
					// confirmation intent. Run the bank's check, then send the
					// purchase again with the confirmed intent — the server
					// verifies it and fulfils in that request.
					if ( data.status === 'requires_action' && data.client_secret && data.resubmit ) {
						var nextAction = await window.gatherGroveBooking.packageShop.stripe.handleNextAction( {
							clientSecret: data.client_secret
						} );
						if ( nextAction.error ) {
							throw nextAction.error;
						}
						body.payment_intent_id = data.payment_intent_id;
						delete body.payment_method_id;
						response = await fetch( getConfig( 'restUrl', '' ) + endpoint, {
							method:  'POST',
							credentials: 'same-origin',
							headers: {
								'Content-Type': 'application/json',
								'X-WP-Nonce':   getConfig( 'nonce', '' )
							},
							body: JSON.stringify( body )
						} );
						data = await response.json();
					}

					var confirmed       = false;
					var confirmedStatus = '';
					if ( data.status === 'requires_action' && data.client_secret && ! data.resubmit ) {
						var confirmResult = await window.gatherGroveBooking.packageShop.stripe.confirmPayment( {
							clientSecret: data.client_secret,
							redirect:     'if_required'
						} );
						if ( confirmResult.error ) {
							// Cancel booking to release seat.
							cancelBookingOnPaymentFailure( data.booking_id || null );
							throw confirmResult.error;
						}
						confirmed       = true;
						confirmedStatus = ( confirmResult.paymentIntent && confirmResult.paymentIntent.status ) || '';
					}

					// JS-state audit F3: a lapsed nonce (modal left open past the
					// nonce lifetime) or a dropped auth cookie previously fell
					// through to the generic "Purchase failed." dead-end. Route
					// it to the same login prompt the booking form uses; the
					// resume intent re-opens this package after the reload.
					if ( ! confirmed
						&& ( data.code === 'rest_cookie_invalid_nonce' || data.code === 'gg_pass_login_required' )
						&& handledAsLoginRequired( { ok: false, body: data }, { kind: 'membership', packageId: packageId } )
					) {
						btn.disabled    = false;
						btn.textContent = ggPackageI18n( 'completePurchase', 'Complete Purchase' );
						return;
					}

					var isSuccess = confirmed || [ 'success', 'active', 'incomplete', 'pending' ].indexOf( data.status ) !== -1;

					// Rule 252: reserved / owing — show how to pay and stay put so
					// the buyer can read it (no redirect).
					if ( data && 'pay_later' === data.status ) {
						var laterEl = document.getElementById( 'gg-booking-package-success' );
						if ( laterEl ) {
							var how   = data.instructions || {};
							var parts = [ '<p>' + ggEscapeHtml( data.message || '' ) + '</p>' ];
							if ( how.label ) {
								parts.push( '<p><strong>' + ggEscapeHtml( how.label ) + '</strong>' + ( how.recipient ? ': ' + ggEscapeHtml( how.recipient ) : '' ) + '</p>' );
							}
							if ( how.instructions ) {
								parts.push( '<p>' + ggEscapeHtml( how.instructions ) + '</p>' );
							}
							if ( how.note ) {
								parts.push( '<p>' + ggEscapeHtml( how.note ) + '</p>' );
							}
							if ( how.link ) {
								parts.push( '<p><a class="gg-booking-btn gg-booking-btn--secondary" target="_blank" rel="noopener" href="' + ggEscapeHtml( how.link ) + '">' + ggEscapeHtml( how.label || '' ) + '</a></p>' );
							}
							laterEl.innerHTML = parts.join( '' );
							laterEl.style.display = 'block';
						}
						btn.style.display = 'none';
						var laterDismiss = document.getElementById( 'gg-booking-package-dismiss' );
						if ( laterDismiss ) {
							laterDismiss.textContent = ggPackageI18n( 'close', 'Close' );
						}
						return;
					}

					if ( isSuccess ) {
						var shopRedirectUrl = getConfig( 'myAccountUrl', '' ) || '';
						var redirectHint    = shopRedirectUrl
							? ' <span class="gg-booking-redirect-hint">' + ggEscapeHtml( ggPackageI18n( 'redirectingShort', 'Taking you to your account…' ) ) + '</span>'
							: '';

						var successEl = document.getElementById( 'gg-booking-package-success' );
						if ( successEl ) {
							var recipientLabel = ( ( document.getElementById( 'gg-booking-recipient-name' ) || {} ).value || '' ).trim()
								|| ( ( document.getElementById( 'gg-booking-recipient-email' ) || {} ).value || '' ).trim()
								|| ggPackageI18n( 'recipientFallback', 'the recipient' );
							successEl.innerHTML = '<p>' + ggEscapeHtml(
								isForSomeone
									? ggPackageI18n( 'purchasedFor', 'Package purchased for %s! They will receive a welcome email shortly.' ).replace( '%s', recipientLabel )
									: ( 'membership' === packageType
										// "You're in" only once the first payment cleared: the
										// server settled it 'active', or the on-page confirm
										// came back 'succeeded'. A sub left pending (bank debit
										// still processing, or Stripe not yet sure) says so.
										? ( ( 'active' === data.status || 'succeeded' === confirmedStatus )
											? ggPackageI18n( 'membershipSuccess', 'You\'re in! Your membership is set up.' )
											: ggPackageI18n( 'membershipProcessing', 'Thanks! Your payment is processing. Your membership starts as soon as it clears, and we\'ll email your receipt.' ) )
										: ggPackageI18n( 'purchaseSuccess', 'Purchase successful! Your credits are ready.' ) )
							) + redirectHint + '</p>';
							successEl.style.display = 'block';
						}
						btn.style.display = 'none';
						var dismissBtn = document.getElementById( 'gg-booking-package-dismiss' );
						if ( dismissBtn ) {
							dismissBtn.textContent = ggPackageI18n( 'close', 'Close' );
						}

						setTimeout( function () {
							if ( shopRedirectUrl ) {
								window.location.href = shopRedirectUrl;
							} else {
								window.location.reload();
							}
						}, 2500 );
					} else {
						throw new Error( data.message || 'Purchase failed.' );
					}

				} catch ( err ) {
					if ( errEl ) {
						errEl.textContent = err.message || 'Something went wrong.';
					}
					btn.disabled    = false;
					btn.textContent = ggPackageI18n( 'completePurchase', 'Complete Purchase' );
				}
			} );
		}

		initRecipientEmailCheck();
	}

	// -----------------------------------------------------------------------
	// Real-time email check for buy-for-someone
	// -----------------------------------------------------------------------

	var emailCheckTimer = null;

	function initRecipientEmailCheck() {
		var emailInput = document.getElementById( 'gg-booking-recipient-email' );
		if ( ! emailInput ) {
			return;
		}

		emailInput.addEventListener( 'input', function () {
			clearTimeout( emailCheckTimer );
			var email     = this.value.trim();
			var statusEl  = document.getElementById( 'gg-booking-recipient-status' );
			var warningEl = document.getElementById( 'gg-booking-duplicate-warning' );
			var warningMsg = document.getElementById( 'gg-booking-duplicate-msg' );

			if ( ! email || email.indexOf( '@' ) === -1 ) {
				if ( statusEl ) {
					statusEl.textContent = '';
				}
				if ( warningEl ) {
					warningEl.style.display = 'none';
				}
				return;
			}

			if ( statusEl ) {
				statusEl.textContent = ggPackageI18n( 'checkingEmail', 'Checking…' );
				statusEl.style.color = '#6b7280';
			}

			emailCheckTimer = setTimeout( function () {
				var modal     = document.getElementById( 'gg-booking-package-purchase-modal' );
				var packageId = parseInt( modal ? modal.dataset.packageId : '0', 10 );

				fetch(
					getConfig( 'restUrl', '' ) + 'clients/check-email?email=' + encodeURIComponent( email ) + '&package_id=' + packageId,
					{
						credentials: 'same-origin',
						headers: { 'X-WP-Nonce': getConfig( 'nonce', '' ) }
					}
				)
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( data ) {
						if ( ! data.exists ) {
							if ( statusEl ) {
								statusEl.textContent = ggPackageI18n( 'newClientNote', 'New client \u2014 account will be created automatically' );
								statusEl.style.color = '#2563eb';
							}
							if ( warningEl ) {
								warningEl.style.display = 'none';
							}
						} else {
							if ( statusEl ) {
								statusEl.textContent = ggPackageI18n( 'existingClient', 'Existing client: %s' ).replace( '%s', data.name || email );
								statusEl.style.color = '#166534';
							}

							if ( data.owns ) {
								var pkgType = data.package_type || '';
								var msg = pkgType === 'membership'
									? ( data.name || email ) + ' already has an active membership of this type.'
									: ( data.name || email ) + ' already owns this pack with sessions remaining.';
								if ( warningMsg ) {
									warningMsg.textContent = msg;
								}
								if ( warningEl ) {
									warningEl.style.display = 'block';
								}
							} else {
								if ( warningEl ) {
									warningEl.style.display = 'none';
								}
							}
						}

						// Auto-fill name from existing client.
						if ( data.name ) {
							var nameField = document.getElementById( 'gg-booking-recipient-name' );
							if ( nameField && ! nameField.value ) {
								nameField.value = data.name;
							}
						}
					} )
					.catch( function () {
						if ( statusEl ) {
							statusEl.textContent = '';
						}
					} );
			}, 600 );
		} );
	}


	// -----------------------------------------------------------------------
	// Dynamic package loading
	// -----------------------------------------------------------------------

	/**
	 * Rebuilds the payment options dropdown based on packages returned from
	 * the available packages endpoint.
	 */
	/**
	 * Identity of a payment option — what "the same choice" means across a
	 * rebuild (#314): the method plus the pack / balance it points at.
	 */
	function paymentOptionKey( opt ) {
		if ( ! opt ) {
			return '';
		}
		var d = opt.dataset || {};
		return [ opt.value, d.packageId || '', d.clientPackageId || '', d.purchaseFor || '', d.balanceClientId || '' ].join( '|' );
	}

	function rebuildPaymentOptions( packages, dropinPrice, dropinLabel, balances, memberName ) {
		var liveSelect = document.getElementById( 'gg-booking-payment-select' );
		if ( ! liveSelect ) {
			return;
		}

		// #314: remember what is selected, and whether the PERSON chose it
		// (the key differs from the default this function last applied). A
		// still-available choice survives the refresh; only an automatic
		// default is re-decided.
		var prevOpt    = liveSelect.options[ liveSelect.selectedIndex ] || null;
		var prevKey    = paymentOptionKey( prevOpt );
		var userChose  = '' !== prevKey && prevKey !== ( liveSelect.dataset.ggAutoKey || '' );

		// Build into a DETACHED select, then touch the live one only if the
		// options actually changed — an identical refresh (the usual guest
		// email blur) must not re-render or shift the layout under a click.
		var select = document.createElement( 'select' );
		var existingDropinLive = liveSelect.querySelector( 'option[value="dropin"]' );
		if ( existingDropinLive ) {
			select.appendChild( existingDropinLive.cloneNode( true ) );
		}

		balances = balances || [];
		// Member mode: a household member \u2260 self is the booking target. In this
		// mode we offer the member's own credits + the payer's credits/balance to
		// spend on the member, but NOT "buy a new pack" (Phase 2 spends EXISTING
		// resources \u2014 a fresh pack is a card/drop-in purchase). memberName drives
		// the "use on {name}" labelling.
		var isMemberMode = !! ( memberName && memberName.length );

		// Preserve Pay-What-You-Want state (rule 135) before we clear the
		// select. The server-rendered drop-in option carries data-pwyw="1"
		// and a "sliding scale" label rather than a fixed price, and the
		// payment-select change handler keys the PWYW amount input's
		// visibility off that flag. Rebuilding the option without it makes
		// the input flash on load then hide as the package fetch resolves.
		var existingDropin = select.querySelector( 'option[value="dropin"]' );
		var dropinIsPwyw   = !! ( existingDropin && existingDropin.dataset.pwyw === '1' );
		var pwywLabel      = dropinIsPwyw ? existingDropin.textContent : '';

		// Clear existing options.
		select.innerHTML = '';

		// Rule 168: sessions_remaining is the total across every pack of this
		// package the client holds (the server spends them oldest-first), so
		// "5 left across 2 packs" — never one pack's count.
		function packLabel( pkg ) {
			var t         = getConfig( 'i18n', {} );
			var packs     = parseInt( pkg.pack_count || 1, 10 );
			var remaining = pkg.sessions_remaining !== null
				? ( packs > 1
					? ( t.packLeftAcross || '%1$s left across %2$s packs' ).replace( '%1$s', pkg.sessions_remaining ).replace( '%2$s', packs )
					: ( t.packLeft || '%s left' ).replace( '%s', pkg.sessions_remaining ) )
				: ( t.unlimited || 'Unlimited' );
			return pkg.title + ' \u2014 ' + remaining;
		}

		function addOwnedPack( group, pkg ) {
			var opt = document.createElement( 'option' );
			opt.value = 'package';
			opt.dataset.packageId = pkg.package_id;
			opt.dataset.clientPackageId = pkg.client_package_id;
			opt.dataset.isOwned = '1';
			opt.dataset.price = '0';
			opt.textContent = packLabel( pkg );
			group.appendChild( opt );
		}

		var owned = packages.filter( function ( p ) {
			return p.is_owned && p.is_valid;
		} );

		// Owned packs belonging to the booked person (self, or the member's own).
		var ownedSelfOrMember = owned.filter( function ( p ) { return p.owner !== 'payer'; } );
		if ( ownedSelfOrMember.length ) {
			var ownedGroup = document.createElement( 'optgroup' );
			ownedGroup.label = isMemberMode
				? ( memberName + '\u2019s ' + ( getConfig( 'i18n', {} ).credits || 'Credits' ) )
				: ( getConfig( 'i18n', {} ).yourCredits || 'Your Credits' );
			ownedSelfOrMember.forEach( function ( pkg ) { addOwnedPack( ownedGroup, pkg ); } );
			select.appendChild( ownedGroup );
		}

		// Owned packs belonging to the payer, spendable on the member (Phase 2).
		var ownedPayer = owned.filter( function ( p ) { return p.owner === 'payer'; } );
		if ( ownedPayer.length ) {
			var payerGroup = document.createElement( 'optgroup' );
			payerGroup.label = ( getConfig( 'i18n', {} ).yourCredits || 'Your Credits' )
				+ ( isMemberMode ? ' \u2014 ' + ( getConfig( 'i18n', {} ).useOn || 'use on' ) + ' ' + memberName : '' );
			ownedPayer.forEach( function ( pkg ) { addOwnedPack( payerGroup, pkg ); } );
			select.appendChild( payerGroup );
		}

		// Account-balance options (Phase 2). The server builds the full labels
		// (self / member's own / payer-spent-on-member) so we just render them.
		if ( balances.length ) {
			var balGroup = document.createElement( 'optgroup' );
			balGroup.label = getConfig( 'i18n', {} ).accountBalance || 'Account Balance';
			balances.forEach( function ( bal ) {
				var opt = document.createElement( 'option' );
				// 'balance' or 'balance_and_card' (credit + card, 1.182.0).
				opt.value = bal.value || 'balance';
				opt.dataset.price = dropinPrice;
				if ( bal.card_due !== undefined ) {
					opt.dataset.cardDue = bal.card_due;
				}
				if ( bal.balance !== undefined ) {
					opt.dataset.balance = bal.balance;
				}
				opt.dataset.creditDefault = bal.covers ? '1' : '0';
				opt.dataset.isOwned = '0';
				opt.dataset.balanceClientId = bal.balance_client_id;
				opt.dataset.balanceOwner = bal.owner || '';
				opt.textContent = bal.label;
				balGroup.appendChild( opt );
			} );
			select.appendChild( balGroup );
		}

		// Purchasable packs \u2014 buying a NEW pack in-flow.
		var purchasable = packages.filter( function ( p ) {
			if ( p.is_owned || ! p.is_valid ) {
				return false;
			}
			// Memberships never sell through purchase-and-book (rule 41): it
			// charges a one-time PaymentIntent, which would create the
			// membership as a self-exhausting pack with no subscription behind
			// it. The server rejects them with
			// gg_membership_requires_subscription. Those the viewer may START
			// in-flow render in the Subscribe group below instead
			// (subscribe-and-book); the rest keep the memberships-page signpost.
			return p.package_type !== 'membership';
		} );

		// Subscribe — memberships startable from here (server-decided:
		// subscribe_in_flow rides the /packages/available payload from the same
		// resolver the endpoint enforces). Self bookings only; when booking a
		// household member the server never flags one.
		var subscribable = packages.filter( function ( p ) {
			return p.package_type === 'membership' && ! p.is_owned && p.is_valid && p.subscribe_in_flow;
		} );

		function priceLabelFor( price ) {
			return parseFloat( price ) === 0
				? ( getConfig( 'i18n', {} ).free || 'Free' )
				: formatMoney( price );
		}

		function buyOption( pkg, purchaseFor, labelText ) {
			var opt = document.createElement( 'option' );
			opt.value = 'package';
			opt.dataset.packageId = pkg.package_id;
			opt.dataset.clientPackageId = '';
			opt.dataset.isOwned = '0';
			opt.dataset.price = pkg.price;
			opt.dataset.packageType = pkg.package_type || '';
			if ( purchaseFor ) {
				opt.dataset.purchaseFor = purchaseFor;
			}
			opt.textContent = labelText;
			return opt;
		}

		if ( purchasable.length ) {
			var buyGroup = document.createElement( 'optgroup' );
			buyGroup.label = getConfig( 'isLoggedIn', false )
				? ( getConfig( 'i18n', {} ).buyAPackage || 'Buy a Package' )
				: ( getConfig( 'i18n', {} ).availablePackages || 'Available Packages' );

			var forYou = getConfig( 'i18n', {} ).buyForYourself || 'buy for yourself';

			purchasable.forEach( function ( pkg ) {
				var priceLabel = priceLabelFor( pkg.price );
				if ( isMemberMode ) {
					// Two choices: own the pack on the member, or own it yourself
					// (reusable across the household).
					var forMember = ( getConfig( 'i18n', {} ).buyFor || 'buy for' ) + ' ' + memberName;
					buyGroup.appendChild( buyOption( pkg, 'member', pkg.title + ' \u2014 ' + forMember + ' (' + priceLabel + ')' ) );
					buyGroup.appendChild( buyOption( pkg, 'payer', pkg.title + ' \u2014 ' + forYou + ' (' + priceLabel + ')' ) );
				} else {
					buyGroup.appendChild( buyOption( pkg, '', pkg.title + ' \u2014 ' + priceLabel ) );
				}
			} );

			select.appendChild( buyGroup );
		}

		if ( subscribable.length && ! isMemberMode ) {
			var subGroup = document.createElement( 'optgroup' );
			subGroup.label = getConfig( 'i18n', {} ).subscribe || 'Subscribe';

			subscribable.forEach( function ( pkg ) {
				var opt = document.createElement( 'option' );
				opt.value = 'subscribe';
				opt.dataset.packageId = pkg.package_id;
				opt.dataset.clientPackageId = '';
				opt.dataset.isOwned = '0';
				opt.dataset.price = pkg.price;
				opt.dataset.packageType = 'membership';
				opt.dataset.billingSuffix = pkg.billing_suffix || '';
				// "$X/month" — the suffix is the server's cadence label.
				opt.textContent = pkg.title + ' — ' + priceLabelFor( pkg.price ) + ( pkg.billing_suffix || '' );
				subGroup.appendChild( opt );
			} );

			select.appendChild( subGroup );
		}

		// Always add drop-in option last.
		var dropinGroup = document.createElement( 'optgroup' );
		dropinGroup.label = getConfig( 'i18n', {} ).payNow || 'Pay Now';

		var dropinOpt = document.createElement( 'option' );
		dropinOpt.value = 'dropin';
		dropinOpt.dataset.price = dropinPrice;

		if ( dropinIsPwyw ) {
			// Re-flag the option so the change handler keeps the PWYW amount
			// input visible, and reuse the server-rendered "pay what you
			// want" label (no fixed price shown).
			dropinOpt.dataset.pwyw = '1';
			dropinOpt.textContent  = pwywLabel || ( dropinLabel || 'Drop-in' );
		} else {
			var dropinPriceLabel = parseFloat( dropinPrice ) === 0
				? ( getConfig( 'i18n', {} ).free || 'Free' )
				: formatMoney( dropinPrice );

			dropinOpt.textContent = ( dropinLabel || 'Drop-in' ) + ' \u2014 ' + dropinPriceLabel;
		}

		dropinGroup.appendChild( dropinOpt );
		select.appendChild( dropinGroup );

		// Unchanged options: keep the live select exactly as it is (and the
		// person's selection with it) — no re-render, no change event (#314).
		if ( select.innerHTML === liveSelect.innerHTML ) {
			return;
		}

		// Swap the new options into the live select.
		liveSelect.innerHTML = '';
		while ( select.firstChild ) {
			liveSelect.appendChild( select.firstChild );
		}
		select = liveSelect;

		// A choice the person made that is still on offer survives (#314).
		if ( userChose ) {
			var kept = null;
			Array.prototype.forEach.call( select.options, function ( opt ) {
				if ( ! kept && paymentOptionKey( opt ) === prevKey ) {
					kept = opt;
				}
			} );
			if ( kept ) {
				kept.selected = true;
				select.dispatchEvent( new Event( 'change' ) );
				return;
			}
		}

		// Set smart default selection.
		// Priority:
		//   1. First owned package (credits ready)
		//   2. Drop-in (safest default)
		//   Never default to purchasable package.

		var allOptions = select.querySelectorAll(
			'option'
		);
		var defaultOption = null;

		// Prefer first owned package.
		allOptions.forEach( function( opt ) {
			if ( ! defaultOption
				&& opt.dataset.isOwned === '1'
			) {
				defaultOption = opt;
			}
		} );

		// Then studio credit (1.182.0): a client holding credit — a redeemed
		// gift card, a refund — spends it by default instead of reaching for a
		// card. The server lists credit + card first when the credit is partial.
		if ( ! defaultOption ) {
			allOptions.forEach( function( opt ) {
				if ( ! defaultOption
					&& opt.dataset.creditDefault === '1'
					&& ( opt.dataset.balanceOwner || 'self' ) !== 'payer'
				) {
					defaultOption = opt;
				}
			} );
		}

		// Fall back to drop-in.
		if ( ! defaultOption ) {
			allOptions.forEach( function( opt ) {
				if ( ! defaultOption
					&& opt.value === 'dropin'
				) {
					defaultOption = opt;
				}
			} );
		}

		if ( defaultOption ) {
			defaultOption.selected = true;
		}
		// What WE picked — a later rebuild may re-decide it (see userChose).
		select.dataset.ggAutoKey = paymentOptionKey( defaultOption );

		// Trigger change to update Stripe
		// card visibility.
		select.dispatchEvent(
			new Event( 'change' )
		);
	}

	/**
	 * Fetches available packages for the current session + email and rebuilds
	 * the payment dropdown.
	 */
	function loadAvailablePackages( email, bookForClientId, memberName ) {
		var sessionEl = document.getElementById( 'gg-booking-session-id' );
		var sessionId = sessionEl ? sessionEl.value : '';

		if ( ! sessionId ) {
			return;
		}

		// Use config (window.gatherGroveBooking) not gatherGrove (Frontend.php),
		// but keep the legacy object as a fallback.
		var restUrl = getConfig( 'restUrl', '' )
			|| ( window.gatherGrove && window.gatherGrove.restUrl )
			|| '';

		if ( ! restUrl ) {
			return;
		}

		var nonce = getConfig( 'nonce', '' )
			|| ( window.gatherGrove && window.gatherGrove.nonce )
			|| ''
			|| '';

		var url = restUrl + 'packages/available?session_id=' + encodeURIComponent( sessionId );

		if ( email ) {
			url += '&email=' + encodeURIComponent( email.toLowerCase() );
		}

		// Family Accounts (Phase 2) — re-resolve funding for a household member.
		if ( bookForClientId && parseInt( bookForClientId, 10 ) > 0 ) {
			url += '&book_for_client_id=' + encodeURIComponent( parseInt( bookForClientId, 10 ) );
		}

		var load = fetch( url, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': nonce }
		} )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( data ) {
				if ( data && data.packages ) {
					var args = [
						data.packages,
						getConfig( 'dropinPrice', 0 ),
						getConfig( 'dropinLabel', 'Drop-in' ),
						data.balances || [],
						memberName || ''
					];
					// #314: never re-render under a press on Confirm Booking —
					// a layout shift between mousedown and mouseup eats the
					// click. Applied the moment the press ends.
					if ( paymentRebuildHold.active ) {
						paymentRebuildHold.queued = args;
					} else {
						rebuildPaymentOptions.apply( null, args );
					}
				}
			} )
			.catch( function () {
				// Silent fail — keep existing server-rendered options.
			} );

		pendingPackageLoad = load;
		load.then( function () {
			if ( pendingPackageLoad === load ) {
				pendingPackageLoad = null;
			}
		} );
		return load;
	}

	/** The in-flight packages/available refresh, if any (#314). */
	var pendingPackageLoad = null;

	/** Holds a payment-options rebuild while Confirm Booking is pressed (#314). */
	var paymentRebuildHold = { active: false, queued: null };

	function releasePaymentRebuild() {
		setTimeout( function () {
			paymentRebuildHold.active = false;
			var queued = paymentRebuildHold.queued;
			paymentRebuildHold.queued = null;
			if ( queued ) {
				rebuildPaymentOptions.apply( null, queued );
			}
		}, 0 );
	}

	// -----------------------------------------------------------------------
	// Shared helpers
	// -----------------------------------------------------------------------

	function parseResponse( response ) {
		return response.json().then( function ( body ) {
			return { ok: response.ok, status: response.status, body: body };
		} );
	}

	/**
	 * Shows a booking error. `body` (optional) is the REST error body: when
	 * it is the membership-required refusal (BookingsController,
	 * `data.error_code === 'membership_required'`) and the studio has a
	 * Memberships page, a "Get a membership" link follows the message, so
	 * the 403 has a next step instead of a dead end (1.262.0).
	 */
	function showInlineError( feedback, message, body ) {
		var errorEl = document.getElementById( 'gg-booking-errors' );
		if ( errorEl ) {
			errorEl.textContent = message;
			errorEl.style.display = 'block';
			var data = body && body.data ? body.data : null;
			if ( data && 'membership_required' === data.error_code && data.memberships_url ) {
				var cta       = document.createElement( 'a' );
				cta.className = 'gg-booking-btn gg-booking-btn--secondary gg-booking-errors__cta';
				cta.href      = String( data.memberships_url );
				cta.textContent = getConfig( 'i18n', {} ).getMembership || 'Get a membership';
				errorEl.appendChild( document.createTextNode( ' ' ) );
				errorEl.appendChild( cta );
			}
		}
	}

	function getValue( form, name ) {
		var el = form.querySelector( '[name="' + name + '"]' );
		return el ? el.value : '';
	}

	function setSubmitting( btn, submitting ) {
		if ( ! btn ) {
			return;
		}
		btn.disabled = submitting;
		if ( submitting ) {
			btn.dataset.originalText = btn.textContent;
			btn.innerHTML = '<span class="gg-booking-spinner"></span> ' + ( getConfig( 'i18n', {} ).submitting || 'Processing\u2026' );
		} else if ( btn.dataset.originalText ) {
			btn.textContent = btn.dataset.originalText;
		}
	}

	function clearFeedback( el ) {
		if ( el ) {
			el.className = 'gg-booking-booking-form__feedback';
			el.textContent = '';
		}
	}

	// -----------------------------------------------------------------------
	// Boot
	// -----------------------------------------------------------------------

	// Public bridge for the modal host (A1c). Exposed unconditionally so it's
	// available even on pages that carry no on-page booking form (e.g. a
	// schedule page where the form only ever lives inside the modal).
	window.GGBookingForm = {
		mount:    mountBookingForm,
		teardown: teardownBookingForm
	};

	// Shared household control wiring. The enrollment panel is a separate IIFE
	// (below) but renders the same HouseholdSelector "+ Add a family member"
	// markup, so expose the generic add-member wiring for it to reuse — keeping
	// one implementation of the toggle reveal + household REST add.
	window.GGHousehold = window.GGHousehold || {};
	window.GGHousehold.wireMemberAdd = initMemberAdd;

	// Membership-gate request-access form (server-rendered by
	// render_membership_gate_request; endpoint + nonce ride data attributes so
	// this works on gate-only pages with no booking-form config). Delegated so
	// it also covers gates rendered inside the booking modal after load.
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target.closest ? e.target.closest( '.gg-booking-membership-gate__request-form' ) : null;
		if ( ! form ) {
			return;
		}
		e.preventDefault();

		var feedback = form.querySelector( '.gg-booking-membership-gate__request-feedback' );
		var button   = form.querySelector( 'button[type="submit"]' );
		var noteEl   = form.querySelector( '[name="note"]' );
		var phoneEl  = form.querySelector( '[name="guest_phone"]' );

		// Who the access is for. The panel renders a hidden input when there is
		// only one candidate and radios when there are several, so one lookup
		// covers both; omitting it means "myself" and the server defaults the
		// same way. The server re-checks it against can_manage() regardless —
		// this value is a convenience, never the authorisation.
		var forEl = form.querySelector( '[name="for_client_id"]:checked' )
			|| form.querySelector( 'input[type="hidden"][name="for_client_id"]' );

		var payload = { package_id: parseInt( form.dataset.packageId, 10 ) || 0 };
		if ( forEl && parseInt( forEl.value, 10 ) > 0 ) {
			payload.for_client_id = parseInt( forEl.value, 10 );
		}
		if ( noteEl && noteEl.value ) {
			payload.note = noteEl.value;
		}
		if ( phoneEl && phoneEl.value ) {
			payload.guest_phone = phoneEl.value;
		}

		if ( button ) {
			button.disabled = true;
		}
		if ( feedback ) {
			feedback.textContent = '';
			feedback.classList.remove( 'gg-booking-membership-gate__request-feedback--error' );
		}

		fetch( form.dataset.endpoint, {
			method:      'POST',
			credentials: 'same-origin',
			headers:     { 'Content-Type': 'application/json', 'X-WP-Nonce': form.dataset.nonce },
			body:        JSON.stringify( payload )
		} )
			.then( function ( r ) { return r.json().then( function ( body ) { return { ok: r.ok, body: body }; } ); } )
			.then( function ( res ) {
				var msg = ( res.body && res.body.message ) || '';
				if ( res.ok && res.body && ( res.body.status === 'requested' || res.body.status === 'exists' || res.body.status === 'duplicate' ) ) {
					var done = document.createElement( 'p' );
					done.className   = 'gg-booking-membership-gate__request-state';
					done.textContent = msg || 'Your access request has been submitted.';
					form.replaceWith( done );
					return;
				}
				if ( feedback ) {
					feedback.textContent = msg || 'Could not submit your request. Please try again.';
					feedback.classList.add( 'gg-booking-membership-gate__request-feedback--error' );
				}
				if ( button ) {
					button.disabled = false;
				}
			} )
			.catch( function () {
				if ( feedback ) {
					feedback.textContent = ggPackageI18n( 'requestSubmitError', 'Could not submit your request. Please try again.' );
					feedback.classList.add( 'gg-booking-membership-gate__request-feedback--error' );
				}
				if ( button ) {
					button.disabled = false;
				}
			} );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Enrollment IIFE (self-contained per rule 81)
// Handles the course-level "Enroll in this course" panel rendered by
// BookingFormWidget when the resolved session belongs to an enrollment-mode
// class. Independent of the per-session booking flow above — different form,
// different endpoint, different Stripe element id.
// =============================================================================
( function () {
	'use strict';

	// The booking i18n (gatherGroveBooking.i18n, Frontend\\Assets) — this IIFE
	// has no getConfig() of its own (rule 81: self-contained).
	function ggT( key, fallback ) {
		var c = window.gatherGroveBooking;
		return ( c && c.i18n && c.i18n[ key ] ) || fallback;
	}

	// Enrollment card element most recently mounted — tracked so the modal
	// host can unmount it on close (Modal Arc, Phase 3a A1c).
	var enrollmentCard = null;

	function init() {
		var form = document.getElementById( 'gg-booking-enrollment-form' );
		if ( ! form ) {
			return;
		}

		var config = window.gatherGroveBooking;
		if ( ! config ) {
			return;
		}

		// Family Accounts — wire the inline "+ Add a family member" control so an
		// enrolling parent can add and pick a household member. The member radios
		// and the submit payload (book_for_client_id, above) work natively; only
		// the add-member mini-form needs JS, which the booking IIFE exposes via
		// GGHousehold.wireMemberAdd (the enrollment panel is its own IIFE and the
		// booking form is absent for enrollment-mode sessions, so initMemberSelector
		// never ran here — that's why the toggle did nothing). No booking-specific
		// payment re-resolution is wired: the course price is fixed per enrollment.
		var memberSelector = form.querySelector( '.gg-booking-member-selector' );
		if ( memberSelector && window.GGHousehold && typeof window.GGHousehold.wireMemberAdd === 'function' ) {
			window.GGHousehold.wireMemberAdd( memberSelector, form );
		}

		var classId      = parseInt( form.getAttribute( 'data-class-id' ) || '0', 10 );
		var isLoggedIn   = form.getAttribute( 'data-logged-in' ) === '1';
		var panel        = form.closest( '.gg-booking-enrollment-panel' );
		var coursePrice  = panel ? parseFloat( panel.getAttribute( 'data-course-price' ) || '0' ) : 0;
		// Pay-What-You-Want (rule 135): when on, a chosen_amount input drives the
		// charge, so payment is required even when the base course price is $0
		// (the server clamps the floor to $0.50). The chosen amount is forwarded
		// in the payload below; a blank value lets the server fall back to the
		// suggested course price.
		var pwywEnabled  = panel ? panel.getAttribute( 'data-pwyw' ) === '1' : false;
		var paymentRequired = coursePrice > 0 || pwywEnabled;

		var stripe      = null;
		var cardElement = null;

		if ( paymentRequired && config.stripePublishableKey && typeof Stripe !== 'undefined' ) {
			stripe = Stripe( config.stripePublishableKey );
			var elements = stripe.elements();
			cardElement  = elements.create( 'card' );
			cardElement.mount( '#gg-booking-enrollment-card-element' );
			enrollmentCard = cardElement; // for modal teardown (A1c)
			cardElement.on( 'change', function ( ev ) {
				var errEl = document.getElementById( 'gg-booking-enrollment-card-errors' );
				if ( errEl ) {
					errEl.textContent = ev.error ? ev.error.message : '';
				}
			} );
		}

		// One code box (1.182.0 gift cards, 1.218.0 promo codes) + studio
		// credit. A gift card is redeemed into the buyer's credit (shared
		// handler); a promo code is validated as 'courses' against this class
		// and, when valid, lowers what is due — the server re-validates it from
		// the code alone on submit (rule 68), so the amount shown here is a
		// preview, never an instruction.
		var creditRow    = document.getElementById( 'gg-booking-enrollment-credit' );
		var useCreditEl  = document.getElementById( 'gg-booking-enrollment-use-credit' );
		var giftApplyEl  = document.getElementById( 'gg-booking-enrollment-gift-apply' );
		var giftCodeEl   = document.getElementById( 'gg-booking-enrollment-gift-code' );
		var giftFbEl     = document.getElementById( 'gg-booking-enrollment-gift-feedback' );
		var priceValueEl = panel ? panel.querySelector( '.gg-booking-enrollment-panel__price-value' ) : null;
		var priceValueText = priceValueEl ? priceValueEl.textContent : '';
		var submitBtnEl  = document.getElementById( 'gg-booking-enrollment-submit' );
		var submitLabel  = submitBtnEl ? submitBtnEl.textContent : '';
		// { code, total, discount, label } once a promo code is applied.
		var appliedPromo = null;

		function enrollI18n( key, fallback ) {
			return ( config.i18n && config.i18n[ key ] ) || fallback;
		}

		function enrollMoney( amount ) {
			return window.GGGiftCardCode
				? window.GGGiftCardCode.money( amount )
				: ( window.ggFormatMoney ? window.ggFormatMoney( amount ) : ( config.currencySymbol || '$' ) + parseFloat( amount ).toFixed( 2 ) );
		}

		// What the course costs before any code: the chosen amount on a
		// pay-what-you-want course, else the course price.
		function enrollBase() {
			if ( pwywEnabled ) {
				var chosenEl = document.getElementById( 'gg-booking-enrollment-chosen-amount' );
				var chosen   = chosenEl ? parseFloat( chosenEl.value ) : NaN;
				return isNaN( chosen ) ? coursePrice : chosen;
			}
			return coursePrice;
		}

		// What is due now — after a promo code, when one is applied.
		function enrollDue() {
			return appliedPromo ? appliedPromo.total : enrollBase();
		}

		// The price line, the submit button and the code feedback follow the
		// applied code; removing it puts every one back exactly as rendered.
		function renderEnrollPromo() {
			if ( priceValueEl ) {
				priceValueEl.textContent = '';
				if ( appliedPromo ) {
					var was = document.createElement( 's' );
					was.className   = 'gg-booking-enrollment-panel__price-was';
					was.textContent = priceValueText;
					priceValueEl.appendChild( was );
					priceValueEl.appendChild( document.createTextNode( ' ' + enrollMoney( appliedPromo.total ) ) );
				} else {
					priceValueEl.textContent = priceValueText;
				}
			}
			if ( submitBtnEl && ! pwywEnabled ) {
				if ( ! appliedPromo ) {
					submitBtnEl.textContent = submitLabel;
				} else if ( appliedPromo.total <= 0 ) {
					submitBtnEl.textContent = enrollI18n( 'enrollFree', 'Enroll for Free' );
				} else {
					submitBtnEl.textContent = enrollI18n( 'enrollFor', 'Enroll — %s' ).replace( '%s', enrollMoney( appliedPromo.total ) );
				}
			}
			if ( giftFbEl ) {
				giftFbEl.textContent = '';
				if ( appliedPromo ) {
					giftFbEl.style.color = '#166534';
					var msg = appliedPromo.total <= 0
						? enrollI18n( 'coursePromoFree', 'Your code covers the whole course — no payment needed.' )
						: enrollI18n( 'coursePromoApplied', '%1$s applied — %2$s. New total: %3$s' )
							.replace( '%1$s', appliedPromo.code )
							.replace( '%2$s', appliedPromo.label || ( '−' + enrollMoney( appliedPromo.discount ) ) )
							.replace( '%3$s', enrollMoney( appliedPromo.total ) );
					giftFbEl.appendChild( document.createTextNode( msg + ' ' ) );
					var removeBtn = document.createElement( 'button' );
					removeBtn.type      = 'button';
					removeBtn.className = 'gg-booking-promo-remove';
					removeBtn.textContent = enrollI18n( 'removeCode', 'Remove' );
					removeBtn.addEventListener( 'click', function () {
						appliedPromo = null;
						if ( giftCodeEl ) {
							giftCodeEl.disabled = false;
							giftCodeEl.value    = '';
						}
						if ( giftApplyEl ) {
							giftApplyEl.disabled = false;
						}
						renderEnrollPromo();
						syncEnrollCredit();
					} );
					giftFbEl.appendChild( removeBtn );
				}
			}
			if ( giftCodeEl ) {
				giftCodeEl.disabled = !! appliedPromo;
			}
			if ( giftApplyEl ) {
				giftApplyEl.disabled = !! appliedPromo;
			}
		}

		function syncEnrollCredit() {
			var none    = { use: false, covers: false };
			var cardRow = document.getElementById( 'gg-booking-enrollment-card-row' );
			var due     = enrollDue();
			// A code that covers the whole course needs no card and no credit.
			if ( appliedPromo && due <= 0 ) {
				if ( creditRow ) { creditRow.style.display = 'none'; }
				if ( cardRow ) { cardRow.style.display = 'none'; }
				return none;
			}
			if ( ! creditRow || ! window.GGGiftCardCode ) {
				if ( cardRow ) { cardRow.style.display = ''; }
				return none;
			}
			var balance = parseFloat( creditRow.dataset.balance || '0' );
			if ( balance <= 0 || due <= 0 ) {
				creditRow.style.display = 'none';
				if ( cardRow ) { cardRow.style.display = ''; }
				return none;
			}
			creditRow.style.display = '';
			var use      = useCreditEl ? useCreditEl.checked : true;
			var portions = window.GGGiftCardCode.portions( due, balance );
			var money    = window.GGGiftCardCode.money;
			var i18n     = config.i18n || {};
			var labelEl  = document.getElementById( 'gg-booking-enrollment-credit-label' );
			var sumEl    = document.getElementById( 'gg-booking-enrollment-credit-summary' );
			if ( labelEl ) {
				labelEl.textContent = ( i18n.useCredit || 'Use my studio credit' ) + ' (' + money( balance ) + ' ' + ( i18n.available || 'available' ) + ')';
			}
			if ( sumEl ) {
				if ( ! use || portions.mode === 'card' ) {
					sumEl.textContent = '';
				} else if ( portions.mode === 'balance' ) {
					sumEl.textContent = ( i18n.creditCoversAll || 'Your credit covers the whole %s — no card needed.' ).replace( '%s', money( due ) );
				} else {
					sumEl.textContent = ( i18n.creditSplit || 'Credit −%1$s · Card %2$s' ).replace( '%1$s', money( portions.balance ) ).replace( '%2$s', money( portions.card ) );
				}
			}
			var covers = use && portions.mode === 'balance';
			if ( cardRow ) {
				cardRow.style.display = covers ? 'none' : '';
			}
			return { use: use && portions.mode !== 'card', covers: covers };
		}

		if ( useCreditEl ) {
			useCreditEl.addEventListener( 'change', syncEnrollCredit );
		}
		var chosenAmountEl = document.getElementById( 'gg-booking-enrollment-chosen-amount' );
		if ( chosenAmountEl ) {
			chosenAmountEl.addEventListener( 'input', function () {
				// A code is priced for the amount it was applied to: changing
				// the amount takes it off, with a word why — the same as
				// changing the seats on a drop-in — so the total shown is never
				// one the server will not charge.
				if ( appliedPromo ) {
					appliedPromo = null;
					if ( giftCodeEl ) {
						giftCodeEl.value = '';
					}
					renderEnrollPromo();
					if ( giftFbEl ) {
						giftFbEl.textContent = enrollI18n( 'courseAmountChanged', 'The amount changed — apply your code again.' );
						giftFbEl.style.color = '';
					}
				}
				syncEnrollCredit();
			} );
		}
		if ( giftApplyEl && giftCodeEl && giftFbEl && window.GGGiftCardCode ) {
			giftApplyEl.addEventListener( 'click', function () {
				var typedEmailEl = document.getElementById( 'gg-booking-enrollment-email' );
				var base = enrollBase();
				window.GGGiftCardCode.apply( giftCodeEl, giftApplyEl, giftFbEl, Math.max( 0.5, base ), function ( data ) {
					// A valid promo code. On a sliding-scale course it discounts
					// the amount the buyer chose (1.260.0 — it used to be
					// refused), as on a drop-in; the server re-derives it.
					var total = Math.max( 0, parseFloat( data.final_amount ) || 0 );
					// Same rounding as the server: under Stripe's 50¢ floor is free.
					if ( total > 0 && total < 0.5 ) {
						total = 0;
					}
					appliedPromo = {
						code:     giftCodeEl.value.trim().toUpperCase(),
						total:    Math.round( total * 100 ) / 100,
						discount: Math.max( 0, base - total ),
						label:    data.label || ''
					};
					renderEnrollPromo();
					syncEnrollCredit();
				}, {
					context: 'courses',
					classId: classId,
					email:   typedEmailEl ? typedEmailEl.value.trim() : ''
				} );
			} );
		}
		document.addEventListener( 'gg:credit-updated', function ( e ) {
			if ( creditRow && e.detail ) {
				creditRow.dataset.balance = String( e.detail.balance );
				if ( useCreditEl ) { useCreditEl.checked = true; }
				syncEnrollCredit();
			}
		} );
		syncEnrollCredit();

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			submit();
		} );

		// Waiver FIRST (1.205.0, #313, rule 175): details → waiver → payment.
		var waiverFirst = null;
		if ( '1' === form.getAttribute( 'data-gg-waiver-first' ) && window.GGWaiverFormStep && window.GGWaiverFormStep.gate ) {
			var enrollTarget = function () {
				var r = form.querySelector( 'input[name="book_for_client_id"]:checked' );
				return r && parseInt( r.value, 10 ) > 0 ? parseInt( r.value, 10 ) : 0;
			};
			waiverFirst = window.GGWaiverFormStep.gate( {
				root:    form,
				form:    form,
				anchor:  document.getElementById( 'gg-booking-enrollment-pwyw-wrapper' )
					|| form.querySelector( '.gg-booking-enrollment-giftcode' )
					|| document.getElementById( 'gg-booking-enrollment-card-row' )
					|| form.querySelector( '.gg-booking-enrollment-form__actions' ),
				payment: function () {
					return [
						document.getElementById( 'gg-booking-enrollment-pwyw-wrapper' ),
						form.querySelector( '.gg-booking-enrollment-giftcode' ),
						document.getElementById( 'gg-booking-enrollment-credit' ),
						document.getElementById( 'gg-booking-enrollment-card-row' ),
						form.querySelector( '.gg-booking-enrollment-form__actions' )
					];
				},
				params: function () {
					return { context: 'class', id: classId, book_for_client_id: enrollTarget() };
				},
				email: function () {
					var el = document.getElementById( 'gg-booking-enrollment-email' );
					return el ? el.value.trim() : '';
				},
				isLoggedIn: isLoggedIn,
				validate: function () {
					var fields = form.querySelectorAll( 'input[required]' );
					for ( var i = 0; i < fields.length; i++ ) {
						if ( fields[ i ].closest( '[data-gg-payment]' ) || fields[ i ].disabled ) {
							continue;
						}
						if ( ! fields[ i ].checkValidity() ) {
							fields[ i ].reportValidity();
							return false;
						}
					}
					return true;
				},
				restUrl: config.restUrl,
				nonce:   config.nonce,
				i18n:    config.i18n || {}
			} );
			var enrollEmailEl = document.getElementById( 'gg-booking-enrollment-email' );
			if ( enrollEmailEl ) {
				enrollEmailEl.addEventListener( 'change', waiverFirst.identityChanged );
			}
			form.addEventListener( 'change', function ( e ) {
				if ( e.target && 'book_for_client_id' === e.target.name ) {
					waiverFirst.refresh().then( waiverFirst.identityChanged );
				}
			} );
		}

		function submit() {
			var feedback = document.getElementById( 'gg-booking-enrollment-feedback' );
			var submitBtn = document.getElementById( 'gg-booking-enrollment-submit' );
			if ( waiverFirst && waiverFirst.pending() ) {
				if ( waiverFirst.blockedMessage() ) {
					showError( feedback, waiverFirst.blockedMessage() );
				} else {
					waiverFirst.start();
				}
				return;
			}
			setButtonState( submitBtn, true );
			clearFeedback( feedback );

			var payload = {
				class_id: classId,
			};

			if ( pwywEnabled ) {
				var chosenEl = document.getElementById( 'gg-booking-enrollment-chosen-amount' );
				if ( chosenEl && chosenEl.value !== '' ) {
					payload.chosen_amount = chosenEl.value;
				}
			}

			// Promo code (1.218.0): the CODE only — the server re-derives the
			// discount from it (rule 68).
			if ( appliedPromo ) {
				payload.promo_code = appliedPromo.code;
			}

			if ( ! isLoggedIn ) {
				var nameEl  = document.getElementById( 'gg-booking-enrollment-name' );
				var emailEl = document.getElementById( 'gg-booking-enrollment-email' );
				payload.guest_name  = nameEl ? nameEl.value.trim() : '';
				payload.guest_email = emailEl ? emailEl.value.trim() : '';
				if ( ! payload.guest_email ) {
					showError( feedback, ggT( 'enterEmail', 'Please enter your email address.' ) );
					setButtonState( submitBtn, false );
					return;
				}
			}

			// Phone — forwarded + required when the studio renders the field
			// (booking.require_phone). The server re-enforces; this is UX.
			var enrollPhoneEl = document.getElementById( 'gg-booking-enrollment-phone' );
			if ( enrollPhoneEl ) {
				payload.guest_phone = enrollPhoneEl.value.trim();
				if ( enrollPhoneEl.hasAttribute( 'required' ) && ! payload.guest_phone ) {
					showError( feedback, ggT( 'enterPhone', 'Please enter a phone number.' ) );
					setButtonState( submitBtn, false );
					enrollPhoneEl.focus();
					return;
				}
			}

			// Family Accounts — enrol a managed household member when one is picked
			// (defaults to Myself, value 0). The server re-verifies can_manage.
			var enrollMemberRadio = form.querySelector( 'input[name="book_for_client_id"]:checked' );
			if ( enrollMemberRadio && parseInt( enrollMemberRadio.value, 10 ) > 0 ) {
				payload.book_for_client_id = parseInt( enrollMemberRadio.value, 10 );
			}

			// Waiver FIRST (#313): signed before payment → on the first POST.
			if ( waiverFirst ) {
				waiverFirst.apply( payload );
			}

			// Nothing to pay: a free course, or a code that covers all of it.
			if ( ! paymentRequired || ( appliedPromo && enrollDue() <= 0 ) ) {
				postEnrollment( payload, feedback, submitBtn );
				return;
			}

			// Studio credit: covers it all → no card at all; partial → the
			// card below pays the rest.
			var enrollCredit = syncEnrollCredit();
			if ( enrollCredit.use ) {
				payload.use_balance = true;
			}
			if ( enrollCredit.covers ) {
				postEnrollment( payload, feedback, submitBtn );
				return;
			}

			if ( ! stripe || ! cardElement ) {
				showError( feedback, ggT( 'paymentNotConfigured', 'Card payments are not available right now. Please try again later.' ) );
				setButtonState( submitBtn, false );
				return;
			}

			stripe.createPaymentMethod( { type: 'card', card: cardElement } )
				.then( function ( pmResult ) {
					if ( pmResult.error ) {
						showError( feedback, pmResult.error.message );
						setButtonState( submitBtn, false );
						return;
					}
					payload.payment_method_id = pmResult.paymentMethod.id;
					postEnrollment( payload, feedback, submitBtn );
				}  )
				.catch( function () {
					// JS-state audit F2: rejected tokenization -> unstick the form.
					showError( feedback, ggT( 'cardErrorRetry', 'Card error. Please try again.' ) );
					setButtonState( submitBtn, false );
				} );
		}

		function postEnrollment( payload, feedback, submitBtn ) {
			fetch( config.restUrl + 'enrollments/purchase', {
				method:  'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce':   config.nonce,
				},
				credentials: 'same-origin',
				body:        JSON.stringify( payload ),
			} )
				.then( function ( res ) {
					return res.json().then( function ( body ) {
						return { ok: res.ok, status: res.status, body: body };
					} );
				} )
				.then( function ( result ) {
					if ( ! result.ok ) {
						// Waiver gate (403) — swap the form for the shared signing
						// flow (exposed by the booking IIFE as GGWaiverSigning),
						// then replay the same purchase payload. The gate fires
						// before any charge, so the PaymentMethod is still
						// unconsumed and can be reused as-is.
						if ( result.status === 403
							&& result.body && result.body.code === 'gg_waiver_required'
							&& result.body.data && result.body.data.waivers && result.body.data.waivers.length
							&& typeof window.GGWaiverSigning === 'function' ) {
							var flowEl = document.getElementById( 'gg-booking-enrollment-waiver-flow' );
							if ( ! flowEl ) {
								flowEl = document.createElement( 'div' );
								flowEl.id = 'gg-booking-enrollment-waiver-flow';
								form.parentNode.insertBefore( flowEl, form );
							}
							form.style.display = 'none';
							// #308: form-waiver entries ride the replayed payload.
							var enrolEntries = payload.waiver_entries || [];
							// #310: a guest's account was created before the gate;
							// the replay echoes the gate's sign token so the server
							// recognises it as this checkout's own.
							if ( typeof window.GGWaiverSignToken === 'function' && window.GGWaiverSignToken( result.body ) ) {
								payload.sign_token = window.GGWaiverSignToken( result.body );
							}
							window.GGWaiverSigning( flowEl, result.body.data.waivers, {
								bookForClientId: payload.book_for_client_id || 0,
								signToken:       ( typeof window.GGWaiverSignToken === 'function' )
									? window.GGWaiverSignToken( result.body )
									: '',
								waiverEntries:   enrolEntries,
								entryRefusals:   ( typeof window.GGWaiverRefusals === 'function' )
									? window.GGWaiverRefusals( result.body )
									: {},
								email:           payload.guest_email || '',
								onBack:          function () {
									delete payload.waiver_entries;
									flowEl.parentNode && flowEl.parentNode.removeChild( flowEl );
									form.style.display = '';
									setButtonState( submitBtn, false );
								}
							}, function () {
								if ( enrolEntries.length ) {
									payload.waiver_entries = enrolEntries;
								}
								flowEl.parentNode && flowEl.parentNode.removeChild( flowEl );
								form.style.display = '';
								setButtonState( submitBtn, true );
								postEnrollment( payload, feedback, submitBtn );
							} );
							return;
						}

						var msg = ( result.body && result.body.message )
							? result.body.message
							: ggT( 'enrollmentFailed', 'Enrollment failed. Please try again.' );
						showError( feedback, msg );
						setButtonState( submitBtn, false );
						return;
					}

					// Credit + card: finish the bank check, then resend with the
					// confirmed intent; the server enrols in that request.
					if ( result.body.status === 'requires_action' && result.body.client_secret && result.body.resubmit ) {
						stripe.handleNextAction( { clientSecret: result.body.client_secret } ).then( function ( next ) {
							if ( next.error ) {
								showError( feedback, next.error.message );
								setButtonState( submitBtn, false );
								return;
							}
							payload.payment_intent_id = result.body.payment_intent_id;
							delete payload.payment_method_id;
							postEnrollment( payload, feedback, submitBtn );
						} );
						return;
					}

					if ( result.body.status === 'requires_action' && result.body.client_secret ) {
						stripe.confirmCardPayment( result.body.client_secret, {
							// eslint-disable-next-line camelcase
							payment_method: payload.payment_method_id,
						} ).then( function ( confirmResult ) {
							if ( confirmResult.error ) {
								showError( feedback, confirmResult.error.message );
								setButtonState( submitBtn, false );
								return;
							}
							// Webhook will fan out the enrollment. JS-state audit
							// F1: this success must terminate the form like every
							// other success — re-enable the (now hidden) button,
							// hide the form so a second submit can't duplicate the
							// enrollment, and fire the shared confirm event so a
							// hosting modal closes + the schedule refreshes.
							showSuccess( feedback, ggT( 'enrollmentProcessing', 'Payment confirmed — your enrollment is processing. You\'ll receive a confirmation email shortly.' ) );
							setButtonState( submitBtn, false );
							form.style.display = 'none';
							document.dispatchEvent(
								new CustomEvent( 'gg:booking:confirmed', {
									detail: {
										enrollmentId: 0,
										classId:      classId
									}
								} )
							);
						} ).catch( function () {
							// JS-state audit F2: a REJECTED 3DS promise (network
							// drop mid-challenge, popup blocked) previously left
							// the form spinning forever with no message.
							showError( feedback, ggT( 'paymentInterrupted', 'Payment confirmation was interrupted. Please try again.' ) );
							setButtonState( submitBtn, false );
						} );
						return;
					}

					// Approval-gated course (rule 125): the request is in and
					// seats are held, but the studio confirms it. The payment
					// notice matches the request-received email — charged now,
					// fully refunded automatically if declined.
					if ( result.body.status === 'pending_approval' ) {
						showSuccess(
							feedback,
							ggT( 'enrollmentPendingApproval', '' ) ||
							'Your enrollment request has been received and is awaiting studio approval. ' +
							'You\'ll get an email as soon as it\'s reviewed — if it can\'t be approved, ' +
							'any payment is refunded in full automatically.'
						);
						form.style.display = 'none';

						// Seats are held while pending, so refresh the hosting
						// schedule fragment's availability counts too.
						document.dispatchEvent(
							new CustomEvent( 'gg:booking:confirmed', {
								detail: {
									enrollmentId: result.body.enrollment_id || 0,
									classId:      classId
								}
							} )
						);
						return;
					}

					if ( result.body.status === 'enrolled' ) {
						showSuccess(
							feedback,
							ggT( 'enrolledSuccess', 'You\'re enrolled!' ) +
							( result.body.sessions_booked
								? ' ' + ggT( 'enrolledSessions', 'Sessions booked: %s.' ).replace( '%s', String( result.body.sessions_booked ) )
								: '' )
						);
						form.style.display = 'none';

						// Modal Arc (enrollment popup): fire the shared confirm
						// event so a hosting booking modal auto-closes after a beat
						// and the originating schedule fragment refreshes (the
						// course row's seat/availability counts). Mirrors the
						// per-session booking flow. Harmless on a full-page panel —
						// no modal host listens there.
						document.dispatchEvent(
							new CustomEvent( 'gg:booking:confirmed', {
								detail: {
									enrollmentId: result.body.enrollment_id || 0,
									classId:      classId
								}
							} )
						);
						return;
					}

					showError( feedback, ggT( 'unexpectedResponse', 'Unexpected response from the server.' ) );
					setButtonState( submitBtn, false );
				} )
				.catch( function () {
					showError( feedback, ggT( 'networkErrorRetry', 'Network error. Please try again.' ) );
					setButtonState( submitBtn, false );
				} );
		}

		function setButtonState( btn, busy ) {
			if ( ! btn ) {
				return;
			}
			btn.disabled = !! busy;
			btn.classList.toggle( 'is-busy', !! busy );
		}

		function showError( el, msg ) {
			if ( ! el ) { return; }
			el.className   = 'gg-booking-enrollment-form__feedback gg-booking-enrollment-form__feedback--error';
			el.textContent = msg;
		}

		function showSuccess( el, msg ) {
			if ( ! el ) { return; }
			el.className   = 'gg-booking-enrollment-form__feedback gg-booking-enrollment-form__feedback--success';
			el.textContent = msg;
		}

		function clearFeedback( el ) {
			if ( ! el ) { return; }
			el.className   = 'gg-booking-enrollment-form__feedback';
			el.textContent = '';
		}
	}

	function teardown() {
		if ( enrollmentCard ) {
			try {
				enrollmentCard.unmount();
			} catch ( e ) {}
			enrollmentCard = null;
		}
	}

	// Modal host bridge (A1c) — lets GGBookingForm.mount()/teardown() wire the
	// enrollment panel when an enrollment-mode session is booked in the modal.
	window.GGEnrollmentForm = {
		mount:    init,
		teardown: teardown
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Client-side enrollment cancel IIFE (My Enrollments dashboard section)
// Self-contained per rule 81. Confirmation prompt → POST → reload on success.
// Refund follows the per-class policy automatically (no override on this path).
// =============================================================================
( function () {
	'use strict';

	// The booking i18n (gatherGroveBooking.i18n, Frontend\\Assets) — this IIFE
	// has no getConfig() of its own (rule 81: self-contained).
	function ggT( key, fallback ) {
		var c = window.gatherGroveBooking;
		return ( c && c.i18n && c.i18n[ key ] ) || fallback;
	}

	function init() {
		var buttons = document.querySelectorAll( '.gg-booking-cancel-my-enrollment-btn' );
		if ( ! buttons.length ) {
			return;
		}

		var config = window.gatherGroveBooking;
		if ( ! config ) {
			return;
		}

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();

				var enrollmentId = parseInt( btn.getAttribute( 'data-enrollment-id' ) || '0', 10 );
				var classTitle   = btn.getAttribute( 'data-class-title' ) || ggT( 'thisCourse', 'this course' );
				if ( ! enrollmentId ) { return; }

				var cancelTpl = ggT( 'enrollmentCancelConfirm', '' );
				var confirmed = window.confirm(
					cancelTpl
						? cancelTpl.split( '{title}' ).join( classTitle )
						: 'Cancel your enrollment in "' + classTitle + '"?\n\n' +
							'Your remaining sessions will be released and any refund will be issued per the studio\'s policy.'
				);
				if ( ! confirmed ) { return; }

				btn.disabled = true;
				btn.textContent = ggT( 'cancelling', 'Cancelling…' );

				fetch( config.restUrl + 'enrollments/' + enrollmentId + '/cancel', {
					method:  'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce':   config.nonce,
					},
					credentials: 'same-origin',
					body:        '{}',
				} )
					.then( function ( res ) {
						return res.json().then( function ( body ) {
							return { ok: res.ok, body: body };
						} );
					} )
					.then( function ( result ) {
						if ( ! result.ok ) {
							window.alert( ( result.body && result.body.message ) || ggT( 'cancellationFailed', 'Cancellation failed.' ) );
							btn.disabled   = false;
							btn.textContent = ggT( 'cancelEnrollment', 'Cancel enrollment' );
							return;
						}
						var refund = parseFloat( result.body.refund_amount || 0 );
						var msg    = ggT( 'enrollmentCancelled', 'Enrollment cancelled.' );
						if ( refund > 0 ) {
							msg += ' ' + ggT( 'enrollmentRefund', 'A refund of %s is being processed.' ).replace(
								'%s',
								window.ggFormatMoney ? window.ggFormatMoney( refund ) : '$' + refund.toFixed( 2 )
							);
						}
						window.alert( msg );
						window.location.reload();
					} )
					.catch( function () {
						window.alert( ggT( 'networkErrorRetry', 'Network error. Please try again.' ) );
						btn.disabled   = false;
						btn.textContent = ggT( 'cancelEnrollment', 'Cancel enrollment' );
					} );
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

/*
 * Add seats to my booking (rule 182).
 *
 * The booking form renders `[data-gg-add-seats]` (with the offer as JSON)
 * when the viewer already holds a booking on this session: "You're booked
 * (N seats) — Add seats". The panel names each new seat (a household member
 * or a guest), picks how to pay — one of the viewer's packs, studio credit,
 * a card at the class price, or buying a pack and spending it on the seats
 * (purchase-and-book with add_to_booking_id), the card already on file, or
 * an invoice (seats held until it is paid) — and posts it. Cards are
 * charged server-side (requires_action → handleCardAction → re-POST with the
 * confirmed payment_intent_id). A card on file is charged off-session; when
 * the bank wants the cardholder the server answers `confirm_saved_card` and
 * the panel confirms that intent on-session (confirmCardPayment, 3DS) and
 * re-POSTs it the same way. `package_only` (pack bought, seats refused)
 * is a held yellow warning, never an error: the buyer owns the pack.
 */
( function () {
	'use strict';

	function cfg( key, fallback ) {
		var live = window.gatherGroveBooking || {};
		return live[ key ] !== undefined ? live[ key ] : fallback;
	}

	function money( amount, currency ) {
		var n = Number( amount ) || 0;
		if ( window.ggFormatMoney ) {
			return window.ggFormatMoney( n, currency );
		}
		try {
			return new Intl.NumberFormat( undefined, { style: 'currency', currency: currency || 'USD' } ).format( n );
		} catch ( e ) {
			return '$' + n.toFixed( 2 );
		}
	}

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( 'className' === k ) {
				node.className = attrs[ k ];
			} else {
				node.setAttribute( k, attrs[ k ] );
			}
		} );
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	function post( path, body ) {
		return fetch( String( cfg( 'restUrl', '/wp-json/gather-grove/booking/v1/' ) ) + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': String( cfg( 'nonce', '' ) ) },
			body: JSON.stringify( body )
		} ).then( function ( r ) {
			return r.json().then( function ( json ) { return { ok: r.ok, body: json || {} }; } );
		} );
	}

	function initPanel( root ) {
		var offer;
		try {
			offer = JSON.parse( root.getAttribute( 'data-gg-add-seats' ) || '{}' );
		} catch ( e ) {
			return;
		}
		if ( ! offer || ! offer.ok ) {
			return;
		}
		var t        = offer.i18n || {};
		var openBtn  = root.querySelector( '[data-gg-add-seats-open]' );
		var panel    = root.querySelector( '.gg-booking-add-seats__panel' );
		var feedback = root.querySelector( '.gg-booking-add-seats__feedback' );
		if ( ! openBtn || ! panel || ! feedback ) {
			return;
		}

		var state = { count: 1, stripe: null, card: null, busy: false };

		var countInput = el( 'input', { type: 'number', min: '1', max: String( offer.max_add ), value: '1', className: 'gg-booking-input gg-booking-add-seats__count', 'aria-label': t.howMany || 'How many seats?' } );
		var rows       = el( 'div', { className: 'gg-booking-add-seats__rows' } );
		var payWrap    = el( 'div', { className: 'gg-booking-add-seats__pay' } );
		var promoInput = el( 'input', { type: 'text', className: 'gg-booking-input gg-booking-add-seats__promo', placeholder: t.promo || 'Promo code (optional)', autocomplete: 'off' } );
		// Pay-What-You-Want (rule 135): the amount per seat, inside the class's bounds.
		var pwyw       = offer.pwyw || null;
		var pwywInput  = pwyw ? el( 'input', { type: 'number', step: '0.01', min: String( pwyw.min || 0 ), className: 'gg-booking-input gg-booking-add-seats__pwyw', 'aria-label': t.perSeat || 'Amount per seat' } ) : null;
		if ( pwywInput ) {
			if ( pwyw.max ) {
				pwywInput.setAttribute( 'max', String( pwyw.max ) );
			}
			pwywInput.value = Number( pwyw.suggested || pwyw.min || 0 ).toFixed( 2 );
		}
		var cardWrap   = el( 'div', { className: 'gg-booking-add-seats__card', style: 'display:none;' } );
		var cardMount  = el( 'div', { className: 'gg-booking-booking-form__input gg-booking-add-seats__card-element' } );
		var submit     = el( 'button', { type: 'button', className: 'gg-booking-btn gg-booking-btn--primary gg-booking-add-seats__submit' }, t.submit || 'Add seats' );
		cardWrap.appendChild( cardMount );

		var countLabel = el( 'label', { className: 'gg-booking-booking-form__label' }, t.howMany || 'How many seats?' );
		countLabel.appendChild( countInput );
		panel.appendChild( countLabel );
		panel.appendChild( rows );
		if ( pwywInput ) {
			var pwywLabel = el( 'label', { className: 'gg-booking-booking-form__label' }, t.perSeat || 'Amount per seat' );
			pwywLabel.appendChild( pwywInput );
			panel.appendChild( pwywLabel );
			// The studio's sliding-scale note (1.259.0), as on the booking form.
			if ( pwyw.note ) {
				panel.appendChild( el( 'p', { className: 'gg-booking-form__help gg-booking-sliding-note' }, String( pwyw.note ) ) );
			}
			pwywInput.addEventListener( 'change', renderPay );
		}
		panel.appendChild( payWrap );
		panel.appendChild( promoInput );
		panel.appendChild( cardWrap );
		panel.appendChild( submit );

		function memberOptions() {
			return ( offer.members || [] ).filter( function ( m ) { return m.available; } );
		}

		function renderRows() {
			var keep = [];
			Array.prototype.forEach.call( rows.querySelectorAll( '.gg-booking-add-seats__row' ), function ( row ) {
				keep.push( {
					who:   row.querySelector( 'select' ) ? row.querySelector( 'select' ).value : 'guest',
					name:  row.querySelector( '.gg-booking-add-seats__name' ).value,
					email: row.querySelector( '.gg-booking-add-seats__email' ).value
				} );
			} );
			rows.innerHTML = '';
			for ( var i = 0; i < state.count; i++ ) {
				var prev = keep[ i ] || { who: 'guest', name: '', email: '' };
				var row  = el( 'div', { className: 'gg-booking-add-seats__row', 'data-seat': String( i ) } );
				var members = memberOptions();
				if ( members.length ) {
					var who = el( 'select', { className: 'gg-booking-input gg-booking-add-seats__who', 'aria-label': t.who || 'Who is coming?' } );
					who.appendChild( el( 'option', { value: 'guest' }, t.aGuest || 'A guest' ) );
					members.forEach( function ( m ) {
						who.appendChild( el( 'option', { value: String( m.client_id ) }, m.name ) );
					} );
					who.value = prev.who;
					who.addEventListener( 'change', syncRow );
					row.appendChild( who );
				}
				var name  = el( 'input', { type: 'text', className: 'gg-booking-input gg-booking-add-seats__name', placeholder: ( t.guestName || 'Guest name' ) + ' (' + ( t.required || 'required' ) + ')' } );
				var email = el( 'input', { type: 'email', className: 'gg-booking-input gg-booking-add-seats__email', placeholder: t.guestEmail || 'Guest email (optional)' } );
				name.value  = prev.name;
				email.value = prev.email;
				row.appendChild( name );
				row.appendChild( email );
				rows.appendChild( row );
				syncRow.call( row.querySelector( 'select' ) || row );
			}
		}

		function syncRow() {
			var row = this.closest ? this.closest( '.gg-booking-add-seats__row' ) : null;
			if ( ! row ) {
				return;
			}
			var sel     = row.querySelector( 'select' );
			var isGuest = ! sel || 'guest' === sel.value;
			row.querySelector( '.gg-booking-add-seats__name' ).style.display  = isGuest ? '' : 'none';
			row.querySelector( '.gg-booking-add-seats__email' ).style.display = isGuest ? '' : 'none';
			if ( rows.children.length === state.count ) {
				renderPay();
			}
		}

		// What one seat costs (server-quoted, rule 182): a member's own price
		// (their membership may cover them), else the guest price; PWYW uses
		// the amount per seat for everyone not covered.
		function seatPrice( row ) {
			var sel    = row.querySelector( 'select' );
			var member = null;
			if ( sel && 'guest' !== sel.value ) {
				member = ( offer.members || [] ).filter( function ( m ) { return String( m.client_id ) === sel.value; } )[ 0 ] || null;
			}
			if ( member && member.covered ) {
				return 0;
			}
			if ( pwywInput ) {
				return Math.max( 0, Number( pwywInput.value ) || 0 );
			}
			return member && member.price !== undefined ? Number( member.price ) : Number( offer.unit_price || 0 );
		}

		function paidCount() {
			var n = 0;
			Array.prototype.forEach.call( rows.querySelectorAll( '.gg-booking-add-seats__row' ), function ( row ) {
				var sel    = row.querySelector( 'select' );
				var member = sel && 'guest' !== sel.value ? ( offer.members || [] ).filter( function ( m ) { return String( m.client_id ) === sel.value; } )[ 0 ] : null;
				if ( ! ( member && member.covered ) ) {
					n++;
				}
			} );
			return rows.children.length ? n : state.count;
		}

		function total() {
			var rowsList = rows.querySelectorAll( '.gg-booking-add-seats__row' );
			if ( ! rowsList.length ) {
				return Math.round( ( pwywInput ? Number( pwywInput.value ) || 0 : Number( offer.unit_price || 0 ) ) * state.count * 100 ) / 100;
			}
			var cents = 0;
			Array.prototype.forEach.call( rowsList, function ( row ) {
				cents += Math.round( seatPrice( row ) * 100 );
			} );
			return cents / 100;
		}

		function renderPay() {
			var chosen = payWrap.querySelector( 'input:checked' );
			var was    = chosen ? chosen.value : '';
			payWrap.innerHTML = '';
			if ( total() <= 0 ) {
				payWrap.appendChild( el( 'p', { className: 'gg-booking-field-hint' }, t.noCharge || 'No charge for these seats.' ) );
				cardWrap.style.display = 'none';
				return;
			}
			var options = [];
			var paying  = paidCount();
			( offer.packs || [] ).forEach( function ( p ) {
				if ( null === p.remaining || p.remaining >= paying ) {
					options.push( { value: 'pack:' + p.client_package_id, label: ( t.usePack || 'Use my %s' ).replace( '%s', p.name ) + ( null === p.remaining ? '' : ' (' + p.remaining + ' ' + ( t.left || 'left' ) + ')' ) } );
				}
			} );
			if ( Number( offer.session_credits || 0 ) >= paying ) {
				options.push( { value: 'session_credit', label: ( t.useSessionCredits || 'Use session credits (%s left)' ).replace( '%s', String( offer.session_credits ) ) } );
			}
			if ( Number( offer.balance || 0 ) >= total() ) {
				options.push( { value: 'balance', label: ( t.useCredit || 'Studio credit (%s available)' ).replace( '%s', money( offer.balance, offer.currency ) ) } );
			}
			if ( offer.card && offer.saved_card ) {
				options.push( { value: 'saved_card', label: ( t.paySaved || 'Pay %1$s with my card on file (%2$s)' ).replace( '%1$s', money( total(), offer.currency ) ).replace( '%2$s', offer.saved_card.label ) } );
			}
			if ( offer.card ) {
				options.push( { value: 'stripe', label: ( t.payCard || 'Pay %s by card' ).replace( '%s', money( total(), offer.currency ) ) } );
				( offer.buy_packs || [] ).forEach( function ( b ) {
					if ( ! b.sessions || b.sessions >= state.count ) {
						options.push( { value: 'buy:' + b.package_id, label: ( t.buyPack || 'Buy the %1$s (%2$s) and use it' ).replace( '%1$s', b.name ).replace( '%2$s', money( b.price, offer.currency ) ) } );
					}
				} );
			}
			if ( offer.invoice && total() >= 0.5 ) {
				options.push( { value: 'invoice', label: ( t.payInvoice || 'Send me an invoice for %s (seats held until it\'s paid)' ).replace( '%s', money( total(), offer.currency ) ) } );
			}
			options.forEach( function ( o, i ) {
				var label = el( 'label', { className: 'gg-booking-add-seats__option' } );
				var radio = el( 'input', { type: 'radio', name: 'gg_add_seats_pay_' + offer.booking_id, value: o.value } );
				if ( o.value === was || ( ! was && 0 === i ) ) {
					radio.checked = true;
				}
				radio.addEventListener( 'change', syncPay );
				label.appendChild( radio );
				label.appendChild( document.createTextNode( ' ' + o.label ) );
				payWrap.appendChild( label );
			} );
			if ( ! options.length ) {
				payWrap.appendChild( el( 'p', { className: 'gg-booking-field-hint' }, t.noWay || 'There is no way to pay for these seats online. Please contact the studio.' ) );
			}
			syncPay();
		}

		function payChoice() {
			var chosen = payWrap.querySelector( 'input:checked' );
			return chosen ? chosen.value : ( total() <= 0 ? 'free' : '' );
		}

		function syncPay() {
			var v       = payChoice();
			var needsCard = 'stripe' === v || 0 === v.indexOf( 'buy:' );
			cardWrap.style.display   = needsCard ? '' : 'none';
			promoInput.style.display = ( 'stripe' === v || 'balance' === v || 'saved_card' === v || 'invoice' === v ) ? '' : 'none';
			if ( needsCard && ! state.card && typeof window.Stripe === 'function' && cfg( 'stripePublishableKey', '' ) ) {
				state.stripe = window.Stripe( cfg( 'stripePublishableKey', '' ) );
				state.card   = state.stripe.elements().create( 'card' );
				state.card.mount( cardMount );
			}
		}

		function seats() {
			var out = [];
			Array.prototype.forEach.call( rows.querySelectorAll( '.gg-booking-add-seats__row' ), function ( row ) {
				var sel = row.querySelector( 'select' );
				if ( sel && 'guest' !== sel.value ) {
					out.push( { client_id: parseInt( sel.value, 10 ) } );
				} else {
					out.push( {
						name:  row.querySelector( '.gg-booking-add-seats__name' ).value.trim(),
						email: row.querySelector( '.gg-booking-add-seats__email' ).value.trim()
					} );
				}
			} );
			return out;
		}

		function show( message, kind ) {
			feedback.className   = 'gg-booking-notice gg-booking-notice--' + kind + ' gg-booking-add-seats__feedback';
			feedback.textContent = message;
			feedback.style.display = 'block';
		}

		function busy( on ) {
			state.busy      = on;
			submit.disabled = on;
		}

		function stripeClient() {
			if ( ! state.stripe && typeof window.Stripe === 'function' && cfg( 'stripePublishableKey', '' ) ) {
				state.stripe = window.Stripe( cfg( 'stripePublishableKey', '' ) );
			}
			return state.stripe;
		}

		function route( res, path, payload ) {
			var body = res.body || {};
			if ( res.ok && 'requires_action' === body.status && body.client_secret && body.confirm_saved_card && stripeClient() ) {
				// The off-session charge on the card on file needs the
				// cardholder: confirm the same intent here (3DS), then re-POST.
				return state.stripe.confirmCardPayment( body.client_secret, { payment_method: body.confirm_saved_card } ).then( function ( r ) {
					if ( r.error ) {
						busy( false );
						show( r.error.message || t.authFailed || 'Card authentication failed.', 'error' );
						return;
					}
					var again = Object.assign( {}, payload, { payment_intent_id: r.paymentIntent.id } );
					return post( path, again ).then( function ( r2 ) { return route( r2, path, payload ); } );
				} );
			}
			if ( res.ok && 'requires_action' === body.status && body.client_secret && state.stripe ) {
				return state.stripe.handleCardAction( body.client_secret ).then( function ( r ) {
					if ( r.error ) {
						busy( false );
						show( r.error.message || t.authFailed || 'Card authentication failed.', 'error' );
						return;
					}
					var again = Object.assign( {}, payload, { payment_intent_id: r.paymentIntent.id } );
					delete again.payment_method_id;
					return post( path, again ).then( function ( r2 ) { return route( r2, path, payload ); } );
				} );
			}
			busy( false );
			if ( res.ok && 'seats_added' === body.status ) {
				panel.hidden = true;
				openBtn.hidden = true;
				show( body.message || t.added || 'Seats added.', 'success' );
				var count = root.querySelector( '[data-gg-add-seats-count]' );
				if ( count && body.seats ) {
					count.textContent = String( body.seats );
				}
				document.dispatchEvent( new CustomEvent( 'gather-grove-booking:seats-added', { detail: { bookingId: offer.booking_id, seats: body.seats || 0 } } ) );
				return;
			}
			if ( res.ok && 'package_only' === body.status ) {
				// The pack was bought and kept; only the seats were refused.
				panel.hidden = true;
				show( body.message || t.packOnly || 'Your pack is ready, but we couldn\'t add the seats.', 'warning' );
				return;
			}
			var msg = ( body && body.message ) || t.failed || 'The seats could not be added. Please try again.';
			show( msg, 'error' );
			var sign = body && body.data && body.data.sign_url;
			if ( sign ) {
				var link = el( 'a', { href: sign, className: 'gg-booking-add-seats__sign', target: '_blank', rel: 'noopener' }, t.signNow || 'Sign the waiver' );
				feedback.appendChild( document.createTextNode( ' ' ) );
				feedback.appendChild( link );
			}
		}

		function send() {
			if ( state.busy ) {
				return;
			}
			var list = seats();
			for ( var i = 0; i < list.length; i++ ) {
				if ( ! list[ i ].client_id && ! list[ i ].name ) {
					show( t.nameNeeded || 'Each guest needs a name.', 'error' );
					return;
				}
			}
			var choice = payChoice();
			if ( '' === choice ) {
				show( t.choosePay || 'Please choose how to pay for the extra seats.', 'error' );
				return;
			}

			var path    = 'bookings/' + encodeURIComponent( offer.booking_id ) + '/seats';
			var payload = { seats: list };
			if ( 0 === choice.indexOf( 'pack:' ) ) {
				payload.payment_method    = 'package';
				payload.client_package_id = parseInt( choice.slice( 5 ), 10 );
			} else if ( 0 === choice.indexOf( 'buy:' ) ) {
				path    = 'packages/purchase-and-book';
				payload = { package_id: parseInt( choice.slice( 4 ), 10 ), session_id: offer.session_id, add_to_booking_id: offer.booking_id, seats: list, gg_check: '' };
			} else {
				payload.payment_method = choice;
				if ( promoInput.value.trim() ) {
					payload.promo_code = promoInput.value.trim();
				}
				if ( 'saved_card' === choice ) {
					payload.saved_payment_method_id = offer.saved_card ? offer.saved_card.id : '';
					// One id per submit: a double click never charges twice.
					payload.request_id = 'r' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 8 );
				}
			}
			if ( pwywInput && 0 !== choice.indexOf( 'buy:' ) ) {
				payload.chosen_amount = Math.max( 0, Number( pwywInput.value ) || 0 );
			}

			busy( true );
			feedback.style.display = 'none';
			var needsCard = 'stripe' === choice || 0 === choice.indexOf( 'buy:' );
			var go = function ( p ) {
				return post( path, p ).then( function ( res ) { return route( res, path, p ); } );
			};
			var run = needsCard
				? ( state.stripe && state.card
					? state.stripe.createPaymentMethod( { type: 'card', card: state.card } ).then( function ( pm ) {
						if ( pm.error ) {
							busy( false );
							show( pm.error.message || t.cardIncomplete || 'Please complete your card details.', 'error' );
							return;
						}
						return go( Object.assign( {}, payload, { payment_method_id: pm.paymentMethod.id } ) );
					} )
					: Promise.resolve().then( function () {
						busy( false );
						show( t.cardNotReady || 'Card field is not ready.', 'error' );
					} ) )
				: go( payload );
			run.catch( function () {
				busy( false );
				show( t.network || 'Network error. Please try again.', 'error' );
			} );
		}

		countInput.addEventListener( 'change', function () {
			var n = parseInt( countInput.value, 10 ) || 1;
			state.count      = Math.max( 1, Math.min( Number( offer.max_add ) || 1, n ) );
			countInput.value = String( state.count );
			renderRows();
			renderPay();
		} );
		submit.addEventListener( 'click', send );
		openBtn.addEventListener( 'click', function () {
			panel.hidden = ! panel.hidden;
			if ( ! panel.hidden && ! rows.children.length ) {
				renderRows();
				renderPay();
			}
		} );

		if ( '1' === root.getAttribute( 'data-open' ) ) {
			openBtn.click();
			if ( root.scrollIntoView ) {
				root.scrollIntoView( { block: 'center' } );
			}
		}
	}

	function initAll() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-gg-add-seats]' ), initPanel );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initAll );
	} else {
		initAll();
	}
} )();
