import fs from 'node:fs';
import path from 'node:path';

const GEN = path.resolve( import.meta.dirname, '../fixtures/gen' );

/**
 * @param {string} name File in tests/fixtures/gen.
 * @return {Uint8Array} Its bytes.
 */
export const fixture = ( name ) =>
	new Uint8Array( fs.readFileSync( path.join( GEN, name ) ) );

/** Optional real-world samples (not committed), e.g. OO_SAMPLE_IMAGES=/path/to/images. */
export const SAMPLES = process.env.OO_SAMPLE_IMAGES;

export const sample = ( name ) =>
	new Uint8Array( fs.readFileSync( path.join( SAMPLES, name ) ) );

/**
 * Default embedded-metadata whitelist. Mirrors Settings::defaults() in
 * includes/Settings/Settings.php, which is the source of truth at runtime.
 */
export const DEFAULT_EMBEDDED = [
	'exif:Copyright',
	'exif:Artist',
	'iptc:CopyrightNotice',
	'iptc:By-line',
	'iptc:Credit',
	'iptc:Source',
	'xmp:dc:rights',
	'xmp:dc:creator',
	'xmp:photoshop:Credit',
	'xmp:photoshop:Source',
	'xmp:xmpRights:UsageTerms',
	'xmp:xmpRights:WebStatement',
	'xmp:xmpRights:Marked',
	'xmp:plus:Licensor',
	'xmp:Iptc4xmpCore:CreatorContactInfo',
	'exif:Orientation',
	'exif:XResolution',
	'exif:YResolution',
	'exif:ResolutionUnit',
	'exif:ColorSpace',
	'xmp:mwg-rs:Regions',
	'xmp:Iptc4xmpExt:ImageRegion',
];
