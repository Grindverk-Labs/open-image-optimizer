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
import useConfirmFocus, { refocusIfLost } from '../common/confirm-focus';
import { wakeRunner } from '../common/runner-poll';
import { announcedHere } from '../runner/run-summary';
import { ActiveJobControls, JobProgress } from './active-job';
import CompareModal from './compare/compare-modal';
import FileList from './file-list';
import { cleanupText, hasLossyPng, summaryText } from './messages';
import { watchJob } from './queue-watch';
import usePreviewCompare from './use-preview-compare';

const CACHE_NOTICE = __(
	'Optimized files keep their URLs. If this site uses a page cache or CDN, purge it to serve the smaller files.',
	'open-image-optimizer'
);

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
			await apiFetch( { path: `${ API_BASE }/media/${ attachmentId }` } )
		);
	}, [ attachmentId ] );

	useEffect( () => {
		if ( ! initialStatus ) {
			apiFetch( { path: `${ API_BASE }/media/${ attachmentId }` } )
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

	// An upload queued outside core's uploaders (e.g. another plugin or
	// WP-CLI) won't have woken an idle runner; nudge it right away.
	useEffect( () => {
		if ( activeId && jobRunning ) {
			wakeRunner( { retry: false } );
		}
	}, [ activeId, jobRunning ] );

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
							'open-image-optimizer'
						),
						replaced,
						results.length
					)
				: sprintf(
						/* translators: 1: replaced sizes, 2: processed sizes. */
						__(
							'Optimization finished. %1$d of %2$d sizes replaced.',
							'open-image-optimizer'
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
			path: `${ API_BASE }/media/${ attachmentId }/jobs`,
			method: 'POST',
			data: { pngLossy, preview: forPreview },
		} );

	const cancelJob = ( jobId ) => restApi.jobAction( jobId, 'cancel' );

	const {
		preview,
		startPreview,
		startCompare,
		closeCompare,
		encodePreview,
		replaceFromPreview,
		cancelPreview,
	} = usePreviewCompare( {
		attachmentId,
		config,
		status,
		action,
		perform,
		createJob,
		cancelJob,
		watch,
		watching,
		setLastRun,
		refresh,
		summary,
		previewButton,
	} );

	const optimize = () =>
		perform( 'start', async () => {
			const job = await createJob( false );
			watch( job.id );
			setLastRun( {} );
			speak( __( 'Optimization started.', 'open-image-optimizer' ) );
			wakeRunner();
			await refresh();
		} );

	const resume = () =>
		perform( 'resume', async () => {
			await restApi.jobAction( status.activeJob.id, 'resume' );
			wakeRunner();
			await refresh();
		} );

	// A held preview left behind (e.g. Replace failed): queue every file.
	const release = () =>
		perform( 'release', async () => {
			watch( status.activeJob.id );
			await restApi.jobAction( status.activeJob.id, 'release' );
			wakeRunner();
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
				path: `${ API_BASE }/media/${ attachmentId }/restore`,
				method: 'POST',
			} );
			setStatus( result.media );
			setLastRun( {} );
			setChanged( result.restored.length > 0 );
			const cleanup = cleanupText( result.problems );
			if ( result.skipped.length ) {
				setWarning(
					sprintf(
						/* translators: %d: number of sizes of the image. */
						_n(
							'%d size changed after it was optimized, so it was left as it is.',
							'%d sizes changed after they were optimized, so they were left as they are.',
							result.skipped.length,
							'open-image-optimizer'
						),
						result.skipped.length
					)
				);
			}
			if ( cleanup ) {
				setWarning( ( message ) =>
					[ message, cleanup ].filter( Boolean ).join( ' ' )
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
							'open-image-optimizer'
						),
						result.failed.length
					)
				);
			} else if ( result.restored.length && ! cleanup ) {
				speak(
					__( 'Original images restored.', 'open-image-optimizer' )
				);
			}
		} );

	const purge = () =>
		perform( 'purge', async () => {
			const result = await apiFetch( {
				path: `${ API_BASE }/media/${ attachmentId }/originals`,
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
							'open-image-optimizer'
						),
						result.failed.length
					)
				);
			} else {
				speak( __( 'Originals deleted.', 'open-image-optimizer' ) );
			}
		} );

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
	// Preview shows the file visitors see; a thumbnail is no substitute.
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
						'open-image-optimizer'
					) }
				{ action === 'compare' &&
					__(
						'Loading the optimized image and its original…',
						'open-image-optimizer'
					) }
			</div>

			{ running && <JobProgress counts={ activeJob.counts } /> }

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
				<ActiveJobControls
					activeJob={ activeJob }
					running={ running }
					preview={ preview }
					size={ size }
					disabled={ disabled }
					action={ action }
					onResume={ resume }
					onRelease={ release }
					onCancel={ cancel }
				/>
			) }

			{ ! activeJob && (
				<>
					{ status.hasPng && totals.eligible > 0 && (
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Use lossy PNG compression',
								'open-image-optimizer'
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
									? __(
											'Optimize again',
											'open-image-optimizer'
										)
									: __( 'Optimize', 'open-image-optimizer' ) }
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
											'open-image-optimizer'
										)
									: __( 'Preview…', 'open-image-optimizer' ) }
							</Button>
						) }
						{ totals.restorable > 0 && (
							<Button
								variant="secondary"
								size={ size }
								onClick={ restore }
								disabled={ disabled }
								isBusy={ action === 'restore' }
							>
								{ __(
									'Restore original images',
									'open-image-optimizer'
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
										'open-image-optimizer'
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
								'open-image-optimizer'
							) }
							aria-describedby={ purgeQuestion }
						>
							<p id={ purgeQuestion }>
								{ __(
									"Delete this image's originals? The optimized files stay, but this image can no longer be restored or optimized again.",
									'open-image-optimizer'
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
										'open-image-optimizer'
									) }
								</Button>
								<Button
									ref={ purgeFocus.safe }
									variant="tertiary"
									size={ size }
									onClick={ () => setConfirmPurge( false ) }
									disabled={ disabled }
								>
									{ __(
										'Keep originals',
										'open-image-optimizer'
									) }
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
					versions={ preview.versions }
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

			<FileList
				files={ status.files }
				lastRun={ lastRun }
				activeJob={ activeJob }
				open={ filesOpen }
				onToggle={ setFilesOpen }
			/>
			{ ! small && config.logsUrl && (
				<p className="open-optimizer-panel__log">
					<a
						href={ `${ config.logsUrl }&attachment=${ attachmentId }` }
					>
						{ __( 'View log', 'open-image-optimizer' ) }
					</a>
				</p>
			) }
		</div>
	);
}
