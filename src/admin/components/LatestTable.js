/**
 * Latest donations with status badges.
 */
import { useId } from 'react';
import { __ } from '@wordpress/i18n';
import StatusBadge from './StatusBadge';
import { safeUrl } from '../url';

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
									</td>
									<td>{ row.donor }</td>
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
