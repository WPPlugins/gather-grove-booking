/**
 * Gather Grove — Admin JavaScript
 *
 * Handles AJAX for session actions (cancel, complete) and attendance marking.
 * Depends on: gatherGroveAdmin global (localized via wp_localize_script).
 */

/* global gatherGroveAdmin */

// Admin-side globals live under window.gatherGroveBooking.admin (the same
// namespace the front end localises). The old window.gg* names stay as
// aliases: inline PHP callers and the other admin IIFEs read them.
window.gatherGroveBooking = window.gatherGroveBooking || {};
window.gatherGroveBooking.admin = window.gatherGroveBooking.admin || {};

( function () {
	'use strict';

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Splits a UTC datetime string ('YYYY-MM-DD HH:MM:SS') into site-timezone
	 * calendar parts. Browser local time is irrelevant — we always render in
	 * the site's timezone so a remote admin sees what the studio is scheduled
	 * for, not their own clock.
	 *
	 * @param {string} utcStr UTC datetime in 'Y-m-d H:i:s' format.
	 * @returns {{date:string, time:string, label:string}|null}
	 */
	function siteTzParts( utcStr ) {
		if ( ! utcStr ) { return null; }
		var d = new Date( utcStr.replace( ' ', 'T' ) + 'Z' );
		if ( isNaN( d.getTime() ) ) { return null; }

		var tz = ( window.gatherGroveAdmin && gatherGroveAdmin.siteTimezone ) || 'UTC';
		var parts = {};
		try {
			var fmt = new Intl.DateTimeFormat( 'en-CA', {
				timeZone: tz,
				year: 'numeric', month: '2-digit', day: '2-digit',
				hour: '2-digit', minute: '2-digit', hour12: false,
			} );
			fmt.formatToParts( d ).forEach( function ( p ) { parts[ p.type ] = p.value; } );
		} catch ( e ) { return null; }

		var hh = '24' === parts.hour ? '00' : parts.hour;
		var date = parts.year + '-' + parts.month + '-' + parts.day;
		var time = hh + ':' + parts.minute;

		var labelFmt;
		try {
			labelFmt = new Intl.DateTimeFormat( undefined, {
				timeZone: tz,
				year: 'numeric', month: 'short', day: 'numeric',
				hour: 'numeric', minute: '2-digit',
			} ).format( d );
		} catch ( e ) {
			labelFmt = date + ' ' + time;
		}

		return { date: date, time: time, label: labelFmt };
	}

	window.gatherGroveBooking.admin.siteTzParts = siteTzParts;
	window.ggSiteTzParts = window.gatherGroveBooking.admin.siteTzParts; // alias

	/**
	 * Posts to admin-ajax.php and returns a Promise resolving to the parsed JSON.
	 *
	 * @param {string} action  WP AJAX action name.
	 * @param {Object} data    Key/value pairs to send.
	 * @returns {Promise<Object>} Parsed WP AJAX response.
	 */
	function ajaxPost( action, data ) {
		var body = new URLSearchParams( Object.assign( { action: action }, data ) );

		return fetch( gatherGroveAdmin.ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
			credentials: 'same-origin',
		} ).then( function ( response ) {
			return response.json();
		} );
	}

	/**
	 * Shows an inline notice below the page <h1>.
	 *
	 * @param {string}  message  Text to display.
	 * @param {boolean} isError  If true, shows as error; otherwise success.
	 */
	function showNotice( message, isError ) {
		var existing = document.querySelector( '.gg-booking-ajax-notice' );
		if ( existing ) {
			existing.remove();
		}

		var type    = isError ? 'notice-error' : 'notice-success';
		var notice  = document.createElement( 'div' );
		notice.className = 'notice ' + type + ' is-dismissible gg-booking-ajax-notice';
		notice.innerHTML = '<p>' + message + '</p>';

		var h1 = document.querySelector( '.wrap h1' );
		if ( h1 ) {
			h1.insertAdjacentElement( 'afterend', notice );
		}

		// Auto-dismiss after 4 seconds.
		window.setTimeout( function () {
			notice.remove();
		}, 4000 );
	}

	/**
	 * Disables a button and sets its text while a request is in flight.
	 *
	 * @param {HTMLElement} btn         Button element.
	 * @param {boolean}     processing  True = show processing state; false = restore.
	 * @param {string}      originalText Original button text to restore.
	 */
	function setButtonState( btn, processing, originalText ) {
		btn.disabled = processing;
		btn.textContent = processing ? gatherGroveAdmin.i18n.processing : originalText;
	}

	// -------------------------------------------------------------------------
	// Session Actions
	// -------------------------------------------------------------------------

	/**
	 * Handles "Cancel Session" button clicks.
	 * Bound via event delegation on .gg-booking-sessions-table.
	 */
	function onCancelSession( event ) {
		var btn = event.target.closest( '[data-action="cancel-session"]' );
		if ( ! btn ) {
			return;
		}

		event.preventDefault();

		if ( ! window.confirm( gatherGroveAdmin.i18n.confirmCancel ) ) {
			return;
		}

		var sessionId   = btn.dataset.sessionId;
		var originalText = btn.textContent;

		setButtonState( btn, true, originalText );

		ajaxPost( 'gather_grove_cancel_session', {
			nonce:      gatherGroveAdmin.sessionNonce,
			session_id: sessionId,
		} ).then( function ( response ) {
			setButtonState( btn, false, originalText );

			if ( response.success ) {
				// Update the status badge in the row.
				var row = btn.closest( 'tr' );
				if ( row ) {
					var badge = ( row.querySelector( '.column-status .gg-badge' ) || row.querySelector( '.gg-badge' ) );
					if ( badge ) {
						badge.className = 'gg-badge gg-badge--cancelled';
						badge.textContent = 'Cancelled';
					}
					// Disable both action buttons.
					row.querySelectorAll( '[data-action="cancel-session"], [data-action="complete-session"]' ).forEach( function ( b ) {
						b.disabled = true;
					} );
				}
				showNotice( response.data.message, false );
			} else {
				showNotice( response.data && response.data.message ? response.data.message : gatherGroveAdmin.i18n.error, true );
			}
		} ).catch( function () {
			setButtonState( btn, false, originalText );
			showNotice( gatherGroveAdmin.i18n.error, true );
		} );
	}

	/**
	 * Handles "Mark Complete" button clicks.
	 */
	function onCompleteSession( event ) {
		var btn = event.target.closest( '[data-action="complete-session"]' );
		if ( ! btn ) {
			return;
		}

		event.preventDefault();

		if ( ! window.confirm( gatherGroveAdmin.i18n.confirmComplete ) ) {
			return;
		}

		var sessionId    = btn.dataset.sessionId;
		var originalText = btn.textContent;

		setButtonState( btn, true, originalText );

		ajaxPost( 'gather_grove_complete_session', {
			nonce:      gatherGroveAdmin.sessionNonce,
			session_id: sessionId,
		} ).then( function ( response ) {
			setButtonState( btn, false, originalText );

			if ( response.success ) {
				var row = btn.closest( 'tr' );
				if ( row ) {
					var badge = ( row.querySelector( '.column-status .gg-badge' ) || row.querySelector( '.gg-badge' ) );
					if ( badge ) {
						badge.className = 'gg-badge gg-badge--completed';
						badge.textContent = 'Completed';
					}
					row.querySelectorAll( '[data-action="cancel-session"], [data-action="complete-session"]' ).forEach( function ( b ) {
						b.disabled = true;
					} );
				}
				showNotice( response.data.message, false );
			} else {
				showNotice( response.data && response.data.message ? response.data.message : gatherGroveAdmin.i18n.error, true );
			}
		} ).catch( function () {
			setButtonState( btn, false, originalText );
			showNotice( gatherGroveAdmin.i18n.error, true );
		} );
	}

	/**
	 * Handles the per-row Actions <select> on the Sessions list table.
	 * Dispatches to the existing complete / cancel-modal flows so we share
	 * one code path with the rest of the admin.
	 */
	function onSessionActionSelect( event ) {
		var select = event.target;
		if ( ! select.classList || ! select.classList.contains( 'gg-booking-session-action-select' ) ) {
			return;
		}

		var action = select.value;
		if ( ! action ) {
			return;
		}

		var sessionId     = select.dataset.sessionId;
		var classId       = select.dataset.classId;
		var nonce         = select.dataset.nonce;
		var attendanceUrl = select.dataset.attendanceUrl;

		// View Bookings — straight navigation.
		if ( 'view_bookings' === action ) {
			if ( attendanceUrl ) {
				window.location.href = attendanceUrl;
			}
			return;
		}

		// Start Zoom Meeting (host) / Open Join Link — new tab. The start URL is
		// an admin-post redirect that fetches Zoom's short-lived start_url.
		if ( 'start_meeting' === action || 'open_join_link' === action ) {
			var target = 'start_meeting' === action
				? select.dataset.startMeetingUrl
				: select.dataset.virtualUrl;
			if ( target ) {
				window.open( target, '_blank', 'noopener' );
			}
			select.value = '';
			return;
		}

		// Book Client — open manual booking modal, pre-filled with the session.
		if ( 'book_client' === action ) {
			if ( 'function' === typeof window.ggOpenManualBookModal ) {
				var startTzParts = siteTzParts( select.dataset.startDatetime || '' );
				var startLabel   = startTzParts
					? startTzParts.label
					: ( select.dataset.startDatetime || '' );
				window.ggOpenManualBookModal( {
					sessionId:    sessionId,
					sessionLabel: ( select.dataset.className || '' ) + ' · ' + startLabel,
				} );
			}
			select.value = '';
			return;
		}

		// Mark Complete — confirm + AJAX, identical to the old button flow.
		if ( 'mark_complete' === action ) {
			if ( ! window.confirm( gatherGroveAdmin.i18n.confirmComplete ) ) {
				select.value = '';
				return;
			}

			select.disabled = true;

			ajaxPost( 'gather_grove_complete_session', {
				nonce:      nonce,
				session_id: sessionId,
			} ).then( function ( response ) {
				select.disabled = false;
				select.value    = '';

				if ( response.success ) {
					var row = select.closest( 'tr' );
					if ( row ) {
						var badge = ( row.querySelector( '.column-status .gg-badge' ) || row.querySelector( '.gg-badge' ) );
						if ( badge ) {
							badge.className   = 'gg-badge gg-badge--completed';
							badge.textContent = 'Completed';
						}
					}
					// Status is no longer "scheduled" — drop the now-invalid options.
					removeActionOption( select, 'mark_complete' );
					removeActionOption( select, 'cancel_session' );
					showNotice( response.data.message, false );
				} else {
					var msg = response.data && response.data.message
						? response.data.message
						: gatherGroveAdmin.i18n.error;
					showNotice( msg, true );
				}
			} ).catch( function () {
				select.disabled = false;
				select.value    = '';
				showNotice( gatherGroveAdmin.i18n.error, true );
			} );
			return;
		}

		// Edit Session — open per-occurrence edit modal.
		if ( 'edit_session' === action ) {
			if ( 'function' === typeof window.ggOpenEditSessionModal ) {
				window.ggOpenEditSessionModal( select );
			}
			select.value = '';
			return;
		}

		// Link to Course — open the Courses bridge modal.
		if ( 'course_link' === action ) {
			if ( 'function' === typeof window.ggOpenCourseLinkModal ) {
				window.ggOpenCourseLinkModal( select );
			}
			select.value = '';
			return;
		}

		// Cancel Session — open the existing series-cancel modal.
		if ( 'cancel_session' === action ) {
			var modal = document.getElementById( 'gg-booking-cancel-session-modal' );
			if ( modal ) {
				modal.dataset.sessionId = sessionId || '';
				modal.dataset.classId   = classId || '';
				modal.dataset.nonce     = nonce || '';

				var singleRadio = modal.querySelector( 'input[value="single"]' );
				if ( singleRadio ) {
					singleRadio.checked = true;
				}
				var reasonEl = document.getElementById( 'gg-booking-cancel-reason' );
				if ( reasonEl ) {
					reasonEl.value = '';
				}
				modal.style.display = 'flex';
			}
			select.value = '';
			return;
		}

		// Message Participants — open the message modal via the helper
		// exposed by the Message Participants modal IIFE.
		if ( 'message_participants' === action ) {
			if ( 'function' === typeof window.ggOpenMessageModal ) {
				window.ggOpenMessageModal( {
					sessionId:   sessionId,
					nonce:       select.dataset.messageNonce,
					sessionName: select.dataset.className || '',
					confirmed:   select.dataset.confirmed || '0',
				} );
			}
			select.value = '';
			return;
		}
	}

	/**
	 * Removes an <option> from a <select> by value, if present.
	 *
	 * @param {HTMLSelectElement} select
	 * @param {string}            value
	 */
	function removeActionOption( select, value ) {
		var opt = select.querySelector( 'option[value="' + value + '"]' );
		if ( opt ) {
			opt.remove();
		}
	}

	// -------------------------------------------------------------------------
	// Attendance Actions
	// -------------------------------------------------------------------------

	/**
	 * Handles attendance status buttons (Mark Attended, Mark No-Show, etc.).
	 */
	/**
	 * Late cancel (rule 187): staff who may move money are asked what happens
	 * to it before the mark is sent. Resolves {} (nothing to ask), the
	 * answer {late_money, refund_to}, or null when staff backed out.
	 */
	function askLateMoney( bookingId, status ) {
		var cfg     = gatherGroveAdmin.lateMoney;
		var chooser = window.gatherGroveBooking && window.gatherGroveBooking.lateCancelMoney;
		if ( 'late_cancel' !== status || ! cfg || ! cfg.canChoose || ! chooser ) {
			return Promise.resolve( {} );
		}
		return ajaxPost( 'gather_grove_late_cancel_preview', {
			nonce:      gatherGroveAdmin.attendanceNonce,
			booking_id: bookingId,
		} ).then( function ( r ) {
			return r && r.success ? r.data : {};
		}, function () {
			return {};
		} ).then( function ( preview ) {
			return chooser.choose( preview, cfg.i18n );
		} );
	}

	/**
	 * Handles attendance status buttons (Mark Attended, Mark No-Show, etc.).
	 */
	function onMarkAttendance( event ) {
		var btn = event.target.closest( '[data-action="mark-attendance"]' );
		if ( ! btn ) {
			return;
		}

		event.preventDefault();

		var bookingId    = btn.dataset.bookingId;
		var status       = btn.dataset.status;
		var originalText = btn.textContent;

		askLateMoney( bookingId, status ).then( function ( extra ) {
			if ( null === extra ) {
				return;
			}
			setButtonState( btn, true, originalText );

			return ajaxPost( 'gather_grove_mark_attendance', Object.assign( {
				nonce:      gatherGroveAdmin.attendanceNonce,
				booking_id: bookingId,
				status:     status,
			}, extra ) ).then( function ( response ) {
				setButtonState( btn, false, originalText );

				if ( response.success ) {
					var row = btn.closest( 'tr' );
					if ( row ) {
						// Update attendance status badge.
						var badge = row.querySelector( '.gg-booking-attendance-status' );
						if ( badge ) {
							var newStatus = response.data.status;
							badge.className = 'gg-badge gg-booking-attendance-status gg-badge--' + newStatus.replace( '_', '-' );
							badge.textContent = newStatus.charAt( 0 ).toUpperCase() + newStatus.slice( 1 ).replace( '_', ' ' );
						}

						// Update check-in time cell.
						var checkinCell = row.querySelector( '.gg-booking-checkin-time' );
						if ( checkinCell && response.data.checked_in_at ) {
							checkinCell.textContent = response.data.checked_in_at;
						}
					}
					if ( response.data && response.data.message ) {
						showNotice( response.data.message, false );
					}
				} else {
					showNotice( response.data && response.data.message ? response.data.message : gatherGroveAdmin.i18n.error, true );
				}
			} );
		} ).catch( function () {
			setButtonState( btn, false, originalText );
			showNotice( gatherGroveAdmin.i18n.error, true );
		} );
	}

	// -------------------------------------------------------------------------
	// Attendance page: "+ Add Client" button
	// -------------------------------------------------------------------------

	/**
	 * Opens the shared manual-booking modal, pre-scoped to this session.
	 * Relies on window.ggOpenManualBookModal from admin/assets/js/manual-booking.js,
	 * which is enqueued on every GG admin screen.
	 */
	function onAddClientToSession( event ) {
		var btn = event.target.closest( '.gg-booking-add-client-btn' );
		if ( ! btn ) {
			return;
		}
		event.preventDefault();

		if ( 'function' !== typeof window.ggOpenManualBookModal ) {
			showNotice( gatherGroveAdmin.i18n.error, true );
			return;
		}

		window.ggOpenManualBookModal( {
			sessionId:    parseInt( btn.dataset.sessionId, 10 ) || 0,
			sessionLabel: btn.dataset.sessionLabel || '',
			isPast:       '1' === ( btn.dataset.past || '0' ),
			dropinPrice:  btn.dataset.dropinPrice || '0.00',
		} );
	}

	// -------------------------------------------------------------------------
	// Attendance page: "Remove" attendee modal
	// -------------------------------------------------------------------------

	function onRemoveAttendee( event ) {
		var btn = event.target.closest( '.gg-booking-remove-attendee' );
		if ( ! btn ) {
			return;
		}
		event.preventDefault();

		var modal = document.getElementById( 'gg-booking-remove-attendee-modal' );
		if ( ! modal ) {
			return;
		}

		var bookingId      = btn.dataset.bookingId || '';
		var clientName     = btn.dataset.clientName || '';
		var hasCardCharge  = '1' === ( btn.dataset.hasCardCharge || '0' );
		var hasPackage     = '1' === ( btn.dataset.hasPackage || '0' );

		modal.dataset.bookingId = bookingId;

		var nameEl = document.getElementById( 'gg-booking-remove-attendee-name' );
		if ( nameEl ) {
			nameEl.textContent = clientName;
		}

		var refundRow  = document.getElementById( 'gg-booking-remove-refund-row' );
		var refundCb   = document.getElementById( 'gg-booking-remove-refund' );
		if ( refundRow && refundCb ) {
			refundRow.style.display = hasCardCharge ? '' : 'none';
			refundCb.checked        = hasCardCharge;
		}

		var packageRow = document.getElementById( 'gg-booking-remove-package-row' );
		var packageCb  = document.getElementById( 'gg-booking-remove-package' );
		if ( packageRow && packageCb ) {
			packageRow.style.display = hasPackage ? '' : 'none';
			packageCb.checked        = hasPackage;
		}

		var notifyCb = document.getElementById( 'gg-booking-remove-notify' );
		if ( notifyCb ) {
			notifyCb.checked = true;
		}

		var reasonEl = document.getElementById( 'gg-booking-remove-reason' );
		if ( reasonEl ) {
			reasonEl.value = '';
		}

		var feedbackEl = document.getElementById( 'gg-booking-remove-feedback' );
		if ( feedbackEl ) {
			feedbackEl.style.display = 'none';
			feedbackEl.textContent   = '';
			feedbackEl.className     = '';
		}

		modal.style.display = 'flex';
	}

	function initRemoveAttendeeModal() {
		var modal = document.getElementById( 'gg-booking-remove-attendee-modal' );
		if ( ! modal ) {
			return;
		}

		var confirmBtn = document.getElementById( 'gg-booking-remove-attendee-confirm' );
		var dismissBtn = document.getElementById( 'gg-booking-remove-attendee-dismiss' );
		var closeBtn   = document.getElementById( 'gg-booking-remove-attendee-x' );

		function closeModal() {
			modal.style.display = 'none';
		}

		if ( dismissBtn ) {
			dismissBtn.addEventListener( 'click', closeModal );
		}
		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', closeModal );
		}

		modal.addEventListener( 'click', function ( event ) {
			if ( event.target === modal || event.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				closeModal();
			}
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && 'none' !== modal.style.display ) {
				closeModal();
			}
		} );

		if ( ! confirmBtn ) {
			return;
		}

		confirmBtn.addEventListener( 'click', function () {
			var bookingId = modal.dataset.bookingId || '';
			var refundCb  = document.getElementById( 'gg-booking-remove-refund' );
			var packageCb = document.getElementById( 'gg-booking-remove-package' );
			var notifyCb  = document.getElementById( 'gg-booking-remove-notify' );
			var reasonEl  = document.getElementById( 'gg-booking-remove-reason' );
			var feedback  = document.getElementById( 'gg-booking-remove-feedback' );

			var originalText = confirmBtn.textContent;
			setButtonState( confirmBtn, true, originalText );
			if ( feedback ) {
				feedback.style.display = 'none';
				feedback.textContent   = '';
			}

			ajaxPost( 'gather_grove_remove_attendee', {
				nonce:                  gatherGroveAdmin.attendanceNonce,
				booking_id:             bookingId,
				reason:                 reasonEl ? reasonEl.value : '',
				refund:                 ( refundCb  && refundCb.checked  ) ? '1' : '0',
				restore_package_credit: ( packageCb && packageCb.checked ) ? '1' : '0',
				notify:                 ( notifyCb  && notifyCb.checked  ) ? '1' : '0',
			} ).then( function ( response ) {
				setButtonState( confirmBtn, false, originalText );

				if ( response && response.success ) {
					closeModal();
					showNotice(
						( response.data && response.data.message )
							? response.data.message
							: 'Attendee removed.',
						false
					);
					window.setTimeout( function () {
						window.location.reload();
					}, 1000 );
					return;
				}

				var msg = ( response && response.data && response.data.message )
					? response.data.message
					: gatherGroveAdmin.i18n.error;
				if ( feedback ) {
					feedback.className   = 'notice notice-error';
					feedback.textContent = msg;
					feedback.style.cssText = 'display:block; padding:8px 12px; margin-top:12px;';
				}
			} ).catch( function () {
				setButtonState( confirmBtn, false, originalText );
				if ( feedback ) {
					feedback.className   = 'notice notice-error';
					feedback.textContent = gatherGroveAdmin.i18n.error;
					feedback.style.cssText = 'display:block; padding:8px 12px; margin-top:12px;';
				}
			} );
		} );
	}

	// -------------------------------------------------------------------------
	// Attendance page: "Remove" waitlist entry
	// -------------------------------------------------------------------------

	function onRemoveWaitlistEntry( event ) {
		var btn = event.target.closest( '.gg-booking-remove-waitlist' );
		if ( ! btn ) {
			return;
		}
		event.preventDefault();

		var waitlistId = btn.dataset.waitlistId || '';
		var name       = btn.dataset.name || 'this person';

		if ( ! waitlistId ) {
			return;
		}

		if ( ! window.confirm(
			'Remove ' + name + ' from the waitlist? Subsequent positions will move up.'
		) ) {
			return;
		}

		var originalText = btn.textContent;
		btn.disabled = true;
		btn.textContent = gatherGroveAdmin.i18n.processing;

		ajaxPost( 'gather_grove_remove_waitlist_entry', {
			nonce:       gatherGroveAdmin.attendanceNonce,
			waitlist_id: waitlistId,
		} ).then( function ( response ) {
			if ( response && response.success ) {
				showNotice(
					( response.data && response.data.message ) || 'Waitlist entry removed.',
					false
				);
				window.setTimeout( function () {
					window.location.reload();
				}, 800 );
				return;
			}

			btn.disabled = false;
			btn.textContent = originalText;
			showNotice(
				( response && response.data && response.data.message ) || gatherGroveAdmin.i18n.error,
				true
			);
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = originalText;
			showNotice( gatherGroveAdmin.i18n.error, true );
		} );
	}

	// -------------------------------------------------------------------------
	// Booking Actions (Bookings list page)
	// -------------------------------------------------------------------------

	/**
	 * Handles "Cancel Booking" button clicks on the bookings list table.
	 * Each button carries its own data-nonce so we don't depend on a localized
	 * value being present on every page.
	 */
	function onCancelBooking( event ) {
		var btn = event.target.closest( '.gg-booking-cancel-booking' );
		if ( ! btn ) {
			return;
		}

		event.preventDefault();

		if ( ! window.confirm( gatherGroveAdmin.i18n.confirmCancelBooking ) ) {
			return;
		}

		var bookingId    = btn.dataset.bookingId;
		var nonce        = btn.dataset.nonce;
		var row          = btn.closest( 'tr' );
		var originalText = btn.textContent;

		setButtonState( btn, true, originalText );

		ajaxPost( 'gather_grove_cancel_booking', {
			nonce:      nonce,
			booking_id: bookingId,
			reason:     '',
		} ).then( function ( response ) {
			setButtonState( btn, false, originalText );

			if ( response.success ) {
				// Update the status badge in the row to "Cancelled".
				if ( row ) {
					var statusCell = row.querySelector( '.column-status span' );
					if ( statusCell ) {
						// Swap the alias, never paint a hex: the badge keeps the studio's tokens.
						statusCell.className   = 'gg-badge gg-badge--cancelled';
						statusCell.textContent = ( gatherGroveAdmin.i18n && gatherGroveAdmin.i18n.cancelled ) || 'Cancelled';
					}
				}
				// Remove the cancel button — it no longer applies.
				btn.remove();
				showNotice( response.data.message, false );
			} else {
				var msg = response.data && response.data.message
					? response.data.message
					: gatherGroveAdmin.i18n.error;
				showNotice( msg, true );
			}
		} ).catch( function () {
			setButtonState( btn, false, originalText );
			showNotice( gatherGroveAdmin.i18n.error, true );
		} );
	}

	/**
	 * Handles "Mark Settled" button on the Bookings list table for deposit
	 * bookings with an outstanding balance (Appointments arc Stage 3.D).
	 * Bumps amount_paid up to total_amount and logs an offline_payment row.
	 */
	function onSettleBalance( event ) {
		var btn = event.target.closest( '.gg-booking-settle-balance' );
		if ( ! btn ) { return; }

		event.preventDefault();

		var balanceDue = btn.dataset.balanceDue || '';
		var method     = btn.dataset.method || '';
		// Pay at the door (#254) carries data-method (cash / check, and
		// venmo / zelle / other with alt payment methods). The button's own
		// text ("Paid by Venmo") names the method in the studio's words.
		var confirmMsg = method
			? 'Record $' + balanceDue + ' as "' + ( btn.textContent || method ).trim() + '"?'
			: 'Mark the outstanding $' + balanceDue + ' as settled? This treats the balance as collected offline (no Stripe charge).';
		if ( ! window.confirm( confirmMsg ) ) {
			return;
		}

		var bookingId    = btn.dataset.bookingId;
		var nonce        = btn.dataset.nonce;
		var row          = btn.closest( 'tr' );
		var originalText = btn.textContent;

		setButtonState( btn, true, originalText );

		ajaxPost( 'gather_grove_settle_balance', {
			nonce:      nonce,
			booking_id: bookingId,
			method:     method
		} ).then( function ( response ) {
			if ( response.success ) {
				// Drop the balance-due hint + the Settle button(s) — a pay-at-
				// the-door row has one per method. The amount the row now
				// shows, and its payment badge, follow the server's answer.
				if ( row ) {
					var balanceHint = row.querySelector( '.gg-booking-balance-due' );
					if ( balanceHint ) {
						if ( response.data.amount_label ) {
							balanceHint.textContent = response.data.amount_label;
							balanceHint.classList.remove( 'gg-booking-balance-due' );
						} else {
							balanceHint.remove();
						}
					}
					var badge = row.querySelector( '.gg-booking-payment-status' );
					if ( badge && response.data.payment_label ) {
						badge.textContent = response.data.payment_label;
					}
					row.querySelectorAll( '.gg-booking-settle-balance' ).forEach( function ( other ) {
						if ( other !== btn ) { other.remove(); }
					} );
				}
				btn.remove();
				showNotice( response.data.message, false );
			} else {
				setButtonState( btn, false, originalText );
				var msg = response.data && response.data.message
					? response.data.message
					: gatherGroveAdmin.i18n.error;
				showNotice( msg, true );
			}
		} ).catch( function () {
			setButtonState( btn, false, originalText );
			showNotice( gatherGroveAdmin.i18n.error, true );
		} );
	}

	/**
	 * Handles "Update Attendance" button on the booking detail page.
	 * Reads status from the sibling <select> and posts to gather_grove_mark_attendance.
	 */
	function onUpdateAttendance( event ) {
		var btn = event.target.closest( '.gg-booking-update-attendance' );
		if ( ! btn ) {
			return;
		}

		event.preventDefault();

		var bookingId = btn.dataset.bookingId;
		var nonce     = btn.dataset.nonce;

		// The select is in the same table cell as the button.
		var cell   = btn.closest( 'td' );
		var select = cell ? cell.querySelector( 'select' ) : null;
		if ( ! select ) {
			return;
		}
		var status       = select.value;
		var originalText = btn.textContent;

		askLateMoney( bookingId, status ).then( function ( extra ) {
			if ( null === extra ) {
				return;
			}
			setButtonState( btn, true, originalText );

			return ajaxPost( 'gather_grove_mark_attendance', Object.assign( {
				nonce:      nonce,
				booking_id: bookingId,
				status:     status,
			}, extra ) ).then( function ( response ) {
				setButtonState( btn, false, originalText );

				if ( response.success ) {
					// Update the attendance badge in the same .gg-booking-detail-section.
					var section = btn.closest( '.gg-booking-detail-section' );
					if ( section ) {
						var badge = section.querySelector( '.gg-booking-attendance-status' );
						if ( badge ) {
							var newStatus = response.data.status;
							badge.className   = 'gg-badge gg-booking-attendance-status gg-badge--' + newStatus;
							badge.textContent = newStatus.charAt( 0 ).toUpperCase()
								+ newStatus.slice( 1 ).replace( '_', ' ' );
						}
						var checkinCell = section.querySelector( '.gg-booking-checkin-time' );
						if ( checkinCell && response.data.checked_in_at ) {
							checkinCell.textContent = response.data.checked_in_at;
						}
					}
					showNotice( ( response.data && response.data.message ) || 'Attendance updated.', false );
				} else {
					var msg = response.data && response.data.message
						? response.data.message
						: gatherGroveAdmin.i18n.error;
					showNotice( msg, true );
				}
			} );
		} ).catch( function () {
			setButtonState( btn, false, originalText );
			showNotice( gatherGroveAdmin.i18n.error, true );
		} );
	}

	// -------------------------------------------------------------------------
	// Cancel Session modal (Sessions list page)
	// -------------------------------------------------------------------------

	/**
	 * Wires up the cancel-session modal:
	 *   • opens the modal when a .gg-booking-open-cancel-modal button is clicked
	 *   • dismisses on Go Back, overlay click, or Escape
	 *   • on confirm, posts to wp_ajax_gg_cancel_session_series and reloads
	 */
	function initCancelModal() {
		var modal = document.getElementById( 'gg-booking-cancel-session-modal' );
		if ( ! modal ) {
			return;
		}

		var confirmBtn = document.getElementById( 'gg-booking-cancel-session-confirm' );
		var dismissBtn = document.getElementById( 'gg-booking-cancel-session-dismiss' );
		var closeBtn   = document.getElementById( 'gg-booking-cancel-session-x' );
		var reasonEl   = document.getElementById( 'gg-booking-cancel-reason' );
		var singleRadio = modal.querySelector( 'input[value="single"]' );

		function openModal( btn ) {
			modal.dataset.sessionId = btn.dataset.sessionId || '';
			modal.dataset.classId   = btn.dataset.classId || '';
			modal.dataset.nonce     = btn.dataset.nonce || '';

			// Reset to defaults each time the modal opens.
			if ( singleRadio ) {
				singleRadio.checked = true;
			}
			if ( reasonEl ) {
				reasonEl.value = '';
			}

			modal.style.display = 'flex';
		}

		function closeModal() {
			modal.style.display = 'none';
		}

		// Open: delegated on .wrap so it survives table re-renders.
		document.addEventListener( 'click', function ( event ) {
			var btn = event.target.closest( '.gg-booking-open-cancel-modal' );
			if ( ! btn ) {
				return;
			}
			event.preventDefault();
			openModal( btn );
		} );

		// Dismiss button.
		if ( dismissBtn ) {
			dismissBtn.addEventListener( 'click', closeModal );
		}
		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', closeModal );
		}

		// Click outside the modal panel.
		modal.addEventListener( 'click', function ( event ) {
			if ( event.target === modal || event.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				closeModal();
			}
		} );

		// Escape key.
		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && 'none' !== modal.style.display ) {
				closeModal();
			}
		} );

		// Confirm.
		if ( confirmBtn ) {
			confirmBtn.addEventListener( 'click', function () {
				var sessionId = modal.dataset.sessionId;
				var nonce     = modal.dataset.nonce;
				var checked   = modal.querySelector( 'input[name="gg_cancel_scope"]:checked' );
				var scope     = checked ? checked.value : 'single';
				var reason    = reasonEl ? reasonEl.value.trim() : '';
				var originalText = confirmBtn.textContent;

				setButtonState( confirmBtn, true, originalText );

				ajaxPost( 'gather_grove_cancel_session_series', {
					nonce:      nonce,
					session_id: sessionId,
					scope:      scope,
					reason:     reason,
				} ).then( function ( response ) {
					setButtonState( confirmBtn, false, originalText );
					closeModal();

					if ( response.success ) {
						showNotice( response.data.message, false );
						// Allow the notice to render briefly, then refresh.
						window.setTimeout( function () {
							window.location.reload();
						}, 1500 );
					} else {
						var msg = response.data && response.data.message
							? response.data.message
							: gatherGroveAdmin.i18n.error;
						showNotice( msg, true );
					}
				} ).catch( function () {
					setButtonState( confirmBtn, false, originalText );
					closeModal();
					showNotice( gatherGroveAdmin.i18n.error, true );
				} );
			} );
		}
	}

	/**
	 * Wires up the Edit Session modal (Sessions list page).
	 *
	 * Populated from data attributes on the row action <select>. On save,
	 * posts to wp_ajax_gg_edit_session and reloads the page so the list
	 * reflects the changes (including the "Customized" badge).
	 */
	/**
	 * Wires up the Link to Course modal (Sessions list page).
	 *
	 * Writes the four ecosystem bridge columns on gg_sessions that connect a
	 * session to a Gather Grove Courses lesson. Populated from data attributes
	 * on the row action <select>, exactly like the Edit Session modal.
	 */
	function initCourseLinkModal() {
		var modal = document.getElementById( 'gg-booking-course-link-modal' );
		if ( ! modal ) {
			return;
		}

		var lessonEl    = document.getElementById( 'gg-booking-course-link-lesson' );
		var cohortEl    = document.getElementById( 'gg-booking-course-link-cohort' );
		var positionEl  = document.getElementById( 'gg-booking-course-link-position' );
		var recordingEl = document.getElementById( 'gg-booking-course-link-recording' );
		var messageEl   = document.getElementById( 'gg-booking-course-link-message' );
		var confirmBtn  = document.getElementById( 'gg-booking-course-link-confirm' );
		var cancelBtn   = document.getElementById( 'gg-booking-course-link-cancel' );
		var closeBtn    = document.getElementById( 'gg-booking-course-link-x' );

		function closeModal() {
			modal.style.display = 'none';
			if ( messageEl ) {
				messageEl.style.display = 'none';
				messageEl.textContent   = '';
				messageEl.className     = 'gg-booking-modal__message';
			}
		}

		function showMessage( text, isError ) {
			if ( ! messageEl ) { return; }
			messageEl.textContent   = text;
			messageEl.className     = 'gg-booking-modal__message ' + ( isError ? 'gg-booking-modal__message--error' : 'gg-booking-modal__message--success' );
			messageEl.style.display = '';
		}

		/**
		 * Select a value if the option exists, else fall back to 0. A lesson or
		 * cohort can be deleted after a session was linked to it; without this
		 * the <select> would silently show the first option while the row still
		 * holds the stale id, and saving would then rewrite a value the studio
		 * never chose.
		 */
		function setSelect( el, value ) {
			if ( ! el ) { return; }
			el.value = value || '0';
			if ( el.selectedIndex < 0 || el.value !== ( value || '0' ) ) {
				el.value = '0';
			}
		}

		window.ggOpenCourseLinkModal = window.gatherGroveBooking.admin.openCourseLinkModal = function ( select ) {
			modal.dataset.sessionId = select.dataset.sessionId || '';
			modal.dataset.nonce     = select.dataset.nonce || '';

			setSelect( lessonEl, select.dataset.courseLessonId );
			setSelect( cohortEl, select.dataset.cohortId );

			if ( positionEl ) {
				positionEl.value = select.dataset.cohortPosition || '';
			}
			if ( recordingEl ) {
				recordingEl.value = select.dataset.recordingUrl || '';
			}

			modal.style.display = '';
		};

		if ( cancelBtn ) { cancelBtn.addEventListener( 'click', closeModal ); }
		if ( closeBtn )  { closeBtn.addEventListener( 'click', closeModal ); }

		if ( confirmBtn ) {
			confirmBtn.addEventListener( 'click', function () {
				var original = confirmBtn.textContent;

				confirmBtn.disabled    = true;
				confirmBtn.textContent = 'Saving…';

				ajaxPost( 'gather_grove_link_session_course', {
					nonce:            modal.dataset.nonce,
					session_id:       modal.dataset.sessionId,
					course_lesson_id: lessonEl ? lessonEl.value : '0',
					cohort_id:        cohortEl ? cohortEl.value : '0',
					cohort_position:  positionEl ? positionEl.value : '',
					recording_url:    recordingEl ? recordingEl.value : ''
				} ).then( function ( response ) {
					confirmBtn.disabled    = false;
					confirmBtn.textContent = original;

					if ( response.success ) {
						showMessage( response.data.message, false );
						window.setTimeout( closeModal, 800 );
						window.setTimeout( function () {
							window.location.reload();
						}, 1000 );
						return;
					}

					showMessage(
						response.data && response.data.message
							? response.data.message
							: gatherGroveAdmin.i18n.error,
						true
					);
				} ).catch( function () {
					confirmBtn.disabled    = false;
					confirmBtn.textContent = original;
					showMessage( gatherGroveAdmin.i18n.error, true );
				} );
			} );
		}
	}

	function initEditSessionModal() {
		var modal = document.getElementById( 'gg-booking-edit-session-modal' );
		if ( ! modal ) {
			return;
		}

		var dateEl       = document.getElementById( 'gg-booking-edit-session-date' );
		var timeEl       = document.getElementById( 'gg-booking-edit-session-time' );
		var durationEl   = document.getElementById( 'gg-booking-edit-session-duration' );
		var instructorEl = document.getElementById( 'gg-booking-edit-session-instructor' );
		var locationEl   = document.getElementById( 'gg-booking-edit-session-location' );
		var roomEl       = document.getElementById( 'gg-booking-edit-session-room' );
		var capacityEl   = document.getElementById( 'gg-booking-edit-session-capacity' );
		var noteEl       = document.getElementById( 'gg-booking-edit-session-note' );
		var linkEl       = document.getElementById( 'gg-booking-edit-session-link' );
		var messageEl    = document.getElementById( 'gg-booking-edit-session-message' );
		var confirmBtn   = document.getElementById( 'gg-booking-edit-session-confirm' );
		var cancelBtn    = document.getElementById( 'gg-booking-edit-session-cancel' );

		function closeModal() {
			modal.style.display = 'none';
			if ( messageEl ) {
				messageEl.style.display = 'none';
				messageEl.textContent   = '';
				messageEl.className     = 'gg-booking-modal__message';
			}
		}

		function showMessage( text, isError ) {
			if ( ! messageEl ) { return; }
			messageEl.textContent = text;
			messageEl.className   = 'gg-booking-modal__message ' + ( isError ? 'gg-booking-modal__message--error' : 'gg-booking-modal__message--success' );
			messageEl.style.display = '';
		}

		window.ggOpenEditSessionModal = window.gatherGroveBooking.admin.openEditSessionModal = function ( select ) {
			var startStr  = select.dataset.startDatetime || '';
			var endStr    = select.dataset.endDatetime || '';
			var sessionId = select.dataset.sessionId || '';
			var nonce     = select.dataset.nonce || '';

			modal.dataset.sessionId = sessionId;
			modal.dataset.nonce     = nonce;

			// DB stores UTC; render the date/time inputs in the SITE timezone
			// so a remote admin sees what the studio's clock will read, not
			// their own browser tz. Server-side ajax_edit_session interprets
			// the submitted date/time as the location's tz (or site tz), so
			// the round-trip is consistent.
			var startParts = siteTzParts( startStr );
			if ( startParts ) {
				dateEl.value = startParts.date;
				timeEl.value = startParts.time;
			} else {
				dateEl.value = '';
				timeEl.value = '';
			}

			// Duration is timezone-independent: end - start in real ms.
			var duration = 60;
			if ( startStr && endStr ) {
				var startMs = Date.parse( startStr.replace( ' ', 'T' ) + 'Z' );
				var endMs   = Date.parse( endStr.replace( ' ', 'T' ) + 'Z' );
				if ( ! isNaN( startMs ) && ! isNaN( endMs ) ) {
					duration = Math.max( 15, Math.round( ( endMs - startMs ) / 60000 ) );
				}
			}
			durationEl.value = duration;

			instructorEl.value = select.dataset.instructorId || '';
			locationEl.value   = select.dataset.locationId || '';
			capacityEl.value   = select.dataset.capacity || '';
			noteEl.value       = select.dataset.sessionNote || '';
			if ( linkEl ) {
				// Only the admin's own per-session link pre-fills; a class,
				// regular-room, location or Zoom link is not "this session's".
				linkEl.value = select.dataset.sessionLink || '';
			}

			// Phase 3 Stage 2: pre-fill the Room dropdown from the session's
			// stored room_id, then run the cascade so options outside the
			// chosen Location are hidden. The roomEl element is only present
			// once the modal has the new Room <select> wired up.
			if ( roomEl ) {
				roomEl.value = select.dataset.roomId || '0';
				if ( typeof window.ggInitRoomCascadeOn === 'function' ) {
					// Re-run cascade on the modal so options reflect the
					// now-selected Location.
					window.ggInitRoomCascadeOn( modal );
				}
			}

			if ( messageEl ) {
				messageEl.style.display = 'none';
				messageEl.textContent   = '';
			}
			confirmBtn.disabled    = false;
			confirmBtn.textContent = gatherGroveAdmin.i18n && gatherGroveAdmin.i18n.save
				? gatherGroveAdmin.i18n.save
				: 'Save Changes';

			modal.style.display = 'flex';
		};

		if ( cancelBtn ) {
			cancelBtn.addEventListener( 'click', closeModal );
		}
		var editSessionXBtn = document.getElementById( 'gg-booking-edit-session-x' );
		if ( editSessionXBtn ) {
			editSessionXBtn.addEventListener( 'click', closeModal );
		}

		modal.addEventListener( 'click', function ( event ) {
			if ( event.target === modal || event.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				closeModal();
			}
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && 'none' !== modal.style.display ) {
				closeModal();
			}
		} );

		if ( confirmBtn ) {
			confirmBtn.addEventListener( 'click', function () {
				var sessionId = modal.dataset.sessionId;
				var nonce     = modal.dataset.nonce;
				var original  = confirmBtn.textContent;

				confirmBtn.disabled    = true;
				confirmBtn.textContent = 'Saving…';

				// Inner submitter so the room-conflict confirmation path can
				// re-send with override=1 without duplicating the payload.
				var doSubmit = function ( overrideConflict ) {
					var payload = {
						nonce:         nonce,
						session_id:    sessionId,
						date:          dateEl.value,
						time:          timeEl.value,
						duration:      durationEl.value,
						instructor_id: instructorEl.value,
						location_id:   locationEl.value,
						room_id:       roomEl ? roomEl.value : '0',
						capacity:      capacityEl.value,
						session_note:  noteEl.value,
					};
					if ( linkEl ) {
						payload.session_link = linkEl.value.trim();
					}
					if ( overrideConflict ) {
						payload.gg_override_conflict = '1';
					}

					return ajaxPost( 'gather_grove_edit_session', payload ).then( function ( response ) {
						if ( response.success ) {
							showMessage( response.data.message, false );
							window.setTimeout( closeModal, 1000 );
							window.setTimeout( function () {
								window.location.reload();
							}, 1200 );
							return;
						}

						// Soft-warn conflict (PR 5, v0.7.97) — server returned
						// 409 with conflict metadata. Conflicts can be ROOM
						// (rule 122-123 — NULL rooms never participate) or
						// INSTRUCTOR (new in PR 5; substitute-aware per
						// rule 51). Both surface here with `kind` set so
						// the dialog can label each conflict accurately.
						// Rule 122 NULL-room sessions still short-circuit
						// server-side.
						var data = response.data || {};
						if ( data.conflict && Array.isArray( data.conflicts ) && data.conflicts.length ) {
							var lines = data.conflicts.map( function ( c ) {
								var when  = c.when ? ' — ' + c.when + ' UTC' : '';
								var label = 'instructor' === c.kind     ? '[Instructor] '
								          : 'sub_instructor' === c.kind ? '[Sub Instructor] '
								          : 'room' === c.kind           ? '[Room] '
								          : '';
								return '• ' + label + ( c.class_name || 'Session' ) + when;
							} ).join( '\n' );
							var prompt = ( data.message || 'Conflict detected.' )
								+ '\n\n' + lines
								+ '\n\nOverride and save anyway?';
							if ( window.confirm( prompt ) ) {
								return doSubmit( true );
							}
							confirmBtn.disabled    = false;
							confirmBtn.textContent = original;
							return;
						}

						var msg = data.message ? data.message : gatherGroveAdmin.i18n.error;
						showMessage( msg, true );
						confirmBtn.disabled    = false;
						confirmBtn.textContent = original;
					} ).catch( function () {
						showMessage( gatherGroveAdmin.i18n.error, true );
						confirmBtn.disabled    = false;
						confirmBtn.textContent = original;
					} );
				};

				doSubmit( false );
			} );
		}
	}

	/**
	 * Wires up the "Apply class changes" modal on the ggrove_class edit screen.
	 *
	 * If the class has any scheduled future sessions, intercept the first
	 * click on the Publish/Update button and ask how the save should be
	 * applied to those sessions. The chosen scope is written into the
	 * hidden #gg-booking-apply-sessions-scope input before the real save proceeds.
	 */
	function initApplySessionsModal() {
		var metaBox = document.querySelector( '.gg-booking-class-metabox[data-future-sessions]' );
		if ( ! metaBox ) {
			return;
		}

		var futureCount     = parseInt( metaBox.dataset.futureSessions, 10 ) || 0;
		var overriddenCount = parseInt( metaBox.dataset.overriddenSessions, 10 ) || 0;

		if ( futureCount === 0 ) {
			return;
		}

		var saveBtn = document.getElementById( 'publish' ) || document.getElementById( 'save-post' );
		if ( ! saveBtn ) {
			return;
		}

		var modal       = document.getElementById( 'gg-booking-apply-sessions-modal' );
		var scopeField  = document.getElementById( 'gg-booking-apply-sessions-scope' );
		var confirmBtn  = document.getElementById( 'gg-booking-apply-sessions-confirm' );
		var cancelBtn   = document.getElementById( 'gg-booking-apply-sessions-cancel' );
		if ( ! modal || ! scopeField || ! confirmBtn || ! cancelBtn ) {
			return;
		}

		var modalShown = false;

		function openModal() {
			var futureEl = document.getElementById( 'gg-booking-future-count' );
			if ( futureEl ) {
				futureEl.textContent = futureCount;
			}

			var overriddenNote = document.getElementById( 'gg-booking-overridden-note' );
			if ( overriddenNote ) {
				if ( overriddenCount > 0 ) {
					var cEl = document.getElementById( 'gg-booking-overridden-count' );
					if ( cEl ) {
						cEl.textContent = overriddenCount;
					}
					overriddenNote.style.display = '';
				} else {
					overriddenNote.style.display = 'none';
				}
			}

			modal.style.display = 'flex';
		}

		function closeModal() {
			modal.style.display = 'none';
		}

		saveBtn.addEventListener( 'click', function ( event ) {
			if ( modalShown ) {
				return; // second click — let the real submit proceed.
			}
			event.preventDefault();
			event.stopImmediatePropagation();
			openModal();
		}, true );

		confirmBtn.addEventListener( 'click', function () {
			var selected = document.querySelector( 'input[name="gg_apply_scope"]:checked' );
			if ( selected ) {
				scopeField.value = selected.value;
			}
			modalShown = true;
			closeModal();
			saveBtn.click();
		} );

		cancelBtn.addEventListener( 'click', closeModal );
		var applyX = document.getElementById( 'gg-booking-apply-sessions-x' );
		if ( applyX ) {
			applyX.addEventListener( 'click', closeModal );
		}

		modal.addEventListener( 'click', function ( event ) {
			if ( event.target === modal || event.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				closeModal();
			}
		} );
	}

	/**
	 * Wires up the Clear Archived / Clear Cancelled Sessions modals.
	 *
	 * Each button + modal pair only renders server-side when there is at
	 * least one purgeable session of its status, so we bail silently on
	 * every other admin screen. Both pairs share one markup/id convention:
	 * {prefix}, {prefix}-modal, {prefix}-confirm, {prefix}-dismiss, {prefix}-x.
	 */
	function initClearArchivedModal() {
		initClearSessionsModal( 'gg-booking-clear-archived', 'gather_grove_clear_archived_sessions' );
		initClearSessionsModal( 'gg-booking-clear-cancelled', 'gather_grove_clear_cancelled_sessions' );
	}

	function initClearSessionsModal( prefix, ajaxAction ) {
		var openBtn = document.getElementById( prefix );
		var modal   = document.getElementById( prefix + '-modal' );
		if ( ! openBtn || ! modal ) {
			return;
		}

		var confirmBtn = document.getElementById( prefix + '-confirm' );
		var dismissBtn = document.getElementById( prefix + '-dismiss' );
		var closeBtn   = document.getElementById( prefix + '-x' );

		function closeModal() {
			modal.style.display = 'none';
		}

		openBtn.addEventListener( 'click', function () {
			modal.dataset.nonce = openBtn.dataset.nonce || '';
			modal.style.display = 'flex';
		} );

		if ( dismissBtn ) {
			dismissBtn.addEventListener( 'click', closeModal );
		}
		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', closeModal );
		}

		// Click outside the modal panel.
		modal.addEventListener( 'click', function ( event ) {
			if ( event.target === modal || event.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				closeModal();
			}
		} );

		// Escape key.
		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && 'none' !== modal.style.display ) {
				closeModal();
			}
		} );

		if ( confirmBtn ) {
			confirmBtn.addEventListener( 'click', function () {
				var originalText = confirmBtn.textContent;
				var nonce        = modal.dataset.nonce || openBtn.dataset.nonce || '';

				setButtonState( confirmBtn, true, originalText );

				ajaxPost( ajaxAction, {
					nonce: nonce,
				} ).then( function ( response ) {
					closeModal();

					if ( response.success ) {
						showNotice( response.data.message, false );
						window.setTimeout( function () {
							window.location.reload();
						}, 1500 );
					} else {
						setButtonState( confirmBtn, false, originalText );
						var msg = response.data && response.data.message
							? response.data.message
							: gatherGroveAdmin.i18n.error;
						showNotice( msg, true );
					}
				} ).catch( function () {
					closeModal();
					setButtonState( confirmBtn, false, originalText );
					showNotice( gatherGroveAdmin.i18n.error, true );
				} );
			} );
		}
	}

	// -------------------------------------------------------------------------
	// Title Mirroring — keep hidden native #title in sync with meta-box field
	// -------------------------------------------------------------------------

	/**
	 * Mirrors a custom meta-box title input into the hidden native WP #title
	 * field so WordPress allows publishing without the native field being filled.
	 *
	 * @param {string} sourceId      ID of the meta-box input.
	 * @param {string} targetId      ID of the native WP title input.
	 * @param {string} postTypeClass Body class that scopes this to the correct CPT.
	 */
	function mirrorTitleField( sourceId, targetId, postTypeClass ) {
		if ( ! document.body.classList.contains( postTypeClass ) ) {
			return;
		}

		var source = document.getElementById( sourceId );
		var target = document.getElementById( targetId );
		if ( ! source || ! target ) {
			return;
		}

		function syncToTarget() {
			target.value = source.value;
			target.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			target.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		if ( source.value ) {
			syncToTarget();
		}

		source.addEventListener( 'input', syncToTarget );

		// Belt-and-suspenders: force one more sync at form-submit time so
		// the hidden #title always reflects the latest custom value, even
		// if some race or autocomplete plugin desynchronised them. Without
		// this, a brand-new class can submit with an empty post_title and
		// WP silently demotes the publish-click to a draft save.
		var form = source.form;
		if ( form ) {
			form.addEventListener( 'submit', syncToTarget, true );
		}
	}

	// -------------------------------------------------------------------------
	// Class color picker with palette
	// -------------------------------------------------------------------------

	function initClassColorPicker() {
		if ( typeof window.jQuery === 'undefined' || typeof window.jQuery.fn.wpColorPicker !== 'function' ) {
			return;
		}
		var $ = window.jQuery;
		var $inherit = $( '#gg_class_color_inherit' );
		var $wrap    = $( '#gg-booking-class-color-picker-wrap' );

		if ( ! $inherit.length ) {
			return;
		}

		var palette = ( typeof gatherGroveAdmin !== 'undefined' && gatherGroveAdmin.colorPalette )
			? gatherGroveAdmin.colorPalette
			: [];

		$( '#gg_class_color' ).wpColorPicker( { palettes: palette } );

		$inherit.on( 'change', function () {
			if ( $( this ).is( ':checked' ) ) {
				$wrap.hide();
			} else {
				$wrap.show();
			}
		} );
	}

	// -------------------------------------------------------------------------
	// Init: bind event listeners via delegation
	// -------------------------------------------------------------------------

	document.addEventListener( 'DOMContentLoaded', function () {
		// Mirror custom title fields into the hidden native WP #title input.
		mirrorTitleField( 'gg_package_title', 'title', 'post-type-ggrove_package' );
		mirrorTitleField( 'gg_class_title', 'title', 'post-type-ggrove_class' );
		mirrorTitleField( 'gg_instructor_name', 'title', 'post-type-ggrove_instructor' );
		mirrorTitleField( 'gg_location_name', 'title', 'post-type-ggrove_location' );
		mirrorTitleField( 'gg_room_name', 'title', 'post-type-ggrove_room' );

		var wrap = document.querySelector( '.wrap' );
		if ( ! wrap ) {
			return;
		}

		// Session action buttons (present on Sessions list page).
		wrap.addEventListener( 'click', onCancelSession );
		wrap.addEventListener( 'click', onCompleteSession );

		// Per-row Actions <select> on the Sessions list page.
		wrap.addEventListener( 'change', onSessionActionSelect );

		// Attendance marking buttons (present on Attendance page).
		wrap.addEventListener( 'click', onMarkAttendance );

		// Attendance page: "+ Add Client" button opens the shared manual-booking
		// modal, pre-scoped to this session.
		wrap.addEventListener( 'click', onAddClientToSession );

		// Attendance page: "Remove" button on each attendee row.
		wrap.addEventListener( 'click', onRemoveAttendee );

		// Attendance page: "Remove" button on each waitlist row.
		wrap.addEventListener( 'click', onRemoveWaitlistEntry );

		// Booking action buttons (present on Bookings list + detail pages).
		wrap.addEventListener( 'click', onCancelBooking );
		wrap.addEventListener( 'click', onUpdateAttendance );
		wrap.addEventListener( 'click', onSettleBalance );

		// Remove-attendee modal (present on Attendance page).
		initRemoveAttendeeModal();

		// Cancel-session modal (present on Sessions list page).
		initCancelModal();

		// Edit-session modal (Sessions list page).
		initEditSessionModal();

		// Link to Course modal (Sessions list page).
		initCourseLinkModal();

		// Apply-to-future-sessions modal (ggrove_class edit screen).
		initApplySessionsModal();

		// Clear Archived Sessions modal (Sessions list, show_archived only).
		initClearArchivedModal();

		// Meta-box handlers (present on CPT edit screens).
		initMetaBoxHandlers();

		// Package meta-box: membership field toggles.
		initPackageMembershipToggle();

		// Admin membership cancel buttons (client detail page).
		initAdminMembershipCancel();

		// Class color picker with palette (ggrove_class edit screen).
		initClassColorPicker();

		// Quick-Add modal (present on ggrove_class edit screen).
		initQuickAddModal();

		// Studio logo uploader (Settings page).

		// Class Media pickers — Featured / Flyer / Gallery (ggrove_class edit screen).
		initClassMediaPickers();

		// Room cascade — when a Location dropdown changes, filter its sibling
		// Room dropdown to rooms within that location (ggrove_class edit screen,
		// schedule blocks repeater, session edit modal).
		initRoomCascade();

		// Refund buttons (Bookings detail + Reports transaction log).
		initRefundButtons();

		// Client detail — package + membership admin actions.
		initPackageActions();
		initMembershipRefundButtons();

		// Client detail — profile + notes save (Clients page).
		initAdminClientProfileSave();
		initAdminClientNotesSave();
	} );

	// -------------------------------------------------------------------------
	// Refund buttons
	// -------------------------------------------------------------------------

	/**
	 * Tiny ISO-currency-code → glyph mapper. Used by openRefundPrompt for the
	 * deposit hint. Falls back to the code itself + a trailing space so
	 * "AUD 25.00" still reads cleanly for unmapped currencies.
	 */
	function currencySymbol( code ) {
		var map = { USD: '$', CAD: '$', AUD: '$', NZD: '$', GBP: '£', EUR: '€', JPY: '¥' };
		return map[ String( code || '' ).toUpperCase() ] || ( String( code || '' ).toUpperCase() + ' ' );
	}

	function initRefundButtons() {
		document.querySelectorAll( '.gg-booking-refund-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				// If a prompt is already open for this button, ignore the click.
				if ( btn.parentElement.querySelector( '.gg-booking-refund-prompt' ) ) {
					return;
				}
				openRefundPrompt( btn );
			} );
		} );
	}

	function openRefundPrompt( btn ) {
		// Deposit hint (rule 127 / Stage 3.D). When amount_paid is the
		// deposit and total_amount is the full price, show a callout so
		// admins understand they're refunding the deposit only — the
		// remainder was never charged so there's nothing to refund there.
		var paid     = parseFloat( btn.dataset.amountPaid  || '0' );
		var total    = btn.dataset.totalAmount ? parseFloat( btn.dataset.totalAmount ) : null;
		var currency = btn.dataset.currency || 'USD';
		var depositHintHtml = '';
		if ( null !== total && ! isNaN( total ) && total > paid + 0.001 ) {
			var unsettled = ( total - paid ).toFixed( 2 );
			var settled   = paid.toFixed( 2 );
			var sym       = currencySymbol( currency );
			depositHintHtml =
				'<div style="margin:0 0 12px;padding:10px 12px;background:#fef9e7;border-left:3px solid #d4a72c;border-radius:0 4px 4px 0;font-size:12px;color:#6b5500;">' +
					'<strong>Deposit booking.</strong> ' +
					'Only ' + sym + settled + ' was charged. ' +
					'The remaining ' + sym + unsettled + ' was never collected, so there\'s nothing to refund there.' +
				'</div>';
		}

		var prompt = document.createElement( 'div' );
		prompt.className = 'gg-booking-refund-prompt';
		prompt.style.cssText = 'margin-top:8px;padding:12px 14px;border:1px solid #ccd0d4;background:#f6f7f7;border-radius:4px;max-width:480px;';
		prompt.innerHTML =
			'<p style="margin:0 0 10px;font-weight:600;">Issue refund for this booking?</p>' +
			depositHintHtml +
			'<div style="margin-bottom:12px;">' +
				'<p style="margin:0 0 6px;font-weight:600;font-size:13px;">Refund destination</p>' +
				'<label style="display:block;margin:0 0 4px;font-weight:normal;">' +
					'<input type="radio" name="gg-booking-refund-dest" value="stripe" checked> ' +
					'Original payment method ' +
					'<span style="color:#6b7280;font-size:12px;">(Stripe refund when applicable)</span>' +
				'</label>' +
				'<label style="display:block;font-weight:normal;">' +
					'<input type="radio" name="gg-booking-refund-dest" value="balance"> ' +
					"Client's studio credit balance " +
					'<span style="color:#6b7280;font-size:12px;">(faster re-book; avoids Stripe fees)</span>' +
				'</label>' +
			'</div>' +
			'<label style="display:block;margin-bottom:12px;font-weight:normal;">' +
				'<input type="checkbox" class="gg-booking-refund-keep"> ' +
				'Keep client in class ' +
				'<span style="color:#6b7280;font-size:12px;">(by default, the client is also removed and the seat is released)</span>' +
			'</label>' +
			'<button type="button" class="button button-primary gg-booking-refund-confirm">Process Refund</button>' +
			'<button type="button" class="button gg-booking-refund-cancel" style="margin-left:6px;">Cancel</button>';

		btn.insertAdjacentElement( 'afterend', prompt );
		btn.style.display = 'none';

		prompt.querySelector( '.gg-booking-refund-cancel' ).addEventListener( 'click', function () {
			prompt.remove();
			btn.style.display = '';
		} );

		prompt.querySelector( '.gg-booking-refund-confirm' ).addEventListener( 'click', function () {
			var keepInClass  = prompt.querySelector( '.gg-booking-refund-keep' ).checked;
			var destInput    = prompt.querySelector( 'input[name="gg-booking-refund-dest"]:checked' );
			var destination  = destInput ? destInput.value : 'stripe';
			submitRefund( btn, prompt, keepInClass, destination );
		} );
	}

	function submitRefund( btn, prompt, keepInClass, destination ) {
		var confirmBtn = prompt.querySelector( '.gg-booking-refund-confirm' );
		var cancelBtn  = prompt.querySelector( '.gg-booking-refund-cancel' );
		confirmBtn.disabled    = true;
		cancelBtn.disabled     = true;
		confirmBtn.textContent = 'Processing...';

		var feedback = btn.parentElement.querySelector( '.gg-booking-refund-feedback' );

		var formData = new FormData();
		formData.append( 'action', 'gather_grove_process_refund' );
		formData.append( 'booking_id', btn.dataset.bookingId );
		formData.append( 'nonce', btn.dataset.nonce );
		formData.append( 'reason', 'requested_by_customer' );
		formData.append( 'keep_in_class', keepInClass ? '1' : '0' );
		formData.append( 'refund_destination', destination || 'stripe' );

		fetch( window.ajaxurl, {
			method: 'POST',
			body:   formData,
			credentials: 'same-origin',
		} )
		.then( function ( r ) { return r.json(); } )
		.then( function ( data ) {
			if ( data.success ) {
				prompt.remove();
				btn.textContent   = 'Refunded';
				btn.style.opacity = '0.5';
				btn.disabled      = true;
				btn.style.display = '';
				if ( feedback ) {
					feedback.textContent = data.data.message;
					feedback.classList.remove( 'gg-booking-refund-feedback--error' );
					feedback.classList.add( 'gg-booking-refund-feedback--success' );
				}
				window.setTimeout( function () {
					window.location.reload();
				}, 2000 );
			} else {
				confirmBtn.disabled    = false;
				cancelBtn.disabled     = false;
				confirmBtn.textContent = 'Process Refund';
				if ( feedback ) {
					feedback.textContent = ( data.data && data.data.message ) || 'Refund failed.';
					feedback.classList.remove( 'gg-booking-refund-feedback--success' );
					feedback.classList.add( 'gg-booking-refund-feedback--error' );
				}
			}
		} )
		.catch( function () {
			confirmBtn.disabled    = false;
			cancelBtn.disabled     = false;
			confirmBtn.textContent = 'Process Refund';
			if ( feedback ) {
				feedback.textContent = 'Something went wrong.';
				feedback.classList.remove( 'gg-booking-refund-feedback--success' );
				feedback.classList.add( 'gg-booking-refund-feedback--error' );
			}
		} );
	}

	// -------------------------------------------------------------------------
	// Package actions (client detail — Packages + Purchases tabs)
	// -------------------------------------------------------------------------

	function initPackageActions() {
		document.querySelectorAll( '.gg-booking-refund-package-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( ! window.confirm( 'Refund this package purchase? This cannot be undone.' ) ) {
					return;
				}

				var clientPackageId = this.dataset.clientPackageId;
				var nonce           = this.dataset.nonce;
				var feedback        = this.parentElement.querySelector( '.gg-booking-package-action-feedback, .gg-booking-txn-feedback' );

				this.disabled    = true;
				this.textContent = 'Processing...';

				var formData = new FormData();
				formData.append( 'action',            'gather_grove_refund_package_purchase' );
				formData.append( 'client_package_id', clientPackageId );
				formData.append( 'nonce',             nonce );

				fetch( window.ajaxurl, { method: 'POST', body: formData, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( data.success ) {
						btn.textContent   = 'Refunded';
						btn.style.opacity = '0.5';
						if ( feedback ) {
							feedback.textContent   = data.data.message;
							feedback.style.color   = '#166534';
							feedback.style.display = '';
						}
						window.setTimeout( function () { window.location.reload(); }, 1500 );
					} else {
						btn.disabled    = false;
						btn.textContent = 'Refund';
						if ( feedback ) {
							feedback.textContent   = ( data.data && data.data.message ) || 'Refund failed.';
							feedback.style.color   = '#991b1b';
							feedback.style.display = '';
						}
					}
				} )
				.catch( function () {
					btn.disabled    = false;
					btn.textContent = 'Refund';
				} );
			} );
		} );

		document.querySelectorAll( '.gg-booking-expire-package-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( ! window.confirm( 'Expire this package immediately? The client will lose remaining sessions.' ) ) {
					return;
				}

				var clientPackageId = this.dataset.clientPackageId;
				var nonce           = this.dataset.nonce;
				var feedback        = this.parentElement.querySelector( '.gg-booking-package-action-feedback' );

				this.disabled    = true;
				this.textContent = 'Expiring...';

				var formData = new FormData();
				var quietEl = this.parentElement.querySelector( '.gg-booking-expire-quiet' );

				formData.append( 'action',            'gather_grove_expire_client_package' );
				formData.append( 'client_package_id', clientPackageId );
				formData.append( 'nonce',             nonce );
				formData.append( 'quiet',             quietEl && quietEl.checked ? '1' : '0' );

				fetch( window.ajaxurl, { method: 'POST', body: formData, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( data.success ) {
						btn.textContent   = 'Expired';
						btn.style.opacity = '0.5';
						if ( feedback ) {
							feedback.textContent   = data.data.message;
							feedback.style.color   = '#166534';
							feedback.style.display = '';
						}
						window.setTimeout( function () { window.location.reload(); }, 1500 );
					} else {
						btn.disabled    = false;
						btn.textContent = 'Expire';
						if ( feedback ) {
							feedback.textContent   = ( data.data && data.data.message ) || 'Failed.';
							feedback.style.color   = '#991b1b';
							feedback.style.display = '';
						}
					}
				} )
				.catch( function () {
					btn.disabled    = false;
					btn.textContent = 'Expire';
				} );
			} );
		} );
	}

	// -------------------------------------------------------------------------
	// Membership refund buttons (client detail — Memberships + Purchases tabs)
	// -------------------------------------------------------------------------

	function initMembershipRefundButtons() {
		document.querySelectorAll( '.gg-booking-refund-membership-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( ! window.confirm( 'Refund the most recent charge for this membership? This cannot be undone.' ) ) {
					return;
				}

				var clientPackageId = this.dataset.clientPackageId;
				var nonce           = this.dataset.nonce;
				var feedback        = this.parentElement.querySelector( '.gg-booking-txn-feedback' );

				this.disabled    = true;
				this.textContent = 'Processing...';

				var formData = new FormData();
				formData.append( 'action',            'gather_grove_refund_membership_charge' );
				formData.append( 'client_package_id', clientPackageId );
				formData.append( 'nonce',             nonce );

				fetch( window.ajaxurl, { method: 'POST', body: formData, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( data.success ) {
						btn.textContent   = 'Refunded';
						btn.style.opacity = '0.5';
						if ( feedback ) {
							feedback.textContent   = data.data.message;
							feedback.style.color   = '#166534';
							feedback.style.display = '';
						}
						window.setTimeout( function () { window.location.reload(); }, 1500 );
					} else {
						btn.disabled    = false;
						btn.textContent = 'Refund Last Charge';
						if ( feedback ) {
							feedback.textContent   = ( data.data && data.data.message ) || 'Refund failed.';
							feedback.style.color   = '#991b1b';
							feedback.style.display = '';
						}
					}
				} )
				.catch( function () {
					btn.disabled    = false;
					btn.textContent = 'Refund Last Charge';
				} );
			} );
		} );
	}

	// -------------------------------------------------------------------------
	// Meta-box handlers — instructor photo uploader, recurrence/virtual toggles
	// -------------------------------------------------------------------------

	/**
	 * Wires up jQuery-based handlers used by the CPT edit-screen meta boxes.
	 * Only runs on screens where the relevant elements exist; safe to call
	 * unconditionally elsewhere.
	 */
	function initMetaBoxHandlers() {
		if ( typeof window.jQuery === 'undefined' ) {
			return;
		}
		var $ = window.jQuery;

		// Instructor photo uploader (InstructorMetaBox).
		$( '.gg-booking-upload-photo' ).on( 'click', function ( e ) {
			e.preventDefault();
			if ( typeof wp === 'undefined' || ! wp.media ) {
				return;
			}
			var frame = wp.media( {
				title: 'Select Instructor Photo',
				button: { text: 'Use this photo' },
				multiple: false,
			} );
			frame.on( 'select', function () {
				var attachment = frame.state().get( 'selection' ).first().toJSON();
				$( '#gg-booking-instructor-photo-id' ).val( attachment.id );
				$( '#gg-booking-instructor-photo-preview' )
					.attr( 'src', attachment.url )
					.show();
			} );
			frame.open();
		} );

		// Class Mode toggle — switches between the Schedule Blocks (drop-in)
		// and Course Design (enrollment) sections, AND hides the Pricing
		// section on enrollment unless allow_dropin_alongside_enrollment is
		// on (Course Price inside Course Design owns enrollment pricing,
		// rule 109; both pricing surfaces coexist only when the studio
		// explicitly allows drop-in bookings on course sessions). DB
		// values are preserved across mode flips — visibility only.
		var modeSelect           = document.getElementById( 'gg_class_mode' );
		var dropinSection        = document.querySelector( '.gg-booking-mode-dropin-section' );
		var enrollmentSection    = document.querySelector( '.gg-booking-mode-enrollment-section' );
		var dropinPricingSection = document.querySelector( '.gg-booking-dropin-pricing-section' );
		var allowDropinAlongside = document.querySelector( 'input[name="gg_class_allow_dropin_alongside_enrollment"]' );
		if ( modeSelect && dropinSection && enrollmentSection ) {
			var applyClassMode = function () {
				var isEnrollment   = ( modeSelect.value === 'enrollment' );
				var allowDropin    = !! ( allowDropinAlongside && allowDropinAlongside.checked );
				var showDropinPrice = ! isEnrollment || allowDropin;
				dropinSection.style.display     = isEnrollment ? 'none' : '';
				enrollmentSection.style.display = isEnrollment ? '' : 'none';
				if ( dropinPricingSection ) {
					dropinPricingSection.style.display = showDropinPrice ? '' : 'none';
				}
			};
			modeSelect.addEventListener( 'change', applyClassMode );
			if ( allowDropinAlongside ) {
				allowDropinAlongside.addEventListener( 'change', applyClassMode );
			}
			applyClassMode();
		}

		// Course Design — toggle byday visibility on freq change.
		var courseFreq = document.getElementById( 'gg_class_course_freq' );
		if ( courseFreq ) {
			var courseBydayRow = document.querySelector( '.gg-booking-course-byday-row' );
			var toggleCourseByday = function () {
				if ( ! courseBydayRow ) {
					return;
				}
				var v = courseFreq.value;
				courseBydayRow.style.display = ( v === 'WEEKLY' || v === 'BIWEEKLY' ) ? '' : 'none';
			};
			courseFreq.addEventListener( 'change', toggleCourseByday );
			toggleCourseByday();
		}

		// Course Design — Schedule Style toggle (recurring vs custom dates).
		// Custom dates section is left in the DOM when hidden so studios can
		// flip back and forth without losing entered data; only display
		// state changes.
		var scheduleStyleSel = document.getElementById( 'gg_class_course_schedule_style' );
		var recurringRows    = document.querySelector( '.gg-booking-course-recurring-rows' );
		var customSection    = document.querySelector( '.gg-booking-course-custom-section' );
		if ( scheduleStyleSel && recurringRows && customSection ) {
			var applyScheduleStyle = function () {
				var isCustom = ( scheduleStyleSel.value === 'custom' );
				recurringRows.style.display = isCustom ? 'none' : '';
				customSection.style.display = isCustom ? '' : 'none';
			};
			scheduleStyleSel.addEventListener( 'change', applyScheduleStyle );
			applyScheduleStyle();
		}

		// Course Design — Custom Dates repeater. "Add Date" clones the
		// hidden template row with a fresh integer index; "Remove" deletes
		// the row. The summary counter ("N sessions") updates after either
		// action.
		var customBody    = document.getElementById( 'gg-booking-course-custom-dates-body' );
		var customTpl     = document.getElementById( 'gg-booking-course-custom-dates-template' );
		var customAddBtn  = document.getElementById( 'gg-booking-course-custom-add' );
		var customCounter = document.getElementById( 'gg-booking-course-custom-count' );
		if ( customBody && customTpl && customAddBtn ) {
			var customNextIdx = function () {
				// Find the highest data-row-idx present and add 1. Handles
				// non-contiguous indices from deletes cleanly.
				var max = -1;
				customBody.querySelectorAll( '.gg-booking-course-custom-date-row' ).forEach( function ( r ) {
					var v = parseInt( r.getAttribute( 'data-row-idx' ) || '-1', 10 );
					if ( ! isNaN( v ) && v > max ) {
						max = v;
					}
				} );
				return max + 1;
			};
			var updateCustomCount = function () {
				if ( ! customCounter ) { return; }
				var n = customBody.querySelectorAll( '.gg-booking-course-custom-date-row' ).length;
				var label = ( n === 1 ) ? '1 session' : ( n + ' sessions' );
				customCounter.textContent = label;
			};
			customAddBtn.addEventListener( 'click', function () {
				var html    = customTpl.innerHTML.replace( /__GG_IDX__/g, String( customNextIdx() ) );
				var wrapper = document.createElement( 'tbody' );
				wrapper.innerHTML = html.trim();
				var newRow  = wrapper.firstElementChild;
				if ( newRow ) {
					customBody.appendChild( newRow );
					updateCustomCount();
					// Focus the new date field so studio can immediately type.
					var dateInput = newRow.querySelector( '.gg-booking-course-custom-date-input' );
					if ( dateInput ) { dateInput.focus(); }
				}
			} );
			customBody.addEventListener( 'click', function ( e ) {
				if ( e.target && e.target.classList && e.target.classList.contains( 'gg-booking-course-custom-remove' ) ) {
					var row = e.target.closest( '.gg-booking-course-custom-date-row' );
					if ( ! row ) { return; }
					// Refuse to delete the last visible row — studios who don't
					// want any custom dates should flip Schedule Style back to
					// Recurring. Empty rows are ignored on save anyway, so the
					// floor row is harmless.
					if ( customBody.querySelectorAll( '.gg-booking-course-custom-date-row' ).length <= 1 ) {
						row.querySelectorAll( 'input[type="date"], input[type="time"]' ).forEach( function ( f ) {
							f.value = '';
						} );
						return;
					}
					row.remove();
					updateCustomCount();
				}
			} );
		}

		// MONTHLY_BYDAY defaults: which "Nth weekday" a Y-m-d date is.
		// Mirrors ClassMetaBox::monthly_byday_defaults_for_date() — a date
		// that is the 5th of its weekday reports "Last" (-1) because the
		// picker offers 1st–4th + Last and a 5th-X rule would skip most
		// months. Returns null for a blank/invalid date so the caller can
		// leave the picker alone (the server then derives from today).
		var ggMonthlyBydayDefaults = function ( ymd ) {
			var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( ymd || '' );
			if ( ! m ) {
				return null;
			}
			var d = new Date( Date.UTC( parseInt( m[1], 10 ), parseInt( m[2], 10 ) - 1, parseInt( m[3], 10 ) ) );
			if ( isNaN( d.getTime() ) || d.getUTCDate() !== parseInt( m[3], 10 ) ) {
				return null;
			}
			var codes   = [ 'SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA' ];
			var ordinal = Math.ceil( d.getUTCDate() / 7 );
			return {
				byday:    codes[ d.getUTCDay() ],
				bysetpos: ordinal >= 5 ? -1 : ordinal
			};
		};

		// Pre-fill a block's MONTHLY_BYDAY picker from its Start Date while
		// the picker is still "auto" (untouched by the studio). Once either
		// select is changed by hand the row flips data-gg-auto to 0 and the
		// date stops driving it.
		var syncMonthlyBydayFromStartDate = function ( block ) {
			var row = block.querySelector( '.gg-booking-sched-block-monthly-byday-row' );
			if ( ! row || row.getAttribute( 'data-gg-auto' ) === '0' ) {
				return;
			}
			var dateInput = block.querySelector( 'input[type="date"][name$="[start_date]"]' );
			var defaults  = ggMonthlyBydayDefaults( dateInput ? dateInput.value : '' );
			if ( ! defaults ) {
				return;
			}
			var setposSel  = row.querySelector( '.gg-booking-sched-block-bysetpos' );
			var weekdaySel = row.querySelector( '.gg-booking-sched-block-byweekday' );
			if ( setposSel ) {
				setposSel.value = String( defaults.bysetpos );
			}
			if ( weekdaySel ) {
				weekdaySel.value = defaults.byday;
			}
		};

		// Schedule blocks repeater. Per-block frequency change toggles the
		// byday-row / monthly-byday-row visibility and switches the
		// start-date label between "Start Date" and "Event Date *".
		// Class-level horizon is hidden when every block is ONCE (no
		// horizon-relevant block exists).
		var togglePerBlockFreq = function ( block ) {
			var freqSel = block.querySelector( '.gg-booking-sched-block-freq' );
			if ( ! freqSel ) {
				return;
			}
			var v       = freqSel.value;
			var isOnce  = ( v === 'ONCE' );
			var isMonthlyByday = ( v === 'MONTHLY_BYDAY' );
			var bydayRow = block.querySelector( '.gg-booking-sched-block-byday-row' );
			if ( bydayRow ) {
				bydayRow.style.display = ( ! isOnce && ( v === 'WEEKLY' || v === 'BIWEEKLY' ) )
					? ''
					: 'none';
			}
			var monthlyBydayRow = block.querySelector( '.gg-booking-sched-block-monthly-byday-row' );
			if ( monthlyBydayRow ) {
				monthlyBydayRow.style.display = isMonthlyByday ? '' : 'none';
			}
			if ( isMonthlyByday ) {
				syncMonthlyBydayFromStartDate( block );
			}
			var startDateLabel = block.querySelector( '.gg-booking-sched-block-startdate-label' );
			if ( startDateLabel ) {
				startDateLabel.textContent = isOnce ? 'Event Date *' : 'Start Date';
			}
		};

		var blocks = document.querySelectorAll( '.gg-booking-sched-block:not([data-gg-booking-template])' );
		blocks.forEach( function ( block ) {
			togglePerBlockFreq( block );
		} );

		// Delegate frequency-change events on the blocks container so cloned
		// rows pick up the same toggle behaviour without re-binding.
		var blocksContainer = document.getElementById( 'gg-booking-sched-blocks' );
		if ( blocksContainer ) {
			blocksContainer.addEventListener( 'change', function ( e ) {
				var t = e.target;
				if ( ! t || ! t.classList ) {
					return;
				}
				if ( t.classList.contains( 'gg-booking-sched-block-freq' ) ) {
					var block = t.closest( '.gg-booking-sched-block' );
					if ( block ) {
						togglePerBlockFreq( block );
					}
					return;
				}
				// Hand-picking the ordinal or weekday ends the Start Date
				// auto-fill for that block.
				if ( t.classList.contains( 'gg-booking-sched-block-bysetpos' ) || t.classList.contains( 'gg-booking-sched-block-byweekday' ) ) {
					var pickerRow = t.closest( '.gg-booking-sched-block-monthly-byday-row' );
					if ( pickerRow ) {
						pickerRow.setAttribute( 'data-gg-auto', '0' );
					}
					return;
				}
				// A Start Date change re-derives the picker while it is
				// still auto (only visible/relevant on MONTHLY_BYDAY).
				if ( t.type === 'date' && /\[start_date\]$/.test( t.name || '' ) ) {
					var dateBlock = t.closest( '.gg-booking-sched-block' );
					var freqSel   = dateBlock ? dateBlock.querySelector( '.gg-booking-sched-block-freq' ) : null;
					if ( dateBlock && freqSel && freqSel.value === 'MONTHLY_BYDAY' ) {
						syncMonthlyBydayFromStartDate( dateBlock );
					}
				}
			} );

			// Live label preview in the accordion summary header.
			blocksContainer.addEventListener( 'input', function ( e ) {
				if ( e.target && e.target.classList && e.target.classList.contains( 'gg-booking-sched-block-label-input' ) ) {
					var block = e.target.closest( '.gg-booking-sched-block' );
					if ( block ) {
						var titleEl = block.querySelector( '.gg-booking-sched-block-title' );
						if ( titleEl ) {
							var v = e.target.value || '';
							titleEl.textContent = v.length ? v : 'Schedule';
						}
					}
				}
			} );

			// Remove block.
			blocksContainer.addEventListener( 'click', function ( e ) {
				var btn = e.target && e.target.closest ? e.target.closest( '.gg-booking-sched-block-remove' ) : null;
				if ( ! btn ) {
					return;
				}
				e.preventDefault();
				var block = btn.closest( '.gg-booking-sched-block' );
				if ( ! block ) {
					return;
				}
				if ( blocksContainer.querySelectorAll( '.gg-booking-sched-block:not([data-gg-booking-template])' ).length <= 1 ) {
					window.alert( 'A class needs at least one schedule. Add another schedule before removing this one.' );
					return;
				}
				if ( window.confirm( 'Remove this schedule? Existing future sessions will keep running until you cancel them from the Sessions screen.' ) ) {
					block.remove();
				}
			} );
		}

		// "+ Add another schedule" — clone the template, generate a fresh id,
		// renumber field-name indices, append, and open the new accordion.
		var addBtn = document.getElementById( 'gg-booking-sched-add-block' );
		var tpl    = document.getElementById( 'gg-booking-sched-block-template' );
		if ( addBtn && tpl && blocksContainer ) {
			addBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				var content = tpl.content ? tpl.content.cloneNode( true ) : null;
				if ( ! content ) {
					return;
				}
				// Strip the data-gg-booking-template flag so the new row participates
				// in querySelector(':not([data-gg-booking-template])') counts.
				var root = content.querySelector( '.gg-booking-sched-block' );
				if ( root ) {
					root.removeAttribute( 'data-gg-booking-template' );
				}

				// Generate a fresh UUID and a unique form index. Index just
				// has to be unique across the form — using milliseconds is
				// good enough since any two clicks are at least 1ms apart.
				var newId  = ( window.crypto && window.crypto.randomUUID )
					? window.crypto.randomUUID()
					: ( 'blk-' + Math.random().toString( 36 ).slice( 2, 10 ) + '-' + Date.now().toString( 36 ) );
				var newIdx = 'new_' + Date.now() + '_' + Math.floor( Math.random() * 1000 );

				// Walk every element and replace __INDEX__ / __BLOCK_ID__ in
				// name / id / for / value attributes.
				var walker = function ( node ) {
					if ( node.nodeType !== 1 ) {
						return;
					}
					[ 'name', 'id', 'for', 'value' ].forEach( function ( attr ) {
						var v = node.getAttribute && node.getAttribute( attr );
						if ( v ) {
							var nv = v.replace( /__INDEX__/g, newIdx ).replace( /__BLOCK_ID__/g, newId );
							if ( nv !== v ) {
								node.setAttribute( attr, nv );
							}
						}
					} );
					for ( var i = 0; i < node.children.length; i++ ) {
						walker( node.children[ i ] );
					}
				};
				for ( var i = 0; i < content.children.length; i++ ) {
					walker( content.children[ i ] );
				}

				blocksContainer.appendChild( content );

				// New accordion is open by default; trigger the freq toggle
				// on it so byday visibility matches its initial freq value.
				// Also wire up the Room cascade on the freshly-cloned block
				// so picking a Location filters its Room dropdown like the
				// existing blocks.
				var appended = blocksContainer.querySelector( '.gg-booking-sched-block:last-child' );
				if ( appended ) {
					togglePerBlockFreq( appended );
					if ( typeof window.ggInitRoomCascadeOn === 'function' ) {
						window.ggInitRoomCascadeOn( appended );
					}
				}
			} );
		}

		// Instructor — Create Login Account button.
		var createAccountBtn = document.getElementById( 'gg-booking-create-instructor-account-btn' );
		if ( createAccountBtn ) {
			var createFeedback = document.getElementById( 'gg-booking-create-account-feedback' );
			var userSelect     = document.getElementById( 'gg_instructor_user_id' );

			createAccountBtn.addEventListener( 'click', function () {
				var postId = this.dataset.postId;
				var nonce  = this.dataset.nonce;

				// Read current email and name from their meta-box fields.
				var emailField = document.getElementById( 'gg_instructor_email' );
				var nameField  = document.getElementById( 'gg_instructor_name' );
				var email      = emailField ? emailField.value.trim() : '';
				var name       = nameField  ? nameField.value.trim()  : '';

				if ( ! email ) {
					if ( createFeedback ) {
						createFeedback.textContent   = 'Please enter a Contact Email before creating an account.';
						createFeedback.style.color   = '#991b1b';
						createFeedback.style.display = '';
					}
					return;
				}

				createAccountBtn.disabled    = true;
				createAccountBtn.textContent = 'Creating...';
				if ( createFeedback ) {
					createFeedback.style.display = 'none';
				}

				var formData = new FormData();
				formData.append( 'action',  'gather_grove_create_instructor_account' );
				formData.append( 'nonce',   nonce );
				formData.append( 'post_id', postId );
				formData.append( 'email',   email );
				formData.append( 'name',    name );

				fetch( window.ajaxurl, {
					method:      'POST',
					body:        formData,
					credentials: 'same-origin',
				} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( data.success ) {
						var result = data.data;

						createAccountBtn.textContent = 'Account Linked \u2713';
						createAccountBtn.disabled    = true;

						if ( createFeedback ) {
							createFeedback.textContent   = result.message;
							createFeedback.style.color   = '#166534';
							createFeedback.style.display = '';
						}

						// Add the new user to the dropdown and select it.
						if ( userSelect ) {
							var opt = document.createElement( 'option' );
							opt.value   = result.user_id;
							opt.text    = result.display_name + ' (' + result.login + ')';
							opt.selected = true;
							userSelect.appendChild( opt );
						}

						// Hide the create-account UI since the account now exists.
						var wrap = document.getElementById( 'gg-booking-create-instructor-account-wrap' );
						if ( wrap ) {
							wrap.style.opacity = '0.5';
						}
					} else {
						createAccountBtn.disabled    = false;
						createAccountBtn.textContent = 'Create Login Account';
						var errMsg = ( data.data && data.data.message ) || 'Account creation failed.';
						if ( createFeedback ) {
							createFeedback.textContent   = errMsg;
							createFeedback.style.color   = '#991b1b';
							createFeedback.style.display = '';
						}
					}
				} )
				.catch( function () {
					createAccountBtn.disabled    = false;
					createAccountBtn.textContent = 'Create Login Account';
					if ( createFeedback ) {
						createFeedback.textContent   = 'Something went wrong. Please try again.';
						createFeedback.style.color   = '#991b1b';
						createFeedback.style.display = '';
					}
				} );
			} );
		}

		// Instructor — Remove Login Account button.
		var removeAccountBtn = document.getElementById( 'gg-booking-remove-instructor-account-btn' );
		if ( removeAccountBtn ) {
			var removeFeedback = document.getElementById( 'gg-booking-remove-account-feedback' );

			removeAccountBtn.addEventListener( 'click', function () {
				var userId = this.dataset.userId;
				var nonce  = this.dataset.nonce;

				if ( ! window.confirm( 'Remove this instructor\'s WordPress login account?\n\nThe instructor record and their booking history stay intact — only their ability to log in is removed. This cannot be undone.' ) ) {
					return;
				}

				removeAccountBtn.disabled    = true;
				removeAccountBtn.textContent = 'Removing...';
				if ( removeFeedback ) {
					removeFeedback.style.display = 'none';
				}

				var formData = new FormData();
				formData.append( 'action',  'gather_grove_remove_instructor_account' );
				formData.append( 'nonce',   nonce );
				formData.append( 'user_id', userId );

				fetch( window.ajaxurl, {
					method:      'POST',
					body:        formData,
					credentials: 'same-origin',
				} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( data ) {
					if ( data.success ) {
						removeAccountBtn.textContent = 'Removed ✓';
						removeAccountBtn.disabled    = true;

						if ( removeFeedback ) {
							removeFeedback.textContent   = data.data.message + ' Reload the page to create a new account.';
							removeFeedback.style.color   = '#166534';
							removeFeedback.style.display = '';
						}

						var wrap = document.getElementById( 'gg-booking-remove-instructor-account-wrap' );
						if ( wrap ) {
							wrap.style.opacity = '0.5';
						}
					} else {
						removeAccountBtn.disabled    = false;
						removeAccountBtn.textContent = 'Remove Login Account';
						var errMsg = ( data.data && data.data.message ) || 'Could not remove the account.';
						if ( removeFeedback ) {
							removeFeedback.textContent   = errMsg;
							removeFeedback.style.color   = '#991b1b';
							removeFeedback.style.display = '';
						}
					}
				} )
				.catch( function () {
					removeAccountBtn.disabled    = false;
					removeAccountBtn.textContent = 'Remove Login Account';
					if ( removeFeedback ) {
						removeFeedback.textContent   = 'Something went wrong. Please try again.';
						removeFeedback.style.color   = '#991b1b';
						removeFeedback.style.display = '';
					}
				} );
			} );
		}

		// LocationMetaBox: show virtual URL row only when "Virtual Location" is checked.
		var $isVirtual    = $( '#gg_location_is_virtual' );
		var $virtualUrlRow = $( '.gg-booking-location-virtual-url-row' );
		if ( $isVirtual.length && $virtualUrlRow.length ) {
			$isVirtual.on( 'change', function () {
				if ( $isVirtual.is( ':checked' ) ) {
					$virtualUrlRow.show();
				} else {
					$virtualUrlRow.hide();
				}
			} );
		}
	}

	// -------------------------------------------------------------------------
	// Admin Membership Cancel (Client detail page)
	// -------------------------------------------------------------------------

	function initAdminMembershipCancel() {
		document.querySelectorAll( '.gg-booking-admin-cancel-membership' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( ! window.confirm( 'Cancel this membership immediately? All future bookings will be cancelled.' ) ) {
					return;
				}

				var cpId  = btn.dataset.id;
				var nonce = btn.dataset.nonce;
				var originalText = btn.textContent;

				setButtonState( btn, true, originalText );

				ajaxPost( 'gather_grove_admin_cancel_membership', {
					nonce:              nonce,
					client_package_id:  cpId,
				} ).then( function ( response ) {
					setButtonState( btn, false, originalText );

					if ( response.success ) {
						var row = btn.closest( 'tr' );
						if ( row ) {
							var badge = ( row.querySelector( '.column-status .gg-badge' ) || row.querySelector( '.gg-badge' ) );
							if ( badge ) {
								badge.className   = 'gg-badge gg-badge--cancelled';
								badge.textContent = 'Cancelled';
							}
						}
						btn.remove();
						showNotice( response.data.message, false );
					} else {
						var msg = response.data && response.data.message
							? response.data.message
							: gatherGroveAdmin.i18n.error;
						showNotice( msg, true );
					}
				} ).catch( function () {
					setButtonState( btn, false, originalText );
					showNotice( gatherGroveAdmin.i18n.error, true );
				} );
			} );
		} );
	}

	// -------------------------------------------------------------------------
	// Client detail — Profile + Notes save
	// -------------------------------------------------------------------------

	function initAdminClientProfileSave() {
		var saveProfileBtn = document.getElementById( 'gg-booking-save-client-profile' );
		if ( ! saveProfileBtn ) {
			return;
		}

		saveProfileBtn.addEventListener( 'click', function () {
			var form     = document.getElementById( 'gg-booking-client-profile-form' );
			var feedback = document.getElementById( 'gg-booking-profile-save-feedback' );
			var btn      = this;

			btn.disabled    = true;
			btn.textContent = 'Saving...';

			var data = new FormData( form );
			data.append( 'action', 'gather_grove_admin_save_client_profile' );

			fetch( window.ajaxurl, {
				method: 'POST',
				body:   data,
				credentials: 'same-origin',
			} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				btn.disabled    = false;
				btn.textContent = 'Save Profile';
				if ( feedback ) {
					feedback.textContent = res.data && res.data.message
						? res.data.message
						: ( res.success ? 'Saved!' : 'Error saving.' );
					feedback.style.color   = res.success ? '#166534' : '#991b1b';
					feedback.style.display = '';
					setTimeout( function () {
						feedback.style.display = 'none';
					}, 3000 );
				}
			} )
			.catch( function () {
				btn.disabled    = false;
				btn.textContent = 'Save Profile';
			} );
		} );
	}

	function initAdminClientNotesSave() {
		var saveNotesBtn = document.getElementById( 'gg-booking-save-client-notes' );
		if ( ! saveNotesBtn ) {
			return;
		}

		saveNotesBtn.addEventListener( 'click', function () {
			var feedback = document.getElementById( 'gg-booking-notes-feedback' );
			var btn      = this;

			btn.disabled    = true;
			btn.textContent = 'Saving...';

			var formData = new FormData();
			formData.append( 'action', 'gather_grove_admin_save_client_notes' );
			formData.append( 'user_id', ( document.getElementById( 'gg-booking-notes-user-id' ) || {} ).value || '' );
			formData.append( 'nonce', ( document.getElementById( 'gg-booking-notes-nonce' ) || {} ).value || '' );
			formData.append( 'internal_notes', ( document.getElementById( 'gg-booking-client-notes' ) || {} ).value || '' );
			formData.append( 'internal_tags', ( document.getElementById( 'gg-booking-client-tags' ) || {} ).value || '' );

			fetch( window.ajaxurl, {
				method: 'POST',
				body:   formData,
				credentials: 'same-origin',
			} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				btn.disabled    = false;
				btn.textContent = 'Save Notes';
				if ( feedback ) {
					feedback.textContent = res.data && res.data.message
						? res.data.message
						: ( res.success ? 'Saved!' : 'Error saving.' );
					feedback.style.color   = res.success ? '#166534' : '#991b1b';
					feedback.style.display = '';
					setTimeout( function () {
						feedback.style.display = 'none';
					}, 3000 );
				}
			} )
			.catch( function () {
				btn.disabled    = false;
				btn.textContent = 'Save Notes';
			} );
		} );
	}

	// -------------------------------------------------------------------------
	// Package Meta Box — Membership Field Toggles
	// -------------------------------------------------------------------------

	function initPackageMembershipToggle() {
		var typeSelect = document.getElementById( 'gg_package_type' );
		if ( ! typeSelect ) {
			return;
		}

		var sessionsSelect = document.getElementById( 'gg_package_membership_sessions' );

		function toggleMembershipFields() {
			var isMembership  = typeSelect.value === 'membership';
			var isServicePack = typeSelect.value === 'service_pack';
			document.querySelectorAll( '.gg-booking-membership-fields' ).forEach( function ( el ) {
				el.style.display = isMembership ? '' : 'none';
			} );
			document.querySelectorAll( '.gg-booking-non-membership-fields' ).forEach( function ( el ) {
				el.style.display = isMembership ? 'none' : '';
			} );
			// Service Packs (#70): service picker replaces the class targeting UI.
			document.querySelectorAll( '.gg-booking-service-pack-fields' ).forEach( function ( el ) {
				el.style.display = isServicePack ? '' : 'none';
			} );
			document.querySelectorAll( '.gg-booking-class-targeting-fields' ).forEach( function ( el ) {
				el.style.display = isServicePack ? 'none' : '';
			} );
			toggleVariableQtyRow();

			// Toggle allowance row based on sessions select.
			if ( sessionsSelect ) {
				toggleAllowanceRow();
			}
		}

		// Variable-quantity service packs (1.150.0): the min/max row only
		// means anything when the checkbox is on AND the type is service_pack.
		var variableQtyCheck = document.getElementById( 'gg_package_variable_qty' );
		function toggleVariableQtyRow() {
			var show = typeSelect.value === 'service_pack' && variableQtyCheck && variableQtyCheck.checked;
			document.querySelectorAll( '.gg-booking-variable-qty-fields' ).forEach( function ( el ) {
				el.style.display = show ? '' : 'none';
			} );
		}
		if ( variableQtyCheck ) {
			variableQtyCheck.addEventListener( 'change', toggleVariableQtyRow );
		}

		function toggleAllowanceRow() {
			var allowanceRow = document.querySelector( '.gg-booking-membership-allowance-row' );
			if ( allowanceRow ) {
				allowanceRow.style.display = sessionsSelect && sessionsSelect.value === 'allowance' ? '' : 'none';
			}
		}

		typeSelect.addEventListener( 'change', toggleMembershipFields );
		toggleMembershipFields();

		if ( sessionsSelect ) {
			sessionsSelect.addEventListener( 'change', toggleAllowanceRow );
		}

		// Payment Plans (1.63.0) — repeater rows for the plan options table
		// (deposit + N monthly installments per option).
		var planTable    = document.getElementById( 'gg-booking-plan-options' );
		var planTemplate = document.getElementById( 'gg-booking-plan-option-template' );
		var planAddBtn   = document.getElementById( 'gg-booking-plan-option-add' );
		if ( planTable && planTemplate && planAddBtn ) {
			planAddBtn.addEventListener( 'click', function () {
				planTable.querySelector( 'tbody' ).appendChild(
					planTemplate.content.firstElementChild.cloneNode( true )
				);
			} );
			planTable.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest( '.gg-booking-plan-option-remove' );
				if ( btn ) {
					var row = btn.closest( 'tr.gg-booking-plan-option-row' );
					if ( row ) {
						row.remove();
					}
				}
			} );
		}

		// Course Access (ADR 0006 #2) — show the course picker row (checkbox
		// list when the Courses CPT exists, text fallback otherwise) only when
		// the access tier is "Specific courses".
		var courseTier = document.getElementById( 'gg_package_course_access_tier' );
		if ( courseTier ) {
			var toggleCourseIds = function () {
				var single = courseTier.value === 'single';
				var row    = document.querySelector( '.gg-booking-course-ids-row' );
				if ( row ) {
					row.style.display = single ? '' : 'none';
				}
				// The cohort seat only means something with specific courses.
				var cohortRow = document.querySelector( '.gg-booking-cohort-row' );
				if ( cohortRow ) {
					cohortRow.style.display = single ? '' : 'none';
				}
			};
			courseTier.addEventListener( 'change', toggleCourseIds );
			toggleCourseIds();
		}

		// Cohort seat (issue #233): grey out cohorts of courses the package
		// doesn't tick. The server drops a mismatch anyway; this keeps the
		// picker honest while the studio edits.
		var cohortSelect = document.getElementById( 'gg_package_cohort_id' );
		if ( cohortSelect ) {
			var courseBoxes = document.querySelectorAll( 'input[name="gg_package_course_ids[]"]' );
			var syncCohortOptions = function () {
				if ( ! courseBoxes.length ) {
					return; // text-fallback picker: nothing to filter against.
				}
				var ticked = {};
				Array.prototype.forEach.call( courseBoxes, function ( box ) {
					if ( box.checked ) {
						ticked[ box.value ] = true;
					}
				} );
				Array.prototype.forEach.call( cohortSelect.options, function ( option ) {
					var courseId = option.getAttribute( 'data-course-id' );
					if ( ! courseId ) {
						return; // the "no cohort" option.
					}
					option.disabled = ! ticked[ courseId ];
					if ( option.disabled && option.selected ) {
						cohortSelect.value = '0';
					}
				} );
			};
			Array.prototype.forEach.call( courseBoxes, function ( box ) {
				box.addEventListener( 'change', syncCohortOptions );
			} );
			syncCohortOptions();
		}
	}

	// -------------------------------------------------------------------------
	// Class Media Pickers — Featured / Flyer single pickers + Gallery (ggrove_class)
	// -------------------------------------------------------------------------

	function initClassMediaPickers() {
		if ( typeof wp === 'undefined' || ! wp.media ) {
			return;
		}

		// Single-image pickers (Featured + Flyer).
		var singlePickers = document.querySelectorAll( '.gg-booking-media-picker' );
		Array.prototype.forEach.call( singlePickers, function ( wrapper ) {
			var hiddenInput = wrapper.querySelector( 'input[type="hidden"]' );
			var preview     = wrapper.querySelector( '.gg-booking-media-picker__preview' );
			var setBtn      = wrapper.querySelector( '.gg-booking-media-picker__set' );
			var removeBtn   = wrapper.querySelector( '.gg-booking-media-picker__remove' );

			if ( ! hiddenInput || ! preview || ! setBtn ) {
				return;
			}

			var originalSetText = setBtn.textContent;

			setBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				var frame = wp.media( {
					title: 'Select Image',
					button: { text: 'Use this image' },
					library: { type: 'image' },
					multiple: false,
				} );
				frame.on( 'select', function () {
					var attachment = frame.state().get( 'selection' ).first().toJSON();
					hiddenInput.value = attachment.id;
					var imgUrl = attachment.url;
					if ( attachment.sizes && attachment.sizes.medium ) {
						imgUrl = attachment.sizes.medium.url;
					}
					preview.innerHTML = '';
					var img = document.createElement( 'img' );
					img.src = imgUrl;
					img.alt = '';
					preview.appendChild( img );
					// Switch button label to 'Replace …' once we have an image.
					if ( originalSetText.indexOf( 'Replace' ) === -1 ) {
						setBtn.textContent = originalSetText
							.replace( /^Set\s+/i, 'Replace ' )
							.replace( /\bSet\b/i, 'Replace' );
					}
					if ( removeBtn ) {
						removeBtn.style.display = '';
					}
				} );
				frame.open();
			} );

			if ( removeBtn ) {
				removeBtn.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					hiddenInput.value = '0';
					preview.innerHTML = '';
					setBtn.textContent = originalSetText
						.replace( /^Replace\s+/i, 'Set ' )
						.replace( /\bReplace\b/i, 'Set' );
					removeBtn.style.display = 'none';
				} );
			}
		} );

		// Multi-image gallery (Alt Images).
		var galleries = document.querySelectorAll( '.gg-booking-media-gallery' );
		Array.prototype.forEach.call( galleries, function ( wrapper ) {
			var hiddenInput = wrapper.querySelector( 'input[type="hidden"]' );
			var list        = wrapper.querySelector( '.gg-booking-media-gallery__list' );
			var addBtn      = wrapper.querySelector( '.gg-booking-media-gallery__add' );
			var max         = parseInt( wrapper.getAttribute( 'data-max' ) || '12', 10 );

			if ( ! hiddenInput || ! list || ! addBtn ) {
				return;
			}

			function syncHidden() {
				var items = list.querySelectorAll( '.gg-booking-media-gallery__item' );
				var ids   = Array.prototype.map.call( items, function ( item ) {
					return item.getAttribute( 'data-id' );
				} );
				hiddenInput.value = ids.join( ',' );
			}

			function buildItem( attData ) {
				var li = document.createElement( 'li' );
				li.className = 'gg-booking-media-gallery__item';
				li.setAttribute( 'data-id', String( attData.id ) );

				var img = document.createElement( 'img' );
				img.src = ( attData.sizes && attData.sizes.thumbnail )
					? attData.sizes.thumbnail.url
					: attData.url;
				img.alt = '';
				li.appendChild( img );

				var removeBtn = document.createElement( 'button' );
				removeBtn.type = 'button';
				removeBtn.className = 'gg-booking-media-gallery__remove';
				removeBtn.setAttribute( 'aria-label', 'Remove image' );
				removeBtn.innerHTML = '&times;';
				li.appendChild( removeBtn );

				return li;
			}

			addBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();

				// Pre-collect existing IDs so we can pre-select them in the frame.
				var existing = Array.prototype.map.call(
					list.querySelectorAll( '.gg-booking-media-gallery__item' ),
					function ( item ) {
						return parseInt( item.getAttribute( 'data-id' ), 10 );
					}
				);

				var frame = wp.media( {
					title: 'Select Images for Gallery',
					button: { text: 'Use these images' },
					library: { type: 'image' },
					multiple: 'add',
				} );

				frame.on( 'open', function () {
					var selection = frame.state().get( 'selection' );
					existing.forEach( function ( id ) {
						if ( ! id ) {
							return;
						}
						var att = wp.media.attachment( id );
						att.fetch();
						selection.add( att );
					} );
				} );

				frame.on( 'select', function () {
					var selection = frame.state().get( 'selection' );
					list.innerHTML = '';
					selection.each( function ( attachment ) {
						if ( list.children.length >= max ) {
							return;
						}
						list.appendChild( buildItem( attachment.toJSON() ) );
					} );
					syncHidden();
				} );

				frame.open();
			} );

			// Remove single item via × button (delegated).
			list.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest && e.target.closest( '.gg-booking-media-gallery__remove' );
				if ( ! btn ) {
					return;
				}
				e.preventDefault();
				var item = btn.closest( '.gg-booking-media-gallery__item' );
				if ( item && item.parentNode ) {
					item.parentNode.removeChild( item );
					syncHidden();
				}
			} );

			// Sortable for drag-to-reorder.
			if ( window.jQuery && typeof window.jQuery.fn.sortable === 'function' ) {
				window.jQuery( list ).sortable( {
					items: '.gg-booking-media-gallery__item',
					cursor: 'move',
					forcePlaceholderSize: true,
					placeholder: 'gg-booking-media-gallery__placeholder',
					tolerance: 'pointer',
					update: syncHidden,
				} );
			}
		} );
	}

	// -------------------------------------------------------------------------
	// Room cascade — filter Room dropdowns by selected Location
	// -------------------------------------------------------------------------
	// Selectors:
	//   .gg-booking-room-cascade-trigger  — the Location <select> driving the cascade.
	//     Each trigger declares data-room-target="<name>" naming the Room
	//     <select> it controls (the Room <select>'s `name` attribute, since
	//     schedule-block names like gg_class_schedule_blocks[3][room_id]
	//     contain bracket characters that would need escaping in a CSS
	//     attribute selector).
	//   .gg-booking-room-cascade-target   — the Room <select>. Its <option> tags carry
	//     data-location-id="N" so we can hide options whose location doesn't
	//     match the chosen Location.
	//
	// Behaviour: on Location change, hide non-matching room <option>s. If the
	// currently-selected Room belongs to a different Location, reset the Room
	// <select> to its first option ("No room assigned" / "Use class default").

	function applyRoomCascade( triggerEl ) {
		var targetName = triggerEl.getAttribute( 'data-room-target' );
		if ( ! targetName ) {
			return;
		}
		// getElementsByName tolerates names containing brackets; querySelector
		// would need attribute escaping.
		var targets = document.getElementsByName( targetName );
		if ( ! targets || ! targets.length ) {
			return;
		}
		var targetEl  = targets[ 0 ];
		var locId     = String( triggerEl.value || '0' );
		var resetWhen = false;

		Array.prototype.forEach.call( targetEl.options, function ( opt ) {
			var optLoc = opt.getAttribute( 'data-location-id' );
			// data-location-id="0" is the sentinel "No room / Use class
			// default" entry — always visible.
			if ( '0' === optLoc || null === optLoc ) {
				opt.hidden  = false;
				opt.disabled = false;
				return;
			}
			var matches = ( optLoc === locId );
			opt.hidden   = ! matches;
			opt.disabled = ! matches;

			if ( opt.selected && ! matches ) {
				resetWhen = true;
			}
		} );

		if ( resetWhen ) {
			targetEl.value = '0';
		}
	}

	function initRoomCascade() {
		var triggers = document.querySelectorAll( 'select.gg-booking-room-cascade-trigger' );
		Array.prototype.forEach.call( triggers, function ( triggerEl ) {
			// Initial pass to hide mismatched rooms even before the user
			// touches the dropdown.
			applyRoomCascade( triggerEl );

			triggerEl.addEventListener( 'change', function () {
				applyRoomCascade( triggerEl );
			} );
		} );
	}

	// Re-run cascade on any newly-cloned schedule block. The repeater code
	// in initMetaBoxHandlers() can call this after appending a fresh block
	// row so the new Location dropdown's listener is wired and the initial
	// hide-mismatched pass runs once.
	window.ggInitRoomCascadeOn = window.gatherGroveBooking.admin.initRoomCascadeOn = function ( containerEl ) {
		if ( ! containerEl ) {
			return;
		}
		var triggers = containerEl.querySelectorAll( 'select.gg-booking-room-cascade-trigger' );
		Array.prototype.forEach.call( triggers, function ( triggerEl ) {
			applyRoomCascade( triggerEl );
			triggerEl.addEventListener( 'change', function () {
				applyRoomCascade( triggerEl );
			} );
		} );
	};

	// -------------------------------------------------------------------------
	// Quick-Add Modal — inline creation from ClassMetaBox dropdowns
	// -------------------------------------------------------------------------

	function initQuickAddModal() {
		var modal = document.getElementById( 'gg-booking-quick-add-modal' );
		if ( ! modal ) {
			return;
		}

		var ggQuickAddFields = {
			instructor: [
				{ name: 'name', label: 'Name', type: 'text', required: true },
				{
					name: 'email',
					label: 'Email',
					type: 'email',
					required: false,
					help: 'Optional. Provide it now to auto-create a login account and send a welcome email — leave blank for a placeholder instructor (you can add a login later from the instructor\'s profile).',
				},
			],
			location: [
				{ name: 'name', label: 'Location Name', type: 'text', required: true },
				{ name: 'city', label: 'City', type: 'text', required: false },
			],
			room: [
				{
					name: 'name',
					label: 'Room Name',
					type: 'text',
					required: true,
					help: 'The room will be created inside the Location currently selected on this form.',
				},
			],
			class_type: [
				{ name: 'name', label: 'Type Name', type: 'text', required: true },
			],
			class_category: [
				{ name: 'name', label: 'Category Name', type: 'text', required: true },
			],
			class_level: [
				{ name: 'name', label: 'Level Name', type: 'text', required: true },
			],
		};

		var ggQuickAddTitles = {
			instructor:     'Add New Instructor',
			location:       'Add New Location',
			room:           'Add New Room',
			class_type:     'Add New Class Type',
			class_category: 'Add New Class Category',
			class_level:    'Add New Class Level',
		};

		var currentTarget         = '';
		var currentType           = '';
		var currentNonce          = '';
		var currentLocationId     = 0;     // Populated for type='room' from data-location-source.
		var currentLocationSource = '';    // ID of the parent Location <select>, for cascade re-runs.

		var titleEl   = document.getElementById( 'gg-booking-quick-add-title' );
		var fieldsEl  = document.getElementById( 'gg-booking-quick-add-fields' );
		var errorEl   = document.getElementById( 'gg-booking-quick-add-error' );
		var saveBtn   = document.getElementById( 'gg-booking-quick-add-save' );
		var dismissBtn = document.getElementById( 'gg-booking-quick-add-dismiss' );

		// Live-disable the "+ Add New Room" trigger until its parent Location
		// select has a real value. Rooms require a location (rule 122) — we
		// resolve the parent at click time, but signalling the requirement
		// visually saves the studio a round trip through the error.
		function syncRoomTriggerState( trigger ) {
			var sourceId = trigger.getAttribute( 'data-location-source' );
			if ( ! sourceId ) {
				return;
			}
			var sourceEl = document.getElementById( sourceId );
			if ( ! sourceEl ) {
				return;
			}
			var hasLoc = parseInt( sourceEl.value, 10 ) > 0;
			trigger.classList.toggle( 'gg-booking-quick-add-trigger--disabled', ! hasLoc );
			trigger.setAttribute( 'aria-disabled', hasLoc ? 'false' : 'true' );
			trigger.title = hasLoc ? '' : 'Pick a Location first.';
		}

		document.querySelectorAll( '.gg-booking-quick-add-trigger[data-location-source]' ).forEach( function ( trigger ) {
			var sourceId = trigger.getAttribute( 'data-location-source' );
			var sourceEl = sourceId ? document.getElementById( sourceId ) : null;
			if ( sourceEl ) {
				syncRoomTriggerState( trigger );
				sourceEl.addEventListener( 'change', function () {
					syncRoomTriggerState( trigger );
				} );
			}
		} );

		// Open modal.
		document.querySelectorAll( '.gg-booking-quick-add-trigger' ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( e ) {
				e.preventDefault();

				// Block click when live-disabled (no parent Location chosen).
				if ( this.classList.contains( 'gg-booking-quick-add-trigger--disabled' ) ) {
					return;
				}

				currentType   = this.dataset.type;
				currentTarget = this.dataset.target;
				currentNonce  = this.dataset.nonce;

				// For type='room': read the parent Location <select> at click
				// time and stash both the id (for POST) and the select's DOM
				// id (so we can re-run the cascade after a successful insert).
				currentLocationId     = 0;
				currentLocationSource = this.dataset.locationSource || '';
				if ( currentLocationSource ) {
					var sourceEl = document.getElementById( currentLocationSource );
					if ( sourceEl ) {
						currentLocationId = parseInt( sourceEl.value, 10 ) || 0;
					}
				}

				titleEl.textContent = ggQuickAddTitles[ currentType ] || 'Add New';
				errorEl.style.display = 'none';
				errorEl.textContent   = '';

				// Build fields HTML.
				var html = '';
				var fieldDefs = ggQuickAddFields[ currentType ] || [];
				fieldDefs.forEach( function ( field ) {
					html += '<p>';
					html += '<label><strong>' + field.label + ( field.required ? ' *' : '' ) + '</strong><br>';
					html += '<input type="' + field.type + '" name="gg_quick_' + field.name + '" class="large-text gg-booking-quick-add-input"' + ( field.required ? ' required' : '' ) + '></label>';
					if ( field.help ) {
						html += '<span class="description gg-booking-quick-add-help">'
							+ field.help.replace( /</g, '&lt;' ) + '</span>';
					}
					html += '</p>';
				} );
				fieldsEl.innerHTML = html;

				modal.style.display = 'flex';

				// Focus first input.
				var first = fieldsEl.querySelector( 'input' );
				if ( first ) {
					first.focus();
				}
			} );
		} );

		// Dismiss.
		if ( dismissBtn ) {
			dismissBtn.addEventListener( 'click', function () {
				modal.style.display = 'none';
			} );
		}
		var quickAddX = document.getElementById( 'gg-booking-quick-add-x' );
		if ( quickAddX ) {
			quickAddX.addEventListener( 'click', function () {
				modal.style.display = 'none';
			} );
		}

		// Close on overlay click.
		modal.addEventListener( 'click', function ( e ) {
			if ( e.target === modal || e.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				modal.style.display = 'none';
			}
		} );

		// Close on Escape key.
		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && 'none' !== modal.style.display ) {
				modal.style.display = 'none';
			}
		} );

		// Save.
		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', function () {
				var data = {
					action: 'gather_grove_quick_add',
					type:   currentType,
					nonce:  currentNonce,
				};

				// Rooms get a location_id from the parent form's Location
				// select (resolved at trigger-click time). Empty/0 falls
				// through to the server's "Please pick a Location first" error.
				if ( 'room' === currentType ) {
					data.location_id = currentLocationId;
				}

				var inputs = fieldsEl.querySelectorAll( 'input' );
				var valid  = true;

				inputs.forEach( function ( input ) {
					var key = input.name.replace( 'gg_quick_', '' );
					data[ key ] = input.value.trim();
					if ( input.required && ! input.value.trim() ) {
						valid = false;
					}
				} );

				if ( ! valid ) {
					errorEl.textContent   = 'Please fill in all required fields.';
					errorEl.style.display = 'block';
					return;
				}

				saveBtn.textContent = 'Saving...';
				saveBtn.disabled    = true;

				fetch( gatherGroveAdmin.ajaxUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams( data ),
					credentials: 'same-origin',
				} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					if ( res.success ) {
						// Add new option to the target dropdown and select it.
						var select = document.getElementById( currentTarget );
						if ( select ) {
							var option = document.createElement( 'option' );
							option.value    = res.data.id;
							option.text     = res.data.name;
							option.selected = true;

							// Rooms carry data-location-id so the
							// ClassMetaBox Location→Room cascade can keep
							// the option visible after insert. Stamp the
							// attribute even on dropdowns that don't
							// cascade today (ServiceMetaBox) — it's
							// inert there.
							if ( 'room' === currentType && res.data.location_id ) {
								option.setAttribute(
									'data-location-id',
									String( res.data.location_id )
								);
							}

							select.appendChild( option );

							// Re-run the cascade if this dropdown is a
							// cascade target. Without this, the freshly
							// appended option would be filtered out
							// because the cascade's hide-mismatched pass
							// only runs on Location changes.
							if ( 'room' === currentType && currentLocationSource ) {
								var sourceEl = document.getElementById( currentLocationSource );
								if ( sourceEl && 'function' === typeof applyRoomCascade ) {
									applyRoomCascade( sourceEl );
									// Cascade may reset the select to "0"
									// if the new option's location mismatches
									// the source. Reselect explicitly.
									select.value = String( res.data.id );
								}
							}
						}

						modal.style.display = 'none';
						saveBtn.textContent = 'Save & Select';
						saveBtn.disabled    = false;

						showNotice( res.data.message, false );
					} else {
						errorEl.textContent   = res.data.message || 'Something went wrong.';
						errorEl.style.display = 'block';
						saveBtn.textContent   = 'Save & Select';
						saveBtn.disabled      = false;
					}
				} )
				.catch( function ( err ) {
					errorEl.textContent   = 'Request failed.';
					errorEl.style.display = 'block';
					saveBtn.textContent   = 'Save & Select';
					saveBtn.disabled      = false;
					console.error( err );
				} );
			} );
		}
	}
}() );

