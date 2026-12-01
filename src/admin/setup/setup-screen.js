/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Flex,
	Notice,
	RadioControl,
	RangeControl,
	SelectControl,
	TextareaControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { FOCUSABLE_WHEN_DISABLED } from '../common/focusable';
import ChoiceRadios from './choice-radios';
import CopiesStatus from './copies-status';
import { presetOf, presets } from './deletion-presets';
import deletionSummary from './deletion-summary';
import FullSizeStatus from './full-size-status';
import OriginalsStatus from './originals-status';
import RestoreOriginals from './restore-originals';
import settingsPayload, { hasUnsavedEdits } from './settings-payload';

/**
 * The data a deletion can remove, in the order shown.
 *
 * @return {Array<{name: string, label: string, help?: string}>} Choices.
 */
const dataChoices = () => [
	{
		name: 'settings',
		label: __( 'The settings', 'open-optimizer' ),
	},
	{
		name: 'logs',
		label: __( 'The optimization log', 'open-optimizer' ),
	},
	{
		name: 'queue',
		label: __( 'The queue and bulk run history', 'open-optimizer' ),
	},
	{
		name: 'records',
		label: __( 'The per-image optimization records', 'open-optimizer' ),
		help: __(
			'Each image records which of its files were optimized and how. A reinstalled plugin uses them so it does not compress those images again, and to put their originals back. Keep them if you may reinstall.',
			'open-optimizer'
		),
	},
];

/** Why putting the originals back can leave some, and when to do it now. */
const restoreCaveat = () =>
	__(
		"Files changed by another tool since they were optimized stay as they are, and an image that can't be put back keeps its original and its record, so a reinstall can put it back. On a large library, put them back now, so deleting the plugin does not run out of time.",
		'open-optimizer'
	);

/**
 * The plugin capabilities that can be mapped, in the order shown.
 *
 * @return {Array<{name: string, label: string, help: string}>} Capabilities.
 */
const accessRoles = () => [
	{
		name: 'manage',
		label: __( 'Manage the plugin', 'open-optimizer' ),
		help: __(
			"Change these settings, run Bulk Optimize, delete originals, and pause, cancel or take over anyone's jobs. Default manage_options (administrators). You can only choose a capability you have, so you don't lock yourself out.",
			'open-optimizer'
		),
	},
	{
		name: 'optimize',
		label: __( 'Optimize images', 'open-optimizer' ),
		help: __(
			"Optimize images they're allowed to edit, and restore their originals. Their uploads are optimized in their own browser; uploads by users without it wait for a manager's browser. They see their own log records. Default upload_files (authors, editors, administrators).",
			'open-optimizer'
		),
	},
	{
		name: 'view_all_logs',
		label: __( "See everyone's log records", 'open-optimizer' ),
		help: __(
			'Without it, users see only the records of their own jobs. Default manage_options (administrators).',
			'open-optimizer'
		),
	},
];

/**
 * A keep-list as text, one key per line.
 *
 * @param {string[]} keys Keys.
 * @return {string} Text.
 */
const toLines = ( keys ) => keys.join( '\n' );

/**
 * Keys from text; blank lines are dropped when saved.
 *
 * @param {string} text Text.
 * @return {string[]} Keys.
 */
const fromLines = ( text ) => text.split( '\n' ).map( ( key ) => key.trim() );

