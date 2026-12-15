/**
 * Browser throughput of a bulk run on a large library (pre-audit plan,
 * step 4). Run on a throwaway compat site, never on the dev site: it starts
 * a bulk run over every image, keeps the Bulk page open for a while, then
 * cancels the run.
 *
 *   WP_PATH=<site> WP_BASE_URL=<url> node tests/perf/bulk-throughput.mjs [minutes]
 *
 * Prints one JSON object: images and files finished per minute, the run's
 * counts, and how long the Bulk page took to show the run.
 */
import { chromium } from '@playwright/test';

import { authCookies, wp, wpJson } from '../e2e/wp.mjs';

const minutes = Number( process.argv[ 2 ] || 5 );
const base = process.env.WP_BASE_URL;
if ( ! base || ! process.env.WP_PATH ) {
	throw new Error( 'Set WP_PATH and WP_BASE_URL to a compat site.' );
}

const admin = wp(
	'eval',
	"echo get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;"
);
const run = wpJson(
	`wp_set_current_user( ${ admin } ); echo wp_json_encode( OpenOptimizer\\Bulk\\BulkService::start( ${ admin }, 'all', array(), array() ) );`
);
const counts = () =>
	wpJson(
		`$run = OpenOptimizer\\Bulk\\BulkRepository::run( ${ run.id } ); echo wp_json_encode( OpenOptimizer\\Bulk\\BulkRepository::counts( ${ run.id } ) + array( 'files_done' => $run['files_done'], 'files_skipped' => $run['files_skipped'], 'versions_made' => $run['versions_made'] ?? 0 ) );`
	);

// The run is cancelled however this ends: an active run would stop the next
// measurement on the site from starting one.
let browser, shown, start, end, elapsed;
try {
	browser = await chromium.launch();
	const context = await browser.newContext( { baseURL: base } );
	await context.addCookies( authCookies( admin ) );
	const page = await context.newPage();
	const opened = Date.now();
	await page.goto( '/wp-admin/upload.php?page=open-optimizer-bulk' );
	await page
		.getByText( /Optimizing|images/i )
		.first()
		.waitFor( { timeout: 120000 } );
	shown = ( Date.now() - opened ) / 1000;

	start = counts();
	const began = Date.now();
	await page.waitForTimeout( minutes * 60 * 1000 );
	end = counts();
	elapsed = ( Date.now() - began ) / 60000;
} finally {
	await browser?.close();
	wp(
		'eval',
		`OpenOptimizer\\Bulk\\BulkService::cancel( ${ run.id } ); echo 'null';`
	);
}

// The result is this script's output.
// eslint-disable-next-line no-console
const print = ( value ) => console.log( value );
const finished = ( c ) => c.done + c.skipped + c.failed;
print(
	JSON.stringify(
		{
			images: run.total ?? null,
			minutes: Number( elapsed.toFixed( 2 ) ),
			page_shown_seconds: shown,
			images_per_minute: Number(
				( ( finished( end ) - finished( start ) ) / elapsed ).toFixed(
					1
				)
			),
			files_per_minute: Number(
				(
					( end.files_done +
						end.files_skipped -
						start.files_done -
						start.files_skipped ) /
					elapsed
				).toFixed( 1 )
			),
			start,
			end,
		},
		null,
		2
	)
);
