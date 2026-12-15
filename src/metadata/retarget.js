/**
 * Moves a metadata bundle collected from one format into the shape another
 * format's writer takes (a version in another format). Only WebP is a target
 * for now. EXIF, XMP and the ICC profile carry over as they are; what the
 * target can't hold is removed from the bundle and returned as unretainable
 * keys, named as the report names them.
 */
import { textKeyword } from '../formats/png';
import { PNG_TEXT_KEYS } from './policy';

/** PNG chunks that only stand in for an ICC profile or sRGB. */
const PNG_COLOR_FALLBACKS = new Set( [ 'gAMA', 'cHRM' ] );

/**
 * @param {{ type: string, data: Uint8Array }} c PNG chunk.
 * @return {string} The key the report uses for it.
 */
function pngKey( c ) {
	const keyword = textKeyword( c );
	if ( keyword ) {
		return PNG_TEXT_KEYS[ keyword ] || `png:${ keyword }`;
	}
	return `png:${ c.type }`;
}

/**
 * @param {Object} bundle From collectMetadata(); changed in place.
 * @param {Object} report Its report (read only).
 * @param {string} from   Source format.
 * @param {'webp'} to     Target format.
 * @return {string[]} Keys the target can't hold.
 */
export function retarget( bundle, report, from, to ) {
	if ( to !== 'webp' || from === to ) {
		return [];
	}
	const lost = [];
	const keptLike = ( test ) => report.kept.filter( test );

	// WebP has no IPTC (APP13) container.
	if ( bundle.iptc ) {
		lost.push(
			...keptLike( ( k ) => k === 'iptc' || k.startsWith( 'iptc:' ) )
		);
		bundle.iptc = null;
	}
	// "all" mode only: other JPEG segments and Extended XMP parts.
	if ( bundle.jpegOther.length ) {
		lost.push(
			...keptLike( ( k ) => k === 'comment' || /^app\d+$/.test( k ) )
		);
		bundle.jpegOther = [];
	}
	if ( bundle.xmpExtended.length ) {
		lost.push( 'xmp-ext' );
		bundle.xmpExtended = [];
	}

	if ( from === 'png' ) {
		const types = new Set( bundle.pngChunks.map( ( c ) => c.type ) );
		const profiled = types.has( 'iCCP' ) || types.has( 'sRGB' );
		for ( const c of bundle.pngChunks ) {
			if ( c.type === 'iCCP' ) {
				// Carried as bundle.icc when it could be inflated.
				if ( ! bundle.icc ) {
					lost.push( 'icc' );
				}
			} else if ( c.type === 'sRGB' ) {
				// WebP without a profile is sRGB.
			} else if ( PNG_COLOR_FALLBACKS.has( c.type ) && profiled ) {
				// Fallbacks for decoders without iCCP or sRGB support.
			} else {
				lost.push( pngKey( c ) );
			}
		}
		bundle.pngChunks = [];
	}
	return [ ...new Set( lost ) ];
}
