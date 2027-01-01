/**
 * The bulk screen: start a run, then follow it. The run itself is worked
 * through by the runner on any admin page; this page only shows
 * its progress and offers Pause, Resume, Cancel and Take over.
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	RadioControl,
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

import { API_BASE } from '../../runner/api';
import { slowEngine } from '../../runner/support';
import useConfirmFocus, { refocusIfLost } from '../common/confirm-focus';
import { formatBytes, formatPercent } from '../common/format';
import { useRunnerPoll, wakeRunner } from '../common/runner-poll';
import { announcedHere } from '../runner/run-summary';
import { Stats } from '../runner/widget';
import { lossyPngText } from './lossy-png';

const BASE = API_BASE;
const wake = wakeRunner;

/**
 * @param {Object} props
 * @param {Object} props.config { selected: images chosen in the Media list, queueUrl, logsUrl, keepOriginals, webpVersions: whether WebP versions are made, quality: { jpeg, webp } from the settings, confirmed: whether the settings are confirmed, settingsUrl }.
 */
export default function BulkPage( { config } ) {
	const [ data, setData ] = useState( null );
	const [ runner, setRunner ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( null );
	const [ settled, setSettled ] = useState( 0 );
	const activeId = useRef( null );
	const runHeading = useRef( null );
	const lastHeading = useRef( null );

	const load = useCallback( async () => {
		const fresh = await apiFetch( { path: `${ BASE }/bulk` } );
		// Announce a run that finished while the page was open; the toolbar
		// widget leaves it to this page.
		if ( activeId.current && ! fresh.active && fresh.last ) {
			speak( endMessage( fresh.last ) );
		}
		activeId.current = fresh.active?.id ?? null;
		if ( fresh.active ) {
			announcedHere().runs.add( Number( fresh.active.id ) );
		}
		setData( fresh );
	}, [] );

	useRunnerPoll( load, {
		delay: 500,
		skipHidden: true,
		onRunnerState: setRunner,
		onError: setError,
	} );

	// After an action's reload has rendered: the action may have removed the
	// focused button (Pause becomes Resume) or the whole panel (Start,
	// Cancel), so focus the panel that is showing now.
	useEffect( () => {
		if ( settled ) {
			refocusIfLost( runHeading.current || lastHeading.current );
		}
	}, [ settled ] );

	/**
	 * Runs a request, shows its error, then reloads.
	 *
	 * @param {string}              name    What's busy.
	 * @param {() => Promise<void>} request
	 */
	const perform = async ( name, request ) => {
		setBusy( name );
		setError( null );
		try {
			await request();
		} catch ( e ) {
			setError( e.message );
		}
		await load().catch( () => {} );
		setBusy( null );
		setSettled( ( n ) => n + 1 );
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
		<div className="open-optimizer-bulk">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ data.active ? (
				<RunProgress
					run={ data.active }
					runner={ runner }
					busy={ busy }
					perform={ perform }
					queueUrl={ config.queueUrl }
					heading={ runHeading }
				/>
			) : (
				<StartForm
					confirmed={ config.confirmed ?? true }
					settingsUrl={ config.settingsUrl }
					supported={ data.supported }
					selected={ config.selected ?? [] }
					keepOriginals={ config.keepOriginals ?? true }
					webpVersions={ config.webpVersions ?? false }
					quality={ config.quality }
					busy={ busy }
					perform={ perform }
				/>
			) }
			{ data.last && (
				<LastRun
					run={ data.last }
					logsUrl={ config.logsUrl }
					heading={ lastHeading }
				/>
			) }
		</div>
	);
}

/**
 * What a run over the whole library covers.
 *
 * @param {number} supported Supported images in the library.
 * @return {string} Sentence.
 */
const wholeLibrary = ( supported ) =>
	supported
		? sprintf(
				/* translators: %d: number of images. */
				_n(
					'The %d supported image in the Media Library will be optimized.',
					'All %d supported images in the Media Library will be optimized.',
					supported,
					'open-image-optimizer'
				),
				supported
			)
		: __(
				'There are no supported images in the Media Library.',
				'open-image-optimizer'
			);

/**
 * The settings a run uses, which are set on the Settings screen only.
 *
 * @param {Object}  quality      { jpeg, webp } from the settings.
 * @param {boolean} webpVersions Whether WebP versions are made.
 * @return {string} Sentence.
 */
