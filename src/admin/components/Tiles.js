/**
 * Key figures of the period.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import { signedPercent } from '../format';
import { safeUrl } from '../url';

/**
 * One tile: label, icon, value and a note.
 *
 * @param {Object}                    props       Props.
 * @param {string}                    props.label Label.
 * @param {string}                    props.icon  Icon name (decorative).
 * @param {string}                    props.value Value.
 * @param {import('react').ReactNode} props.note  Note (text or element).
 * @return {import('react').ReactElement} Tile.
 */
function Tile( { label, icon, value, note } ) {
	return (
		<li className="dcz-card dcz-tile">
			<span className="dcz-tile__head">
				<span className="dcz-tile__label">{ label }</span>
				<span className="dcz-tile__icon">
					<Icon name={ icon } size={ 18 } />
				</span>
			</span>
			<span className="dcz-tile__value">{ value }</span>
			<span className="dcz-tile__note">{ note }</span>
		</li>
	);
}

/**
 * Change against the previous period: arrow, sign and text, never color alone.
 *
 * @param {Object}      props        Props.
 * @param {number|null} props.change Change in percent.
 * @return {import('react').ReactNode} Note.
 */
function Change( { change } ) {
	if ( change === null ) {
		return __( 'No previous period to compare', 'donate-cz' );
	}
	let tone = 'neutral';
	if ( change > 0 ) {
		tone = 'success';
	} else if ( change < 0 ) {
		tone = 'error';
	}
	return (
		<>
			<span className={ `dcz-badge dcz-badge--${ tone }` }>
				{ change !== 0 ? (
					<Icon name={ change > 0 ? 'up' : 'down' } size={ 12 } />
				) : null }
				{ signedPercent( change ) }
			</span>
			<span>{ __( 'against the previous period', 'donate-cz' ) }</span>
		</>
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
				icon="heart"
				value={ total.value }
				note={ <Change change={ total.change } /> }
			/>
			<Tile
				label={ __( 'Number of donations', 'donate-cz' ) }
				icon="bars"
				value={ String( count.value ) }
				note={ sprintf(
					/* translators: %s: average amount. */
					__( 'Average %s', 'donate-cz' ),
					count.average
				) }
			/>
			<Tile
				label={ __( 'Active monthly donors', 'donate-cz' ) }
				icon="repeat"
				value={ String( monthly.value ) }
				note={ sprintf(
					/* translators: %s: monthly recurring income. */
					__( 'MRR %s', 'donate-cz' ),
					monthly.mrr
				) }
			/>
			<Tile
				label={ __( 'Pending and failed payments', 'donate-cz' ) }
				icon="error"
				value={ String( attentionTotal ) }
				note={
					<>
						<span>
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
							) }
						</span>
						<a href={ safeUrl( attention.url ) }>
							{ __( 'Show in Donations', 'donate-cz' ) }
						</a>
					</>
				}
			/>
		</ul>
	);
}