/* -----------------------------------------------------------------------
 * Message Participants modal
 * --------------------------------------------------------------------- */
( function () {
	'use strict';

	var modal     = document.getElementById( 'gg-booking-message-modal' );
	var closeBtn  = document.getElementById( 'gg-booking-message-modal-close' );
	var cancelBtn = document.getElementById( 'gg-booking-message-cancel-btn' );
	var sendBtn   = document.getElementById( 'gg-booking-message-send-btn' );
	var feedback  = document.getElementById( 'gg-booking-message-feedback' );
	var info      = document.getElementById( 'gg-booking-message-modal-info' );

	if ( ! modal ) {
		return;
	}

	var currentSessionId = null;
	var currentNonce     = null;

	function showFeedback( text, isError ) {
		if ( ! feedback ) {
			return;
		}
		feedback.textContent   = text;
		feedback.style.color   = isError ? '#991b1b' : '#166534';
		feedback.style.display = '';
	}

	function closeModal() {
		modal.style.display = 'none';
		currentSessionId = null;
		currentNonce     = null;
	}

	/**
	 * Opens the Message Participants modal.
	 *
	 * Exposed on window so the Sessions list "Choose action…" <select>
	 * can trigger the modal directly — the standalone row-action link
	 * has been retired in favor of the unified action dropdown.
	 *
	 * @param {Object} opts
	 * @param {string} opts.sessionId
	 * @param {string} opts.nonce
	 * @param {string} [opts.sessionName]
	 * @param {string} [opts.confirmed]
	 */
	function openMessageModal( opts ) {
		opts = opts || {};

		currentSessionId = opts.sessionId || null;
		currentNonce     = opts.nonce || null;
		var name         = opts.sessionName || '';
		var confirmed    = opts.confirmed || '0';

		var subjectEl = document.getElementById( 'gg-booking-msg-subject' );
		if ( subjectEl ) {
			subjectEl.value = name ? 'Update regarding: ' + name : '';
		}

		var bodyEl = document.getElementById( 'gg-booking-msg-body' );
		if ( bodyEl ) {
			bodyEl.value = '';
		}

		var copyEl = document.getElementById( 'gg-booking-msg-copy' );
		if ( copyEl ) {
			copyEl.checked = false;
		}

		if ( info ) {
			info.textContent = 'Sending to ' + confirmed + ' confirmed participant(s)'
				+ ( name ? ' of ' + name : '' ) + '.';
		}

		if ( feedback ) {
			feedback.style.display = 'none';
			feedback.textContent   = '';
		}

		if ( sendBtn ) {
			sendBtn.disabled    = false;
			sendBtn.textContent = 'Send Message';
		}

		modal.style.display = '';
	}

	window.gatherGroveBooking.admin.openMessageModal = openMessageModal;
	window.ggOpenMessageModal = window.gatherGroveBooking.admin.openMessageModal; // alias

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.gg-booking-message-participants-btn' );
		if ( ! btn ) {
			return;
		}
		e.preventDefault();
		openMessageModal( {
			sessionId:   btn.dataset.sessionId || '',
			nonce:       btn.dataset.nonce || '',
			sessionName: btn.dataset.sessionName || '',
			confirmed:   btn.dataset.confirmed || '0',
		} );
	} );

	if ( closeBtn ) {
		closeBtn.addEventListener( 'click', closeModal );
	}
	if ( cancelBtn ) {
		cancelBtn.addEventListener( 'click', closeModal );
	}

	// Close on overlay click.
	modal.addEventListener( 'click', function ( e ) {
		if ( e.target === modal || e.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
			closeModal();
		}
	} );

	if ( sendBtn ) {
		sendBtn.addEventListener( 'click', function () {
			var subjectEl = document.getElementById( 'gg-booking-msg-subject' );
			var bodyEl    = document.getElementById( 'gg-booking-msg-body' );
			var copyEl    = document.getElementById( 'gg-booking-msg-copy' );

			var subject  = subjectEl ? subjectEl.value : '';
			var message  = bodyEl ? bodyEl.value : '';
			var sendCopy = copyEl && copyEl.checked ? '1' : '';

			if ( ! subject.trim() || ! message.trim() ) {
				showFeedback( 'Subject and message are required.', true );
				return;
			}

			sendBtn.disabled    = true;
			sendBtn.textContent = 'Sending...';

			var formData = new FormData();
			formData.append( 'action', 'gather_grove_message_participants' );
			formData.append( 'nonce', currentNonce );
			formData.append( 'session_id', currentSessionId );
			formData.append( 'subject', subject );
			formData.append( 'message', message );
			formData.append( 'send_copy', sendCopy );

			fetch( window.ajaxurl, {
				method: 'POST',
				body:   formData,
			} )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( data ) {
					if ( data && data.success ) {
						showFeedback( data.data.message, false );
						sendBtn.textContent = 'Sent!';
						setTimeout( closeModal, 2000 );
					} else {
						var msg = ( data && data.data && data.data.message ) || 'Failed to send.';
						showFeedback( msg, true );
						sendBtn.disabled    = false;
						sendBtn.textContent = 'Send Message';
					}
				} )
				.catch( function () {
					showFeedback( 'Something went wrong.', true );
					sendBtn.disabled    = false;
					sendBtn.textContent = 'Send Message';
				} );
		} );
	}

}() );

