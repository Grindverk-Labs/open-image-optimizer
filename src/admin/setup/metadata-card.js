/**
 * Metadata settings card and keep-list editors for SetupScreen.
 */
import { speak } from '@wordpress/a11y';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Flex,
	RadioControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import { FOCUSABLE_WHEN_DISABLED } from '../common/focusable';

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

/**
 * @param {Object}                                 props
 * @param {Object}                                 props.metadata Current metadata settings section.
 * @param {Object}                                 props.defaults Default keep-lists (`{ embedded, attachment_meta }`).
 * @param {(path: string, value: unknown) => void} props.onChange Called as `onChange( path, value )`.
 */
export default function MetadataCard( { metadata, defaults, onChange } ) {
	return (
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
						label={ __( 'Embedded metadata', 'open-optimizer' ) }
						selected={ metadata.mode }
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
							onChange( 'metadata.mode', value )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Keep ICC color profiles',
							'open-optimizer'
						) }
						checked={ metadata.keep_icc }
						onChange={ ( value ) =>
							onChange( 'metadata.keep_icc', value )
						}
					/>
					{ metadata.mode === 'whitelist' && (
						<KeepList
							label={ __(
								'Embedded metadata to keep',
								'open-optimizer'
							) }
							help={ __(
								'One key per line, such as exif:Copyright, iptc:Credit or xmp:dc:rights.',
								'open-optimizer'
							) }
							keys={ metadata.embedded }
							defaults={ defaults.embedded }
							onChange={ ( keys ) =>
								onChange( 'metadata.embedded', keys )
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
						keys={ metadata.attachment_meta }
						defaults={ defaults.attachment_meta }
						onChange={ ( keys ) =>
							onChange( 'metadata.attachment_meta', keys )
						}
					/>
				</Flex>
			</CardBody>
		</Card>
	);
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
