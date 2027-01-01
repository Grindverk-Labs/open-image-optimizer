/**
 * Admin bar status widget. A button in the admin bar opens a
 * panel with the runner's numbers and Pause/Resume for the user's jobs. The
 * panel lives in a portal on <body>, outside the admin bar's style reset.
 */
import { speak } from '@wordpress/a11y';
import { Button, Notice } from '@wordpress/components';
import {
	createPortal,
	useEffect,
	useId,
	useRef,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { restApi } from '../../runner/api';
import { refocusIfLost } from '../common/confirm-focus';
import { formatBytes } from '../common/format';
import OptimizeIcon from './optimize-icon';
import { batchLeft, overallFraction, withUploads } from './progress';
import { addFile, announcedHere, emptyRun, runMessage } from './run-summary';
import { widgetQueueAction } from './store';

/**
 * @param {Object}      props
 * @param {Object}      props.store  Shared { runner, summary, progress, uploading }.
 * @param {Object}      props.config Runner config.
 * @param {()=>void}    props.wake   Looks for work now.
 * @param {HTMLElement} props.node   The admin bar item, hidden when idle.
 */
export default function Widget( { store, config, wake, node } ) {
	const { runner, summary, claimable, bulkWaiting, progress, uploading } =
		useSyncExternalStore( store.subscribe, store.get );
	const batch = withUploads( progress?.batch, uploading );
	const run = progress?.bulk;
	const [ open, setOpen ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const toggle = useRef();
	const panel = useRef();
	const id = useId();

	const working =
		!! runner?.inFlight?.length ||
		[ 'working', 'waiting' ].includes( runner?.status );
	// Counts from whichever answered last: a live runner claim or the page's
	// server summary (page load, Heartbeat, Pause/Resume).
	const counted = !! runner?.counted;
	const left =
		claimable ??
		( counted ? runner.claimable : ( summary?.claimable ?? 0 ) );
	// Bulk images not yet made into jobs.
	const bulk =
		bulkWaiting ??
		( counted ? runner.bulkWaiting : ( summary?.bulkWaiting ?? 0 ) );
	const paused = summary?.paused ?? 0;
	const queueAction = widgetQueueAction( { working, left, bulk, paused } );
	const visible =
		open ||
		working ||
		left > 0 ||
		bulk > 0 ||
		paused > 0 ||
		runner?.processed > 0 ||
		!! runner?.updated;

	useEffect( () => {
		if ( open && ! queueAction ) {
			refocusIfLost( toggle.current );
		}
	}, [ open, queueAction ] );

	useEffect( () => {
		node?.classList.toggle( 'is-hidden', ! visible );
	}, [ node, visible ] );

	// The files finished since the last run drained, from this tab's runner
	// or the leading tab's.
	const thisRun = useRef( emptyRun() );
	useEffect( () => {
		const onRunner = ( { detail } ) => {
			if ( detail?.event?.type === 'finished' ) {
				addFile(
					thisRun.current,
					detail.event.item,
					detail.event.result
				);
			}
		};
		window.addEventListener( 'open-optimizer:runner', onRunner );
		return () =>
			window.removeEventListener( 'open-optimizer:runner', onRunner );
	}, [] );

	// A page built for another REST protocol stops until it reloads: say so once.
	const updatedMessage = runner?.updated ? runner.error : '';
	useEffect( () => {
		if ( updatedMessage ) {
			speak( updatedMessage );
		}
	}, [ updatedMessage ] );

	// Announce when a run of work drains, not every file.
	const wasWorking = useRef( false );
	useEffect( () => {
		if ( working ) {
			wasWorking.current = true;
		} else if ( wasWorking.current && runner?.status === 'idle' ) {
			wasWorking.current = false;
			const message = runMessage( thisRun.current, announcedHere() );
			thisRun.current = emptyRun();
			if ( message ) {
				speak( message );
			}
		}
	}, [ working, runner ] );

	// Close on Escape or a click elsewhere; Escape returns focus.
	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const onKey = ( event ) => {
			if ( event.key === 'Escape' ) {
				setOpen( false );
				toggle.current?.focus();
			}
		};
		const onClick = ( event ) => {
			if (
				! panel.current?.contains( event.target ) &&
				! toggle.current?.contains( event.target )
			) {
				setOpen( false );
			}
		};
		document.addEventListener( 'keydown', onKey );
		document.addEventListener( 'mousedown', onClick );
		return () => {
			document.removeEventListener( 'keydown', onKey );
			document.removeEventListener( 'mousedown', onClick );
		};
	}, [ open ] );

	/**
	 * Pauses or resumes everything this browser's runner works on (the
	 * user's jobs, unowned ones for managers, and their bulk run).
	 *
	 * @param {'pause'|'resume'} action
	 */
	const setAll = async ( action ) => {
		setBusy( true );
		setError( '' );
		try {
			const { changed, ...fresh } = await restApi.queueAction( action );
			store.set( {
				summary: fresh,
				claimable: fresh.claimable ?? 0,
				bulkWaiting: fresh.bulkWaiting ?? 0,
				progress: fresh.progress,
			} );
			if ( action === 'resume' ) {
				wake();
			}
			speak(
				action === 'pause'
					? __( 'Optimization paused.', 'open-image-optimizer' )
					: __( 'Optimization resumed.', 'open-image-optimizer' )
			);
		} catch ( e ) {
			setError( e?.message || String( e ) );
		}
		setBusy( false );
	};

	const fraction = overallFraction( progress, uploading );
	let label;
	if ( runner?.unsupported ) {
		label = __( 'Images can’t be optimized here', 'open-image-optimizer' );
	} else if ( runner?.status === 'error' ) {
		label = __( 'Optimization stopped', 'open-image-optimizer' );
	} else if ( ( working || left > 0 ) && batchLeft( batch ) ) {
		label = sprintf(
			/* translators: 1: images finished, 2: images in all. */
			_n(
				'Optimizing: %1$d of %2$d image',
				'Optimizing: %1$d of %2$d images',
				batch.total,
				'open-image-optimizer'
			),
			batch.finished,
			batch.total
		);
	} else if ( run && ( working || left > 0 || ( ! paused && bulk > 0 ) ) ) {
		label = sprintf(
			/* translators: 1: images finished, 2: images in all. */
			_n(
				'Bulk optimization: %1$d of %2$d image',
				'Bulk optimization: %1$d of %2$d images',
				run.total,
				'open-image-optimizer'
			),
			run.finished,
			run.total
		);
	} else if ( working || left > 0 ) {
		label = __( 'Optimizing images', 'open-image-optimizer' );
	} else if ( paused ) {
		label = __( 'Optimization paused', 'open-image-optimizer' );
	} else {
		label = __( 'Optimizer: Idle', 'open-image-optimizer' );
	}

	return (
		<>
			<button
				ref={ toggle }
				type="button"
				className="ab-item open-optimizer-widget__toggle"
				title={ label }
				aria-expanded={ open }
				aria-controls={ id }
				onClick={ () => setOpen( ! open ) }
			>
				{ working && fraction !== null ? (
					<Ring fraction={ fraction } />
				) : (
					<OptimizeIcon working={ working } />
				) }
				<span className="ab-label">{ label }</span>
			</button>
			{ open &&
				createPortal(
					<section
						ref={ panel }
						id={ id }
						className="open-optimizer-widget__panel"
						aria-label={ __(
							'Image optimization',
							'open-image-optimizer'
						) }
					>
						<p className="open-optimizer-widget__status">
							{ label }
						</p>
						<Stats runner={ runner } summary={ summary } />
						{ ( error || runner?.error ) && (
							<Notice status="warning" isDismissible={ false }>
								{ error || runner.error }
							</Notice>
						) }
						{ queueAction && (
							<div className="open-optimizer-widget__actions">
								<Button
									variant={
										queueAction === 'resume'
											? 'primary'
											: 'secondary'
									}
									size="compact"
									disabled={ busy }
									onClick={ () => setAll( queueAction ) }
								>
									{ queueAction === 'resume'
										? __( 'Resume', 'open-image-optimizer' )
										: __(
												'Pause my optimizations',
												'open-image-optimizer'
											) }
								</Button>
								{ config.queueUrl && (
									<a href={ config.queueUrl }>
										{ __(
											'Open the queue',
											'open-image-optimizer'
										) }
									</a>
								) }
							</div>
						) }
					</section>,
					document.body
				) }
		</>
	);
}