/* =========================================================================
 * Documents Tab (client detail page)
 * ========================================================================= */
( function () {
	'use strict';

	var tab = document.getElementById( 'gg-booking-documents-tab' );
	if ( ! tab ) return;

	var clientId = tab.dataset.clientId;
	var nonce    = tab.dataset.nonce;
	var ajaxUrl  = ( typeof gatherGroveAdmin !== 'undefined' ) ? gatherGroveAdmin.ajaxUrl : '';

	/**
	 * POST to admin-ajax.php and return parsed JSON promise.
	 */
	function postAjax( action, params ) {
		var body = new URLSearchParams( Object.assign( { action: action }, params ) );
		return fetch( ajaxUrl, {
			method:      'POST',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body:        body.toString(),
			credentials: 'same-origin',
		} ).then( function ( r ) { return r.json(); } );
	}

	// ── File upload ──────────────────────────────────────────────────────────
	var uploadBtn      = document.getElementById( 'gg-booking-upload-doc-btn' );
	var fileInput      = document.getElementById( 'gg-booking-doc-file' );
	var labelInput     = document.getElementById( 'gg-booking-doc-label' );
	var uploadFeedback = document.getElementById( 'gg-booking-upload-feedback' );
	var docsTable      = document.getElementById( 'gg-booking-docs-table' );
	var docsTbody      = document.getElementById( 'gg-booking-docs-tbody' );
	var docsEmpty      = document.getElementById( 'gg-booking-docs-empty' );

	function showUploadFeedback( msg, isError ) {
		uploadFeedback.textContent   = msg;
		uploadFeedback.style.color   = isError ? '#b91c1c' : '#166534';
		uploadFeedback.style.display = 'inline';
		window.setTimeout( function () {
			uploadFeedback.style.display = 'none';
		}, 4000 );
	}

	if ( uploadBtn ) {
		uploadBtn.addEventListener( 'click', function () {
			if ( ! fileInput || ! fileInput.files.length ) {
				showUploadFeedback( 'Please select a file.', true );
				return;
			}

			var fd = new FormData();
			fd.append( 'action',    'gather_grove_upload_client_document' );
			fd.append( 'nonce',     nonce );
			fd.append( 'client_id', clientId );
			fd.append( 'label',     labelInput ? labelInput.value.trim() : '' );
			fd.append( 'document',  fileInput.files[0] );

			uploadBtn.disabled    = true;
			uploadBtn.textContent = 'Uploading…';

			fetch( ajaxUrl, {
				method:      'POST',
				credentials: 'same-origin',
				body:        fd,
			} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				uploadBtn.disabled    = false;
				uploadBtn.textContent = 'Upload File';

				if ( ! res || ! res.success ) {
					showUploadFeedback( ( res && res.data && res.data.message ) || 'Upload failed.', true );
					return;
				}

				showUploadFeedback( res.data.message || 'Uploaded.', false );
				fileInput.value = '';
				if ( labelInput ) labelInput.value = '';

				window.location.reload();
			} )
			.catch( function () {
				uploadBtn.disabled    = false;
				uploadBtn.textContent = 'Upload File';
				showUploadFeedback( 'Connection error. Please try again.', true );
			} );
		} );
	}

	// ── Delete document ──────────────────────────────────────────────────────
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.gg-booking-delete-doc' );
		if ( ! btn ) return;
		e.preventDefault();

		if ( ! window.confirm( 'Delete this file? This cannot be undone.' ) ) return;

		var docId = btn.dataset.id;

		postAjax( 'gather_grove_delete_client_document', {
			nonce:       nonce,
			document_id: docId,
		} ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				alert( ( res && res.data && res.data.message ) || 'Delete failed.' );
				return;
			}
			var row = document.getElementById( 'gg-booking-doc-row-' + docId );
			if ( row ) row.remove();

			if ( docsTbody && docsTbody.querySelectorAll( 'tr' ).length === 0 ) {
				if ( docsTable ) docsTable.style.display = 'none';
				if ( docsEmpty ) docsEmpty.style.display = '';
			}
		} ).catch( function () {
			alert( 'Connection error. Please try again.' );
		} );
	} );

	// ── Manual waiver sign modal ────────────────────────────────────────────
	var modalOverlay   = document.getElementById( 'gg-booking-manual-sign-modal' );
	var manualTrigger  = document.getElementById( 'gg-booking-manual-sign-trigger' );
	var manualConfirm  = document.getElementById( 'gg-booking-manual-sign-confirm' );
	var manualCancel   = document.getElementById( 'gg-booking-manual-sign-cancel' );
	var manualSelect   = document.getElementById( 'gg-booking-manual-waiver-select' );
	var manualFeedback = document.getElementById( 'gg-booking-manual-sign-feedback' );

	function closeManualModal() {
		if ( modalOverlay ) modalOverlay.style.display = 'none';
		if ( manualSelect ) manualSelect.value = '0';
		if ( manualFeedback ) {
			manualFeedback.style.display = 'none';
			manualFeedback.textContent   = '';
		}
	}

	if ( manualTrigger ) {
		manualTrigger.addEventListener( 'click', function () {
			if ( modalOverlay ) modalOverlay.style.display = 'flex';
		} );
	}

	if ( manualCancel ) {
		manualCancel.addEventListener( 'click', closeManualModal );
	}
	var manualX = document.getElementById( 'gg-booking-manual-sign-x' );
	if ( manualX ) {
		manualX.addEventListener( 'click', closeManualModal );
	}

	if ( modalOverlay ) {
		modalOverlay.addEventListener( 'click', function ( e ) {
			if ( e.target === modalOverlay || e.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) closeManualModal();
		} );
	}

	if ( manualConfirm ) {
		manualConfirm.addEventListener( 'click', function () {
			var waiverId = manualSelect ? manualSelect.value : '0';
			if ( '0' === waiverId ) {
				manualFeedback.textContent   = 'Please select a waiver.';
				manualFeedback.style.color   = '#b91c1c';
				manualFeedback.style.display = 'block';
				return;
			}

			manualConfirm.disabled    = true;
			manualConfirm.textContent = 'Recording…';

			postAjax( 'gather_grove_manual_waiver_sign', {
				nonce:     nonce,
				client_id: clientId,
				waiver_id: waiverId,
			} ).then( function ( res ) {
				manualConfirm.disabled    = false;
				manualConfirm.textContent = 'Record Signature';

				if ( ! res || ! res.success ) {
					var msg = ( res && res.data && res.data.message )
						? res.data.message
						: 'Failed to record signature.';
					manualFeedback.textContent   = msg;
					manualFeedback.style.color   = '#b91c1c';
					manualFeedback.style.display = 'block';
					return;
				}

				closeManualModal();
				window.location.reload();
			} ).catch( function () {
				manualConfirm.disabled    = false;
				manualConfirm.textContent = 'Record Signature';
				manualFeedback.textContent   = 'Request failed. Please try again.';
				manualFeedback.style.color   = '#b91c1c';
				manualFeedback.style.display = 'block';
			} );
		} );
	}
}() );

