/**
 * The queue screen: active jobs with Pause, Resume, Cancel and Take over,
 * jobs finished in the last day, and this browser's runner numbers.
 */
import { speak } from '@wordpress/a11y';
import { Button, Notice, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { restApi } from '../../runner/api';
import { Stats } from '../runner/widget';

const TYPES = {
	upload: __( 'New upload', 'open-optimizer' ),
	manual: __( 'Manual', 'open-optimizer' ),
	bulk: __( 'Bulk', 'open-optimizer' ),
};

const STATUSES = {
	held: __( 'Waiting for a preview', 'open-optimizer' ),
	queued: __( 'Queued', 'open-optimizer' ),
	running: __( 'Running', 'open-optimizer' ),
	paused: __( 'Paused', 'open-optimizer' ),
	done: __( 'Done', 'open-optimizer' ),
	cancelled: __( 'Cancelled', 'open-optimizer' ),
};

const wake = () => window.openOptimizerRunner?.wake?.();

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
 * @param {Object} props.config { canManage, userId }.
 */
export default function QueuePage( { config } ) {
	const [ data, setData ] = useState( null );
	const [ runner, setRunner ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( null );
	const [ confirming, setConfirming ] = useState( null );
	const pending = useRef( null );

	const load = useCallback( async () => {
		setData(
			await restApi.queue( {
				scope: config.canManage ? 'all' : 'mine',
				finished: true,
			} )
		);
	}, [ config.canManage ] );

	useEffect( () => {
		load().catch( ( e ) => setError( e.message ) );
		const timer = window.setInterval(
			() => load().catch( () => {} ),
			5000
		);
		const onRunner = ( { detail } ) => {
			setRunner( detail.state );
			if ( detail.event?.type === 'finished' ) {
				window.clearTimeout( pending.current );
				pending.current = window.setTimeout(
					() => load().catch( () => {} ),
					300
				);
			}
		};
		window.addEventListener( 'open-optimizer:runner', onRunner );
		return () => {
			window.clearInterval( timer );
			window.clearTimeout( pending.current );
			window.removeEventListener( 'open-optimizer:runner', onRunner );
		};
	}, [ load ] );

	/**
	 * Applies a job action, then reloads.
	 *
	 * @param {Object} job
	 * @param {string} action pause, resume, release, cancel or takeover.
	 */
	const act = async ( job, action ) => {
		setBusy( `${ job.id }:${ action }` );
		setError( null );
		setConfirming( null );
		try {
			await restApi.jobAction( job.id, action );
			if ( [ 'resume', 'release', 'takeover' ].includes( action ) ) {
				wake();
			}
			const done = {
				pause: __( 'Job paused.', 'open-optimizer' ),
				resume: __( 'Job resumed.', 'open-optimizer' ),
				release: __( 'Job queued.', 'open-optimizer' ),
				cancel: __( 'Job cancelled.', 'open-optimizer' ),
				takeover: __(
					'Job taken over. This browser will run it.',
					'open-optimizer'
				),
			};
			speak( done[ action ] );
			await load();
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( null );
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

	return (
		<div className="open-optimizer-queue">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			<section
				className="open-optimizer-queue__runner"
				aria-labelledby="open-optimizer-queue-runner"
			>
				<h2 id="open-optimizer-queue-runner">
					{ __( 'This browser', 'open-optimizer' ) }
				</h2>
				{ runner ? (
					<Stats runner={ runner } />
				) : (
					<p>
						{ __(
							'The runner starts when there is work for you.',
							'open-optimizer'
						) }
					</p>
				) }
				<p className="description">
					{ __(
						'Images are optimized in the browser of the person who queued them, on any admin page they have open. Large queues finish faster with an admin tab left open.',
						'open-optimizer'
					) }
				</p>
			</section>

			<h2>{ __( 'Active', 'open-optimizer' ) }</h2>
			{ data.active.length ? (
				<JobTable
					jobs={ data.active }
					caption={ __(
						'Active optimization jobs',
						'open-optimizer'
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
			) : (
				<p>{ __( 'Nothing is queued.', 'open-optimizer' ) }</p>
			) }

			<h2>{ __( 'Finished in the last 24 hours', 'open-optimizer' ) }</h2>
			{ data.finished?.length ? (
				<JobTable
					jobs={ data.finished }
					caption={ __(
						'Optimization jobs finished in the last 24 hours',
						'open-optimizer'
					) }
				/>
			) : (
				<p>{ __( 'No jobs finished recently.', 'open-optimizer' ) }</p>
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
					<th scope="col">{ __( 'Image', 'open-optimizer' ) }</th>
					<th scope="col">{ __( 'Type', 'open-optimizer' ) }</th>
					<th scope="col">{ __( 'Owner', 'open-optimizer' ) }</th>
					<th scope="col">{ __( 'Files', 'open-optimizer' ) }</th>
					<th scope="col">{ __( 'Status', 'open-optimizer' ) }</th>
					<th scope="col">
						{ actions
							? __( 'Queued', 'open-optimizer' )
							: __( 'Finished', 'open-optimizer' ) }
					</th>
					{ actions && (
						<th scope="col">
							{ __( 'Actions', 'open-optimizer' ) }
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
										__( '(no title)', 'open-optimizer' ) }
								</a>
							) : (
								job.title ||
								__( '(deleted image)', 'open-optimizer' )
							) }
						</td>
						<td>{ TYPES[ job.type ] ?? job.type }</td>
						<td>
							{ job.ownerName ||
								__( 'Any administrator', 'open-optimizer' ) }
							{ job.takenOverFrom && (
								<>
									<br />
									<span className="description">
										{ sprintf(
											/* translators: %s: user name. */
											__(
												'Taken over from %s',
												'open-optimizer'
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
												'open-optimizer'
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
			__( '%1$d of %2$d optimized', 'open-optimizer' ),
			counts.done,
			counts.total
		),
	];
	if ( counts.skipped ) {
		parts.push(
			/* translators: %d: number of files. */
			sprintf( __( '%d skipped', 'open-optimizer' ), counts.skipped )
		);
	}
	if ( counts.failed ) {
		parts.push(
			/* translators: %d: number of files. */
			sprintf( __( '%d failed', 'open-optimizer' ), counts.failed )
		);
	}
	if ( counts.cancelled ) {
		parts.push(
			/* translators: %d: number of files. */
			sprintf( __( '%d cancelled', 'open-optimizer' ), counts.cancelled )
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
	const title = job.title || __( '(no title)', 'open-optimizer' );
	const button = ( action, label, variant = 'secondary', extra = {} ) => (
		<Button
			variant={ variant }
			size="compact"
			disabled={ busy !== null }
			isBusy={ busy === `${ job.id }:${ action }` }
			onClick={ () => act( job, action ) }
			label={ sprintf(
				/* translators: 1: action, e.g. "Pause", 2: image title. */
				__( '%1$s: %2$s', 'open-optimizer' ),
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
				aria-label={ __( 'Confirm taking over', 'open-optimizer' ) }
			>
				<p>
					{ job.counts.leased > 0
						? sprintf(
								/* translators: %s: user name. */
								__(
									'%s’s browser is working on this job right now. It will stop, and this browser will finish the job.',
									'open-optimizer'
								),
								job.ownerName
							)
						: __(
								'This browser will run the job from now on.',
								'open-optimizer'
							) }
				</p>
				{ button(
					'takeover',
					__( 'Take over', 'open-optimizer' ),
					'primary'
				) }
				<Button
					variant="tertiary"
					size="compact"
					onClick={ onCancelConfirm }
				>
					{ __( 'Keep it', 'open-optimizer' ) }
				</Button>
			</div>
		);
	}

	return (
		<div className="open-optimizer-queue__actions">
			{ job.can.pause &&
				button( 'pause', __( 'Pause', 'open-optimizer' ) ) }
			{ job.can.resume &&
				button(
					'resume',
					__( 'Resume', 'open-optimizer' ),
					'primary'
				) }
			{ job.can.release &&
				button(
					'release',
					__( 'Continue', 'open-optimizer' ),
					'primary'
				) }
			{ job.can.cancel &&
				button(
					'cancel',
					__( 'Cancel', 'open-optimizer' ),
					'tertiary'
				) }
			{ job.can.takeOver && (
				<Button
					variant="tertiary"
					size="compact"
					disabled={ busy !== null }
					onClick={ onConfirm }
					label={ sprintf(
						/* translators: 1: action, 2: image title. */
						__( '%1$s: %2$s', 'open-optimizer' ),
						__( 'Take over…', 'open-optimizer' ),
						title
					) }
					showTooltip={ false }
				>
					{ __( 'Take over…', 'open-optimizer' ) }
				</Button>
			) }
		</div>
	);
}
