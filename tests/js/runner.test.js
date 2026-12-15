import { describe, expect, it, vi } from 'vitest';

import { CLOSED, runItem, splitResult } from '../../src/runner/item';
import { previewFirst } from '../../src/runner/preview';
import { createWorkerClient } from '../../src/runner/worker-client';

const job = ( statuses = [ 'queued', 'queued' ] ) => ( {
	id: 1,
	options: { quality: { jpeg: 70 } },
	items: statuses.map( ( status, n ) => ( {
		id: n + 1,
		fileKey: `2026/11/f${ n }.jpg`,
		status,
		leaseToken: `t${ n }`,
	} ) ),
} );

/**
 * A fake server: records posted results and answers with the next status.
 *
 * @param {Object} [replies] Item ID → list of statuses to answer with.
 */
function fakeApi( replies = {} ) {
	const posted = [];
	return {
		posted,
		source: vi.fn( async () => new Uint8Array( [ 1, 2, 3 ] ).buffer ),
		result: vi.fn( async ( id, token, report, file, versions = {} ) => {
			posted.push( { id, token, report, file, versions } );
			const status =
				replies[ id ]?.shift() ??
				( report.outcome === 'optimized' ? 'done' : report.outcome );
			return {
				item: { status, reason: report.reason },
				jobStatus: 'running',
			};
		} ),
	};
}

const optimizedWorker = () => ( {
	optimize: vi.fn( async ( source, options ) => ( {
		type: 'result',
		id: 9,
		outcome: 'optimized',
		mime: 'image/jpeg',
		output: new Uint8Array( [ 9 ] ).buffer,
		quality: options.quality.jpeg,
	} ) ),
} );

const supported = { supported: true, missing: [] };

/**
 * Runs a job's queued items one after another through runItem, the way a
 * runner does, stopping when an item is closed or the job ends elsewhere.
 *
 * @param {Object}              payload           Job: { options, items, maxUploadBytes }.
 * @param {Object}              deps              { worker, api, support } for runItem, plus:
 * @param {(p: Object) => void} [deps.onProgress] Called with { done, total, current?, last? }.
 * @param {AbortSignal}         [deps.signal]     Stops between items.
 * @param {Map}                 [deps.prepared]   Item ID → { report, file } to post as is.
 * @return {Promise<Object>} { status, results, jobStatus }.
 */
async function runJob(
	payload,
	{ onProgress = () => {}, signal, prepared = new Map(), ...deps }
) {
	const total = payload.items.length;
	const queue = payload.items.filter( ( i ) => i.status === 'queued' );
	const results = [];
	let done = total - queue.length;
	let jobStatus;
	for ( const item of queue ) {
		if ( signal?.aborted ) {
			return { status: 'stopped', results, jobStatus };
		}
		onProgress( { done, total, current: item } );
		const last = await runItem( item, payload.options, {
			...deps,
			prepared: prepared.get( item.id ),
			maxUploadBytes: payload.maxUploadBytes,
		} );
		if ( last === CLOSED ) {
			return { status: 'stopped', results, jobStatus };
		}
		results.push( { ...last, fileKey: item.fileKey } );
		jobStatus = last.jobStatus;
		onProgress( { done: ++done, total, last } );
		if ( jobStatus && jobStatus !== 'running' && jobStatus !== 'queued' ) {
			break;
		}
	}
	return { status: 'finished', results, jobStatus };
}

