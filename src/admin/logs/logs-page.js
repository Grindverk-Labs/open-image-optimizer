/**
 * The log screen: one record per image per job, newest first, expandable to
 * its files. Users who may view all logs see everyone's records and can
 * filter by user; managers can delete all records.
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, SelectControl, Spinner } from '@wordpress/components';
import {
	Fragment,
	useCallback,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import { API_BASE } from '../../runner/api';
import useConfirmFocus from '../common/confirm-focus';
import { formatBytes, formatPercent } from '../common/format';
import Pager from '../common/pager';
import { versionReasonText, versionSize, reasonText } from '../media/messages';

const BASE = API_BASE;

const OUTCOMES = {
	optimized: __( 'Optimized', 'open-image-optimizer' ),
	skipped: __( 'Skipped', 'open-image-optimizer' ),
	failed: __( 'Failed', 'open-image-optimizer' ),
	cancelled: __( 'Cancelled', 'open-image-optimizer' ),
};

const FILE_STATUSES = {
	done: __( 'Optimized', 'open-image-optimizer' ),
	skipped: __( 'Skipped', 'open-image-optimizer' ),
	failed: __( 'Failed', 'open-image-optimizer' ),
	cancelled: __( 'Cancelled', 'open-image-optimizer' ),
};

/**
 * @param {number} ms Milliseconds.
 * @return {string} Seconds, or milliseconds under one second.
 */
const duration = ( ms ) =>
	ms < 1000
		? sprintf(
				/* translators: %d: milliseconds. */
				__( '%d ms', 'open-image-optimizer' ),
				ms
			)
		: sprintf(
				/* translators: %s: seconds. */
				__( '%s s', 'open-image-optimizer' ),
				( ms / 1000 ).toFixed( 1 )
			);

/**
 * @param {Object} row Log record.
 * @return {string} The outcome, with "Partly optimized" for partial results.
 */
const outcomeText = ( row ) =>
	row.outcome === 'optimized' && row.reason === 'partial'
		? __( 'Partly optimized', 'open-image-optimizer' )
		: ( OUTCOMES[ row.outcome ] ?? row.outcome );

/**
 * @param {Object} props
 * @param {Object} props.config { canViewAll, canManage, users, filters: { attachment, run }, perPage }.
 */
