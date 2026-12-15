/**
 * IPTC-IIM filter for the Photoshop APP13 block.
 *
 * Only the IPTC resource (8BIM 0x0404) is kept, with its record 2 datasets
 * filtered by name. Every other Photoshop resource is dropped, including the
 * IPTC digest (0x0425), which would no longer match the filtered records.
 */
import {
	be16,
	be32,
	concat,
	latin1,
	startsWith,
	u16be,
	u32be,
} from '../formats/bytes';

const HEADER = 'Photoshop 3.0\0';
const IPTC_RESOURCE = 0x0404;

/** Record 2 dataset names used in keep lists and reports. */
const DATASETS = {
	5: 'ObjectName',
	15: 'Category',
	25: 'Keywords',
	40: 'SpecialInstructions',
	55: 'DateCreated',
	80: 'By-line',
	85: 'By-lineTitle',
	90: 'City',
	101: 'Country',
	105: 'Headline',
	110: 'Credit',
	115: 'Source',
	116: 'CopyrightNotice',
	118: 'Contact',
	120: 'Caption-Abstract',
	122: 'Writer-Editor',
};

/**
 * @param {Uint8Array} payload APP13 payload starting with "Photoshop 3.0\0".
 * @return {Array<{ id: number, name: Uint8Array, data: Uint8Array }>} 8BIM resources.
 */
function resources( payload ) {
	const out = [];
	let i = HEADER.length;
	while ( i + 12 <= payload.length && startsWith( payload, '8BIM', i ) ) {
		const id = u16be( payload, i + 4 );
		const nameLength = payload[ i + 6 ];
		const nameEnd = i + 6 + 1 + nameLength + ( ( nameLength + 1 ) & 1 ); // Pascal string, padded to even.
		if ( nameEnd + 4 > payload.length ) {
			break;
		}
		const size = u32be( payload, nameEnd );
		const dataStart = nameEnd + 4;
		if ( dataStart + size > payload.length ) {
			break;
		}
		out.push( {
			id,
			name: payload.subarray( i + 6, nameEnd ),
			data: payload.subarray( dataStart, dataStart + size ),
		} );
		i = dataStart + size + ( size & 1 );
	}
	return out;
}

/**
 * @param {Uint8Array} iim IIM records.
 * @return {Array<{ record: number, dataset: number, bytes: Uint8Array }>} Records (bytes include the 5-byte header).
 */
function records( iim ) {
	const out = [];
	let i = 0;
	while ( i + 5 <= iim.length && iim[ i ] === 0x1c ) {
		const length = u16be( iim, i + 3 );
		if ( length & 0x8000 ) {
			break; // Extended-length datasets are not used for text fields.
		}
		if ( i + 5 + length > iim.length ) {
			break;
		}
		out.push( {
			record: iim[ i + 1 ],
			dataset: iim[ i + 2 ],
			bytes: iim.subarray( i, i + 5 + length ),
		} );
		i += 5 + length;
	}
	return out;
}

/**
 * @param {Uint8Array}               payload APP13 payload.
 * @param {(key: string) => boolean} keep    Decides per "iptc:Name" key.
 * @return {{ payload: Uint8Array|null, kept: string[], dropped: string[] }} Filtered APP13 payload (null when empty).
 */
export function filterIptc( payload, keep ) {
	const kept = new Set();
	const dropped = new Set();
	const iptc = resources( payload ).find( ( r ) => r.id === IPTC_RESOURCE );
	if ( ! iptc ) {
		return { payload: null, kept: [], dropped: [ 'iptc:Photoshop' ] };
	}

	const keptRecords = records( iptc.data ).filter( ( r ) => {
		if ( r.record !== 2 || r.dataset === 0 ) {
			return false;
		}
		const key = `iptc:${ DATASETS[ r.dataset ] || `2:${ r.dataset }` }`;
		const yes = keep( key );
		( yes ? kept : dropped ).add( key );
		return yes;
	} );
	if ( ! keptRecords.length ) {
		return { payload: null, kept: [], dropped: [ ...dropped ] };
	}

	// Record version 2:00 first, as IIM requires.
	const version = new Uint8Array( [ 0x1c, 2, 0, 0, 2, 0, 4 ] );
	const iim = concat( [ version, ...keptRecords.map( ( r ) => r.bytes ) ] );
	const resource = concat( [
		latin1( '8BIM' ),
		be16( IPTC_RESOURCE ),
		new Uint8Array( [ 0, 0 ] ), // Empty Pascal name, padded.
		be32( iim.length ),
		iim,
		iim.length & 1 ? new Uint8Array( 1 ) : new Uint8Array( 0 ),
	] );
	return {
		payload: concat( [ latin1( HEADER ), resource ] ),
		kept: [ ...kept ],
		dropped: [ ...dropped ],
	};
}
