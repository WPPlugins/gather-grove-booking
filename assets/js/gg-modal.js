/**
 * GGModal — the generic Gather Grove modal host (Modal Arc, Phase 3a PR-A1a).
 *
 * A single, accessible, reusable popup any widget can open. Booking, login,
 * and appointment flows all mount their content inside it rather than forking
 * their own modal chrome.
 *
 * Public API (window.GGModal):
 *   GGModal.open({
 *     content:  '<html string>' | HTMLElement,   // inline content, OR…
 *     url:      '/wp-json/gather-grove/v1/booking-form?…',
 *                                                 // …or fetch the markup from
 *                                                 //    this site's own REST
 *                                                 //    route. Same-origin only;
 *                                                 //    no external service.
 *     title:    'Book Sunrise Vinyasa',           // dialog heading (a11y label)
 *     width:    'narrow' | 'medium' | 'wide',     // 480 / 720 / 920px (default medium)
 *     onMount:  function ( bodyEl ) {},           // after content is in the DOM
 *     onClose:  function () {},                    // after the modal closes
 *   });
 *   GGModal.close();
 *   GGModal.setBusy( bool );        // toggles a loading veil (e.g. during submit)
 *   GGModal.announce( 'text' );     // polite SR announcement (success states)
 *
 * Design (Decision 4.B): 720px centered modal on desktop; a slide-up
 * bottom-sheet at ≤768px (grab handle + sticky footer, CSS-driven). ESC +
 * overlay-click + the X close it; focus is trapped inside and restored to the
 * trigger on close; body scroll is locked while open.
 *
 * No dependencies. Strings are passed in by callers (already translated).
 */