export default function LogsPage( { config } ) {
	const [ filters, setFilters ] = useState( {
		outcome: '',
		user: 0,
		attachment: config.filters.attachment,
		run: config.filters.run,
	} );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ open, setOpen ] = useState( [] );
	const [ confirming, setConfirming ] = useState( false );
	const focus = useConfirmFocus( confirming );
	const [ busy, setBusy ] = useState( false );

	const latest = useRef( 0 );

	// Only the newest request's answer (or error) is shown: an older one
	// may finish later and would show other filters or another page.
	const load = useCallback( async () => {
		const request = ++latest.current;
		const query = new URLSearchParams( {
			page: String( page ),
			per_page: String( config.perPage ?? 50 ),
		} );
		for ( const [ key, value ] of Object.entries( filters ) ) {
			if ( value ) {
				query.set( key, String( value ) );
			}
		}
		try {
			const fresh = await apiFetch( {
				path: `${ BASE }/logs?${ query }`,
			} );
			if ( request === latest.current ) {
				setData( fresh );
				setError( null );
			}
		} catch ( e ) {
			if ( request === latest.current ) {
				setError( e.message );
			}
		}
	}, [ filters, page, config.perPage ] );

	useEffect( () => {
		load();
	}, [ load ] );

	/**
	 * Changes a filter and goes back to the first page.
	 *
	 * @param {Object} change Filters to set.
	 */
	const filter = ( change ) => {
		setFilters( ( current ) => ( { ...current, ...change } ) );
		setPage( 1 );
		setOpen( [] );
	};

	const toggle = ( id ) =>
		setOpen( ( current ) =>
			current.includes( id )
				? current.filter( ( other ) => other !== id )
				: [ ...current, id ]
		);

	const deleteAll = async () => {
		setBusy( true );
		setError( null );
		try {
			const { deleted } = await apiFetch( {
				path: `${ BASE }/logs`,
				method: 'DELETE',
			} );
			setConfirming( false );
			speak(
				sprintf(
					/* translators: %d: number of log records. */
					_n(
						'%d log record deleted.',
						'%d log records deleted.',
						deleted,
						'open-image-optimizer'
					),
					deleted
				)
			);
			setPage( 1 );
			await load();
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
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

	const narrowed = filters.attachment || filters.run;
	const filtered = narrowed || filters.outcome || filters.user;
	return (
		<div className="open-optimizer-logs">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="open-optimizer-logs__filters">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Outcome', 'open-image-optimizer' ) }
					value={ filters.outcome }
					options={ [
						{
							label: __( 'All', 'open-image-optimizer' ),
							value: '',
						},
						...Object.entries( OUTCOMES ).map(
							( [ value, label ] ) => ( { label, value } )
						),
					] }
					onChange={ ( outcome ) => filter( { outcome } ) }
				/>
				{ config.canViewAll && (
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'User', 'open-image-optimizer' ) }
						value={ String( filters.user ) }
						options={ [
							{
								label: __(
									'All users',
									'open-image-optimizer'
								),
								value: '0',
							},
							...config.users.map( ( user ) => ( {
								label: user.name,
								value: String( user.id ),
							} ) ),
						] }
						onChange={ ( user ) =>
							filter( { user: Number( user ) } )
						}
					/>
				) }
			</div>
			{ narrowed ? (
				<p className="open-optimizer-logs__narrowed">
					{ filters.run
						? sprintf(
								/* translators: %d: bulk run ID. */
								__(
									'Showing records of bulk optimization #%d.',
									'open-image-optimizer'
								),
								filters.run
							)
						: __(
								'Showing records of one image.',
								'open-image-optimizer'
							) }{ ' ' }
					<Button
						variant="link"
						onClick={ () => filter( { attachment: 0, run: 0 } ) }
					>
						{ __( 'Show all records', 'open-image-optimizer' ) }
					</Button>
				</p>
			) : null }
			<p
				ref={ focus.fallback }
				tabIndex={ -1 }
				className="open-optimizer-logs__total"
				aria-live="polite"
			>
				{ sprintf(
					/* translators: %d: number of log records. */
					_n(
						'%d record',
						'%d records',
						data.total,
						'open-image-optimizer'
					),
					data.total
				) }
			</p>
			{ data.rows.length ? (
				<LogTable rows={ data.rows } open={ open } toggle={ toggle } />
			) : (
				<p>{ __( 'No log records.', 'open-image-optimizer' ) }</p>
			) }
			{ data.pages > 1 && (
				<Pager
					className="open-optimizer-logs__pager"
					label={ __( 'Log pages', 'open-image-optimizer' ) }
					page={ page }
					pages={ data.pages }
					onChange={ ( next ) => {
						setPage( next );
						setOpen( [] );
					} }
				/>
			) }
			{ config.canManage && ! filtered && data.total > 0 && (
				<DeleteAll
					total={ data.total }
					confirming={ confirming }
					busy={ busy }
					focus={ focus }
					onAsk={ () => setConfirming( true ) }
					onKeep={ () => setConfirming( false ) }
					onDelete={ deleteAll }
				/>
			) }
		</div>
	);
}

/**
 * The records, each with a button that shows its files below it.
 *
 * @param {Object}               props
 * @param {Object[]}             props.rows
 * @param {number[]}             props.open   IDs of expanded records.
 * @param {(id: number) => void} props.toggle
 */
