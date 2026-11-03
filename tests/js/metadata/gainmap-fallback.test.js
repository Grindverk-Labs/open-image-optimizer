import { describe, expect, it, vi } from 'vitest';

import { inspect } from '../../../src/formats/inspect';
import { optimize } from '../../../src/worker/pipeline';
import { DEFAULT_EMBEDDED, fixture } from '../fixtures';
import { nodeCodecs } from '../node-codecs';

vi.mock( '../../../src/metadata/gainmap', async ( original ) => ( {
	...( await original() ),
	attachGainMap: () => {
		throw new Error( 'forced' );
	},
} ) );

describe( 'gain map attach failure (D1)', () => {
	it( 'drops the gain map instead of failing the image', async () => {
		const result = await optimize(
			fixture( 'ultrahdr.jpg' ),
			{
				quality: { jpeg: 60 },
				metadata: {
					mode: 'whitelist',
					keepIcc: true,
					embedded: DEFAULT_EMBEDDED,
				},
			},
			nodeCodecs()
		);

		expect( result.outcome ).toBe( 'optimized' );
		expect( result.metadata.dropped ).toContain( 'gain-map' );
		expect( result.metadata.notes ).toContain( 'HDR gain map removed' );

		const out = inspect( result.output );
		expect( out.gainMap ).toBe( false );
		const kinds = out.container.segments.map( ( s ) => s.kind );
		expect( kinds ).not.toContain( 'mpf' );
		expect( kinds ).not.toContain( 'iso-gainmap' );
	} );
} );
