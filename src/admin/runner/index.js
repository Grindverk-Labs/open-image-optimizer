/**
 * The queue runner on every admin page (stage 4). One tab per site and
 * user leads and runs the queue; the others mirror its state over a
 * BroadcastChannel and forward wake-ups to it. Every tab renders the admin
 * bar widget.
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
import { createStore } from './store';
import Widget from './widget';
import './widget.scss';

const config = window.openOptimizerRunner;
const store = createStore( { runner: null, summary: config.initial } );
const channel =
	'BroadcastChannel' in window
		? new BroadcastChannel( config.channel )
		: null;

let runner = null;
let election = null;

/**
 * Shares runner state with this page's scripts and the other tabs.
 *
 * @param {Object}  state   Runner state.
 * @param {Object}  [event] What just happened ({ type, item, result }).
 * @param {boolean} [local] Only this page (the message came from another tab).
 */
function publish( state, event, local = false ) {
	store.set( { runner: state } );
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
			publish( data.state, data.event, true );
		} else if ( data?.type === 'wake' ) {
			runner?.wake( { retry: data.retry !== false } );
		} else if ( data?.type === 'hello' && runner ) {
			channel.postMessage( { type: 'state', state: runner.getState() } );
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
			store.set( { summary } );
			// Doesn't cut an error backoff short, but restarts a runner
			// that stopped while signed out.
			if ( summary.claimable > 0 || summary.bulkWaiting > 0 ) {
				wake( { retry: false } );
			}
		}
	} );
}

// Uploads in this tab: the block editor and REST go through apiFetch.
const UPLOAD = /\/wp\/v2\/media(\/\d+\/finalize)?(\?|$)/;
apiFetch.use( ( options, next ) => {
	const result = next( options );
	const path = options.path || options.url || '';
	if (
		( options.method || 'GET' ).toUpperCase() === 'POST' &&
		UPLOAD.test( path )
	) {
		Promise.resolve( result )
			.then( () => window.setTimeout( wake, 500 ) )
			.catch( () => {} );
	}
	return result;
} );

// The classic uploader (Media › Add New) and the media modal's uploader:
// wake after every file, so a long upload is optimized while it goes on.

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
	classic.bind( 'FileUploaded', () => wake() );
	classic.bind( 'UploadComplete', () => wake() );
}

/** Follows the uploads of the media modal and the grid view. */
function followQueue() {
	const queue = window.wp?.Uploader?.queue;
	if ( ! queue?.on ) {
		return;
	}
	queue.on( 'change:uploading', ( attachment, busy ) => {
		if ( ! busy ) {
			wake();
		}
	} );
	queue.on( 'reset', () => wake() );
}

if ( $ ) {
	$( () => {
		followClassic();
		followQueue();
	} );
}

window.openOptimizerRunner = { ...config, wake: () => wake() };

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

elect();
// For Site Health › Info: what this browser can do.
reportBrowser( `${ config.channel }-browser-reported` );
