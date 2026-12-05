/**
 * Appointment Booking — frontend JS for the AppointmentBookingWidget.
 *
 * One IIFE, self-contained, vanilla. Reads its config from the existing
 * `window.gatherGroveBooking` localised object (set by ElementorManager
 * — shared with BookingFormWidget for restUrl + nonce + stripe key).
 *
 * Two surfaces (Modal Arc PR-A2):
 *   - **Inline**: the widget renders its full flow on the page; init() wires
 *     each `.gg-booking-appointment-widget` on DOMContentLoaded.
 *   - **Modal host**: a hidden `[data-gg-appointment-host]` marker is present.
 *     We listen for `gather-grove-booking:open-appointment-modal` (dispatched
 *     by ServicesShowcaseWidget / a #book-service deep-link), fetch the
 *     per-service form from GET /booking-form?service=<slug>, mount it in
 *     GGModal via window.GGAppointmentForm.mount(), and on a booked
 *     appointment fire `gather-grove-booking:appointment-confirmed`.
 *
 * Booking flow (both surfaces):
 *   1. Day click → GET /services/{id}/slots?date=YYYY-MM-DD → render slots.
 *   2. Slot click → reveal payment + book panel.
 *   3. Payment method change → toggle Stripe card mount.
 *   4. Book click → POST /appointments → on Stripe path with returned
 *      client_secret, confirmCardPayment, then show success.
 *
 * See Appointments arc rule 127 + Stage 3.C; Modal Arc rule 147.
 */

