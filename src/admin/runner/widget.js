/**
 * Admin bar status widget (stage 4, Q1). A button in the admin bar opens a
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
import { formatBytes } from '../media/format';

/**
 * @param {Object}      props
 * @param {Object}      props.store  Shared { runner, summary }.
 * @param {Object}      props.config Runner config.
 * @param {()=>void}    props.wake   Looks for work now.
 * @param {HTMLElement} props.node   The admin bar item, hidden when idle.
 */
export default function Widget( { store, config, wake, node } ) {
	const { runner, summary } = useSyncExternalStore(
		store.subscribe,
		store.get
	);
	const [ open, setOpen ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const toggle = useRef();
	const panel = useRef();
	const id = useId();

	const working =
		!! runner?.inFlight?.length ||
		[ 'working', 'waiting' ].includes( runner?.status );
	const left = runner ? runner.claimable : ( summary?.claimable ?? 0 );
	const paused = summary?.paused ?? 0;
	const visible =
		open || working || left > 0 || paused > 0 || runner?.processed > 0;

	useEffect( () => {
		node?.classList.toggle( 'is-hidden', ! visible );
	}, [ node, visible ] );

	// Announce when a run of work drains, not every file.
	const wasWorking = useRef( false );
	useEffect( () => {
		if ( working ) {
			wasWorking.current = true;
		} else if ( wasWorking.current && runner?.status === 'idle' ) {
			wasWorking.current = false;
			speak(
				sprintf(
					/* translators: 1: number of files, 2: bytes saved, e.g. "1.2 MB". */
					__(
						'Image optimization finished: %1$d files optimized, %2$s saved.',
						'open-optimizer'
					),
					runner.optimized,
					formatBytes( runner.bytesSaved )
				)
			);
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
	 * The jobs this browser's runner claims: the user's own, plus unowned
	 * ones for managers.
	 *
	 * @return {Promise<{ jobs: Object[], claimable: number }>} Active jobs.
	 */
	const runnable = async () => {
		const { active, claimable } = await restApi.queue( {
			scope: config.canManage ? 'all' : 'mine',
		} );
		return {
			jobs: active.filter( ( job ) => job.mine || ! job.ownerId ),
			claimable,
		};
	};

	/**
	 * Pauses or resumes every job of the runner's that allows it.
	 *
	 * @param {'pause'|'resume'} action
	 */
	const setAll = async ( action ) => {
		setBusy( true );
		setError( '' );
		try {
			for ( const job of ( await runnable() ).jobs ) {
				if ( job.can[ action ] ) {
					await restApi.jobAction( job.id, action );
				}
			}
			const { jobs, claimable } = await runnable();
			store.set( {
				summary: {
					claimable,
					active: jobs.length,
					paused: jobs.filter( ( j ) => j.status === 'paused' )
						.length,
				},
			} );
			if ( action === 'resume' ) {
				wake();
			}
			speak(
				action === 'pause'
					? __( 'Optimization paused.', 'open-optimizer' )
					: __( 'Optimization resumed.', 'open-optimizer' )
			);
		} catch ( e ) {
			setError( e?.message || String( e ) );
		}
		setBusy( false );
	};

	let label;
	if ( runner?.unsupported ) {
		label = __( 'Images can’t be optimized here', 'open-optimizer' );
	} else if ( runner?.status === 'error' ) {
		label = __( 'Optimization stopped', 'open-optimizer' );
	} else if ( working || left > 0 ) {
		label = sprintf(
			/* translators: %d: number of files waiting or in progress. */
			_n(
				'Optimizing: %d file left',
				'Optimizing: %d files left',
				left,
				'open-optimizer'
			),
			left
		);
	} else if ( paused ) {
		label = __( 'Optimization paused', 'open-optimizer' );
	} else {
		label = __( 'Optimization done', 'open-optimizer' );
	}

	return (
		<>
			<button
				ref={ toggle }
				type="button"
				className="ab-item open-optimizer-widget__toggle"
				aria-expanded={ open }
				aria-controls={ id }
				onClick={ () => setOpen( ! open ) }
			>
				<span
					className={ `open-optimizer-widget__dot${
						working ? ' is-working' : ''
					}` }
					aria-hidden="true"
				/>
				{ label }
			</button>
			{ open &&
				createPortal(
					<section
						ref={ panel }
						id={ id }
						className="open-optimizer-widget__panel"
						aria-label={ __(
							'Image optimization',
							'open-optimizer'
						) }
					>
						<Stats runner={ runner } summary={ summary } />
						{ ( error || runner?.error ) && (
							<Notice status="warning" isDismissible={ false }>
								{ error || runner.error }
							</Notice>
						) }
						<div className="open-optimizer-widget__actions">
							<Button
								variant="secondary"
								size="compact"
								disabled={ busy }
								onClick={ () => setAll( 'pause' ) }
							>
								{ __(
									'Pause my optimizations',
									'open-optimizer'
								) }
							</Button>
							{ paused > 0 && (
								<Button
									variant="primary"
									size="compact"
									disabled={ busy }
									onClick={ () => setAll( 'resume' ) }
								>
									{ __( 'Resume', 'open-optimizer' ) }
								</Button>
							) }
							{ config.queueUrl && (
								<a href={ config.queueUrl }>
									{ __( 'Open the queue', 'open-optimizer' ) }
								</a>
							) }
						</div>
					</section>,
					document.body
				) }
		</>
	);
}

/**
 * The runner's numbers.
 *
 * @param {Object} props
 * @param {Object} props.runner  Runner state, or null when no tab runs.
 * @param {Object} props.summary Server summary.
 */
export function Stats( { runner, summary } ) {
	if ( ! runner ) {
		return (
			<p>
				{ sprintf(
					/* translators: %d: number of files. */
					_n(
						'%d file is waiting to be optimized.',
						'%d files are waiting to be optimized.',
						summary?.claimable ?? 0,
						'open-optimizer'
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
					'open-optimizer'
				) }
			</p>
		);
	}
	const rows = [
		[
			__( 'Workers', 'open-optimizer' ),
			sprintf(
				/* translators: 1: workers busy, 2: workers allowed now, 3: most for this device. */
				__( '%1$d busy, %2$d allowed (up to %3$d)', 'open-optimizer' ),
				runner.workers,
				runner.concurrency,
				runner.maxWorkers
			),
		],
		[
			__( 'Speed', 'open-optimizer' ),
			sprintf(
				/* translators: %s: megapixels per second, e.g. "3.2". */
				__( '%s megapixels per second', 'open-optimizer' ),
				runner.mpPerSecond.toFixed( 1 )
			),
		],
		[
			__( 'Average time per file', 'open-optimizer' ),
			sprintf(
				/* translators: %d: milliseconds. */
				__( '%d ms', 'open-optimizer' ),
				runner.avgEncodeMs
			),
		],
		[
			__( 'Files this session', 'open-optimizer' ),
			sprintf(
				/* translators: 1: optimized, 2: skipped, 3: failed. */
				__(
					'%1$d optimized, %2$d skipped, %3$d failed',
					'open-optimizer'
				),
				runner.optimized,
				runner.skipped,
				runner.failed
			),
		],
		[ __( 'Saved', 'open-optimizer' ), formatBytes( runner.bytesSaved ) ],
	];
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
