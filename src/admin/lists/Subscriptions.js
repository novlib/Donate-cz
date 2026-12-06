/**
 * Monthly donations (M11b) with cancellation for users with
 * dcz_manage_donations (the server decides; can_cancel per row).
 */
import { useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import DataTable from '../components/DataTable';
import StatusBadge from '../components/StatusBadge';
import { Notice, Pagination, Person } from '../components/ListParts';
import useList from './useList';

export const ROUTE = '/donate-cz/v1/admin/subscriptions';
export const KEYS = [ 'status', 'paged' ];

/**
 * REST path of the cancellation (public IDs only).
 *
 * @param {string} id Public ID.
 * @return {string} Path, or '' for an unexpected ID.
 */
export function cancelPath( id ) {
	return /^[0-9a-f-]{36}$/.test( String( id ) )
		? `${ ROUTE }/${ id }/cancel`
		: '';
}

/**
 * Cancel button with an explicit confirmation step.
 *
 * @param {Object}                               props          Props.
 * @param {Object}                               props.row      Monthly donation.
 * @param {(type: string, text: string) => void} props.onResult Called with the result.
 * @return {import('react').ReactElement|null} Control.
 */
function CancelControl( { row, onResult } ) {
	const [ asking, setAsking ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const path = cancelPath( row.id );
	if ( ! row.can_cancel || ! path ) {
		return null;
	}
	if ( ! asking ) {
		return (
			<button
				type="button"
				className="dcz-button dcz-button--danger"
				onClick={ () => setAsking( true ) }
			>
				{ __( 'Cancel monthly donation', 'donate-cz' ) }
			</button>
		);
	}
	const confirm = () => {
		setBusy( true );
		apiFetch( { path, method: 'POST', data: { confirm: true } } )
			.then( ( result ) => onResult( 'success', result?.message || '' ) )
			.catch( ( failure ) =>
				onResult(
					'error',
					failure?.message ||
						__(
							'The gateway did not cancel the monthly donation. Please try again or cancel it in the gateway administration.',
							'donate-cz'
						)
				)
			)
			.finally( () => {
				setBusy( false );
				setAsking( false );
			} );
	};
	return (
		<span
			className="dcz-confirm"
			role="group"
			aria-label={ __( 'Cancel monthly donation', 'donate-cz' ) }
		>
			<span className="dcz-small">
				{ __(
					'Cancel it? The donor will not be charged again.',
					'donate-cz'
				) }
			</span>
			<button
				type="button"
				className="dcz-button dcz-button--danger"
				disabled={ busy }
				onClick={ confirm }
			>
				{ __( 'Yes, cancel', 'donate-cz' ) }
			</button>
			<button
				type="button"
				className="dcz-button"
				disabled={ busy }
				onClick={ () => setAsking( false ) }
			>
				{ __( 'Keep it', 'donate-cz' ) }
			</button>
		</span>
	);
}

/**
 * @return {import('react').ReactElement} Screen.
 */
export default function Subscriptions() {
	const { query, update, data, error, loading, reload } = useList(
		ROUTE,
		KEYS
	);
	const [ notice, setNotice ] = useState( { type: '', text: '' } );
	const onResult = ( type, text ) => {
		setNotice( { type, text } );
		if ( type === 'success' ) {
			reload();
		}
	};
	const filters = [
		{ value: '', label: __( 'All', 'donate-cz' ) },
		...( data?.statuses || [] ),
	];
	const columns = [
		{
			key: 'donor',
			label: __( 'Donor', 'donate-cz' ),
			render: ( row ) => (
				<Person name={ row.donor } email={ row.email } />
			),
		},
		{
			key: 'amount',
			label: __( 'Amount', 'donate-cz' ),
			num: true,
			render: ( row ) => row.amount,
		},
		{
			key: 'campaign',
			label: __( 'Campaign', 'donate-cz' ),
			render: ( row ) => row.campaign || '—',
		},
		{
			key: 'gateway',
			label: __( 'Gateway', 'donate-cz' ),
			render: ( row ) => (
				<>
					{ row.gateway }
					{ row.gateway_id ? (
						<code className="dcz-block dcz-small">
							{ row.gateway_id }
						</code>
					) : null }
				</>
			),
		},
		{
			key: 'status',
			label: __( 'Status', 'donate-cz' ),
			render: ( row ) => (
				<>
					<StatusBadge
						status={ row.status }
						label={ row.status_label }
					/>
					{ row.reason ? (
						<span className="dcz-muted dcz-small dcz-block">
							{ row.reason }
						</span>
					) : null }
					{ row.attention ? (
						<span className="dcz-block dcz-small">
							<span className="dcz-badge dcz-badge--error">
								{ __( 'Requires action', 'donate-cz' ) }
							</span>{ ' ' }
							{ __(
								'The gateway refused to cancel it. Cancel it in the gateway administration.',
								'donate-cz'
							) }
						</span>
					) : null }
				</>
			),
		},
		{
			key: 'payments',
			label: __( 'Payments', 'donate-cz' ),
			render: ( row ) => (
				<>
					{ row.payments }
					{ row.failed > 0 ? (
						<span className="dcz-muted dcz-small dcz-block">
							{ sprintf(
								/* translators: %d: number of failed payments. */
								_n(
									'%d failed',
									'%d failed',
									row.failed,
									'donate-cz'
								),
								row.failed
							) }
						</span>
					) : null }
				</>
			),
		},
		{
			key: 'next',
			label: __( 'Next payment', 'donate-cz' ),
			render: ( row ) => row.next || '–',
		},
		{
			key: 'created',
			label: __( 'Created', 'donate-cz' ),
			render: ( row ) => row.created,
		},
		{
			key: 'actions',
			label: __( 'Actions', 'donate-cz' ),
			render: ( row ) => (
				<CancelControl row={ row } onResult={ onResult } />
			),
		},
	];

	return (
		<div className="dcz-stack">
			<div
				className="dcz-segmented"
				role="group"
				aria-label={ __( 'Status', 'donate-cz' ) }
			>
				{ filters.map( ( option ) => (
					<button
						key={ option.value || 'all' }
						type="button"
						className="dcz-segmented__option"
						aria-pressed={ ( query.status || '' ) === option.value }
						onClick={ () => update( { status: option.value } ) }
					>
						{ option.label }
					</button>
				) ) }
			</div>
			<Notice type={ notice.type } text={ notice.text } />
			<Notice type="error" text={ error } />
			<section className="dcz-card">
				<DataTable
					caption={ __( 'Monthly donations', 'donate-cz' ) }
					columns={ columns }
					rows={ data ? data.rows : null }
					rowKey={ ( row ) => row.id }
					empty={ __( 'No monthly donations found.', 'donate-cz' ) }
					query={ query }
					sortBy=""
					onSort={ () => {} }
					loading={ loading }
				/>
				{ data ? (
					<Pagination
						page={ data.filters?.page || 1 }
						perPage={ data.per_page }
						total={ data.total }
						onPage={ ( page ) =>
							update( { paged: String( page ) } )
						}
					/>
				) : null }
			</section>
		</div>
	);
}