( function () {
	'use strict';

	// gatherGroveBooking.i18n (Frontend\\Assets) with an English fallback;
	// ggApptH() escapes the result for an innerHTML template.
	function ggApptT( key, fallback ) {
		var c = window.gatherGroveBooking;
		return ( c && c.i18n && c.i18n[ key ] ) || fallback;
	}
	function ggApptH( key, fallback ) {
		return String( ggApptT( key, fallback ) ).replace( /[&<>"']/g, function ( ch ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ ch ];
		} );
	}
	function ggApptSessions( n ) {
		return 1 === Number( n ) ? ggApptT( 'session', 'session' ) : ggApptT( 'sessions', 'sessions' );
	}

	/**
	 * Viewer-timezone slot labels.
	 *
	 * The REST slots response formats `start_label` / `end_label` server-side in the SITE's
	 * timezone, which is correct for an in-person studio and wrong for anything remote — a
	 * visitor in Boston would read "10:00am" as their own 10am and arrive two hours early.
	 * The payload already carries `start_utc` / `end_utc` plus the studio's IANA `timezone`,
	 * so we re-derive the labels here in whichever zone the viewer is actually reading.
	 *
	 * Server labels remain the fallback: if Intl is missing or the zone can't be resolved,
	 * nothing changes and the studio-time labels render exactly as before.
	 */
	var TZ = {
		/** The viewer's IANA zone, or '' when it can't be determined. */
		viewer: function () {
			try {
				return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
			} catch ( e ) {
				return '';
			}
		},

		/**
		 * Parse a `YYYY-MM-DD HH:MM:SS` UTC string.
		 *
		 * Deliberately explicit: that shape has no zone designator, and most browsers parse
		 * it as LOCAL time, which would silently shift every slot by the viewer's offset.
		 * Normalising to ISO-8601 with a trailing Z is what makes this correct.
		 */
		parseUtc: function ( s ) {
			if ( ! s ) { return null; }
			var d = new Date( String( s ).replace( ' ', 'T' ) + 'Z' );
			return isNaN( d.getTime() ) ? null : d;
		},

		/** Format a UTC string in `tz`. Returns '' if anything is unusable, so callers fall back. */
		format: function ( utc, tz, hour12 ) {
			var d = TZ.parseUtc( utc );
			if ( ! d || ! tz ) { return ''; }
			try {
				// The site's language (1.253.0), not the browser's — the slot
				// labels around it are rendered server-side in that language.
				var siteLocale = ( window.gatherGroveBooking && window.gatherGroveBooking.locale ) || undefined;
				return new Intl.DateTimeFormat( siteLocale, {
					hour:     'numeric',
					minute:   '2-digit',
					hour12:   hour12,
					timeZone: tz
				} ).format( d );
			} catch ( e ) {
				return '';
			}
		},

		/** Short zone name ("EDT", "GMT+1") for the "times shown in…" note. */
		abbr: function ( utc, tz ) {
			var d = TZ.parseUtc( utc );
			if ( ! d || ! tz ) { return ''; }
			try {
				var parts = new Intl.DateTimeFormat( 'en-US', {
					timeZone:     tz,
					timeZoneName: 'short'
				} ).formatToParts( d );
				for ( var i = 0; i < parts.length; i++ ) {
					if ( 'timeZoneName' === parts[ i ].type ) { return parts[ i ].value; }
				}
			} catch ( e ) {}
			return '';
		},

		/**
		 * Does the site render 12-hour time? Inferred from a server label rather than
		 * hardcoded, so the viewer-zone labels keep the studio's `time_format` preference.
		 */
		isHour12: function ( sampleLabel ) {
			return /[ap]\.?m\.?/i.test( String( sampleLabel || '' ) );
		},

		/** Same wall-clock zone? Compared by name; falsy viewer zone counts as same (no note). */
		sameZone: function ( a, b ) {
			return ! a || ! b || a === b;
		}
	};

	// The single appointment controller currently mounted inside GGModal.
	// Tracked at module scope so teardown() can unmount its Stripe element.
	var modalInstance = null;

	function init() {
		var widgets = document.querySelectorAll( '.gg-booking-appointment-widget:not(.gg-booking-appointment-widget--editor)' );
		widgets.forEach( function ( root ) { initWidget( root ); } );
		// Inline service pickers (A2) — visible dropdowns (the hidden modal
		// templates carry [hidden] and are wired only when cloned into the modal).
		document.querySelectorAll( '.gg-booking-appointment-picker:not([hidden])' ).forEach( function ( p ) {
			initPicker( p );
		} );
	}

	/**
	 * Wires a service picker (A2): the dropdown loads the chosen service's
	 * booking form into the picker's mount and mounts it via initWidget. Reusing
	 * the booking-form fragment endpoint (slug) + initWidget means the loaded
	 * form is the full gate-aware flow. Used for both the inline picker and the
	 * cloned-into-modal picker.
	 */
	function initPicker( pickerEl ) {
		var select = pickerEl.querySelector( '.gg-booking-appointment-picker-select' );
		var mount  = pickerEl.querySelector( '.gg-booking-appointment-picker-mount' );
		if ( ! select || ! mount ) { return; }

		var dateView  = pickerEl.getAttribute( 'data-gg-date-view' ) || '';
		var calLayout = pickerEl.getAttribute( 'data-gg-calendar-layout' ) || '';
		// Host widget identity → the loaded service form inherits the placed
		// appointment widget's saved content settings (not just its CSS).
		var pickerHost     = document.querySelector( '[data-gg-appointment-host]' );
		var pickerHostEl   = ( pickerHost && pickerHost.getAttribute( 'data-gg-host-el' ) ) || '';
		var pickerHostPost = ( pickerHost && pickerHost.getAttribute( 'data-gg-host-post' ) ) || '';
		// The mounted form controller is stored ON the element (not a closure) so
		// the picker-modal's onClose can tear it down (Stripe) too.
		pickerEl.__ggCurrent = null;

		select.addEventListener( 'change', function () {
			if ( pickerEl.__ggCurrent && typeof pickerEl.__ggCurrent.teardown === 'function' ) {
				pickerEl.__ggCurrent.teardown();
			}
			pickerEl.__ggCurrent = null;
			mount.innerHTML = '';
			var slug = select.value;
			if ( ! slug ) { return; }

			var config  = window.gatherGroveBooking || {};
			var restUrl = config.restUrl || '/wp-json/gather-grove/booking/v1/';
			var nonce   = config.nonce   || '';

			var url = restUrl + 'booking-form?service=' + encodeURIComponent( slug );
			if ( dateView )  { url += '&date_view=' + encodeURIComponent( dateView ); }
			if ( calLayout ) { url += '&calendar_layout=' + encodeURIComponent( calLayout ); }
			if ( pickerHostEl && pickerHostPost ) {
				url += '&host_el=' + encodeURIComponent( pickerHostEl )
					+ '&host_post=' + encodeURIComponent( pickerHostPost );
			}

			mount.innerHTML = '<p class="gg-booking-appointment-slot-status">' + ggApptH( 'loading', 'Loading…' ) + '</p>';
			fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( ! data || ! data.html ) {
						mount.innerHTML = '<p class="gg-booking-appointment-slot-status is-error">' + ggApptH( 'serviceLoadError', 'Could not load this service. Please try again.' ) + '</p>';
						return;
					}
					mount.innerHTML = data.html;
					var root = mount.querySelector( '.gg-booking-appointment-widget' );
					if ( root ) { pickerEl.__ggCurrent = initWidget( root ); }
				} )
				.catch( function () {
					mount.innerHTML = '<p class="gg-booking-appointment-slot-status is-error">' + ggApptH( 'networkErrorRetry', 'Network error. Please try again.' ) + '</p>';
				} );
		} );
	}

	/**
	 * Wires a single appointment widget root. Returns a controller with a
	 * teardown() that unmounts the Stripe card element — used by the modal
	 * host so re-opens don't stack controller iframes.
	 */
	function initWidget( root ) {
		var serviceId = parseInt( root.getAttribute( 'data-service-id' ), 10 );
		var price     = parseFloat( root.getAttribute( 'data-price' ) || '0' );
		var currency  = root.getAttribute( 'data-currency' ) || 'USD';

		var config   = window.gatherGroveBooking || {};
		var restUrl  = config.restUrl || '/wp-json/gather-grove/booking/v1/';
		var nonce    = config.nonce   || '';

		// The length being booked (ServiceLengths, appointments-parity §4.2).
		// It rides on the slots request, the funding request and the booking;
		// the server prices everything from it.
		var lengthMin = parseInt( root.getAttribute( 'data-duration' ) || '0', 10 ) || 0;
		// The provider the client chose (A3): 0 = anyone available.
		var providerSel = root.querySelector( '.gg-booking-appointment-provider' );
		var providerId  = function () { return providerSel ? ( parseInt( providerSel.value, 10 ) || 0 ) : 0; };
		var api       = null;

		// In the popup a length is picked by re-fetching the form for it (on a
		// page the length links simply reload the page for that length).
		var fragmentQs = root.getAttribute( 'data-gg-fragment' );
		if ( fragmentQs ) {
			root.addEventListener( 'click', function ( e ) {
				var pick = e.target.closest ? e.target.closest( '[data-gg-length]' ) : null;
				if ( ! pick || ! root.contains( pick ) ) { return; }
				e.preventDefault();
				if ( pick.classList.contains( 'is-active' ) ) { return; }
				fetch( restUrl + 'booking-form?' + fragmentQs + '&length=' + encodeURIComponent( pick.getAttribute( 'data-gg-length' ) ), {
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': nonce }
				} )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) {
						if ( ! data || ! data.html ) { return; }
						var holder = document.createElement( 'div' );
						holder.innerHTML = data.html;
						var fresh = holder.querySelector( '.gg-booking-appointment-widget' );
						if ( ! fresh ) { return; }
						if ( api ) { api.teardown(); }
						root.parentNode.replaceChild( fresh, root );
						initWidget( fresh );
					} );
			} );
		}

		// datesEl wraps both date surfaces (calendar grid + day strip); the day
		// buttons in either are `.gg-booking-appointment-day[data-date]`, so one
		// delegated handler + loadSlots() drive both. Falls back to the bare
		// strip for any pre-A1b cached markup without the wrapper.
		var datesEl    = root.querySelector( '.gg-booking-appointment-dates' ) || root.querySelector( '.gg-booking-appointment-date-strip' );
		var slotGrid   = root.querySelector( '.gg-booking-appointment-slot-grid' );
		var bookPanel  = root.querySelector( '.gg-booking-appointment-book-panel' );
		var selSlotEl  = root.querySelector( '.gg-booking-appointment-selected-slot' );
		var paySelect  = root.querySelector( '#gg-booking-appt-payment-method' );
		var cardWrap   = root.querySelector( '.gg-booking-appointment-card-wrapper' );
		var cardMount  = root.querySelector( '#gg-booking-appt-card-element' );
		var cardErrors = root.querySelector( '.gg-booking-appointment-card-errors' );
		var notesEl    = root.querySelector( '.gg-booking-appointment-notes' );
		var bookBtn    = root.querySelector( '.gg-booking-appointment-book-btn' );
		var feedback   = root.querySelector( '.gg-booking-appointment-feedback' );
		// Pre-booking intake (spec §4.4): the widget rendered the service's
		// intake form inside the book panel. Submission is detected via Forms'
		// public gg-forms:submitted event; the entry uuid rides the booking
		// payload and the server re-verifies (rule 138).
		var intakeEl   = root.querySelector( '.gg-booking-appointment-intake' );

		// A gate panel (login / membership / waiver) rendered instead of the
		// picker — nothing to wire, but still a valid controller for teardown.
		if ( ! datesEl || ! slotGrid ) { return { teardown: function () {} }; }

		var state = {
			selectedDate: null,
			selectedSlot: null, // { start_utc, end_utc, start_label, end_label, capacity, seats_taken }
			stripe:       null,
			cardElement:  null,
			// Stripe Element 'change' → complete. False until the booker has
			// typed a full card; an untouched field never fires the event.
			cardComplete: false,
			busy:         false,
			// Timezone display. studioTz comes from the slots response; viewerTz from Intl.
			// showStudioTime lets the viewer flip back to studio time — useful when they're
			// coordinating with someone who IS in the studio's zone.
			studioTz:       '',
			viewerTz:       TZ.viewer(),
			showStudioTime: false,
			lastSlots:      [],
			// The payload of the most recent POST /appointments, replayed verbatim
			// after the waiver signing flow (#180).
			lastPayload:    null,
			// Pre-booking intake: '' until the form is submitted (or the server
			// pre-satisfied the step from an earlier unconsumed submission).
			intakeEntryUuid: intakeEl ? ( intakeEl.getAttribute( 'data-intake-entry-uuid' ) || '' ) : ''
		};

		// Intake completion listener — Forms dispatches gg-forms:submitted on
		// document with { formUuid, entryUuid } after every successful
		// submission. Match on OUR form so an unrelated form elsewhere on the
		// page can't satisfy the step.
		var intakeFormUuid = intakeEl ? ( intakeEl.getAttribute( 'data-intake-form-uuid' ) || '' ) : '';
		function onIntakeSubmitted( e ) {
			var detail = e && e.detail ? e.detail : {};
			if ( ! intakeEl || ! detail.entryUuid || String( detail.formUuid || '' ) !== intakeFormUuid ) {
				return;
			}
			state.intakeEntryUuid = String( detail.entryUuid );
			markIntakeComplete();
		}
		function markIntakeComplete() {
			if ( ! intakeEl ) { return; }
			intakeEl.classList.add( 'is-complete' );
			var status = intakeEl.querySelector( '.gg-booking-appointment-intake-status' );
			var formWrap = intakeEl.querySelector( '.gg-booking-appointment-intake-form' );
			if ( status )   { status.style.display = ''; }
			if ( formWrap ) { formWrap.style.display = 'none'; }
		}
		if ( intakeEl && '' !== intakeFormUuid ) {
			document.addEventListener( 'gg-forms:submitted', onIntakeSubmitted );
		}

		// Note strip above the grid, injected only when the two zones actually differ.
		var tzNote = null;

		/** Which zone are we currently labelling in? */
		function displayTz() {
			if ( state.showStudioTime || ! state.viewerTz ) { return state.studioTz; }
			return state.viewerTz;
		}

		/** Label for one end of a slot, falling back to the server's studio-time label. */
		function slotLabel( slot, which ) {
			var utc      = 'end' === which ? slot.end_utc   : slot.start_utc;
			var fallback = 'end' === which ? slot.end_label : slot.start_label;
			var out      = TZ.format( utc, displayTz(), TZ.isHour12( slot.start_label ) );
			return out || fallback;
		}

		/**
		 * "Times shown in your timezone (EDT)" + a toggle back to studio time.
		 * Rendered only when the viewer's zone differs from the studio's — a local visitor
		 * booking a local class should never see timezone chatter.
		 */
		function renderTzNote() {
			if ( tzNote && tzNote.parentNode ) { tzNote.parentNode.removeChild( tzNote ); }
			tzNote = null;

			if ( TZ.sameZone( state.viewerTz, state.studioTz ) ) { return; }
			if ( ! state.lastSlots.length ) { return; }

			var sample   = state.lastSlots[ 0 ].start_utc;
			var shownTz  = displayTz();
			var abbr     = TZ.abbr( sample, shownTz );
			var otherTz  = state.showStudioTime ? state.viewerTz : state.studioTz;
			var otherAbb = TZ.abbr( sample, otherTz );

			tzNote = document.createElement( 'p' );
			tzNote.className = 'gg-booking-appointment-tz-note';

			var txt = document.createElement( 'span' );
			txt.textContent = state.showStudioTime
				? ggApptT( 'tzStudio', 'Times shown in studio time' ) + ( abbr ? ' (' + abbr + ')' : '' ) + '.'
				: ggApptT( 'tzViewer', 'Times shown in your timezone' ) + ( abbr ? ' (' + abbr + ')' : '' ) + '.';
			tzNote.appendChild( txt );

			var toggle = document.createElement( 'button' );
			toggle.type = 'button';
			toggle.className = 'gg-booking-appointment-tz-toggle';
			toggle.textContent = state.showStudioTime
				? ggApptT( 'tzShowMine', 'Show my time' ) + ( otherAbb ? ' (' + otherAbb + ')' : '' )
				: ggApptT( 'tzShowStudio', 'Show studio time' ) + ( otherAbb ? ' (' + otherAbb + ')' : '' );
			toggle.addEventListener( 'click', function () {
				state.showStudioTime = ! state.showStudioTime;
				renderSlots( state.lastSlots );
				// Keep an already-chosen slot's summary in the newly selected zone.
				if ( state.selectedSlot && selSlotEl ) {
					selSlotEl.textContent = slotLabel( state.selectedSlot, 'start' ) +
						' – ' + slotLabel( state.selectedSlot, 'end' );
				}
			} );
			tzNote.appendChild( toggle );

			slotGrid.parentNode.insertBefore( tzNote, slotGrid );
		}

		// Mount Stripe eagerly if configured + price > 0 (rule 78 — eager,
		// not lazy, so confirmCardPayment never fires without a payment
		// method attached).
		// A sliding-scale service (1.285.0) may be paid even when its suggested
		// amount is $0, so it mounts the card whenever the card wrapper exists.
		var isSliding = '1' === root.getAttribute( 'data-sliding' );
		if ( ( price > 0 || isSliding ) && config.stripePublishableKey && typeof window.Stripe === 'function' && cardMount ) {
			state.stripe = window.Stripe( config.stripePublishableKey );
			var elements = state.stripe.elements();
			state.cardElement = elements.create( 'card' );
			state.cardElement.mount( cardMount );
			state.cardElement.on( 'change', function ( e ) {
				// Tracked so submitBooking() can refuse to create a booking +
				// PaymentIntent the confirm step would immediately reject.
				state.cardComplete = !! e.complete;
				if ( cardErrors ) {
					cardErrors.textContent = e.error ? e.error.message : '';
				}
			} );
		}

		// Day click → load slots. Both the calendar grid and the day strip live
		// inside datesEl, so this one delegated handler covers either surface.
		datesEl.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '.gg-booking-appointment-day' );
			if ( ! btn ) { return; }

			var date = btn.getAttribute( 'data-date' );
			markActive( date );

			state.selectedDate = date;
			state.selectedSlot = null;
			bookPanel.style.display = 'none';

			loadSlots( date );
		} );

		// Calendar month nav (rule 147 A1b) — prev/next toggle the pre-rendered
		// month panels (PHP renders one per month spanned by the booking window).
		var calendar = root.querySelector( '.gg-booking-appointment-calendar' );
		if ( calendar ) {
			var panels   = calendar.querySelectorAll( '.gg-booking-appointment-cal-panel' );
			var calTitle = calendar.querySelector( '.gg-booking-appointment-cal-title' );
			var prevNav  = calendar.querySelector( '.gg-booking-appointment-cal-nav[data-cal-dir="prev"]' );
			var nextNav  = calendar.querySelector( '.gg-booking-appointment-cal-nav[data-cal-dir="next"]' );
			var curPanel = 0;

			calendar.addEventListener( 'click', function ( e ) {
				var nav = e.target.closest( '.gg-booking-appointment-cal-nav' );
				if ( ! nav || nav.disabled ) { return; }
				var next = curPanel + ( nav.getAttribute( 'data-cal-dir' ) === 'next' ? 1 : -1 );
				if ( next < 0 || next >= panels.length ) { return; }
				panels[ curPanel ].hidden = true;
				curPanel = next;
				panels[ curPanel ].hidden = false;
				if ( calTitle ) {
					calTitle.textContent = panels[ curPanel ].getAttribute( 'data-month-label' ) || '';
				}
				if ( prevNav ) { prevNav.disabled = ( curPanel === 0 ); }
				if ( nextNav ) { nextNav.disabled = ( curPanel === panels.length - 1 ); }
			} );
		}

		// Slot click → reveal book panel.
		slotGrid.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '.gg-booking-appointment-slot' );
			if ( ! btn || btn.disabled ) { return; }

			slotGrid.querySelectorAll( '.gg-booking-appointment-slot' ).forEach( function ( b ) {
				b.classList.remove( 'is-selected' );
			} );
			btn.classList.add( 'is-selected' );

			state.selectedSlot = {
				start_utc:   btn.getAttribute( 'data-start-utc' ),
				end_utc:     btn.getAttribute( 'data-end-utc' ),
				start_label: btn.getAttribute( 'data-start-label' ),
				end_label:   btn.getAttribute( 'data-end-label' ),
				capacity:    parseInt( btn.getAttribute( 'data-capacity' ), 10 ),
				seats_taken: parseInt( btn.getAttribute( 'data-seats-taken' ) || '0', 10 )
			};

			selSlotEl.textContent = state.selectedSlot.start_label + ' – ' + state.selectedSlot.end_label;
			bookPanel.style.display = 'block';
			updateStripeVisibility();
		} );

		if ( paySelect ) {
			paySelect.addEventListener( 'change', updateStripeVisibility );
			updateStripeVisibility();
		}

		if ( bookBtn ) {
			bookBtn.addEventListener( 'click', submitBooking );
		}

		// Waiver FIRST (1.205.0, #313, rule 175): details → waiver → payment.
		// Payment controls wait behind "Continue to waiver" while one is owed;
		// what is signed rides the first POST (see submitBooking).
		var waiverFirst = null;
		if ( '1' === root.getAttribute( 'data-gg-waiver-first' ) && bookPanel && window.GGWaiverFormStep && window.GGWaiverFormStep.gate ) {
			var apptTarget = function () {
				var r = root.querySelector( 'input[name="book_for_client_id"]:checked' );
				return r && parseInt( r.value, 10 ) > 0 ? parseInt( r.value, 10 ) : 0;
			};
			var apptEmailEl = root.querySelector( '.gg-booking-appointment-guest-email' );
			waiverFirst = window.GGWaiverFormStep.gate( {
				root:    bookPanel,
				form:    bookPanel,
				anchor:  root.querySelector( '.gg-booking-appointment-payment' ) || bookBtn,
				payment: function () {
					return [
						root.querySelector( '.gg-booking-appointment-payment' ),
						root.querySelector( '.gg-booking-appointment-bundle' ),
						root.querySelector( '.gg-booking-appointment-promo' ),
						cardWrap,
						root.querySelector( '.gg-booking-appointment-total' ),
						bookBtn
					];
				},
				params: function () {
					return { context: 'service', id: serviceId, book_for_client_id: apptTarget() };
				},
				email: function () {
					return apptEmailEl ? apptEmailEl.value.trim() : '';
				},
				isLoggedIn: ! apptEmailEl,
				validate: function () {
					var fields = bookPanel.querySelectorAll( 'input[required], .gg-booking-appointment-guest-name, .gg-booking-appointment-guest-email' );
					for ( var i = 0; i < fields.length; i++ ) {
						if ( fields[ i ].closest( '[data-gg-payment]' ) ) {
							continue;
						}
						if ( ! fields[ i ].value.trim() ) {
							showFeedback( ggApptT( 'nameEmailToBook', 'Please enter your name and email to book.' ), true );
							fields[ i ].focus();
							return false;
						}
					}
					showFeedback( '', false );
					return true;
				},
				restUrl: restUrl,
				nonce:   nonce,
				i18n:    config.i18n || {}
			} );
			if ( apptEmailEl ) {
				apptEmailEl.addEventListener( 'change', waiverFirst.identityChanged );
			}
			root.addEventListener( 'change', function ( e ) {
				if ( e.target && 'book_for_client_id' === e.target.name ) {
					waiverFirst.refresh().then( waiverFirst.identityChanged );
				}
			} );
		}

		// Family Accounts (Phase 2) — member selector + inline add-member +
		// per-member funding re-resolution.
		wireMemberSelector( root, paySelect, restUrl, nonce, serviceId, updateStripeVisibility );

		// Promo codes (#181) — own block; null when the widget rendered no row.
		var promo = wirePromo( root, restUrl, nonce, serviceId, paySelect, updateStripeVisibility );

		// Sliding scale (rule 135, 1.285.0): the client's own amount. The promo
		// box prices against it; changing it takes an applied code off (as on
		// the class form), since the discount was worked out on the old amount.
		var slidingEl = root.querySelector( '.gg-booking-appointment-sliding-amount' );
		if ( slidingEl ) {
			slidingEl.addEventListener( 'input', function () {
				if ( promo && typeof promo.setPrice === 'function' ) {
					promo.setPrice( parseFloat( slidingEl.value ) || 0 );
				}
			} );
		}

		// Buy-a-bundle (1.151.0) — the quantity block under the payment select;
		// null when the widget offered no bundle.
		var bundle = wireBundlePurchase( root, paySelect, currency );

		// Auto-load the initial day's slots on first render. PHP sets
		// data-initial-date (today, or the first offered day in calendar mode);
		// fall back to whatever cell is pre-marked active.
		var initialDate = datesEl.getAttribute( 'data-initial-date' );
		if ( ! initialDate ) {
			var firstActive = datesEl.querySelector( '.gg-booking-appointment-day.is-active' );
			initialDate = firstActive ? firstActive.getAttribute( 'data-date' ) : null;
		}
		if ( initialDate ) {
			markActive( initialDate );
			state.selectedDate = initialDate;
			loadSlots( initialDate );
		}

		// A different provider (A3): the times reload for them; a time picked
		// for someone else is dropped.
		if ( providerSel ) {
			providerSel.addEventListener( 'change', function () {
				state.selectedSlot = null;
				if ( bookPanel ) { bookPanel.style.display = 'none'; }
				if ( state.selectedDate ) { loadSlots( state.selectedDate ); }
			} );
		}

		// -----------------------------------------------------------------

		// Mark every day cell matching `date` active (and clear the rest), so the
		// calendar grid + the day strip stay in sync across a viewport switch.
		function markActive( date ) {
			datesEl.querySelectorAll( '.gg-booking-appointment-day' ).forEach( function ( b ) {
				var on = ( b.getAttribute( 'data-date' ) === date );
				b.classList.toggle( 'is-active', on );
				if ( b.hasAttribute( 'aria-selected' ) ) {
					b.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				}
			} );
		}

		function updateStripeVisibility() {
			if ( ! cardWrap ) { return; }
			var method = paySelect ? paySelect.value : '';
			// A bundle is a card purchase too — the same mount takes the card.
			cardWrap.style.display = ( 'stripe' === method || 'purchase_package' === method ) ? 'block' : 'none';
		}

		function loadSlots( date ) {
			showStatus( ggApptT( 'loadingSlots', 'Loading slots…' ), false );
			fetch( restUrl + 'services/' + serviceId + '/slots?date=' + encodeURIComponent( date ) + ( lengthMin > 0 ? '&duration=' + lengthMin : '' ) + ( providerId() > 0 ? '&provider=' + providerId() : '' ), {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': nonce }
			} )
				.then( function ( r ) {
					return r.json().then( function ( body ) {
						return { ok: r.ok, body: body };
					} );
				} )
				.then( function ( res ) {
					// Surface the server's own message on a non-2xx (e.g. a 404
					// "Service not found" or a 400 invalid date) rather than a
					// generic line.
					if ( ! res.ok ) {
						showStatus( ( res.body && res.body.message ) || 'Could not load slots.', true );
						return;
					}
					if ( ! res.body || ! Array.isArray( res.body.slots ) ) {
						showStatus( ggApptT( 'slotsLoadError', 'Could not load slots.' ), true );
						return;
					}
					// The studio's IANA zone travels with the payload; without it we can
					// only render the server's labels, which is the correct fallback.
					state.studioTz = res.body.timezone || '';
					renderSlots( res.body.slots );
				} )
				.catch( function () {
					showStatus( ggApptT( 'slotsNetworkError', 'Network error loading slots. Please try again.' ), true );
				} );
		}

		function renderSlots( slots ) {
			state.lastSlots = slots;
			slotGrid.innerHTML = '';
			if ( slots.length === 0 ) {
				if ( tzNote && tzNote.parentNode ) { tzNote.parentNode.removeChild( tzNote ); }
				tzNote = null;
				showStatus( ggApptT( 'noAvailability', 'No availability on this date.' ), false );
				return;
			}
			slots.forEach( function ( s ) {
				var startLabel = slotLabel( s, 'start' );
				var endLabel   = slotLabel( s, 'end' );
				var btn = document.createElement( 'button' );
				btn.type = 'button';
				btn.className = 'gg-booking-appointment-slot';
				btn.textContent = startLabel;
				btn.setAttribute( 'data-start-utc',   s.start_utc );
				btn.setAttribute( 'data-end-utc',     s.end_utc );
				// Display labels, so the selected-slot summary and the POST payload agree
				// with what the viewer actually clicked.
				btn.setAttribute( 'data-start-label', startLabel );
				btn.setAttribute( 'data-end-label',   endLabel );
				btn.setAttribute( 'data-capacity',    String( s.capacity ) );
				btn.setAttribute( 'data-seats-taken', String( s.seats_taken || 0 ) );

				if ( s.capacity > 1 ) {
					var remaining = document.createElement( 'span' );
					remaining.className = 'gg-booking-appointment-slot-seats';
					remaining.textContent = ' (' + s.capacity + ' left)';
					btn.appendChild( remaining );
				}

				slotGrid.appendChild( btn );
			} );

			renderTzNote();
		}

		function showStatus( text, isError ) {
			slotGrid.innerHTML = '';
			var p = document.createElement( 'p' );
			p.className = 'gg-booking-appointment-slot-status' + ( isError ? ' is-error' : '' );
			p.textContent = text;
			slotGrid.appendChild( p );
		}

		function submitBooking() {
			if ( state.busy ) { return; }
			if ( ! state.selectedSlot ) {
				showFeedback( ggApptT( 'pickSlot', 'Pick a slot first.' ), true );
				return;
			}

			// Waiver FIRST (#313): never reach payment with a waiver owed.
			if ( waiverFirst && waiverFirst.pending() ) {
				if ( waiverFirst.blockedMessage() ) {
					showFeedback( waiverFirst.blockedMessage(), true );
				} else {
					waiverFirst.start();
				}
				return;
			}

			// Pre-booking intake: the step must be complete before we submit.
			// UX only — the server enforces regardless (Step 2c-3).
			if ( intakeEl && '' !== intakeFormUuid && ! state.intakeEntryUuid ) {
				showFeedback( ggApptT( 'answerQuestionsBooking', 'Please answer the questions above before booking.' ), true );
				intakeEl.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				return;
			}

			var method = paySelect ? paySelect.value : 'stripe';

			// A sliding-scale amount of $0 books free: no card to confirm.
			var slidingAmount = slidingEl ? String( slidingEl.value || '' ).trim() : '';
			if ( slidingEl && '' !== slidingAmount && 0 === ( parseFloat( slidingAmount ) || 0 ) && ( 'stripe' === method || 'free' === method ) ) {
				method = 'free';
			}

			// Card gate: POST /appointments creates the booking AND the
			// PaymentIntent before the card is ever confirmed, so an empty or
			// incomplete card used to leave a seat-holding pending row behind
			// (which a logged-out booker could not cancel) and the immediate
			// retry landed on the waitlist. Refuse up front instead — Stripe
			// would refuse the confirm anyway.
			if ( ( 'stripe' === method || 'purchase_package' === method ) && state.cardElement && ! state.cardComplete ) {
				showFeedback( ggApptT( 'cardDetailsBeforeBooking', 'Please complete your card details before booking.' ), true );
				if ( cardErrors && ! cardErrors.textContent ) {
					cardErrors.textContent = ggApptT( 'cardIncomplete', 'Your card details are incomplete.' );
				}
				if ( cardWrap && typeof cardWrap.scrollIntoView === 'function' ) {
					cardWrap.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				}
				return;
			}

			state.busy = true;
			setBookBusy( true );
			showFeedback( ggApptT( 'submitting', 'Processing…' ), false );

			var hpEl = root.querySelector( '.gg-booking-appointment-hp' );
			var tsEl = root.querySelector( '.gg-booking-appointment-ts' );
			var payload = {
				service_id:     serviceId,
				slot_start_utc: state.selectedSlot.start_utc,
				duration_min:   lengthMin,
				provider_id:    providerId(),
				payment_method: method,
				notes:          notesEl ? notesEl.value : '',
				// Both spam fields are sent unconditionally — the server checks
				// that gg_check is PRESENT, not merely empty, so dropping the
				// key when the node is missing would look like a bot.
				gg_check:       hpEl ? hpEl.value : '',
				gg_ts:          tsEl ? tsEl.value : ''
			};
			if ( slidingEl && '' !== slidingAmount ) {
				payload.chosen_amount = slidingAmount;
			}

			// Pre-booking intake: forward the verified-entry handle.
			if ( state.intakeEntryUuid ) {
				payload.intake_entry_uuid = state.intakeEntryUuid;
			}

			// Guest booking (Phase 2.2): when the widget rendered name/email
			// fields (service allows guests + viewer not logged in), require
			// and forward them.
			var guestNameEl  = root.querySelector( '.gg-booking-appointment-guest-name' );
			var guestEmailEl = root.querySelector( '.gg-booking-appointment-guest-email' );
			if ( guestNameEl && guestEmailEl ) {
				var gName  = guestNameEl.value.trim();
				var gEmail = guestEmailEl.value.trim();
				if ( ! gName || ! gEmail ) {
					state.busy = false;
					setBookBusy( false );
					showFeedback( ggApptT( 'nameEmailToBook', 'Please enter your name and email to book.' ), true );
					return;
				}
				payload.guest_name  = gName;
				payload.guest_email = gEmail;
			}

			// Phone — forwarded + required when the widget rendered the field
			// (booking.require_phone), for guests AND logged-in bookers. The
			// server re-enforces in create_appointment(); this is UX.
			var guestPhoneEl = root.querySelector( '.gg-booking-appointment-guest-phone' );
			if ( guestPhoneEl ) {
				var gPhone = guestPhoneEl.value.trim();
				if ( guestPhoneEl.hasAttribute( 'required' ) && ! gPhone ) {
					state.busy = false;
					setBookBusy( false );
					showFeedback( ggApptT( 'phoneToBook', 'Please enter a phone number to book.' ), true );
					guestPhoneEl.focus();
					return;
				}
				payload.guest_phone = gPhone;
			}

			// Family Accounts (Phase 1) — book for a household member when one is
			// selected. Defaults to Myself (value 0); server gates via can_manage.
			var apptMemberRadio = root.querySelector( 'input[name="book_for_client_id"]:checked' );
			if ( apptMemberRadio && parseInt( apptMemberRadio.value, 10 ) > 0 ) {
				payload.book_for_client_id = parseInt( apptMemberRadio.value, 10 );
			}

			// Service Packs (#70) — the chosen pack row id rides along; the server
			// re-verifies ownership + service coverage before spending a session.
			if ( method === 'package' && paySelect ) {
				var apptPackOpt = paySelect.options[ paySelect.selectedIndex ];
				var apptPackId  = apptPackOpt ? parseInt( apptPackOpt.dataset.clientPackageId, 10 ) : 0;
				if ( apptPackId > 0 ) {
					payload.client_package_id = apptPackId;
				}
			}

			// Family Accounts (Phase 2) — when paying with the payer's own balance
			// spent on a member (owner='payer'), forward the debit target. Server
			// re-validates (actor + can_manage). Member's-own / self balance carry
			// the booked client and are left to the server default.
			if ( method === 'balance' && paySelect ) {
				var apptBalOpt = paySelect.options[ paySelect.selectedIndex ];
				if ( apptBalOpt && apptBalOpt.dataset.balanceClientId ) {
					var apptBalOwner = parseInt( apptBalOpt.dataset.balanceClientId, 10 );
					if ( apptBalOwner > 0 ) {
						payload.balance_client_id = apptBalOwner;
					}
				}
			}

			// Buy-a-bundle (1.151.0): the pack + quantity ride along; the card
			// itself is turned into a PaymentMethod inside sendBooking() so the
			// post-waiver replay mints a fresh one. Promo codes never apply to
			// a bundle purchase (the server refuses the combination).
			if ( method === 'purchase_package' ) {
				var bundleSel = bundle ? bundle.selection() : null;
				if ( ! bundleSel ) {
					state.busy = false;
					setBookBusy( false );
					showFeedback( ggApptT( 'chooseBundle', 'Please choose a session bundle.' ), true );
					return;
				}
				payload.purchase_package_id = bundleSel.packageId;
				payload.quantity            = bundleSel.quantity;
			}

			// Promo (#181): forward the validated code so the server re-derives
			// the discount from the service price. Added before lastPayload is
			// captured, so the post-waiver replay carries it too.
			if ( method !== 'purchase_package' && promo && promo.applied() ) {
				payload.promo_id   = promo.applied().promo_id;
				payload.promo_code = promo.applied().code;
				if ( promo.applied().final_amount <= 0 ) {
					payload.payment_method = 'free';
				}
			}

			// Waiver FIRST (#313): what was signed before payment rides the
			// first POST, so the server gate passes without a 403.
			if ( waiverFirst ) {
				waiverFirst.apply( payload );
			}

			state.lastPayload = payload;
			sendBooking( payload );
		}

		// POST the (possibly replayed) payload and route the outcome. Split out
		// of submitBooking() so the waiver flow can re-send the exact request
		// the server refused, without rebuilding it from the form.
		function sendBooking( payload ) {
			// Buy-a-bundle: the server charges synchronously (purchase-and-book
			// pattern), so it needs a PaymentMethod up front. Minted HERE, per
			// send, rather than in submitBooking(): a PaymentMethod used on a
			// confirm cannot be reused, and the waiver flow replays this exact
			// payload after a 403 — a fresh one each time keeps the replay valid.
			if ( 'purchase_package' === payload.payment_method && ! payload.payment_intent_id ) {
				if ( ! state.stripe || ! state.cardElement ) {
					handleBookingError( { message: ggApptT( 'cardNotReady', 'The card field is not ready yet. Please try again.' ) } );
					return;
				}
				state.stripe.createPaymentMethod( { type: 'card', card: state.cardElement } )
					.then( function ( pm ) {
						if ( pm.error ) {
							handleBookingError( { message: pm.error.message || 'Card details are incomplete.' } );
							return;
						}
						var withCard = Object.assign( {}, payload, { payment_method_id: pm.paymentMethod.id } );
						return postAppointment( withCard ).then( function ( res ) { routeBookingResponse( res, payload ); } );
					} )
					.catch( function () {
						handleBookingError( { message: ggApptT( 'networkErrorRetry', 'Network error. Please try again.' ) } );
					} );
				return;
			}

			postAppointment( payload )
				.then( function ( res ) { routeBookingResponse( res, payload ); } )
				.catch( function () {
					handleBookingError( { message: ggApptT( 'networkErrorRetry', 'Network error. Please try again.' ) } );
				} );
		}

		// Routes a POST /appointments outcome. `payload` is what was sent
		// (minus the one-shot payment_method_id) so a 3DS round-trip can
		// re-POST it with the confirmed intent's id.
		function routeBookingResponse( res, payload ) {
			if ( ! res.ok ) {
				handleBookingError( res.body );
				return;
			}
			var body = res.body || {};

			// Buy-a-bundle 3DS: the card needs authentication. Run it, then
			// re-POST with the confirmed intent's id — the server verifies it
			// against the intent's own metadata + amount before fulfilling.
			if ( 'requires_action' === body.status && body.client_secret ) {
				if ( ! state.stripe ) {
					handleBookingError( { message: ggApptT( 'cardNotReady', 'The card field is not ready yet. Please try again.' ) } );
					return;
				}
				state.stripe.handleCardAction( body.client_secret )
					.then( function ( actionResult ) {
						if ( actionResult.error ) {
							handleBookingError( { message: actionResult.error.message || 'Card authentication failed.' } );
							return;
						}
						var resubmit = Object.assign( {}, payload, { payment_intent_id: actionResult.paymentIntent.id } );
						delete resubmit.payment_method_id;
						return postAppointment( resubmit ).then( function ( r2 ) { routeBookingResponse( r2, payload ); } );
					} )
					.catch( function () {
						handleBookingError( { message: ggApptT( 'paymentInterrupted', 'Payment confirmation was interrupted. Please try again.' ) } );
					} );
				return;
			}

			// Stripe path: server returned a client_secret. Confirm
			// the payment client-side, then we're done — webhook
			// settles the row.
			if ( body.requires_payment && body.client_secret ) {
				confirmStripePayment( body );
				return;
			}

			handleBookingSuccess( body );
		}

		function postAppointment( payload ) {
			return fetch( restUrl + 'appointments', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce':   nonce
				},
				body: JSON.stringify( payload )
			} )
				.then( function ( r ) {
					return r.json().then( function ( body ) {
						return { ok: r.ok, body: body };
					} );
				} );
		}

		function confirmStripePayment( body ) {
			if ( ! state.stripe || ! state.cardElement ) {
				handleBookingError( { message: ggApptT( 'cardNotReady', 'The card field is not ready yet. Please try again.' ) } );
				return;
			}

			state.stripe.confirmCardPayment( body.client_secret, {
				payment_method: { card: state.cardElement }
			} )
				.then( function ( result ) {
					if ( result.error ) {
						// Cancel the (now unfunded) booking inline. We don't
						// have a service-bound cancel endpoint yet, so fall
						// back to /bookings/{id}/cancel which works for any
						// payment_status='pending' booking owned by the
						// caller (rule 79 — guest-cancel exception, but
						// applies here too since we're logged in).
						fireAndForgetCancel( body.booking_uuid || body.booking_id );
						handleBookingError( { message: result.error.message || 'Card payment failed.' } );
						return;
					}

					// Webhook will fire payment_intent.succeeded → flip the
					// booking to completed and dispatch the confirmation
					// email. From the UI's perspective, we're done.
					handleBookingSuccess( body );
				} )
				.catch( function () {
					fireAndForgetCancel( body.booking_uuid || body.booking_id );
					handleBookingError( { message: ggApptT( 'cardPaymentFailed', 'Card payment failed.' ) } );
				} );
		}

		// Prefer the uuid: the cancel route admits a logged-out booker only by
		// uuid (a numeric id → 401), and the whole point is releasing the seat
		// right now rather than waiting for the 15-minute sweep.
		function fireAndForgetCancel( bookingHandle ) {
			if ( ! bookingHandle ) { return; }
			fetch( restUrl + 'bookings/' + encodeURIComponent( bookingHandle ) + '/cancel', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
				body: JSON.stringify( { reason: 'Card payment did not complete.' } )
			} ).catch( function () { /* best-effort */ } );
		}

		function handleBookingSuccess( body ) {
			state.busy = false;
			setBookBusy( false );

			// Keep-the-bundle: the bundle was bought and kept, only the time was
			// refused after the charge (the slot went while the card was
			// processing). A success with a warning — never the red error box,
			// never "not charged": the buyer owns the bundle. The server's
			// message says both halves. No appointment-confirmed event, so a
			// modal host stays open and the message is read; "Choose another
			// time" reloads so the new bundle is offered as a way to pay.
			if ( 'package_only' === body.status ) {
				var warn = '<div class="gg-booking-appointment-success gg-booking-appointment-success--bundle-only">';
				warn    += '<div class="gg-booking-notice gg-booking-notice--warning" role="status">'
					+ escapeHtml( body.message || 'Your bundle is ready, but we couldn\'t book that time. Use it to book another time.' )
					+ '</div>';
				warn    += '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-appointment-pick-again">'
					+ escapeHtml( ggApptT( 'chooseAnotherTime', 'Choose another time' ) ) + '</button>';
				warn    += '</div>';
				root.innerHTML = warn;
				var again = root.querySelector( '.gg-booking-appointment-pick-again' );
				if ( again ) {
					again.addEventListener( 'click', function () { window.location.reload(); } );
				}
				return;
			}

			var msg = body.message || 'Appointment booked!';
			var html = '<div class="gg-booking-appointment-success">';
			html    += '<h3>' + escapeHtml( msg ) + '</h3>';
			if ( state.selectedSlot ) {
				html += '<p>' + escapeHtml( state.selectedSlot.start_label + ' – ' + state.selectedSlot.end_label ) + '</p>';
			}
			// Prefer the uuid-derived reference the server sends; fall back to
			// the raw id only for a server that predates it (or a row from
			// before the uuid backfill).
			var reference = body.reference || ( body.booking_id ? '#' + body.booking_id : '' );
			if ( reference ) {
				html += '<p class="gg-booking-appointment-success-id">'
					+ escapeHtml( ggApptT( 'referenceLabel', 'Reference: %s' ).replace( '%s', reference ) ) + '</p>';
			}
			// Buy-a-bundle (1.151.0): what is left on the pack just bought.
			if ( body.bundle ) {
				var left = body.bundle.sessions_remaining;
				html += '<p class="gg-booking-appointment-success-bundle">'
					+ escapeHtml( left === null || left === undefined
						? ggApptT( 'bundleUnlimited', 'Your bundle: unlimited sessions remaining' )
						: ggApptT( 'bundleRemaining', 'Your bundle: %1$s %2$s remaining' ).replace( '%1$s', String( left ) ).replace( '%2$s', ggApptSessions( left ) ) )
					+ '</p>';
			}
			html    += '</div>';

			root.innerHTML = html;
			root.classList.add( 'is-booked' );

			// Event-bus broadcast (spec §5): a calendar / showcase widget
			// elsewhere on the page can refresh; the modal host closes itself.
			document.dispatchEvent( new CustomEvent(
				'gather-grove-booking:appointment-confirmed',
				{ detail: { serviceId: serviceId, bookingId: body.booking_id || 0 } }
			) );
		}

		function handleBookingError( body ) {
			state.busy = false;
			setBookBusy( false );

			var code = ( body && body.code ) ? String( body.code ) : '';

			// Waiver gate (403 gg_waiver_required). The widget skips the render-time
			// waiver gate for logged-out bookers (no client row exists yet), so the
			// server is the first to notice a missing signature — by then it has
			// created the guest's client row and minted a signing token for it.
			// Swap the book panel for the signing flow and replay the same
			// payload once every waiver is signed. Nothing was charged: the
			// Stripe confirm only runs after a 2xx, so the replay is a plain
			// re-POST. Before this the refusal was shown with nothing to sign,
			// and a guest on a waiver-required service could never book (#180).
			var gate = ( body && body.data ) || {};
			if ( 'gg_waiver_required' === code && gate.waivers && gate.waivers.length && state.lastPayload ) {
				// #310: a guest bundle purchase created the account before the
				// gate; the replay proves it is this checkout's own by echoing
				// the gate's sign token.
				var apptSignToken = ( gate.data && gate.data.sign_token ) || gate.sign_token || '';
				if ( 'purchase_package' === state.lastPayload.payment_method && apptSignToken ) {
					state.lastPayload.sign_token = apptSignToken;
				}
				startWaiverFlow(
					gate.waivers,
					( gate.data && gate.data.sign_token ) || gate.sign_token || '',
					( gate.data && gate.data.entry_refusals ) || gate.entry_refusals || {}
				);
				return;
			}

			showFeedback( ( body && body.message ) || 'Booking failed. Please try again.', true );

			// Concurrent-booking parity with the class flow: if the slot filled
			// or vanished while the form was open, refresh the day's slots so the
			// stale option drops out and the client can pick another time.
			var refreshCodes = [ 'gg_capacity_full', 'gg_duplicate_booking', 'gg_no_availability', 'gg_invalid_slot', 'gg_slot_conflict' ];
			if ( refreshCodes.indexOf( code ) !== -1 && state.selectedDate ) {
				loadSlots( state.selectedDate );
			}

			// Intake backstop (spec §4.4): the server refused for a missing/
			// invalid intake entry (stale render, consumed uuid). Re-open the
			// step so the booker can (re-)submit, then book again.
			if ( 'gg_intake_required' === code && intakeEl ) {
				state.intakeEntryUuid = '';
				intakeEl.classList.remove( 'is-complete' );
				var intakeStatus = intakeEl.querySelector( '.gg-booking-appointment-intake-status' );
				var intakeForm   = intakeEl.querySelector( '.gg-booking-appointment-intake-form' );
				if ( intakeStatus ) { intakeStatus.style.display = 'none'; }
				if ( intakeForm )   { intakeForm.style.display = ''; }
				intakeEl.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			}
		}

		/**
		 * Step-through waiver signing in place of the book panel. Mirrors the
		 * class flow's renderWaiverSigningInto() (gather-grove-booking.js) —
		 * same markup classes so the shared stylesheet applies — but lives here
		 * because that bundle is not enqueued on appointment pages and rule 81
		 * keeps the IIFEs self-contained. The form-waiver step itself is the
		 * shared window.GGWaiverFormStep (gg-booking-waiver-form.js, #308).
		 *
		 * @param {Array}  waivers   [{id, title, content, version, form_backed, form_uuid}]
		 * @param {string} signToken Server-issued credential authorising a
		 *                           logged-out signature ('' when logged in).
		 * @param {Object} refusals  data.entry_refusals — why a presented form
		 *                           entry was refused, {waiverId: code}.
		 */
		function startWaiverFlow( waivers, signToken, refusals ) {
			var flowEl = root.querySelector( '.gg-booking-appointment-waiver-flow' );
			if ( ! flowEl ) {
				flowEl = document.createElement( 'div' );
				flowEl.className = 'gg-booking-appointment-waiver-flow';
				if ( bookPanel && bookPanel.parentNode ) {
					bookPanel.parentNode.insertBefore( flowEl, bookPanel );
				} else {
					root.appendChild( flowEl );
				}
			}
			if ( bookPanel ) { bookPanel.style.display = 'none'; }
			showFeedback( '', false );

			// A form waiver (form_backed) is completed as a form, never by
			// ticking a box — its content is only an introduction (#307). Since
			// #308 it is a step of this flow: the form renders here and the
			// booking replays with `waiver_entries` once it is submitted.
			var pending    = ( waivers || [] ).filter( function ( w ) { return w && w.id; } );
			var payload    = state.lastPayload || {};
			// Rides the replayed payload (set in finish()): it is also the
			// loop guard's memory of which entries were already sent.
			var entries    = payload.waiver_entries || [];
			var formStep   = window.GGWaiverFormStep;
			var i18n       = config.i18n || {};
			var isLoggedIn = ( undefined !== config.isLoggedIn ) ? !! config.isLoggedIn : ! payload.guest_email;
			var activeStep = null;

			function finish() {
				if ( entries.length ) {
					payload.waiver_entries = entries;
				} else {
					delete payload.waiver_entries;
				}
				if ( flowEl.parentNode ) { flowEl.parentNode.removeChild( flowEl ); }
				if ( bookPanel ) { bookPanel.style.display = 'block'; }
				state.busy = true;
				setBookBusy( true );
				showFeedback( ggApptT( 'submitting', 'Processing…' ), false );
				sendBooking( state.lastPayload );
			}

			// Back to the book panel with everything as it was: the gate refused
			// before any seat or charge.
			function leave() {
				if ( activeStep ) {
					activeStep.destroy();
					activeStep = null;
				}
				entries.length = 0;
				delete payload.waiver_entries;
				if ( flowEl.parentNode ) { flowEl.parentNode.removeChild( flowEl ); }
				if ( bookPanel ) { bookPanel.style.display = 'block'; }
				state.busy = false;
				setBookBusy( false );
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

				var decision = formStep.plan( waiver, entries, { email: payload.guest_email || '', isLoggedIn: isLoggedIn } );
				if ( decision.action === 'reused' ) {
					showNext();
					return;
				}
				if ( decision.action === 'refused' ) {
					// Loop guard: the entry just sent was refused — stop, say
					// why, offer Back. Never re-show the form automatically.
					showStopped( formStep.refusalMessage( ( refusals || {} )[ waiver.id ], i18n ) );
					return;
				}

				activeStep = formStep.render( flowEl, {
					waiver:          waiver,
					restUrl:         restUrl,
					nonce:           nonce,
					bookForClientId: payload.book_for_client_id || 0,
					email:           isLoggedIn ? '' : ( payload.guest_email || '' ),
					i18n:            i18n,
					onBack:          leave,
					onSubmitted:     function ( entryUuid ) {
						activeStep = null;
						entries.push( { waiver_id: Number( waiver.id ), entry_uuid: entryUuid, source: 'fresh' } );
						if ( ! isLoggedIn && payload.guest_email ) {
							formStep.remember( waiver.id, waiver.form_uuid || '', entryUuid, payload.guest_email );
						}
						showNext();
					}
				} );
			}

			function showNext() {
				if ( pending.length === 0 ) {
					finish();
					return;
				}

				var waiver = pending.shift();
				if ( waiver.form_backed ) {
					showFormWaiver( waiver );
					return;
				}
				flowEl.innerHTML = '';

				var titleEl = document.createElement( 'h3' );
				titleEl.className   = 'gg-booking-waiver-title';
				titleEl.textContent = waiver.title || '';

				// Server-sanitised the_content HTML (WaiverService::get_waiver_for_display).
				var contentEl = document.createElement( 'div' );
				contentEl.className = 'gg-booking-waiver-content';
				contentEl.innerHTML = waiver.content || '';

				var agreeLabel = document.createElement( 'label' );
				agreeLabel.className = 'gg-booking-waiver-agree-label';
				var checkbox = document.createElement( 'input' );
				checkbox.type      = 'checkbox';
				checkbox.id        = 'gg-booking-appt-waiver-agree-' + waiver.id;
				checkbox.className = 'gg-booking-waiver-agree-checkbox';
				agreeLabel.appendChild( checkbox );
				agreeLabel.appendChild( document.createTextNode( ' ' + ggApptT( 'waiverAgree', 'I have read and agree to this waiver.' ) ) );

				var waiverFeedback = document.createElement( 'div' );
				waiverFeedback.className = 'gg-booking-field-feedback';

				var signBtn = document.createElement( 'button' );
				signBtn.type        = 'button';
				signBtn.className   = 'gg-booking-btn gg-booking-btn--primary gg-booking-waiver-sign-btn';
				signBtn.textContent = ggApptT( 'waiverSign', 'Sign & Continue' );
				signBtn.disabled    = true;

				checkbox.addEventListener( 'change', function () {
					signBtn.disabled = ! checkbox.checked;
				} );

				signBtn.addEventListener( 'click', function () {
					signBtn.disabled    = true;
					signBtn.textContent = ggApptT( 'signing', 'Signing…' );
					waiverFeedback.textContent = '';

					signWaiver( waiver.id, waiver.version || '', signToken )
						.then( function ( result ) {
							if ( result.ok ) {
								showNext();
								return;
							}
							signBtn.disabled    = false;
							signBtn.textContent = ggApptT( 'waiverSign', 'Sign & Continue' );
							waiverFeedback.textContent = ( result.body && result.body.message ) || 'Something went wrong. Please try again.';
						} )
						.catch( function () {
							signBtn.disabled    = false;
							signBtn.textContent = ggApptT( 'waiverSign', 'Sign & Continue' );
							waiverFeedback.textContent = ggApptT( 'connectionError', 'Connection error. Please try again.' );
						} );
				} );

				flowEl.appendChild( titleEl );
				flowEl.appendChild( contentEl );
				flowEl.appendChild( agreeLabel );
				flowEl.appendChild( waiverFeedback );
				flowEl.appendChild( signBtn );
			}

			showNext();
			if ( typeof flowEl.scrollIntoView === 'function' ) {
				flowEl.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			}
		}

		// POST /waivers/{id}/sign. The sign token is what authorises a logged-out
		// signer (the server reads the client_id out of it); a logged-in signer
		// is authenticated by the cookie + nonce and the token is simply absent.
		// book_for_client_id rides along when the booking is for a household
		// member so the signature records against them (server re-checks
		// can_manage).
		function signWaiver( waiverId, version, signToken ) {
			var body = { version: version };
			if ( signToken ) {
				body.sign_token = signToken;
			}
			if ( state.lastPayload && state.lastPayload.book_for_client_id ) {
				body.book_for_client_id = state.lastPayload.book_for_client_id;
			}
			return fetch( restUrl + 'waivers/' + encodeURIComponent( waiverId ) + '/sign', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': nonce
				},
				body: JSON.stringify( body )
			} ).then( function ( r ) {
				return r.json().then( function ( b ) {
					return { ok: r.ok, body: b };
				}, function () {
					return { ok: r.ok, body: null };
				} );
			} );
		}

		function setBookBusy( busy ) {
			if ( ! bookBtn ) { return; }
			bookBtn.disabled = !! busy;
		}

		function showFeedback( text, isError ) {
			if ( ! feedback ) { return; }
			feedback.textContent = text;
			feedback.className = 'gg-booking-appointment-feedback' + ( isError ? ' is-error' : '' );
		}

		function escapeHtml( s ) {
			return String( s == null ? '' : s )
				.replace( /&/g, '&amp;' )
				.replace( /</g, '&lt;' )
				.replace( />/g, '&gt;' )
				.replace( /"/g, '&quot;' );
		}

		// Controller — the modal host calls teardown() on close so Stripe's
		// controller iframe doesn't accumulate across re-opens.
		api = {
			teardown: function () {
				if ( state.cardElement ) {
					try { state.cardElement.unmount(); } catch ( e ) { /* already gone */ }
					state.cardElement = null;
				}
				// Document-level intake listener must not survive the widget.
				if ( intakeEl && '' !== intakeFormUuid ) {
					document.removeEventListener( 'gg-forms:submitted', onIntakeSubmitted );
				}
			}
		};
		return api;
	}

	/**
	 * Buy-a-bundle (1.151.0) — the inline quantity block under the payment
	 * select.
	 *
	 * The widget renders one <option value="purchase_package"> per service
	 * pack the viewer could buy for this service, each carrying the pack's
	 * data-* (id, variable-qty flag, min/max, unit price, sessions per unit,
	 * fixed sessions/price). Selecting one reveals the block: a −/+ stepper on
	 * a variable pack (default = min, clamped to min..max) and the live
	 * "N sessions × $111 = $333 · 1 used for this appointment, N−1 saved for
	 * later" line; a fixed pack shows the summary only. The promo row hides
	 * while a bundle is chosen (the server refuses the combination). Every
	 * figure is display-only — the server recomputes from the package meta.
	 *
	 * Returns { selection() } → { packageId, quantity } for the chosen bundle
	 * option (null when none is selected), or null when no bundle was offered.
	 */
	function wireBundlePurchase( root, paySelect, currency ) {
		var block = root.querySelector( '.gg-booking-appointment-bundle' );
		if ( ! block || ! paySelect ) { return null; }

		var stepper  = block.querySelector( '.gg-booking-appointment-bundle-stepper' );
		var minusBtn = block.querySelector( '.gg-booking-appointment-bundle-minus' );
		var plusBtn  = block.querySelector( '.gg-booking-appointment-bundle-plus' );
		var input    = block.querySelector( '.gg-booking-appointment-bundle-qty' );
		var summary  = block.querySelector( '.gg-booking-appointment-bundle-summary' );
		var promoRow = root.querySelector( '[data-gg-appt-promo]' );
		var cur      = block.getAttribute( 'data-currency' ) || currency || 'USD';
		var qty      = 0;

		function money( n ) {
			if ( window.ggFormatMoney ) {
				return window.ggFormatMoney( n, cur );
			}
			try {
				return new Intl.NumberFormat( undefined, { style: 'currency', currency: cur } ).format( n );
			} catch ( e ) {
				return '$' + Number( n ).toFixed( 2 );
			}
		}

		function current() {
			var o = paySelect.options[ paySelect.selectedIndex ];
			return ( o && 'purchase_package' === o.value ) ? o : null;
		}

		function spec( o ) {
			var variable = '1' === o.dataset.variableQty;
			var min      = Math.max( 1, parseInt( o.dataset.qtyMin, 10 ) || 1 );
			var max      = Math.max( min, parseInt( o.dataset.qtyMax, 10 ) || min );
			return {
				packageId: parseInt( o.dataset.purchasePackageId, 10 ) || 0,
				variable:  variable,
				min:       variable ? min : 1,
				max:       variable ? max : 1,
				unitPrice: parseFloat( o.dataset.unitPrice ) || 0,
				perUnit:   Math.max( 1, parseInt( o.dataset.sessionsPerUnit, 10 ) || 1 ),
				fixedSessions: parseInt( o.dataset.fixedSessions, 10 ) || 0,
				fixedPrice:    parseFloat( o.dataset.fixedPrice ) || 0
			};
		}

		function clamp( n, sp ) {
			n = parseInt( n, 10 );
			if ( isNaN( n ) ) { n = sp.min; }
			return Math.min( sp.max, Math.max( sp.min, n ) );
		}

		function render() {
			var o = current();
			if ( promoRow ) { promoRow.style.display = o ? 'none' : ''; }
			if ( ! o ) {
				block.style.display = 'none';
				return;
			}
			var sp = spec( o );
			qty = clamp( qty || sp.min, sp );
			block.style.display = '';

			var sessions, total, line;
			if ( sp.variable ) {
				if ( stepper ) { stepper.style.display = ''; }
				if ( input ) {
					input.value = String( qty );
					input.min   = String( sp.min );
					input.max   = String( sp.max );
				}
				if ( minusBtn ) { minusBtn.disabled = qty <= sp.min; }
				if ( plusBtn )  { plusBtn.disabled  = qty >= sp.max; }
				sessions = qty * sp.perUnit;
				total    = Math.round( sp.unitPrice * qty * 100 ) / 100;
				line     = qty + ' ' + ggApptSessions( qty ) + ' × ' + money( sp.unitPrice ) + ' = ' + money( total );
			} else {
				if ( stepper ) { stepper.style.display = 'none'; }
				sessions = sp.fixedSessions;
				total    = sp.fixedPrice || sp.unitPrice;
				line     = sessions > 0
					? ggApptT( 'bundleSessionsFor', '%1$s sessions for %2$s' ).replace( '%1$s', String( sessions ) ).replace( '%2$s', money( total ) )
					: money( total );
			}
			var saved = Math.max( 0, sessions - 1 );
			line += ' · ' + ggApptT( 'bundleSplit', '1 used for this appointment, %1$s %2$s saved for later' ).replace( '%1$s', String( saved ) ).replace( '%2$s', ggApptSessions( saved ) );
			if ( summary ) { summary.textContent = line; }
		}

		paySelect.addEventListener( 'change', render );
		if ( minusBtn ) {
			minusBtn.addEventListener( 'click', function () {
				var o = current();
				if ( ! o ) { return; }
				qty = clamp( qty - 1, spec( o ) );
				render();
			} );
		}
		if ( plusBtn ) {
			plusBtn.addEventListener( 'click', function () {
				var o = current();
				if ( ! o ) { return; }
				qty = clamp( qty + 1, spec( o ) );
				render();
			} );
		}
		if ( input ) {
			input.addEventListener( 'change', function () {
				var o = current();
				if ( ! o ) { return; }
				qty = clamp( input.value, spec( o ) );
				render();
			} );
		}
		render();

		return {
			selection: function () {
				var o = current();
				if ( ! o ) { return null; }
				var sp = spec( o );
				return { packageId: sp.packageId, quantity: sp.variable ? clamp( qty || sp.min, sp ) : 1 };
			}
		};
	}

	/**
	 * Promo codes on the appointment rail (#181).
	 *
	 * Apply → POST /promo/validate (context appointments, the service price,
	 * the guest's typed email so per-client gates can run) → on success hold
	 * { promo_id, code, final_amount } for submitBooking() and rewrite the
	 * live Total line (and the deposit figure, recomputed from the discounted
	 * total with the service's deposit rule). Remove undoes all of it. The
	 * server recomputes every amount from the service price regardless.
	 *
	 * Returns { applied() } — null when the widget rendered no promo row.
	 */
	function wirePromo( root, restUrl, nonce, serviceId, paySelect, onTotalChanged ) {
		var row = root.querySelector( '[data-gg-appt-promo]' );
		if ( ! row ) { return null; }

		var input    = row.querySelector( '.gg-booking-appointment-promo-input' );
		var applyBtn = row.querySelector( '.gg-booking-appointment-promo-apply' );
		var feedback = row.querySelector( '.gg-booking-appointment-promo-feedback' );
		var totalEl  = row.querySelector( '.gg-booking-appointment-total' );
		var origEl   = row.querySelector( '.gg-booking-appointment-total-original' );
		var finalEl  = row.querySelector( '.gg-booking-appointment-total-final' );
		var depEl    = row.querySelector( '.gg-booking-appointment-total-deposit' );
		if ( ! input || ! applyBtn ) { return null; }

		var price        = parseFloat( row.getAttribute( 'data-price' ) || '0' );
		var currency     = row.getAttribute( 'data-currency' ) || 'USD';
		var depositType  = row.getAttribute( 'data-deposit-type' ) || 'none';
		var depositValue = parseFloat( row.getAttribute( 'data-deposit-value' ) || '0' );
		var applied      = null;
		var busy         = false;

		function money( n ) {
			if ( window.ggFormatMoney ) {
				return window.ggFormatMoney( n, currency );
			}
			try {
				return new Intl.NumberFormat( undefined, { style: 'currency', currency: currency } ).format( n );
			} catch ( e ) {
				return '$' + Number( n ).toFixed( 2 );
			}
		}

		// Same clamping as DepositCalculator::for_service(): a deposit that
		// meets or exceeds the total collapses to "no deposit".
		function depositFor( total ) {
			if ( 'none' === depositType || depositValue <= 0 || total <= 0 ) { return 0; }
			var d = 'percent' === depositType ? Math.round( total * depositValue ) / 100 : depositValue;
			d = Math.max( 0, Math.min( d, total ) );
			return d >= total ? 0 : Math.round( d * 100 ) / 100;
		}

		function say( text, isError ) {
			if ( ! feedback ) { return; }
			feedback.textContent = text || '';
			feedback.className = 'gg-booking-promo-feedback gg-booking-appointment-promo-feedback' + ( isError ? ' is-error' : ( text ? ' is-ok' : '' ) );
		}

		function renderTotal() {
			var finalAmount = applied ? applied.final_amount : price;
			if ( finalEl ) { finalEl.textContent = finalAmount <= 0 ? ggApptT( 'free', 'Free' ) : money( finalAmount ); }
			if ( origEl ) {
				origEl.textContent    = applied ? money( price ) : '';
				origEl.style.display  = applied ? '' : 'none';
			}
			if ( totalEl ) { totalEl.classList.toggle( 'is-discounted', !! applied ); }
			if ( depEl ) {
				var dep = depositFor( finalAmount );
				depEl.textContent    = dep > 0 ? ' · ' + money( dep ) + ' deposit now' : '';
				depEl.style.display  = dep > 0 ? '' : 'none';
			}
			syncPaymentSelect( finalAmount );
			if ( typeof onTotalChanged === 'function' ) { onTotalChanged(); }
		}

		// A code that zeroes the total makes the booking free: offer (and
		// select) a Free option so the card field hides and the payload says
		// so. Removing the code puts the select back the way it was.
		function syncPaymentSelect( finalAmount ) {
			if ( ! paySelect ) { return; }
			var freeOpt = paySelect.querySelector( 'option[data-gg-promo-free]' );
			if ( finalAmount <= 0 ) {
				if ( ! freeOpt ) {
					freeOpt = document.createElement( 'option' );
					freeOpt.value = 'free';
					freeOpt.textContent = ggApptT( 'free', 'Free' );
					freeOpt.setAttribute( 'data-gg-promo-free', '1' );
					paySelect.appendChild( freeOpt );
				}
				paySelect.value = 'free';
			} else if ( freeOpt ) {
				if ( paySelect.value === 'free' ) {
					paySelect.value = paySelect.querySelector( 'option[value="stripe"]' ) ? 'stripe' : paySelect.options[ 0 ].value;
				}
				freeOpt.parentNode.removeChild( freeOpt );
			}
		}

		function reset() {
			applied        = null;
			input.value    = '';
			input.disabled = false;
			applyBtn.textContent = ggApptT( 'promoApply', 'Apply' );
			say( '', false );
			renderTotal();
		}

		// Shows the viewer's (new) studio credit as a payment choice. The
		// server re-checks the balance at booking time (rule 126).
		function offerCredit( balance, formatted ) {
			var sel = paySelect;
			if ( ! sel || balance <= 0 ) {
				return;
			}
			var opt = sel.querySelector( 'option[value="balance"]:not([data-balance-owner="payer"]):not([data-balance-owner="member"])' );
			if ( ! opt ) {
				opt = document.createElement( 'option' );
				opt.value = 'balance';
				sel.insertBefore( opt, sel.firstChild );
			}
			opt.textContent = ggApptT( 'studioCreditAvailable', 'Studio credit (%s available)' ).replace( '%s', formatted || money( balance ) );
			if ( balance >= ( applied ? applied.final_amount : price ) ) {
				opt.selected = true;
				sel.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}

		function apply() {
			if ( busy ) { return; }
			if ( applied ) { reset(); return; }

			var code = ( input.value || '' ).trim();
			if ( ! code ) {
				say( ggApptT( 'enterPromo', 'Enter a promo code.' ), true );
				return;
			}

			// Guest bookers type their email in the panel; members are
			// resolved from the session server-side.
			var emailEl = root.querySelector( '.gg-booking-appointment-guest-email' );
			var body = {
				code:       code,
				context:    'appointments',
				service_id: serviceId,
				amount:     price,
				email:      emailEl ? ( emailEl.value || '' ).trim() : ''
			};

			busy = true;
			applyBtn.disabled = true;
			say( ggApptT( 'checkingEmail', 'Checking…' ), false );

			fetch( restUrl + 'promo/validate', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
				body: JSON.stringify( body )
			} )
				.then( function ( r ) { return r.json().then( function ( data ) { return { ok: r.ok, data: data }; } ); } )
				.then( function ( res ) {
					busy = false;
					applyBtn.disabled = false;
					var data = res.data || {};
					// A gift card in the promo box (1.182.0): it was redeemed
					// into studio credit — offer (and, when it covers the
					// booking, select) the credit option. Logged out: log in.
					if ( data.kind === 'gift_card' ) {
						applied = null;
						say( data.message || '', ! data.redeemed );
						if ( data.redeemed ) {
							input.value = '';
							offerCredit( parseFloat( data.new_balance ) || 0, data.new_balance_formatted || '' );
						} else if ( data.login_required && window.GGLogin && typeof window.GGLogin.open === 'function' ) {
							window.GGLogin.open( { onSuccess: function () { location.reload(); } } );
						}
						renderTotal();
						return;
					}
					if ( ! res.ok || ! data.valid ) {
						applied = null;
						say( data.message || 'Invalid promo code.', true );
						renderTotal();
						return;
					}
					applied = {
						promo_id:     parseInt( data.promo_id, 10 ) || 0,
						code:         code,
						final_amount: Math.max( 0, parseFloat( data.final_amount ) || 0 ),
						discount:     parseFloat( data.discount ) || 0,
						label:        data.label || ''
					};
					// Below the Stripe minimum the server books it free.
					if ( applied.final_amount > 0 && applied.final_amount < 0.5 ) { applied.final_amount = 0; }
					input.disabled = true;
					applyBtn.textContent = ggApptT( 'removeCode', 'Remove' );
					say( ( applied.label ? applied.label + ' ' : '' ) + ggApptT( 'promoApplied', 'applied!' ), false );
					renderTotal();
				} )
				.catch( function () {
					busy = false;
					applyBtn.disabled = false;
					applied = null;
					say( ggApptT( 'promoApplyError', 'Could not apply code. Please try again.' ), true );
					renderTotal();
				} );
		}

		applyBtn.addEventListener( 'click', apply );
		input.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key ) { e.preventDefault(); apply(); }
		} );

		return {
			applied: function () { return applied; },
			// Sliding scale (1.285.0): the amount the code applies to changed.
			setPrice: function ( next ) {
				price = next;
				if ( applied ) {
					reset();
					say( ggApptT( 'promoAmountChanged', 'The amount changed — apply your code again.' ), false );
				}
				renderTotal();
			}
		};
	}

	/**
	 * Family Accounts (Phase 2) — appointment member selector behaviour.
	 *
	 * On selecting a member: RE-RESOLVE the studio-credit balance options for the
	 * chosen member — the member's own balance + the payer's balance to spend on
	 * the member (the "who pays?" picker, §4.2; appointments have no packs). On
	 * "Myself": restore the viewer's own balance option. Also wires the inline
	 * "+ Add a family member" form to the household REST endpoints.
	 */
	function wireMemberSelector( root, paySelect, restUrl, nonce, serviceId, onRebuilt ) {
		var selector = root.querySelector( '.gg-booking-member-selector' );
		if ( ! selector ) {
			return;
		}

		// Snapshot the server-rendered self balance option(s) so "Myself" can
		// restore them without a round-trip.
		var selfBalanceHtml = [];
		// Same for the viewer's own service-pack options (Service Packs, #70):
		// packs are self-only in v1, so they leave while a member is picked and
		// come back on "Myself".
		var selfPackHtml = [];
		if ( paySelect ) {
			Array.prototype.forEach.call( paySelect.querySelectorAll( 'option[value="balance"]' ), function ( opt ) {
				selfBalanceHtml.push( opt.outerHTML );
			} );
			// Buy-a-bundle options (1.151.0) are self-only too.
			Array.prototype.forEach.call( paySelect.querySelectorAll( 'option[value="package"], option[value="purchase_package"]' ), function ( opt ) {
				selfPackHtml.push( opt.outerHTML );
			} );
		}

		function removePackOptions() {
			var hadPackSelected = paySelect.value === 'package' || paySelect.value === 'purchase_package';
			Array.prototype.forEach.call( paySelect.querySelectorAll( 'option[value="package"], option[value="purchase_package"]' ), function ( opt ) {
				opt.parentNode.removeChild( opt );
			} );
			if ( hadPackSelected ) {
				var first = paySelect.querySelector( 'option:not([disabled])' );
				if ( first ) { first.selected = true; }
			}
		}

		function restorePackOptions() {
			if ( ! selfPackHtml.length || paySelect.querySelector( 'option[value="package"], option[value="purchase_package"]' ) ) {
				return;
			}
			var anchor = paySelect.firstChild;
			selfPackHtml.forEach( function ( html ) {
				var tmp = document.createElement( 'select' );
				tmp.innerHTML = html;
				var opt = tmp.firstChild;
				if ( anchor ) { paySelect.insertBefore( opt, anchor ); }
				else { paySelect.appendChild( opt ); }
			} );
			var firstPack = paySelect.querySelector( 'option[value="package"]' );
			if ( firstPack ) { firstPack.selected = true; }
		}

		function rebuildBalanceOptions( balances ) {
			if ( ! paySelect ) {
				return;
			}
			var hadBalanceSelected = paySelect.value === 'balance';

			// Remove existing balance options.
			Array.prototype.forEach.call( paySelect.querySelectorAll( 'option[value="balance"]' ), function ( opt ) {
				opt.parentNode.removeChild( opt );
			} );

			// Insert fresh balance options before the stripe option (so balance
			// sits above card, matching the server render order).
			var stripeOpt = paySelect.querySelector( 'option[value="stripe"]' );
			balances.forEach( function ( bal ) {
				var opt = document.createElement( 'option' );
				opt.value = 'balance';
				opt.dataset.balanceClientId = bal.balance_client_id;
				opt.dataset.balanceOwner = bal.owner || '';
				opt.textContent = bal.label;
				if ( stripeOpt ) {
					paySelect.insertBefore( opt, stripeOpt );
				} else {
					paySelect.appendChild( opt );
				}
			} );

			// If a balance option was selected but is gone now, fall back to the
			// first remaining option (card / free).
			if ( hadBalanceSelected && paySelect.value !== 'balance' ) {
				var first = paySelect.querySelector( 'option:not([disabled])' );
				if ( first ) { first.selected = true; }
			}
			if ( typeof onRebuilt === 'function' ) { onRebuilt(); }
		}

		selector.addEventListener( 'change', function ( e ) {
			if ( ! e.target || e.target.name !== 'book_for_client_id' ) {
				return;
			}
			if ( ! paySelect ) {
				return;
			}
			var memberId = parseInt( e.target.value, 10 ) || 0;

			if ( memberId <= 0 ) {
				// "Myself" — restore the server-rendered self balance option(s)
				// and the viewer's own pack option(s).
				Array.prototype.forEach.call( paySelect.querySelectorAll( 'option[value="balance"]' ), function ( opt ) {
					opt.parentNode.removeChild( opt );
				} );
				var anchor = paySelect.querySelector( 'option[value="stripe"]' );
				selfBalanceHtml.forEach( function ( html ) {
					var tmp = document.createElement( 'select' );
					tmp.innerHTML = html;
					var opt = tmp.firstChild;
					if ( anchor ) { paySelect.insertBefore( opt, anchor ); }
					else { paySelect.appendChild( opt ); }
				} );
				restorePackOptions();
				if ( typeof onRebuilt === 'function' ) { onRebuilt(); }
				return;
			}

			// Member — packs are self-only (v1), then fetch the member + payer
			// balance options.
			removePackOptions();
			var url = restUrl + 'appointments/funding?service_id=' + encodeURIComponent( serviceId )
				+ '&book_for_client_id=' + encodeURIComponent( memberId )
				+ ( root.getAttribute( 'data-duration' ) ? '&duration_min=' + encodeURIComponent( root.getAttribute( 'data-duration' ) ) : '' );
			fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					rebuildBalanceOptions( ( data && data.balances ) || [] );
				} )
				.catch( function () {
					// Silent fail — drop balance, leave card/free.
					rebuildBalanceOptions( [] );
				} );
		} );

		wireMemberAdd( selector, restUrl, nonce );
	}

	/**
	 * Inline "+ Add a family member" for the appointment widget — mirrors the
	 * booking-form behaviour against the same household REST endpoints.
	 */
	function wireMemberAdd( selector, restUrl, nonce ) {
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
				setFeedback( ggApptT( 'householdAddNameOrEmail', 'Enter a name, or an email to link an adult.' ), false );
				return;
			}

			save.disabled = true;
			setFeedback( ggApptT( 'adding', 'Adding…' ), true );

			fetch( restUrl + endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
				body: JSON.stringify( body )
			} )
				.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
				.then( function ( result ) {
					save.disabled = false;
					if ( result.ok && result.body && result.body.invite ) {
						// Linking an adult sends an invitation; they join on accept.
						if ( emailEl ) { emailEl.value = ''; }
						setFeedback( result.body.message || '', true );
						return;
					}
					if ( ! result.ok || ! result.body || ! result.body.client_id ) {
						setFeedback( ( result.body && result.body.message ) || 'Could not add that member.', false );
						return;
					}
					appendMemberOption( selector, result.body );
					if ( nameEl ) { nameEl.value = ''; }
					if ( dobEl ) { dobEl.value = ''; }
					if ( emailEl ) { emailEl.value = ''; }
					setFeedback( '', true );
					panel.setAttribute( 'hidden', '' );
					toggle.setAttribute( 'aria-expanded', 'false' );
				} )
				.catch( function () {
					save.disabled = false;
					setFeedback( ggApptT( 'connectionError', 'Connection error. Please try again.' ), false );
				} );
		} );
	}

	/**
	 * Why a just-linked adult did not become a bookable option. Same copy and
	 * same placement rules as the booking form's version.
	 */
	function showLinkedAdultNote( selector, name ) {
		var note = selector.querySelector( '.gg-booking-member-selector__linked-note' );
		if ( ! note ) {
			note = document.createElement( 'p' );
			note.className = 'gg-booking-member-selector__linked-note';
			note.setAttribute( 'role', 'status' );
			selector.appendChild( note );
		}
		var linkedTpl = ggApptT( 'householdLinkedNote', '' );
		var who       = name ? name : ggApptT( 'thatPerson', 'That person' );
		note.textContent = linkedTpl
			? linkedTpl.split( '{name}' ).join( who )
			: who
				+ ' has been added to your household. Because they have their own account,'
				+ ' they choose whether you can book for them — they can turn that on from'
				+ ' the Household section of their account, or the studio can set it up.';
	}

	function appendMemberOption( selector, member ) {
		var options = selector.querySelector( '.gg-booking-member-selector__options' );
		if ( ! options ) {
			return;
		}

		// 🚨 Mirrors gather-grove-booking.js exactly (1.168.0): only a
		// dependent, or an adult who has agreed to be booked for, may be
		// offered. Appending a plain linked adult would name someone
		// AppointmentsController then refuses with 403. `--empty` stays put —
		// nothing bookable was added.
		if ( ! member.is_dependent && ! member.is_supported ) {
			showLinkedAdultNote( selector, member.name || '' );
			return;
		}

		var label = document.createElement( 'label' );
		label.className = 'gg-booking-member-selector__option';

		var input = document.createElement( 'input' );
		input.type = 'radio';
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

		// First member added to an empty household → promote out of the collapsed
		// "+ Add" mode so the full selector reveals (progressive disclosure).
		selector.classList.remove( 'gg-booking-member-selector--empty' );

		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	// -------------------------------------------------------------------
	// Modal host (Modal Arc PR-A2) — mount/teardown API + event bus.
	// -------------------------------------------------------------------

	// Public hooks the modal host uses to wire the fetched form fragment.
	window.GGAppointmentForm = {
		mount: function ( container ) {
			var scope = container || document;
			var root  = scope.querySelector( '.gg-booking-appointment-widget' );
			if ( root ) {
				modalInstance = initWidget( root );
			}
		},
		teardown: function () {
			if ( modalInstance && typeof modalInstance.teardown === 'function' ) {
				modalInstance.teardown();
			}
			modalInstance = null;
		}
	};

	// Fetches the per-service appointment form and opens it in GGModal. The
	// confirmed event auto-closes the modal after a beat; onClose tears down
	// Stripe + clears the deep-link hash.
	function openAppointmentModal( detail ) {
		detail = detail || {};
		var slug = detail.serviceSlug || detail.serviceId || '';
		if ( ! slug ) { return; }
		if ( typeof window.GGModal === 'undefined' ) { return; }

		// Already showing this service → no-op (guards double dispatch from
		// click + popstate landing on the same hash).
		if ( window.GGModal.isOpen && window.GGModal.isOpen() && modalInstance ) { return; }

		var config  = window.gatherGroveBooking || {};
		var restUrl = config.restUrl || '/wp-json/gather-grove/booking/v1/';
		var nonce   = config.nonce   || '';

		var confirmed = false;
		function onConfirmed() {
			confirmed = true;
			window.setTimeout( function () { window.GGModal.close(); }, 1800 );
		}

		// Date Picker Style for the popup: the trigger's own attrs win, else the
		// page's modal-host marker (so a showcase card open honours the host
		// widget's configured calendar/strip). Passed through to the fragment.
		var host      = document.querySelector( '[data-gg-appointment-host]' );
		var dateView  = detail.dateView || ( host && host.getAttribute( 'data-gg-date-view' ) ) || '';
		var calLayout = detail.calendarLayout || ( host && host.getAttribute( 'data-gg-calendar-layout' ) ) || '';
		// Per-instance Style scope for the body-mounted popup. Elementor scopes
		// the widget's Style CSS to its full {{WRAPPER}}, which expands to EITHER
		// `.elementor-element-{id} …` (short) OR
		// `.elementor-{post} .elementor-element.elementor-element-{id} …` (long),
		// depending on the Elementor build. We rebuild the FULL chain around the
		// fetched form so BOTH forms match — `.elementor-{post}` (outer) →
		// `.elementor-element.elementor-element-{id}` (inner). styleScope is also
		// passed as GGModal panelClass for the body, covering the short form.
		var styleScope = ( host && host.getAttribute( 'data-gg-style-scope' ) ) || '';
		var styleDoc   = ( host && host.getAttribute( 'data-gg-style-doc' ) ) || '';

		// Host widget identity → the fragment inherits the placed appointment
		// widget's saved content settings (service description / price / duration
		// toggles, book button label), so the popup matches what the studio
		// configured, not just its CSS.
		var hostEl   = ( host && host.getAttribute( 'data-gg-host-el' ) ) || '';
		var hostPost = ( host && host.getAttribute( 'data-gg-host-post' ) ) || '';

		// Per-placement palette: prefer the firing trigger's vars (passed in the
		// open-event detail); otherwise read the appointment widget's own wrapper
		// (via its host marker) so showcase / deep-link opens still match. Inherit
		// → the studio brand (a visual no-op).
		var paletteVars = detail.paletteVars
			|| window.GGModal.readPaletteVars( host && host.closest( '.gg-booking-widget-inner' ) );

		var formUrl = restUrl + 'booking-form?service=' + encodeURIComponent( slug );
		if ( dateView )  { formUrl += '&date_view=' + encodeURIComponent( dateView ); }
		if ( calLayout ) { formUrl += '&calendar_layout=' + encodeURIComponent( calLayout ); }
		if ( hostEl && hostPost ) {
			formUrl += '&host_el=' + encodeURIComponent( hostEl )
				+ '&host_post=' + encodeURIComponent( hostPost );
		}

		// A side-by-side calendar needs room for the month + the times column, so
		// widen the popup; the strip / stacked layouts stay medium.
		var modalWidth = ( dateView === 'calendar' && calLayout !== 'stacked' ) ? 'wide' : 'medium';

		fetch(
			formUrl,
			{ credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } }
		)
			.then( function ( r ) { return r.json(); } )
			.then( function ( data ) {
				if ( ! data || ! data.html ) {
					throw new Error( 'No appointment form returned.' );
				}

				document.addEventListener( 'gather-grove-booking:appointment-confirmed', onConfirmed );

				// Rebuild the Elementor wrapper chain around the form so the
				// widget's per-instance Style CSS (scoped to {{WRAPPER}}) matches
				// inside the body-mounted modal. Inner div carries the compound
				// `.elementor-element.elementor-element-{id}`; the optional outer
				// div carries `.elementor.elementor-{post}` for the long-form
				// selector. Falls back to the raw HTML if no scope was provided.
				var scopedHtml = data.html;
				if ( styleScope ) {
					scopedHtml = '<div class="elementor-element ' + styleScope + '">' + data.html + '</div>';
					if ( styleDoc ) {
						scopedHtml = '<div class="elementor ' + styleDoc + '">' + scopedHtml + '</div>';
					}
				}

				window.GGModal.open( {
					title:      data.title || '',
					width:      modalWidth,
					// Co-class the dialog so the AppointmentBooking's card-chrome
					// Style controls (paired `.gg-modal.gg-booking-appointment-modal …`)
					// skin the modal popup, and the in-modal widget-card stripper can scope.
					dialogClass: 'gg-booking-appointment-modal',
					panelClass: styleScope,
					paletteVars: paletteVars,
					content:    scopedHtml,
					onMount: function () {
						window.GGAppointmentForm.mount( window.GGModal.getBody() );
					},
					onClose: function () {
						document.removeEventListener( 'gather-grove-booking:appointment-confirmed', onConfirmed );
						window.GGAppointmentForm.teardown();
						// Let listeners (showcase) clear the #book-service hash.
						document.dispatchEvent( new CustomEvent(
							'gather-grove-booking:appointment-modal-closed',
							{ detail: { confirmed: confirmed } }
						) );
					}
				} );
			} )
			.catch( function () {
				window.GGModal.open( {
					width:   'narrow',
					content: '<p class="gg-modal__error">'
						+ ggApptH( 'bookingFormLoadError', 'Sorry — the booking form could not load. Please try again.' )
						+ '</p>'
				} );
			} );
	}

	// The host listens for showcase / deep-link triggers.
	document.addEventListener( 'gather-grove-booking:open-appointment-modal', function ( e ) {
		openAppointmentModal( e.detail || {} );
	} );

	// This widget's own "Book" button (Modal display) dispatches the same open
	// event the host listens for. Capture phase + stopPropagation (rule 49) so
	// the real <a href> fallback doesn't navigate first. The isOpen guard stops
	// a double-open when a Services Showcase is also on the page (its generic
	// a[data-gg-service-slug] handler would otherwise fire on this trigger too).
	document.addEventListener( 'click', function ( e ) {
		var trigger = e.target.closest( '.gg-booking-appointment-modal-trigger' );
		if ( ! trigger ) { return; }

		// Picker trigger (A2): no pinned service — open the service-chooser popup.
		if ( trigger.getAttribute( 'data-gg-appointment-picker' ) ) {
			e.preventDefault();
			e.stopPropagation();
			if ( window.GGModal && window.GGModal.isOpen && window.GGModal.isOpen() ) { return; }
			openPickerModal( trigger );
			return;
		}

		var slug = trigger.getAttribute( 'data-gg-service-slug' );
		if ( ! slug ) { return; }
		e.preventDefault();
		e.stopPropagation();
		if ( window.GGModal && window.GGModal.isOpen && window.GGModal.isOpen() ) { return; }
		document.dispatchEvent( new CustomEvent(
			'gather-grove-booking:open-appointment-modal',
			{ detail: {
				serviceSlug:    slug,
				source:         'trigger',
				dateView:       trigger.getAttribute( 'data-gg-date-view' ) || '',
				calendarLayout: trigger.getAttribute( 'data-gg-calendar-layout' ) || '',
				// Carry the FIRING widget's palette so the modal matches the
				// placement that opened it (not the shared host marker).
				paletteVars:    window.GGModal.readPaletteVars( trigger.closest( '.gg-booking-widget-inner' ) )
			} }
		) );
	}, true );

	// Opens the service-chooser popup: clones the hidden picker template beside
	// the trigger into GGModal, then wires it (the dropdown loads the chosen
	// service's form into the picker mount inside the modal).
	function openPickerModal( trigger ) {
		if ( typeof window.GGModal === 'undefined' ) { return; }
		var tpl = trigger.parentNode
			? trigger.parentNode.querySelector( '.gg-booking-appointment-picker' )
			: null;
		if ( ! tpl ) { return; }

		// Clone the template, drop the [hidden] flag so it shows in the modal.
		var clone = tpl.cloneNode( true );
		clone.removeAttribute( 'hidden' );
		var wrap = document.createElement( 'div' );
		wrap.className = 'gg-booking-appointment-picker-wrap';
		wrap.appendChild( clone );

		var modalPicker = null;

		window.GGModal.open( {
			title:   trigger.textContent || '',
			width:   'medium',
			paletteVars: window.GGModal.readPaletteVars( trigger.closest( '.gg-booking-widget-inner' ) ),
			content: wrap.outerHTML,
			onMount: function () {
				modalPicker = window.GGModal.getBody().querySelector( '.gg-booking-appointment-picker' );
				if ( modalPicker ) { initPicker( modalPicker ); }
			},
			onClose: function () {
				// Tear down the form mounted by the picker (Stripe), if any.
				if ( modalPicker && modalPicker.__ggCurrent && typeof modalPicker.__ggCurrent.teardown === 'function' ) {
					modalPicker.__ggCurrent.teardown();
				}
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
