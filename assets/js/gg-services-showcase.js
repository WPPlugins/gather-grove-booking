/**
 * Services Showcase — frontend JS for ServicesShowcaseWidget (Modal Arc PR-A2).
 *
 * Bridges the showcase to the appointment modal host through the event bus
 * (spec §5). No tight coupling — this file never touches the modal directly;
 * it only dispatches `gather-grove-booking:open-appointment-modal`, which an
 * AppointmentBookingWidget in modal-host mode (rule 147) listens for.
 *
 * Responsibilities:
 *   1. Card click → push `#book-service=<slug>` + dispatch the open event.
 *   2. Page-load deep-link (`#book-service=<slug>`) → scroll the showcase into
 *      view, then dispatch the open event.
 *   3. Back/forward (popstate) → open or close the modal to match the hash.
 *   4. Modal close → strip the hash.
 *
 * Falls back to normal `<a href>` navigation to the service page when no modal
 * host is present or GGModal / JS is unavailable.
 */

( function () {
	'use strict';

	var HASH_PREFIX = 'book-service=';

	function hasHost() {
		return ! ! document.querySelector( '[data-gg-appointment-host]' );
	}

	function modalAvailable() {
		return typeof window.GGModal !== 'undefined';
	}

	function modalIsOpen() {
		return ! ! ( window.GGModal && window.GGModal.isOpen && window.GGModal.isOpen() );
	}

	function getServiceFromHash() {
		var hash = ( window.location.hash || '' ).replace( /^#/, '' );
		if ( hash.indexOf( HASH_PREFIX ) !== 0 ) { return ''; }
		try {
			return decodeURIComponent( hash.slice( HASH_PREFIX.length ) );
		} catch ( e ) {
			return hash.slice( HASH_PREFIX.length );
		}
	}

	function setServiceHash( slug ) {
		var target = '#' + HASH_PREFIX + encodeURIComponent( slug );
		if ( window.location.hash === target ) { return; }
		window.history.pushState( { ggService: slug }, '', target );
	}

	function clearServiceHash() {
		if ( ! getServiceFromHash() ) { return; }
		window.history.replaceState( null, '', window.location.pathname + window.location.search );
	}

	function dispatchOpen( slug, source, originEl ) {
		var detail = { serviceSlug: slug, source: source || 'showcase' };
		// Carry the opening showcase widget's resolved palette so the body-mounted
		// appointment modal matches it — including Inherit, where the showcase
		// wrapper's computed --gg-* resolve to the studio brand (the modal lives
		// outside that scope, so without this it falls back to the GG default).
		// For deep-link / popstate (no firing element) find the card by slug.
		if ( window.GGModal && typeof window.GGModal.readPaletteVars === 'function' ) {
			var el = originEl;
			if ( ! el ) {
				var sel = ( window.CSS && CSS.escape ) ? CSS.escape( slug ) : slug;
				el = document.querySelector( 'a[data-gg-service-slug="' + sel + '"]' );
			}
			var widgetEl = el && el.closest && el.closest( '.gg-booking-widget-inner' );
			if ( widgetEl ) { detail.paletteVars = window.GGModal.readPaletteVars( widgetEl ); }
		}
		document.dispatchEvent( new CustomEvent(
			'gather-grove-booking:open-appointment-modal',
			{ detail: detail }
		) );
	}

	function openService( slug, originEl ) {
		if ( ! slug ) { return; }
		setServiceHash( slug );
		dispatchOpen( slug, 'showcase', originEl );
	}

	// 1. Card click. Capture phase + stopPropagation (rule 49) so we beat
	//    Elementor Pro's instant-page link handler — these CTAs are real
	//    <a href> elements, so without this the page would navigate first.
	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( 'a[data-gg-service-slug]' );
		if ( ! link ) { return; }

		// No host / no modal runtime → let the link navigate to the service
		// page (the fallback).
		if ( ! modalAvailable() || ! hasHost() ) { return; }

		var slug = link.getAttribute( 'data-gg-service-slug' );
		if ( ! slug ) { return; }

		e.preventDefault();
		e.stopPropagation();
		openService( slug, link );
	}, true );

	// 2. Deep-link on page load.
	function bootFromHash() {
		var slug = getServiceFromHash();
		if ( ! slug || ! modalAvailable() || ! hasHost() ) { return; }

		var showcase = document.querySelector( '.gg-services-showcase-widget' );
		if ( showcase && showcase.scrollIntoView ) {
			showcase.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}
		dispatchOpen( slug, 'deeplink' );
	}

	// 3. Back / forward navigation syncs the modal to the hash.
	window.addEventListener( 'popstate', function () {
		var slug = getServiceFromHash();
		if ( slug && hasHost() && modalAvailable() ) {
			if ( ! modalIsOpen() ) {
				dispatchOpen( slug, 'popstate' );
			}
		} else if ( modalIsOpen() ) {
			window.GGModal.close();
		}
	} );

	// 4. Modal close (fired by the appointment host) → drop the hash so a
	//    later open / share is clean.
	document.addEventListener( 'gather-grove-booking:appointment-modal-closed', function () {
		clearServiceHash();
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', bootFromHash );
	} else {
		bootFromHash();
	}
} )();
