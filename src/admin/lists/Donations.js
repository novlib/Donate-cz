/**
 * One-time donations and payments (M11b). Detail stays the PHP screen
 * linked from the date (refund, mark paid, receipt box).
 */
import { __, _x, sprintf } from '@wordpress/i18n';
import DataTable from '../components/DataTable';
import StatusBadge from '../components/StatusBadge';
import {
	ExportForm,
	FilterSelect,
	Notice,
	Pagination,
	Person,
	SearchBox,
} from '../components/ListParts';
import { nextSort } from './query';
import useList from './useList';
import { safeUrl } from '../url';

export const ROUTE = '/donate-cz/v1/admin/donations';
export const KEYS = [
	's',
	'status',
	'mode',
	'campaign',
	'orderby',
	'order',
	'paged',
];

/**
 * @return {import('react').ReactElement} Screen.
 */
export default function Donations() {
	const { query, update, data, error, loading } = useList( ROUTE, KEYS );
	const columns = [
		{
			key: 'date',
			label: __( 'Date', 'donate-cz' ),
			sort: 'date',
			render: ( row ) => (
				<>
					{ safeUrl( row.url ) ? (
						<a href={ safeUrl( row.url ) }>{ row.date }</a>
					) : (
						row.date
					) }
					{ row.test ? (
						<>
							{ ' ' }
							<span className="dcz-badge">
								{ _x(
									'Test',
									'badge of a test donation',
									'donate-cz'
								) }
							</span>
						</>
					) : null }
				</>
			),
		},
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
			sort: 'amount',
			num: true,
			render: ( row ) => (
				<>
					{ row.amount }
					{ row.refunded ? (
						<span className="dcz-muted dcz-small dcz-block">
							{ sprintf(
								/* translators: %s: amount. */
								__( 'refunded %s', 'donate-cz' ),
								row.refunded
							) }
						</span>
					) : null }
				</>
			),
		},
		{
			key: 'campaign',
			label: __( 'Campaign', 'donate-cz' ),
			render: ( row ) => row.campaign || '—',
		},
		{
			key: 'status',
			label: __( 'Status', 'donate-cz' ),
			sort: 'status',
			render: ( row ) => (
				<StatusBadge status={ row.status } label={ row.status_label } />
			),
		},
		{
			key: 'method',
			label: __( 'Payment method', 'donate-cz' ),
			render: ( row ) => row.method || '—',
		},
	];

	return (
		<div className="dcz-stack">
			<div className="dcz-toolbar">
				<SearchBox
					label={ __( 'Search donations', 'donate-cz' ) }
					placeholder={ __( 'E-mail, name or ID', 'donate-cz' ) }
					value={ query.s }
					onSearch={ ( s ) => update( { s } ) }
				/>
				<FilterSelect
					label={ __( 'Status', 'donate-cz' ) }
					allLabel={ __( 'All statuses', 'donate-cz' ) }
					options={ data?.statuses || [] }
					value={ query.status }
					onChange={ ( status ) => update( { status } ) }
				/>
				<FilterSelect
					label={ __( 'Mode', 'donate-cz' ) }
					allLabel={ __( 'Test and live', 'donate-cz' ) }
					options={ [
						{ value: 'live', label: __( 'Live', 'donate-cz' ) },
						{ value: 'test', label: __( 'Test', 'donate-cz' ) },
					] }
					value={ query.mode }
					onChange={ ( mode ) => update( { mode } ) }
				/>
				{ query.campaign ? (
					<button
						type="button"
						className="dcz-chip"
						onClick={ () => update( { campaign: '' } ) }
					>
						{ __( 'One campaign only', 'donate-cz' ) }
						<span aria-hidden="true">×</span>
						<span className="dcz-visually-hidden">
							{ __( 'Remove the filter', 'donate-cz' ) }
						</span>
					</button>
				) : null }
				<span className="dcz-toolbar__end">
					<ExportForm export={ data?.export } />
				</span>
			</div>
			<Notice type="error" text={ error } />
			<section className="dcz-card">
				<DataTable
					caption={ __( 'Donations', 'donate-cz' ) }
					columns={ columns }
					rows={ data ? data.rows : null }
					rowKey={ ( row ) => String( row.id ) }
					empty={ __( 'No donations found.', 'donate-cz' ) }
					query={ query }
					sortBy="date"
					onSort={ ( key ) =>
						update( nextSort( query, key, 'date' ) )
					}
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
