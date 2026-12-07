/**
 * Donors (M11b). The profile, notes, merging and anonymization stay on the
 * PHP detail screen linked from the name.
 */
import { useEffect, useId, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import DataTable from '../components/DataTable';
import StatusBadge from '../components/StatusBadge';
import {
	ExportForm,
	FilterSelect,
	Notice,
	Pagination,
	Person,
	SearchBox,
	TestBadge,
	TestToggle,
} from '../components/ListParts';
import { nextSort } from './query';
import useList from './useList';

export const ROUTE = '/donate-cz/v1/admin/donors';
export const KEYS = [
	's',
	'status',
	'tag',
	'due',
	'test',
	'orderby',
	'order',
	'paged',
];

/**
 * Tag filter (one tag; applied on Enter or when leaving the field).
 *
 * @param {Object}                  props          Props.
 * @param {string}                  props.value    Current tag.
 * @param {(value: string) => void} props.onChange Called with the tag.
 * @return {import('react').ReactElement} Field.
 */
function TagFilter( { value, onChange } ) {
	const id = useId();
	const [ text, setText ] = useState( value );
	useEffect( () => setText( value ), [ value ] );
	const apply = () => {
		if ( text.trim() !== value ) {
			onChange( text.trim() );
		}
	};
	return (
		<span className="dcz-filter">
			<label htmlFor={ id } className="dcz-visually-hidden">
				{ __( 'Tag', 'donate-cz' ) }
			</label>
			<input
				id={ id }
				className="dcz-input dcz-tag-input"
				type="text"
				value={ text }
				maxLength={ 40 }
				placeholder={ __( 'Tag', 'donate-cz' ) }
				onChange={ ( event ) => setText( event.target.value ) }
				onBlur={ apply }
				onKeyDown={ ( event ) => {
					if ( event.key === 'Enter' ) {
						event.preventDefault();
						apply();
					}
				} }
			/>
		</span>
	);
}

/**
 * @return {import('react').ReactElement} Screen.
 */
export default function Donors() {
	const { query, update, data, error, loading } = useList( ROUTE, KEYS );
	const columns = [
		{
			key: 'name',
			label: __( 'Donor', 'donate-cz' ),
			sort: 'name',
			render: ( row ) => (
				<Person name={ row.name } email={ row.email } url={ row.url } />
			),
		},
		{
			key: 'donations',
			label: __( 'Donations', 'donate-cz' ),
			num: true,
			render: ( row ) => String( row.donations ),
		},
		{
			key: 'total',
			label: __( 'Total given', 'donate-cz' ),
			sort: 'total',
			num: true,
			render: ( row ) =>
				row.test ? (
					<>
						{ row.total } <TestBadge />
					</>
				) : (
					row.total
				),
		},
		{
			key: 'last',
			label: __( 'Last donation', 'donate-cz' ),
			sort: 'last',
			render: ( row ) => row.last || '—',
		},
		{
			key: 'tags',
			label: __( 'Tags', 'donate-cz' ),
			render: ( row ) =>
				( row.tags || [] ).length ? (
					<span className="dcz-tags">
						{ row.tags.map( ( tag ) => (
							<span key={ tag } className="dcz-badge">
								{ tag }
							</span>
						) ) }
					</span>
				) : (
					'—'
				),
		},
		{
			key: 'status',
			label: __( 'Status', 'donate-cz' ),
			render: ( row ) => (
				<StatusBadge status={ row.status } label={ row.status_label } />
			),
		},
	];
	const due = data?.due || 0;

	return (
		<div className="dcz-stack">
			{ due > 0 && query.due !== '1' ? (
				<div className="dcz-alert dcz-alert--warning">
					<span className="dcz-alert__text">
						{ sprintf(
							/* translators: %s: number of donors. */
							_n(
								'The archiving period of the receipts is over for %s donor. Review the donor and finish the anonymization.',
								'The archiving period of the receipts is over for %s donors. Review them and finish the anonymization.',
								due,
								'donate-cz'
							),
							String( due )
						) }
					</span>
					<button
						type="button"
						className="dcz-button dcz-button--link"
						onClick={ () => update( { due: '1' } ) }
					>
						{ __( 'Show them', 'donate-cz' ) }
					</button>
				</div>
			) : null }
			<div className="dcz-toolbar">
				<SearchBox
					label={ __( 'Search donors', 'donate-cz' ) }
					placeholder={ __(
						'E-mail, name, company or ID',
						'donate-cz'
					) }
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
				<TagFilter
					value={ query.tag }
					onChange={ ( tag ) => update( { tag } ) }
				/>
				<TestToggle
					checked={ query.test ? query.test === '1' : !! data?.test }
					onChange={ ( on ) => update( { test: on ? '1' : '0' } ) }
				/>
				{ query.due === '1' ? (
					<button
						type="button"
						className="dcz-chip"
						onClick={ () => update( { due: '' } ) }
					>
						{ __( 'Anonymization due', 'donate-cz' ) }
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
					caption={ __( 'Donors', 'donate-cz' ) }
					columns={ columns }
					rows={ data ? data.rows : null }
					rowKey={ ( row ) => row.id }
					empty={ __( 'No donors found.', 'donate-cz' ) }
					query={ query }
					sortBy="created"
					onSort={ ( key ) =>
						update( nextSort( query, key, 'created' ) )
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
