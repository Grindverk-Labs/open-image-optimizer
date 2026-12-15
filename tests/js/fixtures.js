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
 * Default embedded-metadata keep list. Mirrors Settings::defaults() in
 * includes/Settings/Settings.php, which is the source of truth at runtime;
 * tests/php/SettingsTest.php checks that the two match.
 */
export { default as DEFAULT_EMBEDDED } from '../fixtures/default-embedded.json';
