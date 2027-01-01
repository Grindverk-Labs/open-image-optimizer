/**
 * The queue screen: active jobs with Pause, Resume, Cancel and Take over,
 * "Cancel all my jobs", jobs finished in the last day, and this browser's
 * runner numbers.
 */
import { speak } from '@wordpress/a11y';
import { Button, Notice, Spinner } from '@wordpress/components';
import { useCallback, useId, useRef, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import { restApi } from '../../runner/api';
import useConfirmFocus, { refocusIfLost } from '../common/confirm-focus';
import Pager from '../common/pager';
import { useRunnerPoll, wakeRunner } from '../common/runner-poll';
import { Stats } from '../runner/widget';

const TYPES = {
	upload: __( 'New upload', 'open-image-optimizer' ),
	manual: __( 'Manual', 'open-image-optimizer' ),
	bulk: __( 'Bulk', 'open-image-optimizer' ),
};

const STATUSES = {
	held: __( 'Waiting for a preview', 'open-image-optimizer' ),
	queued: __( 'Queued', 'open-image-optimizer' ),
	running: __( 'Running', 'open-image-optimizer' ),
	paused: __( 'Paused', 'open-image-optimizer' ),
	done: __( 'Done', 'open-image-optimizer' ),
	cancelled: __( 'Cancelled', 'open-image-optimizer' ),
};

const wake = wakeRunner;

/**
 * @param {string} iso RFC 3339 time.
 * @return {string} Local date and time.
 */
const when = ( iso ) =>
	new Date( iso ).toLocaleString( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} );

/**
 * @param {Object} props
 * @param {Object} props.config { canManage, userId, bulkUrl }.
 */
