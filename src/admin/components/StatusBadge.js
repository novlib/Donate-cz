/**
 * Donation status as a badge with an icon and text (never color alone).
 */
import Icon from './Icon';

const TONES = {
	paid: [ 'success', 'check' ],
	pending: [ 'warning', 'clock' ],
	awaiting_transfer: [ 'warning', 'clock' ],
	failed: [ 'error', 'cross' ],
	abandoned: [ 'error', 'cross' ],
	refunded: [ 'info', 'undo' ],
	partially_refunded: [ 'info', 'undo' ],
	cancelled: [ 'neutral', 'dash' ],
	// Monthly donations.
	active: [ 'success', 'check' ],
	past_due: [ 'warning', 'clock' ],
	expired: [ 'neutral', 'dash' ],
	completed: [ 'info', 'check' ],
	// Donors.
	restricted: [ 'warning', 'clock' ],
	anonymized: [ 'neutral', 'dash' ],
};

/**
 * Tone and icon of a status.
 *
 * @param {string} status Status value.
 * @return {string[]} Tone and icon name.
 */
export function tone( status ) {
	return TONES[ status ] ?? [ 'neutral', 'dash' ];
}

/**
 * @param {Object} props        Props.
 * @param {string} props.status Status value.
 * @param {string} props.label  Translated label.
 * @return {import('react').ReactElement} Badge.
 */
export default function StatusBadge( { status, label } ) {
	const [ color, icon ] = tone( status );
	return (
		<span className={ `dcz-badge dcz-badge--${ color }` }>
			<Icon name={ icon } />
			{ label }
		</span>
	);
}
