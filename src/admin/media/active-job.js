/**
 * Active-job progress bar and controls for OptimizationPanel.
 */
import { Button, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Visible progress while an attachment's job is queued or running.
 * Not in a live region: the start and the end are announced.
 *
 * @param {Object} props
 * @param {Object} props.counts Job item counts.
 */
export function JobProgress( { counts } ) {
	const finished =
		counts.done + counts.skipped + counts.failed + counts.cancelled;
	return (
		<div className="open-optimizer-panel__progress">
			<p>
				<Spinner className="open-optimizer-panel__spinner" />
				{ __( 'Optimizing this image…', 'open-image-optimizer' ) }
			</p>
			<progress
				max={ counts.total }
				value={ finished }
				aria-label={ __( 'Sizes optimized', 'open-image-optimizer' ) }
			/>
			<p>
				{ sprintf(
					/* translators: 1: finished sizes, 2: all sizes of the image. */
					_n(
						'%1$d of %2$d size done',
						'%1$d of %2$d sizes done',
						counts.total,
						'open-image-optimizer'
					),
					finished,
					counts.total
				) }
			</p>
		</div>
	);
}

/**
 * Status text and Resume / Continue / Cancel controls for an active job.
 *
 * @param {Object}     props
 * @param {Object}     props.activeJob
 * @param {boolean}    props.running
 * @param {?Object}    props.preview
 * @param {string}     props.size
 * @param {boolean}    props.disabled
 * @param {?string}    props.action
 * @param {() => void} props.onResume
 * @param {() => void} props.onRelease
 * @param {() => void} props.onCancel
 */
export function ActiveJobControls( {
	activeJob,
	running,
	preview,
	size,
	disabled,
	action,
	onResume,
	onRelease,
	onCancel,
} ) {
	const { counts } = activeJob;
	let jobText = '';
	if ( ! running ) {
		if ( ! activeJob.mine ) {
			jobText = sprintf(
				/* translators: %s: user name. */
				__( 'Being optimized by %s.', 'open-image-optimizer' ),
				activeJob.ownerName ||
					__( 'the automatic queue', 'open-image-optimizer' )
			);
		} else if ( activeJob.status === 'paused' ) {
			jobText = sprintf(
				/* translators: %d: sizes of the image left. */
				_n(
					'Optimization is paused with %d size left.',
					'Optimization is paused with %d sizes left.',
					counts.queued,
					'open-image-optimizer'
				),
				counts.queued
			);
		} else if ( activeJob.can.release && ! preview ) {
			jobText = __(
				'A preview was left without Optimize or Cancel. Continue to optimize every size, or cancel.',
				'open-image-optimizer'
			);
		} else {
			jobText = __(
				'Waiting for a preview to be confirmed.',
				'open-image-optimizer'
			);
		}
	}

	return (
		<div className="open-optimizer-panel__job">
			{ jobText && <p>{ jobText }</p> }
			<div className="open-optimizer-panel__actions">
				{ activeJob.can.resume && (
					<Button
						variant="secondary"
						size={ size }
						onClick={ onResume }
						disabled={ disabled }
						isBusy={ action === 'resume' }
					>
						{ __( 'Resume', 'open-image-optimizer' ) }
					</Button>
				) }
				{ activeJob.can.release && ! preview && (
					<Button
						variant="secondary"
						size={ size }
						onClick={ onRelease }
						disabled={ disabled }
						isBusy={ action === 'release' }
					>
						{ __( 'Continue optimizing', 'open-image-optimizer' ) }
					</Button>
				) }
				{ activeJob.can.cancel && (
					<Button
						variant="tertiary"
						size={ size }
						onClick={ onCancel }
						disabled={ disabled || !! preview }
						isBusy={ action === 'cancel' }
					>
						{ __( 'Cancel optimization', 'open-image-optimizer' ) }
					</Button>
				) }
			</div>
		</div>
	);
}