export default function QueuePage( { config } ) {
	const [ data, setData ] = useState( null );
	const [ page, setPage ] = useState( 1 );
	const [ runner, setRunner ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( null );
	const activeHeading = useRef( null );
	const [ confirming, setConfirming ] = useState( null );
	const allFocus = useConfirmFocus( confirming === 'all', activeHeading );

	const load = useCallback( async () => {
		const fresh = await restApi.queue( {
			scope: config.canManage ? 'all' : 'mine',
			finished: true,
			page,
		} );
		if ( page > fresh.pages ) {
			setPage( fresh.pages ); // The last page emptied; load that one.
			return;
		}
		setData( fresh );
		if ( fresh.claimable > 0 ) {
			wake( { retry: false } );
		}
	}, [ config.canManage, page ] );

	useRunnerPoll( load, {
		delay: 300,
		onRunnerState: setRunner,
		onError: setError,
	} );

	/**
	 * Applies a job or bulk-run action, speaks its confirmation, and reloads.
	 *
	 * @param {string}              busyKey      Key identifying the active button.
	 * @param {() => Promise<void>} request      REST action call.
	 * @param {boolean}             shouldWake   Whether to wake the runner after success.
	 * @param {string}              message      Screen-reader announcement.
	 * @param {boolean}             clearConfirm Whether to clear open confirmations.
	 */
	const runAction = async (
		busyKey,
		request,
		shouldWake,
		message,
		clearConfirm = false
	) => {
		setBusy( busyKey );
		setError( null );
		if ( clearConfirm ) {
			setConfirming( null );
		}
		try {
			await request();
			if ( shouldWake ) {
				wake();
			}
			speak( message );
			await load();
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( null );
		refocusIfLost( activeHeading.current );
	};

	const act = ( job, action ) => {
		const done = {
			pause: __( 'Job paused.', 'open-image-optimizer' ),
			resume: __( 'Job resumed.', 'open-image-optimizer' ),
			release: __( 'Job queued.', 'open-image-optimizer' ),
			cancel: __( 'Job cancelled.', 'open-image-optimizer' ),
			takeover: __(
				'Job taken over. This browser will run it.',
				'open-image-optimizer'
			),
		};
		return runAction(
			`${ job.id }:${ action }`,
			() => restApi.jobAction( job.id, action ),
			[ 'resume', 'release', 'takeover' ].includes( action ),
			done[ action ],
			true
		);
	};

	const actRun = ( run, action ) => {
		const done = {
			pause: __( 'Bulk optimization paused.', 'open-image-optimizer' ),
			resume: __( 'Bulk optimization resumed.', 'open-image-optimizer' ),
			cancel: __(
				'Bulk optimization cancelled.',
				'open-image-optimizer'
			),
			takeover: __(
				'Bulk optimization taken over. This browser will run it.',
				'open-image-optimizer'
			),
		};
		return runAction(
			`run:${ run.id }:${ action }`,
			() => restApi.runAction( run.id, action ),
			action === 'resume' || action === 'takeover',
			done[ action ]
		);
	};

	/**
	 * Cancels the user's own unfinished jobs and bulk run, then reloads.
	 */
	const cancelMine = async () => {
		setBusy( 'all:cancel' );
		setError( null );
		try {
			await restApi.queueAction( 'cancel' );
			speak( __( 'Your jobs were cancelled.', 'open-image-optimizer' ) );
		} catch ( e ) {
			// Some were busy: the rest are cancelled, and the button
			// stays for another try.
			setError( e.message );
		}
		setConfirming( null );
		await load().catch( () => {} );
		setBusy( null );
		refocusIfLost( activeHeading.current );
	};

	if ( ! data ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const isActive = ( run ) => [ 'running', 'paused' ].includes( run.status );
	const activeRuns = ( data.runs ?? [] ).filter( isActive );
	const finishedRuns = ( data.runs ?? [] ).filter(
		( run ) => ! isActive( run )
	);

	return (
		<div className="open-optimizer-queue">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			<p className="open-optimizer-queue__intro">
				{ __(
					'Images are optimized by the browser of the person who queued them, not by the server. It works on any admin page they have open: they can move around wp-admin and keep working, and leaving this page doesn’t stop it. If they close every admin tab or log out, optimization stops and nothing is lost: files in progress go back to the queue (within two minutes if the browser closed suddenly) and continue the next time they open an admin page. Large queues finish faster with an admin tab left open.',
					'open-image-optimizer'
				) }
			</p>

			<section
				className="open-optimizer-queue__runner"
				aria-labelledby="open-optimizer-queue-runner"
			>
				<h2 id="open-optimizer-queue-runner">
					{ __(
						'Optimizing in this browser',
						'open-image-optimizer'
					) }
				</h2>
				<p>
					{ __(
						'One admin tab in this browser does the work, and the others show its progress. The counts start again when that tab opens another page.',
						'open-image-optimizer'
					) }
				</p>
				{ runner ? (
					<Stats runner={ runner } />
				) : (
					<p>
						{ __(
							'The runner starts when there is work for you.',
							'open-image-optimizer'
						) }
					</p>
				) }
			</section>

			<h2 ref={ activeHeading } tabIndex={ -1 }>
				{ __( 'Active', 'open-image-optimizer' ) }
			</h2>
			{ ( data.mine?.jobs > 0 || data.mine?.run ) && (
				<CancelMine
					mine={ data.mine }
					confirming={ confirming === 'all' }
					busy={ busy }
					focus={ allFocus }
					onAsk={ () => setConfirming( 'all' ) }
					onKeep={ () => setConfirming( null ) }
					onCancel={ cancelMine }
				/>
			) }
			{ activeRuns.length > 0 && (
				<RunTable
					runs={ activeRuns }
					bulkUrl={ config.bulkUrl }
					caption={ __(
						'Active bulk optimization',
						'open-image-optimizer'
					) }
					busy={ busy }
					act={ actRun }
				/>
			) }
			{ data.active.length > 0 && (
				<JobTable
					jobs={ data.active }
					caption={ __(
						'Active optimization jobs',
						'open-image-optimizer'
					) }
					actions={ ( job ) => (
						<Actions
							job={ job }
							busy={ busy }
							confirming={ confirming === job.id }
							onConfirm={ () => setConfirming( job.id ) }
							onCancelConfirm={ () => setConfirming( null ) }
							act={ act }
						/>
					) }
				/>
			) }
			{ data.pages > 1 && (
				<Pager
					className="open-optimizer-queue__pager"
					label={ __( 'Active jobs pages', 'open-image-optimizer' ) }
					page={ page }
					pages={ data.pages }
					onChange={ setPage }
				/>
			) }
			{ ! data.active.length && ! activeRuns.length && (
				<p>{ __( 'Nothing is queued.', 'open-image-optimizer' ) }</p>
			) }

			<h2>
				{ __(
					'Finished in the last 24 hours',
					'open-image-optimizer'
				) }
			</h2>
			{ finishedRuns.length > 0 && (
				<RunTable
					runs={ finishedRuns }
					bulkUrl={ config.bulkUrl }
					caption={ __(
						'Bulk optimization finished in the last 24 hours',
						'open-image-optimizer'
					) }
				/>
			) }
			{ data.finished?.length > 0 && (
				<JobTable
					jobs={ data.finished }
					caption={ __(
						'Optimization jobs finished in the last 24 hours',
						'open-image-optimizer'
					) }
				/>
			) }
			{ ! data.finished?.length && ! finishedRuns.length && (
				<p>
					{ __(
						'No jobs finished recently.',
						'open-image-optimizer'
					) }
				</p>
			) }
		</div>
	);
}

/**
 * @param {Object}                                     props
 * @param {Object[]}                                   props.jobs
 * @param {string}                                     props.caption
 * @param {(job: Object) => import("react").ReactNode} [props.actions] Action cell content.
 */
function JobTable( { jobs, caption, actions } ) {
	return (
		<table className="wp-list-table widefat striped open-optimizer-queue__table">
			<caption className="screen-reader-text">{ caption }</caption>
			<thead>
				<tr>
					<th scope="col">
						{ __( 'Image', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Type', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Owner', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Files', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Status', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ actions
							? __( 'Queued', 'open-image-optimizer' )
							: __( 'Finished', 'open-image-optimizer' ) }
					</th>
					{ actions && (
						<th scope="col">
							{ __( 'Actions', 'open-image-optimizer' ) }
						</th>
					) }
				</tr>
			</thead>
			<tbody>
				{ jobs.map( ( job ) => (
					<tr key={ job.id }>
						<td className="open-optimizer-queue__image">
							{ job.thumb && (
								<img
									src={ job.thumb }
									alt=""
									width="40"
									height="40"
								/>
							) }
							{ job.editLink ? (
								<a href={ job.editLink }>
									{ job.title ||
										__(
											'(no title)',
											'open-image-optimizer'
										) }
								</a>
							) : (
								job.title ||
								__( '(deleted image)', 'open-image-optimizer' )
							) }
						</td>
						<td>{ TYPES[ job.type ] ?? job.type }</td>
						<td>
							{ job.ownerName ||
								__(
									'Any administrator',
									'open-image-optimizer'
								) }
							{ job.takenOverFrom && (
								<>
									<br />
									<span className="description">
										{ sprintf(
											/* translators: %s: user name. */
											__(
												'Taken over from %s',
												'open-image-optimizer'
											),
											job.takenOverFrom
										) }
									</span>
								</>
							) }
						</td>
						<td>{ filesText( job.counts ) }</td>
						<td>
							{ STATUSES[ job.status ] ?? job.status }
							{ job.counts.leased > 0 && (
								<>
									<br />
									<span className="description">
										{ sprintf(
											/* translators: %d: number of files. */
											_n(
												'%d file being optimized now',
												'%d files being optimized now',
												job.counts.leased,
												'open-image-optimizer'
											),
											job.counts.leased
										) }
									</span>
								</>
							) }
						</td>
						<td>
							{ when( actions ? job.createdAt : job.updatedAt ) }
						</td>
						{ actions && <td>{ actions( job ) }</td> }
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/**
 * "3 of 8 done", with skips and failures.
 *
 * @param {Object} counts Item counts.
 * @return {string} Text.
 */
function filesText( counts ) {
	const parts = [
		sprintf(
			/* translators: 1: files optimized, 2: all files. */
			_n(
				'%1$d of %2$d optimized',
				'%1$d of %2$d optimized',
				counts.total,
				'open-image-optimizer'
			),
			counts.done,
			counts.total
		),
	];
	if ( counts.skipped ) {
		parts.push(
			sprintf(
				/* translators: %d: number of files. */
				_n(
					'%d skipped',
					'%d skipped',
					counts.skipped,
					'open-image-optimizer'
				),
				counts.skipped
			)
		);
	}
	if ( counts.failed ) {
		parts.push(
			sprintf(
				/* translators: %d: number of files. */
				_n(
					'%d failed',
					'%d failed',
					counts.failed,
					'open-image-optimizer'
				),
				counts.failed
			)
		);
	}
	if ( counts.cancelled ) {
		parts.push(
			sprintf(
				/* translators: %d: number of files. */
				_n(
					'%d cancelled',
					'%d cancelled',
					counts.cancelled,
					'open-image-optimizer'
				),
				counts.cancelled
			)
		);
	}
	return parts.join( ', ' );
}

/**
 * Buttons for one active job.
 *
 * @param {Object}                                props
 * @param {Object}                                props.job
 * @param {string|null}                           props.busy            "jobId:action" in progress.
 * @param {boolean}                               props.confirming      Showing the takeover confirmation.
 * @param {() => void}                            props.onConfirm
 * @param {() => void}                            props.onCancelConfirm
 * @param {(job: Object, action: string) => void} props.act
 */
function Actions( { job, busy, confirming, onConfirm, onCancelConfirm, act } ) {
	const title = job.title || __( '(no title)', 'open-image-optimizer' );
	const focus = useConfirmFocus( confirming );
	const question = useId();
	const button = ( action, label, variant = 'secondary', extra = {} ) => (
		<Button
			variant={ variant }
			size="compact"
			disabled={ busy !== null }
			isBusy={ busy === `${ job.id }:${ action }` }
			onClick={ () => act( job, action ) }
			label={ sprintf(
				/* translators: 1: action, e.g. "Pause", 2: image title. */
				_x(
					'%1$s: %2$s',
					'button label: action and image',
					'open-image-optimizer'
				),
				label,
				title
			) }
			showTooltip={ false }
			{ ...extra }
		>
			{ label }
		</Button>
	);

	if ( confirming ) {
		return (
			<div
				className="open-optimizer-queue__confirm"
				role="group"
				aria-label={ __(
					'Confirm taking over',
					'open-image-optimizer'
				) }
				aria-describedby={ question }
			>
				<p id={ question }>
					{ job.counts.leased > 0
						? sprintf(
								/* translators: %s: user name. */
								__(
									'%s’s browser is working on this job right now. It will stop, and this browser will finish the job.',
									'open-image-optimizer'
								),
								job.ownerName
							)
						: __(
								'This browser will run the job from now on.',
								'open-image-optimizer'
							) }
				</p>
				{ button(
					'takeover',
					__( 'Take over', 'open-image-optimizer' ),
					'primary'
				) }
				<Button
					ref={ focus.safe }
					variant="tertiary"
					size="compact"
					onClick={ onCancelConfirm }
				>
					{ __( 'Keep it', 'open-image-optimizer' ) }
				</Button>
			</div>
		);
	}

	return (
		<div className="open-optimizer-queue__actions">
			{ job.can.pause &&
				button( 'pause', __( 'Pause', 'open-image-optimizer' ) ) }
			{ job.can.resume &&
				button(
					'resume',
					__( 'Resume', 'open-image-optimizer' ),
					'primary'
				) }
			{ job.can.release &&
				button(
					'release',
					__( 'Continue', 'open-image-optimizer' ),
					'primary'
				) }
			{ job.can.cancel &&
				button(
					'cancel',
					__( 'Cancel', 'open-image-optimizer' ),
					'tertiary'
				) }
			{ job.can.takeOver && (
				<Button
					ref={ focus.trigger }
					variant="tertiary"
					size="compact"
					disabled={ busy !== null }
					onClick={ onConfirm }
					label={ sprintf(
						/* translators: 1: action, e.g. "Pause", 2: image title. */
						_x(
							'%1$s: %2$s',
							'button label: action and image',
							'open-image-optimizer'
						),
						__( 'Take over…', 'open-image-optimizer' ),
						title
					) }
					showTooltip={ false }
				>
					{ __( 'Take over…', 'open-image-optimizer' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * "Cancel all my jobs", and its confirmation in its place.
 *
 * @param {Object}      props
 * @param {Object}      props.mine       { jobs, run }: the user's unfinished jobs outside bulk runs, and whether they have the bulk run.
 * @param {boolean}     props.confirming
 * @param {string|null} props.busy       Action in progress.
 * @param {Object}      props.focus      Refs from useConfirmFocus().
 * @param {() => void}  props.onAsk
 * @param {() => void}  props.onKeep
 * @param {() => void}  props.onCancel
 */
function CancelMine( {
	mine,
	confirming,
	busy,
	focus,
	onAsk,
	onKeep,
	onCancel,
} ) {
	const question = useId();
	if ( ! confirming ) {
		return (
			<p>
				<Button
					ref={ focus.trigger }
					variant="secondary"
					isDestructive
					disabled={ busy !== null }
					onClick={ onAsk }
				>
					{ __( 'Cancel all my jobs…', 'open-image-optimizer' ) }
				</Button>
			</p>
		);
	}
	let text;
	if ( ! mine.jobs ) {
		text = __(
			'Cancel your bulk optimization? Files already optimized stay optimized.',
			'open-image-optimizer'
		);
	} else if ( mine.run ) {
		text = sprintf(
			/* translators: %d: number of jobs. */
			_n(
				'Cancel your %d unfinished job and your bulk optimization? Files already optimized stay optimized.',
				'Cancel your %d unfinished jobs and your bulk optimization? Files already optimized stay optimized.',
				mine.jobs,
				'open-image-optimizer'
			),
			mine.jobs
		);
	} else {
		text = sprintf(
			/* translators: %d: number of jobs. */
			_n(
				'Cancel your %d unfinished job? Files already optimized stay optimized.',
				'Cancel your %d unfinished jobs? Files already optimized stay optimized.',
				mine.jobs,
				'open-image-optimizer'
			),
			mine.jobs
		);
	}
	return (
		<div
			className="open-optimizer-queue__confirm"
			role="group"
			aria-label={ __( 'Confirm cancelling', 'open-image-optimizer' ) }
			aria-describedby={ question }
		>
			<p id={ question }>{ text }</p>
			<Button
				variant="primary"
				isDestructive
				isBusy={ busy === 'all:cancel' }
				disabled={ busy !== null }
				onClick={ onCancel }
			>
				{ __( 'Cancel all my jobs', 'open-image-optimizer' ) }
			</Button>
			<Button
				ref={ focus.safe }
				variant="tertiary"
				disabled={ busy !== null }
				onClick={ onKeep }
			>
				{ __( 'Keep them', 'open-image-optimizer' ) }
			</Button>
		</div>
	);
}

/**
 * Bulk runs, one row each.
 *
 * @param {Object}                                         props
 * @param {Object[]}                                       props.runs
 * @param {string}                                         props.bulkUrl The Bulk page.
 * @param {string}                                         props.caption
 * @param {string|null}                                    [props.busy]  "run:id:action" in progress.
 * @param {(run: Object, action: string) => Promise<void>} [props.act]   Applies an action; no actions without it.
 */
function RunTable( { runs, bulkUrl, caption, busy = null, act } ) {
	const statuses = {
		running: __( 'Running', 'open-image-optimizer' ),
		paused: __( 'Paused', 'open-image-optimizer' ),
		done: __( 'Done', 'open-image-optimizer' ),
		cancelled: __( 'Cancelled', 'open-image-optimizer' ),
	};
	return (
		<table className="wp-list-table widefat striped open-optimizer-queue__table">
			<caption className="screen-reader-text">{ caption }</caption>
			<thead>
				<tr>
					<th scope="col">
						{ __( 'Bulk run', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Owner', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Images', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Files', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Status', 'open-image-optimizer' ) }
					</th>
					{ act && (
						<th scope="col">
							{ __( 'Actions', 'open-image-optimizer' ) }
						</th>
					) }
				</tr>
			</thead>
			<tbody>
				{ runs.map( ( run ) => {
					const finished =
						run.images.done +
						run.images.skipped +
						run.images.failed +
						run.images.cancelled;
					const button = ( action, label, variant = 'secondary' ) => (
						<Button
							variant={ variant }
							size="compact"
							disabled={ busy !== null }
							isBusy={ busy === `run:${ run.id }:${ action }` }
							onClick={ () => act( run, action ) }
						>
							{ label }
						</Button>
					);
					return (
						<tr key={ run.id }>
							<td>
								{ bulkUrl ? (
									<a href={ bulkUrl }>
										{ __(
											'Bulk optimization',
											'open-image-optimizer'
										) }
									</a>
								) : (
									__(
										'Bulk optimization',
										'open-image-optimizer'
									)
								) }
							</td>
							<td>
								{ run.ownerName }
								{ run.takenOverFrom && (
									<>
										<br />
										<span className="description">
											{ sprintf(
												/* translators: %s: user name. */
												__(
													'Taken over from %s',
													'open-image-optimizer'
												),
												run.takenOverFrom
											) }
										</span>
									</>
								) }
							</td>
							<td>
								{ sprintf(
									/* translators: 1: images finished, 2: all images. */
									__(
										'%1$d of %2$d',
										'open-image-optimizer'
									),
									finished,
									run.total
								) }
							</td>
							<td>
								{ filesText( {
									done: run.files.done,
									total:
										run.files.done +
										run.files.skipped +
										run.files.failed,
									skipped: run.files.skipped,
									failed: run.files.failed,
								} ) }
							</td>
							<td>{ statuses[ run.status ] ?? run.status }</td>
							{ act && (
								<td>
									<div className="open-optimizer-queue__actions">
										{ run.can.pause &&
											button(
												'pause',
												__(
													'Pause',
													'open-image-optimizer'
												)
											) }
										{ run.can.resume &&
											button(
												'resume',
												__(
													'Resume',
													'open-image-optimizer'
												),
												'primary'
											) }
										{ run.can.takeOver &&
											button(
												'takeover',
												__(
													'Take over',
													'open-image-optimizer'
												),
												'tertiary'
											) }
										{ run.can.cancel &&
											button(
												'cancel',
												__(
													'Cancel',
													'open-image-optimizer'
												),
												'tertiary'
											) }
									</div>
								</td>
							) }
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}
