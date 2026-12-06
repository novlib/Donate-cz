/**
 * Entry of the administration app: mounts the screen named by the root
 * element (rendered by AdminShell::render_app()).
 */
import { createRoot } from 'react-dom/client';
import Dashboard from './dashboard/Dashboard';
import Donations from './lists/Donations';
import Donors from './lists/Donors';
import Subscriptions from './lists/Subscriptions';

const SCREENS = {
	dashboard: Dashboard,
	donations: Donations,
	subscriptions: Subscriptions,
	donors: Donors,
};

const root = document.getElementById( 'dcz-admin-app' );
const Screen = root ? SCREENS[ root.dataset.screen ] : undefined;

if ( root && Screen ) {
	createRoot( root ).render( <Screen /> );
}
