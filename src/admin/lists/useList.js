/**
 * Loads one list page from its REST route and keeps the filters in the
 * address.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { listPath, readQuery, writeQuery } from './query';

/**
 * @param {string}   route REST route of the list.
 * @param {string[]} keys  Query keys of the list.
 * @return {Object} {query, update, data, error, loading, reload}.
 */
export default function useList( route, keys ) {
	const [ query, setQuery ] = useState( () => readQuery( keys ) );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const [ version, setVersion ] = useState( 0 );
	const request = useRef( 0 );

	useEffect( () => {
		const id = ++request.current;
		setLoading( true );
		setError( '' );
		writeQuery( keys, query );
		apiFetch( { path: listPath( route, keys, query ) } )
			.then( ( result ) => {
				if ( id === request.current ) {
					setData( result );
				}
			} )
			.catch( ( failure ) => {
				if ( id === request.current ) {
					setError(
						failure?.message ||
							__( 'The data could not be loaded.', 'donate-cz' )
					);
				}
			} )
			.finally( () => {
				if ( id === request.current ) {
					setLoading( false );
				}
			} );
		// keys are constant for a screen.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ route, query, version ] );

	/**
	 * Changes filters; any change except paging starts on page 1.
	 *
	 * @param {Object<string, string>} patch Changed values.
	 */
	const update = useCallback( ( patch ) => {
		setQuery( ( current ) => ( {
			...current,
			...patch,
			paged: 'paged' in patch ? patch.paged : '',
		} ) );
	}, [] );

	const reload = useCallback( () => setVersion( ( v ) => v + 1 ), [] );

	return { query, update, data, error, loading, reload };
}
