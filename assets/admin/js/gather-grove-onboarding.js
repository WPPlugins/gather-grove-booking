/* =============================================================================
 * Gather Grove — interactive product tour (v0.7.71 / rule 136)
 *
 * Lightweight tooltip walkthrough that complements the OnboardingNotice
 * checklist. The notice tells studios WHAT to set up; this tour shows them
 * WHERE each piece lives in wp-admin.
 *
 * Self-contained IIFE per rule 81 — no external dependencies, no helpers
 * borrowed from gather-grove-admin.js. Tour content lives in this file
 * (the STEPS constant below) so adding/removing steps is a one-file edit.
 *
 * Bootstrapped by `gatherGroveOnboardingTour` localized config: ajaxUrl, action,
 * nonce, state, autoStart, restartUrl. State save happens via admin-ajax
 * when the studio completes or dismisses; mid-tour navigation between
 * admin pages doesn't touch the server (we just append ?gg_tour_step=N
 * to outbound links).
 *
 * Targets reference stable wp-admin selectors (#toplevel_page_gg-booking-dashboard,
 * etc.). When a step's target isn't on the current page, the tooltip
 * centers itself and the step copy explains "click below to go there."
 * ============================================================================= */
( function () {
	'use strict';

	if ( typeof window.gatherGroveOnboardingTour === 'undefined' ) { return; }

	var CONFIG = window.gatherGroveOnboardingTour;

	// Step content. `target` is a CSS selector — when null, the tooltip
	// centers on the page; when set, the tooltip is anchored to that
	// element with a highlight ring. `link` (optional) is a "Take me
	// there" button URL; clicking advances the step counter via the URL
	// query so the tour resumes on the destination page.
	var STEPS = [
		{
			title:  '🌿 Welcome to Gather Grove',
			body:   'This 60-second tour shows you where the key controls live in your admin. You can dismiss anytime — your setup progress is tracked separately by the Getting Started checklist.',
			target: '#toplevel_page_gg-booking-dashboard',
			link:   null,
		},
		{
			title:  'Studio identity',
			body:   'Studio name, timezone, currency, and the URLs of your main pages live in Settings → General. Set these first so confirmation emails and the booking widget know how to identify your studio.',
			target: '#toplevel_page_gg-booking-dashboard',
			link:   'admin.php?page=gg-booking-settings&tab=general',
			linkLabel: 'Open General Settings',
		},
		{
			title:  'Connect Stripe',
			body:   'Settings → Payments is where you paste your Stripe keys. Until Stripe is connected, every booking is a $0 free booking — bookings still work, but no money changes hands.',
			target: null,
			link:   'admin.php?page=gg-booking-settings&tab=payments',
			linkLabel: 'Open Payment Settings',
		},
		{
			title:  'Create your first class',
			body:   'Classes are recurring sessions on your schedule. The Class editor handles recurrence rules, capacity, drop-in price, instructor + location assignments, and class-level rules (approval, group booking, private listing; the sliding scale sits under Pricing, etc.).',
			target: null,
			link:   'edit.php?post_type=ggrove_class',
			linkLabel: 'Browse Classes',
		},
		{
			title:  'Add the Schedule widget',
			body:   "Edit any Elementor page and drop in the Gather Grove Schedule widget — that's your public schedule. When a visitor clicks Book, the booking form opens in a popup right on the schedule (no page reload); the booking page stays as a fallback for direct links. The Schedule widget is the canonical model every other widget follows. The starter-page importer built a Schedule page for you on activation if you accepted it.",
			target: null,
			link:   null,
		},
		{
			title:  'Offer appointments (optional)',
			body:   "Beyond classes, you can offer time-slot services — lessons, sessions, consultations — booked one slot at a time. Create them under Services, then the Services Showcase widget displays them as cards; clicking one opens the same booking popup. The importer builds an /appointments/ page wired up for you.",
			target: null,
			link:   'edit.php?post_type=ggrove_service',
			linkLabel: 'Browse Services',
		},
		{
			title:  'Found a bug or have an idea?',
			body:   'Settings → System Status has a "🐛 Report a bug or request a feature" button, plus a one-click "Copy for Support" snapshot of your install you can paste into a ticket. This is the fastest way to reach us — we read every report.',
			target: '.gg-booking-feedback-button',
			link:   'admin.php?page=gg-booking-settings&tab=status',
			linkLabel: 'Open System Status',
		},
	];

	var currentStepIndex = 0;
	var overlay          = null;
	var tooltip          = null;
	var highlight        = null;
	var keyHandler       = null;

	function init() {
		// Resume on page load if the URL carries the step counter (the
		// "Take me there" links use this) OR if the autoStart flag from
		// the restart link is set.
		var urlStep = getUrlParam( 'gg_tour_step' );
		if ( urlStep !== null ) {
			var n = parseInt( urlStep, 10 );
			if ( ! isNaN( n ) && n >= 0 && n < STEPS.length ) {
				currentStepIndex = n;
				showStep();
				return;
			}
		}
		if ( CONFIG.autoStart ) {
			currentStepIndex = 0;
			showStep();
			return;
		}

		// Otherwise: render the launch CTA inside the OnboardingNotice if
		// the notice is on the page and the state is 'pending'.
		if ( CONFIG.state === 'pending' ) {
			injectLaunchCta();
		}
	}

	function injectLaunchCta() {
		var notice = document.querySelector( '.gg-booking-onboarding-notice' );
		if ( ! notice ) { return; }
		if ( notice.querySelector( '.gg-booking-tour-launch' ) ) { return; }

		var cta = document.createElement( 'button' );
		cta.type        = 'button';
		cta.className   = 'button gg-booking-tour-launch';
		cta.style.marginRight = '8px';
		cta.style.marginTop   = '4px';
		cta.textContent = '🎬 Take a 60-second tour';
		cta.addEventListener( 'click', function () {
			currentStepIndex = 0;
			showStep();
		} );

		// Insert before the dismiss link.
		var dismissLink = notice.querySelector( 'a[href*="gather_grove_dismiss_onboarding"]' );
		if ( dismissLink && dismissLink.parentNode ) {
			dismissLink.parentNode.insertBefore( cta, dismissLink );
		} else {
			notice.appendChild( cta );
		}
	}

	function showStep() {
		var step = STEPS[ currentStepIndex ];
		if ( ! step ) {
			finishTour( 'completed' );
			return;
		}

		ensureOverlay();
		ensureTooltip();
		positionTooltip( step );
		renderTooltipContent( step );
		bindKeyHandler();
	}

	function ensureOverlay() {
		if ( overlay ) { return; }
		overlay = document.createElement( 'div' );
		overlay.className = 'gg-booking-onboarding-overlay';
		document.body.appendChild( overlay );
		overlay.addEventListener( 'click', function ( e ) {
			// Clicking outside the tooltip = dismiss.
			if ( e.target === overlay ) { finishTour( 'dismissed' ); }
		} );
	}

	function ensureTooltip() {
		if ( tooltip ) { return; }
		tooltip = document.createElement( 'div' );
		tooltip.className = 'gg-booking-onboarding-tooltip';
		tooltip.setAttribute( 'role', 'dialog' );
		tooltip.setAttribute( 'aria-modal', 'true' );
		document.body.appendChild( tooltip );
	}

	function positionTooltip( step ) {
		clearHighlight();

		var targetEl = step.target ? document.querySelector( step.target ) : null;

		if ( targetEl ) {
			var rect = targetEl.getBoundingClientRect();

			// Highlight ring around the target.
			highlight = document.createElement( 'div' );
			highlight.className = 'gg-booking-onboarding-highlight';
			highlight.style.left   = ( rect.left + window.scrollX - 6 ) + 'px';
			highlight.style.top    = ( rect.top  + window.scrollY - 6 ) + 'px';
			highlight.style.width  = ( rect.width  + 12 ) + 'px';
			highlight.style.height = ( rect.height + 12 ) + 'px';
			document.body.appendChild( highlight );

			// Position tooltip to the right of the target (or below if no room).
			var tipX = rect.right + window.scrollX + 16;
			var tipY = rect.top   + window.scrollY;

			if ( tipX + 360 > window.innerWidth ) {
				// Falls off the right edge — render below the target instead.
				tipX = Math.max( 12, rect.left + window.scrollX );
				tipY = rect.bottom + window.scrollY + 16;
			}

			tooltip.style.position = 'absolute';
			tooltip.style.left = tipX + 'px';
			tooltip.style.top  = tipY + 'px';
			tooltip.style.transform = '';
		} else {
			// No target — center on the viewport.
			tooltip.style.position = 'fixed';
			tooltip.style.left = '50%';
			tooltip.style.top  = '50%';
			tooltip.style.transform = 'translate(-50%, -50%)';
		}
	}

	function clearHighlight() {
		if ( highlight && highlight.parentNode ) {
			highlight.parentNode.removeChild( highlight );
		}
		highlight = null;
	}

	function renderTooltipContent( step ) {
		var stepNum   = currentStepIndex + 1;
		var totalSteps = STEPS.length;
		var isFirst   = currentStepIndex === 0;
		var isLast    = currentStepIndex === totalSteps - 1;

		tooltip.innerHTML = '';

		var header = document.createElement( 'div' );
		header.className = 'gg-booking-onboarding-tooltip__header';
		header.innerHTML = '<span class="gg-booking-onboarding-tooltip__step">Step ' + stepNum + ' of ' + totalSteps + '</span>';
		var close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'gg-booking-onboarding-tooltip__close';
		close.setAttribute( 'aria-label', 'Close tour' );
		close.innerHTML = '&times;';
		close.addEventListener( 'click', function () { finishTour( 'dismissed' ); } );
		header.appendChild( close );
		tooltip.appendChild( header );

		var title = document.createElement( 'h3' );
		title.className = 'gg-booking-onboarding-tooltip__title';
		title.textContent = step.title;
		tooltip.appendChild( title );

		var body = document.createElement( 'p' );
		body.className = 'gg-booking-onboarding-tooltip__body';
		body.textContent = step.body;
		tooltip.appendChild( body );

		var footer = document.createElement( 'div' );
		footer.className = 'gg-booking-onboarding-tooltip__footer';

		if ( step.link ) {
			var linkBtn = document.createElement( 'a' );
			linkBtn.className = 'button button-primary gg-booking-onboarding-tooltip__cta';
			linkBtn.textContent = step.linkLabel || 'Take me there';
			// Carry the NEXT step counter so the tour auto-resumes on the
			// destination page.
			linkBtn.href = appendQueryArg( step.link, 'gg_tour_step', String( currentStepIndex + 1 ) );
			footer.appendChild( linkBtn );
		}

		if ( ! isFirst ) {
			var prevBtn = document.createElement( 'button' );
			prevBtn.type = 'button';
			prevBtn.className = 'button gg-booking-onboarding-tooltip__prev';
			prevBtn.textContent = 'Back';
			prevBtn.addEventListener( 'click', function () {
				currentStepIndex--;
				showStep();
			} );
			footer.appendChild( prevBtn );
		}

		if ( ! isLast ) {
			var nextBtn = document.createElement( 'button' );
			nextBtn.type = 'button';
			nextBtn.className = 'button gg-booking-onboarding-tooltip__next';
			nextBtn.textContent = step.link ? 'Skip' : 'Next';
			nextBtn.addEventListener( 'click', function () {
				currentStepIndex++;
				showStep();
			} );
			footer.appendChild( nextBtn );
		} else {
			var doneBtn = document.createElement( 'button' );
			doneBtn.type = 'button';
			doneBtn.className = 'button button-primary gg-booking-onboarding-tooltip__done';
			doneBtn.textContent = 'Finish';
			doneBtn.addEventListener( 'click', function () { finishTour( 'completed' ); } );
			footer.appendChild( doneBtn );
		}

		tooltip.appendChild( footer );
	}

	function bindKeyHandler() {
		if ( keyHandler ) { return; }
		keyHandler = function ( e ) {
			if ( ! tooltip ) { return; }
			if ( 'Escape' === e.key ) { finishTour( 'dismissed' ); }
		};
		document.addEventListener( 'keydown', keyHandler );
	}

	function finishTour( state ) {
		teardownUi();
		if ( keyHandler ) {
			document.removeEventListener( 'keydown', keyHandler );
			keyHandler = null;
		}

		// Persist the state on the server. Fire-and-forget — UI is already
		// gone so the studio doesn't see the round-trip.
		var body = new URLSearchParams();
		body.append( 'action', CONFIG.action );
		body.append( 'nonce',  CONFIG.nonce );
		body.append( 'state',  state );
		fetch( CONFIG.ajaxUrl, {
			method:      'POST',
			credentials: 'same-origin',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
			body:        body.toString(),
		} ).catch( function () { /* swallow — state already saved locally on close */ } );
	}

	function teardownUi() {
		clearHighlight();
		if ( tooltip && tooltip.parentNode ) {
			tooltip.parentNode.removeChild( tooltip );
			tooltip = null;
		}
		if ( overlay && overlay.parentNode ) {
			overlay.parentNode.removeChild( overlay );
			overlay = null;
		}
	}

	function getUrlParam( name ) {
		try {
			var url = new URL( window.location.href );
			return url.searchParams.get( name );
		} catch ( e ) {
			return null;
		}
	}

	function appendQueryArg( url, name, value ) {
		var sep = url.indexOf( '?' ) === -1 ? '?' : '&';
		return url + sep + encodeURIComponent( name ) + '=' + encodeURIComponent( value );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
