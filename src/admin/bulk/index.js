/**
 * Media › Bulk Optimize.
 */
import { createRoot } from '@wordpress/element';

import BulkPage from './bulk-page';
import '../common/protocol';
import './bulk.scss';

const container = document.getElementById( 'open-optimizer-bulk' );
if ( container ) {
	createRoot( container ).render(
		<BulkPage config={ window.openOptimizerBulk } />
	);
}