export default function SetupScreen( {
	initialSettings,
	defaults,
	capabilities,
	formatsBlocked,
	savedUrl,
	confirmedUrl,
} ) {
	const [ settings, setSettings ] = useState( initialSettings );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	// The Originals card loads these; the deletion card uses them.
	const [ originals, setOriginals ] = useState( {
		bytes: null,
		restorable: null,
	} );
	// The Modern formats card loads this; the deletion card names the copies.
	const [ copiesBytes, setCopiesBytes ] = useState( null );
	const confirmed = initialSettings.setup_complete;
	const errorRef = useRef( null );
	// Set when a save succeeded and the page reloads on purpose.
	const leaving = useRef( false );
	const unsaved = hasUnsavedEdits( settings, initialSettings );

	// Edits not saved yet: the browser asks before leaving the page.
	useEffect( () => {
		if ( ! unsaved ) {
			return;
		}
		const warn = ( event ) => {
			if ( ! leaving.current ) {
				event.preventDefault();
				event.returnValue = '';
			}
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ unsaved ] );

	// The button is at the bottom of a long page; bring the error into view.
	useEffect( () => {
		if ( error ) {
			errorRef.current?.focus( { preventScroll: true } );
			errorRef.current?.scrollIntoView( { block: 'center' } );
		}
	}, [ error ] );

	const set = ( path, value ) =>
		setSettings( ( current ) => {
			const next = structuredClone( current );
			const keys = path.split( '.' );
			const last = keys.pop();
			keys.reduce( ( node, key ) => node[ key ], next )[ last ] = value;
			return next;
		} );

	// Not stored: on load, the preset the saved choices match.
	const [ preset, setPreset ] = useState( () =>
		presetOf( initialSettings.uninstall )
	);

	/**
	 * Changes deletion choices, and says what deleting would then do (only
	 * choices are announced, not the size arriving).
	 *
	 * @param {Object} changes Choices, by name.
	 */
	const chooseUninstall = ( changes ) => {
		const next = { ...settings.uninstall, ...changes };
		set( 'uninstall', next );
		speak( deletionSummary( next, originals.bytes, copiesBytes ) );
	};

	/**
	 * Picks an outcome. A preset sets its choices; Custom keeps the current
	 * ones and shows them.
	 *
	 * @param {string} name keep, noTrace or custom.
	 */
	const choosePreset = ( name ) => {
		setPreset( name );
		if ( name !== 'custom' ) {
			chooseUninstall( presets()[ name ] );
		}
	};

	const restoreOriginals = (
		<RestoreOriginals
			restorable={ originals.restorable }
			onDone={ ( restorable ) =>
				setOriginals( ( current ) => ( { ...current, restorable } ) )
			}
		/>
	);

	const confirm = async ( event ) => {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			await apiFetch( {
				path: '/open-optimizer/v1/setup',
				method: 'POST',
				data: settingsPayload( settings ),
			} );
			// Reload like core's options.php: the page starts at the top,
			// with core's "Settings saved." notice or the first confirmation.
			leaving.current = true;
			window.location.assign( confirmed ? savedUrl : confirmedUrl );
		} catch ( e ) {
			setError(
				e.message ||
					__( 'Settings could not be saved.', 'open-optimizer' )
			);
			setSaving( false );
		}
	};

	// Before the first confirmation there is one at the top too: the same
	// action, under the same name.
	const submit = (
		<div>
			<Button
				variant="primary"
				type="submit"
				isBusy={ saving }
				disabled={ saving }
				__next40pxDefaultSize
			>
				{ confirmed
					? __( 'Save settings', 'open-optimizer' )
					: __( 'Confirm settings', 'open-optimizer' ) }
			</Button>
		</div>
	);

	return (
		<form onSubmit={ confirm } className="open-optimizer-setup">
			<Flex direction="column" gap={ 4 } style={ { maxWidth: '40rem' } }>
				{ ! confirmed && (
					<>
						<p>
							{ __(
								'Images are optimized in your browser using bundled codecs. Nothing is sent to outside services. The settings below are the recommended ones: review them, or confirm them now to start automatic optimization.',
								'open-optimizer'
							) }
						</p>
						{ submit }
					</>
				) }

				{ error && (
					<div ref={ errorRef } tabIndex={ -1 }>
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					</div>
				) }

				<Card>
					<CardHeader>
						<h2>{ __( 'Processing', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Optimize new uploads automatically',
								'open-optimizer'
							) }
							help={ __(
								'When an upload finishes, the image goes into the optimization queue of the person who uploaded it. Their browser optimizes it in the background on any admin page they have open, so they can keep working. If they leave wp-admin first, it continues the next time they open an admin page; until then the image is used as uploaded. Leave this on to optimize every new image without thinking about it. Turn it off if another plugin or service already optimizes uploads, or to optimize only the images you choose, from the Media Library or Bulk Optimize.',
								'open-optimizer'
							) }
							checked={ settings.automatic }
							onChange={ ( value ) => set( 'automatic', value ) }
						/>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Originals', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<p>
							{ __(
								'Before the plugin replaces an image file with a smaller one, it can keep the original file exactly as it was. Originals are stored on your server, outside the Media Library, and never appear on your site.',
								'open-optimizer'
							) }
						</p>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Keep originals', 'open-optimizer' ) }
							help={ __(
								"With originals, you can restore the images, and optimize an image again later with other settings, starting from the original instead of an already compressed file. Without them, images can't be restored and each one is optimized only once. Originals take as much disk space as the files they replace.",
								'open-optimizer'
							) }
							checked={ settings.keep_originals }
							onChange={ ( value ) =>
								set( 'keep_originals', value )
							}
						/>
						<OriginalsStatus onUsage={ setOriginals } />
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Quality', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
							<p>
								{ __(
									"Higher numbers keep more detail and make larger files. Lower numbers make smaller files with more visible compression. The defaults balance the two for photos on the web. An optimized file is only kept if it's smaller than the one it replaces.",
									'open-optimizer'
								) }
							</p>
							<RangeControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'JPEG quality', 'open-optimizer' ) }
								min={ 1 }
								max={ 100 }
								value={ settings.quality.jpeg }
								onChange={ ( value ) =>
									set( 'quality.jpeg', value ?? 82 )
								}
							/>
							<RangeControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'WebP quality', 'open-optimizer' ) }
								min={ 1 }
								max={ 100 }
								value={ settings.quality.webp }
								onChange={ ( value ) =>
									set( 'quality.webp', value ?? 80 )
								}
							/>
							<p className="description">
								{ __(
									'PNG images are always optimized losslessly for automatic uploads. Lossy PNG compression can be chosen for individual or bulk runs.',
									'open-optimizer'
								) }
							</p>
						</Flex>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Modern formats', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
							<p>
								{ __(
									"The plugin can also make a WebP copy of each JPEG and PNG file, with the WebP quality above, and send it to browsers instead when it's smaller. The JPEG or PNG file stays where it is, at the same address, so posts, links and other plugins keep working, and turning this off returns the site to them.",
									'open-optimizer'
								) }
							</p>
							{ formatsBlocked && (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ __(
										"Performance Lab's Modern Image Formats plugin is active. It makes its own WebP or AVIF files, so this plugin doesn't make or send WebP copies while it is active.",
										'open-optimizer'
									) }
								</Notice>
							) }
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Also create WebP copies',
									'open-optimizer'
								) }
								help={ __(
									'Images get their copies when they are optimized. A copy is kept only if it is smaller than the file it stands in for. Turning this off stops sending the copies; delete them below to free the space.',
									'open-optimizer'
								) }
								checked={ settings.formats.webp }
								onChange={ ( value ) =>
									set( 'formats.webp', value )
								}
							/>
							{ settings.formats.webp && (
								<RadioControl
									label={ __(
										'How browsers get the copies',
										'open-optimizer'
									) }
									selected={ settings.delivery }
									options={ [
										{
											value: 'picture',
											label: __(
												'A picture element, with the JPEG or PNG file for browsers without WebP (recommended)',
												'open-optimizer'
											),
										},
										{
											value: 'swap',
											label: __(
												'Image addresses replaced by the copies, without a fallback (for themes that break with picture elements)',
												'open-optimizer'
											),
										},
									] }
									onChange={ ( value ) =>
										set( 'delivery', value )
									}
								/>
							) }
							<CopiesStatus onUsage={ setCopiesBytes } />
						</Flex>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Large images', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
							<p>
								{ __(
									'WordPress scales down uploads wider or taller than a limit and shows the scaled image everywhere. It does this for JPEG and WebP images, and for PNG images from WordPress 6.8. The plugin only sets the limit; WordPress does the scaling, as always.',
									'open-optimizer'
								) }
							</p>
							<RadioControl
								label={ __(
									'Largest image WordPress keeps',
									'open-optimizer'
								) }
								selected={ settings.max_size.mode }
								options={ [
									{
										value: 'default',
										label: __(
											"WordPress's default (2,560 pixels, unless another plugin changes it)",
											'open-optimizer'
										),
									},
									{
										value: 'custom',
										label: __(
											'Another size',
											'open-optimizer'
										),
									},
									{
										value: 'off',
										label: __(
											"Don't scale large images",
											'open-optimizer'
										),
									},
								] }
								onChange={ ( value ) =>
									set( 'max_size.mode', value )
								}
							/>
							{ settings.max_size.mode === 'custom' && (
								<TextControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									type="number"
									min={ 1000 }
									max={ 10000 }
									step={ 100 }
									label={ __(
										'Largest width or height, in pixels (1,000 to 10,000)',
										'open-optimizer'
									) }
									value={ String( settings.max_size.px ) }
									onChange={ ( value ) =>
										set( 'max_size.px', Number( value ) )
									}
								/>
							) }
							{ settings.max_size.mode !== 'off' && (
								<ToggleControl
									__nextHasNoMarginBottom
									label={ __(
										'Delete the full-size upload',
										'open-optimizer'
									) }
									help={ __(
										"WordPress keeps each large upload at full size next to the scaled image, though it never shows it. Deleting it frees that space, and the plugin then doesn't optimize it either. This can't be undone: the full resolution is gone, sizes can never be made larger than the scaled image, and Restore can't bring it back. Applies to new uploads; for images already in the library, use the button below.",
										'open-optimizer'
									) }
									checked={
										! settings.max_size.keep_full_size
									}
									onChange={ ( value ) =>
										set(
											'max_size.keep_full_size',
											! value
										)
									}
								/>
							) }
							<FullSizeStatus />
						</Flex>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Metadata', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
							<p>
								{ __(
									'Image files carry information besides the picture: the camera and its settings, the date, often the GPS location where a photo was taken, copyright and credit lines, and color profiles that tell browsers how to show colors. Phones and cameras add most of it; editing apps and photo agencies add more. Removing it makes files smaller and keeps locations private. Some of it is worth keeping: rights information credits the creator, the orientation keeps photos upright, and color profiles keep colors accurate. The recommended setting keeps those and removes the rest.',
									'open-optimizer'
								) }
							</p>
							<RadioControl
								label={ __(
									'Embedded metadata',
									'open-optimizer'
								) }
								selected={ settings.metadata.mode }
								options={ [
									{
										label: __(
											'Keep rights, layout, and color information (recommended)',
											'open-optimizer'
										),
										value: 'whitelist',
									},
									{
										label: __(
											'Keep all metadata',
											'open-optimizer'
										),
										value: 'all',
									},
									{
										label: __(
											'Remove nonessential metadata',
											'open-optimizer'
										),
										value: 'strip',
									},
								] }
								onChange={ ( value ) =>
									set( 'metadata.mode', value )
								}
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Keep ICC color profiles',
									'open-optimizer'
								) }
								checked={ settings.metadata.keep_icc }
								onChange={ ( value ) =>
									set( 'metadata.keep_icc', value )
								}
							/>
							{ settings.metadata.mode === 'whitelist' && (
								<KeepList
									label={ __(
										'Embedded metadata to keep',
										'open-optimizer'
									) }
									help={ __(
										'One key per line, such as exif:Copyright, iptc:Credit or xmp:dc:rights.',
										'open-optimizer'
									) }
									keys={ settings.metadata.embedded }
									defaults={ defaults.embedded }
									onChange={ ( keys ) =>
										set( 'metadata.embedded', keys )
									}
								/>
							) }
							<KeepList
								label={ __(
									'Attachment metadata to keep',
									'open-optimizer'
								) }
								help={ __(
									"Keys of the WordPress attachment metadata, one per line, such as image_meta or a focal point plugin's key. They are put back if anything the plugin does changes or removes them. The keys for the files themselves (file, width, height, filesize, sizes, original_image) are always updated.",
									'open-optimizer'
								) }
								keys={ settings.metadata.attachment_meta }
								defaults={ defaults.attachment_meta }
								onChange={ ( keys ) =>
									set( 'metadata.attachment_meta', keys )
								}
							/>
						</Flex>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Logs', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
							<p>
								{ __(
									'Every optimization is recorded in Media › Optimization Log: what changed, how much was saved, and why an image was skipped or failed. Keep more records for longer to look back over months of work or to track down a problem; keep fewer on busy sites to save database space. Deleting records never changes an image.',
									'open-optimizer'
								) }
							</p>
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								type="number"
								min={ 100 }
								label={ __(
									'Keep at most this many log records',
									'open-optimizer'
								) }
								value={ String(
									settings.log_retention.max_records
								) }
								onChange={ ( value ) =>
									set(
										'log_retention.max_records',
										Number( value )
									)
								}
							/>
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								type="number"
								min={ 0 }
								label={ __(
									'Delete log records older than (days, 0 for no limit)',
									'open-optimizer'
								) }
								value={ String(
									settings.log_retention.max_days
								) }
								onChange={ ( value ) =>
									set(
										'log_retention.max_days',
										Number( value )
									)
								}
							/>
							<p className="description">
								{ __(
									'Once a day, records older than the age limit are deleted, then the oldest beyond the count limit. With an age of 0, only the count limit applies. At least 100 records are kept.',
									'open-optimizer'
								) }
							</p>
						</Flex>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Access', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
							<p className="description">
								{ __(
									'Each part of the plugin is open to users who have the WordPress capability chosen for it. The defaults suit most sites. Change them for custom roles, for example to let editors manage the plugin.',
									'open-optimizer'
								) }
							</p>
							{ accessRoles().map( ( role ) => (
								<SelectControl
									key={ role.name }
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ role.label }
									help={ role.help }
									value={ settings.capabilities[ role.name ] }
									options={ withCurrent(
										capabilities,
										settings.capabilities[ role.name ]
									) }
									onChange={ ( value ) =>
										set(
											`capabilities.${ role.name }`,
											value
										)
									}
								/>
							) ) }
						</Flex>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>
							{ __(
								'When the plugin is deleted',
								'open-optimizer'
							) }
						</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
							<p className="description">
								{ __(
									'Choose what deleting the plugin also does. Deactivating never removes anything. These choices apply to this site only.',
									'open-optimizer'
								) }
							</p>
							<ChoiceRadios
								name="open-optimizer-deletion"
								legend={ __(
									'What deleting the plugin does',
									'open-optimizer'
								) }
								hideLegend
								selected={ preset }
								onChange={ choosePreset }
								options={ [
									{
										value: 'keep',
										label: __(
											'Keep everything',
											'open-optimizer'
										),
										description: __(
											'Optimized images, their originals, the settings and the history stay. Reinstalling carries on where it left off.',
											'open-optimizer'
										),
									},
									{
										value: 'noTrace',
										label: __(
											'Leave no trace',
											'open-optimizer'
										),
										description: `${ __(
											'Puts the original images back, then removes everything the plugin added.',
											'open-optimizer'
										) } ${ restoreCaveat() }`,
										children:
											preset === 'noTrace' &&
											restoreOriginals,
									},
									{
										value: 'custom',
										label: __( 'Custom', 'open-optimizer' ),
										description: __(
											'Choose what happens to the images, and which data is removed.',
											'open-optimizer'
										),
										children: preset === 'custom' && (
											<Flex direction="column" gap={ 4 }>
												<ChoiceRadios
													name="open-optimizer-deletion-images"
													legend={ __(
														'Images',
														'open-optimizer'
													) }
													selected={
														settings.uninstall
															.images
													}
													onChange={ ( images ) =>
														chooseUninstall( {
															images,
														} )
													}
													options={ [
														{
															value: 'keep',
															label: __(
																'Leave them optimized and keep the originals',
																'open-optimizer'
															),
															description: __(
																'A reinstall carries on where it left off.',
																'open-optimizer'
															),
														},
														{
															value: 'delete',
															label: __(
																'Leave them optimized and delete the originals',
																'open-optimizer'
															),
															description: __(
																"Original images can't be put back afterwards.",
																'open-optimizer'
															),
														},
														{
															value: 'restore',
															label: __(
																'Put the original images back, then delete the originals',
																'open-optimizer'
															),
															description:
																restoreCaveat(),
															children:
																settings
																	.uninstall
																	.images ===
																	'restore' &&
																restoreOriginals,
														},
													] }
												/>
												<fieldset>
													<legend
														style={ {
															fontWeight: 600,
															marginBlockEnd:
																'0.5rem',
														} }
													>
														{ __(
															'Also remove',
															'open-optimizer'
														) }
													</legend>
													<Flex
														direction="column"
														gap={ 3 }
													>
														{ dataChoices().map(
															( choice ) => (
																<CheckboxControl
																	key={
																		choice.name
																	}
																	__nextHasNoMarginBottom
																	label={
																		choice.label
																	}
																	help={
																		choice.help
																	}
																	checked={
																		settings
																			.uninstall[
																			choice
																				.name
																		]
																	}
																	onChange={ (
																		value
																	) =>
																		chooseUninstall(
																			{
																				[ choice.name ]:
																					value,
																			}
																		)
																	}
																/>
															)
														) }
													</Flex>
												</fieldset>
											</Flex>
										),
									},
								] }
							/>
							<p>
								{ deletionSummary(
									settings.uninstall,
									originals.bytes,
									copiesBytes
								) }
							</p>
						</Flex>
					</CardBody>
				</Card>

				{ submit }
			</Flex>
		</form>
	);
}

