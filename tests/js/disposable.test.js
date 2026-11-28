import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

/** The dev site's WordPress folder, as the e2e helpers find it. */
const DEV_ROOT = path.resolve( import.meta.dirname, '../../../../..' );

/**
 * disposableSite() as loaded with an environment.
 *
 * @param {Object<string, string>} env Variables to set.
 * @return {Promise<() => boolean>} disposableSite.
 */
async function load( env ) {
	vi.resetModules();
	for ( const [ name, value ] of Object.entries( env ) ) {
		vi.stubEnv( name, value );
	}
	return ( await import( '../e2e/disposable.mjs' ) ).disposableSite;
}

describe( 'disposableSite', () => {
	const made = [];
	afterEach( () => {
		vi.unstubAllEnvs();
		for ( const dir of made.splice( 0 ) ) {
			fs.rmSync( dir, { recursive: true, force: true } );
		}
	} );
	const tempDir = () => {
		const dir = fs.mkdtempSync(
			path.join( os.tmpdir(), 'oo-disposable-' )
		);
		made.push( dir );
		return dir;
	};

	it( 'is off without the flag', async () => {
		const disposableSite = await load( { OO_DISPOSABLE_SITE: '' } );
		expect( disposableSite() ).toBe( false );
	} );

	it( 'is on for another site', async () => {
		const disposableSite = await load( {
			OO_DISPOSABLE_SITE: '1',
			WP_PATH: tempDir(),
			WP_BASE_URL: 'http://localhost:8866',
		} );
		expect( disposableSite() ).toBe( true );
	} );

	it( 'refuses the dev site, by host or by path, also through a symlink', async () => {
		const link = path.join( tempDir(), 'wp' );
		fs.symlinkSync( DEV_ROOT, link );
		for ( const env of [
			{ WP_PATH: tempDir(), WP_BASE_URL: 'http://oio.local' },
			{ WP_PATH: DEV_ROOT, WP_BASE_URL: 'http://localhost:9999' },
			{ WP_PATH: link, WP_BASE_URL: 'http://localhost:9999' },
		] ) {
			const disposableSite = await load( {
				OO_DISPOSABLE_SITE: '1',
				...env,
			} );
			expect( () => disposableSite() ).toThrow( 'point at the dev site' );
		}
	} );
} );
