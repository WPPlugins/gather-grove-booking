/* global gatherGroveEmailSettings, jQuery */
( function ( $ ) {
	'use strict';

	if ( typeof gatherGroveEmailSettings === 'undefined' ) {
		return;
	}

	var cfg           = gatherGroveEmailSettings;
	var currentTpl    = 'booking_confirmed';
	var debounceTimer = null;
	var DEBOUNCE_MS   = 700;

	// ── Collect current unsaved form values ──────────────────────────────────

	function collectStyleOverrides() {
		var overrides = {};

		var colorIds = [
			'header_bg_color', 'header_text_color', 'body_bg_color', 'card_bg_color',
			'body_text_color', 'link_color', 'button_bg_color', 'button_text_color',
			'footer_bg_color', 'footer_text_color'
		];
		colorIds.forEach( function ( key ) {
			var $el = $( '#gg_email_' + key );
			if ( $el.length ) {
				overrides[ key ] = $el.val();
			}
		} );

		var $radius = $( '#gg_email_button_border_radius' );
		if ( $radius.length ) {
			overrides['button_border_radius'] = $radius.val();
		}

		var $fontSize = $( '#gg_email_base_font_size' );
		if ( $fontSize.length ) {
			overrides['base_font_size'] = $fontSize.val();
		}

		var $font = $( '#gg_email_font_family' );
		if ( $font.length ) {
			overrides['font_family'] = $font.val();
		}

		var $footer = $( '#gg_email_footer_text' );
		if ( $footer.length ) {
			overrides['footer_text'] = $footer.val();
		}

		return overrides;
	}

	// ── Core preview loader ──────────────────────────────────────────────────

	function loadPreview( templateKey, $frame, $status ) {
		if ( ! $frame || ! $frame.length ) {
			return;
		}

		if ( $status ) {
			$status.text( cfg.i18n.rendering || 'Rendering…' );
		}

		var overrides = collectStyleOverrides();

		var postData = {
			action:   'gather_grove_email_preview',
			nonce:    cfg.nonce,
			template: templateKey
		};
		$.each( overrides, function ( k, v ) {
			postData[ 'style_overrides[' + k + ']' ] = v;
		} );

		// Pass unsaved template-field values for the requested template so
		// the preview reflects what the studio is typing right now, not
		// just what's been saved. PHP-side falls back to stored values for
		// any field not provided here.
		var fieldKeys = [ 'subject', 'heading', 'body', 'extra_info', 'signoff', 'cta_label', 'cta_url' ];
		fieldKeys.forEach( function ( field ) {
			var inputName = 'gather_grove_email[templates][' + templateKey + '][' + field + ']';
			var $el       = $( '[name="' + inputName + '"]' );
			if ( $el.length ) {
				postData[ 'template_overrides[' + field + ']' ] = $el.val();
			}
		} );

		$.post( cfg.ajaxUrl, postData )
			.done( function ( resp ) {
				if ( resp.success && resp.data && resp.data.html ) {
					$frame[0].srcdoc = resp.data.html;
					if ( $status ) {
						$status.text( cfg.i18n.updated || 'Updated' );
						setTimeout( function () { $status.text( '' ); }, 2000 );
					}
				} else {
					if ( $status ) {
						$status.text( cfg.i18n.error || 'Preview failed.' );
					}
				}
			} )
			.fail( function () {
				if ( $status ) {
					$status.text( cfg.i18n.error || 'Preview failed.' );
				}
			} );
	}

	function refreshStylePreview() {
		loadPreview(
			currentTpl,
			$( '#gg-booking-email-preview-frame' ),
			$( '#gg-booking-email-preview-status' )
		);
	}

	function refreshTemplatePreview( tplKey ) {
		loadPreview(
			tplKey,
			$( '#gg-booking-email-preview-frame-tpl' ),
			$( '#gg-booking-email-preview-status-tpl' )
		);
	}

	function scheduleRefresh() {
		clearTimeout( debounceTimer );
		debounceTimer = setTimeout( function () {
			refreshStylePreview();
			var $tplFrame = $( '#gg-booking-email-preview-frame-tpl' );
			if ( $tplFrame.length && $tplFrame.data( 'loaded-tpl' ) ) {
				refreshTemplatePreview( $tplFrame.data( 'loaded-tpl' ) );
			}
		}, DEBOUNCE_MS );
	}

	// ── Sub-tab switching ────────────────────────────────────────────────────

	function initSubTabs() {
		$( '.gg-booking-email-subtab' ).on( 'click', function () {
			var panel = $( this ).data( 'panel' );

			$( '.gg-booking-email-subtab' ).removeClass( 'gg-booking-email-subtab--active' );
			$( this ).addClass( 'gg-booking-email-subtab--active' );

			$( '.gg-booking-email-panel' ).hide();
			// Panel IDs are gg-booking-email-panel-* (the v0.7.133 asset rename
			// updated the markup but missed this selector — every sub-tab click
			// was hiding all panels and showing a nonexistent element).
			$( '#gg-booking-email-panel-' + panel ).show();
		} );
	}

	// ── Preview init ─────────────────────────────────────────────────────────

	function initPreview() {
		$( '#gg-booking-email-preview-refresh' ).on( 'click', function () {
			refreshStylePreview();
		} );

		$( document ).on( 'change', '#gg-booking-email-preview-template', function () {
			currentTpl = $( this ).val() || 'booking_confirmed';
			refreshStylePreview();
		} );

		$( document ).on( 'click', '.gg-booking-template-preview-btn', function ( e ) {
			e.preventDefault();
			e.stopPropagation();
			var tplKey    = $( this ).data( 'template' ) || 'booking_confirmed';
			var $tplFrame = $( '#gg-booking-email-preview-frame-tpl' );

			$tplFrame.data( 'loaded-tpl', tplKey );

			refreshTemplatePreview( tplKey );
		} );

		$( document ).on(
			'change',
			'#gg_email_font_family, #gg_email_base_font_size, #gg_email_button_border_radius',
			scheduleRefresh
		);
		$( document ).on( 'input', '#gg_email_footer_text', scheduleRefresh );
	}

	// ── WordPress color picker (with brand palette) ──────────────────────────

	function initEmailColorPickers() {
		if ( typeof $.fn.wpColorPicker !== 'function' ) {
			return;
		}
		var palette = cfg.palette || [];

		$( '.gg-booking-email-color-picker' ).wpColorPicker( {
			palettes: palette,
			change: function () {
				scheduleRefresh();
			},
			clear: function () {
				// Empty = inherit from brand (resolved to flat hex at send time).
				// Don't re-fill with a default — just refresh the preview.
				scheduleRefresh();
			}
		} );
	}

	// ── Color reset links ────────────────────────────────────────────────────

	function initColorResets() {
		$( document ).on( 'click', '.gg-booking-color-reset', function ( e ) {
			e.preventDefault();
			var targetId = $( this ).data( 'target' );
			var $input   = $( '#' + targetId );
			// "Reset to brand" = clear the override (empty), so the field inherits
			// the brand color again. Trigger the color picker's own Clear control.
			$input.closest( '.wp-picker-container' ).find( '.wp-picker-clear' ).trigger( 'click' );
		} );
	}

	// ── "Match my brand" — clear every override so all colors + the font follow the brand ──

	function initMatchBrand() {
		$( document ).on( 'click', '#gg-booking-email-match-brand', function ( e ) {
			e.preventDefault();
			$( '.gg-booking-email-color-picker' ).each( function () {
				$( this ).closest( '.wp-picker-container' ).find( '.wp-picker-clear' ).trigger( 'click' );
			} );
			$( '#gg_email_font_family' ).val( '' );
			// Apply immediately — clearing overrides only takes effect once saved,
			// so submit the form for a true one-click "match my brand".
			$( '#gg-booking-email-settings-form' ).trigger( 'submit' );
		} );
	}

	// ── Template content reset ───────────────────────────────────────────────

	// A "notice" callout (data-gg-notice-default) is ON by default: resetting
	// it restores the default text rather than blanking it (blank = hidden).
	function restoreNoticeDefaults( $scope ) {
		$scope.find( 'textarea[data-gg-notice-default]' ).each( function () {
			$( this ).val( $( this ).attr( 'data-gg-notice-default' ) || '' );
		} );
	}

	function initTemplateContentResets() {
		$( document ).on( 'click', '.gg-booking-template-reset-content', function ( e ) {
			e.preventDefault();
			var $accordion = $( this ).closest( 'details' );
			$accordion.find( '.gg-booking-template-input' ).val( '' );
			$accordion.find( '.gg-booking-template-textarea' ).val( '' );
			restoreNoticeDefaults( $accordion );
			$accordion.find( '.gg-booking-template-customized-badge' ).hide();
			$( this ).closest( 'p' ).hide();
		} );

		$( document ).on( 'click', '#gg-booking-template-reset-all', function ( e ) {
			e.preventDefault();
			var msg = ( cfg.i18n && cfg.i18n.confirmResetAll ) ||
				'Reset every template back to its default subject and body? You will still need to click Save Settings to apply.';
			if ( ! window.confirm( msg ) ) {
				return;
			}
			// Rule 180: wording managed in Pulse is read-only here (disabled,
			// never posted) — leave it showing what is actually stored.
			$( '.gg-booking-template-input, .gg-booking-template-textarea' ).not( ':disabled' ).val( '' );
			restoreNoticeDefaults( $( '.gg-booking-template-accordion' ).not( '.gg-booking-template-accordion--managed' ) );
			$( '.gg-booking-template-accordion' ).not( '.gg-booking-template-accordion--managed' ).find( '.gg-booking-template-customized-badge' ).hide();
			$( '.gg-booking-template-reset-content' ).closest( 'p' ).hide();
		} );
	}

	// ── Init ─────────────────────────────────────────────────────────────────

	$( function () {
		initSubTabs();
		initPreview();
		initEmailColorPickers();
		initColorResets();
		initMatchBrand();
		initTemplateContentResets();

		if ( $( '#gg-booking-email-preview-frame' ).length ) {
			refreshStylePreview();
		}
	} );

} )( jQuery );
