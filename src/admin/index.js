/**
 * Entry of the administration app: mounts the screen named by the root
 * element (rendered by AdminShell::render_app()).
 */
import { createRoot } from 'react-dom/client';
import Dashboard from './dashboard/Dashboard';

const SCREENS = {
	dashboard: Dashboard,
};

const root = document.getElementById( 'dcz-admin-app' );
const Screen = root ? SCREENS[ root.dataset.screen ] : undefined;

if ( root && Screen ) {
	createRoot( root ).render( <Screen /> );
}
