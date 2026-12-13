/**
 * Media › Optimization Queue.
 */
import { createRoot } from '@wordpress/element';

import QueuePage from './queue-page';
import '../common/protocol';
import './queue.scss';

const container = document.getElementById( 'open-optimizer-queue' );
if ( container ) {
	createRoot( container ).render(
		<QueuePage config={ window.openOptimizerQueue } />
	);
}