describe( 'runItem', () => {
	it( 'runs each queued item through source → worker → result', async () => {
		const api = fakeApi();
		const worker = optimizedWorker();
		const progress = [];

		const run = await runJob( job( [ 'done', 'queued', 'queued' ] ), {
			api,
			worker,
			support: supported,
			onProgress: ( p ) => progress.push( [ p.done, p.total ] ),
		} );

		expect( run.status ).toBe( 'finished' );
		expect( api.source.mock.calls.map( ( c ) => c[ 0 ] ) ).toEqual( [
			2, 3,
		] );
		expect( worker.optimize.mock.calls[ 0 ][ 1 ] ).toEqual( {
			quality: { jpeg: 70 },
			targets: [],
			versionsOnly: false,
			servedBytes: 0,
		} );
		expect( api.posted[ 0 ].token ).toBe( 't1' );
		expect( api.posted[ 0 ].file.type ).toBe( 'image/jpeg' );
		expect( api.posted[ 0 ].file.size ).toBe( 1 );
		expect( api.posted[ 0 ].report ).not.toHaveProperty( 'output' );
		expect( api.posted[ 0 ].report ).not.toHaveProperty( 'id' );
		expect( progress ).toEqual( [
			[ 1, 3 ],
			[ 2, 3 ],
			[ 2, 3 ],
			[ 3, 3 ],
		] );
		expect( run.results.map( ( r ) => r.fileKey ) ).toEqual( [
			'2026/11/f1.jpg',
			'2026/11/f2.jpg',
		] );
	} );

	it( 'runs an item again when the server re-queues it, once', async () => {
		const api = fakeApi( { 1: [ 'queued', 'failed' ] } );
		const worker = {
			optimize: vi.fn( async () => ( {
				outcome: 'failed',
				reason: 'encode-failed',
			} ) ),
		};
		const run = await runJob( job( [ 'queued' ] ), {
			api,
			worker,
			support: supported,
		} );
		expect( worker.optimize ).toHaveBeenCalledTimes( 2 );
		expect( run.results[ 0 ].status ).toBe( 'failed' );
		expect( api.posted[ 0 ].file ).toBeNull();
	} );

	it( 'reports a crashed worker as failed', async () => {
		const api = fakeApi();
		const worker = {
			optimize: vi.fn( async () => {
				throw new Error( 'out of memory' );
			} ),
		};
		await runJob( job( [ 'queued' ] ), {
			api,
			worker,
			support: supported,
		} );
		expect( api.posted[ 0 ].report ).toEqual( {
			outcome: 'failed',
			reason: 'worker-error',
			detail: 'out of memory',
		} );
	} );

	it( 'skips every item when the browser is unsupported', async () => {
		const api = fakeApi();
		const worker = optimizedWorker();
		await runJob( job(), {
			api,
			worker,
			support: { supported: false, missing: [ 'WebAssembly' ] },
		} );
		expect( worker.optimize ).not.toHaveBeenCalled();
		expect( api.source ).not.toHaveBeenCalled();
		expect( api.posted.map( ( p ) => p.report.reason ) ).toEqual( [
			'browser-unsupported',
			'browser-unsupported',
		] );
	} );

	it( 'retries a source network error once, then stops resumably', async () => {
		const api = fakeApi();
		api.source
			.mockRejectedValueOnce( new TypeError( 'Failed to fetch' ) )
			.mockResolvedValueOnce( new ArrayBuffer( 1 ) );
		await runJob( job( [ 'queued' ] ), {
			api,
			worker: optimizedWorker(),
			support: supported,
		} );
		expect( api.source ).toHaveBeenCalledTimes( 2 );
		expect( api.posted ).toHaveLength( 1 );

		const down = fakeApi();
		down.source.mockRejectedValue( new TypeError( 'Failed to fetch' ) );
		await expect(
			runJob( job(), {
				api: down,
				worker: optimizedWorker(),
				support: supported,
			} )
		).rejects.toThrow( 'Failed to fetch' );
		expect( down.posted ).toHaveLength( 0 );
	} );

	it( 'stops between items when aborted or when the job ends elsewhere', async () => {
		const controller = new AbortController();
		const api = fakeApi();
		const run = await runJob( job(), {
			api,
			worker: optimizedWorker(),
			support: supported,
			signal: controller.signal,
			onProgress: ( p ) => p.last && controller.abort(),
		} );
		expect( run.status ).toBe( 'stopped' );
		expect( api.posted ).toHaveLength( 1 );

		const cancelled = fakeApi();
		cancelled.result.mockResolvedValue( {
			item: { status: 'done' },
			jobStatus: 'cancelled',
		} );
		const ended = await runJob( job(), {
			api: cancelled,
			worker: optimizedWorker(),
			support: supported,
		} );
		expect( ended.jobStatus ).toBe( 'cancelled' );
		expect( cancelled.result ).toHaveBeenCalledTimes( 1 );
	} );
} );

