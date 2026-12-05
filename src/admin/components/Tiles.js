/**
 * Key figures of the period.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { signedPercent } from '../format';
import { safeUrl } from '../url';

/**
 * One tile: label, value and a note.
 *
 * @param {Object}                    props       Props.
 * @param {string}                    props.label Label.
 * @param {string}                    props.value Value.
 * @param {import('react').ReactNode} props.note  Note (text or element).
 * @return {import('react').ReactElement} Tile.
 */
function Tile( { label, value, note } ) {
	return (
		<li className="dcz-card dcz-tile">
			<span className="dcz-tile__label">{ label }</span>
			<span className="dcz-tile__value">{ value }</span>
			<span className="dcz-tile__note">{ note }</span>
		</li>
	);
}

/**
 * @param {Object} props       Props.
 * @param {Object} props.tiles Tiles from the REST route.
 * @return {import('react').ReactElement} Tiles.
 */
export default function Tiles( { tiles } ) {
	const { total, count, monthly, attention } = tiles;
	const attentionTotal = attention.waiting + attention.failed;
	return (
		<ul className="dcz-tiles">
			<Tile
				label={ __( 'Total collected', 'donate-cz' ) }
				value={ total.value }
				note={
					total.change === null
						? __( 'No previous period to compare', 'donate-cz' )
						: sprintf(
								/* translators: %s: change in percent, for example +12.5 %. */
								__(
									'%s against the previous period',
									'donate-cz'
								),
								signedPercent( total.change )
							)
				}
			/>
			<Tile
				label={ __( 'Number of donations', 'donate-cz' ) }
				value={ String( count.value ) }
				note={ sprintf(
					/* translators: %s: average amount. */
					__( 'Average %s', 'donate-cz' ),
					count.average
				) }
			/>
			<Tile
				label={ __( 'Active monthly donors', 'donate-cz' ) }
				value={ String( monthly.value ) }
				note={ sprintf(
					/* translators: %s: monthly recurring income. */
					__( 'MRR %s', 'donate-cz' ),
					monthly.mrr
				) }
			/>
			<Tile
				label={ __( 'Pending and failed payments', 'donate-cz' ) }
				value={ String( attentionTotal ) }
				note={
					<>
						{ sprintf(
							/* translators: 1: payments waiting, 2: payments failed in the period. */
							_n(
								'%1$s waiting, %2$s failed',
								'%1$s waiting, %2$s failed',
								attentionTotal,
								'donate-cz'
							),
							attention.waiting,
							attention.failed
						) }{ ' ' }
						<a href={ safeUrl( attention.url ) }>
							{ __( 'Show in Donations', 'donate-cz' ) }
						</a>
					</>
				}
			/>
		</ul>
	);
}