/* =========================================================================
 * Stripe Webhook Auto-Connect (Settings → Payments tab)
 * ========================================================================= */
( function () {
	'use strict';

	var btn = document.getElementById( 'gg-booking-stripe-connect-webhook-btn' );
	if ( ! btn ) return;

	var feedback = document.getElementById( 'gg-booking-stripe-webhook-connect-feedback' );

	btn.addEventListener( 'click', function () {
		var nonce = btn.dataset.nonce;

		btn.disabled    = true;
		btn.textContent = 'Connecting...';
		if ( feedback ) {
			feedback.style.display = 'none';
			feedback.textContent   = '';
		}

		var formData = new FormData();
		formData.append( 'action', 'gather_grove_stripe_connect_webhook' );
		formData.append( 'nonce',  nonce );

		fetch( window.ajaxurl, {
			method:      'POST',
			body:        formData,
			credentials: 'same-origin',
		} )
		.then( function ( r ) { return r.json(); } )
		.then( function ( data ) {
			btn.disabled = false;

			if ( data.success ) {
				var msg = ( data.data && data.data.message ) || 'Connected.';
				btn.textContent = data.data && data.data.already_exists
					? 'Already Connected'
					: 'Connected \u2713';

				if ( data.data && data.data.webhook_url ) {
					btn.dataset.webhookUrl = data.data.webhook_url;
				}

				if ( feedback ) {
					feedback.textContent   = msg;
					feedback.style.color   = '#166534';
					feedback.style.display = '';
				}

				// If truly newly connected, reload after 2s so the
				// webhook secret field and status indicator refresh.
				if ( ! ( data.data && data.data.already_exists ) ) {
					window.setTimeout( function () {
						window.location.reload();
					}, 2000 );
				}
			} else {
				btn.textContent = 'Connect Webhook Automatically';

				var errMsg  = ( data.data && data.data.message ) || 'Connection failed. Check your Stripe keys.';
				var errCode = ( data.data && data.data.code )    || '';

				if ( feedback ) {
					feedback.textContent   = errMsg;
					feedback.style.color   = '#991b1b';
					feedback.style.display = 'inline';
				}

				// For the HTTPS requirement error, also inject a more prominent
				// notice directly below the button wrap so it cannot be missed.
				if ( 'requires_https' === errCode ) {
					var existingNotice = document.getElementById( 'gg-booking-stripe-https-notice' );
					if ( ! existingNotice ) {
						var notice = document.createElement( 'div' );
						notice.id  = 'gg-booking-stripe-https-notice';
						notice.style.cssText = [
							'margin-top:12px',
							'padding:10px 14px',
							'background:#fef2f2',
							'border:1px solid #fecaca',
							'border-radius:4px',
							'font-size:13px',
							'color:#991b1b',
							'max-width:600px',
							'line-height:1.5',
						].join( ';' );
						notice.innerHTML = '<strong>HTTPS required for live mode.</strong> '
							+ 'Your site must be served over HTTPS before Stripe can deliver '
							+ 'live webhook events. Options:'
							+ '<ul style="margin:8px 0 0 16px;padding:0;">'
							+ '<li>Switch to <strong>test mode keys</strong> (sk_test_ / pk_test_) '
							+ 'while developing — auto-connect will work and Stripe CLI can '
							+ 'forward events locally.</li>'
							+ '<li>Deploy to your HTTPS production/staging domain, then '
							+ 'run auto-connect there.</li>'
							+ '</ul>';
						var wrap = document.getElementById( 'gg-booking-stripe-webhook-connect-wrap' );
						if ( wrap ) {
							wrap.insertAdjacentElement( 'afterend', notice );
						}
					}
				}

				console.error( 'GG Stripe Connect error:', data );
			}
		} )
		.catch( function () {
			btn.disabled    = false;
			btn.textContent = 'Connect Webhook Automatically';
			if ( feedback ) {
				feedback.textContent   = 'Something went wrong. Please try again.';
				feedback.style.color   = '#991b1b';
				feedback.style.display = '';
			}
		} );
	} );
}() );

