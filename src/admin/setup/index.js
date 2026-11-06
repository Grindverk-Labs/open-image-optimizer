/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import SetupScreen from './setup-screen';

const container = document.getElementById( 'open-optimizer-setup' );
if ( container ) {
	createRoot( container ).render(
		<SetupScreen
			initialSettings={ window.openOptimizerSetup.settings }
			defaults={ window.openOptimizerSetup.defaults }
			capabilities={ window.openOptimizerSetup.capabilities }
			mediaUrl={ window.openOptimizerSetup.mediaUrl }
		/>
	);
}
