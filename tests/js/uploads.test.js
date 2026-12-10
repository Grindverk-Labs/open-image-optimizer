import { describe, expect, it } from 'vitest';

import { countUploading, UPLOAD_ROUTE } from '../../src/admin/runner/uploads';

const PLUPLOAD = { QUEUED: 1, UPLOADING: 2, DONE: 5 };

const model = ( attrs ) => ( {
	id: attrs.id,
	get: ( key ) => attrs[ key ],
} );

describe( 'UPLOAD_ROUTE', () => {
	it( 'matches media upload, finalize, and WP 7.2 edit routes', () => {
		expect( UPLOAD_ROUTE.test( '/wp/v2/media' ) ).toBe( true );
		expect( UPLOAD_ROUTE.test( '/wp/v2/media?context=edit' ) ).toBe( true );
		expect( UPLOAD_ROUTE.test( '/wp/v2/media/42/finalize' ) ).toBe( true );
		expect( UPLOAD_ROUTE.test( '/wp/v2/media/42/finalize?x=1' ) ).toBe(
			true
		);
		expect( UPLOAD_ROUTE.test( '/wp/v2/media/42/edit' ) ).toBe( true );
		expect( UPLOAD_ROUTE.test( '/wp/v2/media/42/edit?context=edit' ) ).toBe(
			true
		);
	} );

	it( 'does not match intermediate sideload or metadata update routes', () => {
		expect( UPLOAD_ROUTE.test( '/wp/v2/media/42/sideload' ) ).toBe( false );
		expect( UPLOAD_ROUTE.test( '/wp/v2/media/42' ) ).toBe( false );
		expect( UPLOAD_ROUTE.test( '/wp/v2/media/42?context=edit' ) ).toBe(
			false
		);
		expect( UPLOAD_ROUTE.test( '/wp/v2/posts' ) ).toBe( false );
	} );
} );

describe( 'countUploading', () => {
	it( 'counts classic plupload uploads on media-new.php', () => {
		const classic = {
			files: [
				{ status: PLUPLOAD.QUEUED },
				{ status: PLUPLOAD.UPLOADING },
				{ status: PLUPLOAD.DONE },
			],
		};
		expect( countUploading( { classic, plupload: PLUPLOAD } ) ).toBe( 2 );
	} );

	it( 'counts top-level WP 7.2 pipeline uploads and ignores child sub-sizes', () => {
		const pipeline = () => [
			{ id: 'a' },
			{ id: 'a-thumb', parentId: 'a' },
			{ id: 'b' },
			{ id: 'b-medium', parentId: 'b' },
		];
		expect(
			countUploading( {
				classic: { files: [] },
				pipeline,
				plupload: PLUPLOAD,
			} )
		).toBe( 2 );
	} );

	it( 'adds classic fallbacks and pipeline items on mixed media-new.php drops', () => {
		const classic = { files: [ { status: PLUPLOAD.UPLOADING } ] };
		const pipeline = () => [ { id: 'a' }, { id: 'b' } ];
		expect(
			countUploading( { classic, pipeline, plupload: PLUPLOAD } )
		).toBe( 3 );
	} );

	it( 'avoids double-counting on WP 7.2 grid uploads and drops completed models once id is set', () => {
		// 2 pipeline JPEGs + 1 classic PDF in wp.Uploader.queue; 2 JPEGs also in pipeline store.
		const queue = [
			model( { uploading: true } ),
			model( { uploading: true } ),
			model( { uploading: true } ),
		];
		const pipeline = () => [ { id: 'j1' }, { id: 'j2' } ];
		expect(
			countUploading( { queue, pipeline, plupload: PLUPLOAD } )
		).toBe( 3 );

		// First JPEG finishes: media-frame-upload sets `id` before clearing `uploading` silently,
		// and upload-media removes it from the store.
		const afterOne = [
			model( { id: 101, uploading: true } ),
			model( { uploading: true } ),
			model( { uploading: true } ),
		];
		expect(
			countUploading( {
				queue: afterOne,
				pipeline: () => [ { id: 'j2' } ],
				plupload: PLUPLOAD,
			} )
		).toBe( 2 );
	} );
} );
