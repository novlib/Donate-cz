/**
 * System alerts (plain text from the server, links only to the admin).
 */
import { __ } from '@wordpress/i18n';
import Icon from './Icon';
import { safeUrl } from '../url';

const LABELS = {
	error: () => __( 'Error:', 'donate-cz' ),
	warning: () => __( 'Warning:', 'donate-cz' ),
	info: () => __( 'Note:', 'donate-cz' ),
};

/**
 * @param {Object}                                           props        Props.
 * @param {Array<{type: string, text: string, url: string}>} props.alerts Alerts.
 * @return {import('react').ReactElement|null} List.
 */
export default function Alerts( { alerts } ) {
	if ( ! alerts.length ) {
		return null;
	}
	return (
		<section aria-label={ __( 'System status', 'donate-cz' ) }>
			<ul className="dcz-alerts">
				{ alerts.map( ( alert, i ) => {
					const type = LABELS[ alert.type ] ? alert.type : 'info';
					return (
						<li
							key={ i }
							className={ `dcz-alert dcz-alert--${ type }` }
						>
							<Icon name={ type } size={ 18 } />
							<span className="dcz-alert__text">
								<span className="dcz-visually-hidden">
									{ LABELS[ type ]() }{ ' ' }
								</span>
								{ alert.text }
							</span>
							{ safeUrl( alert.url ) ? (
								<a href={ safeUrl( alert.url ) }>
									{ __( 'Open', 'donate-cz' ) }
								</a>
							) : null }
						</li>
					);
				} ) }
			</ul>
		</section>
	);
}
