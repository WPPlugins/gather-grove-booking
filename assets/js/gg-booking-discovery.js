/**
 * Class Discovery widget — live filtering (Discovery arc D2).
 *
 * Re-queries the classes-fragment REST endpoint as the visitor changes facets
 * (dropdowns or tag pills) or types in search, and swaps the results grid in
 * place. Mirrors the Schedule widget's D1 live-filter pattern: debounced search,
 * change-on-select, an AbortController stale-response guard, and deep-linkable
 * URL params so a filtered view is shareable + survives back/forward.
 *
 * The filter bar is a GET <form>, so with JS off it still works via page
 * reload; this script intercepts it for live updates. The opt-in card Book
 * button is handled by the core script's delegated a[data-gg-modal] handler.
 */
( function () {
	'use strict';

	var searchTimer;

	function init() {
		// Facet dropdowns — refetch immediately on change.
		document.addEventListener( 'change', function ( e ) {
			if ( ! e.target.name || e.target.name === 'gg_search' ) {
				return;
			}
			var form = e.target.closest( '[data-gg-discovery-filter="true"]' );
			if ( form ) {
				submitFilters( form, {} );
			}
		} );

		// Free-text search — debounced as the visitor types.
		document.addEventListener( 'input', function ( e ) {
			if ( e.target.name !== 'gg_search' ) {
				return;
			}
			var form = e.target.closest( '[data-gg-discovery-filter="true"]' );
			if ( ! form ) {
				return;
			}
			window.clearTimeout( searchTimer );
			searchTimer = window.setTimeout( function () {
				submitFilters( form, {} );
			}, 300 );
		} );

		// No-JS submit button — intercept when JS is present.
		document.addEventListener( 'submit', function ( e ) {
			var form = e.target.closest( '[data-gg-discovery-filter="true"]' );
			if ( ! form ) {
				return;
			}
			e.preventDefault();
			submitFilters( form, {} );
		} );

		// Pills / cloud tags / "clear" / pagination — all delegated; they're <a>
		// with no-JS hrefs, intercepted here for live updates.
		document.addEventListener( 'click', function ( e ) {
			// Cloud "Clear filters" reset.
			var clear = e.target.closest( '[data-gg-clear]' );
			if ( clear ) {
				var cForm = formFor( clear );
				if ( cForm ) {
					e.preventDefault();
					cForm.querySelectorAll( '.gg-booking-discovery-pill.is-active' ).forEach( function ( p ) {
						p.classList.remove( 'is-active' );
					} );
					submitFilters( cForm, {} );
				}
				return;
			}

			// A pill (grouped) or cloud tag — both carry data-gg-facet.
			var pill = e.target.closest( '.gg-booking-discovery-pill[data-gg-facet]' );
			if ( pill ) {
				var form = formFor( pill );
				if ( ! form ) {
					return;
				}
				e.preventDefault();
				var inner   = pill.closest( '.gg-booking-widget-inner' );
				var config  = inner ? ( window.ggDiscoveryWidgets || {} )[ inner.id ] : null;
				var multi   = !! ( config && config.multiSelect );
				var facet   = pill.getAttribute( 'data-gg-facet' );
				var value   = pill.getAttribute( 'data-gg-value' );
				var sel     = '.gg-booking-discovery-pill[data-gg-facet="' + facet + '"]';
				var allPill = form.querySelector( sel + '[data-gg-value="0"]' );

				if ( '0' === value ) {
					// "All" — clear this facet entirely.
					form.querySelectorAll( sel ).forEach( function ( p ) {
						p.classList.remove( 'is-active' );
					} );
					pill.classList.add( 'is-active' );
				} else if ( multi ) {
					// Multi-select OR — toggle just this tag; sync the "All" pill.
					pill.classList.toggle( 'is-active' );
					if ( allPill ) {
						if ( form.querySelector( sel + '.is-active:not([data-gg-value="0"])' ) ) {
							allPill.classList.remove( 'is-active' );
						} else {
							allPill.classList.add( 'is-active' );
						}
					}
				} else {
					// Single-select — one active term per facet (toggle off → All).
					var wasActive = pill.classList.contains( 'is-active' );
					form.querySelectorAll( sel ).forEach( function ( p ) {
						p.classList.remove( 'is-active' );
					} );
					if ( wasActive ) {
						if ( allPill ) {
							allPill.classList.add( 'is-active' );
						}
					} else {
						pill.classList.add( 'is-active' );
					}
				}
				submitFilters( form, {} );
				return;
			}

			var pageLink = e.target.closest( '.gg-booking-discovery__page-link' );
			if ( pageLink ) {
				var pForm = formFor( pageLink );
				if ( pForm ) {
					e.preventDefault();
					var url = new URL( pageLink.href, window.location.origin );
					submitFilters( pForm, { gg_page: url.searchParams.get( 'gg_page' ) || '1' } );
				}
			}
		} );
	}

	// The discovery filter form for an element inside a widget.
	function formFor( el ) {
		var widget = el.closest( '.gg-booking-discovery' );
		return widget ? widget.querySelector( '[data-gg-discovery-filter="true"]' ) : null;
	}

	// Reads the active filter state — facet <select>s (dropdown mode) or the
	// active pill/cloud tag per facet (data-gg-facet), plus search.
	function readState( form ) {
		var state = { gg_category: '', gg_type: '', gg_level: '', gg_search: '' };

		var search = form.querySelector( 'input[name="gg_search"]' );
		if ( search ) {
			state.gg_search = search.value;
		}

		[ 'gg_category', 'gg_type', 'gg_level' ].forEach( function ( name ) {
			var sel = form.querySelector( 'select[name="' + name + '"]' );
			if ( sel ) {
				state[ name ] = sel.value;
				return;
			}
			// Pills / cloud: collect every active term for this facet (one value
			// in single-select, a comma list in multi-select).
			var vals = [];
			form.querySelectorAll( '.gg-booking-discovery-pill[data-gg-facet="' + name + '"].is-active' ).forEach( function ( a ) {
				var v = a.getAttribute( 'data-gg-value' );
				if ( v && v !== '0' ) {
					vals.push( v );
				}
			} );
			state[ name ] = vals.join( ',' );
		} );

		return state;
	}

	function submitFilters( form, extra ) {
		var widget = form.closest( '.gg-booking-discovery' );
		var inner  = form.closest( '.gg-booking-widget-inner' );
		if ( ! widget || ! inner ) {
			return;
		}
		var config = ( window.ggDiscoveryWidgets || {} )[ inner.id ];
		if ( ! config ) {
			return;
		}

		var state   = readState( form );
		var results = widget.querySelector( '.gg-booking-discovery-results' );
		if ( ! results ) {
			return;
		}

		var params = {
			widget_id:            config.widgetId,
			per_page:             config.perPage,
			booking_url:          config.bookingUrl,
			book_button_behavior: config.bookButtonBehavior || 'modal',
			no_classes_text:      config.noClassesText || ''
		};

		// Card display settings forwarded verbatim (REST arg names match keys).
		var card = config.card || {};
		Object.keys( card ).forEach( function ( k ) {
			params[ k ] = card[ k ];
		} );

		// Active facet filters ('0'/'' means "All" → omit).
		[ 'gg_category', 'gg_type', 'gg_level' ].forEach( function ( k ) {
			if ( state[ k ] && state[ k ] !== '0' ) {
				params[ k ] = state[ k ];
			}
		} );
		if ( state.gg_search ) {
			params.gg_search = state.gg_search;
		}
		if ( extra.gg_page ) {
			params.gg_page = extra.gg_page;
		}

		var url = new URL( config.restUrl );
		Object.keys( params ).forEach( function ( k ) {
			if ( params[ k ] !== '' && params[ k ] !== null && params[ k ] !== undefined ) {
				url.searchParams.set( k, params[ k ] );
			}
		} );

		results.style.opacity       = '0.5';
		results.style.transition    = 'opacity 0.15s';
		results.style.pointerEvents = 'none';

		// Stale-response guard — newest query wins.
		if ( widget._ggController ) {
			widget._ggController.abort();
		}
		var controller = new AbortController();
		widget._ggController = controller;

		fetch( url.toString(), {
			headers: { 'X-WP-Nonce': config.nonce },
			credentials: 'same-origin',
			signal: controller.signal
		} )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( 'Discovery fragment fetch failed: ' + r.status );
				}
				return r.json();
			} )
			.then( function ( data ) {
				if ( data.html ) {
					results.outerHTML = data.html;
				}
				updatePageUrl( state, extra.gg_page );
			} )
			.catch( function ( err ) {
				if ( err && err.name === 'AbortError' ) {
					return;
				}
				// eslint-disable-next-line no-console
				console.error( 'GG discovery error:', err );
			} )
			.finally( function () {
				if ( widget._ggController !== controller ) {
					return;
				}
				var cur = widget.querySelector( '.gg-booking-discovery-results' );
				if ( cur ) {
					cur.style.opacity       = '';
					cur.style.pointerEvents = '';
				}
			} );
	}

	// Reflects the active filters in the page URL so the view is shareable and
	// survives back/forward. Empty facets/search are removed.
	function updatePageUrl( state, page ) {
		var pageUrl = new URL( window.location.href );
		[ 'gg_category', 'gg_type', 'gg_level' ].forEach( function ( k ) {
			if ( state[ k ] && state[ k ] !== '0' ) {
				pageUrl.searchParams.set( k, state[ k ] );
			} else {
				pageUrl.searchParams.delete( k );
			}
		} );
		if ( state.gg_search ) {
			pageUrl.searchParams.set( 'gg_search', state.gg_search );
		} else {
			pageUrl.searchParams.delete( 'gg_search' );
		}
		if ( page && String( page ) !== '1' ) {
			pageUrl.searchParams.set( 'gg_page', page );
		} else {
			pageUrl.searchParams.delete( 'gg_page' );
		}
		window.history.pushState( {}, '', pageUrl.toString() );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