( function () {
	'use strict';

	// "Close" in the site language: core's (gatherGrove) or the booking
	// config's i18n, read when the modal is built (both localize before then).
	function closeLabel() {
		var g = window.gatherGrove, b = window.gatherGroveBooking;
		return ( g && g.i18n && g.i18n.close ) || ( b && b.i18n && b.i18n.close ) || 'Close';
	}

	var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

	var state = {
		root:        null,  // the persistent overlay element
		dialog:      null,
		body:        null,
		titleEl:     null,
		live:        null,
		veil:        null,
		lastFocus:   null,  // element to restore focus to on close
		open:        false,
		onClose:     null,
		keydown:     null,
	};

	function build() {
		if ( state.root ) { return; }

		var overlay = document.createElement( 'div' );
		overlay.className = 'gg-modal-overlay';
		overlay.setAttribute( 'hidden', '' );

		var dialog = document.createElement( 'div' );
		dialog.className = 'gg-modal';
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );
		dialog.setAttribute( 'aria-labelledby', 'gg-modal-title' );

		// Mobile grab handle (bottom-sheet affordance). It's a real button so
		// it's reachable + announced, not just decoration.
		var handle = document.createElement( 'button' );
		handle.type = 'button';
		handle.className = 'gg-modal__handle';
		handle.setAttribute( 'aria-label', closeLabel() );

		var header = document.createElement( 'div' );
		header.className = 'gg-modal__header';

		var title = document.createElement( 'h2' );
		title.className = 'gg-modal__title';
		title.id = 'gg-modal-title';

		var close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'gg-modal__close';
		close.setAttribute( 'aria-label', closeLabel() );
		// Stroke-SVG X — the canonical GG close glyph (no font line-box
		// whitespace, scales via the icon size, inherits currentColor).
		close.innerHTML = '<svg class="gg-modal__close-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6 18 18M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';

		header.appendChild( title );
		header.appendChild( close );

		var body = document.createElement( 'div' );
		body.className = 'gg-modal__body';

		var veil = document.createElement( 'div' );
		veil.className = 'gg-modal__veil';
		veil.setAttribute( 'hidden', '' );

		var live = document.createElement( 'div' );
		live.className = 'gg-modal__live screen-reader-text';
		live.setAttribute( 'aria-live', 'polite' );
		live.setAttribute( 'role', 'status' );

		dialog.appendChild( handle );
		dialog.appendChild( header );
		dialog.appendChild( body );
		dialog.appendChild( veil );
		dialog.appendChild( live );
		overlay.appendChild( dialog );
		document.body.appendChild( overlay );

		// Dismissal wiring.
		overlay.addEventListener( 'mousedown', function ( e ) {
			// Only when the click STARTS on the overlay itself — guards against a
			// drag that began inside the dialog and released on the backdrop.
			if ( e.target === overlay ) { close_modal(); }
		} );
		close.addEventListener( 'click', close_modal );
		handle.addEventListener( 'click', close_modal );

		state.root    = overlay;
		state.dialog  = dialog;
		state.body    = body;
		state.titleEl = title;
		state.live    = live;
		state.veil    = veil;
	}

	function trapFocus( e ) {
		if ( 'Tab' !== e.key ) { return; }
		var nodes = state.dialog.querySelectorAll( FOCUSABLE );
		var list  = [];
		for ( var i = 0; i < nodes.length; i++ ) {
			if ( nodes[ i ].offsetParent !== null || nodes[ i ] === document.activeElement ) {
				list.push( nodes[ i ] );
			}
		}
		if ( ! list.length ) { return; }
		var first = list[ 0 ];
		var last  = list[ list.length - 1 ];
		if ( e.shiftKey && document.activeElement === first ) {
			e.preventDefault();
			last.focus();
		} else if ( ! e.shiftKey && document.activeElement === last ) {
			e.preventDefault();
			first.focus();
		}
	}

	function onKeydown( e ) {
		if ( 'Escape' === e.key ) {
			e.preventDefault();
			close_modal();
			return;
		}
		trapFocus( e );
	}

	function focusFirst() {
		var target = state.dialog.querySelector( '.gg-modal__body ' + FOCUSABLE )
			|| state.dialog.querySelector( '.gg-modal__close' );
		if ( target ) { target.focus(); }
	}

	function setContent( opts ) {
		if ( opts.content instanceof window.HTMLElement ) {
			state.body.innerHTML = '';
			state.body.appendChild( opts.content );
		} else if ( 'string' === typeof opts.content ) {
			state.body.innerHTML = opts.content;
		}
		if ( 'function' === typeof opts.onMount ) {
			opts.onMount( state.body );
		}
	}

	function fetchContent( opts ) {
		setBusy( true );
		state.body.innerHTML = '';
		fetch( opts.url, { credentials: 'same-origin', headers: opts.headers || {} } )
			.then( function ( r ) { return r.text(); } )
			.then( function ( html ) {
				setBusy( false );
				state.body.innerHTML = html;
				if ( 'function' === typeof opts.onMount ) { opts.onMount( state.body ); }
				focusFirst();
			} )
			.catch( function () {
				setBusy( false );
				state.body.innerHTML = '<p class="gg-modal__error">' + ( opts.errorText || 'Could not load. Please try again.' ) + '</p>';
			} );
	}

	// The palette custom properties a per-placement palette emits (the core
	// PaletteControls seam): the canonical categorized --gg-color-* set Booking's
	// widget CSS now reads (token-vocab convergence retired the short flat names).
	// Read off the opening widget and re-applied to the dialog so a body-mounted
	// modal recolors to match the widget that opened it.
	var GG_PALETTE_VARS = [
		'--gg-color-primary', '--gg-color-primary-strong', '--gg-color-primary-soft',
		'--gg-color-secondary', '--gg-color-accent', '--gg-color-accent-soft',
		'--gg-color-text', '--gg-color-text-muted', '--gg-color-background',
		'--gg-color-border'
	];

	// Reads the RESOLVED --gg-* palette custom properties off an element (the
	// originating widget wrapper). Inherit → the page/studio values (a no-op
	// visually); a named palette → that palette's values (the seam set them
	// inline on the wrapper). Returns a { '--gg-…': 'value' } map of the
	// non-empty ones, for passing to open() as opts.paletteVars.
	function readPaletteVars( el ) {
		var out = {};
		if ( ! el || ! window.getComputedStyle ) { return out; }
		var cs = window.getComputedStyle( el );
		GG_PALETTE_VARS.forEach( function ( prop ) {
			var val = cs.getPropertyValue( prop );
			if ( val && val.trim() ) { out[ prop ] = val.trim(); }
		} );
		return out;
	}

	function open( opts ) {
		opts = opts || {};
		build();

		state.lastFocus = document.activeElement;
		state.onClose   = ( 'function' === typeof opts.onClose ) ? opts.onClose : null;

		state.titleEl.textContent = opts.title || '';
		state.titleEl.style.display = opts.title ? '' : 'none';

		// Optional dialogClass: a consumer can co-class the dialog (e.g. the
		// LoginWidget passes 'gg-booking-login-modal') so its per-instance Style
		// controls + behaviour delegation can target `.gg-modal.<dialogClass>`.
		state.dialog.className = 'gg-modal gg-modal--' + ( opts.width || 'medium' )
			+ ( opts.dialogClass ? ' ' + opts.dialogClass : '' );

		// Optional palette: the opener passes the firing widget's resolved --gg-*
		// vars (see readPaletteVars). Set them on the dialog so the WHOLE modal —
		// chrome AND fetched content — matches that widget's per-placement palette
		// instead of falling back to the page/studio brand. Cleared each open so a
		// previous opener's palette never leaks into the next.
		if ( state.paletteProps ) {
			state.paletteProps.forEach( function ( p ) { state.dialog.style.removeProperty( p ); } );
		}
		state.paletteProps = [];
		if ( opts.paletteVars ) {
			Object.keys( opts.paletteVars ).forEach( function ( p ) {
				if ( opts.paletteVars[ p ] ) {
					state.dialog.style.setProperty( p, opts.paletteVars[ p ] );
					state.paletteProps.push( p );
				}
			} );
		}

		// Optional vertical position. Default is centered; 'top' anchors the
		// dialog near the top of the viewport (desktop). On mobile the
		// bottom-sheet layout governs regardless.
		if ( 'top' === opts.position ) {
			state.root.classList.add( 'gg-modal-overlay--top' );
		} else {
			state.root.classList.remove( 'gg-modal-overlay--top' );
		}

		// Optional style scope: a consumer can pass the originating widget's
		// Elementor element-id class (e.g. 'elementor-element-a1b2c3') so the
		// body-mounted modal inherits that widget's per-instance Style CSS,
		// which is emitted scoped to `.elementor-element-{id} …`. Reset each
		// open so a previous consumer's scope never leaks into the next.
		state.body.className = 'gg-modal__body' + ( opts.panelClass ? ' ' + opts.panelClass : '' );

		if ( opts.url ) {
			fetchContent( opts );
		} else {
			setContent( opts );
		}

		state.root.removeAttribute( 'hidden' );
		// Force reflow so the open transition runs from the hidden state.
		void state.root.offsetWidth;
		state.root.classList.add( 'is-open' );
		document.documentElement.classList.add( 'gg-modal-lock' );
		document.body.classList.add( 'gg-modal-lock' );

		state.keydown = onKeydown;
		document.addEventListener( 'keydown', state.keydown, true );
		state.open = true;

		if ( ! opts.url ) { focusFirst(); }
	}

	function close_modal() {
		if ( ! state.open ) { return; }
		state.open = false;

		state.root.classList.remove( 'is-open' );
		document.documentElement.classList.remove( 'gg-modal-lock' );
		document.body.classList.remove( 'gg-modal-lock' );
		document.removeEventListener( 'keydown', state.keydown, true );

		// Let the close transition finish before hiding + clearing.
		window.setTimeout( function () {
			if ( state.open ) { return; } // re-opened during the transition
			state.root.setAttribute( 'hidden', '' );
			state.body.innerHTML = '';
			setBusy( false );
		}, 300 );

		if ( state.lastFocus && 'function' === typeof state.lastFocus.focus ) {
			state.lastFocus.focus();
		}
		var cb = state.onClose;
		state.onClose = null;
		if ( cb ) { cb(); }
	}

	function setBusy( busy ) {
		if ( ! state.veil ) { return; }
		if ( busy ) {
			state.veil.removeAttribute( 'hidden' );
		} else {
			state.veil.setAttribute( 'hidden', '' );
		}
	}

	function announce( text ) {
		if ( state.live ) { state.live.textContent = String( text || '' ); }
	}

	window.GGModal = {
		open:     open,
		close:    close_modal,
		setBusy:  setBusy,
		announce: announce,
		// Exposed so consumers can target the live body (e.g. re-query inputs).
		getBody:  function () { return state.body; },
		isOpen:   function () { return state.open; },
		// Reads the originating widget's --gg-* palette vars to pass as
		// open({ paletteVars }) so the modal matches that widget's palette.
		readPaletteVars: readPaletteVars,
	};
} )();
