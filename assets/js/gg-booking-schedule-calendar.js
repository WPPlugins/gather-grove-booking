( function () {
	'use strict';

	// Boot a single calendar container from its data-attribute config. Used by
	// every boot path below. Idempotent: tears down a prior FullCalendar instance
	// first, because the Elementor editor re-fires element_ready on every control
	// change — without teardown each edit would stack another calendar on the node.
	function bootElement( el ) {
		if ( ! el || ! window.FullCalendar ) return;
		if ( el.__ggCalInstance ) {
			try { el.__ggCalInstance.destroy(); } catch ( e ) {}
			el.__ggCalInstance = null;
		}
		var config;
		try {
			config = JSON.parse( el.getAttribute( 'data-gg-booking-calendar' ) || '{}' );
		} catch ( e ) {
			return;
		}
		if ( ! config.containerId ) return;
		el.__ggCalInstance = initCalendar( config );
	}

	// Boot every calendar on the page from its own data-attribute (no global).
	function bootAll() {
		if ( ! window.FullCalendar ) return;
		var nodes = document.querySelectorAll( '[data-gg-booking-calendar]' );
		Array.prototype.forEach.call( nodes, bootElement );
	}

	// Live frontend / any non-Elementor context: boot once the DOM is ready.
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', bootAll );
	} else {
		bootAll();
	}

	// Elementor editor + Elementor frontend: (re)boot whenever the ScheduleWidget
	// renders. In the EDITOR this fires on the initial drop AND on every control
	// change — so the studio sees the REAL calendar update live (true WYSIWYG)
	// instead of a static mock. bootElement() tears down the prior instance so
	// repeated renders never stack.
	window.addEventListener( 'elementor/frontend/init', function () {
		if ( ! window.elementorFrontend || ! elementorFrontend.hooks ) return;
		elementorFrontend.hooks.addAction(
			'frontend/element_ready/gg_schedule.default',
			function ( $scope ) {
				var root = ( $scope && $scope[0] ) ? $scope[0] : null;
				if ( ! root ) return;
				var el = ( root.matches && root.matches( '[data-gg-booking-calendar]' ) )
					? root
					: root.querySelector( '[data-gg-booking-calendar]' );
				if ( el ) bootElement( el );
			}
		);
	} );

	// A booking confirmed elsewhere on the page (e.g. the GGModal booking-host
	// opened from a popover "Book" button) changes seat counts the calendar is
	// showing. The card/list views refresh via fetchFragment(), which skips
	// calendar view by design — so the calendar refetches its own events here
	// instead. Event-bus decoupled (no reference to the modal/core code); every
	// calendar on the page refetches via its per-node instance handle.
	document.addEventListener( 'gg:booking:confirmed', function () {
		var nodes = document.querySelectorAll( '[data-gg-booking-calendar]' );
		Array.prototype.forEach.call( nodes, function ( el ) {
			if ( el.__ggCalInstance ) {
				try { el.__ggCalInstance.refetchEvents(); } catch ( e ) {}
			}
		} );
	} );

	// Picks the calendar's initial sub-view based on viewport. URL param already
	// cascades into both initialView and mobileInitialView server-side, so an
	// explicit user choice / shared link wins regardless of device.
	function pickInitialView( config ) {
		const isMobile = window.matchMedia( '(max-width: 767px)' ).matches;
		const desktop  = config.initialView       || 'dayGridMonth';
		const mobile   = config.mobileInitialView || 'listWeek';
		return isMobile ? mobile : desktop;
	}

	// Mobile collapses the year and uses short month names so the title fits
	// alongside the prev/next/today buttons (which are stacked into their own
	// row by CSS at the same 767px breakpoint).
	function pickTitleFormat() {
		if ( window.matchMedia( '(max-width: 767px)' ).matches ) {
			return { month: 'short', day: 'numeric' };
		}
		return { month: 'long', day: 'numeric', year: 'numeric' };
	}

	function initCalendar( config ) {
		const el = document.getElementById( config.containerId );
		if ( ! el ) return;

		const calendar = new FullCalendar.Calendar( el, {
			initialView: pickInitialView( config ),
			timeZone: config.timezone,
			// Space-separated (NOT comma) so FullCalendar renders each button
			// standalone instead of welding prev/next + the view switcher into
			// .fc-button-group segments (shared borders / touching). Standalone
			// buttons become direct .fc-toolbar-chunk children, so the chunk's
			// `gap: var(--gg-cal-toolbar-button-gap)` spaces them into individual
			// pills — matching the editor placeholder mock (which renders them
			// ungrouped). Comma here was the cause of "editor spaced, live touching".
			headerToolbar: {
				left: 'prev next today',
				center: 'title',
				right: 'dayGridMonth timeGridWeek listWeek'
			},
			titleFormat: pickTitleFormat(),
			// Week/Day all-day row — hidden unless the widget opts in (config
			// default is false, so legacy calendars without the key also hide it).
			allDaySlot: !! config.allDaySlot,
			windowResize: function () {
				calendar.setOption( 'titleFormat', pickTitleFormat() );
			},
			height: 'auto',
			scrollTime: '04:00:00',
			slotMinTime: '04:00:00',
			views: {
				dayGridMonth: {
					// Render timed events as colored pills (class-name only)
					// instead of FullCalendar's default "dot + time + title".
					eventDisplay: 'block',
					displayEventTime: false
				}
			},
			// Editor Sample-data mode feeds a static dummy-events array (built in
			// PHP) so the calendar previews populated even with zero real sessions
			// — parity with the Card/List Sample/Real toggle. Real data + the live
			// page use the REST event source below.
			events: Array.isArray( config.sampleEvents ) ? config.sampleEvents : function ( fetchInfo, successCallback, failureCallback ) {
				const params = new URLSearchParams( Object.assign( {
					start: fetchInfo.startStr,
					end: fetchInfo.endStr,
					image_source: config.imageSource || 'featured'
				}, config.filters ) );

				fetch( config.restUrl + '?' + params.toString(), {
					headers: { 'X-WP-Nonce': config.nonce }
				} )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) { successCallback( Array.isArray( data ) ? data : [] ); } )
					.catch( failureCallback );
			},
			eventClick: function ( info ) {
				info.jsEvent.preventDefault();
				openPopover( info.event, info.el, config );
			},
			eventDidMount: function ( info ) {
				if ( info.event.extendedProps.is_full ) {
					info.el.classList.add( 'gg-booking-cal-event--full' );
				}
				// FullCalendar's default stylesheet doesn't reliably apply
				// event.backgroundColor to dayGridMonth/timeGrid block events
				// (shows FC's default blue instead of the class color). Force it
				// inline for those views. In LIST view, info.el is the whole
				// <tr.fc-list-event> row — filling it with the saturated class
				// color behind dark text kills contrast (esp. on mobile, where
				// listWeek is the default). Leave list rows alone so FC renders
				// its native neutral row + color-coded dot.
				var color  = info.event.backgroundColor || info.event.borderColor;
				var isList = ( info.view.type || '' ).indexOf( 'list' ) === 0; // listWeek / listMonth
				if ( color && ! isList ) {
					info.el.style.backgroundColor = color;
					info.el.style.borderColor     = color;
				}
			},
			datesSet: function ( dateInfo ) {
				const url = new URL( window.location.href );
				url.searchParams.set( 'gg_cal_view', dateInfo.view.type );
				window.history.replaceState( {}, '', url.toString() );
			}
		} );

		calendar.render();

		// Wire filter form to calendar — intercept submit, update URL, refetch.
		wireFilterForm( config.containerId, calendar, config );

		// Return the instance so bootElement() can destroy() it before a
		// re-render (the Elementor editor re-fires element_ready on each edit).
		return calendar;
	}

	function wireFilterForm( containerId, calendar, config ) {
		const form = document.querySelector(
			'[data-gg-booking-calendar-filter="true"][data-gg-booking-calendar-target="' + containerId + '"]'
		);
		if ( ! form ) return;

		function applyFilters() {
			const data = new FormData( form );
			const url  = new URL( window.location.href );

			const filterKeys = [ 'gg_category', 'ggrove_instructor', 'ggrove_location', 'gg_type', 'gg_level', 'gg_search' ];
			filterKeys.forEach( function ( key ) {
				const val = data.get( key ) || '';
				if ( val ) {
					url.searchParams.set( key, val );
				} else {
					url.searchParams.delete( key );
				}
			} );

			url.searchParams.set( 'gg_cal_view', calendar.view.type );
			window.history.replaceState( {}, '', url.toString() );

			config.filters = {
				category_id:   parseInt( data.get( 'gg_category' )   || '0', 10 ),
				instructor_id: parseInt( data.get( 'ggrove_instructor' ) || '0', 10 ),
				location_id:   parseInt( data.get( 'ggrove_location' )   || '0', 10 ),
				type_id:       parseInt( data.get( 'gg_type' )       || '0', 10 ),
				level_id:      parseInt( data.get( 'gg_level' )      || '0', 10 ),
				// Free-text class-name search (D1). Spread into the events
				// request as `search`; the calendar REST binds it via a LIKE.
				search:        ( data.get( 'gg_search' ) || '' ).trim()
			};

			const calEl = document.getElementById( containerId );
			if ( calEl ) {
				const currentData = JSON.parse( calEl.dataset.ggCalendar || '{}' );
				currentData.filters = config.filters;
				calEl.dataset.ggCalendar = JSON.stringify( currentData );
			}

			calendar.refetchEvents();
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			applyFilters();
		} );

		// Live filtering (D1) — parity with the card/list views: dropdowns
		// refetch on change, search refetches debounced as the visitor types.
		// The submit button stays as the no-JS fallback.
		let searchTimer;
		form.addEventListener( 'change', function ( e ) {
			if ( e.target.name === 'gg_search' ) return; // search → input handler
			applyFilters();
		} );
		form.addEventListener( 'input', function ( e ) {
			if ( e.target.name !== 'gg_search' ) return;
			window.clearTimeout( searchTimer );
			searchTimer = window.setTimeout( applyFilters, 300 );
		} );
	}

	// -------------------------------------------------------------------------
	// Popover / drawer
	// -------------------------------------------------------------------------

	let activePopover = null;

	function openPopover( event, anchorEl, config ) {
		closePopover();

		const props      = event.extendedProps;
		const isMobile   = window.innerWidth < 768;
		const bookingUrl = bookingHref( config, props );
		const i18n       = config.i18n;

		// Toggle flags from widget Content tab. Default 'yes' for backward
		// compat with calendars rendered before the toggles were wired.
		const showBadges      = ( config.showBadges      || 'yes' ) === 'yes';
		// Course / Enrollment popover bits (feedback #4). isCourse is always
		// false in the free build (no enrollment events), so these never surface.
		const showCourseBadge  = ( config.showCourseBadge  || 'yes' ) === 'yes';
		const showSessionCount = ( config.showSessionCount || 'yes' ) === 'yes';
		const isCourse         = !! props.is_course;
		const courseSessions   = parseInt( props.course_sessions, 10 ) || 0;
		const showDate        = ( config.showDate        || 'yes' ) === 'yes';
		const showTime        = ( config.showTime        || 'yes' ) === 'yes';
		const showDuration    = ( config.showDuration    || 'yes' ) === 'yes';
		const showInstructor  = ( config.showInstructor  || 'yes' ) === 'yes';
		const showLocation    = ( config.showLocation    || 'yes' ) === 'yes';
		const showRoom        = ( config.showRoom        || 'no'  ) === 'yes';
		const showPrice       = ( config.showPrice       || 'yes' ) === 'yes';
		const showCapacity    = ( config.showCapacity    || 'yes' ) === 'yes';
		const showDescription = ( config.showDescription || 'yes' ) === 'yes';

		let spotsHtml = '';
		if ( showCapacity ) {
			if ( props.status === 'cancelled' ) {
				spotsHtml = '<span class="gg-badge gg-badge--cancelled">' + escHtml( i18n.cancelled ) + '</span>';
			} else if ( props.is_full ) {
				spotsHtml = '<span class="gg-badge gg-badge--full">' + escHtml( i18n.full ) + '</span>'
					+ ( props.capacity > 0 ? ' <span class="gg-booking-cal-popover__waitlist">' + escHtml( i18n.waitlistAvail ) + '</span>' : '' );
			} else {
				const left = props.seats_remaining;
				const label = left === 1 ? i18n.oneSpotLeft : i18n.spotsLeft.replace( '%d', left );
				const cls   = left <= 3 ? 'gg-badge--warning' : 'gg-badge--confirmed';
				spotsHtml = '<span class="gg-badge ' + cls + '">' + escHtml( label ) + '</span>';
			}
		}

		// duration_label is formatted server-side by DurationFormatter (the
		// studio's Duration Display: "7 hr" / "1 hr 30 min" / "420 min"), so the
		// popover reads the same as every other surface. The bare-minutes
		// fallback only covers a cached payload from before the label existed.
		const durationText = props.duration_label
			? props.duration_label
			: ( props.duration_mins > 0 ? props.duration_mins + ' ' + i18n.mins : '' );
		const durationHtml = ( showDuration && props.duration_mins > 0 && durationText )
			? '<span class="gg-booking-cal-popover__duration">' + escHtml( durationText ) + '</span>'
			: '';

		// Date / Time gate independently (rule 117 / feedback #3). Built from the
		// split date_local / time_local props. Pre-split (cached) payloads only
		// carry the combined start_local — show it if either part is enabled.
		// The __when div is omitted entirely when nothing remains to show.
		const whenParts = [];
		if ( props.date_local || props.time_local ) {
			if ( showDate && props.date_local ) {
				whenParts.push( props.date_local );
			}
			if ( showTime && props.time_local ) {
				whenParts.push( props.time_local );
			}
		} else if ( ( showDate || showTime ) && props.start_local ) {
			whenParts.push( props.start_local );
		}
		const whenText = whenParts.join( ' · ' );
		const whenHtml = ( whenText || durationHtml )
			? '<div class="gg-booking-cal-popover__when">' + escHtml( whenText ) + durationHtml + '</div>'
			: '';

		const photoHtml = props.instructor_photo
			? '<img src="' + escAttr( props.instructor_photo ) + '" class="gg-booking-cal-popover__photo" alt="">'
			: '';

		let actionHtml = '';
		if ( props.status !== 'cancelled' ) {
			if ( isCourse && props.enrollment_open === false ) {
				// Registration window closed (or class inactive) — say so up
				// front instead of offering an Enroll CTA that dead-ends on
				// "Enrollment for this course has closed" inside the panel.
				actionHtml = '<button type="button" class="gg-booking-btn gg-booking-btn--secondary gg-booking-cal-popover__book" disabled>'
					+ escHtml( i18n.enrollmentClosed || 'Enrollment closed' ) + '</button>';
			} else if ( isCourse ) {
				// Enroll CTA — opens the enrollment panel in GGModal when Book
				// behaviour = 'modal' (the booking-form fragment short-circuits to
				// the course panel for enrollment-mode sessions; the panel mounts
				// its own Stripe flow inside the modal). The real href is the
				// fallback (JS off / no GGModal / no booking runtime), and
				// 'navigate' keeps it full-page. Matches the card/list Enroll.
				let enrollLabel = i18n.enroll;
				if ( showSessionCount && courseSessions > 0 ) {
					enrollLabel += ' — ' + i18n.sessionsCount.replace( '%d', courseSessions );
				}
				const enrollModalAttr = ( 'modal' === ( config.bookButtonBehavior || 'modal' ) ) ? ' data-gg-modal="1"' : '';
				actionHtml = bookingUrl
					? '<a href="' + escAttr( bookingUrl ) + '"' + enrollModalAttr + ' class="gg-booking-btn gg-booking-btn--primary gg-booking-cal-popover__book" data-action="enroll">' + escHtml( enrollLabel ) + '</a>'
					: '';
			} else {
				const btnClass = props.is_full ? 'gg-booking-btn--secondary' : 'gg-booking-btn--primary';
				const btnLabel = props.is_full ? i18n.joinWaitlist : i18n.bookNow;
				// data-gg-modal makes gather-grove-booking-core.js intercept the
				// click (capture phase) and open the booking-form in GGModal,
				// matching the Schedule card/list Book buttons. The real href is
				// the fallback (JS off / no GGModal / no booking runtime). Gated
				// on the widget's Book behaviour so 'navigate' keeps full-page.
				const modalAttr = ( 'modal' === ( config.bookButtonBehavior || 'modal' ) ) ? ' data-gg-modal="1"' : '';
				actionHtml = bookingUrl
					? '<a href="' + escAttr( bookingUrl ) + '"' + modalAttr + ' class="gg-booking-btn ' + btnClass + ' gg-booking-cal-popover__book">' + escHtml( btnLabel ) + '</a>'
					: '';
			}
		}

		const viewHtml = props.class_url
			? '<a href="' + escAttr( props.class_url ) + '" class="gg-booking-cal-popover__view-link">' + escHtml( i18n.viewClass ) + '</a>'
			: '';

		// Course badge (feedback #4) leads the badge row, independent of showBadges.
		const courseBadgeHtml = ( isCourse && showCourseBadge )
			? '<span class="gg-badge gg-badge--course">' + escHtml( i18n.courseBadge ) + '</span>'
			: '';
		const typeLevelHtml = showBadges ? [
			props.type_name  ? '<span class="gg-badge gg-badge--type">'  + escHtml( props.type_name )  + '</span>' : '',
			props.level_name ? '<span class="gg-badge gg-badge--level">' + escHtml( props.level_name ) + '</span>' : '',
			props.age_name   ? '<span class="gg-badge gg-badge--age">'   + escHtml( props.age_name )   + '</span>' : ''
		].join( '' ) : '';
		const badgesHtml = courseBadgeHtml + typeLevelHtml;

		// "N sessions" line for courses (feedback #4).
		const sessionCountHtml = ( isCourse && showSessionCount && courseSessions > 0 )
			? '<div class="gg-booking-cal-popover__session-count">' + escHtml( i18n.sessionsCount.replace( '%d', courseSessions ) ) + '</div>'
			: '';

		// Featured image banner — only shown when the widget toggle is on
		// AND the class actually has a thumbnail. The colored class strip
		// sits above the image so the class color is still visible at the
		// very top edge of the popover even when an image is shown.
		const imageHtml = ( config.showClassImage === 'yes' && props.class_image )
			? '<div class="gg-booking-cal-popover__image"><img src="' + escAttr( props.class_image ) + '" alt=""></div>'
			: '';

		const html = ''
			+ '<div class="gg-booking-cal-popover__color-strip" style="background:' + escAttr( props.color ) + ';"></div>'
			+ imageHtml
			+ '<div class="gg-booking-cal-popover__header">'
			+   '<h3 class="gg-booking-cal-popover__title">' + escHtml( event.title ) + '</h3>'
			+   '<button type="button" class="gg-booking-cal-popover__close" aria-label="' + escAttr( i18n.close ) + '"><svg class="gg-booking-cal-popover__close-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6 18 18M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>'
			+ '</div>'
			+ '<div class="gg-booking-cal-popover__body">'
			+   ( badgesHtml ? '<div class="gg-booking-cal-popover__badges">' + badgesHtml + '</div>' : '' )
			+   whenHtml
			+   sessionCountHtml
			+   ( showInstructor  && props.instructor_name ? '<div class="gg-booking-cal-popover__instructor">' + photoHtml + '<span>' + ( props.instructor_url ? '<a href="' + escAttr( props.instructor_url ) + '">' + escHtml( props.instructor_name ) + '</a>' : escHtml( props.instructor_name ) ) + '</span>' + ( props.instructor_co ? ' <span class="gg-booking-cal-popover__co-instructors">' + escHtml( props.instructor_co ) + '</span>' : '' ) + '</div>' : '' )
			+   ( showLocation    && props.location_name   ? '<div class="gg-booking-cal-popover__location">' + ( props.location_url ? '<a href="' + escAttr( props.location_url ) + '">' + escHtml( props.location_name ) + '</a>' : escHtml( props.location_name ) ) + '</div>' : '' )
			+   ( showRoom        && props.room_name       ? '<div class="gg-booking-cal-popover__room">' + ( props.room_url ? '<a href="' + escAttr( props.room_url ) + '">' + escHtml( props.room_name ) + '</a>' : escHtml( props.room_name ) ) + '</div>' : '' )
			+   ( showPrice       && props.price           ? '<div class="gg-booking-cal-popover__price">' + escHtml( props.price ) + '</div>' : '' )
			+   ( showDescription && props.description     ? '<p class="gg-booking-cal-popover__desc">' + escHtml( props.description ) + '</p>' : '' )
			+   ( spotsHtml ? '<div class="gg-booking-cal-popover__capacity">' + spotsHtml + '</div>' : '' )
			+ '</div>'
			+ '<div class="gg-booking-cal-popover__footer">'
			+   actionHtml
			+   viewHtml
			+ '</div>';

		const popover = document.createElement( 'div' );
		popover.className = 'gg-booking-cal-popover' + ( isMobile ? ' gg-booking-cal-popover--drawer' : '' );
		popover.innerHTML = html;
		popover.setAttribute( 'role', 'dialog' );
		popover.setAttribute( 'aria-modal', 'true' );

		let backdrop = null;
		if ( isMobile ) {
			backdrop = document.createElement( 'div' );
			backdrop.className = 'gg-booking-cal-popover-backdrop';
			document.body.appendChild( backdrop );
			backdrop.addEventListener( 'click', closePopover );
		}

		// The popover is body-mounted, so (like the booking modal) it doesn't
		// inherit the schedule widget's per-placement palette vars set inline on
		// the .gg-booking-widget-inner wrapper. Copy them onto the popover so it
		// matches the widget's palette (its armored book button reads --gg-color-primary).
		// Inherit → the widget's resolved studio values, so it still propagates.
		if ( window.GGModal && typeof window.GGModal.readPaletteVars === 'function' ) {
			var ggCalEl    = document.getElementById( config.containerId );
			var ggWidgetEl = ggCalEl && ggCalEl.closest( '.gg-booking-widget-inner' );
			var ggPalette  = window.GGModal.readPaletteVars( ggWidgetEl );
			Object.keys( ggPalette ).forEach( function ( prop ) {
				popover.style.setProperty( prop, ggPalette[ prop ] );
			} );
		}

		document.body.appendChild( popover );
		activePopover = { el: popover, backdrop: backdrop };

		if ( ! isMobile ) {
			positionPopover( popover, anchorEl );
			// Re-place on resize (rotation, window drag) — one per frame.
			let resizeQueued = false;
			activePopover.onResize = function () {
				if ( resizeQueued ) return;
				resizeQueued = true;
				requestAnimationFrame( function () {
					resizeQueued = false;
					if ( activePopover && activePopover.el === popover && anchorEl.isConnected ) {
						positionPopover( popover, anchorEl );
					}
				} );
			};
			window.addEventListener( 'resize', activePopover.onResize );
		}

		// Defer the --open toggle one frame so the initial state lands in
		// the DOM before the transition starts (otherwise the browser
		// collapses both states and skips the animation).
		requestAnimationFrame( function () {
			popover.classList.add( 'gg-booking-cal-popover--open' );
			if ( backdrop ) {
				backdrop.classList.add( 'gg-booking-cal-popover-backdrop--open' );
			}
		} );

		const closeBtn = popover.querySelector( '.gg-booking-cal-popover__close' );
		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', closePopover );
		}

		if ( ! isMobile ) {
			setTimeout( function () {
				document.addEventListener( 'click', onOutsideClick );
			}, 0 );
		}

		document.addEventListener( 'keydown', onEscape );
	}

	function closePopover() {
		if ( ! activePopover ) return;

		const el       = activePopover.el;
		const backdrop = activePopover.backdrop;

		// Trigger exit transition by removing the --open class. The CSS
		// transitions on .gg-booking-cal-popover (opacity+transform) and the
		// drawer/backdrop variants run in reverse over ~320–420ms; a
		// matched setTimeout removes the nodes once the animation is done.
		el.classList.remove( 'gg-booking-cal-popover--open' );
		if ( backdrop ) {
			backdrop.classList.remove( 'gg-booking-cal-popover-backdrop--open' );
		}

		const removeDelay = el.classList.contains( 'gg-booking-cal-popover--drawer' ) ? 420 : 320;
		setTimeout( function () {
			el.remove();
			if ( backdrop ) {
				backdrop.remove();
			}
		}, removeDelay );

		if ( activePopover.onResize ) {
			window.removeEventListener( 'resize', activePopover.onResize );
		}
		activePopover = null;
		document.removeEventListener( 'click', onOutsideClick );
		document.removeEventListener( 'keydown', onEscape );
	}

	// ── Popover placement ────────────────────────────────────────────────
	//
	// 🚨 The bug this replaces (The Paeony, 2026-09-25): placement assumed a
	// 360×300 popover and flipped it ABOVE the event whenever there wasn't room
	// below — straight under a sticky site header, which then covered the
	// title and close button. It knew neither the popover's real size nor that
	// anything sat on top of the viewport.
	//
	// Split in two so the decision is testable without faking a layout engine
	// (tests/js/README.md): computePopoverPlacement() is pure arithmetic over
	// numbers the caller measured; positionPopover() does the measuring.

	/**
	 * Where the popover goes, in VIEWPORT coordinates.
	 *
	 * Below the event if it fits; else above it if it fits under the top
	 * obstruction (sticky header / admin bar); else scroll the event up to just
	 * under the obstruction and place it below — never behind the header.
	 *
	 * @param {Object} m
	 * @param {{top:number,bottom:number,left:number}} m.anchor   Event rect (viewport).
	 * @param {{width:number,height:number}}           m.popover  Measured popover size.
	 * @param {{width:number,height:number}}           m.viewport Window inner size.
	 * @param {number}                                 m.obstruction Bottom edge (viewport px) of whatever is pinned to the top; 0 for nothing.
	 * @return {{top:number,left:number,scrollBy:number,side:string}}
	 */
	function computePopoverPlacement( m ) {
		const GAP    = 8;
		const EDGE   = 16;
		const topMin = m.obstruction + GAP;
		const botMax = m.viewport.height - GAP;
		const h      = m.popover.height;
		const w      = m.popover.width;

		let left = m.anchor.left;
		if ( left + w > m.viewport.width - EDGE ) {
			left = m.viewport.width - w - EDGE;
		}
		if ( left < GAP ) {
			left = GAP;
		}

		if ( m.anchor.bottom + GAP + h <= botMax ) {
			return { top: m.anchor.bottom + GAP, left: left, scrollBy: 0, side: 'below' };
		}
		if ( m.anchor.top - GAP - h >= topMin ) {
			return { top: m.anchor.top - GAP - h, left: left, scrollBy: 0, side: 'above' };
		}

		// Neither side fits in the visible band: bring the event up to just under
		// the obstruction and open below it. The page scrolls; the popover is
		// document-positioned, so it lands where the event now is.
		const scrollBy = m.anchor.top - topMin;
		const anchorH  = m.anchor.bottom - m.anchor.top;
		return { top: topMin + anchorH + GAP, left: left, scrollBy: scrollBy, side: 'scrolled' };
	}

	/**
	 * Bottom edge, in viewport px, of anything fixed/sticky hugging the top of
	 * the viewport (a theme's sticky header, the WP admin bar). Probed at three
	 * points along the top edge rather than guessing selectors, so it works for
	 * any theme. Layout-dependent: exercised in a real browser, not jsdom.
	 */
	function topObstruction( ignoreEl ) {
		let bottom = 0;
		const vw   = window.innerWidth;
		const vh   = window.innerHeight;
		if ( typeof document.elementFromPoint !== 'function' ) {
			return 0;
		}
		[ 8, Math.round( vw / 2 ), Math.max( 8, vw - 8 ) ].forEach( function ( x ) {
			let el = document.elementFromPoint( x, 1 );
			while ( el && el !== document.body && el !== document.documentElement ) {
				if ( ignoreEl && ignoreEl.contains( el ) ) {
					break;
				}
				const pos = window.getComputedStyle( el ).position;
				if ( 'fixed' === pos || 'sticky' === pos ) {
					const r = el.getBoundingClientRect();
					// Only a bar pinned at the top — not a full-screen overlay.
					if ( r.top <= 1 && r.bottom > bottom && r.height < vh / 2 ) {
						bottom = r.bottom;
					}
					break;
				}
				el = el.parentElement;
			}
		} );
		return bottom;
	}

	function positionPopover( popover, anchorEl ) {
		const rect = anchorEl.getBoundingClientRect();
		const placement = computePopoverPlacement( {
			anchor:      { top: rect.top, bottom: rect.bottom, left: rect.left },
			// Real size. Transforms used by the open animation don't affect
			// offsetWidth/Height; the old 360/300 guesses are only a fallback.
			popover:     { width: popover.offsetWidth || 300, height: popover.offsetHeight || 360 },
			viewport:    { width: window.innerWidth, height: window.innerHeight },
			obstruction: topObstruction( popover ),
		} );

		if ( placement.scrollBy ) {
			window.scrollBy( 0, placement.scrollBy );
		}

		// Document coordinates (the popover is position:absolute on <body>), so
		// it scrolls WITH the event. Deliberately not re-placed on scroll:
		// chasing the viewport makes it jump under the reader's thumb, and an
		// outside click / Escape already closes it. Resize re-places it (below).
		popover.style.top  = ( placement.top + window.scrollY ) + 'px';
		popover.style.left = ( placement.left + window.scrollX ) + 'px';
	}

	// Test seam (tests/js/calendar-popover-placement.test.js): the pure
	// placement decision only — nothing that touches the page.
	window.GGCalendarPopover = window.GGCalendarPopover || {};
	window.GGCalendarPopover.computePlacement = computePopoverPlacement;
	window.GGCalendarPopover.bookingHref      = bookingHref;

	function onOutsideClick( e ) {
		if ( activePopover && ! activePopover.el.contains( e.target ) ) {
			closePopover();
		}
	}

	function onEscape( e ) {
		if ( e.key === 'Escape' ) closePopover();
	}

	function buildBookingUrl( base, sessionId ) {
		if ( ! base ) return '';
		const sep = base.indexOf( '?' ) >= 0 ? '&' : '?';
		return base + sep + 'session_id=' + encodeURIComponent( sessionId );
	}

	// The popover's Book / Enroll href. 🚨 Modal booking must NOT depend on a
	// booking page existing: the modal interceptor in gather-grove-booking-core.js
	// only reads `session_id` off the href and fetches the form itself. The
	// Paeony (2026-09-25, booking#281) never ran the Starter Page importer, so
	// `general.booking_page_url` was empty and every popover showed only "View
	// Class" — a priced, live class nobody could book. With no booking page the
	// href falls back to the class page, then the current page, which is where a
	// JS-off visitor lands; 'navigate' mode keeps the class page as its only
	// fallback because there is no form to navigate to. Exposed for tests.
	function bookingHref( config, props ) {
		const behaviour = config.bookButtonBehavior || 'modal';
		let base = config.bookingUrl || '';
		if ( ! base ) {
			base = props.class_url || ( 'modal' === behaviour ? window.location.pathname : '' );
		}
		return buildBookingUrl( base, props.session_id );
	}

	function escHtml( str ) {
		const d = document.createElement( 'div' );
		d.appendChild( document.createTextNode( String( str ) ) );
		return d.innerHTML;
	}

	function escAttr( str ) {
		return String( str )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

} )();
