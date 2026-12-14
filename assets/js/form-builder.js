/**
 * Donate CZ form builder: the dcz-form/* blocks of the campaign editor.
 *
 * Plain JavaScript without a build step (like blocks.js). Block
 * definitions, inspector controls and texts come from PHP
 * (window.dczFormBuilder), so translations live in the plugin's .po file.
 * The blocks save only their attributes; the wrapper saves its inner
 * blocks. The server sanitizes everything again when the campaign is saved
 * (FormSync), so the preview here never decides what the form does.
 *
 * @package DonateCZ
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.blockEditor || ! config || ! config.blocks ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var be = wp.blockEditor;
	var c = wp.components;
	var i18n = config.i18n || {};
	var ns = config.namespace;
	var wrapper = config.wrapper;
	var inner = Object.keys( config.blocks )
		.filter( function ( type ) {
			return type !== wrapper;
		} )
		.map( function ( type ) {
			return ns + type;
		} );

	/* Empty values are removed, so the server default applies. */
	function normalize( value, type ) {
		if ( 'boolean' === type ) {
			return !! value;
		}
		if ( undefined === value || null === value || '' === value ) {
			return undefined;
		}
		if ( 'integer' === type ) {
			var n = parseInt( value, 10 );
			return isNaN( n ) ? undefined : n;
		}
		return value;
	}

	function setter( props, name, type ) {
		return function ( value ) {
			var update = {};
			update[ name ] = normalize( value, type );
			props.setAttributes( update );
		};
	}

	function choices( map ) {
		return Object.keys( map ).map( function ( value ) {
			return { value: value, label: map[ value ] };
		} );
	}

	/* "value|label" lines <-> [{label, value}] (the text is kept while typing). */
	function optionsText( options ) {
		return ( Array.isArray( options ) ? options : [] )
			.map( function ( o ) {
				return o.value === o.label ? o.label : o.value + '|' + o.label;
			} )
			.join( '\n' );
	}

	function parseOptions( text ) {
		var out = [];
		String( text )
			.split( '\n' )
			.forEach( function ( line ) {
				var at = line.indexOf( '|' );
				var value = ( at < 0 ? line : line.slice( 0, at ) ).trim();
				var label = ( at < 0 ? line : line.slice( at + 1 ) ).trim();
				if ( label ) {
					out.push( { label: label, value: value || label } );
				}
			} );
		return out;
	}

	function OptionsControl( props ) {
		var state = useState( optionsText( props.value ) );
		return el( c.TextareaControl, {
			label: props.label,
			help: props.help,
			value: state[ 0 ],
			rows: 5,
			onChange: function ( text ) {
				state[ 1 ]( text );
				var parsed = parseOptions( text );
				props.onChange( parsed.length ? parsed : undefined );
			},
			__nextHasNoMarginBottom: true,
		} );
	}

	function imageControl( control, props ) {
		var a = props.attributes;
		var set = function ( media ) {
			props.setAttributes( {
				id: media && media.id ? media.id : undefined,
				url: media && media.url ? media.url : undefined,
				alt: a.alt || ( media && media.alt ) || undefined,
			} );
		};
		return el(
			be.MediaUploadCheck,
			{ key: control.name },
			el( be.MediaUpload, {
				allowedTypes: [ 'image' ],
				value: a.id,
				onSelect: set,
				render: function ( o ) {
					return el(
						'div',
						{ className: 'dcz-fb-media' },
						a.url ? el( 'img', { src: a.url, alt: '' } ) : null,
						el( c.Button, { variant: 'secondary', onClick: o.open }, i18n.chooseImg ),
						a.url
							? el(
									c.Button,
									{
										variant: 'link',
										isDestructive: true,
										onClick: function () {
											set( null );
										},
									},
									i18n.removeImg
							  )
							: null
					);
				},
			} )
		);
	}

	function control( def, item, props ) {
		var name = item.name;
		var type = ( def.attributes[ name ] || {} ).type;
		var value = props.attributes[ name ];
		var set = setter( props, name, type );
		var common = { key: name, label: item.label, help: item.help, __nextHasNoMarginBottom: true };
		switch ( item.control ) {
			case 'toggle':
				return el( c.ToggleControl, Object.assign( common, { checked: !! value, onChange: set } ) );
			case 'toggleText':
				return el(
					c.ToggleControl,
					Object.assign( common, {
						checked: '1' === value,
						onChange: function ( on ) {
							set( on ? '1' : '' );
						},
					} )
				);
			case 'select':
				return el(
					c.SelectControl,
					Object.assign( common, {
						value: undefined === value ? '' : String( value ),
						options: choices( item.options ),
						onChange: set,
						__next40pxDefaultSize: true,
					} )
				);
			case 'textarea':
				return el( c.TextareaControl, Object.assign( common, { value: value || '', onChange: set } ) );
			case 'number':
				return el(
					c.TextControl,
					Object.assign( common, {
						type: 'number',
						min: 0,
						value: undefined === value ? '' : String( value ),
						onChange: set,
						__next40pxDefaultSize: true,
					} )
				);
			case 'options':
				return el( OptionsControl, Object.assign( common, { value: value, onChange: set } ) );
			case 'image':
				return imageControl( item, props );
			default:
				return el(
					c.TextControl,
					Object.assign( common, {
						value: value || '',
						placeholder: 'label' === name && def.preview.label ? def.preview.label : undefined,
						onChange: set,
						__next40pxDefaultSize: true,
					} )
				);
		}
	}

	function inspector( def, props ) {
		var main = [];
		var advanced = [];
		def.controls.forEach( function ( item ) {
			( item.advanced ? advanced : main ).push( control( def, item, props ) );
		} );
		return el(
			Fragment,
			null,
			main.length ? el( be.InspectorControls, null, el( c.PanelBody, { title: i18n.settings }, main ) ) : null,
			advanced.length ? el( be.InspectorAdvancedControls, null, advanced ) : null
		);
	}

	/* A plain picture of the field: the real form is rendered by the server. */
	function preview( type, def, a ) {
		var p = def.preview;
		var label = a.label || p.label;
		var mark = a.required ? el( 'span', { className: 'dcz-fb-required' }, ' *' ) : null;
		var title = el( 'span', { className: 'dcz-fb-label' }, label, mark );
		var box = function ( text, cls ) {
			return el( 'span', { className: 'dcz-fb-input' + ( cls ? ' ' + cls : '' ) }, text || '' );
		};
		switch ( p.kind ) {
			case 'name':
				return el(
					'div',
					{ className: 'dcz-fb-row' },
					el( 'div', null, el( 'span', { className: 'dcz-fb-label' }, a.firstLabel || p.label, ' *' ), box() ),
					el( 'div', null, el( 'span', { className: 'dcz-fb-label' }, a.lastLabel || '…', ' *' ), box() )
				);
			case 'address':
				return el( Fragment, null, title, box( '', 'dcz-fb-input--tall' ) );
			case 'textarea':
				return el( Fragment, null, title, box( a.placeholder, 'dcz-fb-input--tall' ) );
			case 'select':
				return el( Fragment, null, title, box( i18n.choose + ' ▾' ) );
			case 'checkbox':
				return el( 'span', { className: 'dcz-fb-check' }, el( 'span', { className: 'dcz-fb-box' + ( '1' === a.defaultValue ? ' is-checked' : '' ) } ), label, mark );
			case 'note':
				return el( Fragment, null, el( 'span', { className: 'dcz-fb-label' }, def.title ), el( 'p', { className: 'dcz-fb-note' }, p.note ) );
			case 'button':
				return el( 'span', { className: 'dcz-fb-button' }, a.text || p.label );
			case 'break':
				return el( 'div', { className: 'dcz-fb-break' }, el( 'span', null, i18n.stepBreak + ( a.label ? ': ' + a.label : '' ) ) );
			case 'heading':
				return el( 'h' + ( a.level || 3 ), { className: 'dcz-fb-heading' }, a.text || i18n.emptyText );
			case 'paragraph':
				return el( 'p', { className: 'dcz-fb-text' }, a.text || i18n.emptyText );
			case 'html':
				return el( 'pre', { className: 'dcz-fb-html' }, a.content ? String( a.content ).slice( 0, 300 ) : i18n.emptyHtml );
			case 'image':
				return a.url ? el( 'img', { className: 'dcz-fb-image', src: a.url, alt: a.alt || '' } ) : el( 'p', { className: 'dcz-fb-note' }, i18n.emptyImage );
			default:
				return el( Fragment, null, title, box( a.placeholder ) );
		}
	}

	function fieldEdit( type, def ) {
		return function ( props ) {
			var a = props.attributes;
			var blockProps = be.useBlockProps( { className: 'dcz-fb-block dcz-fb-block--' + type } );
			return el(
				Fragment,
				null,
				inspector( def, props ),
				el(
					'div',
					blockProps,
					a.width && 100 !== a.width ? el( 'span', { className: 'dcz-fb-width' }, a.width + ' %' ) : null,
					preview( type, def, a ),
					a.help ? el( 'span', { className: 'dcz-fb-help' }, a.help ) : null
				)
			);
		};
	}

	function wrapperEdit( def ) {
		return function ( props ) {
			var blockProps = be.useBlockProps( { className: 'dcz-fb-form' } );
			var innerProps = be.useInnerBlocksProps(
				{ className: 'dcz-fb-fields' },
				{ allowedBlocks: inner, templateLock: false, renderAppender: be.InnerBlocks.ButtonBlockAppender }
			);
			return el(
				Fragment,
				null,
				inspector( def, props ),
				el(
					'div',
					blockProps,
					el( 'p', { className: 'dcz-fb-notice' }, def.preview.notice, ' ', def.preview.steps ),
					el( 'div', innerProps )
				)
			);
		};
	}

	Object.keys( config.blocks ).forEach( function ( type ) {
		var def = config.blocks[ type ];
		var isWrapper = type === wrapper;
		wp.blocks.registerBlockType( ns + type, {
			apiVersion: 3,
			title: def.title,
			description: def.description,
			category: def.category,
			icon: def.icon,
			attributes: def.attributes,
			parent: def.parent || undefined,
			supports: def.supports,
			edit: isWrapper ? wrapperEdit( def ) : fieldEdit( type, def ),
			save: isWrapper
				? function () {
						return el( be.InnerBlocks.Content );
				  }
				: function () {
						return null;
				  },
		} );
	} );
} )( window.wp, window.dczFormBuilder );