/**
 * How far the queue is, drawn as a ring. The label beside it has the
 * numbers.
 *
 * @param {Object} props
 * @param {number} props.fraction 0 to 1.
 */
function Ring( { fraction } ) {
	return (
		<svg
			className="open-optimizer-widget__ring"
			viewBox="0 0 16 16"
			width="14"
			height="14"
			aria-hidden="true"
			focusable="false"
		>
			<circle cx="8" cy="8" r="6" pathLength="100" />
			<circle
				cx="8"
				cy="8"
				r="6"
				pathLength="100"
				strokeDasharray={ `${ Math.round( fraction * 100 ) } 100` }
			/>
		</svg>
	);
}

/**
 * The runner's numbers.
 *
 * @param {Object}  props
 * @param {Object}  props.runner   Runner state, or null when no tab runs.
 * @param {Object}  props.summary  Server summary.
 * @param {boolean} [props.totals] Whether to show the files and bytes this
 *                                 browser has done; a page with its own
 *                                 counts leaves them out.
 */
export function Stats( { runner, summary, totals = true } ) {
	if ( ! runner ) {
		return (
			<p>
				{ sprintf(
					/* translators: %d: number of files. */
					_n(
						'%d file is waiting to be optimized.',
						'%d files are waiting to be optimized.',
						summary?.claimable ?? 0,
						'open-image-optimizer'
					),
					summary?.claimable ?? 0
				) }
			</p>
		);
	}
	if ( runner.unsupported ) {
		return (
			<p>
				{ __(
					'This browser can’t run the image codecs, so queued images are skipped and logged. Use a current version of Chrome, Edge, Firefox or Safari.',
					'open-image-optimizer'
				) }
			</p>
		);
	}
	const rows = [
		[
			__( 'Workers', 'open-image-optimizer' ),
			sprintf(
				/* translators: 1: workers busy, 2: workers allowed now, 3: most for this device. */
				__(
					'%1$d busy, %2$d allowed (up to %3$d)',
					'open-image-optimizer'
				),
				runner.workers,
				runner.concurrency,
				runner.maxWorkers
			),
		],
		[
			__( 'Speed', 'open-image-optimizer' ),
			sprintf(
				/* translators: %s: megapixels per second, e.g. "3.2". */
				__( '%s megapixels per second', 'open-image-optimizer' ),
				runner.mpPerSecond.toFixed( 1 )
			),
		],
		[
			__( 'Average time per file', 'open-image-optimizer' ),
			sprintf(
				/* translators: %d: milliseconds. */
				__( '%d ms', 'open-image-optimizer' ),
				runner.avgEncodeMs
			),
		],
	];
	if ( totals ) {
		rows.push(
			[
				__( 'Files', 'open-image-optimizer' ),
				sprintf(
					/* translators: 1: optimized, 2: skipped, 3: failed. */
					__(
						'%1$d optimized, %2$d skipped, %3$d failed',
						'open-image-optimizer'
					),
					runner.optimized,
					runner.skipped,
					runner.failed
				),
			],
			[
				__( 'Saved', 'open-image-optimizer' ),
				formatBytes( runner.bytesSaved ),
			]
		);
	}
	return (
		<dl className="open-optimizer-widget__stats">
			{ rows.map( ( [ term, value ] ) => (
				<div key={ term }>
					<dt>{ term }</dt>
					<dd>{ value }</dd>
				</div>
			) ) }
		</dl>
	);
}