/* =========================================================================
 * Stripe Settings — Save-first nudge + webhook URL on connect success
 * ========================================================================= */
( function () {
	'use strict';

	// ── Save-first nudge ─────────────────────────────────────────────────
	var nudge    = document.getElementById( 'gg-booking-stripe-save-nudge' );
	var pubKeyEl = document.getElementById( 'gg_stripe_publishable_key' );
	var secretEl = document.getElementById( 'gg_stripe_secret_key' );

	function showNudge() {
		if ( nudge ) {
			nudge.style.display = 'block';
		}
	}

	if ( pubKeyEl ) {
		pubKeyEl.addEventListener( 'input', showNudge );
	}
	if ( secretEl ) {
		secretEl.addEventListener( 'input', showNudge );
	}

	// ── Connect button — show webhook URL on success ──────────────────────
	var connectFeedback = document.getElementById( 'gg-booking-stripe-webhook-connect-feedback' );

	if ( connectFeedback ) {
		var observer = new MutationObserver( function () {
			if (
				connectFeedback.style.color === 'rgb(22, 101, 52)'
				&& ! document.getElementById( 'gg-booking-webhook-url-display' )
			) {
				var btn        = document.getElementById( 'gg-booking-stripe-connect-webhook-btn' );
				var webhookUrl = btn ? btn.dataset.webhookUrl : '';

				if ( webhookUrl ) {
					var urlDisplay = document.createElement( 'div' );
					urlDisplay.id  = 'gg-booking-webhook-url-display';
					urlDisplay.style.cssText = 'margin-top:8px;font-size:12px;color:#475569;';
					urlDisplay.innerHTML = 'Endpoint: <code style="font-size:11px;word-break:break-all;">'
						+ webhookUrl + '</code>';
					connectFeedback.insertAdjacentElement( 'afterend', urlDisplay );
				}
			}
		} );

		observer.observe( connectFeedback, {
			attributes:    true,
			characterData: true,
			childList:     true,
		} );
	}
}() );

/* =========================================================================
 * Add Client modal (Clients list page)
 * ========================================================================= */
