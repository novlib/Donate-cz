// Minimal React rendering for component tests (no extra test library).
import { act } from 'react';
import { createRoot } from 'react-dom/client';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

/**
 * Renders an element into a fresh container.
 *
 * @param {import('react').ReactElement} element Element.
 * @return {Promise<{container: HTMLElement, unmount: () => void}>} Rendered tree.
 */
export async function render( element ) {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	await act( async () => root.render( element ) );
	return {
		container,
		unmount: () => {
			act( () => root.unmount() );
			container.remove();
		},
	};
}

export { act };
