// Form builder blocks of the campaign editor (M12 F7b), with a minimal
// stand-in for the WordPress globals.
import { beforeAll, describe, expect, it } from 'vitest';

const registered = {};
const h = ( type, props, ...children ) => ( {
	type,
	props: props || {},
	children,
} );
const named = ( name ) => {
	const fn = ( props ) => h( name, props );
	fn.displayName = name;
	return fn;
};

/* Walks an element tree. */
const find = ( node, test, out = [] ) => {
	if ( ! node || 'object' !== typeof node ) {
		return out;
	}
	if ( Array.isArray( node ) ) {
		node.forEach( ( n ) => find( n, test, out ) );
		return out;
	}
	if ( test( node ) ) {
		out.push( node );
	}
	find( node.children, test, out );
	return out;
};

const config = {
	namespace: 'dcz-form/',
	wrapper: 'form',
	i18n: { settings: 'Settings', stepBreak: 'New step', choose: '— Choose —' },
	blocks: {
		form: {
			title: 'Donation form',
			attributes: { firstLabel: { type: 'string' } },
			parent: null,
			supports: { inserter: false },
			controls: [
				{ name: 'firstLabel', control: 'text', label: 'First step' },
			],
			preview: { kind: 'form', notice: 'Notice.', steps: 'Steps.' },
		},
		select: {
			title: 'Choice',
			attributes: {
				label: { type: 'string' },
				required: { type: 'boolean' },
				width: { type: 'integer' },
				options: { type: 'array' },
				customCss: { type: 'string' },
			},
			parent: [ 'dcz-form/form' ],
			supports: { multiple: true },
			controls: [
				{ name: 'label', control: 'text', label: 'Label' },
				{ name: 'required', control: 'toggle', label: 'Required' },
				{ name: 'options', control: 'options', label: 'Choices' },
				{
					name: 'width',
					control: 'select',
					label: 'Width',
					options: { '': '100 %', 50: '50 %' },
				},
				{
					name: 'customCss',
					control: 'textarea',
					label: 'Custom CSS',
					advanced: true,
				},
			],
			preview: { kind: 'select', label: 'Choice' },
		},
	},
};

beforeAll( async () => {
	window.wp = {
		element: {
			createElement: h,
			Fragment: 'Fragment',
			useState: ( v ) => [ v, () => {} ],
		},
		blocks: {
			registerBlockType: ( name, settings ) => {
				registered[ name ] = settings;
			},
		},
		blockEditor: {
			useBlockProps: ( p ) => p,
			useInnerBlocksProps: ( p, o ) => ( { ...p, inner: o } ),
			InnerBlocks: {
				Content: 'InnerBlocks.Content',
				ButtonBlockAppender: 'Appender',
			},
			InspectorControls: 'InspectorControls',
			InspectorAdvancedControls: 'InspectorAdvancedControls',
			MediaUpload: 'MediaUpload',
			MediaUploadCheck: 'MediaUploadCheck',
		},
		components: {
			PanelBody: 'PanelBody',
			TextControl: named( 'TextControl' ),
			TextareaControl: named( 'TextareaControl' ),
			ToggleControl: named( 'ToggleControl' ),
			SelectControl: named( 'SelectControl' ),
			Button: 'Button',
		},
	};
	window.dczFormBuilder = config;
	await import( '../../assets/js/form-builder.js' );
} );

describe( 'form builder blocks', () => {
	it( 'registers the blocks from the PHP definitions', () => {
		expect( Object.keys( registered ) ).toEqual( [
			'dcz-form/form',
			'dcz-form/select',
		] );
		expect( registered[ 'dcz-form/select' ].parent ).toEqual( [
			'dcz-form/form',
		] );
		expect( registered[ 'dcz-form/form' ].parent ).toBeUndefined();
		expect( registered[ 'dcz-form/select' ].save() ).toBeNull();
		expect( registered[ 'dcz-form/form' ].save().type ).toBe(
			'InnerBlocks.Content'
		);
	} );

	it( 'lets the wrapper hold only the form blocks', () => {
		const tree = registered[ 'dcz-form/form' ].edit( {
			attributes: {},
			setAttributes: () => {},
		} );
		const inner = find( tree, ( n ) => n.props && n.props.inner );
		expect( inner[ 0 ].props.inner.allowedBlocks ).toEqual( [
			'dcz-form/select',
		] );
	} );

	it( 'edits attributes with normalized values', () => {
		const updates = [];
		const props = {
			attributes: { label: 'Size', width: 50 },
			setAttributes: ( u ) => updates.push( u ),
		};
		const tree = registered[ 'dcz-form/select' ].edit( props );

		const controls = find( tree, ( n ) => n.type && n.type.displayName );
		const by = ( label ) =>
			controls.find( ( n ) => n.props.label === label ).props;
		expect( by( 'Width' ).value ).toBe( '50' );
		by( 'Width' ).onChange( '' );
		by( 'Width' ).onChange( '50' );
		by( 'Label' ).onChange( '' );
		by( 'Required' ).onChange( 1 );
		expect( updates ).toEqual( [
			{ width: undefined },
			{ width: 50 },
			{ label: undefined },
			{ required: true },
		] );

		// The choices control is its own component: render it.
		const options = find(
			tree,
			( n ) => n.props && 'Choices' === n.props.label
		)[ 0 ];
		const textarea = options.type( options.props ).props;
		textarea.onChange( 'Small\nl|Large\n\n|\n  ' );
		expect( updates.pop() ).toEqual( {
			options: [
				{ label: 'Small', value: 'Small' },
				{ label: 'Large', value: 'l' },
			],
		} );
		textarea.onChange( '\n' );
		expect( updates.pop() ).toEqual( { options: undefined } );

		const advanced = find(
			tree,
			( n ) => 'InspectorAdvancedControls' === n.type
		);
		expect(
			find( advanced, ( n ) => n.props && 'Custom CSS' === n.props.label )
		).toHaveLength( 1 );
		expect(
			find(
				tree,
				( n ) =>
					'string' === typeof n.props?.className &&
					n.props.className.includes( 'dcz-fb-width' )
			)
		).toHaveLength( 1 );
	} );
} );
