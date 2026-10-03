/**
 * "Appointment Booking" block (Frontend\AppointmentEmbed). A dynamic block:
 * the server renders it, here and on the page, so the editor preview is the
 * real form. No build step — plain wp.* globals.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks ) {
		return;
	}

	var el                = wp.element.createElement;
	var __                = wp.i18n.__;
	var useSelect         = wp.data.useSelect;
	var useBlockProps     = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody         = wp.components.PanelBody;
	var SelectControl     = wp.components.SelectControl;
	var RangeControl      = wp.components.RangeControl;
	var ToggleControl     = wp.components.ToggleControl;
	var Placeholder       = wp.components.Placeholder;
	var ServerSideRender  = wp.serverSideRender;

	wp.blocks.registerBlockType( 'gather-grove/appointment-booking', {
		edit: function ( props ) {
			var a   = props.attributes;
			var set = props.setAttributes;

			var services = useSelect( function ( select ) {
				return select( 'core' ).getEntityRecords( 'postType', 'ggrove_service', { per_page: 100, status: 'publish', orderby: 'title', order: 'asc' } );
			}, [] );

			var options = [ { value: 0, label: __( '— Choose a service —', 'gather-grove-booking' ) } ].concat(
				( services || [] ).map( function ( s ) {
					return { value: s.id, label: ( s.title && s.title.rendered ) || ( '#' + s.id ) };
				} )
			);

			var serviceSelect = el( SelectControl, {
				label: __( 'Service', 'gather-grove-booking' ),
				value: a.serviceId,
				options: options,
				onChange: function ( v ) { set( { serviceId: parseInt( v, 10 ) || 0 } ); }
			} );

			var controls = el( InspectorControls, {},
				el( PanelBody, { title: __( 'Booking form', 'gather-grove-booking' ) },
					serviceSelect,
					el( SelectControl, {
						label: __( 'Dates', 'gather-grove-booking' ),
						value: a.dateView,
						options: [
							{ value: 'strip', label: __( 'A row of days', 'gather-grove-booking' ) },
							{ value: 'calendar', label: __( 'A month calendar', 'gather-grove-booking' ) }
						],
						onChange: function ( v ) { set( { dateView: v } ); }
					} ),
					'calendar' === a.dateView ? el( SelectControl, {
						label: __( 'Calendar layout', 'gather-grove-booking' ),
						value: a.calendarLayout,
						options: [
							{ value: 'split', label: __( 'Calendar beside the times', 'gather-grove-booking' ) },
							{ value: 'stacked', label: __( 'Calendar above the times', 'gather-grove-booking' ) }
						],
						onChange: function ( v ) { set( { calendarLayout: v } ); }
					} ) : null,
					el( RangeControl, {
						label: __( 'Days to show', 'gather-grove-booking' ),
						help: __( 'The service\'s Booking Window still decides how far ahead people can book.', 'gather-grove-booking' ),
						value: a.daysAhead,
						min: 1,
						max: 60,
						onChange: function ( v ) { set( { daysAhead: v || 14 } ); }
					} ),
					el( ToggleControl, {
						label: __( 'Show the service name', 'gather-grove-booking' ),
						checked: a.showTitle,
						onChange: function ( v ) { set( { showTitle: !! v } ); }
					} )
				)
			);

			var body = a.serviceId > 0
				? el( ServerSideRender, { block: 'gather-grove/appointment-booking', attributes: a } )
				: el( Placeholder, {
					icon: 'calendar-alt',
					label: __( 'Appointment Booking', 'gather-grove-booking' ),
					instructions: __( 'Choose which service people book here.', 'gather-grove-booking' )
				}, serviceSelect );

			return el( 'div', useBlockProps(), controls, body );
		},
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
