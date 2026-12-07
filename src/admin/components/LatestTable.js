/**
 * Latest donations with status badges.
 */
import { useId } from 'react';
import { __, _x } from '@wordpress/i18n';
import StatusBadge from './StatusBadge';
import { safeUrl } from '../url';

/**
 * Up to two initials of a name, for the decorative avatar.
 *
 * @param {string} name Donor name.
 * @return {string} Initials.
 */
export function initials( name ) {
	const words = String( name || '' )
		.trim()
		.split( /\s+/ )
		.filter( Boolean );
	if ( ! words.length ) {
		return '?';
	}
	const letters =
		words.length > 1
			? [ words[ 0 ], words[ words.length - 1 ] ]
			: [ words[ 0 ] ];
	return letters
		.map( ( word ) => Array.from( word )[ 0 ].toLocaleUpperCase() )
		.join( '' );
}

/**
 * @param {Object}   props        Props.
 * @param {Object[]} props.rows   Donations.
 * @param {string}   props.allUrl Link to all donations.
 * @return {import('react').ReactElement} Card with the table.
 */
export default function LatestTable( { rows, allUrl } ) {
	const titleId = useId();
	return (
		<section className="dcz-card" aria-labelledby={ titleId }>
			<div className="dcz-card__header">
				<h3 className="dcz-subheading" id={ titleId }>
					{ __( 'Recent donations', 'donate-cz' ) }
				</h3>
				<a href={ safeUrl( allUrl ) }>
					{ __( 'All donations', 'donate-cz' ) }
				</a>
			</div>
			{ rows.length === 0 ? (
				<p className="dcz-empty">
					{ __( 'No donations yet.', 'donate-cz' ) }
				</p>
			) : (
				<div className="dcz-table-scroll">
					<table className="dcz-table">
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Date', 'donate-cz' ) }
								</th>
								<th scope="col">
									{ __( 'Donor', 'donate-cz' ) }
								</th>
								<th scope="col">
									{ __( 'Campaign', 'donate-cz' ) }
								</th>
								<th scope="col" className="dcz-num">
									{ __( 'Amount', 'donate-cz' ) }
								</th>
								<th scope="col">
									{ __( 'Method', 'donate-cz' ) }
								</th>
								<th scope="col">
									{ __( 'Status', 'donate-cz' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( row ) => (
								<tr key={ row.id }>
									<td>
										{ safeUrl( row.url ) ? (
											<a href={ safeUrl( row.url ) }>
												{ row.date }
											</a>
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
									</td>
									<td>
										<span className="dcz-person">
											<span
												className="dcz-avatar"
												aria-hidden="true"
											>
												{ initials( row.donor ) }
											</span>
											{ row.donor }
										</span>
									</td>
									<td>{ row.campaign || '—' }</td>
									<td className="dcz-num">{ row.amount }</td>
									<td>{ row.method || '—' }</td>
									<td>
										<StatusBadge
											status={ row.status }
											label={ row.status_label }
										/>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
		</section>
	);
}
