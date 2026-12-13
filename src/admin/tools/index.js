/**
 * Tools › Image Optimizer.
 */
import { createRoot } from '@wordpress/element';

import '../common/build';
import ToolsPage from './tools-page';

const container = document.getElementById( 'open-optimizer-tools' );
if ( container ) {
	createRoot( container ).render(
		<ToolsPage config={ window.openOptimizerTools } />
	);
}
