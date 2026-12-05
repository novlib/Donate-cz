/**
 * Geometry of the line chart (pure functions, unit-tested).
 */

/**
 * Smallest "nice" number (1, 2, 2.5 or 5 times a power of ten) that is at
 * least the value; 0 for an empty series.
 *
 * @param {number} value Largest value.
 * @return {number} Top of the axis.
 */
export function niceMax( value ) {
	if ( ! ( value > 0 ) ) {
		return 0;
	}
	const power = Math.pow( 10, Math.floor( Math.log10( value ) ) );
	for ( const step of [ 1, 2, 2.5, 5, 10 ] ) {
		if ( step * power >= value ) {
			return step * power;
		}
	}
	return 10 * power;
}

/**
 * Coordinates and SVG paths of a series in a width x height box.
 *
 * @param {number[]} values Values (one per bucket).
 * @param {number}   width  Box width.
 * @param {number}   height Box height.
 * @return {{max: number, xs: number[], ys: number[], line: string, area: string}} Geometry.
 */
export function geometry( values, width, height ) {
	const max = niceMax( Math.max( 0, ...values ) );
	const count = values.length;
	const xs = values.map( ( _, i ) =>
		count < 2 ? width / 2 : ( i * width ) / ( count - 1 )
	);
	const ys = values.map( ( v ) =>
		max === 0 ? height : height - ( Math.max( 0, v ) / max ) * height
	);
	const round = ( n ) => Math.round( n * 100 ) / 100;
	const line = xs
		.map(
			( x, i ) =>
				`${ i === 0 ? 'M' : 'L' }${ round( x ) } ${ round( ys[ i ] ) }`
		)
		.join( ' ' );
	const area =
		count === 0
			? ''
			: `${ line } L${ round( xs[ count - 1 ] ) } ${ height } L${ round( xs[ 0 ] ) } ${ height } Z`;
	return { max, xs, ys, line, area };
}

/**
 * Index of the point nearest to a horizontal position.
 *
 * @param {number} x     Position in the box.
 * @param {number} width Box width.
 * @param {number} count Number of points.
 * @return {number} Index, -1 without points.
 */
export function nearestIndex( x, width, count ) {
	if ( count < 1 ) {
		return -1;
	}
	if ( count === 1 || width <= 0 ) {
		return 0;
	}
	const index = Math.round( ( x / width ) * ( count - 1 ) );
	return Math.min( count - 1, Math.max( 0, index ) );
}

/**
 * Index after an arrow, Home or End key; null for other keys.
 *
 * @param {string} key     KeyboardEvent.key.
 * @param {number} current Current index (-1 = none).
 * @param {number} count   Number of points.
 * @return {number|null} New index.
 */
export function keyIndex( key, current, count ) {
	if ( count < 1 ) {
		return null;
	}
	switch ( key ) {
		case 'ArrowRight':
		case 'ArrowUp':
			return current < 0 ? 0 : Math.min( count - 1, current + 1 );
		case 'ArrowLeft':
		case 'ArrowDown':
			return current < 0 ? count - 1 : Math.max( 0, current - 1 );
		case 'Home':
			return 0;
		case 'End':
			return count - 1;
		default:
			return null;
	}
}
