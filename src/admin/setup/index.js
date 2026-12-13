/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import '../common/protocol';
import SetupScreen from './setup-screen';

const container = document.getElementById( 'open-optimizer-setup' );
if ( container ) {
	createRoot( container ).render(
		<SetupScreen
			initialSettings={ window.openOptimizerSetup.settings }
			defaults={ window.openOptimizerSetup.defaults }
			capabilities={ window.openOptimizerSetup.capabilities }
			formatsBlocked={ window.openOptimizerSetup.formatsBlocked }
			savedUrl={ window.openOptimizerSetup.savedUrl }
			confirmedUrl={ window.openOptimizerSetup.confirmedUrl }
			toolsUrl={ window.openOptimizerSetup.toolsUrl }
		/>
	);
}
