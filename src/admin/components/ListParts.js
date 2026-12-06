/**
 * Small parts of the list screens: search, filter select, pagination,
 * CSV export form, notices and the donor cell.
 */
import { useEffect, useId, useState } from 'react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { initials } from './LatestTable';
import { safeUrl } from '../url';

/**
 * Search box; searches on Enter or the button, not on every key.
 *
 * @param {Object}                  props             Props.
 * @param {string}                  props.label       Accessible label.
 * @param {string}                  props.placeholder Placeholder.
 * @param {string}                  props.value       Current search.
 * @param {(value: string) => void} props.onSearch    Called with the new search.
 * @return {import('react').ReactElement} Form.
 */
export function SearchBox( { label, placeholder, value, onSearch } ) {
	const id = useId();
	const [ text, setText ] = useState( value );
	useEffect( () => setText( value ), [ value ] );
	return (
		<form
			className="dcz-search"
			role="search"
			onSubmit={ ( event ) => {
				event.preventDefault();
				onSearch( text.trim() );
			} }
		>
			<label htmlFor={ id } className="dcz-visually-hidden">
				{ label }
			</label>
			<input
				id={ id }
				className="dcz-input dcz-search__input"
				type="search"
				value={ text }
				placeholder={ placeholder }
				maxLength={ 100 }
				onChange={ ( event ) => setText( event.target.value ) }
			/>
			<button type="submit" className="dcz-button">
				{ __( 'Search', 'donate-cz' ) }
			</button>
		</form>
	);
}

/**
 * Select of a filter with an "all" option.
 *
 * @param {Object}                                props          Props.
 * @param {string}                                props.label    Accessible label.
 * @param {string}                                props.allLabel Text of the empty option.
 * @param {Array<{value: string, label: string}>} props.options  Options.
 * @param {string}                                props.value    Current value.
 * @param {(value: string) => void}               props.onChange Called with the new value.
 * @return {import('react').ReactElement} Select.
 */
export function FilterSelect( { label, allLabel, options, value, onChange } ) {
	const id = useId();
	return (
		<span className="dcz-filter">
			<label htmlFor={ id } className="dcz-visually-hidden">
				{ label }
			</label>
			<select
				id={ id }
				className="dcz-input dcz-select"
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
			>
				<option value="">{ allLabel }</option>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>
						{ option.label }
					</option>
				) ) }
			</select>
		</span>
	);
}

/**
 * Pagination with the range of rows.
 *
 * @param {Object}                 props         Props.
 * @param {number}                 props.page    Current page (1-based).
 * @param {number}                 props.perPage Rows per page.
 * @param {number}                 props.total   Number of rows.
 * @param {(page: number) => void} props.onPage  Called with a new page.
 * @return {import('react').ReactElement|null} Navigation.
 */
export function Pagination( { page, perPage, total, onPage } ) {
	const pages = Math.max( 1, Math.ceil( total / perPage ) );
	const from = total === 0 ? 0 : ( page - 1 ) * perPage + 1;
	const to = Math.min( total, page * perPage );
	return (
		<nav
			className="dcz-pagination"
			aria-label={ __( 'Pages of the list', 'donate-cz' ) }
		>
			<span className="dcz-muted">
				{ sprintf(
					/* translators: 1: first row, 2: last row, 3: number of rows. */
					__( '%1$d–%2$d of %3$d', 'donate-cz' ),
					from,
					to,
					total
				) }
			</span>
			{ pages > 1 ? (
				<span className="dcz-pagination__pages">
					<button
						type="button"
						className="dcz-button"
						disabled={ page <= 1 }
						onClick={ () => onPage( page - 1 ) }
					>
						{ __( 'Previous', 'donate-cz' ) }
					</button>
					<span aria-current="page">
						{ sprintf(
							/* translators: 1: current page, 2: number of pages. */
							__( 'Page %1$d of %2$d', 'donate-cz' ),
							page,
							pages
						) }
					</span>
					<button
						type="button"
						className="dcz-button"
						disabled={ page >= pages }
						onClick={ () => onPage( page + 1 ) }
					>
						{ __( 'Next', 'donate-cz' ) }
					</button>
				</span>
			) : null }
		</nav>
	);
}

/**
 * The existing CSV export (admin-post form with its own nonce), shown only
 * when the server sent it (users with dcz_export).
 *
 * @param {Object}                                                       props        Props.
 * @param {{url: string, fields: Object<string, string>}|null|undefined} props.export Form data.
 * @return {import('react').ReactElement|null} Form.
 */
export function ExportForm( { export: form } ) {
	const action = form ? safeUrl( form.url ) : '';
	if ( ! action ) {
		return null;
	}
	return (
		<form method="post" action={ action }>
			{ Object.entries( form.fields || {} ).map( ( [ name, value ] ) => (
				<input
					key={ name }
					type="hidden"
					name={ name }
					value={ String( value ) }
				/>
			) ) }
			<button type="submit" className="dcz-button">
				{ __( 'Export CSV', 'donate-cz' ) }
			</button>
		</form>
	);
}

/**
 * Result of an action or a load error.
 *
 * @param {Object} props      Props.
 * @param {string} props.type success or error.
 * @param {string} props.text Text.
 * @return {import('react').ReactElement|null} Notice.
 */
export function Notice( { type, text } ) {
	if ( ! text ) {
		return null;
	}
	const tone = type === 'success' ? 'info' : 'error';
	return (
		<div
			className={ `dcz-alert dcz-alert--${ tone }` }
			role={ type === 'success' ? 'status' : 'alert' }
		>
			<span className="dcz-alert__text">{ text }</span>
		</div>
	);
}

/**
 * "Include test donations" switch of the totals (TotalsScope on the server).
 *
 * @param {Object}                props          Props.
 * @param {boolean}               props.checked  Whether test donations count.
 * @param {(on: boolean) => void} props.onChange Called with the new state.
 * @return {import('react').ReactElement} Checkbox with its label.
 */
export function TestToggle( { checked, onChange } ) {
	const id = useId();
	return (
		<span className="dcz-filter dcz-check">
			<input
				id={ id }
				type="checkbox"
				checked={ checked }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
			<label htmlFor={ id }>
				{ __( 'Include test donations', 'donate-cz' ) }
			</label>
		</span>
	);
}

/**
 * "Test" label of a donation or of a total that includes test donations.
 *
 * @return {import('react').ReactElement} Badge.
 */
export function TestBadge() {
	return (
		<span className="dcz-badge">
			{ _x( 'Test', 'badge of a test donation', 'donate-cz' ) }
		</span>
	);
}

/**
 * Person cell: decorative initials, name (a link when given) and e-mail.
 *
 * @param {Object} props       Props.
 * @param {string} props.name  Name ('' shows a dash).
 * @param {string} props.email E-mail.
 * @param {string} [props.url] Detail link.
 * @return {import('react').ReactElement} Cell.
 */
export function Person( { name, email, url } ) {
	const link = safeUrl( url );
	const label = name || '—';
	return (
		<span className="dcz-person">
			<span className="dcz-avatar" aria-hidden="true">
				{ initials( name || email ) }
			</span>
			<span className="dcz-person__text">
				{ link ? <a href={ link }>{ label }</a> : label }
				{ email ? (
					<span className="dcz-muted dcz-small dcz-block">
						{ email }
					</span>
				) : null }
			</span>
		</span>
	);
}
