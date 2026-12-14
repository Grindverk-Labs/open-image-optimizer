/**
 * Media › Optimization Log.
 */
import { createRoot } from '@wordpress/element';

import LogsPage from './logs-page';
import { setLimits } from '../media/messages';
import '../common/protocol';
import './logs.scss';

const container = document.getElementById( 'open-optimizer-logs' );
setLimits( window.openOptimizerLogs?.limits );
if ( container ) {
	createRoot( container ).render(
		<LogsPage config={ window.openOptimizerLogs } />
	);
}
