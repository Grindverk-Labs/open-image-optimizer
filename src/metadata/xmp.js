/**
 * XMP property filter.
 *
 * Parses an XMP packet (namespace-aware, no DOM needed, so it works in a
 * worker), keeps the top-level properties of every rdf:Description that pass
 * the filter, and writes a new minimal packet. Properties are matched by
 * namespace URI, so the prefixes a file happens to use don't matter.
 */
import { SaxesParser } from 'saxes';
import { FormatError } from '../formats/bytes';

const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
const XML = 'http://www.w3.org/XML/1998/namespace';
const XMLNS = 'http://www.w3.org/2000/xmlns/';

/** Maximum XML element nesting depth in an XMP packet. */
const MAX_XML_DEPTH = 64;

/** Maximum XML element count in an XMP packet. */
const MAX_XML_NODES = 10000;

/** Preferred prefixes; keep-list keys use these ("xmp:dc:rights"). */
const NAMESPACES = {
	dc: 'http://purl.org/dc/elements/1.1/',
	photoshop: 'http://ns.adobe.com/photoshop/1.0/',
	xmpRights: 'http://ns.adobe.com/xap/1.0/rights/',
	plus: 'http://ns.useplus.org/ldf/xmp/1.0/',
	Iptc4xmpCore: 'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/',
	Iptc4xmpExt: 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/',
	'mwg-rs': 'http://www.metadataworkinggroup.com/schemas/regions/',
	stArea: 'http://ns.adobe.com/xmp/sType/Area#',
	stDim: 'http://ns.adobe.com/xap/1.0/sType/Dimensions#',
	hdrgm: 'http://ns.adobe.com/hdr-gain-map/1.0/',
	Container: 'http://ns.google.com/photos/1.0/container/',
	Item: 'http://ns.google.com/photos/1.0/container/item/',
	GCamera: 'http://ns.google.com/photos/1.0/camera/',
	xmp: 'http://ns.adobe.com/xap/1.0/',
	xmpMM: 'http://ns.adobe.com/xap/1.0/mm/',
	xmpNote: 'http://ns.adobe.com/xmp/note/',
	exif: 'http://ns.adobe.com/exif/1.0/',
	tiff: 'http://ns.adobe.com/tiff/1.0/',
	rdf: RDF,
};

const PREFIX_FOR = Object.fromEntries(
	Object.entries( NAMESPACES ).map( ( [ p, uri ] ) => [ uri, p ] )
);

/**
 * @typedef {Object} XmpNode
 * @property {string}                uri      Namespace URI.
 * @property {string}                local    Local name.
 * @property {string}                prefix   Prefix used in the source.
 * @property {Array<Object>}         attrs    Attributes: { uri, local, prefix, value }.
 * @property {Array<XmpNode|string>} children Elements and text.
 */

/**
 * @param {string} packet XMP packet text.
 * @return {XmpNode} Root element.
 */
function parse( packet ) {
	const parser = new SaxesParser( { xmlns: true } );
	const stack = [ { children: [] } ];
	let failure = null;
	let nodes = 0;
	parser.on( 'error', ( error ) => {
		failure = failure || error;
	} );
	parser.on( 'opentag', ( tag ) => {
		if ( failure ) {
			return;
		}
		if ( stack.length - 1 >= MAX_XML_DEPTH ) {
			failure = new FormatError( 'XMP nesting too deep' );
			return;
		}
		if ( ++nodes > MAX_XML_NODES ) {
			failure = new FormatError( 'Too many XMP elements' );
			return;
		}
		const node = {
			uri: tag.uri,
			local: tag.local,
			prefix: tag.prefix,
			attrs: Object.values( tag.attributes )
				.filter(
					( a ) =>
						a.uri !== XMLNS &&
						a.prefix !== 'xmlns' &&
						a.name !== 'xmlns'
				)
				.map( ( a ) => ( {
					uri: a.uri,
					local: a.local,
					prefix: a.prefix,
					value: a.value,
				} ) ),
			children: [],
		};
		stack[ stack.length - 1 ].children.push( node );
		stack.push( node );
	} );
	parser.on( 'closetag', () => {
		if ( ! failure && stack.length > 1 ) {
			stack.pop();
		}
	} );
	parser.on( 'text', ( text ) => {
		if ( ! failure ) {
			stack[ stack.length - 1 ].children.push( text );
		}
	} );
	parser.on( 'cdata', ( text ) => {
		if ( ! failure ) {
			stack[ stack.length - 1 ].children.push( text );
		}
	} );

	// Strip the xpacket wrapper's processing instructions; saxes handles the rest.
	parser.write( packet.replace( /^\uFEFF/, '' ) ).close();
	if ( failure ) {
		throw failure;
	}
	return stack[ 0 ];
}

/**
 * @param {XmpNode|Object} node
 * @param {Array}          out
 * @return {XmpNode[]} Every rdf:Description below node.
 */
function descriptions( node, out = [] ) {
	for ( const child of node.children || [] ) {
		if ( typeof child === 'string' ) {
			continue;
		}
		if ( child.uri === RDF && child.local === 'Description' ) {
			out.push( child );
		} else {
			descriptions( child, out );
		}
	}
	return out;
}

