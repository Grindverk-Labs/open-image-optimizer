import { describe, expect, it } from 'vitest';

import settingsPayload, {
	hasUnsavedEdits,
} from '../../src/admin/setup/settings-payload';

/**
 * Settings as the page loads them, with extra keys the screen doesn't save.
 *
 * @return {Object} Settings.
 */
const loaded = () => ( {
	automatic: true,
	keep_originals: true,
	setup_complete: false,
	quality: { jpeg: 82, webp: 80 },
	formats: { webp: false },
	delivery: 'picture',
	max_size: { mode: 'default', px: 2560, keep_full_size: true },
	metadata: {
		mode: 'recommended',
		keep_icc: true,
		embedded: [ 'XMP-dc:Rights', 'EXIF:Orientation' ],
		attachment_meta: [ 'image_meta' ],
	},
	capabilities: { optimize: 'upload_files' },
	log_retention: { max_records: 10000, max_days: 90 },
	uninstall: { settings: false, images: 'keep' },
	limits: { max_bytes: 1, max_megapixels: 24 },
} );

describe( 'settingsPayload', () => {
	it( 'sends what the screen edits, and nothing else', () => {
		const payload = settingsPayload( loaded() );
		expect( Object.keys( payload ) ).toEqual( [
			'automatic',
			'keep_originals',
			'quality',
			'formats',
			'delivery',
			'max_size',
			'metadata',
			'capabilities',
			'log_retention',
			'uninstall',
		] );
		expect( payload.quality ).toEqual( { jpeg: 82, webp: 80 } );
	} );

	it( 'drops blank keep-list lines', () => {
		const settings = loaded();
		settings.metadata.embedded = [
			'XMP-dc:Rights',
			'',
			'EXIF:Orientation',
			'',
		];
		settings.metadata.attachment_meta = [ '', 'image_meta' ];
		expect( settingsPayload( settings ).metadata ).toEqual( {
			mode: 'recommended',
			keep_icc: true,
			embedded: [ 'XMP-dc:Rights', 'EXIF:Orientation' ],
			attachment_meta: [ 'image_meta' ],
		} );
	} );
} );

describe( 'hasUnsavedEdits', () => {
	it( 'is false for the settings as loaded, even with keys in another order', () => {
		const settings = loaded();
		settings.quality = { webp: 80, jpeg: 82 };
		expect( hasUnsavedEdits( loaded(), loaded() ) ).toBe( false );
		expect( hasUnsavedEdits( settings, loaded() ) ).toBe( false );
	} );

	it( 'is true for an edit, at any depth', () => {
		const edits = [
			( s ) => ( s.automatic = false ),
			( s ) => ( s.quality.jpeg = 75 ),
			( s ) => ( s.max_size.px = 2000 ),
			( s ) => ( s.metadata.embedded = [ 'XMP-dc:Rights' ] ),
			( s ) => ( s.capabilities.optimize = 'edit_posts' ),
			( s ) => ( s.uninstall.images = 'restore' ),
		];
		for ( const edit of edits ) {
			const settings = loaded();
			edit( settings );
			expect( hasUnsavedEdits( settings, loaded() ) ).toBe( true );
		}
	} );

	it( 'is false for an edit undone, a blank line, or keys it does not save', () => {
		const settings = loaded();
		settings.quality.jpeg = 75;
		settings.quality.jpeg = 82;
		settings.metadata.attachment_meta = [ 'image_meta', '' ];
		settings.limits = { max_bytes: 2, max_megapixels: 40 };
		settings.setup_complete = true;
		expect( hasUnsavedEdits( settings, loaded() ) ).toBe( false );
	} );

	it( 'tells a cleared number from its old value', () => {
		const settings = loaded();
		settings.log_retention.max_days = Number( '' );
		expect( hasUnsavedEdits( settings, loaded() ) ).toBe( true );
	} );
} );
