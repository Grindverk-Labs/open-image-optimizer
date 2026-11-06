/**
 * Media › Optimization Log.
 */
import { createRoot } from '@wordpress/element';

import LogsPage from './logs-page';
import './logs.scss';

const container = document.getElementById( 'open-optimizer-logs' );
if ( container ) {
	createRoot( container ).render(
		<LogsPage config={ window.openOptimizerLogs } />
	);
}
