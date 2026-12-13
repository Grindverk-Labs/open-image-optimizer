/**
 * Mounts the optimization panel into every `.open-optimizer-panel`
 * container: list-table cells and the edit-screen meta box on load, and the
 * Attachment details modal whenever it (re-)renders.
 */
import { createRoot } from '@wordpress/element';

import { cancelOnUnload } from '../../runner/api';
import { setLimits } from './messages';
import { attachGridBulk } from './grid-bulk';
import OptimizationPanel from './optimization-panel';
import { isPreviewing, previewJobs } from './previews';
import '../common/protocol';
import './panel.scss';

setLimits( window.openOptimizerMedia?.limits );
attachGridBulk( window.openOptimizerMedia );

const roots = new Map();

/**
 * @param {HTMLElement} container
 */
function mount( container ) {
	if ( roots.has( container ) ) {
		return;
	}
	const { attachmentId, context, status } = container.dataset;
	container.replaceChildren();
	// The modal saves its "compat" form on any change event; keep ours out.
	for ( const type of [ 'change', 'input', 'keydown' ] ) {
		container.addEventListener( type, ( event ) =>
			event.stopPropagation()
		);
	}
	const root = createRoot( container );
	roots.set( container, root );
	root.render(
		<OptimizationPanel
			attachmentId={ Number( attachmentId ) }
			initialStatus={ status ? JSON.parse( status ) : null }
			context={ context }
			config={ window.openOptimizerMedia }
		/>
	);
}

function scan() {
	for ( const [ container, root ] of roots ) {
		if ( ! container.isConnected ) {
			root.unmount();
			roots.delete( container );
		}
	}
	document
		.querySelectorAll( '.open-optimizer-panel[data-attachment-id]' )
		.forEach( mount );
}

let scheduled = false;
new window.MutationObserver( () => {
	if ( ! scheduled ) {
		scheduled = true;
		window.requestAnimationFrame( () => {
			scheduled = false;
			scan();
		} );
	}
} ).observe( document.body, { childList: true, subtree: true } );
scan();

// Jobs carry on from the next page; only an open preview would be lost.
window.addEventListener( 'beforeunload', ( event ) => {
	if ( isPreviewing() ) {
		event.preventDefault();
		event.returnValue = '';
	}
} );
// Left anyway: cancel the held jobs, so the images aren't left busy.
window.addEventListener( 'pagehide', () => {
	const runner = window.openOptimizerRunner;
	if ( isPreviewing() && runner?.restRoot ) {
		cancelOnUnload( previewJobs(), runner );
	}
} );
