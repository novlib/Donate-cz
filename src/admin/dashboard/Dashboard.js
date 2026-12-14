/**
 * Dashboard screen (M11a): alerts, period, campaign, tiles, chart, latest
 * donations. The site mode decides which donations count (OPEN-QUESTIONS 180).
 */
import { useEffect, useRef, useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import Alerts from '../components/Alerts';
import { FilterSelect, TestBadge } from '../components/ListParts';
import LatestTable from '../components/LatestTable';
import LineChart from '../components/LineChart';
import PeriodPicker from '../components/PeriodPicker';
import Tiles from '../components/Tiles';

/**
 * REST path of the dashboard data for a period and a campaign.
 *
 * @param {Object} period     {period, from, to}.
 * @param {string} [campaign] Campaign ID; '' = all campaigns.
 * @return {string} Path.
 */
export function dashboardPath( period, campaign = '' ) {
	const query = new URLSearchParams( { period: period.period } );
	if ( period.period === 'custom' ) {
		query.set( 'from', period.from );
		query.set( 'to', period.to );
	}
	if ( /^[1-9][0-9]*$/.test( campaign ) ) {
		query.set( 'campaign', campaign );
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
	const [ campaign, setCampaign ] = useState( '' );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const request = useRef( 0 );

	useEffect( () => {
		const id = ++request.current;
		setLoading( true );
		setError( '' );
		apiFetch( { path: dashboardPath( period, campaign ) } )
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
	}, [ period, campaign ] );

	const campaigns = ( data?.campaigns || [] ).map( ( item ) => ( {
		value: String( item.id ),
		label: item.title,
	} ) );

	return (
		<div className="dcz-stack">
			{ data ? <Alerts alerts={ data.alerts } /> : null }
			<div className="dcz-row">
				<h2 className="dcz-heading">
					{ __( 'Donations overview', 'donate-cz' ) }
				</h2>
				<PeriodPicker value={ period } onChange={ setPeriod } />
				<FilterSelect
					label={ __( 'Campaign', 'donate-cz' ) }
					allLabel={ __( 'All campaigns', 'donate-cz' ) }
					options={ campaigns }
					value={ campaign }
					onChange={ setCampaign }
				/>
			</div>
			{ data?.test ? (
				<p className="dcz-muted">
					<TestBadge />{ ' ' }
					{ __(
						'The site is in test mode: the figures show test donations only.',
						'donate-cz'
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