/**
 * @param {string} uri
 * @param {string} local
 * @param {string} sourcePrefix
 * @return {string} Keep-list key, e.g. "xmp:dc:rights".
 */
function xmpKey( uri, local, sourcePrefix ) {
	return `xmp:${ PREFIX_FOR[ uri ] || sourcePrefix || 'ns' }:${ local }`;
}

/**
 * A property of an rdf:Description: an element, or an attribute
 * (simple value) turned into an element.
 *
 * @param {XmpNode} description
 * @return {XmpNode[]} Properties.
 */
function properties( description ) {
	const fromAttrs = description.attrs
		.filter( ( a ) => a.uri !== RDF && a.uri !== XML && a.uri )
		.map( ( a ) => ( {
			uri: a.uri,
			local: a.local,
			prefix: a.prefix,
			attrs: [],
			children: [ a.value ],
		} ) );
	const fromElements = description.children.filter(
		( c ) => typeof c !== 'string'
	);
	return [ ...fromAttrs, ...fromElements ];
}

/**
 * Collects the properties of one or more packets that pass `keep`.
 *
 * @param {string[]}                 packets XMP packets (main, then extended).
 * @param {(key: string) => boolean} keep    Decides per "xmp:prefix:Name" key.
 * @return {{ props: XmpNode[], kept: string[], dropped: string[] }} Selected properties.
 */
export function selectXmp( packets, keep ) {
	const props = [];
	const kept = new Set();
	const dropped = new Set();
	for ( const packet of packets ) {
		for ( const description of descriptions( parse( packet ) ) ) {
			for ( const prop of properties( description ) ) {
				const key = xmpKey( prop.uri, prop.local, prop.prefix );
				// Extended XMP is rebuilt below, so its pointer never carries over.
				const yes = key !== 'xmp:xmpNote:HasExtendedXMP' && keep( key );
				( yes ? kept : dropped ).add( key );
				if ( yes ) {
					props.push( prop );
				}
			}
		}
	}
	return { props, kept: [ ...kept ], dropped: [ ...dropped ] };
}

const escapeText = ( s ) =>
	s.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
const escapeAttr = ( s ) => escapeText( s ).replace( /"/g, '&quot;' );

/**
 * Writes a packet holding the given properties in one rdf:Description.
 *
 * @param {XmpNode[]} props
 * @return {string} XMP packet.
 */
function writeXmp( props ) {
	const prefixes = new Map(); // uri → prefix
	const used = new Set( [ 'x', 'rdf', 'xml', 'xmlns' ] );
	prefixes.set( RDF, 'rdf' );
	prefixes.set( XML, 'xml' );
	const prefixOf = ( uri, hint ) => {
		if ( ! prefixes.has( uri ) ) {
			let prefix = PREFIX_FOR[ uri ] || hint || 'ns';
			for ( let n = 1; used.has( prefix ); n++ ) {
				prefix = `${ PREFIX_FOR[ uri ] || hint || 'ns' }${ n }`;
			}
			used.add( prefix );
			prefixes.set( uri, prefix );
		}
		return prefixes.get( uri );
	};

	const element = ( node ) => {
		const name = node.uri
			? `${ prefixOf( node.uri, node.prefix ) }:${ node.local }`
			: node.local;
		const attrs = node.attrs
			.map(
				( a ) =>
					` ${ a.uri ? `${ prefixOf( a.uri, a.prefix ) }:` : '' }${ a.local }="${ escapeAttr( a.value ) }"`
			)
			.join( '' );
		const inner = node.children
			.map( ( c ) =>
				typeof c === 'string' ? escapeText( c ) : element( c )
			)
			.join( '' );
		return `<${ name }${ attrs }>${ inner }</${ name }>`;
	};

	const body = props.map( element ).join( '' );
	const declarations = [ ...prefixes ]
		.filter( ( [ uri ] ) => uri !== RDF && uri !== XML )
		.map(
			( [ uri, prefix ] ) => ` xmlns:${ prefix }="${ escapeAttr( uri ) }"`
		)
		.join( '' );

	return (
		'<?xpacket begin="\uFEFF" id="W5M0MpCehiHzreSzNTczkc9d"?>' +
		'<x:xmpmeta xmlns:x="adobe:ns:meta/">' +
		`<rdf:RDF xmlns:rdf="${ RDF }">` +
		`<rdf:Description rdf:about=""${ declarations }>${ body }</rdf:Description>` +
		'</rdf:RDF></x:xmpmeta><?xpacket end="w"?>'
	);
}

/**
 * Filters XMP packets into one new packet.
 *
 * @param {string[]}                 packets
 * @param {(key: string) => boolean} keep
 * @return {{ packet: string|null, kept: string[], dropped: string[] }} New packet (null when nothing is kept).
 */
export function filterXmp( packets, keep ) {
	const { props, kept, dropped } = selectXmp( packets, keep );
	return { packet: props.length ? writeXmp( props ) : null, kept, dropped };
}