const settingsText = ( quality, webpVersions ) =>
	webpVersions
		? sprintf(
				/* translators: 1: JPEG quality, 2: WebP quality, 0 to 100. */
				__(
					'Uses your settings: JPEG quality %1$d, WebP quality %2$d, WebP versions on.',
					'open-image-optimizer'
				),
				quality.jpeg,
				quality.webp
			)
		: sprintf(
				/* translators: 1: JPEG quality, 2: WebP quality, 0 to 100. */
				__(
					'Uses your settings: JPEG quality %1$d, WebP quality %2$d, WebP versions off.',
					'open-image-optimizer'
				),
				quality.jpeg,
				quality.webp
			);

/**
 * The form that starts a run, once the settings are confirmed.
 *
 * @param {Object}                                                        props
 * @param {boolean}                                                       props.confirmed     Whether the settings are confirmed.
 * @param {string}                                                        props.settingsUrl   The settings page.
 * @param {number}                                                        props.supported     Supported images in the library.
 * @param {number[]}                                                      props.selected      Images chosen in the Media list.
 * @param {boolean}                                                       props.keepOriginals Whether originals are kept.
 * @param {boolean}                                                       props.webpVersions  Whether WebP versions are made.
 * @param {?Object}                                                       props.quality       { jpeg, webp } from the settings.
 * @param {?string}                                                       props.busy
 * @param {(name: string, request: () => Promise<void>) => Promise<void>} props.perform
 */
