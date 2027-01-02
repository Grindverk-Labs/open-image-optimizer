/**
 * A proxy for the Firefox and WebKit projects that only reaches the site
 * under test. Their own lookup of a `.local` name stalls on macOS (Firefox
 * for 35 s, WebKit for good), while Node resolves it the way curl does. It
 * forwards http requests and https tunnels to the site's host and refuses
 * every other host, so nothing leaves the machine through it.
 */
import http from 'node:http';
import net from 'node:net';

/** The port the browsers are configured with (playwright.config.mjs). */
export const PROXY_PORT = Number( process.env.OO_PROXY_PORT || 47680 );

/**
 * Starts the proxy.
 *
 * @param {string} baseURL The site under test.
 * @return {Promise<() => Promise<void>>} Resolves to a function that stops it.
 */
export async function startSiteProxy( baseURL ) {
	const site = new URL( baseURL ).hostname;
	const sockets = new Set();

	const server = http.createServer( ( req, res ) => {
		let url;
		try {
			url = new URL( req.url );
		} catch {
			res.writeHead( 400 ).end();
			return;
		}
		if ( url.hostname !== site ) {
			res.writeHead( 502 ).end();
			return;
		}
		const upstream = http.request(
			{
				host: url.hostname,
				port: url.port || 80,
				method: req.method,
				path: url.pathname + url.search,
				headers: req.headers,
			},
			( reply ) => {
				res.writeHead( reply.statusCode, reply.headers );
				reply.pipe( res );
			}
		);
		upstream.on( 'error', () => res.destroy() );
		req.pipe( upstream );
	} );

	server.on( 'connect', ( req, client, head ) => {
		const target = new URL( `https://${ req.url }` );
		if ( target.hostname !== site ) {
			client.end( 'HTTP/1.1 502 Bad Gateway\r\n\r\n' );
			return;
		}
		const port = Number( target.port ) || 443;
		const upstream = net.connect( port, target.hostname, () => {
			client.write( 'HTTP/1.1 200 Connection Established\r\n\r\n' );
			upstream.write( head );
			upstream.pipe( client );
			client.pipe( upstream );
		} );
		const close = () => {
			upstream.destroy();
			client.destroy();
		};
		upstream.on( 'error', close );
		client.on( 'error', close );
	} );

	server.on( 'connection', ( socket ) => {
		sockets.add( socket );
		// A browser may drop any connection, also one being refused; unhandled,
		// that would end the whole test run.
		socket.on( 'error', () => socket.destroy() );
		socket.on( 'close', () => sockets.delete( socket ) );
	} );

	await new Promise( ( resolve, reject ) => {
		server.once( 'error', reject );
		server.listen( PROXY_PORT, '127.0.0.1', resolve );
	} );

	return () =>
		new Promise( ( resolve ) => {
			sockets.forEach( ( socket ) => socket.destroy() );
			server.close( () => resolve() );
		} );
}
