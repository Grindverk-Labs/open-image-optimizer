/**
 * Actions on the images already in the library: put the original images
 * back, delete the originals, delete the WebP versions. One runs at a time:
 * originals deleted during a restore couldn't be put back. The server refuses
 * that from another tab too.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Card,
	CardBody,
	CardHeader,
	Flex,
	Notice,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { API_BASE } from '../../runner/api';
import VersionsStatus from './versions-status';
import DeleteOriginals from './delete-originals';
import RestoreOriginals from './restore-originals';

/**
 * @param {Object} props
 * @param {Object} props.config { settingsUrl, bulkUrl: '' for users without the page }.
 */
export default function ToolsPage( { config } ) {
	const [ originals, setOriginals ] = useState( null ); // { bytes, restorable }
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	// Putting images back deletes their WebP versions: their size is loaded again.
	const [ restores, setRestores ] = useState( 0 );

	useEffect( () => {
		apiFetch( { path: `${ API_BASE }/originals/usage` } )
			.then( setOriginals )
			.catch( ( e ) => setError( e.message ) );
	}, [] );

	const change = ( changes ) =>
		setOriginals( ( current ) => ( { ...current, ...changes } ) );

	return (
		<Flex
			direction="column"
			gap={ 4 }
			style={ { maxWidth: '40rem' } }
			className="open-optimizer-tools"
		>
			<div>
				<p>
					{ __(
						'These tools change images already in your library. The settings decide what happens to new ones.',
						'open-image-optimizer'
					) }{ ' ' }
					<a href={ config.settingsUrl }>
						{ __( 'Open the settings', 'open-image-optimizer' ) }
					</a>
				</p>
				{ config.bulkUrl && (
					<p>
						<a href={ config.bulkUrl }>
							{ __(
								'Optimize the images in your library with Bulk Optimize',
								'open-image-optimizer'
							) }
						</a>
					</p>
				) }
			</div>

			<Card>
				<CardHeader>
					<h2>{ __( 'Originals', 'open-image-optimizer' ) }</h2>
				</CardHeader>
				<CardBody>
					<p>
						{ __(
							'Putting the original images back undoes the optimization of every image that has its originals, and deletes their WebP versions. The originals are kept, so you can optimize the images again. Files changed by another tool since they were optimized stay as they are.',
							'open-image-optimizer'
						) }
					</p>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					{ originals && (
						<Flex direction="column" gap={ 4 }>
							<RestoreOriginals
								restorable={ originals.restorable }
								busy={ busy }
								onBusy={ setBusy }
								onDone={ ( restorable ) => {
									change( { restorable } );
									setRestores( ( count ) => count + 1 );
								} }
							/>
							<DeleteOriginals
								bytes={ originals.bytes }
								busy={ busy }
								onBusy={ setBusy }
								onDeleted={ ( bytes ) =>
									change( { bytes, restorable: 0 } )
								}
							/>
						</Flex>
					) }
				</CardBody>
			</Card>

			<Card>
				<CardHeader>
					<h2>{ __( 'WebP versions', 'open-image-optimizer' ) }</h2>
				</CardHeader>
				<CardBody>
					<VersionsStatus
						refresh={ restores }
						busy={ busy }
						onBusy={ setBusy }
					/>
				</CardBody>
			</Card>
		</Flex>
	);
}
