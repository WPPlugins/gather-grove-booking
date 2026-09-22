/**
 * Class Category — colour picker inside the term Quick Edit panel.
 *
 * WordPress does NOT populate custom fields in the inline (Quick Edit) editor,
 * and a wp-color-picker initialised at page load clones into broken markup when
 * the inline row is duplicated. So we override inlineEditTax.edit to, after WP's
 * own handler has built + revealed the edit row:
 *   1. read the row's current colour from the Color column's data attribute,
 *   2. seed the Quick Edit input with it, and
 *   3. spin up wp-color-picker on the freshly-cloned (still plain) input with
 *      the Gather Grove curated palette.
 *
 * The Quick Edit input deliberately uses a DIFFERENT class
 * (.gg-booking-category-color-quickedit) than the Add/Edit form pickers so the
 * page-load init in ClassCategoryColorMeta never touches the hidden template
 * field (which would clone into dead markup).
 */
( function ( $ ) {
	'use strict';

	if ( typeof inlineEditTax === 'undefined' || ! window.gatherGroveCategoryQuickEdit ) {
		return;
	}

	var cfg    = window.gatherGroveCategoryQuickEdit;
	var wpEdit = inlineEditTax.edit;

	inlineEditTax.edit = function ( id ) {
		// Let WordPress build + show the inline edit row first.
		wpEdit.apply( this, arguments );

		var termId = 0;
		if ( 'object' === typeof id ) {
			termId = parseInt( this.getId( id ), 10 );
		}
		if ( ! termId ) {
			return;
		}

		var $editRow = $( '#edit-' + termId );
		var $srcRow  = $( '#tag-' + termId );
		if ( ! $editRow.length ) {
			return;
		}

		// Read straight from the attribute (not .data()) to dodge jQuery's
		// type-coercion / caching on hex-looking strings.
		var color = $srcRow.find( '.gg-cat-color-value' ).attr( 'data-color' );
		if ( ! color ) {
			color = cfg.defaultColor;
		}

		var $input = $editRow.find( '.gg-booking-category-color-quickedit' );
		if ( ! $input.length ) {
			return;
		}

		// Seed the value BEFORE init so the picker swatch reflects it, then
		// mount the picker (the input is visible by now, so sizing is correct).
		$input.val( color );
		$input.wpColorPicker( { palettes: cfg.palette } );

		// Flag populate as done so the save handler trusts the field value.
		$editRow.find( '.gg-cat-qe-ready' ).val( '1' );
	};
}( jQuery ) );
