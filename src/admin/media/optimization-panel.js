/**
 * Optimization status and actions for one attachment, shown in the Media
 * list column, the Attachment details modal and the edit-screen meta box.
 *
 * Optimize queues a job; the site-wide runner (src/admin/runner) does the
 * work, on this page or any other. The panel follows it through the
 * runner's events and the job's counts. Preview holds its job until
 * Replace, so nothing else is optimized while the user decides.
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	Spinner,
} from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { API_BASE, restApi } from '../../runner/api';
import { CLOSED, itemOptions, runItem, splitResult } from '../../runner/item';
import { previewFirst } from '../../runner/preview';
import { browserSupport } from '../../runner/support';
import { createWorkerClient } from '../../runner/worker-client';
import useConfirmFocus, { refocusIfLost } from '../common/confirm-focus';
import { wakeRunner } from '../common/runner-poll';
import { announcedHere } from '../runner/run-summary';
import CompareModal from './compare/compare-modal';
import { qualityKey } from './compare/encodes';
import { copyText, fileText, hasLossyPng, summaryText } from './format';
import { watchJob } from './queue-watch';
import { setPreviewOpen } from './runs';

const BASE = API_BASE;

const CACHE_NOTICE = __(
	'Optimized files keep their URLs. If this site uses a page cache or CDN, purge it to serve the smaller files.',
	'open-optimizer'
);

/** Tells the runner (in this tab or the leading one) to look for work. */
const wake = wakeRunner;

/**
 * @param {Object}      props
 * @param {number}      props.attachmentId
 * @param {Object|null} props.initialStatus From GET /media/{id}, or null to fetch.
 * @param {string}      props.context       column, modal or metabox.
 * @param {Object}      props.config        { workerUrl, codecBase, logsUrl }.
 */