( function () {
	'use strict';

	var modal      = document.getElementById( 'gg-booking-add-client-modal' );
	var openBtn    = document.getElementById( 'gg-booking-add-client-btn' );
	var confirmBtn = document.getElementById( 'gg-booking-add-client-confirm' );
	var dismissBtn = document.getElementById( 'gg-booking-add-client-dismiss' );
	var errorEl    = document.getElementById( 'gg-booking-add-client-error' );

	if ( ! modal || ! openBtn ) {
		return;
	}

	// Local helpers — IIFE scope isolation requires duplication from the main IIFE.
	function ajaxPost( action, data ) {
		var body = new URLSearchParams( Object.assign( { action: action }, data ) );
		return fetch( gatherGroveAdmin.ajaxUrl, {
			method:      'POST',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body:        body.toString(),
			credentials: 'same-origin',
		} ).then( function ( response ) { return response.json(); } );
	}

	function setButtonState( btn, processing, originalText ) {
		btn.disabled    = processing;
		btn.textContent = processing ? gatherGroveAdmin.i18n.processing : originalText;
	}

	function showNotice( message, isError ) {
		var existing = document.querySelector( '.gg-booking-ajax-notice' );
		if ( existing ) { existing.remove(); }
		var notice = document.createElement( 'div' );
		notice.className = 'notice ' + ( isError ? 'notice-error' : 'notice-success' ) + ' is-dismissible gg-booking-ajax-notice';
		notice.innerHTML = '<p>' + message + '</p>';
		var h1 = document.querySelector( '.wrap h1' );
		if ( h1 ) { h1.insertAdjacentElement( 'afterend', notice ); }
		window.setTimeout( function () { notice.remove(); }, 4000 );
	}

	function openModal() {
		// Clear previous values.
		modal.querySelectorAll( 'input' ).forEach( function ( el ) { el.value = ''; } );
		errorEl.style.display = 'none';
		errorEl.textContent   = '';
		modal.style.display   = 'flex';
		var first = modal.querySelector( 'input[name="first_name"]' );
		if ( first ) { first.focus(); }
	}

	function closeModal() {
		modal.style.display = 'none';
	}

	openBtn.addEventListener( 'click', function ( e ) {
		e.preventDefault();
		openModal();
	} );

	if ( dismissBtn ) {
		dismissBtn.addEventListener( 'click', closeModal );
	}

	modal.addEventListener( 'click', function ( e ) {
		if ( e.target === modal ) { closeModal(); }
	} );

	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key && 'none' !== modal.style.display ) { closeModal(); }
	} );

	if ( confirmBtn ) {
		confirmBtn.addEventListener( 'click', function () {
			var firstName = modal.querySelector( 'input[name="first_name"]' ).value.trim();
			var lastName  = modal.querySelector( 'input[name="last_name"]' ).value.trim();
			var email     = modal.querySelector( 'input[name="email"]' ).value.trim();
			var phone     = modal.querySelector( 'input[name="phone"]' ).value.trim();
			var nonce     = openBtn.dataset.nonce || '';

			if ( ! firstName || ! lastName || ! email ) {
				errorEl.textContent   = 'First name, last name, and email are required.';
				errorEl.style.display = 'block';
				return;
			}

			var originalText = confirmBtn.textContent;
			setButtonState( confirmBtn, true, originalText );
			errorEl.style.display = 'none';

			// Collect studio-defined custom-field values (v0.7.68 /
			// rule 133). Each input's `name` attribute is already in the
			// `custom_fields[slug]` shape PHP expects, so we just copy
			// non-empty values onto the payload object.
			var customPayload = {};
			modal.querySelectorAll( '.gg-booking-cf-input' ).forEach( function ( el ) {
				var name = el.getAttribute( 'name' );
				if ( ! name ) { return; }
				if ( 'checkbox' === el.type ) {
					if ( el.checked ) { customPayload[ name ] = '1'; }
					return;
				}
				var val = ( el.value || '' ).trim();
				if ( '' !== val ) { customPayload[ name ] = val; }
			} );

			ajaxPost( 'gather_grove_admin_add_client', Object.assign( {
				nonce:      nonce,
				first_name: firstName,
				last_name:  lastName,
				email:      email,
				phone:      phone,
			}, customPayload ) ).then( function ( response ) {
				setButtonState( confirmBtn, false, originalText );
				if ( response.success ) {
					closeModal();
					if ( response.data.redirect_url ) {
						window.location.href = response.data.redirect_url;
					} else {
						showNotice( response.data.message, false );
						window.setTimeout( function () { window.location.reload(); }, 1500 );
					}
				} else {
					errorEl.textContent   = ( response.data && response.data.message ) ? response.data.message : gatherGroveAdmin.i18n.error;
					errorEl.style.display = 'block';
				}
			} ).catch( function () {
				setButtonState( confirmBtn, false, originalText );
				errorEl.textContent   = gatherGroveAdmin.i18n.error;
				errorEl.style.display = 'block';
			} );
		} );
	}
}() );

/* =========================================================================
 * Delete Client modal (Clients list page)
 * ========================================================================= */
( function () {
	'use strict';

	var modal      = document.getElementById( 'gg-booking-delete-client-modal' );
	var nameEl     = document.getElementById( 'gg-booking-delete-client-name' );
	var confirmBtn = document.getElementById( 'gg-booking-delete-client-confirm' );
	var dismissBtn = document.getElementById( 'gg-booking-delete-client-dismiss' );

	if ( ! modal ) {
		return;
	}

	// Local helpers — IIFE scope isolation requires duplication from the main IIFE.
	function ajaxPost( action, data ) {
		var body = new URLSearchParams( Object.assign( { action: action }, data ) );
		return fetch( gatherGroveAdmin.ajaxUrl, {
			method:      'POST',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body:        body.toString(),
			credentials: 'same-origin',
		} ).then( function ( response ) { return response.json(); } );
	}

	function setButtonState( btn, processing, originalText ) {
		btn.disabled    = processing;
		btn.textContent = processing ? gatherGroveAdmin.i18n.processing : originalText;
	}

	function showNotice( message, isError ) {
		var existing = document.querySelector( '.gg-booking-ajax-notice' );
		if ( existing ) { existing.remove(); }
		var notice = document.createElement( 'div' );
		notice.className = 'notice ' + ( isError ? 'notice-error' : 'notice-success' ) + ' is-dismissible gg-booking-ajax-notice';
		notice.innerHTML = '<p>' + message + '</p>';
		var h1 = document.querySelector( '.wrap h1' );
		if ( h1 ) { h1.insertAdjacentElement( 'afterend', notice ); }
		window.setTimeout( function () { notice.remove(); }, 4000 );
	}

	var currentUserId = 0;
	var currentNonce  = '';

	function closeModal() {
		modal.style.display = 'none';
		currentUserId = 0;
		currentNonce  = '';
	}

	// Delegated — handles dynamically inserted rows if table ever refreshes.
	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( '.gg-booking-delete-client-link' );
		if ( ! link ) { return; }
		e.preventDefault();

		currentUserId = link.dataset.userId || 0;
		currentNonce  = link.dataset.nonce  || '';

		if ( nameEl ) { nameEl.textContent = link.dataset.name || 'this client'; }
		modal.style.display = 'flex';
	} );

	if ( dismissBtn ) {
		dismissBtn.addEventListener( 'click', closeModal );
	}

	modal.addEventListener( 'click', function ( e ) {
		if ( e.target === modal ) { closeModal(); }
	} );

	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key && 'none' !== modal.style.display ) { closeModal(); }
	} );

	if ( confirmBtn ) {
		confirmBtn.addEventListener( 'click', function () {
			if ( ! currentUserId ) { return; }

			var originalText = confirmBtn.textContent;
			setButtonState( confirmBtn, true, originalText );

			ajaxPost( 'gather_grove_admin_delete_client', {
				nonce:   currentNonce,
				user_id: currentUserId,
			} ).then( function ( response ) {
				setButtonState( confirmBtn, false, originalText );
				closeModal();

				if ( response.success ) {
					showNotice( response.data.message, false );
					window.setTimeout( function () { window.location.reload(); }, 1500 );
				} else {
					var msg = ( response.data && response.data.message ) ? response.data.message : gatherGroveAdmin.i18n.error;
					showNotice( msg, true );
				}
			} ).catch( function () {
				setButtonState( confirmBtn, false, originalText );
				closeModal();
				showNotice( gatherGroveAdmin.i18n.error, true );
			} );
		} );
	}
}() );

