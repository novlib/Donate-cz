/**
 * Donate CZ blocks for the block editor.
 *
 * Plain JavaScript without a build step. Block definitions, texts and the
 * campaign choices come from PHP (window.dczBlocks), so translations live
 * in the plugin's .po file. Every block is dynamic: the editor shows the
 * server rendering (ServerSideRender, preview mode without payments) and
 * nothing is saved but the attributes.
 *
 * @package DonateCZ
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! config || ! config.blocks ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var be = wp.blockEditor;
	var c = wp.components;
	var ServerSideRender = wp.serverSideRender;

	function options( map ) {
		return Object.keys( map ).map( function ( value ) {
			return { value: value, label: map[ value ] };
		} );
	}

	function campaignOptions( attribute ) {
		var map = {};
		Object.keys( config.campaigns ).forEach( function ( key ) {
			map[ key ] = '' === key && attribute.empty ? attribute.empty : config.campaigns[ key ];
		} );
		// Keep the "empty" choice first: numeric keys are sorted by the browser.
		var list = options( map );
		list.sort( function ( a, b ) {
			return ( '' === a.value ? 0 : 1 ) - ( '' === b.value ? 0 : 1 );
		} );
		return list;
	}

	function control( name, attribute, props ) {
		var value = props.attributes[ name ];
		var set = function ( next ) {
			var update = {};
			update[ name ] = next;
			props.setAttributes( update );
		};
		switch ( attribute.control ) {
			case 'toggle':
				return el( c.ToggleControl, {
					key: name,
					label: attribute.label,
					checked: !! value,
					onChange: set,
					__nextHasNoMarginBottom: true,
				} );
			case 'select':
			case 'campaign':
			case 'theme':
				return el( c.SelectControl, {
					key: name,
					label: attribute.label,
					value: value,
					options: 'campaign' === attribute.control ? campaignOptions( attribute ) : options( 'theme' === attribute.control ? config.themes || {} : attribute.options || {} ),
					onChange: set,
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} );
			default:
				return el( c.TextControl, {
					key: name,
					label: attribute.label,
					value: value || '',
					onChange: set,
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} );
		}
	}

	Object.keys( config.blocks ).forEach( function ( slug ) {
		var definition = config.blocks[ slug ];
		var name = config.namespace + '/' + slug;
		var attributes = {};
		Object.keys( definition.attributes ).forEach( function ( key ) {
			attributes[ key ] = {
				type: definition.attributes[ key ].type,
				default: definition.attributes[ key ].default,
			};
		} );

		wp.blocks.registerBlockType( name, {
			apiVersion: 3,
			title: definition.title,
			description: definition.description,
			category: 'widgets',
			icon: definition.icon,
			attributes: attributes,
			supports: { html: false, className: false },
			edit: function ( props ) {
				var blockProps = be.useBlockProps();
				return el(
					Fragment,
					null,
					el(
						be.InspectorControls,
						null,
						el(
							c.PanelBody,
							{ title: config.i18n.settings },
							Object.keys( definition.attributes ).map( function ( key ) {
								return control( key, definition.attributes[ key ], props );
							} )
						)
					),
					el(
						'div',
						blockProps,
						el( c.Disabled, null, el( ServerSideRender, { block: name, attributes: props.attributes } ) )
					)
				);
			},
			save: function () {
				return null;
			},
		} );
	} );
} )( window.wp, window.dczBlocks );
