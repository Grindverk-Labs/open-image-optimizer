/**
 * Identifies an image from its bytes without decoding pixels: format,
 * dimensions, and the traits that decide whether it can be optimized.
 * File names and MIME types are never trusted.
 */
import { FormatError, startsWith } from './bytes';
import { adobeTransform, parseJpeg } from './jpeg';
import { SIGNATURE as PNG_SIGNATURE, parsePng } from './png';
import { parseWebp } from './webp';

export const MIME = {
	jpeg: 'image/jpeg',
	png: 'image/png',
	webp: 'image/webp',
};

/**
 * @param {Uint8Array} b
 * @return {string|null} Name of a recognized unsupported format.
 */
function sniffOther( b ) {
	if ( startsWith( b, 'GIF87a' ) || startsWith( b, 'GIF89a' ) ) {
		return 'gif';
	}
	if ( startsWith( b, 'ftyp', 4 ) ) {
		return /avif|avis/.test( String.fromCharCode( ...b.subarray( 8, 12 ) ) )
			? 'avif'
			: 'heif';
	}
	if ( startsWith( b, 'II*\0' ) || startsWith( b, 'MM\0*' ) ) {
		return 'tiff';
	}
	if ( startsWith( b, 'BM' ) ) {
		return 'bmp';
	}
	return null;
}

/**
 * @typedef {Object} ImageInfo
 * @property {'jpeg'|'png'|'webp'|null} format      Supported format, or null.
 * @property {string|null}              other       Recognized unsupported format (gif, avif, …).
 * @property {string|null}              mime        MIME type of a supported format.
 * @property {number}                   width       Pixel width.
 * @property {number}                   height      Pixel height.
 * @property {number}                   megapixels  width × height / 1e6.
 * @property {boolean}                  animated    APNG or animated WebP.
 * @property {boolean}                  cmyk        4-component (CMYK/YCCK) JPEG.
 * @property {boolean}                  grayscale   1-component JPEG.
 * @property {boolean}                  lossless    VP8L WebP.
 * @property {boolean}                  progressive Progressive JPEG.
 * @property {boolean}                  gainMap     JPEG with an MPF-described image after the primary.
 * @property {Object}                   container   Parsed container structure.
 */

/**
 * @param {Uint8Array} bytes
 * @return {ImageInfo} What the file is. Throws FormatError when a supported
 *                     format is malformed.
 */
export function inspect( bytes ) {
	const info = {
		format: null,
		other: null,
		mime: null,
		width: 0,
		height: 0,
		megapixels: 0,
		animated: false,
		cmyk: false,
		grayscale: false,
		lossless: false,
		progressive: false,
		gainMap: false,
		container: null,
	};

	if ( bytes[ 0 ] === 0xff && bytes[ 1 ] === 0xd8 && bytes[ 2 ] === 0xff ) {
		const jpeg = parseJpeg( bytes );
		const trailingJpeg = jpeg.trailing.findIndex(
			( v, i, t ) =>
				v === 0xff && t[ i + 1 ] === 0xd8 && t[ i + 2 ] === 0xff
		);
		Object.assign( info, {
			format: 'jpeg',
			width: jpeg.sof.width,
			height: jpeg.sof.height,
			cmyk: jpeg.sof.components === 4,
			grayscale: jpeg.sof.components === 1,
			progressive: jpeg.sof.progressive,
			gainMap:
				trailingJpeg >= 0 &&
				jpeg.segments.some( ( s ) => s.kind === 'mpf' ),
			adobeTransform: adobeTransform( jpeg.segments ),
			container: jpeg,
		} );
	} else if ( startsWith( bytes, PNG_SIGNATURE ) ) {
		const png = parsePng( bytes );
		Object.assign( info, {
			format: 'png',
			width: png.ihdr.width,
			height: png.ihdr.height,
			animated: png.animated,
			container: png,
		} );
	} else if (
		startsWith( bytes, 'RIFF' ) &&
		startsWith( bytes, 'WEBP', 8 )
	) {
		const webp = parseWebp( bytes );
		Object.assign( info, {
			format: 'webp',
			width: webp.width,
			height: webp.height,
			animated: webp.animated,
			lossless: webp.lossless,
			container: webp,
		} );
	} else {
		info.other = sniffOther( bytes ) || 'unknown';
		return info;
	}

	if ( ! info.width || ! info.height ) {
		throw new FormatError( 'Image has no dimensions' );
	}
	info.mime = MIME[ info.format ];
	info.megapixels = ( info.width * info.height ) / 1e6;
	return info;
}
