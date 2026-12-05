/**
 * Income over time: one series, area with a 2px line, hover and keyboard
 * tooltip, and a table view (OPEN-QUESTIONS 150).
 */
import { useId, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { geometry, keyIndex, nearestIndex } from '../chart';
import { crowns } from '../format';

const WIDTH = 800;
const HEIGHT = 220;

/**
 * Text of one point.
 *
 * @param {Object} point Point.
 * @return {string} Text.
 */
function describe( point ) {
	return sprintf(
		/* translators: 1: date, 2: amount, 3: number of donations. */
		_n(
			'%1$s: %2$s, %3$s donation',
			'%1$s: %2$s, %3$s donations',
			point.count,
			'donate-cz'
		),
		point.label,
		point.amount,
		point.count
	);
}

/**
 * @param {Object} props        Props.
 * @param {Object} props.series Series {unit, points}.
 * @return {import('react').ReactElement} Chart card.
 */
export default function LineChart( { series } ) {
	const [ table, setTable ] = useState( false );
	const [ active, setActive ] = useState( -1 );
	const plot = useRef( null );
	const titleId = useId();
	const points = series.points;
	const { max, xs, ys, line, area } = geometry(
		points.map( ( p ) => p.sum ),
		WIDTH,
		HEIGHT
	);
	const title =
		series.unit === 'month'
			? __( 'Collected by month', 'donate-cz' )
			: __( 'Collected by day', 'donate-cz' );
	const point = active >= 0 ? points[ active ] : null;

	const onMove = ( event ) => {
		const box = plot.current.getBoundingClientRect();
		const x = ( ( event.clientX - box.left ) / box.width ) * WIDTH;
		setActive( nearestIndex( x, WIDTH, points.length ) );
	};
	const onKey = ( event ) => {
		const next = keyIndex( event.key, active, points.length );
		if ( next !== null ) {
			event.preventDefault();
			setActive( next );
		}
	};

	return (
		<section className="dcz-card" aria-labelledby={ titleId }>
			<div className="dcz-card__header">
				<div>
					<h3 className="dcz-subheading" id={ titleId }>
						{ title }
					</h3>
					<span className="dcz-muted dcz-small">
						{ __( 'Paid donations in the period.', 'donate-cz' ) }
					</span>
				</div>
				<button
					type="button"
					className="dcz-button dcz-button--link"
					aria-pressed={ table }
					onClick={ () => setTable( ! table ) }
				>
					{ table
						? __( 'Show as chart', 'donate-cz' )
						: __( 'Show as table', 'donate-cz' ) }
				</button>
			</div>
			<div className="dcz-card__body">
				{ table ? (
					<div className="dcz-table-scroll">
						<table className="dcz-table">
							<caption className="dcz-visually-hidden">
								{ title }
							</caption>
							<thead>
								<tr>
									<th scope="col">
										{ series.unit === 'month'
											? __( 'Month', 'donate-cz' )
											: __( 'Day', 'donate-cz' ) }
									</th>
									<th scope="col" className="dcz-num">
										{ __( 'Amount', 'donate-cz' ) }
									</th>
									<th scope="col" className="dcz-num">
										{ __( 'Donations', 'donate-cz' ) }
									</th>
								</tr>
							</thead>
							<tbody>
								{ points.map( ( p ) => (
									<tr key={ p.key }>
										<th scope="row">{ p.label }</th>
										<td className="dcz-num">
											{ p.amount }
										</td>
										<td className="dcz-num">{ p.count }</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				) : (
					<div className="dcz-chart">
						<div className="dcz-chart__y" aria-hidden="true">
							<span>{ crowns( max ) }</span>
							<span>{ crowns( max / 2 ) }</span>
							<span>{ crowns( 0 ) }</span>
						</div>
						<div className="dcz-chart__plot">
							<svg
								ref={ plot }
								className="dcz-chart__svg"
								viewBox={ `0 0 ${ WIDTH } ${ HEIGHT }` }
								preserveAspectRatio="none"
								tabIndex={ 0 }
								role="img"
								aria-label={ sprintf(
									/* translators: %s: chart title. */
									__(
										'%s. Use the arrow keys to read the values, or show the chart as a table.',
										'donate-cz'
									),
									title
								) }
								onMouseMove={ onMove }
								onMouseLeave={ () => setActive( -1 ) }
								onKeyDown={ onKey }
								onBlur={ () => setActive( -1 ) }
							>
								<line
									className="dcz-chart__grid"
									x1="0"
									y1="0.5"
									x2={ WIDTH }
									y2="0.5"
									vectorEffect="non-scaling-stroke"
								/>
								<line
									className="dcz-chart__grid"
									x1="0"
									y1={ HEIGHT / 2 }
									x2={ WIDTH }
									y2={ HEIGHT / 2 }
									vectorEffect="non-scaling-stroke"
								/>
								<path className="dcz-chart__area" d={ area } />
								<path
									className="dcz-chart__line"
									d={ line }
									vectorEffect="non-scaling-stroke"
								/>
								<line
									className="dcz-chart__axis"
									x1="0"
									y1={ HEIGHT - 0.5 }
									x2={ WIDTH }
									y2={ HEIGHT - 0.5 }
									vectorEffect="non-scaling-stroke"
								/>
								{ point ? (
									<line
										className="dcz-chart__cursor"
										x1={ xs[ active ] }
										y1="0"
										x2={ xs[ active ] }
										y2={ HEIGHT }
										vectorEffect="non-scaling-stroke"
									/>
								) : null }
							</svg>
							{ point ? (
								<span
									className="dcz-chart__tooltip"
									style={ {
										left: `${ ( xs[ active ] / WIDTH ) * 100 }%`,
										top: `${ Math.max( 0, ( ys[ active ] / HEIGHT ) * 100 - 25 ) }%`,
									} }
									aria-hidden="true"
								>
									{ describe( point ) }
								</span>
							) : null }
							<div className="dcz-chart__x" aria-hidden="true">
								<span>{ points[ 0 ]?.label }</span>
								<span>
									{
										points[
											Math.floor(
												( points.length - 1 ) / 2
											)
										]?.label
									}
								</span>
								<span>
									{ points[ points.length - 1 ]?.label }
								</span>
							</div>
							<p
								className="dcz-visually-hidden"
								aria-live="polite"
							>
								{ point ? describe( point ) : '' }
							</p>
						</div>
					</div>
				) }
			</div>
		</section>
	);
}
