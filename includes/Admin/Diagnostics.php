<?php
/**
 * Site Health info section and the browser report.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Admin;

use OpenOptimizer\Originals\ExposureProbe;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Bulk\BulkRepository;
use OpenOptimizer\Install\Migrations;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Settings\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Counting rows in the plugin's own tables.

/**
 * Adds an "Image Optimizer" section to Tools › Site Health › Info, so
 * "Copy site info to clipboard" gives a report everything needed to
 * reproduce a problem. Nothing is sent anywhere: the user copies it.
 *
 * The browser part comes from the runner, which reports its capability
 * check once per session (POST open-optimizer/v1/diagnostics/browser); the
 * last report is kept per user and site.
 */
final class Diagnostics {

	/** Section key in debug_information. */
	public const SECTION = 'open-optimizer';

	/** User option (per site) holding the last browser report. */
	public const BROWSER_OPTION = 'open_optimizer_browser';

	/** Days of log outcomes the section counts. */
	private const LOG_DAYS = 30;

	/**
	 * Hooks the section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add_section' ) );
	}

	/**
	 * Filter callback for debug_information.
	 *
	 * @param array<string, mixed> $info Sections.
	 * @return array<string, mixed>
	 */
	public static function add_section( array $info ): array {
		$info[ self::SECTION ] = array(
			'label'  => __( 'Image Optimizer', 'open-image-optimizer' ),
			'fields' => self::fields(),
		);
		return $info;
	}

