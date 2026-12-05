/**
 * Period choice: 7 days, 30 days, 12 months or a custom range.
 */
import { useId, useState } from 'react';
import { __ } from '@wordpress/i18n';

export const CHOICES = [
	[ '7d', () => __( '7 days', 'donate-cz' ) ],
	[ '30d', () => __( '30 days', 'donate-cz' ) ],
	[ '12m', () => __( '12 months', 'donate-cz' ) ],
	[ 'custom', () => __( 'Custom…', 'donate-cz' ) ],
];

/**
 * @param {Object}                                                     props          Props.
 * @param {Object}                                                     props.value    Current {period, from, to}.
 * @param {(next: {period: string, from: string, to: string}) => void} props.onChange Called with the new period.
 * @return {import('react').ReactElement} Picker.
 */
export default function PeriodPicker( { value, onChange } ) {
	const [ custom, setCustom ] = useState( value.period === 'custom' );
	const [ from, setFrom ] = useState( value.from || '' );
	const [ to, setTo ] = useState( value.to || '' );
	const fromId = useId();
	const toId = useId();

	const choose = ( period ) => {
		if ( period === 'custom' ) {
			setCustom( true );
			return;
		}
		setCustom( false );
		onChange( { period, from: '', to: '' } );
	};

	return (
		<div className="dcz-row">
			<div
				className="dcz-segmented"
				role="group"
				aria-label={ __( 'Period', 'donate-cz' ) }
			>
				{ CHOICES.map( ( [ key, label ] ) => (
					<button
						key={ key }
						type="button"
						className="dcz-segmented__option"
						aria-pressed={
							key === 'custom'
								? custom
								: ! custom && value.period === key
						}
						onClick={ () => choose( key ) }
					>
						{ label() }
					</button>
				) ) }
			</div>
			{ custom ? (
				<form
					className="dcz-custom-range"
					onSubmit={ ( event ) => {
						event.preventDefault();
						onChange( { period: 'custom', from, to } );
					} }
				>
					<div className="dcz-field">
						<label htmlFor={ fromId }>
							{ __( 'From', 'donate-cz' ) }
						</label>
						<input
							id={ fromId }
							className="dcz-input"
							type="date"
							required
							value={ from }
							max={ to || undefined }
							onChange={ ( event ) =>
								setFrom( event.target.value )
							}
						/>
					</div>
					<div className="dcz-field">
						<label htmlFor={ toId }>
							{ __( 'To', 'donate-cz' ) }
						</label>
						<input
							id={ toId }
							className="dcz-input"
							type="date"
							required
							value={ to }
							min={ from || undefined }
							onChange={ ( event ) =>
								setTo( event.target.value )
							}
						/>
					</div>
					<button
						type="submit"
						className="dcz-button dcz-button--primary"
					>
						{ __( 'Show', 'donate-cz' ) }
					</button>
				</form>
			) : null }
		</div>
	);
}