/**
 * The capability choices, plus the current one when it was set elsewhere.
 *
 * @param {Array<{value: string, label: string}>} choices Choices.
 * @param {string}                                current Current capability.
 * @return {Array<{value: string, label: string}>} Options.
 */
function withCurrent( choices, current ) {
	return choices.some( ( choice ) => choice.value === current )
		? choices
		: [ ...choices, { value: current, label: current } ];
}

/**
 * A text area editing a list of keys, with a way back to the defaults.
 *
 * @param {Object}                   props
 * @param {string}                   props.label    Label.
 * @param {string}                   props.help     Help text.
 * @param {string[]}                 props.keys     Current keys.
 * @param {string[]}                 props.defaults Default keys.
 * @param {(keys: string[]) => void} props.onChange Called with the new keys.
 */
function KeepList( { label, help, keys, defaults, onChange } ) {
	const isDefault = toLines( keys.filter( Boolean ) ) === toLines( defaults );
	return (
		<div>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ label }
				help={ help }
				rows={ Math.min( 12, Math.max( 3, keys.length + 1 ) ) }
				value={ toLines( keys ) }
				onChange={ ( text ) => onChange( fromLines( text ) ) }
			/>
			<Button
				variant="secondary"
				size="compact"
				disabled={ isDefault }
				{ ...FOCUSABLE_WHEN_DISABLED }
				aria-label={ sprintf(
					/* translators: %s: the list's label. */
					__( 'Restore defaults: %s', 'open-optimizer' ),
					label
				) }
				onClick={ () => {
					onChange( [ ...defaults ] );
					// The button keeps focus, now disabled; the list changed.
					speak( __( 'Defaults restored.', 'open-optimizer' ) );
				} }
			>
				{ __( 'Restore defaults', 'open-optimizer' ) }
			</Button>
		</div>
	);
}
