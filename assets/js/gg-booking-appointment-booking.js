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
				return new Intl.DateTimeFormat( undefined, {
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

			mount.innerHTML = '<p class="gg-booking-appointment-slot-status">Loading…</p>';
			fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( ! data || ! data.html ) {
						mount.innerHTML = '<p class="gg-booking-appointment-slot-status is-error">Could not load this service. Please try again.</p>';
						return;
					}
					mount.innerHTML = data.html;
					var root = mount.querySelector( '.gg-booking-appointment-widget' );
					if ( root ) { pickerEl.__ggCurrent = initWidget( root ); }
				} )
				.catch( function () {
					mount.innerHTML = '<p class="gg-booking-appointment-slot-status is-error">Network error. Please try again.</p>';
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
			busy:         false,
			// Timezone display. studioTz comes from the slots response; viewerTz from Intl.
			// showStudioTime lets the viewer flip back to studio time — useful when they're
			// coordinating with someone who IS in the studio's zone.
			studioTz:       '',
			viewerTz:       TZ.viewer(),
			showStudioTime: false,
			lastSlots:      [],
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
				? 'Times shown in studio time' + ( abbr ? ' (' + abbr + ')' : '' ) + '.'
				: 'Times shown in your timezone' + ( abbr ? ' (' + abbr + ')' : '' ) + '.';
			tzNote.appendChild( txt );

			var toggle = document.createElement( 'button' );
			toggle.type = 'button';
			toggle.className = 'gg-booking-appointment-tz-toggle';
			toggle.textContent = state.showStudioTime
				? 'Show my time' + ( otherAbb ? ' (' + otherAbb + ')' : '' )
				: 'Show studio time' + ( otherAbb ? ' (' + otherAbb + ')' : '' );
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
		if ( price > 0 && config.stripePublishableKey && typeof window.Stripe === 'function' && cardMount ) {
			state.stripe = window.Stripe( config.stripePublishableKey );
			var elements = state.stripe.elements();
			state.cardElement = elements.create( 'card' );
			state.cardElement.mount( cardMount );
			state.cardElement.on( 'change', function ( e ) {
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

		// Family Accounts (Phase 2) — member selector + inline add-member +
		// per-member funding re-resolution.
		wireMemberSelector( root, paySelect, restUrl, nonce, serviceId, updateStripeVisibility );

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
			cardWrap.style.display = ( 'stripe' === method ) ? 'block' : 'none';
		}

		function loadSlots( date ) {
			showStatus( 'Loading slots…', false );
			fetch( restUrl + 'services/' + serviceId + '/slots?date=' + encodeURIComponent( date ), {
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
						showStatus( 'Could not load slots.', true );
						return;
					}
					// The studio's IANA zone travels with the payload; without it we can
					// only render the server's labels, which is the correct fallback.
					state.studioTz = res.body.timezone || '';
					renderSlots( res.body.slots );
				} )
				.catch( function () {
					showStatus( 'Network error loading slots. Please try again.', true );
				} );
		}

		function renderSlots( slots ) {
			state.lastSlots = slots;
			slotGrid.innerHTML = '';
			if ( slots.length === 0 ) {
				if ( tzNote && tzNote.parentNode ) { tzNote.parentNode.removeChild( tzNote ); }
				tzNote = null;
				showStatus( 'No availability on this date.', false );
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
				showFeedback( 'Pick a slot first.', true );
				return;
			}

			// Pre-booking intake: the step must be complete before we submit.
			// UX only — the server enforces regardless (Step 2c-3).
			if ( intakeEl && '' !== intakeFormUuid && ! state.intakeEntryUuid ) {
				showFeedback( 'Please answer the questions above before booking.', true );
				intakeEl.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				return;
			}

			var method = paySelect ? paySelect.value : 'stripe';
			state.busy = true;
			setBookBusy( true );
			showFeedback( 'Processing…', false );

			var hpEl = root.querySelector( '.gg-booking-appointment-hp' );
			var tsEl = root.querySelector( '.gg-booking-appointment-ts' );
			var payload = {
				service_id:     serviceId,
				slot_start_utc: state.selectedSlot.start_utc,
				payment_method: method,
				notes:          notesEl ? notesEl.value : '',
				// Both spam fields are sent unconditionally — the server checks
				// that gg_check is PRESENT, not merely empty, so dropping the
				// key when the node is missing would look like a bot.
				gg_check:       hpEl ? hpEl.value : '',
				gg_ts:          tsEl ? tsEl.value : ''
			};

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
					showFeedback( 'Please enter your name and email to book.', true );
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
					showFeedback( 'Please enter a phone number to book.', true );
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

			postAppointment( payload )
				.then( function ( res ) {
					if ( ! res.ok ) {
						handleBookingError( res.body );
						return;
					}
					var body = res.body || {};

					// Stripe path: server returned a client_secret. Confirm
					// the payment client-side, then we're done — webhook
					// settles the row.
					if ( body.requires_payment && body.client_secret ) {
						confirmStripePayment( body );
						return;
					}

					handleBookingSuccess( body );
				} )
				.catch( function () {
					handleBookingError( { message: 'Network error. Please try again.' } );
				} );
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
				handleBookingError( { message: 'Card field is not ready.' } );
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
						fireAndForgetCancel( body.booking_id );
						handleBookingError( { message: result.error.message || 'Card payment failed.' } );
						return;
					}

					// Webhook will fire payment_intent.succeeded → flip the
					// booking to completed and dispatch the confirmation
					// email. From the UI's perspective, we're done.
					handleBookingSuccess( body );
				} )
				.catch( function () {
					fireAndForgetCancel( body.booking_id );
					handleBookingError( { message: 'Card payment failed.' } );
				} );
		}

		function fireAndForgetCancel( bookingId ) {
			if ( ! bookingId ) { return; }
			fetch( restUrl + 'bookings/' + bookingId + '/cancel', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': nonce }
			} ).catch( function () { /* best-effort */ } );
		}

		function handleBookingSuccess( body ) {
			state.busy = false;
			setBookBusy( false );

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
					+ escapeHtml( 'Reference: ' + reference ) + '</p>';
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
			showFeedback( ( body && body.message ) || 'Booking failed. Please try again.', true );

			// Concurrent-booking parity with the class flow: if the slot filled
			// or vanished while the form was open, refresh the day's slots so the
			// stale option drops out and the client can pick another time.
			var refreshCodes = [ 'gg_capacity_full', 'gg_duplicate_booking', 'gg_no_availability', 'gg_invalid_slot' ];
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
		return {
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
		if ( paySelect ) {
			Array.prototype.forEach.call( paySelect.querySelectorAll( 'option[value="balance"]' ), function ( opt ) {
				selfBalanceHtml.push( opt.outerHTML );
			} );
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
				// "Myself" — restore the server-rendered self balance option(s).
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
				if ( typeof onRebuilt === 'function' ) { onRebuilt(); }
				return;
			}

			// Member — fetch the member + payer balance options.
			var url = restUrl + 'appointments/funding?service_id=' + encodeURIComponent( serviceId )
				+ '&book_for_client_id=' + encodeURIComponent( memberId );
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
				setFeedback( 'Enter a name, or an email to link an adult.', false );
				return;
			}

			save.disabled = true;
			setFeedback( 'Adding…', true );

			fetch( restUrl + endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
				body: JSON.stringify( body )
			} )
				.then( function ( r ) { return r.json().then( function ( b ) { return { ok: r.ok, body: b }; } ); } )
				.then( function ( result ) {
					save.disabled = false;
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
					setFeedback( 'Connection error. Please try again.', false );
				} );
		} );
	}

	function appendMemberOption( selector, member ) {
		var options = selector.querySelector( '.gg-booking-member-selector__options' );
		if ( ! options ) {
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
						+ 'Sorry — the booking form could not load. Please try again.'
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
