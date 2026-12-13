/**
 * Donors (M11b). The profile, notes, merging and anonymization stay on the
 * PHP detail screen linked from the name.
 */
import { useId, useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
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
} from '../components/ListParts';
import { nextSort } from './query';
import useList from './useList';

export const ROUTE = '/donate-cz/v1/admin/donors';
export const KEYS = [
	's',
	'status',
	'tag',
	'due',
	'orderby',
	'order',
	'paged',
];

export const TAGS_ROUTE = '/donate-cz/v1/admin/donors/tags';

/**
 * Short help on what tags are for (point 8 of M12).
 *
 * @return {import('react').ReactElement} Help.
 */
export function TagHelp() {
	return (
		<details className="dcz-help">
			<summary>{ __( 'What are tags for?', 'donate-cz' ) }</summary>
			<p>
				{ __(
					'Tags are your own labels for donors, for example “regular donor”, “company”, “VIP”, “newsletter” or “needs a receipt”. They are visible only in the administration and donors never see them.',
					'donate-cz'
				) }
			</p>
			<ul>
				<li>
					{ __(
						'Assign: open a donor and type the tags separated by commas, or select donors in this list and add a tag to all of them at once.',
						'donate-cz'
					) }
				</li>
				<li>
					{ __(
						'Filter: choose a tag in the Tag filter or click a tag in the table.',
						'donate-cz'
					) }
				</li>
				<li>
					{ __(
						'Export: the CSV export of donors has a Tags column and follows the current filter, so you can export, for example, only the VIP donors.',
						'donate-cz'
					) }
				</li>
			</ul>
		</details>
	);
}

/**
 * Adds or removes a tag on the selected donors.
 *
 * @param {Object}                               props          Props.
 * @param {string[]}                             props.selected Selected donor IDs.
 * @param {Array<{value: string}>}               props.tags     Tags in use (suggestions).
 * @param {(type: string, text: string) => void} props.onDone   Called with a notice after the change.
 * @param {() => void}                           props.onClear  Clears the selection.
 * @return {import('react').ReactElement} Bar.
 */
export function BulkTags( { selected, tags, onDone, onClear } ) {
	const id = useId();
	const [ text, setText ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const send = ( key ) => {
		if ( text.trim() === '' ) {
			return;
		}
		setBusy( true );
		apiFetch( {
			path: TAGS_ROUTE,
			method: 'POST',
			data: { ids: selected, [ key ]: text.trim() },
		} )
			.then( ( result ) => {
				setText( '' );
				onDone( 'success', result?.message || '' );
			} )
			.catch( ( failure ) =>
				onDone(
					'error',
					failure?.message ||
						__( 'The tags could not be changed.', 'donate-cz' )
				)
			)
			.finally( () => setBusy( false ) );
	};
	return (
		<div
			className="dcz-bulk"
			role="group"
			aria-label={ __( 'Tags of the selected donors', 'donate-cz' ) }
		>
			<span className="dcz-small">
				{ sprintf(
					/* translators: %s: number of donors. */
					_n(
						'%s donor selected',
						'%s donors selected',
						selected.length,
						'donate-cz'
					),
					String( selected.length )
				) }
			</span>
			<label htmlFor={ id } className="dcz-visually-hidden">
				{ __( 'Tag', 'donate-cz' ) }
			</label>
			<input
				id={ id }
				className="dcz-input dcz-tag-input"
				type="text"
				list={ id + '-list' }
				value={ text }
				maxLength={ 200 }
				placeholder={ __( 'Tag, e.g. VIP', 'donate-cz' ) }
				onChange={ ( event ) => setText( event.target.value ) }
			/>
			<datalist id={ id + '-list' }>
				{ tags.map( ( tag ) => (
					<option key={ tag.value } value={ tag.value } />
				) ) }
			</datalist>
			<button
				type="button"
				className="dcz-button dcz-button--primary"
				disabled={ busy || text.trim() === '' }
				onClick={ () => send( 'add' ) }
			>
				{ __( 'Add tag', 'donate-cz' ) }
			</button>
			<button
				type="button"
				className="dcz-button"
				disabled={ busy || text.trim() === '' }
				onClick={ () => send( 'remove' ) }
			>
				{ __( 'Remove tag', 'donate-cz' ) }
			</button>
			<button
				type="button"
				className="dcz-button dcz-button--link"
				disabled={ busy }
				onClick={ onClear }
			>
				{ __( 'Clear selection', 'donate-cz' ) }
			</button>
		</div>
	);
}

/**
 * @return {import('react').ReactElement} Screen.
 */
export default function Donors() {
	const { query, update, data, error, loading, reload } = useList(
		ROUTE,
		KEYS
	);
	const [ selected, setSelected ] = useState( [] );
	const [ notice, setNotice ] = useState( null );
	const canTag = Boolean( data?.can_tag );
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
							<button
								key={ tag }
								type="button"
								className="dcz-badge dcz-badge--neutral dcz-tag"
								title={ __(
									'Show donors with this tag',
									'donate-cz'
								) }
								onClick={ () => update( { tag } ) }
							>
								{ tag }
							</button>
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
				<FilterSelect
					label={ __( 'Tag', 'donate-cz' ) }
					allLabel={ __( 'All tags', 'donate-cz' ) }
					options={ data?.tags || [] }
					value={ query.tag }
					onChange={ ( tag ) => update( { tag } ) }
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
			<TagHelp />
			{ canTag && selected.length > 0 ? (
				<BulkTags
					selected={ selected }
					tags={ data?.tags || [] }
					onDone={ ( type, text ) => {
						setNotice( { type, text } );
						if ( type === 'success' ) {
							setSelected( [] );
							reload();
						}
					} }
					onClear={ () => setSelected( [] ) }
				/>
			) : null }
			<Notice type="error" text={ error } />
			{ notice ? (
				<Notice type={ notice.type } text={ notice.text } />
			) : null }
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
					select={
						canTag
							? {
									selected,
									onChange: setSelected,
									label: ( row ) =>
										sprintf(
											/* translators: %s: donor name. */
											__( 'Select %s', 'donate-cz' ),
											row.name || row.email
										),
								}
							: undefined
					}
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
