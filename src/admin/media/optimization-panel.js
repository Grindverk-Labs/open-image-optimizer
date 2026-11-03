/**
 * Optimization status and actions for one attachment, shown in the Media
 * list column, the Attachment details modal and the edit-screen meta box.
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { previewFirst } from '../../runner/single-job';
import { createWorkerClient } from '../../runner/worker-client';
import CompareModal from './compare-modal';
import { fileText, summaryText } from './format';
import { getRun, startRun, subscribe } from './runs';

const BASE = '/open-optimizer/v1';

const CACHE_NOTICE = __(
	'Optimized files keep their URLs. If this site uses a page cache or CDN, purge it to serve the smaller files.',
	'open-optimizer'
);

/**
 * @param {Object}      props
 * @param {number}      props.attachmentId
 * @param {Object|null} props.initialStatus From GET /media/{id}, or null to fetch.
 * @param {string}      props.context       column, modal or metabox.
 * @param {Object}      props.config        { workerUrl, codecBase }.
 */
export default function OptimizationPanel( {
	attachmentId,
	initialStatus,
	context,
	config,
} ) {
	const [ status, setStatus ] = useState( initialStatus );
	const [ action, setAction ] = useState( null );
	const [ progress, setProgress ] = useState( null );
	const [ lastRun, setLastRun ] = useState( {} );
	const [ error, setError ] = useState( null );
	const [ warning, setWarning ] = useState( null );
	const [ changed, setChanged ] = useState( false );
	const [ pngLossy, setPngLossy ] = useState( false );
	const [ confirmPurge, setConfirmPurge ] = useState( false );
	const [ preview, setPreview ] = useState( null );
	// Where focus goes when the compare modal closes: the Preview button was
	// disabled while the preview loaded, so the modal can't restore it.
	const [ focusAfterModal, setFocusAfterModal ] = useState( null );
	const previewButton = useRef();
	const summary = useRef();

	const refresh = useCallback( async () => {
		setStatus(
			await apiFetch( { path: `${ BASE }/media/${ attachmentId }` } )
		);
	}, [ attachmentId ] );

	/**
	 * Follows a run (new, or started by an earlier panel) to its end.
	 *
	 * @param {Object} run From runs.js.
	 */
	const follow = useCallback(
		async ( run ) => {
			setAction( 'optimize' );
			setError( null );
			setProgress( run.progress );
			const unsubscribe = subscribe( run, setProgress );
			try {
				const outcome = await run.promise;
				const byKey = Object.fromEntries(
					outcome.results.map( ( r ) => [ r.fileKey, r ] )
				);
				setLastRun( byKey );
				const replaced = outcome.results.filter(
					( r ) => r.status === 'done'
				).length;
				setChanged( ( was ) => was || replaced > 0 );
				speak(
					sprintf(
						/* translators: 1: replaced files, 2: processed files. */
						__(
							'Optimization finished. %1$d of %2$d files replaced.',
							'open-optimizer'
						),
						replaced,
						outcome.results.length
					)
				);
			} catch ( e ) {
				setError(
					sprintf(
						/* translators: %s: error message. */
						__(
							'Optimization was interrupted: %s You can resume it.',
							'open-optimizer'
						),
						e.message
					)
				);
			} finally {
				unsubscribe();
				setProgress( null );
				setAction( null );
				await refresh().catch( () => {} );
			}
		},
		[ refresh ]
	);

	useEffect( () => {
		const run = getRun( attachmentId );
		if ( run ) {
			follow( run );
		} else if ( ! initialStatus ) {
			refresh().catch( ( e ) => setError( e.message ) );
		}
		// Mount only: attach to a running job or load the status once.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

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
		}
	};

	const optimize = () =>
		perform( 'start', async () => {
			const job = await apiFetch( {
				path: `${ BASE }/media/${ attachmentId }/jobs`,
				method: 'POST',
				data: { pngLossy },
			} );
			speak( __( 'Optimization started.', 'open-optimizer' ) );
			follow( startRun( attachmentId, job, config ) );
		} );

	const cancelJob = ( jobId ) =>
		apiFetch( {
			path: `${ BASE }/jobs/${ jobId }/cancel`,
			method: 'POST',
		} );

	// Optimizes the main file first and shows it; nothing is replaced yet.
	const startPreview = () =>
		perform( 'preview', async () => {
			const job = await apiFetch( {
				path: `${ BASE }/media/${ attachmentId }/jobs`,
				method: 'POST',
				data: { pngLossy },
			} );
			const worker = createWorkerClient( config );
			try {
				setPreview( {
					job,
					...( await previewFirst( job, {
						worker,
						key: status.files[ 0 ].key,
					} ) ),
				} );
			} catch ( e ) {
				await cancelJob( job.id ).catch( () => {} );
				throw e;
			} finally {
				worker.terminate();
			}
		} );

	const replaceFromPreview = () => {
		const { job, item, report, file } = preview;
		setPreview( null );
		setFocusAfterModal( summary );
		follow(
			startRun(
				attachmentId,
				job,
				config,
				new Map( [ [ item.id, { report, file } ] ] )
			)
		);
	};

	const cancelPreview = () =>
		perform( 'cancel', async () => {
			const { job } = preview;
			setPreview( null );
			setFocusAfterModal( previewButton );
			await cancelJob( job.id );
			await refresh();
		} );

	const resume = () =>
		follow( startRun( attachmentId, status.activeJob, config ) );

	const cancel = () =>
		perform( 'cancel', async () => {
			await cancelJob( status.activeJob.id );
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
						/* translators: %d: number of files. */
						_n(
							'%d file changed after it was optimized, so it was left as it is.',
							'%d files changed after they were optimized, so they were left as they are.',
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
						/* translators: %d: number of files. */
						_n(
							'%d file could not be restored.',
							'%d files could not be restored.',
							result.failed.length,
							'open-optimizer'
						),
						result.failed.length
					)
				);
			} else if ( result.restored.length ) {
				speak( __( 'Original files restored.', 'open-optimizer' ) );
			}
		} );

	const purge = () =>
		perform( 'purge', async () => {
			const result = await apiFetch( {
				path: `${ BASE }/media/${ attachmentId }/backups`,
				method: 'DELETE',
			} );
			setStatus( result.media );
			setConfirmPurge( false );
			if ( result.failed.length ) {
				setError(
					sprintf(
						/* translators: %d: number of files. */
						_n(
							'%d backup could not be deleted.',
							'%d backups could not be deleted.',
							result.failed.length,
							'open-optimizer'
						),
						result.failed.length
					)
				);
			} else {
				speak( __( 'Backups deleted.', 'open-optimizer' ) );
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
		return error ? <p>{ error }</p> : <Spinner />;
	}

	const { totals, activeJob } = status;
	const running = action === 'optimize';
	const disabled = action !== null;
	const small = context === 'column';
	// Preview shows the file visitors see (S3); a thumbnail is no substitute.
	const main = status.files[ 0 ];
	const canPreview = main?.sizeNames.includes( 'full' ) && main.eligible;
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

			<div role="status" className="open-optimizer-panel__progress">
				{ running &&
					progress &&
					sprintf(
						/* translators: 1: current file number, 2: total files. */
						__(
							'Optimizing %1$d of %2$d files…',
							'open-optimizer'
						),
						Math.min( progress.done + 1, progress.total ),
						progress.total
					) }
			</div>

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

			{ changed && ! running && (
				<Notice status="info" isDismissible={ false }>
					{ CACHE_NOTICE }
				</Notice>
			) }

			{ activeJob && ! running && (
				<div className="open-optimizer-panel__job">
					<p>
						{ activeJob.mine
							? sprintf(
									/* translators: %d: files left. */
									__(
										'Optimization was interrupted with %d files left.',
										'open-optimizer'
									),
									activeJob.items.filter(
										( i ) => i.status === 'queued'
									).length
								)
							: sprintf(
									/* translators: %s: user name. */
									__(
										'Being optimized by %s.',
										'open-optimizer'
									),
									activeJob.ownerName
								) }
					</p>
					<div className="open-optimizer-panel__actions">
						{ activeJob.mine && (
							<Button
								variant="secondary"
								size={ size }
								onClick={ resume }
								disabled={ disabled }
							>
								{ __( 'Resume', 'open-optimizer' ) }
							</Button>
						) }
						{ activeJob.canCancel && (
							<Button
								variant="tertiary"
								size={ size }
								onClick={ cancel }
								disabled={ disabled }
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

			{ ! activeJob && ! running && (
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
								onClick={ startPreview }
								disabled={ disabled }
								isBusy={ action === 'preview' }
							>
								{ __( 'Preview…', 'open-optimizer' ) }
							</Button>
						) }
						{ totals.backups > 0 && totals.optimized > 0 && (
							<Button
								variant="secondary"
								size={ size }
								onClick={ restore }
								disabled={ disabled }
								isBusy={ action === 'restore' }
							>
								{ __( 'Restore original', 'open-optimizer' ) }
							</Button>
						) }
						{ status.canManage &&
							totals.backups > 0 &&
							! confirmPurge && (
								<Button
									variant="tertiary"
									isDestructive
									size={ size }
									onClick={ () => setConfirmPurge( true ) }
									disabled={ disabled }
								>
									{ __(
										'Delete backups…',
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
								'Confirm deleting backups',
								'open-optimizer'
							) }
						>
							<p>
								{ __(
									'Delete the original files? The optimized files stay, but you will no longer be able to restore or re-optimize this image.',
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
									{ __( 'Delete backups', 'open-optimizer' ) }
								</Button>
								<Button
									variant="tertiary"
									size={ size }
									onClick={ () => setConfirmPurge( false ) }
									disabled={ disabled }
								>
									{ __( 'Keep backups', 'open-optimizer' ) }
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
					busy={ false }
					onReplace={ replaceFromPreview }
					onCancel={ cancelPreview }
				/>
			) }

			{ status.files.length > 0 && (
				<details className="open-optimizer-panel__files">
					<summary>
						{ __( 'File details', 'open-optimizer' ) }
					</summary>
					<ul>
						{ status.files.map( ( file ) => (
							<li key={ file.key }>
								<strong>{ file.sizeNames.join( ', ' ) }</strong>
								{ ': ' }
								{ fileText( file, lastRun[ file.key ] ) }
							</li>
						) ) }
					</ul>
				</details>
			) }
		</div>
	);
}
