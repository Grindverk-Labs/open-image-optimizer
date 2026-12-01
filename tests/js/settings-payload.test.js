import { describe, expect, it } from 'vitest';

import settingsPayload from '../../src/admin/setup/settings-payload';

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
