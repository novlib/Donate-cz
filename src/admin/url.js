/**
 * Links from the REST data are used only when they are http(s) URLs or
 * root-relative paths (defense in depth; the server sends admin URLs).
 *
 * @param {unknown} url Value from the server.
 * @return {string} The URL, or an empty string.
 */
export function safeUrl( url ) {
	if ( typeof url !== 'string' ) {
		return '';
	}
	const value = url.trim();
	if ( /^https?:\/\//i.test( value ) ) {
		return value;
	}
	return value.startsWith( '/' ) && ! value.startsWith( '//' ) ? value : '';
}
