/**
 * Gather Grove — the client's notification channels grid (rule 188).
 *
 * The account dashboard's Notifications panel: one row per category, one
 * column per channel (Email, In your account), and under each row a
 * drill-down of its messages. This script only keeps the boxes in step and
 * posts them — the server (ClientChannels) decides what is stored and
 * ignores locked cells and essential email.
 *
 *   - A category box flips every unlocked message box in its column.
 *   - A message box re-derives its category box: all on → on, all off →
 *     off, a mix → indeterminate (the category keeps its saved value, the
 *     messages carry the difference).
 *   - "Choose message by message" opens / closes the row's list.
 *   - Save posts { categories: { cat: { channel: bool } }, messages: { id:
 *     { channel: bool } } } to the panel's data-rest-url with its nonce.
 *
 * Also exposed as window.gatherGroveBooking.notificationChannels.{ init,
 * payload } for tests.
 */
( function () {
	'use strict';

	var NS = window.gatherGroveBooking = window.gatherGroveBooking || {};

	function forEach( list, fn ) {
		Array.prototype.forEach.call( list, fn );
	}

	function messageBoxes( form, category, channel ) {
		return form.querySelectorAll(
			'.gg-notif-channels__msg[data-category="' + category + '"][data-channel="' + channel + '"]'
		);
	}

	function categoryBox( form, category, channel ) {
		return form.querySelector(
			'.gg-notif-channels__cat[data-category="' + category + '"][data-channel="' + channel + '"]'
		);
	}

	/** Re-derive one category box from its unlocked message boxes. */
	function recompute( form, category, channel ) {
		var box = categoryBox( form, category, channel );
		if ( ! box || box.disabled ) {
			return;
		}
		var on = 0;
		var total = 0;
		forEach( messageBoxes( form, category, channel ), function ( m ) {
			if ( m.disabled ) {
				return;
			}
			total += 1;
			if ( m.checked ) {
				on += 1;
			}
		} );
		if ( 0 === total ) {
			box.indeterminate = false;
			return;
		}
		if ( on === total ) {
			box.indeterminate = false;
			box.checked = true;
		} else if ( 0 === on ) {
			box.indeterminate = false;
			box.checked = false;
		} else {
			box.indeterminate = true;
			box.checked = '1' === box.getAttribute( 'data-initial' );
		}
	}

	/** What Save sends. Locked (disabled) boxes are never sent. */
	function payload( form ) {
		var out = { categories: {}, messages: {} };
		forEach( form.querySelectorAll( '.gg-notif-channels__cat' ), function ( box ) {
			if ( box.disabled ) {
				return;
			}
			var cat = box.getAttribute( 'data-category' );
			var ch = box.getAttribute( 'data-channel' );
			out.categories[ cat ] = out.categories[ cat ] || {};
			out.categories[ cat ][ ch ] = box.indeterminate
				? '1' === box.getAttribute( 'data-initial' )
				: !! box.checked;
		} );
		forEach( form.querySelectorAll( '.gg-notif-channels__msg' ), function ( box ) {
			if ( box.disabled ) {
				return;
			}
			var id = box.getAttribute( 'data-message' );
			var ch = box.getAttribute( 'data-channel' );
			out.messages[ id ] = out.messages[ id ] || {};
			out.messages[ id ][ ch ] = !! box.checked;
		} );
		return out;
	}

	function say( form, text, isError ) {
		var el = form.querySelector( '.gg-notif-channels__feedback' );
		if ( ! el ) {
			return;
		}
		el.textContent = text;
		el.classList.toggle( 'gg-notif-channels__feedback--error', !! isError );
	}

	function save( form, button ) {
		var url = form.getAttribute( 'data-rest-url' );
		if ( ! url || 'function' !== typeof window.fetch ) {
			return Promise.resolve( null );
		}
		button.disabled = true;
		say( form, '', false );
		return window.fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': form.getAttribute( 'data-rest-nonce' ) || ''
			},
			body: JSON.stringify( payload( form ) )
		} )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( result ) {
				var ok = !! ( result && result.success );
				if ( ok ) {
					// The saved values are the new baseline for "mixed".
					forEach( form.querySelectorAll( '.gg-notif-channels__cat' ), function ( box ) {
						if ( ! box.indeterminate ) {
							box.setAttribute( 'data-initial', box.checked ? '1' : '0' );
						}
					} );
				}
				if ( ok && result.confirm_pending ) {
					// News & offers by email waits for the person's click on
					// the confirmation email: show it off, with the reason.
					forEach( form.querySelectorAll( '.gg-notif-channels__cat[data-category="news"][data-channel="email"]' ), function ( box ) {
						box.checked = false;
						box.setAttribute( 'data-initial', '0' );
					} );
					say( form, String( result.message || '' ), false );
					return result;
				}
				say( form, ok ? form.getAttribute( 'data-saved' ) : form.getAttribute( 'data-error' ), ! ok );
				return result;
			} )
			.catch( function () {
				say( form, form.getAttribute( 'data-error' ), true );
				return null;
			} )
			.then( function ( result ) {
				button.disabled = false;
				return result;
			} );
	}

	function bind( form ) {
		if ( form.getAttribute( 'data-gg-bound' ) ) {
			return;
		}
		form.setAttribute( 'data-gg-bound', '1' );

		// First paint: show "mixed" where the messages differ.
		forEach( form.querySelectorAll( '.gg-notif-channels__cat' ), function ( box ) {
			recompute( form, box.getAttribute( 'data-category' ), box.getAttribute( 'data-channel' ) );
		} );

		form.addEventListener( 'change', function ( e ) {
			var t = e.target;
			if ( ! t || ! t.classList ) {
				return;
			}
			if ( t.classList.contains( 'gg-notif-channels__cat' ) ) {
				t.indeterminate = false;
				forEach( messageBoxes( form, t.getAttribute( 'data-category' ), t.getAttribute( 'data-channel' ) ), function ( m ) {
					if ( ! m.disabled ) {
						m.checked = t.checked;
					}
				} );
			} else if ( t.classList.contains( 'gg-notif-channels__msg' ) ) {
				recompute( form, t.getAttribute( 'data-category' ), t.getAttribute( 'data-channel' ) );
			}
		} );

		form.addEventListener( 'click', function ( e ) {
			var more = e.target && e.target.closest ? e.target.closest( '.gg-notif-channels__more' ) : null;
			if ( more ) {
				var list = document.getElementById( more.getAttribute( 'aria-controls' ) );
				var open = 'true' !== more.getAttribute( 'aria-expanded' );
				more.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				if ( list ) {
					list.hidden = ! open;
				}
				return;
			}
			var btn = e.target && e.target.closest ? e.target.closest( '.gg-notif-channels__save' ) : null;
			if ( btn ) {
				e.preventDefault();
				save( form, btn );
			}
		} );
	}

	function init( root ) {
		forEach( ( root || document ).querySelectorAll( '.gg-notif-channels' ), bind );
	}

	NS.notificationChannels = { init: init, payload: payload, save: save };

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			init( document );
		} );
	} else {
		init( document );
	}
} )();