	/**
	 * The section's fields: settings, originals, queue, bulk run, recent
	 * outcomes and the current user's browser. The server's image editors
	 * and PHP limits are in WordPress's own sections. While an update is
	 * pending only the version, with where the update stands: the rest
	 * reads data in a shape the code may not know.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields(): array {
		$version = array(
			'label' => __( 'Version', 'open-image-optimizer' ),
			'value' => OPEN_OPTIMIZER_VERSION . ' (schema ' . Migrations::stored() . ( Migrations::paused() ? ', ' . Migrations::state() . ( '' === Migrations::last_error() ? '' : ': ' . Migrations::last_error() ) : '' ) . ')',
		);
		if ( Migrations::paused() ) {
			return array( 'version' => $version );
		}
		$s      = Settings::get();
		$yes_no = static fn( bool $value ): array => array(
			'value' => $value ? __( 'Yes', 'open-image-optimizer' ) : __( 'No', 'open-image-optimizer' ),
			'debug' => $value ? 'yes' : 'no',
		);

		$embedded = $s['metadata']['embedded'];
		$default  = Settings::metadata_defaults()['embedded'];
		$fields   = array(
			'version'            => $version,
			'setup_complete'     => array( 'label' => __( 'Setup confirmed', 'open-image-optimizer' ) ) + $yes_no( (bool) $s['setup_complete'] ),
			'automatic'          => array( 'label' => __( 'Optimize new uploads', 'open-image-optimizer' ) ) + $yes_no( (bool) $s['automatic'] ),
			'keep_originals'     => array( 'label' => __( 'Keep originals', 'open-image-optimizer' ) ) + $yes_no( (bool) $s['keep_originals'] ),
			'quality'            => array(
				'label' => __( 'Quality', 'open-image-optimizer' ),
				'value' => sprintf( 'JPEG %d, WebP %d, PNG lossy %d', $s['quality']['jpeg'], $s['quality']['webp'], $s['quality']['png_lossy'] ),
			),
			'metadata'           => array(
				'label' => __( 'Metadata', 'open-image-optimizer' ),
				'value' => sprintf(
					'%s, ICC %s, %s, attachment meta: %s',
					$s['metadata']['mode'],
					$s['metadata']['keep_icc'] ? 'kept' : 'stripped',
					$embedded === $default ? 'default keep-list' : sprintf( 'custom keep-list (%d keys)', count( $embedded ) ),
					implode( ', ', $s['metadata']['attachment_meta'] )
				),
			),
			'max_size'           => array(
				'label' => __( 'Largest image', 'open-image-optimizer' ),
				'value' => array(
					'default' => 'WordPress default',
					'custom'  => $s['max_size']['px'] . ' px',
					'off'     => 'not scaled',
				)[ $s['max_size']['mode'] ],
			),
			'limits'             => array(
				'label' => __( 'Limits', 'open-image-optimizer' ),
				'value' => sprintf( '%s, %d MP', size_format( $s['limits']['max_bytes'] ), $s['limits']['max_megapixels'] ),
			),
			'log_retention'      => array(
				'label' => __( 'Log retention', 'open-image-optimizer' ),
				'value' => $s['log_retention']['max_days']
					? sprintf( '%d records, %d days', $s['log_retention']['max_records'], $s['log_retention']['max_days'] )
					: sprintf( '%d records, no age limit', $s['log_retention']['max_records'] ),
			),
			'capabilities'       => array(
				'label' => __( 'Capabilities', 'open-image-optimizer' ),
				'value' => self::pairs( $s['capabilities'] ),
			),
			'uninstall'          => array(
				'label' => __( 'Removed on uninstall', 'open-image-optimizer' ),
				'value' => self::uninstall_choices( $s['uninstall'] ),
			),
			'originals_location' => array(
				'label' => __( 'Originals location', 'open-image-optimizer' ),
				'value' => self::originals_source(),
			),
			// The path holds the folder's random name: not for copying.
			'originals_dir'      => array(
				'label'   => __( 'Originals folder', 'open-image-optimizer' ),
				'value'   => OriginalStore::dir(),
				'private' => true,
			),
			'originals_usage'    => array(
				'label' => __( 'Original images use', 'open-image-optimizer' ),
				'value' => size_format( OriginalStore::usage() ),
				'debug' => OriginalStore::usage(),
			),
			'originals_unlisted' => self::unlisted(),
			'originals_exposure' => array(
				'label' => __( 'Last privacy check of the originals', 'open-image-optimizer' ),
				'value' => self::exposure(),
			),
		);
		return $fields + self::queue_fields() + array(
			'browser' => array(
				'label' => __( 'Your browser', 'open-image-optimizer' ),
				'value' => self::browser( get_current_user_id() ),
			),
		);
	}

	/**
	 * Queue, bulk run and log fields. A null `debug` copies the value.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function queue_fields(): array {
		global $wpdb;
		$jobs = JobRepository::table( 'opimop_jobs' );
		$log  = JobRepository::table( 'opimop_log' );

		$by_status = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$jobs} WHERE status IN ('held','queued','running','paused') GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		$oldest    = $wpdb->get_var( "SELECT MIN(created_at) FROM {$jobs} WHERE status = 'queued'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		$outcomes  = $wpdb->get_results( $wpdb->prepare( "SELECT outcome, reason, COUNT(*) AS n FROM {$log} WHERE created_at >= %s GROUP BY outcome, reason ORDER BY outcome, n DESC", gmdate( 'Y-m-d H:i:s', time() - self::LOG_DAYS * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.

		$counts = array();
		foreach ( (array) $by_status as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		$recent = array();
		foreach ( (array) $outcomes as $row ) {
			$recent[ $row['outcome'] . ( '' === $row['reason'] ? '' : ' (' . $row['reason'] . ')' ) ] = (int) $row['n'];
		}
		$run = BulkRepository::active_run();

		return array(
			'queue'      => array(
				'label' => __( 'Unfinished jobs', 'open-image-optimizer' ),
				'value' => $counts ? self::pairs( $counts ) : __( 'None', 'open-image-optimizer' ),
				'debug' => $counts ? null : 'none',
			),
			'queue_age'  => array(
				'label' => __( 'Oldest queued job', 'open-image-optimizer' ),
				'value' => $oldest ? human_time_diff( (int) strtotime( $oldest . ' UTC' ) ) : __( 'None', 'open-image-optimizer' ),
				'debug' => $oldest ? ( time() - (int) strtotime( $oldest . ' UTC' ) ) . ' s' : 'none',
			),
			'bulk'       => array(
				'label' => __( 'Bulk run', 'open-image-optimizer' ),
				'value' => $run ? sprintf( '%s, %d images, %d files done, %d skipped, %d failed', $run['status'], $run['total'], $run['files_done'], $run['files_skipped'], $run['files_failed'] ) : __( 'None', 'open-image-optimizer' ),
				'debug' => $run ? null : 'none',
			),
			'log_recent' => array(
				/* translators: %d: number of days. */
				'label' => sprintf( __( 'Log outcomes, last %d days', 'open-image-optimizer' ), self::LOG_DAYS ),
				'value' => $recent ? self::pairs( $recent ) : __( 'None', 'open-image-optimizer' ),
				'debug' => $recent ? null : 'none',
			),
		);
	}

	/**
	 * Where the originals folder comes from.
	 */
	private static function originals_source(): string {
		if ( has_filter( 'open_optimizer_originals_dir' ) ) {
			return 'open_optimizer_originals_dir filter';
		}
		if ( '' !== OriginalStore::constant_dir() ) {
			return 'OPEN_OPTIMIZER_ORIGINALS_DIR constant';
		}
		return 'uploads (default)';
	}

	/**
	 * Files in the originals folder that no image refers to. Counted for
	 * the user to look into; the plugin doesn't delete them.
	 *
	 * @return array<string, mixed>
	 */
	private static function unlisted(): array {
		$found = OriginalStore::unreferenced();
		if ( null === $found ) {
			return array(
				'label' => __( 'Originals no image refers to', 'open-image-optimizer' ),
				'value' => __( 'Unknown: the folder can\'t be read', 'open-image-optimizer' ),
				'debug' => 'unknown (unreadable)',
			);
		}
		return array(
			'label' => __( 'Originals no image refers to', 'open-image-optimizer' ),
			'value' => $found['files']
				/* translators: 1: number of files, 2: size such as "2 MB". */
				? sprintf( _n( '%1$d file, %2$s', '%1$d files, %2$s', $found['files'], 'open-image-optimizer' ), $found['files'], size_format( $found['bytes'] ) )
				: __( 'None', 'open-image-optimizer' ),
			'debug' => $found['files'] ? sprintf( '%d files, %d bytes', $found['files'], $found['bytes'] ) : 'none',
		);
	}

	/**
	 * The last privacy check of the originals, which Site Health's status tests and
	 * the settings screen run; this section doesn't run one.
	 */
	private static function exposure(): string {
		$last = ExposureProbe::last();
		if ( ! $last ) {
			return 'not checked yet';
		}
		return sprintf( '%s, %s UTC', $last['status'], gmdate( 'Y-m-d H:i', $last['checked_at'] ) );
	}

	/**
	 * Saves a user's browser report for this site.
	 *
	 * @param int                  $user_id User ID.
	 * @param array<string, mixed> $report  supported, missing, cores, user_agent.
	 * @return array<string, mixed> What was saved, with reported_at.
	 */
	public static function save_browser( int $user_id, array $report ): array {
		$saved = array(
			'supported'   => (bool) $report['supported'],
			'missing'     => array_values( array_map( 'sanitize_text_field', (array) $report['missing'] ) ),
			'cores'       => max( 0, min( 1024, (int) $report['cores'] ) ),
			'user_agent'  => substr( sanitize_text_field( (string) $report['user_agent'] ), 0, 300 ),
			'reported_at' => time(),
		);
		update_user_option( $user_id, self::BROWSER_OPTION, $saved );
		return $saved;
	}

	/**
	 * A user's last browser report on this site, as one line.
	 *
	 * @param int $user_id User ID.
	 */
	public static function browser( int $user_id ): string {
		$report = get_user_option( self::BROWSER_OPTION, $user_id );
		if ( ! is_array( $report ) ) {
			return 'no report yet (open any admin page)';
		}
		return sprintf(
			'%s; %s; %d cores; %s UTC',
			$report['user_agent'],
			$report['supported'] ? 'supported' : 'not supported, missing ' . implode( ', ', $report['missing'] ),
			$report['cores'],
			gmdate( 'Y-m-d H:i', (int) $report['reported_at'] )
		);
	}

	/**
	 * Removes every user's browser report for this site.
	 */
	public static function delete_browser_reports(): void {
		global $wpdb;
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . self::BROWSER_OPTION, '', true );
	}

	/**
	 * What uninstalling removes, by choice name: "restore" when the images are
	 * put back first, "originals" when the originals go, then the data.
	 *
	 * @param array<string, mixed> $uninstall Uninstall choices.
	 */
	private static function uninstall_choices( array $uninstall ): string {
		$names = array(
			'keep'    => array(),
			'delete'  => array( 'originals' ),
			'restore' => array( 'restore', 'originals' ),
		)[ $uninstall['images'] ] ?? array();
		unset( $uninstall['images'] );
		return implode( ', ', array_merge( $names, array_keys( array_filter( $uninstall ) ) ) );
	}

	/**
	 * "key: value" pairs on one line.
	 *
	 * @param array<string, mixed> $pairs Pairs.
	 */
	private static function pairs( array $pairs ): string {
		return implode(
			', ',
			array_map( static fn( $key, $value ): string => "$key: $value", array_keys( $pairs ), $pairs )
		);
	}
}