function StartForm( {
	confirmed,
	settingsUrl,
	supported,
	selected,
	keepOriginals,
	webpVersions,
	quality,
	busy,
	perform,
} ) {
	const [ scope, setScope ] = useState(
		selected.length ? 'selected' : 'all'
	);
	const [ regenerate, setRegenerate ] = useState( false );
	const [ pngLossy, setPngLossy ] = useState( false );
	// Files optimized with lossy PNG, by image: {} until loaded, null if that
	// failed. The form is gone during a run, so it loads again after one.
	const [ lossyPng, setLossyPng ] = useState( {} );
	useEffect( () => {
		apiFetch( { path: `${ BASE }/bulk/lossy-png` } ).then(
			( { files } ) => setLossyPng( files ),
			() => setLossyPng( null )
		);
	}, [] );
	const count = scope === 'selected' ? selected.length : supported;

	const options = [
		{
			value: 'all',
			label: sprintf(
				/* translators: %d: number of images. */
				_n(
					'All supported images (%d)',
					'All supported images (%d)',
					supported,
					'open-image-optimizer'
				),
				supported
			),
		},
	];
	if ( selected.length ) {
		options.unshift( {
			value: 'selected',
			label: sprintf(
				/* translators: %d: number of images. */
				_n(
					'The %d image selected in the Media Library',
					'The %d images selected in the Media Library',
					selected.length,
					'open-image-optimizer'
				),
				selected.length
			),
		} );
	}

	const start = () =>
		perform( 'start', async () => {
			await apiFetch( {
				path: `${ BASE }/bulk`,
				method: 'POST',
				data: {
					scope,
					ids: scope === 'selected' ? selected : [],
					regenerate,
					pngLossy,
				},
			} );
			speak( __( 'Bulk optimization started.', 'open-image-optimizer' ) );
			wake();
		} );

	return (
		<section
			className="open-optimizer-bulk__panel"
			aria-labelledby="open-optimizer-bulk-start"
		>
			<h2 id="open-optimizer-bulk-start">
				{ __( 'Bulk image operations', 'open-image-optimizer' ) }
			</h2>
			<p>
				{ __(
					'Optimize images already in your Media Library. Your browser does the work after anything else in your queue, on any admin page you keep open in it. You can leave this page; the run continues the next time you open an admin page, and you can pause or cancel it at any time.',
					'open-image-optimizer'
				) }
			</p>
			{ ! confirmed && (
				// A standing remark, not news: shown, not announced.
				<Notice
					status="warning"
					isDismissible={ false }
					spokenMessage=""
				>
					{ __(
						'Confirm the plugin’s settings before a bulk run, so your images are optimized the way you want.',
						'open-image-optimizer'
					) }{ ' ' }
					<a href={ settingsUrl }>
						{ __( 'Review settings', 'open-image-optimizer' ) }
					</a>
				</Notice>
			) }
			{ confirmed && (
				<>
					{ options.length > 1 ? (
						<RadioControl
							label={ __( 'Images', 'open-image-optimizer' ) }
							selected={ scope }
							options={ options }
							onChange={ setScope }
						/>
					) : (
						// Without a selection there is nothing to choose.
						<p>{ wholeLibrary( supported ) }</p>
					) }
					{ quality && (
						// The run uses the site's settings; they are set in one place.
						<p className="open-optimizer-bulk__settings">
							{ settingsText( quality, webpVersions ) }{ ' ' }
							<a href={ settingsUrl }>
								{ __(
									'Change settings',
									'open-image-optimizer'
								) }
							</a>
						</p>
					) }
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'Generate missing image sizes first',
							'open-image-optimizer'
						) }
						help={ __(
							'Creates the image sizes your theme and plugins register that an image doesn’t have yet (for example after switching themes or adding a thumbnail size), then optimizes them too. This writes new files and uses server time.',
							'open-image-optimizer'
						) }
						checked={ regenerate }
						onChange={ setRegenerate }
					/>
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'Use lossy PNG compression',
							'open-image-optimizer'
						) }
						help={
							pngLossy
								? undefined
								: lossyPngText(
										lossyPng,
										scope === 'selected' ? selected : null
									)
						}
						checked={ pngLossy }
						onChange={ setPngLossy }
					/>
					<p className="description">
						{ __(
							'Images already optimized with the current settings are left alone. Images optimized with other settings are optimized again from their originals, so they’re never compressed twice.',
							'open-image-optimizer'
						) }
						{ webpVersions &&
							' ' +
								__(
									'Images left alone still get the WebP versions they are missing, made from their originals when kept.',
									'open-image-optimizer'
								) }
					</p>
					{ ! keepOriginals && (
						// A standing remark, not news: shown, not announced.
						<Notice
							status="info"
							isDismissible={ false }
							spokenMessage=""
						>
							{ __(
								'“Keep originals” is off (Settings › Image Optimizer), so this run keeps none. Images it optimizes for the first time can’t be restored, and optimized images without an original are skipped, since they can only be optimized once.',
								'open-image-optimizer'
							) }
						</Notice>
					) }
					{ slowEngine( window.navigator.userAgent ) && (
						<Notice
							status="warning"
							isDismissible={ false }
							spokenMessage=""
						>
							{ __(
								'This browser optimizes images much more slowly than Chrome, Edge or Firefox on a computer (Safari and every browser on iPhone and iPad use the same engine). A bulk run here can take many times longer. You can start it from one of those browsers instead.',
								'open-image-optimizer'
							) }
						</Notice>
					) }
					<div className="open-optimizer-bulk__actions">
						<Button
							variant="primary"
							onClick={ start }
							disabled={ busy !== null || count === 0 }
							isBusy={ busy === 'start' }
						>
							{ __( 'Start', 'open-image-optimizer' ) }
						</Button>
					</div>
				</>
			) }
		</section>
	);
}

/**
 * What is said when a run ends: its result, as the page's counts show it.
 *
 * @param {Object} run Run summary.
 * @return {string} Message.
 */
function endMessage( run ) {
	const images = run.images.done + run.images.skipped + run.images.failed;
	const saved = formatBytes( run.bytesSaved );
	const versions = run.versionsMade
		? ' ' +
			sprintf(
				/* translators: %d: number of WebP versions. */
				_n(
					'%d WebP version made.',
					'%d WebP versions made.',
					run.versionsMade,
					'open-image-optimizer'
				),
				run.versionsMade
			)
		: '';
	return (
		( run.status === 'done'
			? sprintf(
					/* translators: 1: number of images, 2: bytes saved, e.g. "1.2 MB". */
					_n(
						'Bulk optimization finished: %1$d image, %2$s saved.',
						'Bulk optimization finished: %1$d images, %2$s saved.',
						images,
						'open-image-optimizer'
					),
					images,
					saved
				)
			: sprintf(
					/* translators: 1: number of images, 2: bytes saved, e.g. "1.2 MB". */
					_n(
						'Bulk optimization cancelled after %1$d image, %2$s saved.',
						'Bulk optimization cancelled after %1$d images, %2$s saved.',
						images,
						'open-image-optimizer'
					),
					images,
					saved
				) ) + versions
	);
}

