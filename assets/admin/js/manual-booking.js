/**
 * Gather Grove — Admin Manual Booking modal.
 *
 * Handles two entry points:
 *   - Sessions admin page dropdown → session-first flow
 *     (caller: main admin JS, passes sessionId + sessionLabel)
 *   - Client detail Bookings tab button (.gg-booking-open-manual-book[data-client-id])
 *     → client-first flow
 *
 * Exposes window.gatherGroveBooking.admin.openManualBookModal() for the
 * session-first entry (window.ggOpenManualBookModal stays as an alias).
 */
// Admin-side globals live under window.gatherGroveBooking.admin (the same
// namespace the front end localises). The old window.gg* names stay as
// aliases: inline PHP callers and the other admin IIFEs read them.
window.gatherGroveBooking = window.gatherGroveBooking || {};
window.gatherGroveBooking.admin = window.gatherGroveBooking.admin || {};

( function ( $ ) {
	'use strict';

	if ( 'undefined' === typeof window.gatherGroveManualBook ) {
		return;
	}

	var cfg = window.gatherGroveManualBook;

	// -------------------------------------------------------------------------
	// State
	// -------------------------------------------------------------------------

	var state = {
		mode:          'session',  // 'session' or 'client'
		sessionId:     0,
		clientId:      0,          // gg_clients.id (incl. dependents)
		userId:        0,          // WP user id (fallback for not-yet-clients)
		classId:       0,
		classMode:     'dropin',   // 'dropin' or 'enrollment'
		sessionLabel:  '',
		clientLabel:   '',
		packagesCache: [],
		invoiceMode:   false,
		dropin_price:  '0.00',
		course_price:  '0.00',
		sliding:       null,      // the class's sliding-scale band (rule 135), or null
	};

	var $modal, $contextBar, $clientRow, $sessionRow, $clientSearch, $clientSuggest,
	    $clientId, $userId, $classSelect, $sessionSelect, $sessionId, $pkgOption,
	    $existingPkg, $compPkg, $amountRow, $amount, $sendConfirm, $feedback, $submit,
	    $invoiceToggle, $invoicePanel, $invoiceAmount, $invoiceDesc,
	    $enrollmentOption, $enrollmentHint, $includePast, $pastNotice,
	    $invoiceEnrollmentOption, $amountLabel;

	function cacheEls() {
		$modal         = $( '#gg-booking-manual-book-modal' );
		$contextBar    = $( '#gg-booking-mb-context-bar' );
		$clientRow     = $( '#gg-booking-mb-client-row' );
		$sessionRow    = $( '#gg-booking-mb-session-row' );
		$clientSearch  = $( '#gg-booking-mb-client-search' );
		$clientSuggest = $( '#gg-booking-mb-client-suggestions' );
		$clientId      = $( '#gg-booking-mb-client-id' );
		$userId        = $( '#gg-booking-mb-user-id' );
		$classSelect   = $( '#gg-booking-mb-class-select' );
		$sessionSelect = $( '#gg-booking-mb-session-select' );
		$sessionId     = $( '#gg-booking-mb-session-id' );
		$includePast   = $( '#gg-booking-mb-include-past' );
		$pastNotice    = $( '#gg-booking-mb-past-notice' );
		$pkgOption     = $( '#gg-booking-mb-pkg-option' );
		$existingPkg   = $( '#gg-booking-mb-existing-pkg' );
		$compPkg       = $( '#gg-booking-mb-comp-pkg' );
		$amountRow     = $( '#gg-booking-mb-amount-row' );
		$amount        = $( '#gg-booking-mb-amount' );
		$sendConfirm   = $( '#gg-booking-mb-send-confirm' );
		$feedback      = $( '#gg-booking-mb-feedback' );
		$submit        = $( '#gg-booking-mb-submit' );
		$invoiceToggle = $( '#gg-booking-mb-invoice-toggle' );
		$invoicePanel  = $( '#gg-booking-mb-invoice-panel' );
		$invoiceAmount = $( '#gg-booking-mb-invoice-amount' );
		$invoiceDesc   = $( '#gg-booking-mb-invoice-description' );
		$enrollmentOption = $( '#gg-booking-mb-enrollment-option' );
		$enrollmentHint   = $( '#gg-booking-mb-enrollment-hint' );
		$invoiceEnrollmentOption = $( '#gg-booking-mb-invoice-enrollment-option' );
		$amountLabel      = $( '#gg-booking-mb-amount-label' );
	}

	// -------------------------------------------------------------------------
	// Open / close
	// -------------------------------------------------------------------------

	function resetModal() {
		state.sessionId     = 0;
		state.clientId      = 0;
		state.userId        = 0;
		state.classId       = 0;
		state.classMode     = 'dropin';
		state.sessionLabel  = '';
		state.clientLabel   = '';
		state.packagesCache = [];

		if ( $enrollmentOption && $enrollmentOption.length ) {
			$enrollmentOption.hide();
			$enrollmentHint.text( '' );
		}
		if ( $invoiceEnrollmentOption && $invoiceEnrollmentOption.length ) {
			$invoiceEnrollmentOption.hide();
		}
		state.course_price = '0.00';
		state.sliding      = null;

		$contextBar.hide().empty();
		$clientSearch.val( '' );
		$clientSuggest.hide().empty();
		$clientId.val( '' );
		$userId.val( '' );
		$classSelect.val( '' );
		$sessionSelect.prop( 'disabled', true ).html( '<option value="">— ' + 'Select a session —' + '</option>' );
		$sessionId.val( '' );
		$pkgOption.hide();
		$existingPkg.hide().html( '<option value="">— loading —</option>' );
		$compPkg.hide().val( '' );
		$amountRow.hide();
		$amount.val( '0.00' );
		$sendConfirm.prop( 'checked', true ).prop( 'disabled', false );
		$includePast.prop( 'checked', false );
		$pastNotice.hide();
		state.isPast = false;
		$feedback.hide().removeClass( 'notice notice-success notice-error' ).empty();
		$submit.prop( 'disabled', false ).text( cfg.i18n.bookClient );

		$( 'input[name="gg_mb_payment"][value="single_comp"]' ).prop( 'checked', true );
		updatePaymentRowVisibility();

		state.invoiceMode  = false;
		state.dropin_price = '0.00';
		$invoiceToggle.prop( 'disabled', true ).text( cfg.i18n.createInvoice );
		$invoicePanel.hide();
		$invoiceAmount.val( '' );
		$invoiceDesc.val( '' );
	}

	function openModal() {
		populateCompPackageDropdown();
		$modal.css( 'display', 'flex' );
	}

	function closeModal() {
		$modal.hide();
		resetModal();
	}

	function populateCompPackageDropdown() {
		var html = '<option value="">— select package —</option>';
		( cfg.allPackages || [] ).forEach( function ( p ) {
			html += '<option value="' + p.id + '" data-variable-qty="' + ( p.variable_qty ? '1' : '0' ) + '" data-qty-min="' + ( p.qty_min || 1 ) + '" data-qty-max="' + ( p.qty_max || 1 ) + '">' + escapeHtml( p.title ) + '</option>';
		} );
		$compPkg.html( html );
		syncCompQtyField();
	}

	// Variable-quantity service packs (1.150.0): the quantity field only
	// shows for a pack that lets buyers choose, prefilled with its minimum.
	function syncCompQtyField() {
		var $wrap = $( '#gg-booking-mb-comp-qty-wrap' );
		var $qty  = $( '#gg-booking-mb-comp-qty' );
		var $opt  = $compPkg.find( 'option:selected' );
		if ( ! $wrap.length || ! $qty.length ) {
			return;
		}
		if ( $compPkg.is( ':visible' ) && $opt.data( 'variableQty' ) === 1 ) {
			var min = parseInt( $opt.data( 'qtyMin' ), 10 ) || 1;
			var max = parseInt( $opt.data( 'qtyMax' ), 10 ) || min;
			$qty.attr( { min: min, max: max } ).val( min );
			$wrap.show();
		} else {
			$wrap.hide();
		}
	}

	// -------------------------------------------------------------------------
	// Entry points
	// -------------------------------------------------------------------------

	window.ggOpenManualBookModal = window.gatherGroveBooking.admin.openManualBookModal = function ( opts ) {
		cacheEls();
		resetModal();

		state.mode         = 'session';
		state.sessionId    = parseInt( opts.sessionId, 10 ) || 0;
		state.sessionLabel = opts.sessionLabel || '';

		// Session-first entry from a past session's roster (backfill): mirror
		// what onSessionChange() does for the class-first path — the session
		// select is hidden here, so it never fires. Server-side the backfill
		// bypasses key off the session's own start time regardless.
		state.isPast       = !! opts.isPast;
		state.dropin_price = opts.dropinPrice || '0.00';
		$pastNotice.toggle( state.isPast );
		if ( state.isPast ) {
			$sendConfirm.prop( 'checked', false ).prop( 'disabled', true );
		}

		$clientRow.show();
		$sessionRow.hide();
		$contextBar
			.html( '<strong>' + escapeHtml( cfg.i18n.forSession ) + '</strong> ' + escapeHtml( state.sessionLabel ) )
			.show();

		openModal();
	};

	// Blank entry point — no preset client or session (e.g. the Bookings
	// admin page "Book Client" button). Shows both the client search and the
	// class/session selects so the studio picks everything from scratch.
	window.ggOpenManualBookBlank = window.gatherGroveBooking.admin.openManualBookBlank = function () {
		cacheEls();
		resetModal();

		state.mode = 'client';

		$clientRow.show();
		$sessionRow.show();
		$contextBar.hide().empty();

		loadClassesForBooking();
		openModal();
	};

	function openFromClientBtn( $btn ) {
		cacheEls();
		resetModal();

		state.mode        = 'client';
		state.clientId    = parseInt( $btn.data( 'client-id' ), 10 ) || 0; // gg_clients.id
		state.userId      = 0;
		state.clientLabel = String( $btn.data( 'client-label' ) || '' );

		$clientId.val( state.clientId );
		$userId.val( 0 );
		$clientRow.hide();
		$sessionRow.show();
		$contextBar
			.html( '<strong>' + escapeHtml( cfg.i18n.forClient ) + '</strong> ' + escapeHtml( state.clientLabel ) )
			.show();

		loadClassesForBooking();
		openModal();
	}

	// -------------------------------------------------------------------------
	// Client search (WP REST /wp/v2/users)
	// -------------------------------------------------------------------------

	var searchTimer = null;

	function onClientSearch() {
		var q = String( $clientSearch.val() || '' ).trim();

		if ( searchTimer ) {
			clearTimeout( searchTimer );
		}
		if ( q.length < 2 ) {
			$clientSuggest.hide().empty();
			return;
		}
		searchTimer = setTimeout( function () {
			ajaxPost( 'gather_grove_search_clients_for_booking', { term: q } )
				.done( function ( resp ) {
					var results = ( resp && resp.success && resp.data && resp.data.results ) || [];
					renderClientSuggestions( results );
				} )
				.fail( function () {
					$clientSuggest.hide().empty();
				} );
		}, 300 );
	}

	function renderClientSuggestions( results ) {
		if ( ! results.length ) {
			$clientSuggest.html( '<div style="padding:8px 10px;color:#6b7280;">No matches.</div>' ).show();
			return;
		}

		var html = '';
		results.forEach( function ( u ) {
			var email = u.email || '';
			var name  = u.name  || '';
			var tag   = u.is_dependent ? ' <em style="color:#6b7280;">— dependent</em>' : '';
			var label = name + ( email ? ' (' + email + ')' : ( u.is_dependent ? ' — dependent' : '' ) );
			html += '<div class="gg-booking-mb-client-result" '
				+ 'data-client-id="' + ( u.client_id || 0 ) + '" '
				+ 'data-user-id="' + ( u.user_id || 0 ) + '" '
				+ 'data-label="' + escapeHtml( label ) + '" '
				+ 'style="padding:8px 10px;cursor:pointer;border-bottom:1px solid #eee;">'
				+ '<strong>' + escapeHtml( name ) + '</strong>'
				+ ( email ? ' <span style="color:#6b7280;">' + escapeHtml( email ) + '</span>' : '' )
				+ tag
				+ '</div>';
		} );
		$clientSuggest.html( html ).show();
	}

	function onClientPick( e ) {
		var $row = $( e.currentTarget );
		state.clientId    = parseInt( $row.data( 'client-id' ), 10 ) || 0;
		state.userId      = parseInt( $row.data( 'user-id' ), 10 ) || 0;
		state.clientLabel = String( $row.data( 'label' ) || '' );

		$clientId.val( state.clientId );
		$userId.val( state.userId );
		$clientSearch.val( state.clientLabel );
		$clientSuggest.hide().empty();

		maybeLoadClientPackages();
		maybeEnableInvoiceToggle();
	}

	// -------------------------------------------------------------------------
	// Class → Session loader (client-first flow)
	// -------------------------------------------------------------------------

	function loadClassesForBooking() {
		$classSelect.html( '<option value="">— loading —</option>' );
		ajaxPost( 'gather_grove_get_classes_for_booking', {} )
			.done( function ( resp ) {
				if ( ! resp.success ) {
					$classSelect.html( '<option value="">— error —</option>' );
					return;
				}
				var html = '<option value="">— Select a class —</option>';
				( resp.data.classes || [] ).forEach( function ( c ) {
					html += '<option value="' + c.id + '">' + escapeHtml( c.title ) + '</option>';
				} );
				$classSelect.html( html );
			} )
			.fail( function () {
				$classSelect.html( '<option value="">— error —</option>' );
			} );
	}

	// Hide the enrollment option and, if it was the active selection, fall
	// back to the default single-comp method.
	function hideEnrollmentOption() {
		if ( $invoiceEnrollmentOption && $invoiceEnrollmentOption.length ) {
			$invoiceEnrollmentOption.hide();
		}
		if ( ! $enrollmentOption || ! $enrollmentOption.length ) {
			return;
		}
		$enrollmentOption.hide();
		$enrollmentHint.text( '' );
		var pmNow = selectedPaymentMethod();
		if ( 'comp_entire_enrollment' === pmNow || 'invoice_entire_enrollment' === pmNow ) {
			$( 'input[name="gg_mb_payment"][value="single_comp"]' ).prop( 'checked', true );
			updatePaymentRowVisibility();
		}
	}

	function onClassChange() {
		var classId = parseInt( $classSelect.val(), 10 ) || 0;
		state.sessionId = 0;
		state.classId   = classId;
		state.classMode = 'dropin';
		$sessionId.val( '' );
		$sessionSelect.prop( 'disabled', true ).html( '<option value="">— loading —</option>' );
		hideEnrollmentOption();

		if ( classId <= 0 ) {
			$sessionSelect.html( '<option value="">— Select a session —</option>' );
			return;
		}

		ajaxPost( 'gather_grove_get_sessions_for_class', {
			class_id:     classId,
			include_past: $includePast.is( ':checked' ) ? '1' : '0'
		} )
			.done( function ( resp ) {
				if ( ! resp.success ) {
					$sessionSelect.html( '<option value="">— error —</option>' );
					return;
				}
				var sessions = resp.data.sessions || [];
				var html = '<option value="">— Select a session —</option>';
				sessions.forEach( function ( s ) {
					var lbl = s.label + ' (' + s.seats_taken + '/' + s.capacity + ')';
					if ( s.is_past ) {
						lbl += ' — past';
					}
					html += '<option value="' + s.id + '" data-dropin-price="' + escapeHtml( String( s.dropin_price || '0.00' ) ) + '"'
						+ ( s.is_past ? ' data-past="1"' : '' ) + '>'
						+ escapeHtml( lbl ) + '</option>';
				} );
				$sessionSelect.prop( 'disabled', false ).html( html );
				onSessionChange();

				// Enrollment course → offer comping or invoicing the whole course.
				state.classMode    = resp.data.class_mode || 'dropin';
				state.course_price = String( resp.data.course_price || '0.00' );
				state.sliding      = resp.data.sliding || null;
				updatePaymentRowVisibility();
				if ( 'enrollment' === state.classMode && $enrollmentOption.length ) {
					var n = parseInt( resp.data.enrollment_upcoming_count, 10 ) || 0;
					$enrollmentHint.text(
						n > 1
							? cfg.i18n.upcomingSessions.replace( '%d', n )
							: ( 1 === n ? cfg.i18n.upcomingSession : cfg.i18n.noUpcoming )
					);
					$enrollmentOption.show();
					if ( $invoiceEnrollmentOption.length ) {
						$invoiceEnrollmentOption.show();
					}
				} else {
					hideEnrollmentOption();
				}
			} )
			.fail( function () {
				$sessionSelect.html( '<option value="">— error —</option>' );
			} );
	}

	function onSessionChange() {
		state.sessionId = parseInt( $sessionSelect.val(), 10 ) || 0;
		$sessionId.val( state.sessionId );

		var selectedOpt = $sessionSelect.find( 'option:selected' );
		state.dropin_price = selectedOpt.data( 'dropin-price' ) || '0.00';

		// Past-session backfill: surface what the server will do (attendance
		// stamp, no confirmation email) and lock the confirmation toggle —
		// the server forces it off for past sessions regardless.
		state.isPast = state.sessionId > 0 && '1' === String( selectedOpt.data( 'past' ) || '' );
		$pastNotice.toggle( state.isPast );
		if ( state.isPast ) {
			$sendConfirm.prop( 'checked', false ).prop( 'disabled', true );
		} else {
			$sendConfirm.prop( 'disabled', false );
		}

		maybeLoadClientPackages();
		maybeEnableInvoiceToggle();
		updatePaymentRowVisibility();
	}

	// -------------------------------------------------------------------------
	// Owned packages for (client, session)
	// -------------------------------------------------------------------------

	function maybeLoadClientPackages() {
		if ( ! state.clientId || ! state.sessionId ) {
			$pkgOption.hide();
			$existingPkg.hide();
			return;
		}

		$existingPkg.show().html( '<option value="">— loading —</option>' );
		ajaxPost( 'gather_grove_get_client_packages_for_session', {
			session_id: state.sessionId,
			client_id:  state.clientId,
		} )
			.done( function ( resp ) {
				var packages = ( resp && resp.success && resp.data && resp.data.packages ) || [];
				state.packagesCache = packages;

				if ( ! packages.length ) {
					$pkgOption.hide();
					$existingPkg.hide().empty();
					return;
				}

				var html = '<option value="">— select owned package —</option>';
				packages.forEach( function ( p ) {
					var rem   = ( null === p.sessions_remaining ) ? 'Unlimited' : p.sessions_remaining;
					var label = p.package_name + ' (' + rem + ' left)';
					html += '<option value="' + p.client_package_id + '">' + escapeHtml( label ) + '</option>';
				} );
				$pkgOption.show();
				$existingPkg.html( html );
				updatePaymentRowVisibility();
			} )
			.fail( function () {
				$pkgOption.hide();
				$existingPkg.hide();
			} );
	}

	// -------------------------------------------------------------------------
	// Payment radio switching
	// -------------------------------------------------------------------------

	function selectedPaymentMethod() {
		return String( $( 'input[name="gg_mb_payment"]:checked' ).val() || '' );
	}

	function updatePaymentRowVisibility() {
		var pm = selectedPaymentMethod();

		$existingPkg.hide();
		$compPkg.hide();
		$amountRow.hide();
		$( '#gg-booking-mb-comp-qty-wrap' ).hide();

		if ( 'existing_package' === pm ) {
			$existingPkg.show();
		} else if ( 'assign_comp_package' === pm ) {
			$compPkg.show();
			syncCompQtyField();
		} else if ( 'cash' === pm || 'check' === pm || 'admin_override' === pm ) {
			$amountRow.show();
			// Sliding scale: start from the suggested amount (rule 135).
			if ( state.sliding && ! parseFloat( $amount.val() ) && 'admin_override' !== pm ) {
				$amount.val( state.dropin_price || '0.00' );
			}
		} else if ( 'balance' === pm || 'invoice' === pm ) {
			// Both debit/bill a concrete amount — prefill the class drop-in
			// price for the selected session; the admin can adjust.
			$amountRow.show();
			if ( ! parseFloat( $amount.val() ) ) {
				$amount.val( state.dropin_price || '0.00' );
			}
		} else if ( 'invoice_entire_enrollment' === pm ) {
			// The whole course bills the course price.
			$amountRow.show();
			$amount.val( state.course_price || '0.00' );
		}

		// Sliding scale (rule 135, 1.260.0): say what the amount may be, and
		// bound the input — Mark as paid is the override, so it is unbounded.
		// The server re-checks (DeskBooking / ManualBookingAjax).
		var $band   = $( '#gg-booking-mb-amount-band' );
		var bounded = !! state.sliding && 'admin_override' !== pm;
		if ( $band.length ) {
			$band.text( bounded ? String( ( cfg.i18n && cfg.i18n.slidingHint ) || 'Sliding scale · %s' ).replace( '%s', state.sliding.band ) : '' ).toggle( bounded );
		}
		$amount.attr( 'min', bounded && ! state.sliding.allows_free ? String( state.sliding.floor ) : '0' );
		if ( bounded && Number( state.sliding.max ) > 0 ) {
			$amount.attr( 'max', String( state.sliding.max ) );
		} else {
			$amount.removeAttr( 'max' );
		}

		// One amount field serves five choices — name what it means for the
		// one picked (owed on an invoice, debited from credit, collected).
		var labels = ( cfg.i18n && cfg.i18n.amountLabels ) || {};
		if ( $amountLabel && $amountLabel.length && labels[ pm ] ) {
			$amountLabel.text( labels[ pm ] );
		}
	}

	// -------------------------------------------------------------------------
	// Invoice toggle
	// -------------------------------------------------------------------------

	function maybeEnableInvoiceToggle() {
		var ready = state.clientId > 0 && state.sessionId > 0;
		$invoiceToggle.prop( 'disabled', ! ready );
	}

	// -------------------------------------------------------------------------
	// Submit
	// -------------------------------------------------------------------------

	// Comp entire enrollment: no single session — the server fans the whole
	// course out. Sends class_id instead of session_id.
	// Also "Book + Send Invoice" for the whole course (pm =
	// 'invoice_entire_enrollment'), which sends the amount due.
	function submitCompEnrollment( clientId, userId, pm ) {
		var classId = parseInt( $classSelect.val(), 10 ) || state.classId || 0;
		if ( classId <= 0 ) {
			showFeedback( cfg.i18n.errSelectSession, true );
			return;
		}

		$submit.prop( 'disabled', true ).text( cfg.i18n.processing );

		var enrollPayload = {
			payment_method:    pm || 'comp_entire_enrollment',
			client_id:         clientId,
			user_id:           userId || 0,
			class_id:          classId,
			send_confirmation: $sendConfirm.is( ':checked' ) ? '1' : '0',
		};
		if ( 'invoice_entire_enrollment' === pm ) {
			enrollPayload.amount_paid = parseFloat( $amount.val() ) || 0;
		}

		ajaxPost( 'gather_grove_manual_book', enrollPayload )
			.done( function ( resp ) {
				if ( resp && resp.success ) {
					showFeedback( ( resp.data && resp.data.message ) || cfg.i18n.enrollmentCreated, false );
					setTimeout( function () {
						closeModal();
						window.location.reload();
					}, 1500 );
					return;
				}
				var msg = ( resp && resp.data && resp.data.message ) ? resp.data.message : cfg.i18n.errGeneric;
				showFeedback( msg, true );
				$submit.prop( 'disabled', false ).text( cfg.i18n.bookClient );
			} )
			.fail( function ( xhr ) {
				var msg = cfg.i18n.errGeneric;
				if ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
					msg = xhr.responseJSON.data.message;
				}
				showFeedback( msg, true );
				$submit.prop( 'disabled', false ).text( cfg.i18n.bookClient );
			} );
	}

	function onSubmit() {
		if ( state.invoiceMode ) {
			onSubmitInvoice();
			return;
		}

		$feedback.hide().removeClass( 'notice notice-success notice-error' ).empty();

		var clientId  = parseInt( $clientId.val(), 10 ) || state.clientId || 0;
		var userId    = parseInt( $userId.val(), 10 ) || state.userId || 0;
		var sessionId = parseInt( $sessionId.val(), 10 ) || state.sessionId || 0;
		var pm        = selectedPaymentMethod();

		if ( clientId <= 0 && userId <= 0 ) {
			showFeedback( cfg.i18n.errSelectClient, true );
			return;
		}

		if ( 'comp_entire_enrollment' === pm || 'invoice_entire_enrollment' === pm ) {
			submitCompEnrollment( clientId, userId, pm );
			return;
		}

		if ( sessionId <= 0 ) {
			showFeedback( cfg.i18n.errSelectSession, true );
			return;
		}

		var payload = {
			session_id:        sessionId,
			client_id:         clientId,
			user_id:           userId,
			payment_method:    pm,
			send_confirmation: $sendConfirm.is( ':checked' ) ? '1' : '0',
		};

		if ( 'existing_package' === pm ) {
			var cpid = parseInt( $existingPkg.val(), 10 ) || 0;
			if ( cpid <= 0 ) {
				showFeedback( cfg.i18n.errSelectPackage, true );
				return;
			}
			payload.client_package_id = cpid;
		} else if ( 'assign_comp_package' === pm ) {
			var compId = parseInt( $compPkg.val(), 10 ) || 0;
			if ( compId <= 0 ) {
				showFeedback( cfg.i18n.errSelectPackage, true );
				return;
			}
			payload.comp_package_id = compId;
			var $compQtyWrap = $( '#gg-booking-mb-comp-qty-wrap' );
			if ( $compQtyWrap.length && $compQtyWrap.is( ':visible' ) ) {
				payload.comp_quantity = parseInt( $( '#gg-booking-mb-comp-qty' ).val(), 10 ) || 0;
			}
		} else if ( 'cash' === pm || 'check' === pm || 'admin_override' === pm || 'balance' === pm || 'invoice' === pm ) {
			payload.amount_paid = parseFloat( $amount.val() ) || 0;
		}

		$submit.prop( 'disabled', true ).text( cfg.i18n.processing );

		// Inner submitter so the client-conflict confirmation path can
		// re-send with override=1 without duplicating the payload or
		// the handler logic. Mirrors the SessionsPage ajax_edit_session
		// dialog flow.
		var doSubmit = function ( overrideConflict ) {
			var thisPayload = $.extend( {}, payload );
			if ( overrideConflict ) {
				thisPayload.gg_override_conflict = '1';
			}

			return ajaxPost( 'gather_grove_manual_book', thisPayload )
				.done( function ( resp ) {
					if ( resp && resp.success ) {
						// The server's message says what else happened —
						// "Invoice emailed to the client." or that the email
						// failed — so show it, not a fixed string.
						var okMsg = ( resp.data && resp.data.message ) || cfg.i18n.bookingCreated;
						if ( resp.data && resp.data.booking_id ) {
							okMsg += ' ' + cfg.i18n.bookingNumber.replace( '%d', resp.data.booking_id );
						}
						showFeedback( okMsg, false );
						setTimeout( function () {
							closeModal();
							window.location.reload();
						}, 1500 );
						return;
					}
					var msg = ( resp && resp.data && resp.data.message ) ? resp.data.message : cfg.i18n.errGeneric;
					showFeedback( msg, true );
					$submit.prop( 'disabled', false ).text( cfg.i18n.bookClient );
				} )
				.fail( function ( xhr ) {
					// Soft-warn conflict (409 — client double-booking, PR 5).
					// Surface the conflicting bookings, let the studio
					// override and re-submit. Same pattern as the room
					// conflict flow on the Sessions admin page.
					if ( xhr && xhr.status === 409 && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.conflict ) {
						var data = xhr.responseJSON.data;
						if ( Array.isArray( data.conflicts ) && data.conflicts.length ) {
							var lines = data.conflicts.map( function ( c ) {
								var when = c.when ? ' — ' + c.when + ' UTC' : '';
								return '• ' + ( c.class_name || 'Session' ) + when;
							} ).join( '\n' );
							var prompt = ( data.message || 'Conflict detected.' )
								+ '\n\n' + lines
								+ '\n\nBook anyway?';
							if ( window.confirm( prompt ) ) {
								return doSubmit( true );
							}
							$submit.prop( 'disabled', false ).text( cfg.i18n.bookClient );
							return;
						}
					}

					var msg = cfg.i18n.errGeneric;
					if ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
						msg = xhr.responseJSON.data.message;
					}
					showFeedback( msg, true );
					$submit.prop( 'disabled', false ).text( cfg.i18n.bookClient );
				} );
		};

		doSubmit( false );
	}

	// -------------------------------------------------------------------------
	// Invoice submit
	// -------------------------------------------------------------------------

	function onSubmitInvoice() {
		var amount = parseFloat( $invoiceAmount.val() );
		if ( isNaN( amount ) || amount < 0.50 ) {
			showFeedback( 'Amount must be at least $0.50.', true );
			return;
		}

		var description = $invoiceDesc.val().trim();

		$submit.prop( 'disabled', true ).text( cfg.i18n.creatingInvoice );
		$invoiceToggle.prop( 'disabled', true );
		$feedback.hide();

		ajaxPost( 'gather_grove_manual_book_create_invoice', {
			session_id:  state.sessionId,
			client_id:   state.clientId,
			amount:      amount.toFixed( 2 ),
			description: description,
		} )
			.done( function ( resp ) {
				if ( resp && resp.success && resp.data && resp.data.invoice_url ) {
					showFeedback( cfg.i18n.invoiceCreated, false );
					setTimeout( function () {
						window.location.href = resp.data.invoice_url;
					}, 1200 );
					return;
				}
				var msg = ( resp && resp.data && resp.data.message ) ? resp.data.message : cfg.i18n.errGeneric;
				showFeedback( msg, true );
				$submit.prop( 'disabled', false ).text( cfg.i18n.createInvoice );
				$invoiceToggle.prop( 'disabled', false );
			} )
			.fail( function ( xhr ) {
				var msg = cfg.i18n.errGeneric;
				if ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
					msg = xhr.responseJSON.data.message;
				}
				showFeedback( msg, true );
				$submit.prop( 'disabled', false ).text( cfg.i18n.createInvoice );
				$invoiceToggle.prop( 'disabled', false );
			} );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	function ajaxPost( action, data ) {
		var body = $.extend( { action: action, nonce: cfg.nonce }, data );
		return $.ajax( {
			url:      cfg.ajaxUrl,
			method:   'POST',
			data:     body,
			dataType: 'json',
		} );
	}

	function showFeedback( msg, isError ) {
		$feedback
			.removeClass( 'notice notice-success notice-error' )
			.addClass( 'notice ' + ( isError ? 'notice-error' : 'notice-success' ) )
			.css( { padding: '8px 12px', borderLeftWidth: '4px' } )
			.html( '<p style="margin:0;">' + escapeHtml( msg ) + '</p>' )
			.show();
	}

	function escapeHtml( str ) {
		return String( str == null ? '' : str )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	// -------------------------------------------------------------------------
	// Wire events
	// -------------------------------------------------------------------------

	$( function () {
		cacheEls();
		if ( ! $modal.length ) {
			return;
		}
		resetModal();
		$modal.hide();

		$( document ).on( 'click', '.gg-booking-open-manual-book[data-client-id]', function ( e ) {
			e.preventDefault();
			openFromClientBtn( $( this ) );
		} );

		$( document ).on( 'click', '.gg-booking-open-manual-book-blank', function ( e ) {
			e.preventDefault();
			window.ggOpenManualBookBlank();
		} );

		$( document ).on( 'click', '#gg-booking-manual-book-close, #gg-booking-mb-cancel', function ( e ) {
			e.preventDefault();
			closeModal();
		} );

		$modal.on( 'click', '.gg-booking-admin-modal__overlay', function ( e ) {
			if ( e.target === e.currentTarget ) {
				closeModal();
			}
		} );

		$clientSearch.on( 'input', onClientSearch );
		$clientSuggest.on( 'click', '.gg-booking-mb-client-result', onClientPick );

		$classSelect.on( 'change', onClassChange );
		$sessionSelect.on( 'change', onSessionChange );
		$includePast.on( 'change', onClassChange );

		$( document ).on( 'change', 'input[name="gg_mb_payment"]', updatePaymentRowVisibility );
		$compPkg.on( 'change', syncCompQtyField );

		$invoiceToggle.on( 'click', function () {
			state.invoiceMode = ! state.invoiceMode;

			if ( state.invoiceMode ) {
				$invoicePanel.show();
				$invoiceToggle.text( cfg.i18n.backToBooking );
				$submit.text( cfg.i18n.createInvoice );

				if ( '' === $invoiceAmount.val() ) {
					var price = parseFloat( state.dropin_price );
					if ( price >= 0.50 ) {
						$invoiceAmount.val( price.toFixed( 2 ) );
					}
				}

				if ( '' === $invoiceDesc.val() ) {
					var sessionLabel = state.sessionLabel ||
						$sessionSelect.find( 'option:selected' ).text().replace( /\s*\(.*\)$/, '' ).trim();
					if ( sessionLabel ) {
						$invoiceDesc.val( sessionLabel );
					}
				}
			} else {
				$invoicePanel.hide();
				$invoiceToggle.text( cfg.i18n.createInvoice );
				$submit.text( cfg.i18n.bookClient );
			}
		} );

		$submit.on( 'click', onSubmit );
	} );
} )( jQuery );