const httpError = ( status, code ) =>
	Object.assign( new Error( `HTTP ${ status }` ), { status, code } );

describe( 'runItem HTTP errors', () => {
	it( 'records a missing file or version as failed and carries on', async () => {
		const api = fakeApi();
		api.source
			.mockRejectedValueOnce( httpError( 404, 'open_optimizer_missing' ) )
			.mockRejectedValueOnce(
				httpError( 404, 'open_optimizer_original_missing' )
			);
		const worker = optimizedWorker();
		const run = await runJob( job( [ 'queued', 'queued', 'queued' ] ), {
			api,
			worker,
			support: supported,
		} );
		expect( run.status ).toBe( 'finished' );
		expect( api.posted.map( ( p ) => p.report.reason ) ).toEqual( [
			'missing',
			'original-missing',
			undefined,
		] );
		expect( api.posted[ 0 ].file ).toBeNull();
		expect( worker.optimize ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'records why a file is no longer allowed', async () => {
		const api = fakeApi();
		api.source.mockRejectedValueOnce(
			Object.assign( httpError( 404, 'open_optimizer_ineligible' ), {
				data: { reason: 'no-original' },
			} )
		);
		await runJob( job( [ 'queued' ] ), {
			api,
			worker: optimizedWorker(),
			support: supported,
		} );
		expect( api.posted[ 0 ].report.reason ).toBe( 'no-original' );
	} );

	it( 'stops quietly when the item was closed elsewhere', async () => {
		const api = fakeApi();
		api.source.mockRejectedValueOnce( httpError( 409 ) );
		const run = await runJob( job(), {
			api,
			worker: optimizedWorker(),
			support: supported,
		} );
		expect( run.status ).toBe( 'stopped' );
		expect( api.posted ).toHaveLength( 0 );

		const closed = fakeApi();
		closed.result.mockRejectedValueOnce( {
			code: 'open_optimizer_not_active',
			data: { status: 409 },
		} );
		const second = await runJob( job(), {
			api: closed,
			worker: optimizedWorker(),
			support: supported,
		} );
		expect( second.status ).toBe( 'stopped' );
		expect( closed.result ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'retries while the image is busy instead of dropping the result', async () => {
		const busy = {
			code: 'open_optimizer_locked',
			data: { status: 409 },
		};
		const wait = vi.fn( async () => {} );
		const item = job( [ 'queued' ] ).items[ 0 ];

		const api = fakeApi();
		api.result.mockRejectedValueOnce( busy );
		const result = await runItem(
			item,
			{ quality: { jpeg: 70 } },
			{ api, worker: optimizedWorker(), support: supported, wait }
		);
		expect( result ).not.toBe( CLOSED );
		expect( result.status ).toBe( 'done' );
		expect( api.result ).toHaveBeenCalledTimes( 2 );
		expect( wait ).toHaveBeenCalledTimes( 1 );

		// Still busy after a few tries: an error, not "closed", so the
		// runner gives the lease back at once.
		const stuck = fakeApi();
		stuck.result.mockRejectedValue( busy );
		await expect(
			runItem(
				item,
				{ quality: { jpeg: 70 } },
				{
					api: stuck,
					worker: optimizedWorker(),
					support: supported,
					wait,
				}
			)
		).rejects.toBe( busy );
		expect( stuck.result ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'stops resumably when signed out, and retries a server error once', async () => {
		const api = fakeApi();
		api.source.mockRejectedValueOnce( httpError( 401 ) );
		await expect(
			runJob( job(), {
				api,
				worker: optimizedWorker(),
				support: supported,
			} )
		).rejects.toThrow( 'HTTP 401' );
		expect( api.source ).toHaveBeenCalledTimes( 1 );
		expect( api.posted ).toHaveLength( 0 );

		const flaky = fakeApi();
		flaky.source.mockRejectedValueOnce( httpError( 502 ) );
		await runJob( job( [ 'queued' ] ), {
			api: flaky,
			worker: optimizedWorker(),
			support: supported,
		} );
		expect( flaky.source ).toHaveBeenCalledTimes( 2 );
		expect( flaky.posted[ 0 ].report.outcome ).toBe( 'optimized' );
	} );

	it( 'does not upload a result over the server limit', async () => {
		const api = fakeApi();
		const big = {
			optimize: vi.fn( async () => ( {
				outcome: 'optimized',
				mime: 'image/jpeg',
				output: new ArrayBuffer( 70 * 1024 ),
			} ) ),
		};
		await runJob(
			{ ...job( [ 'queued' ] ), maxUploadBytes: 100 * 1024 },
			{ api, worker: big, support: supported }
		);
		expect( api.posted[ 0 ].file ).toBeNull();
		expect( api.posted[ 0 ].report ).toMatchObject( {
			outcome: 'skipped',
			reason: 'upload-too-large',
		} );
	} );
} );

describe( 'versions in other formats', () => {
	const withVersion = (
		fileBytes,
		versionBytes,
		outcome = 'optimized'
	) => ( {
		optimize: vi.fn( async () => ( {
			outcome,
			reason: outcome === 'optimized' ? undefined : 'not-smaller',
			mime: 'image/jpeg',
			output: new ArrayBuffer( fileBytes ),
			versions: {
				webp: {
					outcome: 'optimized',
					output: new ArrayBuffer( versionBytes ),
					encoding: { mime: 'image/webp', lossy: true, quality: 80 },
				},
			},
		} ) ),
	} );
	const jobWithTargets = ( targets ) => {
		const payload = job( [ 'queued' ] );
		payload.items[ 0 ].targets = targets;
		return payload;
	};

	it( "asks the worker for the item's targets and posts the version beside the file", async () => {
		const api = fakeApi();
		const worker = withVersion( 3, 2 );
		await runJob( jobWithTargets( [ 'webp' ] ), {
			api,
			worker,
			support: supported,
		} );
		expect( worker.optimize.mock.calls[ 0 ][ 1 ].targets ).toEqual( [
			'webp',
		] );
		const [ posted ] = api.posted;
		expect( posted.file.size ).toBe( 3 );
		expect( posted.versions.webp.size ).toBe( 2 );
		expect( posted.versions.webp.type ).toBe( 'image/webp' );
		expect( posted.report.versions ).toEqual( {
			webp: {
				outcome: 'optimized',
				encoding: { mime: 'image/webp', lossy: true, quality: 80 },
			},
		} );
	} );

	it( 'posts a version when the file itself was not smaller', async () => {
		const api = fakeApi();
		await runJob( jobWithTargets( [ 'webp' ] ), {
			api,
			worker: withVersion( 3, 2, 'skipped' ),
			support: supported,
		} );
		expect( api.posted[ 0 ].file ).toBeNull();
		expect( api.posted[ 0 ].versions.webp.size ).toBe( 2 );
	} );

	it( 'leaves the versions out when they would push the request over the limit', async () => {
		const api = fakeApi();
		await runJob(
			{ ...jobWithTargets( [ 'webp' ] ), maxUploadBytes: 100 * 1024 },
			{
				api,
				worker: withVersion( 30 * 1024, 20 * 1024 ),
				support: supported,
			}
		);
		const [ posted ] = api.posted;
		expect( posted.file.size ).toBe( 30 * 1024 );
		expect( posted.versions ).toEqual( {} );
		expect( posted.report.outcome ).toBe( 'optimized' );
		expect( posted.report.versions.webp ).toMatchObject( {
			outcome: 'skipped',
			reason: 'upload-too-large',
		} );
	} );

	it( "previews with the item's targets and posts the previewed versions", async () => {
		const api = fakeApi();
		const worker = withVersion( 3, 2 );
		const payload = job( [ 'queued' ] );
		payload.items[ 0 ].targets = [ 'webp' ];
		const preview = await previewFirst( payload, {
			api,
			worker,
			key: '2026/11/f0.jpg',
		} );
		expect( worker.optimize.mock.calls[ 0 ][ 1 ].targets ).toEqual( [
			'webp',
		] );
		expect( preview.versions.webp.size ).toBe( 2 );

		await runJob( payload, {
			api,
			worker,
			support: supported,
			prepared: new Map( [ [ 1, preview ] ] ),
		} );
		expect( worker.optimize ).toHaveBeenCalledTimes( 1 );
		expect( api.posted[ 0 ].versions.webp ).toBe( preview.versions.webp );
	} );
} );

describe( 'preview', () => {
	it( 'optimizes the first queued item without posting it', async () => {
		const api = fakeApi();
		const worker = {
			optimize: vi.fn( async ( source ) => {
				// The worker takes ownership of the buffer.
				structuredClone( source, { transfer: [ source ] } );
				return {
					outcome: 'optimized',
					mime: 'image/jpeg',
					output: new Uint8Array( [ 9 ] ).buffer,
				};
			} ),
		};
		const preview = await previewFirst( job( [ 'done', 'queued' ] ), {
			api,
			worker,
			key: '2026/11/f1.jpg',
		} );
		expect( preview.item.id ).toBe( 2 );
		expect( preview.original.size ).toBe( 3 );
		expect( preview.original.type ).toBe( 'image/jpeg' );
		expect( preview.file.size ).toBe( 1 );
		expect( api.result ).not.toHaveBeenCalled();
	} );

	it( 'never falls back to another size than the main file', async () => {
		const api = fakeApi();
		await expect(
			previewFirst( job( [ 'queued', 'queued' ] ), {
				api,
				worker: optimizedWorker(),
				key: '2026/11/main.jpg',
			} )
		).rejects.toThrow( 'cannot be previewed' );
		expect( api.source ).not.toHaveBeenCalled();
	} );

	it( 'posts the previewed result instead of optimizing again', async () => {
		const api = fakeApi();
		const worker = optimizedWorker();
		const file = new Blob( [ new Uint8Array( [ 7, 7 ] ) ] );
		await runJob( job(), {
			api,
			worker,
			support: supported,
			prepared: new Map( [
				[ 1, { report: { outcome: 'optimized' }, file } ],
			] ),
		} );
		expect( api.posted[ 0 ].file ).toBe( file );
		expect( worker.optimize ).toHaveBeenCalledTimes( 1 );
		expect( api.source ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'splitResult', () => {
	it( 'drops the bytes from skipped results', () => {
		const { report, file } = splitResult( {
			type: 'result',
			id: 1,
			outcome: 'skipped',
			reason: 'not-smaller',
			output: new ArrayBuffer( 4 ),
		} );
		expect( file ).toBeNull();
		expect( report ).toEqual( {
			outcome: 'skipped',
			reason: 'not-smaller',
		} );
	} );
} );

describe( 'createWorkerClient', () => {
	class FakeWorker extends EventTarget {
		static instances = [];
		constructor( url ) {
			super();
			this.url = url;
			this.terminated = false;
			FakeWorker.instances.push( this );
		}
		postMessage( message, transfer ) {
			this.last = { message, transfer };
		}
		reply( data ) {
			this.dispatchEvent( new MessageEvent( 'message', { data } ) );
		}
		terminate() {
			this.terminated = true;
		}
	}

	it( 'matches replies by id and replaces a crashed worker', async () => {
		const client = createWorkerClient( {
			workerUrl: '/w.js',
			codecBase: '/codecs/',
			Worker: FakeWorker,
		} );
		const source = new ArrayBuffer( 2 );
		const pending = client.optimize( source, { a: 1 } );
		const [ first ] = FakeWorker.instances;
		expect( first.last.message ).toMatchObject( {
			type: 'optimize',
			codecBase: '/codecs/',
			options: { a: 1 },
		} );
		expect( first.last.transfer ).toEqual( [ source ] );
		first.reply( { id: first.last.message.id, outcome: 'skipped' } );
		await expect( pending ).resolves.toMatchObject( {
			outcome: 'skipped',
		} );

		const crash = client.optimize( new ArrayBuffer( 1 ), {} );
		const error = new Event( 'error' );
		error.message = 'boom';
		first.dispatchEvent( error );
		await expect( crash ).rejects.toThrow( 'boom' );
		expect( first.terminated ).toBe( true );

		client.optimize( new ArrayBuffer( 1 ), {} ).catch( () => {} );
		expect( FakeWorker.instances ).toHaveLength( 2 );
		client.terminate();
	} );
} );
