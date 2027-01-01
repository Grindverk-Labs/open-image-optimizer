/**
 * Preview and before/after compare modal state, held-job lifecycle, preview
 * lease heartbeat, and re-encoding worker management for OptimizationPanel.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { restApi } from '../../runner/api';
import { CLOSED, itemOptions, runItem, splitResult } from '../../runner/item';
import { previewFirst } from '../../runner/preview';
import { browserSupport } from '../../runner/support';
import { createWorkerClient } from '../../runner/worker-client';
import { wakeRunner } from '../common/runner-poll';
import { qualityKey } from './compare/encodes';
import { setPreviewOpen } from './previews';

/**
 * @param {Object}                                            params
 * @param {number}                                            params.attachmentId
 * @param {Object}                                            params.config
 * @param {Object}                                            params.status
 * @param {?string}                                           params.action
 * @param {(name: string, call: () => Promise<void>) => void} params.perform
 * @param {(forPreview: boolean) => Promise<Object>}          params.createJob
 * @param {(jobId: number) => Promise<Object>}                params.cancelJob
 * @param {(jobId: number) => void}                           params.watch
 * @param {Object}                                            params.watching
 * @param {(lastRun: Object) => void}                         params.setLastRun
 * @param {() => Promise<void>}                               params.refresh
 * @param {Object}                                            params.summary
 * @param {Object}                                            params.previewButton
 * @return {Object} Preview state and handlers.
 */
export default function usePreviewCompare( {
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
} ) {
	const [ preview, setPreview ] = useState( null );
	// Where focus goes when the compare modal closes: the Preview button was
	// disabled while the preview loaded, so the modal can't restore it.
	const [ focusAfterModal, setFocusAfterModal ] = useState( null );
	// Comparing holds no job until another quality is asked for. Then it
	// holds a preview job, as Preview does, and encodes from the original;
	// the job can optimize the image again with the quality chosen.
	const compareHold = useRef( null );
	// Encodes the previewed file at other qualities, in a worker kept while
	// the compare view is open.
	const encodeWorker = useRef( null );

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

	useEffect( () => {
		if ( ! preview ) {
			encodeWorker.current?.terminate();
			encodeWorker.current = null;
		}
	}, [ preview ] );
	useEffect( () => () => encodeWorker.current?.terminate(), [] );

	useEffect( () => {
		// The Preview button can take focus once the buttons are enabled again.
		const ready = focusAfterModal === summary || action === null;
		if ( focusAfterModal && ! preview && ready ) {
			focusAfterModal.current?.focus();
			setFocusAfterModal( null );
		}
	}, [ focusAfterModal, preview, action, summary ] );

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
							'open-image-optimizer'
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
	// version, as they are, at the qualities they were made with.
	const startCompare = () =>
		perform( 'compare', async () => {
			const { key, mime, optimized, versions } = status.files[ 0 ];
			const formats = Object.keys( versions ?? {} );
			const report = {
				mime,
				encoding: optimized?.encoding,
				// Each version on disk as a worker report would describe it.
				...( formats.length && {
					versions: Object.fromEntries(
						formats.map( ( format ) => {
							const { lossy, quality } = versions[ format ];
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
			const [ original, file, ...blobs ] = await Promise.all( [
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
				versions: Object.fromEntries(
					formats.map( ( format, i ) => [ format, blobs[ i ] ] )
				),
				report,
				quality: {
					...config.quality,
					...( own && { [ own ]: optimized.encoding.quality } ),
					...( versions?.webp?.quality && {
						webp: versions.webp.quality,
					} ),
				},
			} );
		} );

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
							'open-image-optimizer'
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
	const replaceFromPreview = ( { quality, report, file, versions } ) => {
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
					prepared: { report, file, versions },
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
			wakeRunner();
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

	return {
		preview,
		startPreview,
		startCompare,
		closeCompare,
		encodePreview,
		replaceFromPreview,
		cancelPreview,
	};
}
