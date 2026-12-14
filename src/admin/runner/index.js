/**
 * The queue runner on every admin page. One tab per site and
 * user leads and runs the queue; the others mirror its state over a
 * BroadcastChannel and forward wake-ups to it. Every tab renders the admin
 * bar widget, and the Media pages a progress notice.
 *
 * Other scripts on the page (the media panel) use
 * `window.openOptimizerRunner.wake()` and listen for the
 * `open-optimizer:runner` event, whose detail is { state, event }.
 */
import apiFetch from '@wordpress/api-fetch';
import { createRoot } from '@wordpress/element';

import { releaseOnUnload } from '../../runner/api';
import { electLeader } from '../../runner/leader';
import { createQueueRunner } from '../../runner/queue-runner';
import { reportBrowser } from '../../runner/report';
import { createWorkerClient } from '../../runner/worker-client';
import ProgressStrip from './progress-strip';
import { createStore, mergeRunnerState } from './store';
import { countUploading, UPLOAD_ROUTE } from './uploads';
import Widget from './widget';
import './progress.scss';
import '../common/protocol';
import './widget.scss';

const config = window.openOptimizerRunner;
// `progress` is the queue in images, from whichever answered last: the
// runner's claims or the server summary.
const store = createStore( {
	runner: null,
	summary: config.initial,
	claimable: config.initial?.claimable ?? 0,
	bulkWaiting: config.initial?.bulkWaiting ?? 0,
	progress: config.initial?.progress ?? null,
	uploading: 0, // Files this page is still uploading.
} );
let runnerProgress = '';
const channel =
	'BroadcastChannel' in window
		? new BroadcastChannel( config.channel )
		: null;

let runner = null;
let election = null;

/**
 * Shares runner state with this page's scripts and the other tabs.
 *
 * @param {Object}  state      Runner state.
 * @param {Object}  [event]    What just happened ({ type, item, result }).
 * @param {boolean} [local]    Only this page (the message came from another tab).
 * @param {boolean} [snapshot] Cached state answered to `hello` (may predate this page's summary).
 */
function publish( state, event, local = false, snapshot = false ) {
	const { changes, lastProgress } = mergeRunnerState( store.get(), state, {
		snapshot,
		lastProgress: runnerProgress,
	} );
	runnerProgress = lastProgress;
	store.set( changes );
	window.dispatchEvent(
		new window.CustomEvent( 'open-optimizer:runner', {
			detail: { state, event },
		} )
	);
	if ( ! local ) {
		channel?.postMessage( { type: 'state', state, event } );
	}
}

/** Starts the runner in this tab, once it leads. */
function lead() {
	runner = createQueueRunner( {
		createWorker: () => createWorkerClient( config ),
	} );
	runner.subscribe( ( state, event ) =>
		publish(
			state,
			event && {
				type: event.type,
				item: event.item,
				result: event.result,
			}
		)
	);
	runner.start();
}

/** Stops the runner if this tab stops leading. */
function stepDown() {
	runner?.stop();
	runner = null;
}

/**
 * Looks for work now, in whichever tab leads.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.retry] Skip an error backoff (false for Heartbeat).
 */
function wake( { retry = true } = {} ) {
	if ( runner ) {
		runner.wake( { retry } );
	} else {
		channel?.postMessage( { type: 'wake', retry } );
	}
}

function elect() {
	election = electLeader( config.lockName, {
		onLead: lead,
		onLose: stepDown,
	} );
	channel?.postMessage( { type: 'hello' } );
}

if ( channel ) {
	channel.onmessage = ( { data } ) => {
		if ( data?.type === 'state' && ! runner ) {
			publish( data.state, data.event, true, !! data.snapshot );
		} else if ( data?.type === 'wake' ) {
			runner?.wake( { retry: data.retry !== false } );
		} else if ( data?.type === 'hello' && runner ) {
			channel.postMessage( {
				type: 'state',
				state: runner.getState(),
				snapshot: true,
			} );
		}
	};
}

// Hand leases back as the page goes away, so the next page resumes them.
window.addEventListener( 'pagehide', () => {
	if ( runner ) {
		releaseOnUnload( runner.leases(), config );
		runner.stop( { release: false } );
		runner = null;
	}
	election?.stop();
	election = null;
} );
window.addEventListener( 'pageshow', ( event ) => {
	if ( event.persisted && ! election ) {
		elect(); // Restored from the back/forward cache.
	}
} );

