/**
 * Dashboard screen (M11a): alerts, period, tiles, chart, latest donations.
 */
import { useEffect, useRef, useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import Alerts from '../components/Alerts';
import { TestBadge, TestToggle } from '../components/ListParts';
import LatestTable from '../components/LatestTable';
import LineChart from '../components/LineChart';
import PeriodPicker from '../components/PeriodPicker';
import Tiles from '../components/Tiles';

/**
 * REST path of the dashboard data for a period.
 *
 * @param {Object} period {period, from, to}.
 * @param {string} [test] "1" or "0" ("Include test donations"); '' = the server's default.
 * @return {string} Path.
 */
export function dashboardPath( period, test = '' ) {
	const query = new URLSearchParams( { period: period.period } );
	if ( period.period === 'custom' ) {
		query.set( 'from', period.from );
		query.set( 'to', period.to );
	}
	if ( test === '1' || test === '0' ) {
		query.set( 'test', test );
	}
	return `/donate-cz/v1/admin/dashboard?${ query.toString() }`;
}

/**
 * @return {import('react').ReactElement} Screen.
 */
export default function Dashboard() {
	const [ period, setPeriod ] = useState( {
		period: '30d',
		from: '',
		to: '',
	} );
	const [ test, setTest ] = useState( '' );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const request = useRef( 0 );

	useEffect( () => {
		const id = ++request.current;
		setLoading( true );
		setError( '' );
		apiFetch( { path: dashboardPath( period, test ) } )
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
	}, [ period, test ] );

	return (
		<div className="dcz-stack">
			{ data ? <Alerts alerts={ data.alerts } /> : null }
			<div className="dcz-row">
				<h2 className="dcz-heading">
					{ __( 'Donations overview', 'donate-cz' ) }
				</h2>
				<PeriodPicker value={ period } onChange={ setPeriod } />
				<TestToggle
					checked={
						test ? test === '1' : !! data?.scope?.include_test
					}
					onChange={ ( on ) => setTest( on ? '1' : '0' ) }
				/>
			</div>
			{ data?.scope?.include_test ? (
				<p className="dcz-muted">
					<TestBadge />{ ' ' }
					{ sprintf(
						/* translators: %d: number of test donations. */
						_n(
							'The figures include test donations (%d in this period).',
							'The figures include test donations (%d in this period).',
							data.scope.test_count,
							'donate-cz'
						),
						data.scope.test_count
					) }
				</p>
			) : null }
			{ error ? (
				<div className="dcz-alert dcz-alert--error" role="alert">
					{ error }
				</div>
			) : null }
			<p className="dcz-visually-hidden" aria-live="polite">
				{ loading ? __( 'Loading…', 'donate-cz' ) : '' }
			</p>
			{ data ? (
				<div
					className={ `dcz-stack ${ loading ? 'dcz-loading' : '' }` }
					aria-busy={ loading }
				>
					<Tiles tiles={ data.tiles } />
					<LineChart series={ data.series } />
					<LatestTable
						rows={ data.latest }
						allUrl={ data.links.donations }
					/>
				</div>
			) : null }
		</div>
	);
}
