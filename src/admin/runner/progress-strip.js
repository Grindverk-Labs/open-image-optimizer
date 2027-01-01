/**
 * Progress of the user's queue on the Media pages: a notice under the
 * heading, with one line for the images being optimized (new uploads and
 * manual jobs) and one for the user's bulk run.
 *
 * It appears for two or more images, or any upload, so a single Optimize
 * click doesn't move the list under the pointer; for the same reason a
 * finished batch stays until it is dismissed.
 */
import {
	useEffect,
	useMemo,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { formatBytes } from '../common/format';
import {
	batchFraction,
	batchLeft,
	bulkFraction,
	nextShown,
	withUploads,
} from './progress';

/**
 * @param {Object}      props
 * @param {Object}      props.store  Shared { runner, summary, progress, uploading }.
 * @param {Object}      props.config Runner config.
 * @param {HTMLElement} props.node   The notice, hidden with nothing to show.
 */
export default function ProgressStrip( { store, config, node } ) {
	const { runner, progress, uploading } = useSyncExternalStore(
		store.subscribe,
		store.get
	);
	// Files still uploading count as images to come, so the notice doesn't
	// call the batch finished between two uploads.
	const batch = useMemo(
		() => withUploads( progress?.batch, uploading ),
		[ progress, uploading ]
	);
	const run = progress?.bulk;
	const [ shown, setShown ] = useState( null );

	useEffect( () => {
		setShown( ( was ) => nextShown( was, batch, uploading ) );
	}, [ batch, uploading ] );

	const visible = !! shown || !! run;
	useEffect( () => {
		node.hidden = ! visible;
	}, [ node, visible ] );
	if ( ! visible ) {
		return null;
	}

	const left = batchLeft( shown );
	const paused = left && shown.paused >= shown.total - shown.finished;
	const names = [
		...new Map(
			( runner?.inFlight ?? [] )
				.filter( ( item ) => item.name )
				.map( ( item ) => [ item.attachmentId, item.name ] )
		).values(),
	];

	let detail = '';
	if ( names.length > 1 ) {
		detail = sprintf(
			/* translators: 1: file name, 2: number of other images. */
			_n(
				'Working on %1$s and %2$d more',
				'Working on %1$s and %2$d more',
				names.length - 1,
				'open-image-optimizer'
			),
			names[ 0 ],
			names.length - 1
		);
	} else if ( names.length ) {
		detail = sprintf(
			/* translators: %s: file name. */
			__( 'Working on %s', 'open-image-optimizer' ),
			names[ 0 ]
		);
	}

	return (
		<>
			{ shown && left && (
				<Line
					title={
						paused
							? __(
									'Optimization paused',
									'open-image-optimizer'
								)
							: __( 'Optimizing images', 'open-image-optimizer' )
					}
					label={ __( 'Images optimized', 'open-image-optimizer' ) }
					count={ countOf( shown.finished, shown.total ) }
					fraction={ batchFraction( shown ) }
					busy={ ! paused }
					note={
						shown.bytesSaved > 0 &&
						sprintf(
							/* translators: %s: bytes saved, e.g. "1.2 MB". */
							__( '%s saved so far', 'open-image-optimizer' ),
							formatBytes( shown.bytesSaved )
						)
					}
				/>
			) }
			{ shown && ! left && (
				<p className="open-optimizer-progress__done">
					{ sprintf(
						/* translators: 1: number of images, 2: bytes saved, e.g. "1.2 MB". */
						_n(
							'Optimization finished: %1$d image, %2$s saved.',
							'Optimization finished: %1$d images, %2$s saved.',
							shown.total,
							'open-image-optimizer'
						),
						shown.total,
						formatBytes( shown.bytesSaved )
					) }
				</p>
			) }
			{ run && (
				<Line
					title={
						run.status === 'paused'
							? __(
									'Bulk optimization paused',
									'open-image-optimizer'
								)
							: __( 'Bulk optimization', 'open-image-optimizer' )
					}
					label={ __(
						'Images of the bulk run optimized',
						'open-image-optimizer'
					) }
					count={ countOf( run.finished, run.total ) }
					fraction={ bulkFraction( run ) }
					busy={ run.status === 'running' && ! left }
				/>
			) }
			{ ( detail || config.queueUrl ) && ( left || run ) && (
				<p className="open-optimizer-progress__detail">
					{ detail }
					{ detail && config.queueUrl && ' ' }
					{ config.queueUrl && (
						<a href={ config.queueUrl }>
							{ __( 'Open the queue', 'open-image-optimizer' ) }
						</a>
					) }
				</p>
			) }
			{ shown && ! left && (
				<button
					type="button"
					className="notice-dismiss"
					onClick={ () => setShown( null ) }
				>
					<span className="screen-reader-text">
						{ __( 'Dismiss this notice.', 'open-image-optimizer' ) }
					</span>
				</button>
			) }
		</>
	);
}

/**
 * "7 of 20 images".
 *
 * @param {number} finished
 * @param {number} total
 * @return {string} Count.
 */
const countOf = ( finished, total ) =>
	sprintf(
		/* translators: 1: images finished, 2: images in all. */
		_n(
			'%1$d of %2$d image',
			'%1$d of %2$d images',
			total,
			'open-image-optimizer'
		),
		finished,
		total
	);

/**
 * One meter with its title and count.
 *
 * @param {Object}       props
 * @param {string}       props.title    What is in progress.
 * @param {string}       props.label    Accessible name of the meter.
 * @param {string}       props.count    "7 of 20 images".
 * @param {number}       props.fraction 0 to 1.
 * @param {boolean}      props.busy     Show the spinner.
 * @param {string|false} [props.note]   More, after the count.
 */
function Line( { title, label, count, fraction, busy, note } ) {
	return (
		<div className="open-optimizer-progress__line">
			<p>
				{ busy && <span className="spinner is-active" /> }
				<strong>{ title }</strong> { count }
				{ note && (
					<span className="open-optimizer-progress__note">
						{ note }
					</span>
				) }
			</p>
			<progress
				aria-label={ label }
				max="100"
				value={ Math.round( fraction * 100 ) }
			/>
		</div>
	);
}
