/**
 * What to do after WebP versions are deleted, by "Delete WebP versions" or by
 * putting the original images back. It stays on screen afterwards.
 */
import { __ } from '@wordpress/i18n';

/**
 * @param {Object} props
 * @param {string} [props.id] ID, to describe a confirmation with it.
 */
export default function CacheWarning( { id } ) {
	return (
		<p id={ id }>
			{ __(
				'If your site uses a page cache or CDN, purge it afterwards. Cached pages may still point to the deleted WebP versions and show broken images.',
				'open-image-optimizer'
			) }
		</p>
	);
}
