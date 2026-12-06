/**
 * Filters of a list live in the address (same names as the former PHP
 * screens: s, status, orderby, order, paged…), so links, bookmarks and the
 * back button keep working.
 */

/**
 * Known query values from the address.
 *
 * @param {string[]} keys   Query keys of the list.
 * @param {string}   search location.search.
 * @return {Object<string, string>} Values (empty strings for missing keys).
 */
export function readQuery( keys, search = window.location.search ) {
	const params = new URLSearchParams( search );
	const out = {};
	keys.forEach( ( key ) => {
		out[ key ] = params.get( key ) ?? '';
	} );
	return out;
}

/**
 * Query string of the non-empty values, in the order of the keys.
 *
 * @param {string[]}               keys  Query keys.
 * @param {Object<string, string>} query Values.
 * @return {string} Query string without "?".
 */
export function queryString( keys, query ) {
	const params = new URLSearchParams();
	keys.forEach( ( key ) => {
		const value = query[ key ];
		if ( value !== undefined && value !== null && value !== '' ) {
			params.set( key, String( value ) );
		}
	} );
	return params.toString();
}

/**
 * REST path of a list for the query.
 *
 * @param {string}                 route REST route, e.g. /donate-cz/v1/admin/donations.
 * @param {string[]}               keys  Query keys.
 * @param {Object<string, string>} query Values.
 * @return {string} Path.
 */
export function listPath( route, keys, query ) {
	const qs = queryString( keys, query );
	return qs ? `${ route }?${ qs }` : route;
}

/**
 * Writes the query into the address, keeping the admin page slug.
 *
 * @param {string[]}               keys  Query keys.
 * @param {Object<string, string>} query Values.
 */
export function writeQuery( keys, query ) {
	const url = new URL( window.location.href );
	keys.forEach( ( key ) => url.searchParams.delete( key ) );
	new URLSearchParams( queryString( keys, query ) ).forEach( ( value, key ) =>
		url.searchParams.set( key, value )
	);
	window.history.replaceState( null, '', url.toString() );
}

/**
 * Next sort when a column header is pressed: a new column starts
 * descending, the same column flips.
 *
 * @param {Object<string, string>} query    Current values (orderby, order).
 * @param {string}                 key      Column sort key.
 * @param {string}                 fallback Default sort key of the list.
 * @return {{orderby: string, order: string}} Sort.
 */
export function nextSort( query, key, fallback ) {
	const current = query.orderby || fallback;
	const order = query.order === 'asc' ? 'asc' : 'desc';
	return {
		orderby: key,
		order: current === key && order === 'desc' ? 'asc' : 'desc',
	};
}
