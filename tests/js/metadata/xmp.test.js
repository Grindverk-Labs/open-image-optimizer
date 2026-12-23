import { describe, expect, it } from 'vitest';

import { body, parseJpeg } from '../../../src/formats/jpeg';
import { keyFilter } from '../../../src/metadata/policy';
import { filterXmp, selectXmp } from '../../../src/metadata/xmp';
import { DEFAULT_EMBEDDED, fixture } from '../fixtures';

const packet = ( name ) =>
	new TextDecoder().decode(
		body(
			parseJpeg( fixture( name ) ).segments.find(
				( s ) => s.kind === 'xmp'
			)
		)
	);
const keepList = keyFilter( {
	mode: 'keep-list',
	embedded: DEFAULT_EMBEDDED,
} );
const everything = () => true;

describe( 'XMP filter', () => {
	it( 'keeps listed properties and drops the rest', () => {
		const result = filterXmp( [ packet( 'meta-be.jpg' ) ], keepList );
		expect( result.kept.sort() ).toEqual(
			[
				'xmp:dc:creator',
				'xmp:dc:rights',
				'xmp:mwg-rs:Regions',
				'xmp:photoshop:Credit',
				'xmp:xmpRights:UsageTerms',
			].sort()
		);
		expect( result.dropped.sort() ).toEqual( [
			'xmp:exif:GPSLatitude',
			'xmp:xmp:CreatorTool',
		] );
		expect( result.packet ).not.toMatch( /GPSLatitude|CreatorTool/ );
	} );

	it( 'writes a packet that parses back to the same properties and values', () => {
		const first = filterXmp( [ packet( 'meta-be.jpg' ) ], keepList );
		const again = selectXmp( [ first.packet ], everything );
		expect( again.kept.sort() ).toEqual( first.kept.sort() );
		expect( first.packet ).toContain( 'Copyright Test Co' );
		expect( first.packet ).toContain( 'stArea:x="0.25"' );
	} );

	it( 'matches by namespace, not by the prefix in the file', () => {
		const odd = packet( 'meta-be.jpg' )
			.replaceAll( 'dc:', 'dcx:' )
			.replace( 'xmlns:dc=', 'xmlns:dcx=' );
		expect( filterXmp( [ odd ], keepList ).kept ).toContain(
			'xmp:dc:rights'
		);
	} );

	it( 'reads attribute-form properties and escapes values', () => {
		const xml =
			'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' +
			'<rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:Credit="A &amp; B &lt;C&gt;" photoshop:City="Dropped"/>' +
			'</rdf:RDF></x:xmpmeta>';
		const result = filterXmp( [ xml ], keepList );
		expect( result.kept ).toEqual( [ 'xmp:photoshop:Credit' ] );
		expect( result.packet ).toContain(
			'<photoshop:Credit>A &amp; B &lt;C&gt;</photoshop:Credit>'
		);
	} );

	it( 'merges extended XMP and drops the extension pointer', () => {
		const segments = parseJpeg(
			fixture( 'xmp-extended.jpg' )
		).segments.filter( ( s ) => s.kind === 'xmp-ext' );
		const parts = segments.map( body );
		const extended = new TextDecoder().decode(
			new Uint8Array( [
				...parts[ 0 ].subarray( 40 ),
				...parts[ 1 ].subarray( 40 ),
			] )
		);

		const result = filterXmp(
			[ packet( 'xmp-extended.jpg' ), extended ],
			keepList
		);
		expect( result.kept ).toContain( 'xmp:photoshop:Source' );
		expect( result.dropped ).toContain( 'xmp:xmpNote:HasExtendedXMP' );
		expect( result.packet ).not.toContain( 'HasExtendedXMP' );
	} );

	it( 'returns null when nothing is kept', () => {
		expect(
			filterXmp( [ packet( 'meta-be.jpg' ) ], () => false ).packet
		).toBeNull();
	} );

	it( 'throws on malformed XML', () => {
		expect( () =>
			filterXmp( [ '<x:xmpmeta><rdf:RDF>' ], keepList )
		).toThrow();
	} );

	it( 'rejects excessively nested XML without overflowing the stack', () => {
		const depth = 80;
		const xml =
			'<x:xmpmeta xmlns:x="adobe:ns:meta/">' +
			'<a>'.repeat( depth ) +
			'</a>'.repeat( depth ) +
			'</x:xmpmeta>';
		expect( () => filterXmp( [ xml ], everything ) ).toThrow(
			/nesting too deep/
		);
	} );

	it( 'writes un-namespaced child elements without invalid empty xmlns declarations', () => {
		const xml =
			'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' +
			'<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:rights><plain>ok</plain></dc:rights></rdf:Description>' +
			'</rdf:RDF></x:xmpmeta>';
		const result = filterXmp( [ xml ], keepList );
		expect( result.packet ).toContain( '<plain>ok</plain>' );
		expect( result.packet ).not.toContain( 'xmlns:ns=""' );
	} );

	it.each( [ 'keep-list', 'strip' ] )(
		'always keeps Iptc4xmpExt:DigitalSourceType in %s mode (element and attribute form)',
		( mode ) => {
			const filter = keyFilter( {
				mode,
				embedded: DEFAULT_EMBEDDED,
			} );
			const uri =
				'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';
			const elementXml =
				'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' +
				'<rdf:Description rdf:about="" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmlns:xmp="http://ns.adobe.com/xap/1.0/">' +
				`<Iptc4xmpExt:DigitalSourceType>${ uri }</Iptc4xmpExt:DigitalSourceType>` +
				'<xmp:CreatorTool>Dropped</xmp:CreatorTool>' +
				'</rdf:Description></rdf:RDF></x:xmpmeta>';
			const attrXml =
				'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' +
				`<rdf:Description rdf:about="" xmlns:iptcExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmlns:xmp="http://ns.adobe.com/xap/1.0/" iptcExt:DigitalSourceType="${ uri }" xmp:CreatorTool="Dropped"/>` +
				'</rdf:RDF></x:xmpmeta>';

			for ( const xml of [ elementXml, attrXml ] ) {
				const result = filterXmp( [ xml ], filter );
				expect( result.kept ).toContain(
					'xmp:Iptc4xmpExt:DigitalSourceType'
				);
				expect( result.dropped ).toContain( 'xmp:xmp:CreatorTool' );
				expect( result.packet ).toContain(
					`<Iptc4xmpExt:DigitalSourceType>${ uri }</Iptc4xmpExt:DigitalSourceType>`
				);
			}
		}
	);
} );
