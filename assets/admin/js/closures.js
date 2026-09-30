/**
 * Gather Grove — Sessions → Closures (1.202.0, rule 173).
 *
 *  - The closure form: shows the hour inputs only for "Specific hours", and
 *    only the list that belongs to the chosen scope.
 *  - The running screen: polls wp_ajax_gather_grove_closure_progress and
 *    reloads onto the result once the run has finished.
 *  - End (lift): asks before submitting — a different question when it
 *    also brings the classes back (1.211.0).
 *
 * Depends on: gatherGroveClosures (localized by Admin::enqueue_assets).
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveClosures || {};

	function syncForm( form ) {
		var allDay = form.querySelector( 'input[name="all_day"]:checked' );
		var hours  = form.querySelectorAll( '.gg-closure-hours' );
		var showHours = !! allDay && '0' === allDay.value;
		Array.prototype.forEach.call( hours, function ( input ) {
			input.hidden = ! showHours;
			input.required = showHours;
		} );

		var scope = form.querySelector( 'input[name="scope_type"]:checked' );
		var type  = scope ? scope.value : 'all';
		Array.prototype.forEach.call( form.querySelectorAll( '.gg-closure-scope__list' ), function ( list ) {
			list.hidden = list.getAttribute( 'data-scope' ) !== type;
		} );
	}

	function format( template, done, total ) {
		return String( template || '' ).replace( '%1$d', String( done ) ).replace( '%2$d', String( total ) );
	}

	function poll( box ) {
		var id    = box.getAttribute( 'data-closure-id' );
		var bar   = box.querySelector( '.gg-closure-progress__bar span' );
		var text  = box.querySelector( '.gg-closure-progress__text' );
		var body  = new window.FormData();
		body.append( 'action', 'gather_grove_closure_progress' );
		body.append( 'nonce', cfg.nonce || '' );
		body.append( 'id', id );

		window.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					return;
				}
				var data  = json.data;
				var done  = ( data.done || 0 ) + ( data.failed || 0 );
				var total = data.total || 0;
				if ( bar ) {
					bar.style.width = ( total > 0 ? Math.floor( 100 * done / total ) : 100 ) + '%';
				}
				if ( text ) {
					text.textContent = 'notifying' === data.status || ( total > 0 && done >= total )
						? ( cfg.i18n && cfg.i18n.emailing ) || ''
						: format( cfg.i18n && cfg.i18n.progress, done, total );
				}
				if ( 'running' !== data.status && 'notifying' !== data.status ) {
					window.location.reload();
					return;
				}
				window.setTimeout( function () {
					poll( box );
				}, 2500 );
			} )
			.catch( function () {
				window.setTimeout( function () {
					poll( box );
				}, 5000 );
			} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		Array.prototype.forEach.call( document.querySelectorAll( 'form.gg-closure-form' ), function ( form ) {
			syncForm( form );
			form.addEventListener( 'change', function () {
				syncForm( form );
			} );
		} );

		Array.prototype.forEach.call( document.querySelectorAll( '.gg-closure-progress[data-closure-id]' ), function ( box ) {
			window.setTimeout( function () {
				poll( box );
			}, 1500 );
		} );

		Array.prototype.forEach.call( document.querySelectorAll( 'form.gg-closure-lift' ), function ( form ) {
			form.addEventListener( 'submit', function ( event ) {
				var reopen = form.querySelector( 'input[name="reopen"]' );
				var text   = reopen && reopen.checked ? form.getAttribute( 'data-confirm-reopen' ) : form.getAttribute( 'data-confirm' );
				if ( ! window.confirm( text || '' ) ) {
					event.preventDefault();
				}
			} );
		} );
	} );
}() );
