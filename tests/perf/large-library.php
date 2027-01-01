<?php
/**
 * Server-side measurements on a large library (pre-audit plan, step 4). Run
 * on a throwaway compat site filled with `bin/compat fill`, never on the dev
 * site: it starts, prepares and cancels a bulk run over every image.
 *
 * Usage: `wp --path=<site> eval-file tests/perf/large-library.php [mark-optimized]`.
 *
 * With `mark-optimized`, every file is first recorded as optimized with the
 * current settings and no original kept, without touching it: a bulk run with
 * WebP versions on then makes only the versions (the version-only path), as on a
 * library optimized before versions were turned on.
 *
 * Prints one JSON object: the timings (seconds), peak memory (MB), REST
 * response times and sizes, and database row counts.
 *
 * @package OpenOptimizer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Counting rows for the measurements.

use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Bulk\BulkService;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;

if ( ! defined( 'WP_CLI' ) ) {
	exit;
}

// Plain decimals in the JSON.
ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- A measurement tool's own output.

global $wpdb;
$open_optimizer_admin = (int) get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
)[0];
wp_set_current_user( $open_optimizer_admin );
$open_optimizer_out = array(
	'wordpress' => get_bloginfo( 'version' ),
	'images'    => (int) wp_count_posts( 'attachment' )->inherit,
	'webp'      => in_array( 'webp', OpenOptimizer\Media\Versions::enabled(), true ),
);

/**
 * Times a callback.
 *
 * @param callable $call Work.
 * @return array{0: mixed, 1: float} Its result and the seconds it took.
 */
function open_optimizer_timed( callable $call ): array {
	$start  = microtime( true );
	$result = $call();
	return array( $result, round( microtime( true ) - $start, 3 ) );
}

if ( in_array( 'mark-optimized', $args, true ) ) {
	$open_optimizer_options                       = JobService::worker_options();
	list( , $open_optimizer_out['mark_seconds'] ) = open_optimizer_timed(
		static function () use ( $open_optimizer_options ): void {
			foreach ( BulkRepository::all_supported_ids() as $id ) {
				foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
					State::record_file(
						$id,
						$key,
						array(
							'source_bytes'    => $file['bytes'] ?? 0,
							'optimized_bytes' => $file['bytes'] ?? 0,
							'optimized_sha1'  => $file['fingerprint'],
							'settings_hash'   => JobService::settings_hash( $open_optimizer_options, (string) $file['mime'] ),
						)
					);
				}
				wp_cache_flush_runtime();
			}
		}
	);
}

// Starting a run over every image: the scan for supported images.
list( $open_optimizer_run, $open_optimizer_out['start_seconds'] ) = open_optimizer_timed(
	static fn() => BulkService::start( $open_optimizer_admin, 'all', array(), array() )
);
if ( is_wp_error( $open_optimizer_run ) ) {
	WP_CLI::error( $open_optimizer_run->get_error_message() );
}

// Preparing every image, as the runner's advance requests would.
$open_optimizer_calls                            = 0;
$open_optimizer_slow                             = 0.0;
$open_optimizer_before                           = memory_get_peak_usage();
list( , $open_optimizer_out['prepare_seconds'] ) = open_optimizer_timed(
	static function () use ( $open_optimizer_admin, &$open_optimizer_calls, &$open_optimizer_slow ): void {
		do {
			list( $step, $seconds ) = open_optimizer_timed( static fn() => BulkService::advance( $open_optimizer_admin ) );
			++$open_optimizer_calls;
			$open_optimizer_slow = max( $open_optimizer_slow, $seconds );
			wp_cache_flush_runtime();
		} while ( ! is_wp_error( $step ) && $step['waiting'] > 0 );
	}
);
$open_optimizer_out['advance_calls']             = $open_optimizer_calls;
$open_optimizer_out['slowest_advance']           = round( $open_optimizer_slow, 3 );
$open_optimizer_out['peak_memory_mb']            = round( memory_get_peak_usage() / 1048576, 1 );
$open_optimizer_out['prepare_memory_delta']      = round( ( memory_get_peak_usage() - $open_optimizer_before ) / 1048576, 1 );

// What the screens ask for while such a run is open.
foreach (
	array(
		'bulk'      => array( '/open-optimizer/v1/bulk', array() ),
		'queue_all' => array( '/open-optimizer/v1/queue', array( 'scope' => 'all' ) ),
		'logs'      => array( '/open-optimizer/v1/logs', array() ),
	) as $open_optimizer_name => list( $open_optimizer_route, $open_optimizer_params )
) {
	$open_optimizer_request = new WP_REST_Request( 'GET', $open_optimizer_route );
	foreach ( $open_optimizer_params as $open_optimizer_key => $open_optimizer_value ) {
		$open_optimizer_request->set_param( $open_optimizer_key, $open_optimizer_value );
	}
	list( $open_optimizer_response, $open_optimizer_seconds ) = open_optimizer_timed( static fn() => rest_do_request( $open_optimizer_request ) );
	$open_optimizer_out['rest'][ $open_optimizer_name ]       = array(
		'status'  => $open_optimizer_response->get_status(),
		'seconds' => $open_optimizer_seconds,
		'kb'      => round( strlen( (string) wp_json_encode( $open_optimizer_response->get_data() ) ) / 1024, 1 ),
	);
}

$open_optimizer_counts        = BulkRepository::counts( (int) $open_optimizer_run['id'] );
$open_optimizer_items         = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . JobRepository::table( 'opimop_job_items' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name.
$open_optimizer_out['run']    = array(
	'images_queued'  => $open_optimizer_counts['queued'],
	'images_done'    => $open_optimizer_counts['done'],
	'images_skipped' => $open_optimizer_counts['skipped'],
	'jobs'           => count( BulkRepository::active_job_ids( (int) $open_optimizer_run['id'] ) ),
	'job_items'      => $open_optimizer_items,
);
$open_optimizer_versions_only = 0;
foreach ( BulkRepository::active_job_ids( (int) $open_optimizer_run['id'] ) as $open_optimizer_job ) {
	$open_optimizer_versions_only += count( (array) ( JobRepository::job( $open_optimizer_job )['options']['versionsOnly'] ?? array() ) );
}
$open_optimizer_out['run']['version_only_files'] = $open_optimizer_versions_only;

// Leave the site as it was: no run open.
list( , $open_optimizer_out['cancel_seconds'] ) = open_optimizer_timed( static fn() => BulkService::cancel( (int) $open_optimizer_run['id'] ) );

WP_CLI::log( (string) wp_json_encode( $open_optimizer_out, JSON_PRETTY_PRINT ) );