function LogTable( { rows, open, toggle } ) {
	return (
		<table className="wp-list-table widefat striped open-optimizer-logs__table">
			<caption className="screen-reader-text">
				{ __( 'Optimization log records', 'open-image-optimizer' ) }
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{ __( 'Date', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Image', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'User', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Outcome', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Saved', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Settings', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Time', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Files', 'open-image-optimizer' ) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ rows.map( ( row ) => {
					const expanded = open.includes( row.id );
					const filesId = `open-optimizer-log-files-${ row.id }`;
					return (
						<Fragment key={ row.id }>
							<tr>
								<td>
									<time dateTime={ row.createdAt }>
										{ row.date }
									</time>
								</td>
								<td>
									<ImageCell attachment={ row.attachment } />
								</td>
								<td>
									<UserCell row={ row } />
								</td>
								<td>
									{ outcomeText( row ) }
									{ row.reason &&
										row.reason !== 'partial' && (
											<>
												<br />
												<span className="open-optimizer-logs__reason">
													{ reasonText( row.reason ) }
												</span>
											</>
										) }
								</td>
								<td>
									<Saved
										before={ row.sourceBytes }
										after={ row.optimizedBytes }
									/>
								</td>
								<td>
									<SettingsCell settings={ row.settings } />
								</td>
								<td>{ duration( row.elapsedMs ) }</td>
								<td>
									{ row.files.length > 0 && (
										<Button
											variant="secondary"
											size="compact"
											aria-expanded={ expanded }
											aria-controls={ filesId }
											onClick={ () => toggle( row.id ) }
										>
											{ expanded
												? sprintf(
														/* translators: %d: number of files. */
														_n(
															'Hide %d file',
															'Hide %d files',
															row.files.length,
															'open-image-optimizer'
														),
														row.files.length
													)
												: sprintf(
														/* translators: %d: number of files. */
														_n(
															'Show %d file',
															'Show %d files',
															row.files.length,
															'open-image-optimizer'
														),
														row.files.length
													) }
										</Button>
									) }
								</td>
							</tr>
							{ expanded && (
								<tr
									id={ filesId }
									className="open-optimizer-logs__files-row"
								>
									<td colSpan="8">
										<FileTable files={ row.files } />
									</td>
								</tr>
							) }
						</Fragment>
					);
				} ) }
			</tbody>
		</table>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.attachment { id, exists, title, editUrl, thumb, file }.
 */
function ImageCell( { attachment } ) {
	if ( ! attachment.exists ) {
		return attachment.file
			? sprintf(
					/* translators: %s: file name. */
					__( '%s (deleted)', 'open-image-optimizer' ),
					attachment.file
				)
			: sprintf(
					/* translators: %d: attachment ID. */
					__( 'Image #%d (deleted)', 'open-image-optimizer' ),
					attachment.id
				);
	}
	return (
		<span className="open-optimizer-logs__image">
			{ attachment.thumb && (
				<img src={ attachment.thumb } alt="" width="40" height="40" />
			) }
			<a href={ attachment.editUrl }>
				{ attachment.title ||
					__( '(no title)', 'open-image-optimizer' ) }
			</a>
		</span>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.row Log record.
 */
function UserCell( { row } ) {
	const name =
		row.user.name ||
		( row.user.id
			? __( 'Deleted user', 'open-image-optimizer' )
			: __( 'Any administrator', 'open-image-optimizer' ) );
	return (
		<>
			{ name }
			{ row.takenOverFrom && (
				<>
					<br />
					<span className="open-optimizer-logs__reason">
						{ sprintf(
							/* translators: %s: user display name. */
							__( 'taken over from %s', 'open-image-optimizer' ),
							row.takenOverFrom.name ||
								__( 'a deleted user', 'open-image-optimizer' )
						) }
					</span>
				</>
			) }
		</>
	);
}

/**
 * @param {Object} props
 * @param {number} props.before Source bytes.
 * @param {number} props.after  Optimized bytes.
 */
function Saved( { before, after } ) {
	if ( ! before ) {
		return '';
	}
	return sprintf(
		/* translators: 1: bytes saved, 2: percent saved. */
		__( '%1$s (%2$s)', 'open-image-optimizer' ),
		formatBytes( before - after ),
		formatPercent( before - after, before )
	);
}

/**
 * @param {Object} props
 * @param {Object} props.settings { jpeg, webp, pngLossy, versions }.
 */
function SettingsCell( { settings } ) {
	const parts = [];
	if ( settings.jpeg ) {
		parts.push(
			/* translators: %d: quality from 1 to 100. */
			sprintf( __( 'JPEG %d', 'open-image-optimizer' ), settings.jpeg )
		);
	}
	if ( settings.webp ) {
		parts.push(
			/* translators: %d: quality from 1 to 100. */
			sprintf( __( 'WebP %d', 'open-image-optimizer' ), settings.webp )
		);
	}
	parts.push(
		settings.pngLossy
			? __( 'PNG lossy', 'open-image-optimizer' )
			: __( 'PNG lossless', 'open-image-optimizer' )
	);
	if ( settings.versions?.includes( 'webp' ) ) {
		parts.push( __( 'WebP versions', 'open-image-optimizer' ) );
	}
	return parts.join( ', ' );
}

/**
 * One line per file of a record.
 *
 * @param {Object}   props
 * @param {Object[]} props.files
 */
function FileTable( { files } ) {
	// A column for the versions when any file has an outcome for one.
	const versions = files.some( ( file ) => file.versions?.webp );
	return (
		<table className="open-optimizer-logs__file-table">
			<caption className="screen-reader-text">
				{ __( 'Files', 'open-image-optimizer' ) }
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{ __( 'Size', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Result', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Before', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'After', 'open-image-optimizer' ) }
					</th>
					{ versions && (
						<th scope="col">
							{ __( 'WebP version', 'open-image-optimizer' ) }
						</th>
					) }
					<th scope="col">
						{ __( 'Time', 'open-image-optimizer' ) }
					</th>
					<th scope="col">
						{ __( 'Metadata', 'open-image-optimizer' ) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ files.map( ( file ) => (
					<tr key={ file.key }>
						<th scope="row">
							{ [
								'original-conflict',
								'original-kept',
								'version-record-failed',
							].includes( file.reason )
								? file.key
								: file.sizeNames.join( ', ' ) ||
									file.key.split( '/' ).pop() }
						</th>
						<td>
							{ FILE_STATUSES[ file.status ] ?? file.status }
							{ file.reason && (
								<>
									{ ': ' }
									{ reasonText(
										file.reason,
										file.sizeNames
									) }
								</>
							) }
							{ file.detail && (
								<>
									<br />
									<span className="open-optimizer-logs__reason">
										{ file.detail }
									</span>
								</>
							) }
						</td>
						<td>
							{ file.sourceBytes
								? formatBytes( file.sourceBytes )
								: '' }
						</td>
						<td>
							{ file.status === 'done'
								? formatBytes( file.optimizedBytes )
								: '' }
						</td>
						{ versions && (
							<td>
								<VersionCell
									version={ file.versions?.webp }
									base={ file.sourceBytes }
								/>
							</td>
						) }
						<td>
							{ file.elapsedMs ? duration( file.elapsedMs ) : '' }
						</td>
						<td>
							<MetadataCell metadata={ file.metadata } />
						</td>
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/**
 * A file's version in one format: its size and saving, or why there is none.
 *
 * @param {Object}           props
 * @param {Object|undefined} props.version { status, reason, detail, bytes, unretainable }.
 * @param {number}           props.base    The file's size before optimization.
 */
function VersionCell( { version, base } ) {
	if ( ! version ) {
		return '';
	}
	return (
		<>
			{ version.status === 'done'
				? versionSize( version.bytes, base )
				: sprintf(
						/* translators: 1: Skipped or Failed, 2: reason. */
						_x(
							'%1$s: %2$s',
							'WebP version status and reason',
							'open-image-optimizer'
						),
						FILE_STATUSES[ version.status ] ?? version.status,
						versionReasonText( version.reason )
					) }
			{ version.detail && (
				<>
					<br />
					<span className="open-optimizer-logs__reason">
						{ version.detail }
					</span>
				</>
			) }
			{ version.unretainable.length > 0 && (
				<>
					<br />
					<span className="open-optimizer-logs__reason">
						{ sprintf(
							/* translators: %s: list of metadata. */
							__( 'Could not keep: %s', 'open-image-optimizer' ),
							version.unretainable.join( ', ' )
						) }
					</span>
				</>
			) }
		</>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.metadata { kept, dropped, unretainable }.
 */
function MetadataCell( { metadata } ) {
	const lines = [
		[ __( 'Kept', 'open-image-optimizer' ), metadata.kept ],
		[ __( 'Removed', 'open-image-optimizer' ), metadata.dropped ],
		[
			__( 'Could not keep', 'open-image-optimizer' ),
			metadata.unretainable,
		],
	].filter( ( [ , values ] ) => values.length );
	return lines.map( ( [ label, values ] ) => (
		<div key={ label }>
			{ sprintf(
				/* translators: 1: Kept, Removed or Could not keep; 2: list of metadata. */
				_x(
					'%1$s: %2$s',
					'metadata status and list',
					'open-image-optimizer'
				),
				label,
				values.join( ', ' )
			) }
		</div>
	) );
}

/**
 * Deletes every record after a confirmation.
 *
 * @param {Object}     props
 * @param {number}     props.total
 * @param {boolean}    props.confirming
 * @param {boolean}    props.busy
 * @param {Object}     props.focus      Refs from useConfirmFocus().
 * @param {() => void} props.onAsk
 * @param {() => void} props.onKeep
 * @param {() => void} props.onDelete
 */
function DeleteAll( {
	total,
	confirming,
	busy,
	focus,
	onAsk,
	onKeep,
	onDelete,
} ) {
	const question = useId();
	if ( ! confirming ) {
		return (
			<p>
				<Button
					ref={ focus.trigger }
					variant="secondary"
					isDestructive
					onClick={ onAsk }
				>
					{ __( 'Delete all log records…', 'open-image-optimizer' ) }
				</Button>
			</p>
		);
	}
	return (
		<div
			className="open-optimizer-logs__confirm"
			role="group"
			aria-label={ __( 'Confirm deleting', 'open-image-optimizer' ) }
			aria-describedby={ question }
		>
			<p id={ question }>
				{ sprintf(
					/* translators: %d: number of log records. */
					_n(
						'Delete %d log record? This cannot be undone.',
						'Delete all %d log records? This cannot be undone.',
						total,
						'open-image-optimizer'
					),
					total
				) }
			</p>
			<Button
				variant="primary"
				isDestructive
				isBusy={ busy }
				disabled={ busy }
				onClick={ onDelete }
			>
				{ __( 'Delete records', 'open-image-optimizer' ) }
			</Button>
			<Button
				ref={ focus.safe }
				variant="tertiary"
				onClick={ onKeep }
				disabled={ busy }
			>
				{ __( 'Keep them', 'open-image-optimizer' ) }
			</Button>
		</div>
	);
}
