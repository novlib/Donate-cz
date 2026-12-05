/**
 * Number formatting in the language of the administration.
 */

/**
 * Locale of the administration page (lang attribute), for example cs-CZ.
 *
 * @return {string} BCP 47 locale.
 */
export function locale() {
	const lang =
		typeof document !== 'undefined' ? document.documentElement.lang : '';
	return lang || 'cs-CZ';
}

/**
 * Whole crowns from haléře, with the currency (axis labels).
 *
 * @param {number} minor  Amount in haléře.
 * @param {string} [lang] Locale.
 * @return {string} Formatted amount.
 */
export function crowns( minor, lang = locale() ) {
	return new Intl.NumberFormat( lang, {
		style: 'currency',
		currency: 'CZK',
		maximumFractionDigits: 0,
		minimumFractionDigits: 0,
	} ).format( Math.round( minor / 100 ) );
}

/**
 * Signed percentage with one decimal place, for example +12,5 %.
 *
 * @param {number} value  Change in percent.
 * @param {string} [lang] Locale.
 * @return {string} Formatted change.
 */
export function signedPercent( value, lang = locale() ) {
	return new Intl.NumberFormat( lang, {
		style: 'percent',
		maximumFractionDigits: 1,
		signDisplay: 'exceptZero',
	} ).format( value / 100 );
}
