/**
 * Gather Grove — Quick Edit enrichment (image pickers + optional description).
 *
 * WordPress does not auto-populate custom Quick Edit fields, so when the inline
 * editor opens we fetch the current values by AJAX and fill them in, then flip
 * a `gg_qe_ready` flag the PHP save handler checks (so a failed populate can't
 * clobber the saved description / images). Each `.gg-qe-field--image` block is a
 * self-contained picker (key on `data-gg-qe-image`) opening the standard
 * wp.media frame — the same code drives one image (Featured only) or many
 * (Classes show Featured + Flyer).
 *
 * Config rides on `window.gatherGroveQuickEdit` (ajaxUrl, nonce, i18n).
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.inlineEditPost === 'undefined' || typeof window.gatherGroveQuickEdit === 'undefined' ) {
		return;
	}

	var cfg  = window.gatherGroveQuickEdit;
	var i18n = cfg.i18n || {};

	// ---------------------------------------------------------------------
	// Hook WP's Quick Edit open. inlineEditPost.edit() builds + reveals the
	// inline row (#edit-{id}); we run after it to populate our fields.
	// ---------------------------------------------------------------------
	var wpEdit = window.inlineEditPost.edit;
	window.inlineEditPost.edit = function ( id ) {
		wpEdit.apply( this, arguments );

		var postId = 0;
		if ( typeof id === 'object' ) {
			postId = parseInt( this.getId( id ), 10 );
		}
		if ( ! postId ) {
			return;
		}

		var $row = $( '#edit-' + postId );
		if ( ! $row.length ) {
			return;
		}
		populate( $row, postId );
	};

	function populate( $row, postId ) {
		var $ready = $row.find( '.gg-qe-ready' );
		$ready.val( '0' );

		$.post( cfg.ajaxUrl, {
			action:  'gather_grove_quick_edit_get',
			nonce:   cfg.nonce,
			post_id: postId
		} ).done( function ( res ) {
			if ( ! res || ! res.success || ! res.data ) {
				return;
			}
			var d      = res.data;
			var images = d.images || {};

			$row.find( '.gg-qe-description' ).val( d.description || '' );

			// One picker block per image slot — fill each by its key.
			$row.find( '.gg-qe-field--image' ).each( function () {
				var $field = $( this );
				var key    = $field.attr( 'data-gg-qe-image' );
				var img    = ( key && images[ key ] ) ? images[ key ] : {};
				$field.find( '.gg-qe-image-id' ).val( img.id || '' );
				renderPreview( $field, img.url || '' );
			} );

			// Mark ready only after a successful fill — the save handler keys
			// on this to know our fields hold real values.
			$ready.val( '1' );
		} );
	}

	function renderPreview( $field, url ) {
		var $preview = $field.find( '.gg-qe-image__preview' );
		var $set     = $field.find( '.gg-qe-image__set' );
		var $remove  = $field.find( '.gg-qe-image__remove' );

		if ( url ) {
			$preview.html( '<img src="' + url + '" alt="">' );
			$set.text( i18n.changeImage || 'Change image' );
			$remove.show();
		} else {
			$preview.empty();
			$set.text( i18n.setImage || 'Set image' );
			$remove.hide();
		}
	}

	// ---------------------------------------------------------------------
	// Image media frame. Delegated — the inline row is rebuilt on each Quick
	// Edit open, so we can't bind to a specific element. A fresh frame per
	// click keeps each picker scoped to its own image slot.
	// ---------------------------------------------------------------------
	var frame = null;

	$( document ).on( 'click', '.gg-qe-image__set', function ( e ) {
		e.preventDefault();
		var $field = $( this ).closest( '.gg-qe-field--image' );

		if ( frame ) {
			frame.off( 'select' );
		}
		frame = window.wp.media( {
			title:    $field.attr( 'data-frame-title' ) || i18n.frameTitle || 'Select Image',
			button:   { text: i18n.frameButton || 'Use this image' },
			library:  { type: 'image' },
			multiple: false
		} );

		frame.on( 'select', function () {
			var att = frame.state().get( 'selection' ).first().toJSON();
			var url = att.sizes && att.sizes.thumbnail ? att.sizes.thumbnail.url : att.url;
			$field.find( '.gg-qe-image-id' ).val( att.id );
			renderPreview( $field, url );
		} );

		frame.open();
	} );

	$( document ).on( 'click', '.gg-qe-image__remove', function ( e ) {
		e.preventDefault();
		var $field = $( this ).closest( '.gg-qe-field--image' );
		$field.find( '.gg-qe-image-id' ).val( '' );
		renderPreview( $field, '' );
	} );

} )( jQuery );
