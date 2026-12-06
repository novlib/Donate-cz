/**
 * JSX runtime on top of the React that WordPress provides (M11).
 *
 * WordPress 6.4 and 6.5 have no react-jsx-runtime script (added in 6.6), so
 * the runtime cannot be loaded from WordPress there. A copy of React's own
 * runtime would create elements for the React version it was copied from
 * and break when WordPress moves to a newer React (Plugin Check:
 * inlined_react_jsx_runtime). This module creates every element with
 * createElement() of the React that WordPress loads, so elements always
 * match it. webpack.config.js points react/jsx-runtime here.
 */
import { createElement, Fragment } from 'react';

export { Fragment };

/**
 * Element for the automatic JSX transform.
 *
 * @param {string|Object} type  Tag or component (function or exotic object).
 * @param {Object}        props Props including children.
 * @param {string|number} [key] Key.
 * @return {Object} React element.
 */
export function jsx( type, props, key ) {
	return createElement( type, undefined === key ? props : { ...props, key } );
}

export const jsxs = jsx;

// Development build (react/jsx-dev-runtime); the extra arguments are debug data.
export const jsxDEV = jsx;
