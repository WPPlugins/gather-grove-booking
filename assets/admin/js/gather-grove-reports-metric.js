/**
 * Reports — "metric over time" chart (Phase 2).
 *
 * Filter-driven companion to the self-contained Revenue Trend Hero: the studio
 * picks a metric (revenue / bookings / new clients / fill rate) and a line|bars
 * view, and the chart shows it across the page's selected date range with the
 * prior-equivalent period overlaid.
 *
 * Colors are read live from the `--gg-*` design tokens via getComputedStyle,
 * so the chart follows the studio's scheme with no localize plumbing. DOM
 * contract is `[data-role]` attributes inside `.gg-booking-metric`.
 */
( function () {
	'use strict';

	if ( typeof window.Chart === 'undefined' ) {
		return;
	}

	var config = window.gatherGroveReportsMetric || {};
	var i18n   = config.i18n || {};

	function token( name, fallback ) {
		var v = getComputedStyle( document.documentElement ).getPropertyValue( name );
		v = ( v || '' ).trim();
		return v || fallback;
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var panel = document.querySelector( '.gg-booking-metric' );
		if ( ! panel ) {
			return;
		}

		var state = {
			panel:    panel,
			canvas:   panel.querySelector( '[data-role="canvas"]' ),
			total:    panel.querySelector( '[data-role="total"]' ),
			delta:    panel.querySelector( '[data-role="delta"]' ),
			legend:   panel.querySelector( '[data-role="legend"]' ),
			empty:    panel.querySelector( '[data-role="empty"]' ),
			a11y:     panel.querySelector( '[data-role="a11y-summary"]' ),
			restUrl:  panel.dataset.restUrl,
			nonce:    panel.dataset.restNonce,
			start:    panel.dataset.start,
			end:      panel.dataset.end,
			currency: panel.dataset.currency || 'USD',
			metric:   panel.dataset.metric || 'revenue',
			view:     panel.dataset.view || 'line',
			chart:    null
		};

		wireControls( state );
		load( state );
	} );

	function wireControls( state ) {
		var select = state.panel.querySelector( '[data-role="metric"]' );
		if ( select ) {
			select.value = state.metric;
			select.addEventListener( 'change', function () {
				state.metric = select.value;
				load( state );
			} );
		}

		var btns = state.panel.querySelectorAll( '.gg-booking-metric__view-btn' );
		btns.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var next = btn.getAttribute( 'data-view' );
				if ( ! next || next === state.view ) {
					return;
				}
				btns.forEach( function ( b ) {
					var active = b === btn;
					b.classList.toggle( 'is-active', active );
					b.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
				} );
				state.view = next;
				load( state );
			} );
		} );
	}

	function load( state ) {
		if ( state.total ) {
			state.total.textContent = i18n.loading || 'Loading…';
		}
		if ( state.delta ) {
			state.delta.hidden = true;
		}
		if ( state.empty ) {
			state.empty.hidden = true;
		}

		var url = state.restUrl
			+ '?metric='   + encodeURIComponent( state.metric )
			+ '&start='    + encodeURIComponent( state.start )
			+ '&end='      + encodeURIComponent( state.end )
			+ '&view='     + encodeURIComponent( state.view )
			+ '&currency=' + encodeURIComponent( state.currency );

		fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': state.nonce } } )
			.then( function ( res ) {
				if ( ! res.ok ) {
					throw new Error( 'http ' + res.status );
				}
				return res.json();
			} )
			.then( function ( payload ) {
				render( state, payload );
			} )
			.catch( function () {
				if ( state.total ) {
					state.total.textContent = i18n.error || 'Could not load data.';
				}
				if ( state.delta ) {
					state.delta.hidden = true;
				}
			} );
	}

	function fmt( value, format, currency ) {
		var n = Number( value ) || 0;
		if ( 'currency' === format ) {
			try {
				return new Intl.NumberFormat( config.locale || undefined, {
					style: 'currency',
					currency: currency || 'USD',
					maximumFractionDigits: Math.abs( n ) >= 100 ? 0 : 2
				} ).format( n );
			} catch ( e ) {
				return '$' + Math.round( n ).toLocaleString();
			}
		}
		if ( 'percent' === format ) {
			return ( Math.round( n * 10 ) / 10 ) + '%';
		}
		return Math.round( n ).toLocaleString();
	}

	function render( state, payload ) {
		var series   = Array.isArray( payload.series ) ? payload.series : [];
		var currency = payload.currency || state.currency;
		var fmtLocal = function ( v ) { return fmt( v, payload.format, currency ); };

		if ( state.total ) {
			state.total.textContent = fmtLocal( payload.total );
		}
		if ( state.delta ) {
			var d = payload.delta_percent;
			if ( d === null || typeof d === 'undefined' ) {
				state.delta.hidden = true;
			} else {
				var up = d >= 0;
				state.delta.hidden = false;
				state.delta.textContent = ( up ? '↑' : '↓' ) + ' ' + Math.abs( d ).toFixed( 1 ) + '% ' + ( i18n.vsPrev || 'vs previous period' );
				state.delta.classList.toggle( 'is-positive', up );
				state.delta.classList.toggle( 'is-negative', ! up );
			}
		}

		if ( ! series.length ) {
			if ( state.chart ) {
				state.chart.destroy();
				state.chart = null;
			}
			if ( state.legend ) {
				state.legend.innerHTML = '';
			}
			if ( state.empty ) {
				state.empty.hidden = false;
			}
			return;
		}
		if ( state.empty ) {
			state.empty.hidden = true;
		}

		var labels     = series.map( function ( r ) { return r.date; } );
		var current    = series.map( function ( r ) { return Number( r.value ); } );
		var compSeries = ( payload.comparison && Array.isArray( payload.comparison.series ) ) ? payload.comparison.series : [];
		var comparison = labels.map( function ( _l, i ) { return compSeries[ i ] ? Number( compSeries[ i ].value ) : null; } );

		var COLORS = {
			primary:   token( '--gg-color-primary', '#254032' ),
			secondary: token( '--gg-color-secondary', '#8eb18c' ),
			grid:      token( '--gg-color-border', '#e8e3d8' ),
			axis:      token( '--gg-color-text-muted', '#6b675f' )
		};

		var isBars = 'bars' === state.view;

		var currentDataset = {
			type:            isBars ? 'bar' : 'line',
			label:           i18n.current || 'This range',
			data:            current,
			borderColor:     COLORS.primary,
			backgroundColor: isBars ? COLORS.primary : 'transparent',
			borderWidth:     isBars ? 0 : 3,
			tension:         0.25,
			pointRadius:     0,
			pointHoverRadius: 4,
			borderRadius:    isBars ? 4 : 0,
			maxBarThickness: 26,
			order:           1
		};

		// Bars view: the comparison is a side-by-side bar (Chart.js groups two
		// bar datasets automatically) — far clearer than a line floating over
		// bars. Line view: the comparison stays a dashed line (right for trends).
		var comparisonDataset = isBars
			? {
				type:            'bar',
				label:           i18n.previous || 'Previous period',
				data:            comparison,
				backgroundColor: COLORS.secondary,
				borderColor:     COLORS.secondary,
				borderWidth:     0,
				borderRadius:    4,
				maxBarThickness: 26,
				order:           2
			}
			: {
				type:            'line',
				label:           i18n.previous || 'Previous period',
				data:            comparison,
				borderColor:     COLORS.secondary,
				backgroundColor: 'transparent',
				borderWidth:     2,
				borderDash:      [ 6, 4 ],
				tension:         0.25,
				pointRadius:     0,
				pointHoverRadius: 3,
				order:           2
			};

		var datasets = [ currentDataset, comparisonDataset ];

		buildLegend( state, datasets );

		if ( state.chart ) {
			state.chart.destroy();
		}

		var ctx = state.canvas.getContext( '2d' );
		state.chart = new window.Chart( ctx, {
			type: isBars ? 'bar' : 'line',
			data: { labels: labels, datasets: datasets },
			options: {
				responsive:          true,
				maintainAspectRatio: false,
				animation:           { duration: 250 },
				interaction:         { mode: 'index', intersect: false },
				plugins: {
					legend:  { display: false },
					tooltip: {
						callbacks: {
							label: function ( c ) { return c.dataset.label + ': ' + fmtLocal( c.parsed.y ); }
						}
					}
				},
				scales: {
					x: { grid: { display: false }, ticks: { color: COLORS.axis, font: { size: 12 } } },
					y: {
						beginAtZero: true,
						grid:        { color: COLORS.grid },
						ticks:       { color: COLORS.axis, font: { size: 12 }, callback: function ( v ) { return fmtLocal( v ); } }
					}
				}
			}
		} );

		if ( state.a11y ) {
			state.a11y.textContent = ( payload.label || '' ) + ': ' + fmtLocal( payload.total );
		}
	}

	function buildLegend( state, datasets ) {
		if ( ! state.legend ) {
			return;
		}
		state.legend.innerHTML = '';
		datasets.forEach( function ( ds ) {
			var item = document.createElement( 'span' );
			item.className = 'gg-booking-metric__legend-item';
			var sw = document.createElement( 'span' );
			sw.className = 'gg-booking-metric__legend-swatch';
			var dashed = Array.isArray( ds.borderDash ) && ds.borderDash.length > 0;
			sw.style.borderTopColor = ds.borderColor;
			sw.style.borderTopStyle = dashed ? 'dashed' : 'solid';
			sw.style.borderTopWidth = '3px';
			item.appendChild( sw );
			item.appendChild( document.createTextNode( ' ' + ds.label ) );
			state.legend.appendChild( item );
		} );
	}
})();
