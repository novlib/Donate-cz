/**
 * Table of a list: sortable headers (buttons with aria-sort), rows rendered
 * as text by the column functions, an empty message and a busy state.
 */
import { __ } from '@wordpress/i18n';

/**
 * @typedef {Object} Column
 * @property {string}                                     key    Column key.
 * @property {string}                                     label  Header text.
 * @property {string}                                     [sort] Sort key sent to the server.
 * @property {boolean}                                    [num]  Right-aligned numbers.
 * @property {(row: Object) => import('react').ReactNode} render Cell content.
 */

/**
 * @param {Object}                  props          Props.
 * @param {string}                  props.caption  Table caption (for screen readers).
 * @param {Column[]}                props.columns  Columns.
 * @param {Object[]|null}           props.rows     Rows (null while loading the first time).
 * @param {(row: Object) => string} props.rowKey   Unique key of a row.
 * @param {string}                  props.empty    Text when there are no rows.
 * @param {Object<string, string>}  props.query    Current query (orderby, order).
 * @param {string}                  props.sortBy   Default sort key.
 * @param {(key: string) => void}   props.onSort   Called with the sort key of a header.
 * @param {boolean}                 props.loading  A request is running.
 * @param {Object}                  [props.select] Row selection: {selected: string[], onChange(keys: string[]), label(row): string}.
 * @return {import('react').ReactElement} Table.
 */
export default function DataTable( {
	caption,
	columns,
	rows,
	rowKey,
	empty,
	query,
	sortBy,
	onSort,
	loading,
	select,
} ) {
	const keys = ( rows || [] ).map( rowKey );
	const chosen = select ? select.selected : [];
	const all = keys.length > 0 && keys.every( ( k ) => chosen.includes( k ) );
	const toggle = ( key, on ) =>
		select.onChange(
			on
				? [ ...chosen.filter( ( k ) => k !== key ), key ]
				: chosen.filter( ( k ) => k !== key )
		);
	const width = columns.length + ( select ? 1 : 0 );
	const orderby = query.orderby || sortBy;
	const order = query.order === 'asc' ? 'ascending' : 'descending';
	return (
		<div
			className={ `dcz-table-scroll ${ loading ? 'dcz-loading' : '' }` }
			aria-busy={ loading }
		>
			<table className="dcz-table">
				<caption className="dcz-visually-hidden">{ caption }</caption>
				<thead>
					<tr>
						{ select ? (
							<td className="dcz-check">
								<input
									type="checkbox"
									checked={ all }
									disabled={ keys.length === 0 }
									aria-label={ __(
										'Select all rows on this page',
										'donate-cz'
									) }
									onChange={ ( event ) =>
										select.onChange(
											event.target.checked
												? [
														...chosen.filter(
															( k ) =>
																! keys.includes(
																	k
																)
														),
														...keys,
													]
												: chosen.filter(
														( k ) =>
															! keys.includes( k )
													)
										)
									}
								/>
							</td>
						) : null }
						{ columns.map( ( column ) => {
							const sorted =
								column.sort && column.sort === orderby;
							return (
								<th
									key={ column.key }
									scope="col"
									className={ column.num ? 'dcz-num' : '' }
									aria-sort={ sorted ? order : undefined }
								>
									{ column.sort ? (
										<button
											type="button"
											className="dcz-sort"
											onClick={ () =>
												onSort( column.sort )
											}
										>
											{ column.label }
											<span
												className="dcz-sort__mark"
												aria-hidden="true"
											>
												{ sorted &&
													( order === 'ascending'
														? '↑'
														: '↓' ) }
											</span>
										</button>
									) : (
										column.label
									) }
								</th>
							);
						} ) }
					</tr>
				</thead>
				<tbody>
					{ rows && rows.length === 0 ? (
						<tr>
							<td colSpan={ width } className="dcz-empty">
								{ empty }
							</td>
						</tr>
					) : null }
					{ ( rows || [] ).map( ( row ) => (
						<tr key={ rowKey( row ) }>
							{ select ? (
								<td className="dcz-check">
									<input
										type="checkbox"
										checked={ chosen.includes(
											rowKey( row )
										) }
										aria-label={ select.label( row ) }
										onChange={ ( event ) =>
											toggle(
												rowKey( row ),
												event.target.checked
											)
										}
									/>
								</td>
							) : null }
							{ columns.map( ( column ) => (
								<td
									key={ column.key }
									className={ column.num ? 'dcz-num' : '' }
								>
									{ column.render( row ) }
								</td>
							) ) }
						</tr>
					) ) }
					{ rows === null ? (
						<tr>
							<td colSpan={ width } className="dcz-empty">
								{ __( 'Loading…', 'donate-cz' ) }
							</td>
						</tr>
					) : null }
				</tbody>
			</table>
		</div>
	);
}