export default function OptimizationPanel( {
	attachmentId,
	initialStatus,
	context,
	config,
} ) {
	const [ status, setStatus ] = useState( initialStatus );
	const [ action, setAction ] = useState( null );
	const [ lastRun, setLastRun ] = useState( initialStatus?.lastRun ?? {} );
	const [ error, setError ] = useState( null );
	const [ warning, setWarning ] = useState( null );
	const [ changed, setChanged ] = useState( false );
	// Starts as the image was last optimized.
	const [ pngLossy, setPngLossy ] = useState( () =>
		hasLossyPng( initialStatus?.files ?? [] )
	);
	const [ confirmPurge, setConfirmPurge ] = useState( false );
	const [ filesOpen, setFilesOpen ] = useState( false );
	const [ preview, setPreview ] = useState( null );
	// Where focus goes when the compare modal closes: the Preview button was
	// disabled while the preview loaded, so the modal can't restore it.
	const [ focusAfterModal, setFocusAfterModal ] = useState( null );
	// Counts finished actions, so focus is checked once each has rendered.
	const [ settled, setSettled ] = useState( 0 );
	const previewButton = useRef();
	const summary = useRef();
	const purgeFocus = useConfirmFocus( confirmPurge, summary );
	const purgeQuestion = useId();
	// The job this panel watches until it finishes.
	const watching = useRef( initialStatus?.activeJob?.id ?? null );
	// The job this panel cancelled, so its end is announced as cancelled.
	const cancelled = useRef( null );
	// Jobs this panel announces, which the toolbar widget leaves out; it
	// announces them again once the panel is gone (the modal closed).
	const announcing = useRef( new Set() );
	const watch = useCallback( ( jobId ) => {
		watching.current = jobId;
		announcing.current.add( Number( jobId ) );
		announcedHere().jobs.add( Number( jobId ) );
	}, [] );
	useEffect( () => {
		const own = announcing.current;
		return () =>
			own.forEach( ( jobId ) => announcedHere().jobs.delete( jobId ) );
	}, [] );
	const pendingRefresh = useRef( null );

	const refresh = useCallback( async () => {
		setStatus(
			await apiFetch( { path: `${ BASE }/media/${ attachmentId }` } )
		);
	}, [ attachmentId ] );

	useEffect( () => {
		if ( ! initialStatus ) {
			apiFetch( { path: `${ BASE }/media/${ attachmentId }` } )
				.then( ( fetched ) => {
					setStatus( fetched );
					setPngLossy( hasLossyPng( fetched.files ) );
					setLastRun( fetched.lastRun ?? {} );
				} )
				.catch( ( e ) => setError( e.message ) );
		}
		// Mount only.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Follow the runner: per-file results as they finish, then the counts.
	useEffect( () => {
		const onRunner = ( { detail } ) => {
			const event = detail?.event;
			if ( event?.item?.attachmentId !== attachmentId ) {
				return;
			}
			if ( event.type === 'finished' ) {
				setLastRun( ( was ) => ( {
					...was,
					[ event.item.fileKey ]: event.result,
				} ) );
			}
			window.clearTimeout( pendingRefresh.current );
			pendingRefresh.current = window.setTimeout(
				() => refresh().catch( () => {} ),
				300
			);
		};
		window.addEventListener( 'open-optimizer:runner', onRunner );
		return () => {
			window.removeEventListener( 'open-optimizer:runner', onRunner );
			window.clearTimeout( pendingRefresh.current );
		};
	}, [ attachmentId, refresh ] );

	// Keep the previewed file's lease while the compare view is open, so the
	// server doesn't treat the held job as abandoned.
	const previewItem = preview?.item;
	useEffect( () => {
		if ( ! previewItem ) {
			return undefined;
		}
		const timer = window.setInterval(
			() =>
				restApi
					.heartbeat( { [ previewItem.id ]: previewItem.leaseToken } )
					.catch( () => {} ),
			30000
		);
		return () => window.clearInterval( timer );
	}, [ previewItem ] );

	// Follow an active job, in case its runner is in another browser. The
	// page shares one queue poll between its panels.
	const activeId = status?.activeJob?.id;
	useEffect( () => {
		if ( ! activeId ) {
			return undefined;
		}
		if ( watching.current !== activeId ) {
			// Started elsewhere: the results shown are an earlier run's.
			setLastRun( {} );
		}
		watch( activeId );
		return watchJob( activeId, () => refresh().catch( () => {} ) );
	}, [ activeId, refresh, watch ] );

	// Show each size's progress while a job runs; the list-table column is
	// too narrow for it. The user can close it again.
	const jobRunning = [ 'queued', 'running' ].includes(
		status?.activeJob?.status
	);
	useEffect( () => {
		if ( jobRunning && context !== 'column' ) {
			setFilesOpen( true );
		}
	}, [ activeId, jobRunning, context ] );

	// The watched job finished.
	useEffect( () => {
		if ( ! status || status.activeJob || ! watching.current ) {
			return;
		}
		const wasCancelled = cancelled.current === watching.current;
		watching.current = null;
		cancelled.current = null;
		const results = Object.values( status.lastRun ?? {} );
		const replaced = results.filter( ( r ) => r.status === 'done' ).length;
		setLastRun( status.lastRun ?? {} );
		setChanged( ( was ) => was || replaced > 0 );
		speak(
			wasCancelled
				? sprintf(
						/* translators: 1: replaced sizes, 2: sizes of the image. */
						__(
							'Optimization cancelled. %1$d of %2$d sizes replaced.',
							'open-optimizer'
						),
						replaced,
						results.length
					)
				: sprintf(
						/* translators: 1: replaced sizes, 2: processed sizes. */
						__(
							'Optimization finished. %1$d of %2$d sizes replaced.',
							'open-optimizer'
						),
						replaced,
						results.length
					)
		);
		// Cancel optimization is gone; the user may have been on it.
		refocusIfLost( summary.current );
	}, [ status ] );

	// After an action has rendered: it may have removed the focused button
	// (Optimize, Cancel optimization, Restore original images).
	useEffect( () => {
		if ( settled ) {
			refocusIfLost( summary.current );
		}
	}, [ settled ] );

	/**
	 * Runs a REST call for a button, showing errors.
	 *
	 * @param {string}              name Action name (disables the buttons).
	 * @param {() => Promise<void>} call Async work.
	 */
	const perform = async ( name, call ) => {
		setAction( name );
		setError( null );
		setWarning( null );
		try {
			await call();
		} catch ( e ) {
			setError( e.message );
			await refresh().catch( () => {} );
		} finally {
			setAction( ( current ) => ( current === name ? null : current ) );
			setSettled( ( count ) => count + 1 );
		}
	};

	const createJob = ( forPreview ) =>
		apiFetch( {
			path: `${ BASE }/media/${ attachmentId }/jobs`,
			method: 'POST',
			data: { pngLossy, preview: forPreview },
		} );

	const optimize = () =>
		perform( 'start', async () => {
			const job = await createJob( false );
			watch( job.id );
			setLastRun( {} );
			speak( __( 'Optimization started.', 'open-optimizer' ) );
			wake();
			await refresh();
		} );

	const cancelJob = ( jobId ) => restApi.jobAction( jobId, 'cancel' );

	// Optimizes the main file first and shows it; nothing is replaced yet.
	const startPreview = () =>
		perform( 'preview', async () => {
			const job = await createJob( true );
			setPreviewOpen( attachmentId, job.id );
			const main = job.items.find(
				( i ) => i.fileKey === status.files[ 0 ].key
			);
			const worker = createWorkerClient( config );
			try {
				if ( ! main ) {
					throw new Error(
						__(
							'The main image file cannot be previewed.',
							'open-optimizer'
						)
					);
				}
				const lease = await restApi.claimItem( main.id );
				setPreview( {
					job,
					...( await previewFirst(
						{ ...job, items: [ { ...lease, status: 'queued' } ] },
						{ worker, key: main.fileKey }
					) ),
				} );
			} catch ( e ) {
				setPreviewOpen( attachmentId, false );
				await cancelJob( job.id ).catch( () => {} );
				throw e;
			} finally {
				worker.terminate();
			}
		} );

	// An optimized image: show its file, its WebP version and the original
	// copy, as they are, at the qualities they were made with.
	const startCompare = () =>
		perform( 'compare', async () => {
			const { key, mime, optimized, copies } = status.files[ 0 ];
			const formats = Object.keys( copies ?? {} );
			const report = {
				mime,
				encoding: optimized?.encoding,
				// Each version on disk as a worker report would describe it.
				...( formats.length && {
					copies: Object.fromEntries(
						formats.map( ( format ) => {
							const { lossy, quality } = copies[ format ];
							// Unknown when its record doesn't say.
							return [
								format,
								typeof lossy === 'boolean'
									? { encoding: { lossy, quality } }
									: {},
							];
						} )
					),
				} ),
			};
			const own = qualityKey( report, 'file' );
			const bytes = async ( which, type ) =>
				new Blob(
					[ await restApi.mediaFile( attachmentId, key, which ) ],
					{ type }
				);
			const [ original, file, ...versions ] = await Promise.all( [
				bytes( { original: true }, mime ),
				bytes( {}, mime ),
				...formats.map( ( format ) =>
					bytes( { format }, `image/${ format }` )
				),
			] );
			compareHold.current = null;
			setPreview( {
				compareOnly: true,
				original,
				file,
				copies: Object.fromEntries(
					formats.map( ( format, i ) => [ format, versions[ i ] ] )
				),
				report,
				quality: {
					...config.quality,
					...( own && { [ own ]: optimized.encoding.quality } ),
					...( copies?.webp?.quality && {
						webp: copies.webp.quality,
					} ),
				},
			} );
		} );

	// Comparing holds no job until another quality is asked for. Then it
	// holds a preview job, as Preview does, and encodes from the original;
	// the job can optimize the image again with the quality chosen.
	const compareHold = useRef( null );
	const holdForCompare = () => {
		if ( compareHold.current ) {
			return compareHold.current;
		}
		const hold = ( async () => {
			const job = await createJob( true );
			setPreviewOpen( attachmentId, job.id );
			try {
				const main = job.items.find(
					( i ) => i.fileKey === status.files[ 0 ].key
				);
				if ( ! main ) {
					throw new Error(
						__(
							'The main image file cannot be previewed.',
							'open-optimizer'
						)
					);
				}
				const lease = await restApi.claimItem( main.id );
				return { job, item: { ...lease, status: 'queued' } };
			} catch ( e ) {
				setPreviewOpen( attachmentId, false );
				await cancelJob( job.id ).catch( () => {} );
				throw e;
			}
		} )();
		compareHold.current = hold;
		hold.then(
			( held ) =>
				// Unless the window was closed meanwhile.
				compareHold.current === hold &&
				setPreview( ( shown ) => shown && { ...shown, ...held } ),
			() => {
				if ( compareHold.current === hold ) {
					compareHold.current = null; // The next change tries again.
				}
			}
		);
		return hold;
	};

	// Closing cancels the job comparing made, even one still being made.
	const closeCompare = () => {
		const hold = compareHold.current;
		compareHold.current = null;
		setPreview( null );
		setFocusAfterModal( previewButton );
		if ( hold ) {
			perform( 'cancel', async () => {
				const held = await hold.catch( () => null );
				if ( held ) {
					setPreviewOpen( attachmentId, false );
					await cancelJob( held.job.id );
					await refresh();
				}
			} );
		}
	};

	// Encodes the previewed file at other qualities, in a worker kept while
	// the compare view is open.
	const encodeWorker = useRef( null );
	useEffect( () => {
		if ( ! preview ) {
			encodeWorker.current?.terminate();
			encodeWorker.current = null;
		}
	}, [ preview ] );
	useEffect( () => () => encodeWorker.current?.terminate(), [] );
	const encodePreview = async ( quality ) => {
		const { job, item } = preview.compareOnly
			? await holdForCompare()
			: preview;
		encodeWorker.current ??= createWorkerClient( config );
		const { original } = preview;
		return splitResult(
			await encodeWorker.current.optimize(
				await original.arrayBuffer(),
				itemOptions(
					{
						...job.options,
						quality: { ...job.options.quality, ...quality },
					},
					item
				)
			)
		);
	};

	// Posts the previewed file as chosen, then lets the runner do the rest
	// with the same qualities.
	const replaceFromPreview = ( { quality, report, file, copies } ) => {
		const { job, item } = preview;
		compareHold.current = null;
		setPreview( null );
		setFocusAfterModal( summary );
		perform( 'replace', async () => {
			const worker = createWorkerClient( config );
			try {
				// Always sent: the run's other files use what the server keeps.
				const { options } = await restApi.setQuality( job.id, quality );
				const result = await runItem( item, options, {
					worker,
					support: browserSupport(),
					prepared: { report, file, copies },
					maxUploadBytes: job.maxUploadBytes,
				} );
				if ( result !== CLOSED ) {
					setLastRun( { [ item.fileKey ]: result } );
				}
			} finally {
				worker.terminate();
				setPreviewOpen( attachmentId, false );
			}
			watch( job.id );
			await restApi.jobAction( job.id, 'release' );
			wake();
			await refresh();
		} );
	};

	const cancelPreview = () =>
		perform( 'cancel', async () => {
			const { job } = preview;
			setPreview( null );
			setPreviewOpen( attachmentId, false );
			setFocusAfterModal( previewButton );
			watching.current = null;
			await cancelJob( job.id );
			await refresh();
		} );

	const resume = () =>
		perform( 'resume', async () => {
			await restApi.jobAction( status.activeJob.id, 'resume' );
			wake();
			await refresh();
		} );

	// A held preview left behind (e.g. Replace failed): queue every file.
	const release = () =>
		perform( 'release', async () => {
			watch( status.activeJob.id );
			await restApi.jobAction( status.activeJob.id, 'release' );
			wake();
			await refresh();
		} );

	const cancel = () =>
		perform( 'cancel', async () => {
			await cancelJob( status.activeJob.id );
			cancelled.current = status.activeJob.id;
			await refresh();
		} );

	const restore = () =>
		perform( 'restore', async () => {
			const result = await apiFetch( {
				path: `${ BASE }/media/${ attachmentId }/restore`,
				method: 'POST',
			} );
			setStatus( result.media );
			setLastRun( {} );
			setChanged( result.restored.length > 0 );
			if ( result.skipped.length ) {
				setWarning(
					sprintf(
						/* translators: %d: number of sizes of the image. */
						_n(
							'%d size changed after it was optimized, so it was left as it is.',
							'%d sizes changed after they were optimized, so they were left as they are.',
							result.skipped.length,
							'open-optimizer'
						),
						result.skipped.length
					)
				);
			}
			if ( result.failed.length ) {
				setError(
					sprintf(
						/* translators: %d: number of sizes of the image. */
						_n(
							'%d size could not be restored.',
							'%d sizes could not be restored.',
							result.failed.length,
							'open-optimizer'
						),
						result.failed.length
					)
				);
			} else if ( result.restored.length ) {
				speak( __( 'Original images restored.', 'open-optimizer' ) );
			}
		} );

	const purge = () =>
		perform( 'purge', async () => {
			const result = await apiFetch( {
				path: `${ BASE }/media/${ attachmentId }/originals`,
				method: 'DELETE',
			} );
			setStatus( result.media );
			setConfirmPurge( false );
			if ( result.failed.length ) {
				setError(
					sprintf(
						/* translators: %d: number of files. */
						_n(
							'%d original could not be deleted.',
							'%d originals could not be deleted.',
							result.failed.length,
							'open-optimizer'
						),
						result.failed.length
					)
				);
			} else {
				speak( __( 'Originals deleted.', 'open-optimizer' ) );
			}
		} );

	useEffect( () => {
		// The Preview button can take focus once the buttons are enabled again.
		const ready = focusAfterModal === summary || action === null;
		if ( focusAfterModal && ! preview && ready ) {
			focusAfterModal.current?.focus();
			setFocusAfterModal( null );
		}
	}, [ focusAfterModal, preview, action ] );

	if ( ! status ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const { totals, activeJob } = status;
	const running =
		!! activeJob && [ 'queued', 'running' ].includes( activeJob.status );
	const disabled = action !== null;
	const small = context === 'column';
	// Preview shows the file visitors see (S3); a thumbnail is no substitute.
	const main = status.files[ 0 ];
	const canPreview = main?.sizeNames.includes( 'full' ) && main.eligible;
	// Already optimized: compare what is there instead of optimizing again,
	// unless the lossy PNG choice differs from it, which needs a new file.
	const compareOnly =
		canPreview &&
		!! main.optimized &&
		main.hasOriginal &&
		pngLossy === hasLossyPng( status.files );
	const size = small ? 'small' : 'compact';
	const counts = activeJob?.counts;
	const finished = counts
		? counts.done + counts.skipped + counts.failed + counts.cancelled
		: 0;

	let jobText = '';
	if ( activeJob && ! running ) {
		if ( ! activeJob.mine ) {
			jobText = sprintf(
				/* translators: %s: user name. */
				__( 'Being optimized by %s.', 'open-optimizer' ),
				activeJob.ownerName ||
					__( 'the automatic queue', 'open-optimizer' )
			);
		} else if ( activeJob.status === 'paused' ) {
			jobText = sprintf(
				/* translators: %d: sizes of the image left. */
				_n(
					'Optimization is paused with %d size left.',
					'Optimization is paused with %d sizes left.',
					counts.queued,
					'open-optimizer'
				),
				counts.queued
			);
		} else if ( activeJob.can.release && ! preview ) {
			jobText = __(
				'A preview was left without Optimize or Cancel. Continue to optimize every size, or cancel.',
				'open-optimizer'
			);
		} else {
			jobText = __(
				'Waiting for a preview to be confirmed.',
				'open-optimizer'
			);
		}
	}

	return (
		<div className={ `open-optimizer-panel__body is-${ context }` }>
			<p
				className="open-optimizer-panel__summary"
				ref={ summary }
				tabIndex={ -1 }
			>
				{ summaryText( status ) }
			</p>

			{ /* Waits that start with a click are announced. */ }
			<div role="status" className="open-optimizer-panel__wait">
				{ action === 'preview' &&
					__(
						'Optimizing the main image to compare it with the original…',
						'open-optimizer'
					) }
				{ action === 'compare' &&
					__(
						'Loading the optimized image and its original…',
						'open-optimizer'
					) }
			</div>

			{ /* Progress is shown, not announced: the start and the end are. */ }
			{ running && (
				<div className="open-optimizer-panel__progress">
					<p>
						<Spinner className="open-optimizer-panel__spinner" />
						{ __( 'Optimizing this image…', 'open-optimizer' ) }
					</p>
					<progress
						max={ counts.total }
						value={ finished }
						aria-label={ __( 'Sizes optimized', 'open-optimizer' ) }
					/>
					<p>
						{ sprintf(
							/* translators: 1: finished sizes, 2: all sizes of the image. */
							_n(
								'%1$d of %2$d size done',
								'%1$d of %2$d sizes done',
								counts.total,
								'open-optimizer'
							),
							finished,
							counts.total
						) }
					</p>
				</div>
			) }

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			{ warning && (
				<Notice status="warning" isDismissible={ false }>
					{ warning }
				</Notice>
			) }

			{ /* Not spoken: it would cut off the result just announced. */ }
			{ changed && ! activeJob && (
				<Notice status="info" isDismissible={ false } spokenMessage="">
					{ CACHE_NOTICE }
				</Notice>
			) }

			{ activeJob && (
				<div className="open-optimizer-panel__job">
					{ jobText && <p>{ jobText }</p> }
					<div className="open-optimizer-panel__actions">
						{ activeJob.can.resume && (
							<Button
								variant="secondary"
								size={ size }
								onClick={ resume }
								disabled={ disabled }
								isBusy={ action === 'resume' }
							>
								{ __( 'Resume', 'open-optimizer' ) }
							</Button>
						) }
						{ activeJob.can.release && ! preview && (
							<Button
								variant="secondary"
								size={ size }
								onClick={ release }
								disabled={ disabled }
								isBusy={ action === 'release' }
							>
								{ __(
									'Continue optimizing',
									'open-optimizer'
								) }
							</Button>
						) }
						{ activeJob.can.cancel && (
							<Button
								variant="tertiary"
								size={ size }
								onClick={ cancel }
								disabled={ disabled || !! preview }
								isBusy={ action === 'cancel' }
							>
								{ __(
									'Cancel optimization',
									'open-optimizer'
								) }
							</Button>
						) }
					</div>
				</div>
			) }

			{ ! activeJob && (
				<>
					{ status.hasPng && totals.eligible > 0 && (
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Use lossy PNG compression',
								'open-optimizer'
							) }
							checked={ pngLossy }
							onChange={ setPngLossy }
						/>
					) }
					<div className="open-optimizer-panel__actions">
						{ totals.eligible > 0 && (
							<Button
								variant="primary"
								size={ size }
								onClick={ optimize }
								disabled={ disabled }
								isBusy={ action === 'start' }
							>
								{ totals.optimized
									? __( 'Optimize again', 'open-optimizer' )
									: __( 'Optimize', 'open-optimizer' ) }
							</Button>
						) }
						{ canPreview && (
							<Button
								variant="secondary"
								size={ size }
								ref={ previewButton }
								onClick={
									compareOnly ? startCompare : startPreview
								}
								disabled={ disabled }
								isBusy={
									action === 'preview' || action === 'compare'
								}
							>
								{ compareOnly
									? __(
											'Compare with original…',
											'open-optimizer'
										)
									: __( 'Preview…', 'open-optimizer' ) }
							</Button>
						) }
						{ totals.originals > 0 && totals.optimized > 0 && (
							<Button
								variant="secondary"
								size={ size }
								onClick={ restore }
								disabled={ disabled }
								isBusy={ action === 'restore' }
							>
								{ __(
									'Restore original images',
									'open-optimizer'
								) }
							</Button>
						) }
						{ status.canManage &&
							totals.originals > 0 &&
							! confirmPurge && (
								<Button
									ref={ purgeFocus.trigger }
									variant="tertiary"
									isDestructive
									size={ size }
									onClick={ () => setConfirmPurge( true ) }
									disabled={ disabled }
								>
									{ __(
										'Delete originals…',
										'open-optimizer'
									) }
								</Button>
							) }
					</div>
					{ confirmPurge && (
						<div
							className="open-optimizer-panel__confirm"
							role="group"
							aria-label={ __(
								'Confirm deleting originals',
								'open-optimizer'
							) }
							aria-describedby={ purgeQuestion }
						>
							<p id={ purgeQuestion }>
								{ __(
									"Delete this image's originals? The optimized files stay, but this image can no longer be restored or optimized again.",
									'open-optimizer'
								) }
							</p>
							<div className="open-optimizer-panel__actions">
								<Button
									variant="primary"
									isDestructive
									size={ size }
									onClick={ purge }
									disabled={ disabled }
									isBusy={ action === 'purge' }
								>
									{ __(
										'Delete originals',
										'open-optimizer'
									) }
								</Button>
								<Button
									ref={ purgeFocus.safe }
									variant="tertiary"
									size={ size }
									onClick={ () => setConfirmPurge( false ) }
									disabled={ disabled }
								>
									{ __( 'Keep originals', 'open-optimizer' ) }
								</Button>
							</div>
						</div>
					) }
				</>
			) }

			{ preview && (
				<CompareModal
					original={ preview.original }
					optimized={ preview.file }
					report={ preview.report }
					copies={ preview.copies }
					quality={
						preview.compareOnly
							? preview.quality
							: preview.job?.options.quality
					}
					encode={ encodePreview }
					onDisk={ preview.compareOnly }
					busy={ false }
					onReplace={ preview.job ? replaceFromPreview : null }
					onCancel={
						preview.compareOnly ? closeCompare : cancelPreview
					}
				/>
			) }

			{ status.files.length > 0 && (
				<details
					className="open-optimizer-panel__files"
					open={ filesOpen }
					onToggle={ ( event ) =>
						setFilesOpen( event.currentTarget.open )
					}
				>
					<summary>{ __( 'Sizes', 'open-optimizer' ) }</summary>
					<ul>
						{ status.files.map( ( file ) => {
							// This browser's result arrives before the refresh.
							const last =
								lastRun[ file.key ] ??
								activeJob?.files?.[ file.key ];
							const copy = copyText( file, last );
							return (
								<li key={ file.key }>
									<strong>
										{ file.sizeNames.join( ', ' ) }
									</strong>
									{ ': ' }
									{ last?.status === 'working' && (
										<Spinner className="open-optimizer-panel__spinner" />
									) }
									{ fileText( file, last ) }
									{ copy && (
										<>
											<br />
											<span className="open-optimizer-panel__copy">
												{ copy }
											</span>
										</>
									) }
								</li>
							);
						} ) }
					</ul>
				</details>
			) }
			{ ! small && config.logsUrl && (
				<p className="open-optimizer-panel__log">
					<a
						href={ `${ config.logsUrl }&attachment=${ attachmentId }` }
					>
						{ __( 'View log', 'open-optimizer' ) }
					</a>
				</p>
			) }
		</div>
	);
}