/**
 * Images finished in a run.
 *
 * @param {Object} run Run summary.
 * @return {number} Optimized, skipped, failed or cancelled.
 */
const finishedImages = ( run ) =>
	run.images.done +
	run.images.skipped +
	run.images.failed +
	run.images.cancelled;

/**
 * The run's numbers.
 *
 * @param {Object} props
 * @param {Object} props.run Run summary.
 */
function Counts( { run } ) {
	const rows = [
		[
			__( 'Images', 'open-image-optimizer' ),
			sprintf(
				/* translators: 1: images finished, 2: all images, 3: images optimized, 4: images skipped, 5: images failed. */
				__(
					'%1$d of %2$d (%3$d optimized, %4$d skipped, %5$d failed)',
					'open-image-optimizer'
				),
				finishedImages( run ),
				run.total,
				run.images.done,
				run.images.skipped,
				run.images.failed
			),
		],
		[
			__( 'Files', 'open-image-optimizer' ),
			sprintf(
				/* translators: 1: optimized, 2: skipped, 3: failed. */
				__(
					'%1$d optimized, %2$d skipped, %3$d failed',
					'open-image-optimizer'
				),
				run.files.done,
				run.files.skipped,
				run.files.failed
			),
		],
		[
			// The image files only: the WebP versions have their own row.
			__( 'Saved on the files', 'open-image-optimizer' ),
			run.sourceBytes
				? sprintf(
						/* translators: 1: a size, e.g. "46.5 MB", 2: the percentage saved. */
						__( '%1$s (−%2$s)', 'open-image-optimizer' ),
						formatBytes( run.bytesSaved ),
						formatPercent( run.bytesSaved, run.sourceBytes )
					)
				: formatBytes( run.bytesSaved ),
		],
	];
	if ( run.versionsMade ) {
		rows.push( [
			__( 'WebP versions', 'open-image-optimizer' ),
			run.versionsSaved
				? sprintf(
						/* translators: 1: number of WebP versions, 2: bytes, e.g. "18 MB". */
						_n(
							'%1$d made, %2$s smaller than the file it stands in for',
							'%1$d made, %2$s smaller than the files they stand in for',
							run.versionsMade,
							'open-image-optimizer'
						),
						run.versionsMade,
						formatBytes( run.versionsSaved )
					)
				: sprintf(
						/* translators: %d: number of WebP versions. */
						_n(
							'%d made',
							'%d made',
							run.versionsMade,
							'open-image-optimizer'
						),
						run.versionsMade
					),
		] );
	}
	return (
		<dl className="open-optimizer-bulk__counts">
			{ rows.map( ( [ term, value ] ) => (
				<div key={ term }>
					<dt>{ term }</dt>
					<dd>{ value }</dd>
				</div>
			) ) }
		</dl>
	);
}

/**
 * A run in progress.
 *
 * @param {Object}                                                        props
 * @param {Object}                                                        props.run      Run summary.
 * @param {?Object}                                                       props.runner   This browser's runner state.
 * @param {?string}                                                       props.busy
 * @param {(name: string, request: () => Promise<void>) => Promise<void>} props.perform
 * @param {string}                                                        props.queueUrl
 * @param {Object}                                                        props.heading  Ref for the heading, focused after actions.
 */
