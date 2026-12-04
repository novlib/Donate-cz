/**
 * Donate CZ: live preview of appearance presets (spec 13.2).
 *
 * Reads the form fields, builds the same CSS variables and variant
 * classes as the server (Appearance::preset_css) and applies them to the
 * same-origin preview iframe. Nothing is sent anywhere.
 */
( function () {
	'use strict';

	var root = document.querySelector( '[data-dcz-appearance]' );
	if ( ! root ) {
		return;
	}
	var fields;
	try {
		fields = JSON.parse( root.getAttribute( 'data-dcz-fields' ) || '{}' );
	} catch ( e ) {
		return;
	}
	var frame = root.querySelector( 'iframe' );
	var dark = root.querySelector( '[data-dcz-preview-dark]' );

	function value( key ) {
		var field = fields[ key ];
		var input = root.querySelector( '[data-dcz-field="' + key + '"]' );
		if ( ! input ) {
			return field.default;
		}
		if ( 'bool' === field.type ) {
			return input.checked;
		}
		if ( 'px' === field.type || 'rem' === field.type ) {
			var n = parseInt( input.value, 10 );
			var min = parseInt( input.min, 10 );
			var max = parseInt( input.max, 10 );
			if ( isNaN( n ) ) {
				return field.default;
			}
			return Math.max( min, Math.min( max, n ) );
		}
		return input.value;
	}

	function cssValue( field, v ) {
		if ( 'px' === field.type ) {
			return v + 'px';
		}
		if ( 'rem' === field.type ) {
			return v + 'rem';
		}
		if ( field.map ) {
			return field.map[ v ] || 'none';
		}
		if ( 'color' === field.type ) {
			return /^#[0-9a-f]{6}$/i.test( v ) ? v : field.default;
		}
		if ( 'font' === field.type ) {
			// Same characters as Appearance::font(); anything else falls back.
			return /^[\wÀ-ɏ ,'"-]{1,120}$/.test( v ) ? v : 'inherit';
		}
		return String( v );
	}

	function declarations( darkColours ) {
		var out = '';
		Object.keys( fields ).forEach( function ( key ) {
			var field = fields[ key ];
			if ( field.var && field.dark === darkColours ) {
				out += field.var + ':' + cssValue( field, value( key ) ) + ';';
			}
		} );
		return out;
	}

	function variants() {
		var out = [];
		Object.keys( fields ).forEach( function ( key ) {
			var field = fields[ key ];
			var v = value( key );
			if ( field.variant && v !== field.default ) {
				out.push( 'bool' === field.type ? 'dcz-v-' + field.variant : 'dcz-v-' + field.variant + '-' + v );
			}
		} );
		return out;
	}

	function apply() {
		var doc = frame && frame.contentDocument;
		if ( ! doc || ! doc.body ) {
			return;
		}
		var sel = '.dcz-root.dcz-live';
		var darkDecl = declarations( true );
		var css = sel + '{' + declarations( false ) + '}';
		if ( 'auto' === value( 'dark_mode' ) ) {
			css += '@media (prefers-color-scheme:dark){' + sel + '{' + darkDecl + '}}';
		}
		css += '.dcz-dark ' + sel + '{' + darkDecl + '}';

		var style = doc.getElementById( 'dcz-live-style' );
		if ( ! style ) {
			style = doc.createElement( 'style' );
			style.id = 'dcz-live-style';
			doc.body.appendChild( style );
		}
		style.textContent = css;

		var classes = variants();
		Array.prototype.forEach.call( doc.querySelectorAll( '.dcz-root' ), function ( el ) {
			Array.prototype.slice.call( el.classList ).forEach( function ( c ) {
				if ( 0 === c.indexOf( 'dcz-v-' ) ) {
					el.classList.remove( c );
				}
			} );
			el.classList.add( 'dcz-live' );
			classes.forEach( function ( c ) {
				el.classList.add( c );
			} );
		} );
		doc.body.classList.toggle( 'dcz-dark', !! ( dark && dark.checked ) );
		resize();
	}

	function resize() {
		var doc = frame && frame.contentDocument;
		if ( doc && doc.documentElement ) {
			frame.style.height = Math.max( 600, doc.documentElement.scrollHeight + 20 ) + 'px';
		}
	}

	if ( frame ) {
		frame.addEventListener( 'load', function () {
			apply();
			window.setTimeout( resize, 300 );
		} );
	}
	root.addEventListener( 'input', apply );
	root.addEventListener( 'change', apply );

	Array.prototype.forEach.call( root.querySelectorAll( '[data-dcz-width]' ), function ( button ) {
		button.addEventListener( 'click', function () {
			var width = parseInt( button.getAttribute( 'data-dcz-width' ), 10 );
			frame.setAttribute( 'width', String( width ) );
			frame.style.width = width + 'px';
			Array.prototype.forEach.call( root.querySelectorAll( '[data-dcz-width]' ), function ( b ) {
				b.setAttribute( 'aria-pressed', b === button ? 'true' : 'false' );
			} );
			window.setTimeout( resize, 50 );
		} );
	} );
}() );