// =============================================================================
// Cancel Enrollment modal (Enrollments admin page)
// Self-contained IIFE per rule 81 — own helpers, no dependency on the
// outer-IIFE's scope. Posts to /enrollments/{id}/cancel via fetch.
// =============================================================================
( function () {
	'use strict';

	function ajaxPost( url, payload, nonce ) {
		return fetch( url, {
			method:  'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce':   nonce,
			},
			credentials: 'same-origin',
			body:        JSON.stringify( payload || {} ),
		} ).then( function ( res ) {
			return res.json().then( function ( body ) {
				return { ok: res.ok, status: res.status, body: body };
			} );
		} );
	}

	function setButtonState( btn, busy ) {
		if ( ! btn ) { return; }
		btn.disabled = !! busy;
		btn.classList.toggle( 'is-busy', !! busy );
	}

	function showFeedback( el, msg, isError ) {
		if ( ! el ) { return; }
		el.className   = 'gg-booking-cancel-enrollment-feedback' + ( isError ? ' is-error' : ' is-success' );
		el.textContent = msg;
	}

	function clearFeedback( el ) {
		if ( ! el ) { return; }
		el.className   = 'gg-booking-cancel-enrollment-feedback';
		el.textContent = '';
	}

	function init() {
		var modal = document.getElementById( 'gg-booking-cancel-enrollment-modal' );
		if ( ! modal ) {
			return;
		}

		var restUrlBase   = modal.getAttribute( 'data-rest-url' )  || '';
		var nonce         = modal.getAttribute( 'data-nonce' )     || '';
		var refundInput   = modal.querySelector( '#gg-booking-cancel-enrollment-refund' );
		var reasonInput   = modal.querySelector( '#gg-booking-cancel-enrollment-reason' );
		var feedback      = modal.querySelector( '#gg-booking-cancel-enrollment-feedback' );
		var confirmBtn    = modal.querySelector( '#gg-booking-cancel-enrollment-confirm' );
		var closeBtn      = modal.querySelector( '#gg-booking-cancel-enrollment-close' );
		var currentEnrollmentId = 0;

		// Wire row buttons.
		document.querySelectorAll( '.gg-booking-cancel-enrollment-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				currentEnrollmentId = parseInt( btn.getAttribute( 'data-enrollment-id' ) || '0', 10 );
				if ( ! currentEnrollmentId ) { return; }

				// Default refund pre-fill = full purchase price. Admin can lower
				// it to honour prorated/none policies, or zero it out.
				var price = parseFloat( btn.getAttribute( 'data-purchase-price' ) || '0' );
				if ( refundInput ) { refundInput.value = price.toFixed( 2 ); }
				if ( reasonInput ) { reasonInput.value = ''; }
				clearFeedback( feedback );

				modal.style.display = 'flex';
			} );
		} );

		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', function () {
				modal.style.display = 'none';
			} );
		}
		var xBtn = modal.querySelector( '#gg-booking-cancel-enrollment-x' );
		if ( xBtn ) {
			xBtn.addEventListener( 'click', function () {
				modal.style.display = 'none';
			} );
		}

		modal.addEventListener( 'click', function ( e ) {
			if ( e.target === modal || e.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				modal.style.display = 'none';
			}
		} );

		if ( confirmBtn ) {
			confirmBtn.addEventListener( 'click', function () {
				if ( ! currentEnrollmentId ) { return; }

				var refund = refundInput ? parseFloat( refundInput.value || '0' ) : 0;
				if ( isNaN( refund ) || refund < 0 ) { refund = 0; }

				setButtonState( confirmBtn, true );
				clearFeedback( feedback );

				ajaxPost(
					restUrlBase + currentEnrollmentId + '/cancel',
					{
						refund_amount_override: refund,
						reason: reasonInput ? reasonInput.value : '',
					},
					nonce
				).then( function ( result ) {
					setButtonState( confirmBtn, false );
					if ( ! result.ok ) {
						showFeedback(
							feedback,
							( result.body && result.body.message ) || 'Cancellation failed.',
							true
						);
						return;
					}
					var msg = 'Enrollment cancelled. ' +
						( result.body.bookings_cancelled || 0 ) + ' future session(s) cancelled.';
					if ( result.body.refund_failed ) {
						msg += ' Refund failed — please refund manually in Stripe.';
					}
					showFeedback( feedback, msg, false );
					setTimeout( function () { window.location.reload(); }, 1200 );
				} ).catch( function () {
					setButtonState( confirmBtn, false );
					showFeedback( feedback, 'Network error. Please try again.', true );
				} );
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Approve / Reject enrollment (Enrollments admin page, rule 125)
// =============================================================================
( function () {
	'use strict';

	function ajaxPost( url, payload, nonce ) {
		return fetch( url, {
			method:  'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce':   nonce,
			},
			credentials: 'same-origin',
			body:        JSON.stringify( payload || {} ),
		} ).then( function ( res ) {
			return res.json().then( function ( body ) {
				return { ok: res.ok, status: res.status, body: body };
			} );
		} );
	}

	function setButtonState( btn, busy ) {
		if ( ! btn ) { return; }
		btn.disabled = !! busy;
		btn.classList.toggle( 'is-busy', !! busy );
	}

	function showFeedback( el, msg, isError ) {
		if ( ! el ) { return; }
		el.className   = 'gg-booking-cancel-enrollment-feedback' + ( isError ? ' is-error' : ' is-success' );
		el.textContent = msg;
	}

	function init() {
		var modal = document.getElementById( 'gg-booking-reject-enrollment-modal' );
		if ( ! modal ) {
			return;
		}

		var restUrlBase = modal.getAttribute( 'data-rest-url' ) || '';
		var nonce       = modal.getAttribute( 'data-nonce' )    || '';
		var reasonInput = modal.querySelector( '#gg-booking-reject-enrollment-reason' );
		var feedback    = modal.querySelector( '#gg-booking-reject-enrollment-feedback' );
		var confirmBtn  = modal.querySelector( '#gg-booking-reject-enrollment-confirm' );
		var currentEnrollmentId = 0;

		// Approve — one click, no modal (mirrors the Bookings-page bulk
		// approve: low-risk, easily undone by cancelling afterwards).
		document.querySelectorAll( '.gg-booking-approve-enrollment-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				var id = parseInt( btn.getAttribute( 'data-enrollment-id' ) || '0', 10 );
				if ( ! id ) { return; }

				setButtonState( btn, true );
				ajaxPost( restUrlBase + id + '/approve', {}, nonce ).then( function ( result ) {
					if ( ! result.ok || ( result.body && result.body.status === 'error' ) ) {
						setButtonState( btn, false );
						window.alert( ( result.body && result.body.message ) || 'Approval failed.' );
						return;
					}
					window.location.reload();
				} ).catch( function () {
					setButtonState( btn, false );
					window.alert( 'Network error. Please try again.' );
				} );
			} );
		} );

		// Reject — modal with optional reason; full refund is automatic.
		document.querySelectorAll( '.gg-booking-reject-enrollment-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				currentEnrollmentId = parseInt( btn.getAttribute( 'data-enrollment-id' ) || '0', 10 );
				if ( ! currentEnrollmentId ) { return; }

				if ( reasonInput ) { reasonInput.value = ''; }
				if ( feedback ) {
					feedback.className   = 'gg-booking-cancel-enrollment-feedback';
					feedback.textContent = '';
				}
				modal.style.display = 'flex';
			} );
		} );

		[ '#gg-booking-reject-enrollment-close', '#gg-booking-reject-enrollment-x' ].forEach( function ( sel ) {
			var el = modal.querySelector( sel );
			if ( el ) {
				el.addEventListener( 'click', function () {
					modal.style.display = 'none';
				} );
			}
		} );

		modal.addEventListener( 'click', function ( e ) {
			if ( e.target === modal || e.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				modal.style.display = 'none';
			}
		} );

		if ( confirmBtn ) {
			confirmBtn.addEventListener( 'click', function () {
				if ( ! currentEnrollmentId ) { return; }

				setButtonState( confirmBtn, true );

				ajaxPost(
					restUrlBase + currentEnrollmentId + '/reject',
					{ reason: reasonInput ? reasonInput.value : '' },
					nonce
				).then( function ( result ) {
					setButtonState( confirmBtn, false );
					if ( ! result.ok || ( result.body && result.body.status === 'error' ) ) {
						showFeedback(
							feedback,
							( result.body && result.body.message ) || 'Rejection failed.',
							true
						);
						return;
					}
					showFeedback( feedback, 'Enrollment rejected. The client has been notified and refunded.', false );
					setTimeout( function () { window.location.reload(); }, 1200 );
				} ).catch( function () {
					setButtonState( confirmBtn, false );
					showFeedback( feedback, 'Network error. Please try again.', true );
				} );
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Add Comp Enrollment modal (Enrollments admin page)
// Self-contained IIFE per rule 81 — own helpers, no dependency on the
// outer-IIFE's scope. Posts form-encoded to admin-ajax (gather_grove_comp_enrollment*).
// =============================================================================
( function () {
	'use strict';

	function ajaxPost( url, action, nonce, fields ) {
		var params = new URLSearchParams();
		params.append( 'action', action );
		params.append( 'nonce', nonce );
		Object.keys( fields || {} ).forEach( function ( k ) {
			params.append( k, fields[ k ] );
		} );
		return fetch( url, {
			method:      'POST',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
			credentials: 'same-origin',
			body:        params.toString(),
		} ).then( function ( res ) {
			return res.json().then( function ( body ) {
				return { ok: res.ok, status: res.status, body: body };
			} );
		} );
	}

	function setButtonState( btn, busy ) {
		if ( ! btn ) { return; }
		btn.disabled = !! busy;
		btn.classList.toggle( 'is-busy', !! busy );
	}

	function showFeedback( el, msg, isError ) {
		if ( ! el ) { return; }
		el.className   = 'gg-booking-cancel-enrollment-feedback' + ( isError ? ' is-error' : ' is-success' );
		el.textContent = msg;
	}

	function clearFeedback( el ) {
		if ( ! el ) { return; }
		el.className   = 'gg-booking-cancel-enrollment-feedback';
		el.textContent = '';
	}

	function debounce( fn, wait ) {
		var t;
		return function () {
			var ctx = this, args = arguments;
			clearTimeout( t );
			t = setTimeout( function () { fn.apply( ctx, args ); }, wait );
		};
	}

	function init() {
		var modal = document.getElementById( 'gg-comp-enrollment-modal' );
		var openBtn = document.getElementById( 'gg-comp-enrollment-open' );
		if ( ! modal || ! openBtn ) {
			return;
		}

		var ajaxurl = modal.getAttribute( 'data-ajaxurl' ) || '';
		var nonce   = modal.getAttribute( 'data-nonce' )   || '';

		var clientSearch  = modal.querySelector( '#gg-comp-enrollment-client-search' );
		var clientResults = modal.querySelector( '#gg-comp-enrollment-client-results' );
		var clientIdInput = modal.querySelector( '#gg-comp-enrollment-client-id' );
		var clientChosen  = modal.querySelector( '#gg-comp-enrollment-client-chosen' );
		var classSelect   = modal.querySelector( '#gg-comp-enrollment-class' );
		var classHint     = modal.querySelector( '#gg-comp-enrollment-class-hint' );
		var notesInput    = modal.querySelector( '#gg-comp-enrollment-notes' );
		var sendInput     = modal.querySelector( '#gg-comp-enrollment-send-confirmation' );
		var feedback      = modal.querySelector( '#gg-comp-enrollment-feedback' );
		var confirmBtn    = modal.querySelector( '#gg-comp-enrollment-confirm' );
		var closeBtn      = modal.querySelector( '#gg-comp-enrollment-close' );
		var xBtn          = modal.querySelector( '#gg-comp-enrollment-x' );

		var classesLoaded = false;

		function close() { modal.style.display = 'none'; }

		function resetForm() {
			if ( clientSearch )  { clientSearch.value = ''; }
			if ( clientResults ) { clientResults.style.display = 'none'; clientResults.innerHTML = ''; }
			if ( clientIdInput ) { clientIdInput.value = '0'; }
			if ( clientChosen )  { clientChosen.style.display = 'none'; clientChosen.textContent = ''; }
			if ( notesInput )    { notesInput.value = ''; }
			if ( sendInput )     { sendInput.checked = false; }
			if ( classHint )     { classHint.textContent = ''; }
			if ( classSelect )   { classSelect.value = '0'; }
			clearFeedback( feedback );
		}

		function loadClasses() {
			if ( classesLoaded || ! classSelect ) { return; }
			ajaxPost( ajaxurl, 'gather_grove_comp_enrollment_classes', nonce, {} ).then( function ( result ) {
				if ( ! result.ok || ! result.body || ! result.body.success ) {
					classSelect.innerHTML = '<option value="0">' +
						( ( result.body && result.body.data && result.body.data.message ) || 'Could not load courses.' ) + '</option>';
					return;
				}
				var classes = ( result.body.data && result.body.data.classes ) || [];
				classesLoaded = true;
				if ( ! classes.length ) {
					classSelect.innerHTML = '<option value="0">No enrollment courses found.</option>';
					return;
				}
				var html = '<option value="0">— Select a course —</option>';
				classes.forEach( function ( c ) {
					html += '<option value="' + c.id + '" data-upcoming="' + c.upcoming_sessions + '">' +
						c.title + ' (' + c.upcoming_sessions + ' upcoming)</option>';
				} );
				classSelect.innerHTML = html;
			} ).catch( function () {
				classSelect.innerHTML = '<option value="0">Network error loading courses.</option>';
			} );
		}

		openBtn.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			resetForm();
			loadClasses();
			modal.style.display = 'flex';
		} );

		if ( closeBtn ) { closeBtn.addEventListener( 'click', close ); }
		if ( xBtn )     { xBtn.addEventListener( 'click', close ); }
		modal.addEventListener( 'click', function ( e ) {
			if ( e.target === modal || e.target.classList.contains( 'gg-booking-admin-modal__overlay' ) ) {
				close();
			}
		} );

		// Client search-as-you-type.
		if ( clientSearch ) {
			clientSearch.addEventListener( 'input', debounce( function () {
				var term = clientSearch.value.trim();
				if ( clientIdInput ) { clientIdInput.value = '0'; }
				if ( clientChosen )  { clientChosen.style.display = 'none'; }
				if ( term.length < 2 ) {
					if ( clientResults ) { clientResults.style.display = 'none'; clientResults.innerHTML = ''; }
					return;
				}
				ajaxPost( ajaxurl, 'gather_grove_comp_enrollment_clients', nonce, { term: term } ).then( function ( result ) {
					if ( ! clientResults ) { return; }
					var results = ( result.body && result.body.data && result.body.data.results ) || [];
					if ( ! results.length ) {
						clientResults.innerHTML = '<div class="gg-comp-enrollment-result is-empty">No matches.</div>';
						clientResults.style.display = 'block';
						return;
					}
					clientResults.innerHTML = '';
					results.forEach( function ( u ) {
						var label = u.name +
							( u.email ? ' (' + u.email + ')' : ( u.is_dependent ? ' — dependent' : '' ) );
						var row = document.createElement( 'div' );
						row.className = 'gg-comp-enrollment-result';
						row.setAttribute( 'data-id', u.id );
						row.textContent = label;
						row.addEventListener( 'click', function () {
							if ( clientIdInput ) { clientIdInput.value = u.id; }
							if ( clientSearch )  { clientSearch.value = u.name; }
							if ( clientChosen )  {
								clientChosen.textContent = 'Selected: ' + label;
								clientChosen.style.display = 'block';
							}
							clientResults.style.display = 'none';
							clientResults.innerHTML = '';
						} );
						clientResults.appendChild( row );
					} );
					clientResults.style.display = 'block';
				} );
			}, 300 ) );
		}

		// Course selection → show how many sessions will be booked.
		if ( classSelect ) {
			classSelect.addEventListener( 'change', function () {
				if ( ! classHint ) { return; }
				var opt = classSelect.options[ classSelect.selectedIndex ];
				var upcoming = opt ? parseInt( opt.getAttribute( 'data-upcoming' ) || '0', 10 ) : 0;
				if ( ! classSelect.value || classSelect.value === '0' ) {
					classHint.textContent = '';
				} else if ( upcoming === 0 ) {
					classHint.textContent = 'No upcoming sessions — nothing to enroll into.';
				} else {
					classHint.textContent = upcoming + ' upcoming session(s) will be booked at no charge.';
				}
			} );
		}

		if ( confirmBtn ) {
			confirmBtn.addEventListener( 'click', function () {
				var clientId = clientIdInput ? parseInt( clientIdInput.value || '0', 10 ) : 0;
				var classId  = classSelect ? parseInt( classSelect.value || '0', 10 ) : 0;

				if ( ! clientId ) {
					showFeedback( feedback, 'Please choose a client.', true );
					return;
				}
				if ( ! classId ) {
					showFeedback( feedback, 'Please choose an enrollment course.', true );
					return;
				}

				setButtonState( confirmBtn, true );
				clearFeedback( feedback );

				ajaxPost( ajaxurl, 'gather_grove_comp_enrollment', nonce, {
					client_id:         clientId,
					class_id:          classId,
					notes:             notesInput ? notesInput.value : '',
					send_confirmation: ( sendInput && sendInput.checked ) ? '1' : '0',
				} ).then( function ( result ) {
					setButtonState( confirmBtn, false );
					if ( ! result.ok || ! result.body || ! result.body.success ) {
						showFeedback(
							feedback,
							( result.body && result.body.data && result.body.data.message ) || 'Could not create the comp enrollment.',
							true
						);
						return;
					}
					showFeedback( feedback, result.body.data.message || 'Comp enrollment created.', false );
					setTimeout( function () { window.location.reload(); }, 1200 );
				} ).catch( function () {
					setButtonState( confirmBtn, false );
					showFeedback( feedback, 'Network error. Please try again.', true );
				} );
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

/* ============================================================================
 * Collapsible meta-section persistence (CPT edit screens)
 * ----------------------------------------------------------------------------
 * Persists open/closed state per-section in localStorage so studios who
 * collapse a section stay collapsed across page reloads. Keyed by the
 * post type + data-section attribute so different CPTs (ggrove_class /
 * ggrove_package / ggrove_instructor / etc.) keep independent state.
 * Self-contained IIFE — does not touch the main admin JS scope.
 * ========================================================================== */
( function () {
	'use strict';

	function init() {
		var sections = document.querySelectorAll( 'details.gg-booking-meta-section[data-section]' );
		if ( ! sections.length ) return;

		var bodyClass = document.body.className || '';
		var match     = bodyClass.match( /post-type-(\S+)/ );
		var postType  = match ? match[ 1 ] : 'default';

		sections.forEach( function ( details ) {
			var key      = 'gg-booking-section:' + postType + ':' + details.dataset.section;
			var saved    = null;
			try { saved = localStorage.getItem( key ); } catch ( e ) { /* private mode */ }

			// Only override the server-rendered default when we have an
			// explicit saved value — first-time visitors see the default
			// open state from PHP.
			if ( saved === 'closed' ) {
				details.open = false;
			} else if ( saved === 'open' ) {
				details.open = true;
			}

			details.addEventListener( 'toggle', function () {
				try {
					localStorage.setItem( key, details.open ? 'open' : 'closed' );
				} catch ( e ) { /* quota / private mode — silent */ }
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Adjust Balance modal (Clients detail page, Overview tab)
// Self-contained IIFE per rule 81. Built dynamically on first button
// click so the page render doesn't carry unused modal markup. Posts to
// admin-ajax.php with action=gather_grove_admin_credit_balance or _debit_balance.
// =============================================================================
( function () {
	'use strict';

	var modalEl   = null;
	var overlayEl = null;

	function init() {
		document.addEventListener( 'click', onTriggerClick );
	}

	function onTriggerClick( e ) {
		var btn = e.target && e.target.closest && e.target.closest( '.gg-booking-balance-adjust-btn' );
		if ( ! btn ) return;
		e.preventDefault();
		openModal( {
			clientId: btn.getAttribute( 'data-client-id' ) || '0',
			currency: btn.getAttribute( 'data-currency' ) || 'USD',
			balance:  btn.getAttribute( 'data-balance' )  || '0',
			nonce:    btn.getAttribute( 'data-nonce' )    || '',
		} );
	}

	function buildModal() {
		overlayEl = document.createElement( 'div' );
		overlayEl.className = 'gg-booking-admin-modal';
		overlayEl.style.display = 'none';

		var innerOverlay = document.createElement( 'div' );
		innerOverlay.className = 'gg-booking-admin-modal__overlay';

		modalEl = document.createElement( 'div' );
		modalEl.className = 'gg-booking-admin-modal__box';
		modalEl.setAttribute( 'role', 'dialog' );
		modalEl.setAttribute( 'aria-modal', 'true' );

		innerOverlay.appendChild( modalEl );
		overlayEl.appendChild( innerOverlay );

		document.body.appendChild( overlayEl );

		overlayEl.addEventListener( 'click', function ( e ) {
			if ( e.target === overlayEl || e.target === innerOverlay ) closeModal();
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && 'none' !== overlayEl.style.display ) closeModal();
		} );
	}

	function openModal( ctx ) {
		if ( ! overlayEl ) buildModal();

		var balanceFmt = parseFloat( ctx.balance ).toFixed( 2 );

		modalEl.innerHTML =
			'<div class="gg-booking-admin-modal__header">' +
				'<h2>Adjust Balance</h2>' +
				'<button type="button" class="gg-booking-admin-modal__close gg-booking-bal-x" aria-label="Close">&times;</button>' +
			'</div>' +
			'<div class="gg-booking-admin-modal__body">' +
				'<p class="gg-booking-muted gg-booking-modal__intro">' +
					'Current balance: <strong>' + escHtml( balanceFmt ) + ' ' + escHtml( ctx.currency ) + '</strong>' +
				'</p>' +
				'<div class="gg-booking-modal__direction">' +
					'<label class="gg-booking-modal__direction-option">' +
						'<input type="radio" name="gg-booking-bal-direction" value="credit" checked> ' +
						'<span class="gg-booking-modal__direction-credit">Credit (add to balance)</span>' +
					'</label>' +
					'<label class="gg-booking-modal__direction-option">' +
						'<input type="radio" name="gg-booking-bal-direction" value="debit"> ' +
						'<span class="gg-booking-modal__direction-debit">Debit (subtract from balance)</span>' +
					'</label>' +
				'</div>' +
				'<div class="gg-booking-modal-field">' +
					'<label for="gg-booking-bal-amount">Amount (' + escHtml( ctx.currency ) + ')</label>' +
					'<input type="number" id="gg-booking-bal-amount" min="0.01" step="0.01" class="large-text" autofocus placeholder="0.00">' +
				'</div>' +
				'<div class="gg-booking-modal-field">' +
					'<label for="gg-booking-bal-reason">Reason / Note</label>' +
					'<input type="text" id="gg-booking-bal-reason" maxlength="200" class="large-text" placeholder="e.g. Studio comp, refund credit, signup bonus">' +
				'</div>' +
				'<div class="gg-booking-modal-field gg-booking-quiet-field">' +
					'<label><input type="checkbox" id="gg-booking-bal-quiet" value="1"> ' +
						'Don\'t email the client <span class="gg-booking-muted">(a correction they don\'t need to hear about — nothing is sent to their email or their account)</span>' +
					'</label>' +
				'</div>' +
				'<div class="gg-booking-bal-msg gg-booking-modal-message" hidden></div>' +
			'</div>' +
			'<div class="gg-booking-admin-modal__footer">' +
				'<button type="button" class="button gg-booking-bal-cancel">Cancel</button>' +
				'<button type="button" class="button button-primary gg-booking-bal-submit">Save Adjustment</button>' +
			'</div>';

		overlayEl.style.display = 'flex';

		modalEl.querySelector( '.gg-booking-bal-cancel' ).addEventListener( 'click', closeModal );
		modalEl.querySelector( '.gg-booking-bal-x' ).addEventListener( 'click', closeModal );
		modalEl.querySelector( '.gg-booking-bal-submit' ).addEventListener( 'click', function () {
			submit( ctx );
		} );

		// Focus the amount input. setTimeout to give the modal a frame
		// to paint before stealing focus.
		setTimeout( function () {
			var amt = modalEl.querySelector( '#gg-booking-bal-amount' );
			if ( amt ) amt.focus();
		}, 30 );
	}

	function closeModal() {
		if ( overlayEl ) overlayEl.style.display = 'none';
	}

	function submit( ctx ) {
		var direction = (modalEl.querySelector( 'input[name="gg-booking-bal-direction"]:checked' ) || {}).value || 'credit';
		var amount    = parseFloat( (modalEl.querySelector( '#gg-booking-bal-amount' ) || {}).value || '0' );
		var reason    = ( (modalEl.querySelector( '#gg-booking-bal-reason' ) || {}).value || '' ).trim();
		var msgEl     = modalEl.querySelector( '.gg-booking-bal-msg' );
		var submitBtn = modalEl.querySelector( '.gg-booking-bal-submit' );

		if ( ! amount || amount <= 0 ) {
			showMsg( msgEl, 'Enter an amount greater than zero.', true );
			return;
		}

		var action = 'credit' === direction ? 'gather_grove_admin_credit_balance' : 'gather_grove_admin_debit_balance';

		submitBtn.disabled    = true;
		submitBtn.textContent = 'Saving…';

		var quietEl = modalEl.querySelector( '#gg-booking-bal-quiet' );
		var body = new URLSearchParams( {
			action:    action,
			nonce:     ctx.nonce,
			client_id: ctx.clientId,
			amount:    String( amount ),
			reason:    reason,
			quiet:     quietEl && quietEl.checked ? '1' : '0',
		} );

		fetch( ( window.gatherGroveAdmin && window.gatherGroveAdmin.ajaxUrl ) || ( window.ajaxurl || '/wp-admin/admin-ajax.php' ), {
			method:      'POST',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			credentials: 'same-origin',
			body:        body.toString(),
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					var msg = ( res && res.data && res.data.message ) || 'Could not adjust balance.';
					showMsg( msgEl, msg, true );
					submitBtn.disabled    = false;
					submitBtn.textContent = 'Save Adjustment';
					return;
				}
				var data = res.data || {};
				showMsg( msgEl, ( data.message || 'Balance updated.' ) + ' New balance: ' + ( data.balance_formatted || '' ), false );
				// Brief pause so the studio sees confirmation, then
				// reload so the Balance card + transactions list reflect
				// the new state. Stage 2.C onward can replace this with
				// a surgical DOM update if needed.
				setTimeout( function () { window.location.reload(); }, 900 );
			} )
			.catch( function () {
				showMsg( msgEl, 'Network error. Please try again.', true );
				submitBtn.disabled    = false;
				submitBtn.textContent = 'Save Adjustment';
			} );
	}

	function showMsg( el, message, isError ) {
		if ( ! el ) return;
		el.hidden      = false;
		// Preserve any existing CSS classes besides the variant modifier so
		// the message box's positional class survives the swap.
		var base       = el.className.replace( / gg-booking-modal-message(--\w+)?/g, '' );
		el.className   = base + ' gg-booking-modal-message gg-modal-message--' + ( isError ? 'error' : 'success' );
		el.textContent = message;
	}

	function escHtml( s ) {
		return String( s == null ? '' : s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Adjust Sessions modal (Clients detail page, Packages + Memberships tabs)
// Self-contained IIFE per rule 81. Built dynamically on first button click.
// Posts to admin-ajax.php with action=gather_grove_adjust_package_sessions.
// =============================================================================
( function () {
	'use strict';

	var modalEl   = null;
	var overlayEl = null;

	function init() {
		document.addEventListener( 'click', onTriggerClick );
	}

	function onTriggerClick( e ) {
		var btn = e.target && e.target.closest && e.target.closest( '.gg-booking-adjust-package-btn' );
		if ( ! btn ) return;
		e.preventDefault();
		openModal( {
			clientPackageId:   btn.getAttribute( 'data-client-package-id' ) || '0',
			packageName:       btn.getAttribute( 'data-package-name' )       || '',
			sessionsRemaining: btn.getAttribute( 'data-sessions-remaining' ) || '0',
			isMembership:      btn.getAttribute( 'data-is-membership' ) === '1',
			nonce:             btn.getAttribute( 'data-nonce' )             || '',
		} );
	}

	function buildModal() {
		overlayEl = document.createElement( 'div' );
		overlayEl.className = 'gg-booking-admin-modal';
		overlayEl.style.display = 'none';

		var innerOverlay = document.createElement( 'div' );
		innerOverlay.className = 'gg-booking-admin-modal__overlay';

		modalEl = document.createElement( 'div' );
		modalEl.className = 'gg-booking-admin-modal__box';
		modalEl.setAttribute( 'role', 'dialog' );
		modalEl.setAttribute( 'aria-modal', 'true' );

		innerOverlay.appendChild( modalEl );
		overlayEl.appendChild( innerOverlay );

		document.body.appendChild( overlayEl );

		overlayEl.addEventListener( 'click', function ( e ) {
			if ( e.target === overlayEl || e.target === innerOverlay ) closeModal();
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && 'none' !== overlayEl.style.display ) closeModal();
		} );
	}

	function openModal( ctx ) {
		if ( ! overlayEl ) buildModal();

		var remaining = parseInt( ctx.sessionsRemaining, 10 ) || 0;
		var noun      = ctx.isMembership ? 'Membership' : 'Package';

		modalEl.innerHTML =
			'<div class="gg-booking-admin-modal__header">' +
				'<h2>Adjust Sessions</h2>' +
				'<button type="button" class="gg-booking-admin-modal__close gg-booking-pkg-x" aria-label="Close">&times;</button>' +
			'</div>' +
			'<div class="gg-booking-admin-modal__body">' +
				'<p class="gg-booking-muted gg-booking-modal__intro">' +
					escHtml( noun ) + ': <strong>' + escHtml( ctx.packageName || '—' ) + '</strong><br>' +
					'Sessions remaining: <strong>' + remaining + '</strong>' +
				'</p>' +
				'<div class="gg-booking-modal__direction">' +
					'<label class="gg-booking-modal__direction-option">' +
						'<input type="radio" name="gg-booking-pkg-direction" value="add" checked> ' +
						'<span class="gg-booking-modal__direction-credit">Add sessions</span>' +
					'</label>' +
					'<label class="gg-booking-modal__direction-option">' +
						'<input type="radio" name="gg-booking-pkg-direction" value="subtract"> ' +
						'<span class="gg-booking-modal__direction-debit">Subtract sessions</span>' +
					'</label>' +
				'</div>' +
				'<div class="gg-booking-modal-field">' +
					'<label for="gg-booking-pkg-amount">Amount</label>' +
					'<input type="number" id="gg-booking-pkg-amount" min="1" max="999" step="1" class="large-text" autofocus placeholder="e.g. 3">' +
				'</div>' +
				'<div class="gg-booking-modal-field">' +
					'<label for="gg-booking-pkg-reason">Reason / Note (required)</label>' +
					'<input type="text" id="gg-booking-pkg-reason" maxlength="200" class="large-text" placeholder="e.g. Comp for missed class, signup bonus, data correction">' +
				'</div>' +
				'<div class="gg-booking-modal-field gg-booking-quiet-field">' +
					'<label><input type="checkbox" id="gg-booking-pkg-quiet" value="1"> ' +
						'Don\'t email the client <span class="gg-booking-muted">(a correction they don\'t need to hear about — nothing is sent to their email or their account)</span>' +
					'</label>' +
				'</div>' +
				'<div class="gg-booking-pkg-msg gg-booking-modal-message" hidden></div>' +
			'</div>' +
			'<div class="gg-booking-admin-modal__footer">' +
				'<button type="button" class="button gg-booking-pkg-cancel">Cancel</button>' +
				'<button type="button" class="button button-primary gg-booking-pkg-submit">Save Adjustment</button>' +
			'</div>';

		overlayEl.style.display = 'flex';

		modalEl.querySelector( '.gg-booking-pkg-cancel' ).addEventListener( 'click', closeModal );
		modalEl.querySelector( '.gg-booking-pkg-x' ).addEventListener( 'click', closeModal );
		modalEl.querySelector( '.gg-booking-pkg-submit' ).addEventListener( 'click', function () {
			submit( ctx );
		} );

		setTimeout( function () {
			var amt = modalEl.querySelector( '#gg-booking-pkg-amount' );
			if ( amt ) amt.focus();
		}, 30 );
	}

	function closeModal() {
		if ( overlayEl ) overlayEl.style.display = 'none';
	}

	function submit( ctx ) {
		var direction = (modalEl.querySelector( 'input[name="gg-booking-pkg-direction"]:checked' ) || {}).value || 'add';
		var amount    = parseInt( (modalEl.querySelector( '#gg-booking-pkg-amount' ) || {}).value || '0', 10 );
		var reason    = ( (modalEl.querySelector( '#gg-booking-pkg-reason' ) || {}).value || '' ).trim();
		var msgEl     = modalEl.querySelector( '.gg-booking-pkg-msg' );
		var submitBtn = modalEl.querySelector( '.gg-booking-pkg-submit' );

		if ( ! amount || amount <= 0 ) {
			showMsg( msgEl, 'Enter an amount greater than zero.', true );
			return;
		}
		if ( amount > 999 ) {
			showMsg( msgEl, 'Amount cannot exceed 999.', true );
			return;
		}
		if ( ! reason ) {
			showMsg( msgEl, 'A reason is required for session adjustments.', true );
			return;
		}

		var delta = 'add' === direction ? amount : -amount;

		submitBtn.disabled    = true;
		submitBtn.textContent = 'Saving…';

		var quietEl = modalEl.querySelector( '#gg-booking-pkg-quiet' );
		var body = new URLSearchParams( {
			action:             'gather_grove_adjust_package_sessions',
			nonce:              ctx.nonce,
			client_package_id:  ctx.clientPackageId,
			delta:              String( delta ),
			reason:             reason,
			quiet:              quietEl && quietEl.checked ? '1' : '0',
		} );

		fetch( ( window.gatherGroveAdmin && window.gatherGroveAdmin.ajaxUrl ) || ( window.ajaxurl || '/wp-admin/admin-ajax.php' ), {
			method:      'POST',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			credentials: 'same-origin',
			body:        body.toString(),
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					var msg = ( res && res.data && res.data.message ) || 'Could not adjust sessions.';
					showMsg( msgEl, msg, true );
					submitBtn.disabled    = false;
					submitBtn.textContent = 'Save Adjustment';
					return;
				}
				var data = res.data || {};
				showMsg( msgEl, data.message || 'Sessions updated.', false );
				setTimeout( function () { window.location.reload(); }, 900 );
			} )
			.catch( function () {
				showMsg( msgEl, 'Network error. Please try again.', true );
				submitBtn.disabled    = false;
				submitBtn.textContent = 'Save Adjustment';
			} );
	}

	function showMsg( el, message, isError ) {
		if ( ! el ) return;
		el.hidden      = false;
		// Preserve any existing CSS classes besides the variant modifier so
		// the message box's positional class survives the swap.
		var base       = el.className.replace( / gg-booking-modal-message(--\w+)?/g, '' );
		el.className   = base + ' gg-booking-modal-message gg-modal-message--' + ( isError ? 'error' : 'success' );
		el.textContent = message;
	}

	function escHtml( s ) {
		return String( s == null ? '' : s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Resend verification email (ClientsPage detail header, v0.7.64)
// Self-contained IIFE per rule 81 — own helpers. Posts to admin-ajax.php with
// a per-client nonce so a stale nonce can't trigger an email to the wrong
// account.
// =============================================================================
( function () {
	'use strict';

	function init() {
		document.body.addEventListener( 'click', function ( e ) {
			var btn = e.target && e.target.closest && e.target.closest( '.gg-booking-resend-verification' );
			if ( ! btn ) { return; }

			e.preventDefault();

			var clientId = btn.getAttribute( 'data-client-id' );
			var nonce    = btn.getAttribute( 'data-nonce' );

			if ( ! clientId || ! nonce ) { return; }

			btn.disabled    = true;
			var originalText = btn.textContent;
			btn.textContent  = 'Sending…';

			var body = new URLSearchParams();
			body.append( 'action',    'gather_grove_admin_resend_verification' );
			body.append( 'client_id', clientId );
			body.append( 'nonce',     nonce );

			fetch( ( window.ajaxurl || '/wp-admin/admin-ajax.php' ), {
				method:      'POST',
				credentials: 'same-origin',
				headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
				body:        body.toString(),
			} ).then( function ( res ) {
				return res.json().then( function ( payload ) {
					return { ok: res.ok, status: res.status, body: payload };
				} );
			} ).then( function ( result ) {
				var msg = ( result.body && result.body.data && result.body.data.message )
					? result.body.data.message
					: ( result.ok ? 'Verification email re-sent.' : 'Could not send verification email.' );
				window.alert( msg );
				btn.disabled    = false;
				btn.textContent = originalText;
			} ).catch( function () {
				window.alert( 'Network error. Please try again.' );
				btn.disabled    = false;
				btn.textContent = originalText;
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

/**
 * Offline payments (pwyw spec §14). Self-contained IIFE (rule 81) — backs
 * the "Record an offline payment" form on the client detail page. The
 * window.confirm() step is deliberate: an offline payment recorded twice
 * double-credits with no natural idempotency key, so the summary names the
 * amount AND any credit already waiting before anything is written.
 */
( function () {
	'use strict';

	function init() {
		document.body.addEventListener( 'click', function ( e ) {
			var btn = e.target && e.target.closest && e.target.closest( '.gg-booking-offline-record-btn' );
			if ( ! btn ) { return; }

			e.preventDefault();

			var clientId = btn.getAttribute( 'data-client-id' );
			var nonce    = btn.getAttribute( 'data-nonce' );
			if ( ! clientId || ! nonce ) { return; }

			var amountEl = document.getElementById( 'gg-booking-offline-amount' );
			var methodEl = document.getElementById( 'gg-booking-offline-method' );
			var dateEl   = document.getElementById( 'gg-booking-offline-received' );
			var noteEl   = document.getElementById( 'gg-booking-offline-note' );
			var stripeEl = document.getElementById( 'gg-booking-offline-credit-stripe' );

			var amount = amountEl ? parseFloat( amountEl.value ) : NaN;
			if ( isNaN( amount ) || amount <= 0 ) {
				window.alert( 'Enter the amount you actually received.' );
				return;
			}

			var existing = parseFloat( btn.getAttribute( 'data-credit' ) || '0' );
			var currency = btn.getAttribute( 'data-currency' ) || '';
			var summary  = 'Record ' + amount.toFixed( 2 ) + ' ' + currency + ' received offline?';
			if ( existing > 0 ) {
				summary += '\n\nThis member already has ' + existing.toFixed( 2 ) + ' ' + currency
					+ ' waiting on their next invoice — make sure this is not the same money twice.';
			}
			if ( ! window.confirm( summary ) ) { return; }

			btn.disabled     = true;
			var originalText = btn.textContent;
			btn.textContent  = 'Recording…';

			var body = new URLSearchParams();
			body.append( 'action',        'gather_grove_admin_record_offline_payment' );
			body.append( 'client_id',     clientId );
			body.append( 'nonce',         nonce );
			body.append( 'amount',        String( amount ) );
			body.append( 'method',        methodEl ? methodEl.value : '' );
			body.append( 'received_on',   dateEl ? dateEl.value : '' );
			body.append( 'note',          noteEl ? noteEl.value : '' );
			body.append( 'credit_stripe', ( stripeEl && ! stripeEl.checked ) ? '0' : '1' );

			fetch( ( window.ajaxurl || '/wp-admin/admin-ajax.php' ), {
				method:      'POST',
				credentials: 'same-origin',
				headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
				body:        body.toString(),
			} ).then( function ( res ) {
				return res.json().then( function ( payload ) {
					return { ok: res.ok, body: payload };
				} );
			} ).then( function ( result ) {
				var msg = ( result.body && result.body.data && result.body.data.message )
					? result.body.data.message
					: ( result.ok ? 'Recorded.' : 'Could not record the payment.' );
				window.alert( msg );
				if ( result.ok && result.body && result.body.success ) {
					window.location.reload();
				} else {
					btn.disabled    = false;
					btn.textContent = originalText;
				}
			} ).catch( function () {
				window.alert( 'Network error. Nothing was recorded — please try again.' );
				btn.disabled    = false;
				btn.textContent = originalText;
			} );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

/**
 * Demo Mode settings card (Phase 4b). Self-contained IIFE (rule 81) — defines
 * no shared helpers, reads only gatherGroveAdmin.ajaxUrl + gatherGroveAdmin.i18n. Backs the
 * "Purge demo data" button and the on-toggle-off purge prompt on
 * Settings → General → Demo Mode.
 */
( function () {
	'use strict';

	function init() {
		var i18n     = ( window.gatherGroveAdmin && gatherGroveAdmin.i18n ) || {};
		var ajaxUrl  = ( window.gatherGroveAdmin && gatherGroveAdmin.ajaxUrl ) || window.ajaxurl;
		var purgeBtn = document.getElementById( 'gg-booking-purge-demo' );
		var seedBtn  = document.getElementById( 'gg-booking-seed-demo' );
		var toggle   = document.getElementById( 'gg-booking-demo-mode-toggle' );

		if ( seedBtn ) {
			seedBtn.addEventListener( 'click', function () {
				// Reseeding wipes the current demo data first — confirm.
				if ( '1' === seedBtn.getAttribute( 'data-reseed' ) &&
					! window.confirm( i18n.demoReseedConfirm || 'Reseed the sample studio? This wipes the current demo data first.' ) ) {
					return;
				}
				var result = document.getElementById( 'gg-booking-seed-demo-result' );
				seedBtn.disabled = true;
				if ( result ) {
					result.textContent = i18n.demoSeeding || 'Building sample studio…';
				}

				fetch( ajaxUrl, {
					method:      'POST',
					credentials: 'same-origin',
					headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
					body:        'action=gather_grove_seed_demo_data&nonce=' + encodeURIComponent( seedBtn.getAttribute( 'data-nonce' ) || '' )
				} ).then( function ( r ) {
					return r.json();
				} ).then( function ( j ) {
					if ( j && j.success ) {
						if ( result ) {
							result.textContent = ( j.data && j.data.message ) || '';
						}
						// Reload so the inventory + Purge button reflect the new data.
						window.setTimeout( function () {
							window.location.reload();
						}, 1200 );
					} else {
						if ( result ) {
							result.textContent = ( j && j.data && j.data.message ) || i18n.demoSeedFailed || 'Seeding failed.';
						}
						seedBtn.disabled = false;
					}
				} ).catch( function () {
					if ( result ) {
						result.textContent = i18n.demoSeedFailed || 'Seeding failed.';
					}
					seedBtn.disabled = false;
				} );
			} );
		}

		if ( purgeBtn ) {
			purgeBtn.addEventListener( 'click', function () {
				if ( ! window.confirm( i18n.demoPurgeConfirm || 'Delete all demo data?' ) ) {
					return;
				}
				var result = document.getElementById( 'gg-booking-purge-demo-result' );
				purgeBtn.disabled = true;
				if ( result ) {
					result.textContent = i18n.demoPurging || 'Purging…';
				}

				fetch( ajaxUrl, {
					method:      'POST',
					credentials: 'same-origin',
					headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
					body:        'action=gather_grove_purge_demo_data&nonce=' + encodeURIComponent( purgeBtn.getAttribute( 'data-nonce' ) || '' )
				} ).then( function ( r ) {
					return r.json();
				} ).then( function ( j ) {
					if ( j && j.success ) {
						if ( result ) {
							result.textContent = ( j.data && j.data.message ) || '';
						}
						purgeBtn.style.display = 'none';
					} else {
						if ( result ) {
							result.textContent = ( j && j.data && j.data.message ) || i18n.demoPurgeFailed || 'Purge failed.';
						}
						purgeBtn.disabled = false;
					}
				} ).catch( function () {
					if ( result ) {
						result.textContent = i18n.demoPurgeFailed || 'Purge failed.';
					}
					purgeBtn.disabled = false;
				} );
			} );
		}

		// On-toggle-off purge confirmation. Only fires when the toggle started
		// checked (demo was on) AND demo data exists (the purge button renders
		// only then). Three outcomes via two confirms: Purge (default) / Keep /
		// Cancel-the-save.
		if ( toggle && purgeBtn && toggle.form ) {
			var startedChecked = toggle.checked;
			var flag           = document.getElementById( 'gg-booking-purge-demo-on-disable' );
			toggle.form.addEventListener( 'submit', function ( e ) {
				if ( ! startedChecked || toggle.checked || ! flag ) {
					return;
				}
				if ( window.confirm( i18n.demoDisablePurge || 'Delete demo data?' ) ) {
					flag.value = '1';
				} else if ( window.confirm( i18n.demoDisableKeep || 'Keep demo data?' ) ) {
					flag.value = '0';
				} else {
					e.preventDefault();
					toggle.checked = true;
				}
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

// =============================================================================
// Settings accordions (Phase 3d) — collapsible sections on the standard
// Settings tabs. Progressive enhancement over the WP Settings API: each
// section is an <h2> followed by its intro + .form-table as flat siblings;
// we wrap that run in a collapsible body and turn the <h2> into a toggle.
// No-JS → every section stays open. Collapse state persists per tab+section
// in localStorage. Self-contained IIFE (rule 81).
// =============================================================================
( function () {
	'use strict';

	function slug( text, fallbackIndex ) {
		var s = String( text || '' ).trim().toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-+|-+$/g, '' );
		return s || ( 's' + fallbackIndex );
	}

	function setState( head, body, open ) {
		if ( open ) {
			body.removeAttribute( 'hidden' );
			head.setAttribute( 'aria-expanded', 'true' );
		} else {
			body.setAttribute( 'hidden', '' );
			head.setAttribute( 'aria-expanded', 'false' );
		}
	}

	function init() {
		var form = document.querySelector( 'form.gg-settings-form' );
		if ( ! form ) { return; }

		var tab   = form.getAttribute( 'data-gg-settings-tab' ) || 'general';
		var heads = Array.prototype.slice.call( form.children ).filter( function ( el ) {
			return el.tagName === 'H2';
		} );
		if ( heads.length < 1 ) { return; }

		var sections = [];

		heads.forEach( function ( head, i ) {
			// Wrap everything between this <h2> and the next <h2> (or the
			// submit row) in a collapsible body.
			var body = document.createElement( 'div' );
			body.className = 'gg-settings-section__body';
			head.parentNode.insertBefore( body, head.nextSibling );

			var node = body.nextElementSibling;
			while ( node && node.tagName !== 'H2' && ! ( node.tagName === 'P' && node.classList.contains( 'submit' ) ) ) {
				var next = node.nextElementSibling;
				body.appendChild( node );
				node = next;
			}

			head.classList.add( 'gg-settings-section__head' );
			head.setAttribute( 'role', 'button' );
			head.setAttribute( 'tabindex', '0' );

			var key    = 'ggSettingsCollapsed:' + tab + ':' + slug( head.textContent, i );
			var stored = null;
			try { stored = window.localStorage.getItem( key ); } catch ( e ) {}
			// A section can opt into collapsed-by-default by emitting a hidden
			// .gg-settings-default-collapsed marker in its intro (used by the
			// Brand tab's optional "Booking-specific overrides"). A saved
			// preference always wins over the default.
			var defaultCollapsed = !! body.querySelector( '.gg-settings-default-collapsed' );
			var collapsed        = ( '1' === stored ) || ( null === stored && defaultCollapsed );
			setState( head, body, ! collapsed );

			function apply( open ) {
				setState( head, body, open );
				try { window.localStorage.setItem( key, open ? '0' : '1' ); } catch ( e ) {}
			}

			head.addEventListener( 'click', function () { apply( body.hasAttribute( 'hidden' ) ); } );
			head.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar' ) {
					e.preventDefault();
					apply( body.hasAttribute( 'hidden' ) );
				}
			} );

			sections.push( { apply: apply } );
		} );

		// Expand all / Collapse all — only meaningful with 2+ sections.
		if ( sections.length >= 2 ) {
			var labels = ( window.gatherGroveAdmin && window.gatherGroveAdmin.i18n ) || {};
			var bar = document.createElement( 'div' );
			bar.className = 'gg-settings-accordion-toolbar';

			var mkBtn = function ( text, open ) {
				var b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'gg-settings-accordion-toolbar__btn';
				b.textContent = text;
				b.addEventListener( 'click', function () {
					sections.forEach( function ( s ) { s.apply( open ); } );
				} );
				return b;
			};

			bar.appendChild( mkBtn( labels.expandAll || 'Expand all', true ) );
			bar.appendChild( document.createTextNode( ' · ' ) );
			bar.appendChild( mkBtn( labels.collapseAll || 'Collapse all', false ) );

			heads[0].parentNode.insertBefore( bar, heads[0] );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();

/* ---------------------------------------------------------------------------
 * Duplicate Class modal (InterArts feedback).
 *
 * Self-contained IIFE (rule 81): intercepts the "Duplicate" row action on the
 * Classes list and opens a small modal — editable title + opt-out toggles for
 * Schedule and Media. Everything else is copied server-side
 * (ClassDuplicateService). On confirm it POSTs to admin-ajax and redirects to
 * the new draft's editor. No external deps; uses the global `ajaxurl`.
 * ------------------------------------------------------------------------- */
( function () {
	'use strict';

	var overlay = null;

	function close() {
		if ( overlay && overlay.parentNode ) {
			overlay.parentNode.removeChild( overlay );
		}
		overlay = null;
		document.removeEventListener( 'keydown', onKeydown );
	}

	function onKeydown( e ) {
		if ( 'Escape' === e.key ) {
			close();
		}
	}

	function open( link ) {
		var sourceId = link.getAttribute( 'data-id' );
		var title    = link.getAttribute( 'data-title' ) || '';
		var nonce    = link.getAttribute( 'data-nonce' );
		if ( ! sourceId || ! nonce ) {
			return;
		}

		close();

		overlay = document.createElement( 'div' );
		overlay.className = 'gg-dup-overlay';
		overlay.addEventListener( 'click', function ( e ) {
			if ( e.target === overlay ) {
				close();
			}
		} );

		var modal = document.createElement( 'div' );
		modal.className = 'gg-dup-modal';
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );
		modal.setAttribute( 'aria-label', 'Duplicate class' );

		modal.innerHTML =
			'<h2 class="gg-dup-modal__title">Duplicate class</h2>' +
			'<label class="gg-dup-modal__label" for="gg-dup-title">New title</label>' +
			'<input type="text" id="gg-dup-title" class="gg-dup-modal__input widefat">' +
			'<p class="gg-dup-modal__note">Copies all settings, pricing, booking rules &amp; targeting by default. Creates a <strong>draft</strong> — review &amp; publish.</p>' +
			'<p class="gg-dup-modal__group-label">Also copy:</p>' +
			'<label class="gg-dup-modal__check"><input type="checkbox" id="gg-dup-schedule" checked> Schedule (days/times/blocks)</label>' +
			'<label class="gg-dup-modal__check"><input type="checkbox" id="gg-dup-media" checked> Images &amp; flyer</label>' +
			'<p class="gg-dup-modal__error" id="gg-dup-error" hidden></p>' +
			'<div class="gg-dup-modal__actions">' +
				'<button type="button" class="button gg-dup-cancel">Cancel</button>' +
				'<button type="button" class="button button-primary gg-dup-go">Duplicate</button>' +
			'</div>';

		overlay.appendChild( modal );
		document.body.appendChild( overlay );

		var input = modal.querySelector( '#gg-dup-title' );
		var errEl = modal.querySelector( '#gg-dup-error' );
		var goBtn = modal.querySelector( '.gg-dup-go' );
		input.value = title;

		modal.querySelector( '.gg-dup-cancel' ).addEventListener( 'click', close );
		document.addEventListener( 'keydown', onKeydown );
		input.focus();
		input.select();

		goBtn.addEventListener( 'click', function () {
			errEl.hidden = true;
			goBtn.disabled = true;
			goBtn.textContent = 'Duplicating…';

			var body = new FormData();
			body.append( 'action', 'gather_grove_duplicate_class' );
			body.append( 'source_id', sourceId );
			body.append( 'nonce', nonce );
			body.append( 'title', input.value );
			body.append( 'copy_schedule', modal.querySelector( '#gg-dup-schedule' ).checked ? '1' : '0' );
			body.append( 'copy_media', modal.querySelector( '#gg-dup-media' ).checked ? '1' : '0' );

			fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					if ( res && res.success && res.data && res.data.edit_url ) {
						window.location.href = res.data.edit_url;
						return;
					}
					var msg = ( res && res.data && res.data.message ) ? res.data.message : 'Could not duplicate the class.';
					errEl.textContent = msg;
					errEl.hidden = false;
					goBtn.disabled = false;
					goBtn.textContent = 'Duplicate';
				} )
				.catch( function () {
					errEl.textContent = 'Could not duplicate the class.';
					errEl.hidden = false;
					goBtn.disabled = false;
					goBtn.textContent = 'Duplicate';
				} );
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest ? e.target.closest( 'a.gg-duplicate-class' ) : null;
		if ( link ) {
			e.preventDefault();
			open( link );
		}
	} );
} )();

/* ---------------------------------------------------------------------------
 * Repeatable rows ( .gg-repeat ) — generic add/remove for the Instructor
 * metabox's Specialties + External Links (and any future repeatable field).
 * Self-contained IIFE (rule 81). Link rows re-index their [n][label|url] names
 * on every add/remove so PHP receives each {label,url} as one row.
 * ------------------------------------------------------------------------- */
( function () {
	'use strict';

	function reindexLinks( container ) {
		var rows = container.querySelectorAll( '.gg-repeat__row' );
		rows.forEach( function ( row, i ) {
			row.querySelectorAll( 'input[data-key]' ).forEach( function ( inp ) {
				inp.name = 'gg_instructor_links[' + i + '][' + inp.getAttribute( 'data-key' ) + ']';
			} );
		} );
	}

	function isLinks( container ) {
		return 'links' === container.getAttribute( 'data-gg-repeat' );
	}

	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.closest ) {
			return;
		}

		var addBtn = e.target.closest( '.gg-repeat__add' );
		if ( addBtn ) {
			e.preventDefault();
			var addContainer = addBtn.closest( '.gg-repeat' );
			var rowsWrap     = addContainer.querySelector( '.gg-repeat__rows' );
			var firstRow     = rowsWrap.querySelector( '.gg-repeat__row' );
			if ( ! firstRow ) {
				return;
			}
			var clone = firstRow.cloneNode( true );
			clone.querySelectorAll( 'input' ).forEach( function ( inp ) { inp.value = ''; } );
			rowsWrap.appendChild( clone );
			if ( isLinks( addContainer ) ) {
				reindexLinks( addContainer );
			}
			var firstInput = clone.querySelector( 'input' );
			if ( firstInput ) {
				firstInput.focus();
			}
			return;
		}

		var rmBtn = e.target.closest( '.gg-repeat__remove' );
		if ( rmBtn ) {
			e.preventDefault();
			var rmContainer = rmBtn.closest( '.gg-repeat' );
			var allRows     = rmContainer.querySelectorAll( '.gg-repeat__row' );
			var row         = rmBtn.closest( '.gg-repeat__row' );
			if ( allRows.length > 1 ) {
				row.parentNode.removeChild( row );
			} else {
				// Keep one empty row so there's always something to clone.
				row.querySelectorAll( 'input' ).forEach( function ( inp ) { inp.value = ''; } );
			}
			if ( isLinks( rmContainer ) ) {
				reindexLinks( rmContainer );
			}
		}
	} );
} )();

/**
 * Household panel (Clients detail page) — self-contained IIFE.
 *
 * Moved out of an inline <script> in ClientsPage::render() for wp.org
 * compliance (no inline scripts; rule 81 self-contained pattern). Reads
 * everything it needs from the panel's data-* attributes, so it needs no
 * PHP-injected config. No-ops when the panel is absent.
 */
( function () {
	var panel = document.getElementById( 'gg-household-panel' );
	if ( ! panel || panel.dataset.ggHouseholdBound ) { return; }
	panel.dataset.ggHouseholdBound = '1';

	var payer = panel.dataset.payerClientId;
	var nonce = panel.dataset.nonce;
	var feedback = document.getElementById( 'gg-household-feedback' );

	function notify( msg, isError ) {
		feedback.textContent = msg;
		feedback.className = 'notice inline ' + ( isError ? 'notice-error' : 'notice-success' );
		feedback.style.display = '';
	}

	/**
	 * `onFail` lets a caller undo an optimistic control when the server says
	 * no. Success always reloads, so there is nothing to undo on that path —
	 * the page repaints from the database. A control left showing the state
	 * the user asked for after a refusal is a UI claiming access the gate did
	 * not grant.
	 */
	function post( action, fields, button, onFail ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', nonce );
		body.append( 'payer_client_id', payer );
		Object.keys( fields ).forEach( function ( k ) { body.append( k, fields[ k ] ); } );

		function failed( msg ) {
			notify( msg, true );
			if ( button ) { button.disabled = false; }
			if ( typeof onFail === 'function' ) { onFail(); }
		}

		if ( button ) { button.disabled = true; }
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					failed( ( res && res.data && res.data.message ) || 'Something went wrong.' );
				}
			} )
			.catch( function () {
				failed( 'Network error. Please try again.' );
			} );
	}

	var addBtn = document.getElementById( 'gg-household-add-dependent' );
	if ( addBtn ) {
		addBtn.addEventListener( 'click', function () {
			var name = ( document.getElementById( 'gg-household-dep-name' ).value || '' ).trim();
			if ( ! name ) { notify( 'Please enter a name.', true ); return; }
			var depBilled = document.getElementById( 'gg-household-dep-billed' );
			post( 'gather_grove_household_add_dependent', {
				name: name,
				date_of_birth: document.getElementById( 'gg-household-dep-dob' ).value || '',
				billed_separately: depBilled && depBilled.checked ? '1' : '0'
			}, addBtn );
		} );
	}

	var linkBtn = document.getElementById( 'gg-household-link-adult' );
	if ( linkBtn ) {
		linkBtn.addEventListener( 'click', function () {
			var email = ( document.getElementById( 'gg-household-link-email' ).value || '' ).trim();
			if ( ! email ) { notify( 'Please enter an email address.', true ); return; }
			// '' = Automatic (1.240.0): the server stamps an adult (or anyone
			// with no birthday on file) billed separately and leaves a child
			// to the site default. '1' / '0' are an explicit staff choice.
			var linkBilled = document.getElementById( 'gg-household-link-billed' );
			post( 'gather_grove_household_link_member', {
				email: email,
				billed_separately: linkBilled ? linkBilled.value : ''
			}, linkBtn );
		} );
	}

	panel.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.gg-household-remove' );
		if ( ! btn ) { return; }
		if ( ! window.confirm( 'Remove this member from the household?' ) ) { return; }
		post( 'gather_grove_household_unlink_member', { member_client_id: btn.dataset.memberId }, btn );
	} );

	// "Booked for by household" — supported adults (1.168.0). A change event,
	// not a click, so keyboard toggling works. Confirms on TICK only: the
	// studio is recording that an adult agreed someone else may act for them,
	// which deserves one deliberate beat; untick is the cautious direction.
	//
	// `post()` reloads on success, so the checkbox is repainted from the
	// server's own state rather than left showing what was asked for. On
	// refusal it is put back by hand — a checkbox that stays ticked after a
	// 409 is a UI claiming access the gate does not grant.
	panel.addEventListener( 'change', function ( e ) {
		// "Billed separately" (1.238.0) — who billing emails and reminders go
		// to, and from 1.240.0 whose account pays for memberships started
		// from now on. No confirm: either direction is easy to undo, and it
		// never moves a running membership. Put back by hand on refusal.
		var billBox = e.target.closest ? e.target.closest( '.gg-household-billing-toggle' ) : null;
		if ( billBox ) {
			var billAsked = billBox.checked;
			post( 'gather_grove_household_set_billed_separately', {
				member_client_id: billBox.dataset.memberId,
				billed_separately: billAsked ? '1' : '0'
			}, billBox, function () {
				billBox.checked = ! billAsked;
			} );
			return;
		}

		var box = e.target.closest ? e.target.closest( '.gg-household-supported-toggle' ) : null;
		if ( ! box ) { return; }

		if ( box.checked && ! window.confirm(
			'Record that this person has agreed the household may book for them? '
			+ 'They can turn this off themselves from their own account at any time.'
		) ) {
			box.checked = false;
			return;
		}

		var asked = box.checked;
		post( 'gather_grove_household_set_supported', {
			member_client_id: box.dataset.memberId,
			supported: asked ? '1' : '0'
		}, box, function () {
			box.checked = ! asked;
		} );
	} );
} )();

/**
 * Waiver Compliance — "Record paper signature" modal.
 *
 * Self-contained IIFE with its own helpers (rule 81) — does not reach into
 * any other IIFE's scope. Posts to the EXISTING
 * `gather_grove_manual_waiver_sign` handler so there is only ever one writer
 * of a signature record.
 */
( function () {
	'use strict';

	var modal = document.getElementById( 'gg-waiver-manual-sign-modal' );
	if ( ! modal ) { return; }

	var nameEl    = document.getElementById( 'gg-waiver-manual-sign-name' );
	var clientEl  = document.getElementById( 'gg-waiver-manual-sign-client' );
	var waiverEl  = document.getElementById( 'gg-waiver-manual-sign-waiver' );
	var confirmEl = document.getElementById( 'gg-waiver-manual-sign-confirm' );
	var cancelEl  = document.getElementById( 'gg-waiver-manual-sign-cancel' );
	var nonceEl   = document.getElementById( 'gg_waiver_manual_sign_nonce' );

	function open( clientId, clientName ) {
		clientEl.value     = clientId;
		nameEl.textContent = clientName || ( 'Client #' + clientId );
		modal.style.display = '';
	}

	function close() {
		modal.style.display = 'none';
		confirmEl.disabled  = false;
	}

	document.addEventListener( 'click', function ( e ) {
		var trigger = e.target.closest( '.gg-waiver-manual-sign' );
		if ( ! trigger ) { return; }
		e.preventDefault();
		open( trigger.dataset.clientId, trigger.dataset.clientName );
	} );

	if ( cancelEl ) { cancelEl.addEventListener( 'click', close ); }

	if ( confirmEl ) {
		confirmEl.addEventListener( 'click', function () {
			var body = new FormData();
			body.append( 'action', 'gather_grove_manual_waiver_sign' );
			body.append( 'nonce', nonceEl ? nonceEl.value : '' );
			body.append( 'client_id', clientEl.value );
			body.append( 'waiver_id', waiverEl.value );

			confirmEl.disabled = true;

			fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					if ( res && res.success ) {
						window.location.reload();
					} else {
						window.alert( ( res && res.data && res.data.message ) || 'Could not record the signature.' );
						confirmEl.disabled = false;
					}
				} )
				.catch( function () {
					window.alert( 'Network error. Please try again.' );
					confirmEl.disabled = false;
				} );
		} );
	}
} )();

/**
 * Reports page — CSV export, custom-range toggle, panel tabs.
 *
 * Its own IIFE: it used to sit inside the Waiver modal IIFE above, whose
 * `if ( ! modal ) { return; }` guard bailed before initReports() ever ran
 * on the Reports screen — every tab after Revenue was dead.
 */
( function () {
	'use strict';

	// -------------------------------------------------------------------------
	// Reports page — CSV export, custom-range toggle, panel tabs
	// (moved out of PHP-buffered inline scripts; the export nonce rides on the
	// button's data-nonce attribute).
	// -------------------------------------------------------------------------
	function initReports() {
		var exportBtn = document.getElementById( 'gg-booking-export-csv' );
		if ( exportBtn ) {
			exportBtn.addEventListener( 'click', function () {
				var form = document.createElement( 'form' );
				form.method = 'POST';
				form.action = window.ajaxurl;

				var q = function ( sel ) { var el = document.querySelector( sel ); return el ? el.value : ''; };
				var fields = {
					action:    'gather_grove_export_transactions',
					nonce:     exportBtn.getAttribute( 'data-nonce' ) || '',
					range:     q( '[name="range"]' ) || 'month',
					date_from: q( '[name="date_from"]' ),
					date_to:   q( '[name="date_to"]' ),
					type:      q( '[name="type"]' ) || 'all'
				};

				Object.keys( fields ).forEach( function ( key ) {
					var input = document.createElement( 'input' );
					input.type  = 'hidden';
					input.name  = key;
					input.value = fields[ key ];
					form.appendChild( input );
				} );

				document.body.appendChild( form );
				form.submit();
				document.body.removeChild( form );
			} );
		}

		// Custom date-range visibility toggle.
		var sel = document.getElementById( 'gg-booking-range-select' );
		var box = document.getElementById( 'gg-booking-custom-range' );
		if ( sel && box ) {
			sel.addEventListener( 'change', function () {
				box.style.display = ( 'custom' === sel.value ) ? 'flex' : 'none';
			} );
		}

		var tabs   = document.querySelectorAll( '.gg-booking-report-tabs .nav-tab' );
		var panels = document.querySelectorAll( '.gg-booking-report-panel' );
		if ( ! tabs.length ) { return; }

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				var target = tab.getAttribute( 'data-panel' );
				tabs.forEach( function ( t ) { t.classList.remove( 'nav-tab-active' ); } );
				tab.classList.add( 'nav-tab-active' );
				panels.forEach( function ( p ) {
					p.hidden = ( p.getAttribute( 'data-panel' ) !== target );
				} );
			} );
		} );

		// Instructors tab — per-instructor filter (catalog §6). Scopes every
		// card's rows to the chosen instructor, fully client-side (each row is
		// precomputed), so no reload or re-fetch.
		var filter = document.querySelector( '[data-role="gg-instructor-filter"]' );
		if ( filter ) {
			filter.addEventListener( 'change', function () {
				var val  = filter.value; // '' = all
				var rows = document.querySelectorAll( '[data-panel="instructors"] [data-instructor]' );
				rows.forEach( function ( row ) {
					row.hidden = ( '' !== val && row.getAttribute( 'data-instructor' ) !== val );
				} );
			} );
		}

		// Cross-tab deep-links (e.g. Operations "See no-show rate by class →"
		// jumps to the Classes tab).
		document.querySelectorAll( '[data-gg-tab]' ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				var btn = document.querySelector( '.gg-booking-report-tabs .nav-tab[data-panel="' + link.getAttribute( 'data-gg-tab' ) + '"]' );
				if ( btn ) {
					btn.click();
					btn.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				}
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initReports );
	} else {
		initReports();
	}
} )();

/**
 * Founding-cohort import (pwyw spec §14) — Clients screen.
 *
 * Preview-then-import, and the gate between them is real: Import stays
 * disabled until a preview of THIS exact text has come back, and re-editing
 * the textarea disables it again. The import provisions accounts and credits
 * money for a whole cohort in one call, so "I pasted the wrong column order"
 * must not be a thing you can find out afterwards.
 */
( function () {
	'use strict';

	var panel = document.getElementById( 'gg-founding-import' );
	if ( ! panel ) { return; }

	var csvEl     = document.getElementById( 'gg-founding-import-csv' );
	var previewEl = document.getElementById( 'gg-founding-import-preview' );
	var runEl     = document.getElementById( 'gg-founding-import-run' );
	var resultEl  = document.getElementById( 'gg-founding-import-result' );
	var nonce     = panel.getAttribute( 'data-nonce' ) || '';

	// The text that was actually previewed. Import is only ever enabled for
	// this exact string.
	var previewed = null;

	function esc( value ) {
		var div = document.createElement( 'div' );
		div.textContent = String( value == null ? '' : value );
		return div.innerHTML;
	}

	function post( action ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', nonce );
		body.append( 'csv', csvEl ? csvEl.value : '' );

		return fetch( ( window.ajaxurl || '/wp-admin/admin-ajax.php' ), {
			method:      'POST',
			credentials: 'same-origin',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
			body:        body.toString(),
		} ).then( function ( res ) { return res.json(); } );
	}

	function renderErrors( errors ) {
		if ( ! errors || ! errors.length ) { return ''; }

		return '<div class="notice notice-warning inline"><p><strong>'
			+ esc( 'Lines that need attention' ) + '</strong></p><ul>'
			+ errors.map( function ( line ) { return '<li>' + esc( line ) + '</li>'; } ).join( '' )
			+ '</ul></div>';
	}

	function renderPreview( data ) {
		var totals = data.totals || {};
		var rows   = data.rows || [];

		var html = renderErrors( data.errors );

		if ( ! rows.length ) {
			resultEl.innerHTML = html || '<p>' + esc( 'Nothing to import.' ) + '</p>';
			return false;
		}

		html += '<p><strong>' + esc(
			totals.families + ' families, ' + totals.children + ' household members'
		) + '</strong></p>';

		html += '<table class="widefat striped"><thead><tr>'
			+ '<th>' + esc( 'Line' ) + '</th>'
			+ '<th>' + esc( 'Parent' ) + '</th>'
			+ '<th>' + esc( 'What happens' ) + '</th>'
			+ '</tr></thead><tbody>';

		rows.forEach( function ( row ) {
			html += '<tr><td>' + esc( row.line ) + '</td><td>'
				+ esc( row.parent ) + '<br><span class="description">' + esc( row.email ) + '</span></td><td><ul>'
				+ ( row.notes || [] ).map( function ( note ) {
					return '<li>' + esc( note ) + '</li>';
				} ).join( '' )
				+ '</ul></td></tr>';
		} );

		html += '</tbody></table>';

		resultEl.innerHTML = html;
		return true;
	}

	function renderResult( data ) {
		var html = '<div class="notice notice-success inline"><p>'
			+ esc( 'Imported ' + data.imported + ' families. Nobody was emailed.' )
			+ '</p></div>';

		html += renderErrors( data.errors );

		if ( data.lines && data.lines.length ) {
			html += '<ul>' + data.lines.map( function ( line ) {
				return '<li>' + esc( line ) + '</li>';
			} ).join( '' ) + '</ul>';
		}

		resultEl.innerHTML = html;
	}

	if ( csvEl ) {
		csvEl.addEventListener( 'input', function () {
			if ( csvEl.value !== previewed ) {
				previewed    = null;
				runEl.disabled = true;
			}
		} );
	}

	previewEl.addEventListener( 'click', function () {
		previewEl.disabled = true;
		resultEl.innerHTML = '<p>' + esc( 'Checking…' ) + '</p>';

		post( 'gather_grove_admin_preview_founding_cohort' ).then( function ( res ) {
			previewEl.disabled = false;

			if ( ! res || ! res.success ) {
				resultEl.innerHTML = '<div class="notice notice-error inline"><p>'
					+ esc( ( res && res.data && res.data.message ) || 'Could not read that list.' )
					+ '</p></div>';
				return;
			}

			if ( renderPreview( res.data ) ) {
				previewed      = csvEl.value;
				runEl.disabled = false;
			}
		} ).catch( function () {
			previewEl.disabled = false;
			resultEl.innerHTML = '<div class="notice notice-error inline"><p>'
				+ esc( 'Network error. Please try again.' ) + '</p></div>';
		} );
	} );

	runEl.addEventListener( 'click', function () {
		if ( csvEl.value !== previewed ) { return; }

		runEl.disabled     = true;
		previewEl.disabled = true;
		resultEl.innerHTML = '<p>' + esc( 'Importing…' ) + '</p>';

		post( 'gather_grove_admin_import_founding_cohort' ).then( function ( res ) {
			previewEl.disabled = false;
			previewed          = null;

			if ( ! res || ! res.success ) {
				resultEl.innerHTML = '<div class="notice notice-error inline"><p>'
					+ esc( ( res && res.data && res.data.message ) || 'The import did not run.' )
					+ '</p></div>';
				return;
			}

			renderResult( res.data );
		} ).catch( function () {
			previewEl.disabled = false;
			resultEl.innerHTML = '<div class="notice notice-error inline"><p>'
				+ esc( 'Network error — check the Clients list before re-running.' ) + '</p></div>';
		} );
	} );
} )();

/**
 * Client detail → Studio Credit card: "Redeem a gift card code" (1.182.0).
 * Posts to gather_grove_admin_redeem_gift_card and reloads so the balance
 * and its recent activity both show the new credit.
 */
( function () {
	'use strict';
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target && e.target.closest && e.target.closest( '#gg-booking-admin-gift-redeem' );
		if ( ! btn || ! window.gatherGroveAdmin ) {
			return;
		}
		e.preventDefault();
		var wrap   = btn.closest( '.gg-booking-balance-card__redeem' );
		var input  = document.getElementById( 'gg-booking-admin-gift-code' );
		var out    = wrap ? wrap.querySelector( '.gg-booking-balance-card__redeem-result' ) : null;
		var code   = input ? input.value.trim() : '';
		if ( ! wrap || ! code ) {
			return;
		}
		btn.disabled = true;
		var body = new URLSearchParams();
		body.append( 'action', 'gather_grove_admin_redeem_gift_card' );
		body.append( 'nonce', wrap.getAttribute( 'data-nonce' ) || '' );
		body.append( 'client_id', wrap.getAttribute( 'data-client-id' ) || '0' );
		body.append( 'code', code );
		fetch( window.gatherGroveAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				var msg = ( res && res.data && res.data.message ) || '';
				if ( out ) {
					out.textContent = msg;
					out.style.color = res && res.success ? '#166534' : '#b32d2e';
				}
				if ( res && res.success ) {
					setTimeout( function () { window.location.reload(); }, 1200 );
				} else {
					btn.disabled = false;
				}
			} )
			.catch( function () {
				if ( out ) {
					out.textContent = 'Could not redeem that code. Please try again.';
					out.style.color = '#b32d2e';
				}
				btn.disabled = false;
			} );
	} );
} )();

// =============================================================================
// Clients → Packages: a pack's usage history opens inline (rule 168).
// The history row is rendered with the tab, hidden; the pack name is a
// button (aria-expanded / aria-controls) that shows and hides it.
// =============================================================================
( function () {
	'use strict';

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target && e.target.closest && e.target.closest( '.gg-booking-pack-history-toggle' );
		if ( ! btn ) {
			return;
		}
		var row = document.getElementById( btn.getAttribute( 'aria-controls' ) || '' );
		if ( ! row ) {
			return;
		}
		e.preventDefault();
		var open = btn.getAttribute( 'aria-expanded' ) === 'true';
		btn.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
		row.hidden = open;
	} );
} )();

// =============================================================================
// Service edit screen → Booking Window: show the days field for the "days
// ahead" modes and the date pair for "between two dates" (appointments-parity
// §4.2). Without JS every input stays visible and the server ignores the ones
// the mode doesn't use.
// =============================================================================
( function () {
	'use strict';

	var select = document.getElementById( 'gg_service_window_mode' );
	if ( ! select ) {
		return;
	}
	var cell  = select.closest( 'td' );
	var days  = cell && cell.querySelector( '.gg-service-window-days' );
	var dates = cell && cell.querySelector( '.gg-service-window-dates' );

	function sync() {
		var mode = select.value;
		if ( days ) {
			days.hidden = ! ( 'rolling' === mode || 'open_days' === mode );
		}
		if ( dates ) {
			dates.hidden = 'fixed' !== mode;
		}
	}

	select.addEventListener( 'change', sync );
	sync();
} )();

// =============================================================================
// Service edit screen → Other Lengths: add / remove rows (appointments-parity
// §4.2, ServiceLengths). At most five extra lengths.
// =============================================================================
( function () {
	'use strict';

	var table = document.getElementById( 'gg-service-lengths' );
	var add   = document.getElementById( 'gg-service-length-add' );
	var tmpl  = document.getElementById( 'gg-service-length-template' );
	if ( ! table || ! add || ! tmpl ) {
		return;
	}

	var MAX = 5;
	function sync() {
		add.disabled = table.querySelectorAll( 'tbody tr' ).length >= MAX;
	}

	add.addEventListener( 'click', function () {
		var holder = document.createElement( 'tbody' );
		holder.innerHTML = tmpl.innerHTML.replace( /__INDEX__/g, String( Date.now() ) );
		var row = holder.firstElementChild;
		table.querySelector( 'tbody' ).appendChild( row );
		var first = row.querySelector( 'input' );
		if ( first ) {
			first.focus();
		}
		sync();
	} );

	table.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.gg-service-length-remove' );
		if ( ! btn ) {
			return;
		}
		btn.closest( 'tr' ).remove();
		sync();
	} );

	sync();
} )();
