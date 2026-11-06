/**
 * WordPress dependencies
 */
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
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import BackupStatus from './backup-status';

/**
 * The data a deletion can remove, in the order shown.
 *
 * @return {Array<{name: string, label: string, help?: string}>} Choices.
 */
const uninstallChoices = () => [
	{
		name: 'settings',
		label: __( 'Remove the settings', 'open-optimizer' ),
	},
	{
		name: 'logs',
		label: __( 'Remove the optimization log', 'open-optimizer' ),
	},
	{
		name: 'queue',
		label: __( 'Remove the queue and bulk run history', 'open-optimizer' ),
	},
	{
		name: 'backups',
		label: __( 'Delete the backups of original files', 'open-optimizer' ),
		help: __(
			'Originals cannot be restored afterwards. Optimized images stay in the Media Library.',
			'open-optimizer'
		),
	},
];

export default function SetupScreen( { initialSettings, mediaUrl } ) {
	const [ settings, setSettings ] = useState( initialSettings );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ done, setDone ] = useState( initialSettings.setup_complete );

	const set = ( path, value ) =>
		setSettings( ( current ) => {
			const next = structuredClone( current );
			const keys = path.split( '.' );
			const last = keys.pop();
			keys.reduce( ( node, key ) => node[ key ], next )[ last ] = value;
			return next;
		} );

	const confirm = async ( event ) => {
		event.preventDefault();
		setSaving( true );
		setError( null );
		try {
			const saved = await apiFetch( {
				path: '/open-optimizer/v1/setup',
				method: 'POST',
				data: {
					automatic: settings.automatic,
					backups: settings.backups,
					quality: settings.quality,
					metadata: {
						mode: settings.metadata.mode,
						keep_icc: settings.metadata.keep_icc,
					},
					log_retention: settings.log_retention,
					uninstall: settings.uninstall,
				},
			} );
			setSettings( saved );
			setDone( true );
		} catch ( e ) {
			setError(
				e.message ||
					__( 'Settings could not be saved.', 'open-optimizer' )
			);
		} finally {
			setSaving( false );
		}
	};

	return (
		<form onSubmit={ confirm } className="open-optimizer-setup">
			<Flex direction="column" gap={ 4 } style={ { maxWidth: '40rem' } }>
				<p>
					{ __(
						'Images are optimized in your browser using bundled codecs. Nothing is sent to outside services. Confirm these settings to start automatic optimization.',
						'open-optimizer'
					) }
				</p>

				{ done && (
					<Notice status="success" isDismissible={ false }>
						{ __(
							'Settings confirmed. New uploads will be optimized as configured.',
							'open-optimizer'
						) }{ ' ' }
						<a href={ mediaUrl }>
							{ __(
								'Go to the Media Library',
								'open-optimizer'
							) }
						</a>
					</Notice>
				) }
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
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
								'Uploads finish normally, then are optimized in the background while an administrator has a wp-admin page open.',
								'open-optimizer'
							) }
							checked={ settings.automatic }
							onChange={ ( value ) => set( 'automatic', value ) }
						/>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Backups', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Keep original files',
								'open-optimizer'
							) }
							help={ __(
								'Stores byte-for-byte copies so you can restore originals and re-optimize from them. Without backups, an image can only be optimized once.',
								'open-optimizer'
							) }
							checked={ settings.backups }
							onChange={ ( value ) => set( 'backups', value ) }
						/>
						<BackupStatus />
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Quality', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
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
						<h2>{ __( 'Metadata', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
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
						</Flex>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Logs', 'open-optimizer' ) }</h2>
					</CardHeader>
					<CardBody>
						<Flex direction="column" gap={ 4 }>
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
								min={ 1 }
								label={ __(
									'Delete log records older than (days)',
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
									'Both limits apply: once a day, records older than the age limit are deleted, then the oldest beyond the count limit. At least 100 records and 1 day are kept.',
									'open-optimizer'
								) }
							</p>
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
									'By default everything is kept, so reinstalling the plugin carries on where it left off. Deactivating never removes anything. These choices apply to this site only.',
									'open-optimizer'
								) }
							</p>
							{ uninstallChoices().map( ( choice ) => (
								<CheckboxControl
									key={ choice.name }
									__nextHasNoMarginBottom
									label={ choice.label }
									help={ choice.help }
									checked={
										settings.uninstall[ choice.name ]
									}
									onChange={ ( value ) =>
										set(
											`uninstall.${ choice.name }`,
											value
										)
									}
								/>
							) ) }
						</Flex>
					</CardBody>
				</Card>

				<div>
					<Button
						variant="primary"
						type="submit"
						isBusy={ saving }
						disabled={ saving }
						__next40pxDefaultSize
					>
						{ done
							? __( 'Save settings', 'open-optimizer' )
							: __( 'Confirm settings', 'open-optimizer' ) }
					</Button>
				</div>
			</Flex>
		</form>
	);
}
