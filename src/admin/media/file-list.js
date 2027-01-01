/**
 * Expandable per-size status list for OptimizationPanel.
 */
import { Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import { versionText, fileText } from './messages';

/**
 * @param {Object}                  props
 * @param {Object[]}                props.files
 * @param {Object}                  props.lastRun
 * @param {?Object}                 props.activeJob
 * @param {boolean}                 props.open
 * @param {(open: boolean) => void} props.onToggle
 */
export default function FileList( {
	files,
	lastRun,
	activeJob,
	open,
	onToggle,
} ) {
	if ( ! files.length ) {
		return null;
	}
	return (
		<details
			className="open-optimizer-panel__files"
			open={ open }
			onToggle={ ( event ) => onToggle( event.currentTarget.open ) }
		>
			<summary>{ __( 'Sizes', 'open-image-optimizer' ) }</summary>
			<ul>
				{ files.map( ( file ) => {
					// This browser's result arrives before the refresh.
					const last =
						lastRun[ file.key ] ?? activeJob?.files?.[ file.key ];
					const version = versionText( file, last );
					return (
						<li key={ file.key }>
							<strong>{ file.sizeNames.join( ', ' ) }</strong>
							{ ': ' }
							{ last?.status === 'working' && (
								<Spinner className="open-optimizer-panel__spinner" />
							) }
							{ fileText( file, last ) }
							{ version && (
								<>
									<br />
									<span className="open-optimizer-panel__version">
										{ version }
									</span>
								</>
							) }
						</li>
					);
				} ) }
			</ul>
		</details>
	);
}