// Heartbeat: ask for the queue summary; wake when there's work.
const $ = window.jQuery;
if ( $ ) {
	$( document ).on( 'heartbeat-send', ( event, data ) => {
		data.open_optimizer = 1;
	} );
	$( document ).on( 'heartbeat-tick', ( event, data ) => {
		const summary = data?.open_optimizer;
		if ( summary ) {
			store.set( {
				summary,
				claimable: summary.claimable ?? 0,
				bulkWaiting: summary.bulkWaiting ?? 0,
				progress: summary.progress,
			} );
			// Doesn't cut an error backoff short, but restarts a runner
			// that stopped while signed out.
			if ( summary.claimable > 0 || summary.bulkWaiting > 0 ) {
				wake( { retry: false } );
			}
		}
	} );
}

// Uploads and image edits in this tab: the block editor, WP 7.2's client-side
// media pipeline, and REST image editing go through apiFetch.
apiFetch.use( ( options, next ) => {
	const result = next( options );
	const path = options.path || options.url || '';
	if (
		( options.method || 'GET' ).toUpperCase() === 'POST' &&
		UPLOAD_ROUTE.test( path )
	) {
		Promise.resolve( result )
			.then( () => window.setTimeout( wake, 500 ) )
			.catch( () => {} );
	}
	return result;
} );

// The classic uploader (Media › Add New), the media modal/grid uploader, and
// WP 7.2+'s client-side upload store: wake after every file so a long upload
// optimizes while it goes on, and count remaining files for the progress strip.
const uploading = { classic: null, queue: null, pipeline: null };
const countUploads = () => {
	const next = countUploading( uploading );
	if ( next !== store.get().uploading ) {
		store.set( { uploading: next } );
	}
};
const uploaded = () => {
	countUploads();
	wake();
};

/**
 * Follows the classic uploader. Core makes it in a jQuery ready callback,
 * which can run after ours (and after `load`), so look again once the
 * other ready callbacks have run.
 *
 * @param {boolean} [retry] Look again if it isn't there yet.
 */
function followClassic( retry = true ) {
	const classic = window.uploader;
	if ( ! classic?.bind ) {
		if ( retry ) {
			window.setTimeout( () => followClassic( false ), 0 );
		}
		return;
	}
	uploading.classic = classic;
	for ( const event of [ 'FilesAdded', 'FilesRemoved', 'Error' ] ) {
		classic.bind( event, countUploads );
	}
	classic.bind( 'FileUploaded', uploaded );
	classic.bind( 'UploadComplete', uploaded );
}

/** Follows the uploads of the media modal and the grid view. */
function followQueue() {
	const queue = window.wp?.Uploader?.queue;
	if ( ! queue?.on ) {
		return;
	}
	uploading.queue = queue;
	queue.on( 'add remove change:id', countUploads );
	queue.on( 'change:uploading', ( attachment, busy ) =>
		busy ? countUploads() : uploaded()
	);
	queue.on( 'reset', uploaded );
}

/** Follows WordPress 7.2+'s client-side media upload store. */
function followPipeline() {
	const uploadStore = window.wp?.uploadMedia?.store;
	const data = window.wp?.data;
	if ( ! uploadStore || ! data?.subscribe || ! data?.select ) {
		return;
	}
	uploading.pipeline = () => data.select( uploadStore )?.getItems?.() ?? [];
	data.subscribe( countUploads, uploadStore );
	countUploads();
}

if ( $ ) {
	$( () => {
		followClassic();
		followQueue();
		followPipeline();
	} );
}

window.openOptimizerRunner = {
	...config,
	wake: ( options ) => wake( options ),
};

const mount = document.querySelector(
	'#wp-admin-bar-open-optimizer-queue .open-optimizer-widget-mount'
);
if ( mount ) {
	createRoot( mount ).render(
		<Widget
			store={ store }
			config={ config }
			wake={ wake }
			node={ mount.closest( 'li' ) }
		/>
	);
}

// The Media pages print a notice for the progress of the queue.
const strip = document.querySelector( '.open-optimizer-progress' );
if ( strip ) {
	createRoot( strip ).render(
		<ProgressStrip store={ store } config={ config } node={ strip } />
	);
}

elect();
// If another tab is already leading while idle, wake it right away when
// this page's server summary already sees queued work (e.g. an upload from
// another plugin or WP-CLI).
if (
	( config.initial?.claimable ?? 0 ) > 0 ||
	( config.initial?.bulkWaiting ?? 0 ) > 0
) {
	wake( { retry: false } );
}
// For Site Health › Info: what this browser can do.
reportBrowser( `${ config.channel }-browser-reported` );
