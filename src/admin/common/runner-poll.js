/**
 * Waking the runner, and keeping a screen's data current while it works.
 */
import { useEffect, useRef } from '@wordpress/element';

/**
 * Tells the runner (in this tab or the leading one) to look for work.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.retry] Skip an error backoff (default true).
 */
export const wakeRunner = ( options ) =>
	window.openOptimizerRunner?.wake?.( options );

/**
 * Loads screen data on mount, polls every 5 seconds, and debounces a reload
 * whenever the runner finishes an item.
 *
 * @param {() => Promise<void>}     load                    Async loader.
 * @param {Object}                  [options]
 * @param {number}                  [options.delay]         Debounce delay in ms after a runner finish event.
 * @param {boolean}                 [options.skipHidden]    Skip periodic poll ticks while `document.hidden`.
 * @param {(state: Object) => void} [options.onRunnerState] Called with `detail.state` on runner events.
 * @param {(msg: string) => void}   [options.onError]       Called with error message if the initial load fails.
 */
export function useRunnerPoll(
	load,
	{ delay = 300, skipHidden = false, onRunnerState, onError } = {}
) {
	const pending = useRef( null );
	const callbacks = useRef( { onRunnerState, onError } );
	callbacks.current = { onRunnerState, onError };

	useEffect( () => {
		load().catch( ( e ) => callbacks.current.onError?.( e.message ) );
		const timer = window.setInterval( () => {
			if ( ! skipHidden || ! document.hidden ) {
				load().catch( () => {} );
			}
		}, 5000 );
		const onRunner = ( { detail } ) => {
			callbacks.current.onRunnerState?.( detail.state );
			if ( detail.event?.type === 'finished' ) {
				window.clearTimeout( pending.current );
				pending.current = window.setTimeout(
					() => load().catch( () => {} ),
					delay
				);
			}
		};
		window.addEventListener( 'open-optimizer:runner', onRunner );
		return () => {
			window.clearInterval( timer );
			window.clearTimeout( pending.current );
			window.removeEventListener( 'open-optimizer:runner', onRunner );
		};
	}, [ load, delay, skipHidden ] );
}