function RunProgress( { run, runner, busy, perform, queueUrl, heading } ) {
	const [ confirmCancel, setConfirmCancel ] = useState( false );
	const focus = useConfirmFocus( confirmCancel );
	const question = useId();
	const act = ( action ) =>
		perform( action, async () => {
			setConfirmCancel( false );
			await apiFetch( {
				path: `${ BASE }/bulk/${ run.id }/${ action }`,
				method: 'POST',
			} );
			// A cancel is announced with its result once the run has ended.
			const done = {
				pause: __(
					'Bulk optimization paused.',
					'open-image-optimizer'
				),
				resume: __(
					'Bulk optimization resumed.',
					'open-image-optimizer'
				),
				takeover: __(
					'Bulk optimization taken over. This browser will run it.',
					'open-image-optimizer'
				),
			};
			if ( done[ action ] ) {
				speak( done[ action ] );
			}
			if ( action === 'resume' || action === 'takeover' ) {
				wake();
			}
		} );
	const button = ( action, label, variant = 'secondary' ) => (
		<Button
			variant={ variant }
			onClick={ () => act( action ) }
			disabled={ busy !== null }
			isBusy={ busy === action }
		>
			{ label }
		</Button>
	);

	return (
		<section
			className="open-optimizer-bulk__panel"
			aria-labelledby="open-optimizer-bulk-run"
		>
			<h2 id="open-optimizer-bulk-run" ref={ heading } tabIndex={ -1 }>
				{ run.status === 'paused'
					? __( 'Bulk optimization paused', 'open-image-optimizer' )
					: __(
							'Bulk optimization in progress',
							'open-image-optimizer'
						) }
			</h2>
			<progress
				className="open-optimizer-bulk__progress"
				max={ run.total }
				value={ finishedImages( run ) }
				aria-label={ __( 'Images finished', 'open-image-optimizer' ) }
			/>
			<Counts run={ run } />
			{ ! run.mine && (
				<p>
					{ sprintf(
						/* translators: %s: user name. */
						__(
							'Running in %s’s browser.',
							'open-image-optimizer'
						),
						run.ownerName
					) }
				</p>
			) }
			{ run.mine && runner && (
				// The run's own Files and Saved are above.
				<Stats runner={ runner } totals={ false } />
			) }
			{ run.mine && (
				<p className="description">
					{ __(
						'Keep an admin page open in this browser to make progress. You can leave this page.',
						'open-image-optimizer'
					) }
				</p>
			) }
			{ confirmCancel ? (
				<div
					className="open-optimizer-bulk__actions"
					role="group"
					aria-label={ __(
						'Confirm cancelling',
						'open-image-optimizer'
					) }
					aria-describedby={ question }
				>
					<p id={ question }>
						{ __(
							'Cancel the bulk optimization? Files already optimized stay optimized.',
							'open-image-optimizer'
						) }
					</p>
					{ button(
						'cancel',
						__( 'Cancel optimization', 'open-image-optimizer' ),
						'primary'
					) }
					<Button
						ref={ focus.safe }
						variant="tertiary"
						onClick={ () => setConfirmCancel( false ) }
					>
						{ __( 'Keep going', 'open-image-optimizer' ) }
					</Button>
				</div>
			) : (
				<div className="open-optimizer-bulk__actions">
					{ run.can.pause &&
						button(
							'pause',
							__( 'Pause', 'open-image-optimizer' )
						) }
					{ run.can.resume &&
						button(
							'resume',
							__( 'Resume', 'open-image-optimizer' ),
							'primary'
						) }
					{ run.can.takeOver &&
						button(
							'takeover',
							__( 'Take over', 'open-image-optimizer' )
						) }
					{ run.can.cancel && (
						<Button
							ref={ focus.trigger }
							variant="tertiary"
							onClick={ () => setConfirmCancel( true ) }
							disabled={ busy !== null }
						>
							{ __( 'Cancel…', 'open-image-optimizer' ) }
						</Button>
					) }
					<a href={ queueUrl }>
						{ __( 'Open the queue', 'open-image-optimizer' ) }
					</a>
				</div>
			) }
		</section>
	);
}

/**
 * The most recent finished run.
 *
 * @param {Object} props
 * @param {Object} props.run     Run summary.
 * @param {string} props.logsUrl The Logs page.
 * @param {Object} props.heading Ref for the heading, focused after actions.
 */
function LastRun( { run, logsUrl, heading } ) {
	const when = run.finishedAt
		? new Date( run.finishedAt ).toLocaleString( undefined, {
				dateStyle: 'medium',
				timeStyle: 'short',
			} )
		: '';
	return (
		<section
			className="open-optimizer-bulk__panel"
			aria-labelledby="open-optimizer-bulk-last"
		>
			<h2 id="open-optimizer-bulk-last" ref={ heading } tabIndex={ -1 }>
				{ __( 'Last bulk optimization', 'open-image-optimizer' ) }
			</h2>
			<p>
				{ run.status === 'done'
					? sprintf(
							/* translators: %s: date and time. */
							__( 'Finished %s.', 'open-image-optimizer' ),
							when
						)
					: sprintf(
							/* translators: %s: date and time. */
							__( 'Cancelled %s.', 'open-image-optimizer' ),
							when
						) }
			</p>
			<Counts run={ run } />
			<p>
				<a href={ `${ logsUrl }&run=${ run.id }` }>
					{ __( 'View its log', 'open-image-optimizer' ) }
				</a>
			</p>
		</section>
	);
}
