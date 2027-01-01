<?php
/**
 * Bringing a site's stored data up to the current schema.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Install;

use OpenOptimizer\Capabilities;
use OpenOptimizer\Media\State;
use OpenOptimizer\Plugin;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Queue\UploadHook;
use OpenOptimizer\Settings\Settings;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's code knows only the current shape of its data. This class
 * is the only place that knows older shapes: numbered steps that convert a
 * site's data, run before anything else on the site uses it
 * (notes/upgrades.md).
 *
 * A site whose stored schema isn't the code's is paused: the plugin's REST
 * routes answer 503 and new uploads wait. Steps run in batches, on admin
 * and REST requests and from WP-Cron, one request at a time, and the schema
 * version moves forward after each finished step. When the last one is
 * done, the tables get their current shape, and images uploaded meanwhile
 * are queued for optimization.
 *
 * Nothing fires when a plugin is updated (core reactivates it silently), so
 * the stored version is compared with the code's on each request.
 */
final class Migrations {

	/**
	 * Steps by the schema version they bring a site to. Each takes a cursor
	 * (null at first) and returns true when done, or the cursor to resume
	 * from. A step can run more than once and must give the same result.
	 * Steps are never deleted: a site updates straight from any release since
	 * 0.9.9, however many it skipped.
	 *
	 * @var array<int, callable(mixed): (true|mixed)>
	 */
	public const STEPS = array(
		9  => array( self::class, 'keep_list' ),
		10 => array( self::class, 'bulk_run_columns' ),
		11 => array( self::class, 'versions' ),
		12 => array( self::class, 'hash_per_format' ),
		13 => array( self::class, 'metadata_settings' ),
		14 => array( self::class, 'restore_hold' ),
		15 => array( self::class, 'table_prefix' ),
	);

	/** Rows a data step reads per batch. */
	private const BATCH = 500;

	/** Table names used before step 15 renamed them to `opimop_*`. */
	private const PRE_15_TABLES = array( 'oo_jobs', 'oo_job_items', 'oo_log', 'oo_bulk_runs', 'oo_bulk_items' );

	/** How many qualities step 12 tries for each format. */
	private const QUALITIES = 25;

	/**
	 * The oldest schema there are steps from (0.9.9). Never raised: only early
	 * test releases stored an older one.
	 */
	public const OLDEST = 8;

	/** Progress of the steps: { step, cursor, started_at, last_error }. */
	public const OPTION = 'open_optimizer_migration';

	/** WP-Cron event that runs steps when no admin or REST request does. */
	public const HOOK = 'open_optimizer_migrate';

	/** How long one request spends on steps, in seconds. */
	private const SECONDS = 2.0;

	/** Uploads from a pause still to be queued: { since, after }. */
	public const CATCH_UP = 'open_optimizer_catch_up';

	/** WP-Cron event that queues them, a batch at a time. */
	public const CATCH_UP_HOOK = 'open_optimizer_catch_up';

	/** Images looked at per catch-up batch. */
	private const CATCH_UP_BATCH = 50;

	/**
	 * How long before a pause began the catch-up looks, in seconds: an upload
	 * started before the pause may have finished during it.
	 */
	private const CATCH_UP_MARGIN = 3600;

	/**
	 * Hooks the cron events, their scheduling, the REST gate and the notice.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( self::CATCH_UP_HOOK, array( self::class, 'catch_up' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'gate' ), 5, 3 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * The stored schema version, 0 on a site the plugin never installed on.
	 */
	public static function stored(): int {
		return (int) get_option( Installer::SCHEMA_OPTION, 0 );
	}

	/**
	 * Where the site's data stands against this code: current, behind (steps
	 * to run), too-old (older than OLDEST) or ahead (written by a newer
	 * release).
	 *
	 * @param int $target The schema the code expects.
	 */
	public static function state( int $target = Installer::SCHEMA_VERSION ): string {
		$stored = self::stored();
		if ( 0 === $stored || $target === $stored ) {
			return 'current';
		}
		if ( $stored > $target ) {
			return 'ahead';
		}
		return $stored < self::OLDEST ? 'too-old' : 'behind';
	}

	/**
	 * Whether the plugin pauses its own work on this site.
	 */
	public static function paused(): bool {
		return 'current' !== self::state();
	}

	/**
	 * Schedules a run when steps are left and none is scheduled, so sites
	 * updated without anyone opening wp-admin still finish (init).
	 */
	public static function schedule(): void {
		if ( 'behind' === self::state() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Runs the steps this site still needs, in order.
	 *
	 * Admin requests, REST requests and WP-Cron all call this, often at the
	 * same moment. A lock lets one of them do the work; the others return at
	 * once. It stops after about `$seconds`, even partway through a step, and
	 * the next call carries on from the last finished batch.
	 *
	 * After the last step, it gives the tables their current shape and stores
	 * the current version, which ends the pause. Images uploaded during the
	 * pause were not queued for optimization, so it also schedules a cron job
	 * that queues them (catch_up()).
	 *
	 * @param array<int, callable(mixed): mixed>|null $steps   Steps by version; STEPS by default.
	 * @param float                                   $seconds Time budget; 0 runs one batch.
	 */
	public static function run( ?array $steps = null, float $seconds = self::SECONDS ): void {
		$steps  = $steps ?? self::STEPS;
		$target = max( array_merge( array( Installer::SCHEMA_VERSION ), array_keys( $steps ) ) );
		if ( 'behind' !== self::state( $target ) ) {
			return;
		}
		Lock::with_key(
			'migrate',
			static function () use ( $steps, $target, $seconds ): void {
				self::run_locked( $steps, $target, microtime( true ) + $seconds );
			},
			0
		);
	}

	/**
	 * Runs steps; holds the migrate lock.
	 *
	 * @param array<int, callable(mixed): mixed> $steps    Steps by version.
	 * @param int                                $target   The version to reach.
	 * @param float                              $deadline Stop starting batches after this time.
	 */
	private static function run_locked( array $steps, int $target, float $deadline ): void {
		// Another request may have finished meanwhile.
		if ( 'behind' !== self::state( $target ) ) {
			return;
		}
		$progress = self::progress();
		ksort( $steps );
		foreach ( $steps as $version => $step ) {
			if ( $version <= self::stored() ) {
				continue;
			}
			$cursor = $version === $progress['step'] ? $progress['cursor'] : null;
			do {
				try {
					$result = $step( $cursor );
				} catch ( \Throwable $e ) {
					$progress['step']       = $version;
					$progress['cursor']     = $cursor;
					$progress['last_error'] = $e->getMessage();
					update_option( self::OPTION, $progress, false );
					return;
				}
				if ( true === $result ) {
					// The last version is stored once the tables have their
					// shape (below): stored now, a request that ended in between
					// would leave them behind for good. Its step runs again
					// then, which steps allow.
					if ( $version < $target ) {
						update_option( Installer::SCHEMA_OPTION, $version, true );
					}
					if ( '' !== $progress['last_error'] ) {
						$progress['last_error'] = '';
						update_option( self::OPTION, $progress, false );
					}
					break;
				}
				$cursor             = $result;
				$progress['step']   = $version;
				$progress['cursor'] = $cursor;
				update_option( self::OPTION, $progress, false );
			} while ( microtime( true ) < $deadline );
			if ( true !== $result ) {
				return; // Out of time; the next request or cron run resumes.
			}
		}
		Installer::tables();
		// Before the progress, which holds when the pause began, goes.
		self::start_catch_up( (int) $progress['started_at'] - self::CATCH_UP_MARGIN );
		update_option( Installer::SCHEMA_OPTION, $target, true );
		delete_option( self::OPTION );
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * The stored progress, started now if there is none.
	 *
	 * @return array{step: int, cursor: mixed, started_at: int, last_error: string}
	 */
	private static function progress(): array {
		$stored = get_option( self::OPTION );
		if ( is_array( $stored ) && isset( $stored['started_at'] ) ) {
			return array(
				'step'       => (int) ( $stored['step'] ?? 0 ),
				'cursor'     => $stored['cursor'] ?? null,
				'started_at' => (int) $stored['started_at'],
				'last_error' => (string) ( $stored['last_error'] ?? '' ),
			);
		}
		$progress = array(
			'step'       => 0,
			'cursor'     => null,
			'started_at' => time(),
			'last_error' => '',
		);
		update_option( self::OPTION, $progress, false );
		return $progress;
	}

	/**
	 * The last error a step raised, or ''.
	 */
	public static function last_error(): string {
		$stored = get_option( self::OPTION );
		return is_array( $stored ) ? (string) ( $stored['last_error'] ?? '' ) : '';
	}

	/**
	 * Starts queueing the uploads added since `$since` (catch_up()). One
	 * already under way, from an earlier pause, starts over from the earlier
	 * time.
	 *
	 * @param int $since Unix time.
	 */
	private static function start_catch_up( int $since ): void {
		$pending = get_option( self::CATCH_UP );
		if ( is_array( $pending ) && isset( $pending['since'] ) ) {
			$since = min( $since, (int) $pending['since'] );
		}
		update_option(
			self::CATCH_UP,
			array(
				'since' => $since,
				'after' => 0,
			),
			false
		);
		if ( ! wp_next_scheduled( self::CATCH_UP_HOOK ) ) {
			wp_schedule_single_event( time(), self::CATCH_UP_HOOK );
		}
	}

	/**
	 * Queues the uploads that arrived while the site was paused, a batch at
	 * a time (WP-Cron, after the steps): images added since shortly before
	 * the pause began, with no record yet. UploadHook decides as for any
	 * upload (automatic optimization on, setup confirmed, supported). Paused
	 * again, it waits: the next update's end starts it over.
	 */
	public static function catch_up(): void {
		global $wpdb;
		$pending = get_option( self::CATCH_UP );
		if ( ! is_array( $pending ) || ! isset( $pending['since'] ) || self::paused() ) {
			return;
		}
		$ids = array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Batched by ID; WP_Query has no ID > after.
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type LIKE %s AND post_date_gmt >= %s AND ID > %d ORDER BY ID LIMIT %d",
					$wpdb->esc_like( 'image/' ) . '%',
					gmdate( 'Y-m-d H:i:s', (int) $pending['since'] ),
					(int) ( $pending['after'] ?? 0 ),
					self::CATCH_UP_BATCH
				)
			)
		);
		foreach ( $ids as $id ) {
			$metadata = wp_get_attachment_metadata( $id, true );
			if ( is_array( $metadata ) && ! get_post_meta( $id, State::META, true ) ) {
				UploadHook::enqueue( $id, $metadata );
			}
		}
		if ( count( $ids ) < self::CATCH_UP_BATCH ) {
			delete_option( self::CATCH_UP );
			return;
		}
		$pending['after'] = end( $ids );
		update_option( self::CATCH_UP, $pending, false );
		wp_schedule_single_event( time(), self::CATCH_UP_HOOK );
	}

	/**
	 * Step 9: the metadata mode `whitelist` is now `keep-list`. Renames it in
	 * the settings, then, in batches: rewrites the settings hashes of files
	 * and declined versions made with the current settings (the mode is part
	 * of the hash, so they would look out of date to bulk runs), and renames
	 * it in the options of jobs and of log records.
	 *
	 * @param mixed $cursor Null at first, then { phase, after }.
	 * @return true|array{phase: string, after: int}
	 * @throws \RuntimeException When a table can't be read or updated; the step is tried again.
	 */
	public static function keep_list( $cursor ) {
		global $wpdb;
		if ( ! is_array( $cursor ) ) {
			$stored = get_option( Settings::OPTION );
			if ( is_array( $stored ) && 'whitelist' === ( $stored['metadata']['mode'] ?? null ) ) {
				$stored['metadata']['mode'] = 'keep-list';
				// Saved, or the hashes below would be matched against the old
				// mode and skipped.
				self::check_write( update_option( Settings::OPTION, $stored ) );
			}
			return array(
				'phase' => 'meta',
				'after' => 0,
			);
		}

		$after = (int) $cursor['after'];
		if ( 'meta' === $cursor['phase'] ) {
			$hashes = self::keep_list_hashes();
			$rows   = array();
			if ( $hashes ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id LIMIT %d", State::META, $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::check_read();
			}
			if ( ! $rows ) {
				return array(
					'phase' => 'jobs',
					'after' => 0,
				);
			}
			foreach ( $rows as $row ) {
				$state = maybe_unserialize( $row->meta_value );
				if ( is_array( $state ) && self::rehash( $state, $hashes ) ) {
					self::check_write( update_post_meta( (int) $row->post_id, State::META, $state ) );
				}
			}
			return array(
				'phase' => 'meta',
				'after' => (int) end( $rows )->meta_id,
			);
		}

		// Job options and log settings are JSON with the mode in one place.
		$jobs = 'jobs' === $cursor['phase'];
		$last = self::replace_batch( self::pre_prefix_table( $jobs ? 'jobs' : 'log' ), array( $jobs ? 'options' : 'settings' => array( '"mode":"whitelist"' => '"mode":"keep-list"' ) ), $after );
		if ( null === $last ) {
			return $jobs
				? array(
					'phase' => 'log',
					'after' => 0,
				)
				: true;
		}
		return array(
			'phase' => $cursor['phase'],
			'after' => $last,
		);
	}

	/**
	 * Throws when the query just run failed. A failed read returns no rows,
	 * which a step would take for the end of a table and finish with rows
	 * left; thrown, the step is tried again from the same cursor.
	 *
	 * @throws \RuntimeException With the database's error.
	 */
	private static function check_read(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( $wpdb->last_error ) );
		}
	}

	/**
	 * Throws when a write failed, so the step is tried again from the same
	 * cursor instead of going past what wasn't saved. Only for writes that
	 * change something: update_option() and update_post_meta() also return
	 * false for a value that is already saved.
	 *
	 * @param mixed $result What the write returned.
	 * @throws \RuntimeException With the database's error.
	 */
	private static function check_write( $result ): void {
		global $wpdb;
		if ( false === $result ) {
			throw new \RuntimeException( '' !== $wpdb->last_error ? esc_html( $wpdb->last_error ) : esc_html__( 'A change couldn’t be saved.', 'open-image-optimizer' ) );
		}
	}

	/**
	 * The settings hashes step 9 replaces: for the current settings, with lossy
	 * PNG off and on, the hash 0.9.9 stored (mode `whitelist`) => the hash with
	 * `keep-list`. Built here, not with JobService::worker_options(), so that
	 * a later change to the worker options can't change what this step
	 * matches. Empty when the mode isn't `keep-list`: the hashes don't change.
	 *
	 * @return array<string, string>
	 */
	private static function keep_list_hashes(): array {
		$s = Settings::get();
		if ( 'keep-list' !== $s['metadata']['mode'] ) {
			return array();
		}
		$hashes  = array();
		$quality = array_map( 'intval', $s['quality'] );
		foreach ( array( false, true ) as $png_lossy ) {
			$hashes[ self::whole_hash( $quality, $png_lossy, 'whitelist' ) ] = self::whole_hash( $quality, $png_lossy, 'keep-list' );
		}
		return $hashes;
	}

	/**
	 * The settings hash releases before schema 12 stored: one over every
	 * worker option. With the effective metadata settings (default or
	 * filtered, except the mode) and limits.
	 *
	 * @param array<string, int> $quality   { jpeg, webp, png_lossy }.
	 * @param bool               $png_lossy Lossy PNG.
	 * @param string             $mode      Metadata mode.
	 */
	private static function whole_hash( array $quality, bool $png_lossy, string $mode ): string {
		$limits = Settings::get()['limits'];
		return md5(
			(string) wp_json_encode(
				array(
					'quality'  => array(
						'jpeg'      => $quality['jpeg'],
						'webp'      => $quality['webp'],
						'png_lossy' => $quality['png_lossy'],
					),
					'pngLossy' => $png_lossy,
					'metadata' => self::metadata_options( $mode ),
					'limits'   => array(
						'maxBytes'      => (int) $limits['max_bytes'],
						'maxMegapixels' => (int) $limits['max_megapixels'],
					),
				)
			)
		);
	}

	/**
	 * The metadata part of the hashed options, from the effective settings
	 * (default or filtered).
	 *
	 * @param string $mode Metadata mode.
	 * @return array<string, mixed>
	 */
	private static function metadata_options( string $mode ): array {
		$metadata = Settings::get()['metadata'];
		return array(
			'mode'     => $mode,
			'keepIcc'  => (bool) $metadata['keep_icc'],
			'embedded' => array_values( (array) $metadata['embedded'] ),
		);
	}

	/**
	 * Replaces the settings hashes in an attachment's state, in files and in
	 * declined versions.
	 *
	 * @param array<string, mixed>  $state  The `_open_optimizer` meta.
	 * @param array<string, string> $hashes Old hash => new hash.
	 * @return bool Whether anything changed.
	 */
	private static function rehash( array &$state, array $hashes ): bool {
		$changed = false;
		$swap    = static function ( &$entry ) use ( $hashes, &$changed ): void {
			$hash = is_array( $entry ) ? ( $entry['settings_hash'] ?? null ) : null;
			if ( is_string( $hash ) && isset( $hashes[ $hash ] ) ) {
				$entry['settings_hash'] = $hashes[ $hash ];
				$changed                = true;
			}
		};
		if ( isset( $state['files'] ) && is_array( $state['files'] ) ) {
			foreach ( $state['files'] as &$file ) {
				$swap( $file );
			}
			unset( $file );
		}
		if ( isset( $state['declined'] ) && is_array( $state['declined'] ) ) {
			foreach ( $state['declined'] as &$formats ) {
				if ( is_array( $formats ) ) {
					foreach ( $formats as &$entry ) {
						$swap( $entry );
					}
					unset( $entry );
				}
			}
			unset( $formats );
		}
		return $changed;
	}

	/**
	 * Step 10: the bulk run columns `copies_made` and `copies_saved` are now
	 * `versions_made` and `versions_saved`. Each is renamed only while it
	 * exists, so the step can run again.
	 *
	 * @param mixed $cursor Unused: the step runs at once.
	 * @return true
	 * @throws \RuntimeException When the table can't be read or a column renamed; the step is tried again.
	 */
	public static function bulk_run_columns( $cursor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Steps take a cursor.
		global $wpdb;
		$table   = JobRepository::table( self::pre_prefix_table( 'bulk_runs' ) );
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		// Read, or the old columns would look gone and stay beside the new ones.
		self::check_read();
		foreach ( array(
			'copies_made'  => 'versions_made int(10) unsigned NOT NULL DEFAULT 0',
			'copies_saved' => 'versions_saved bigint(20) unsigned NOT NULL DEFAULT 0',
		) as $old => $new ) {
			if ( in_array( $old, $columns, true ) ) {
				self::check_write( $wpdb->query( "ALTER TABLE {$table} CHANGE {$old} {$new}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table and column names.
			}
		}
		return true;
	}

	/**
	 * Step 11: copies in other formats are now versions. In batches: the
	 * `copies` of attachment states become `versions`; in job options and log
	 * settings, `copiesOnly` becomes `versionsOnly`; in item results and log
	 * files, each file's `copies` become `versions`, and the reasons
	 * `copies-only` and `missing-copy` become `versions-only` and
	 * `missing-version`.
	 *
	 * @param mixed $cursor Null at first, then { phase, after }.
	 * @return true|array{phase: string, after: int}
	 * @throws \RuntimeException When a table can't be read or updated; the step is tried again.
	 */
	public static function versions( $cursor ) {
		global $wpdb;
		$phase = is_array( $cursor ) ? (string) $cursor['phase'] : 'meta';
		$after = is_array( $cursor ) ? (int) $cursor['after'] : 0;
		$next  = array(
			'meta'  => 'jobs',
			'jobs'  => 'items',
			'items' => 'log',
		);

		if ( 'meta' === $phase ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d AND meta_value LIKE %s ORDER BY meta_id LIMIT %d", State::META, $after, '%' . $wpdb->esc_like( 's:6:"copies";' ) . '%', self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::check_read();
			foreach ( $rows as $row ) {
				$state = maybe_unserialize( $row->meta_value );
				if ( is_array( $state ) && array_key_exists( 'copies', $state ) ) {
					$state['versions'] = (array) $state['copies'] + ( is_array( $state['versions'] ?? null ) ? $state['versions'] : array() );
					unset( $state['copies'] );
					self::check_write( update_post_meta( (int) $row->post_id, State::META, $state ) );
				}
			}
			$last = $rows ? (int) end( $rows )->meta_id : null;
		} else {
			$results = array(
				'"copies":'      => '"versions":',
				'"copies-only"'  => '"versions-only"',
				'"missing-copy"' => '"missing-version"',
			);
			$options = array( '"copiesOnly":' => '"versionsOnly":' );
			$tables  = array(
				'jobs'  => array( self::pre_prefix_table( 'jobs' ), array( 'options' => $options ) ),
				'items' => array( self::pre_prefix_table( 'job_items' ), array( 'result' => $results ) ),
				'log'   => array(
					self::pre_prefix_table( 'log' ),
					array(
						'settings' => $options,
						'files'    => $results,
						'reason'   => array(
							'copies-only'  => 'versions-only',
							'missing-copy' => 'missing-version',
						),
					),
				),
			);
			$last    = self::replace_batch( $tables[ $phase ][0], $tables[ $phase ][1], $after );
		}

		if ( null !== $last ) {
			return array(
				'phase' => $phase,
				'after' => $last,
			);
		}
		return isset( $next[ $phase ] ) ? array(
			'phase' => $next[ $phase ],
			'after' => 0,
		) : true;
	}

	/**
	 * Step 12: a settings hash now covers only the settings that can change
	 * that file or version, and versions have one too. A stored hash can't be
	 * read back, so this computes the hashes of the settings the records can
	 * have been made with and looks for them: a match proves which settings
	 * made a file. First reads every quality the records mention, then
	 * rewrites the hashes, both in batches. A hash without a match stays: the
	 * file counts as out of date, as it did.
	 *
	 * @param mixed $cursor Null at first, then { phase, after, quality }.
	 * @return true|array{phase: string, after: int, quality: array<string, int[]>}
	 * @throws \RuntimeException When a record can't be read or saved; the step is tried again.
	 */
	public static function hash_per_format( $cursor ) {
		global $wpdb;
		if ( ! is_array( $cursor ) ) {
			$cursor = array(
				'phase'   => 'collect',
				'after'   => 0,
				'quality' => array_map( static fn( $value ): array => array( (int) $value ), Settings::get()['quality'] ),
			);
			foreach ( Settings::defaults()['quality'] as $name => $value ) {
				self::add_quality( $cursor['quality'], $name, $value );
			}
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id LIMIT %d", State::META, (int) $cursor['after'], self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::check_read();
		if ( ! $rows ) {
			if ( 'rehash' === $cursor['phase'] ) {
				return true;
			}
			return array(
				'phase' => 'rehash',
				'after' => 0,
			) + $cursor;
		}
		$settings = 'rehash' === $cursor['phase'] ? self::settings_by_hash( $cursor['quality'] ) : array();
		foreach ( $rows as $row ) {
			$state = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $state ) ) {
				continue;
			}
			if ( 'collect' === $cursor['phase'] ) {
				self::collect_qualities( $state, $cursor['quality'] );
			} elseif ( self::split_hashes( $state, $settings ) ) {
				self::check_write( update_post_meta( (int) $row->post_id, State::META, $state ) );
			}
		}
		$cursor['after'] = (int) end( $rows )->meta_id;
		return $cursor;
	}

	/**
	 * Adds a quality to the ones step 12 tries.
	 *
	 * @param array<string, int[]> $quality Qualities by setting.
	 * @param string               $name    Setting: jpeg, webp or png_lossy.
	 * @param mixed                $value   Quality, or null for a lossless file.
	 */
	private static function add_quality( array &$quality, string $name, $value ): void {
		if ( is_numeric( $value ) && ! in_array( (int) $value, $quality[ $name ], true ) && count( $quality[ $name ] ) < self::QUALITIES ) {
			$quality[ $name ][] = (int) $value;
		}
	}

	/**
	 * Adds the qualities an attachment's files and versions were made at.
	 *
	 * @param array<string, mixed> $state   The `_open_optimizer` meta.
	 * @param array<string, int[]> $quality Qualities by setting.
	 */
	private static function collect_qualities( array $state, array &$quality ): void {
		$names = array(
			'image/jpeg' => 'jpeg',
			'image/webp' => 'webp',
			'image/png'  => 'png_lossy',
		);
		foreach ( (array) ( $state['files'] ?? array() ) as $file ) {
			$name = $names[ $file['encoding']['mime'] ?? '' ] ?? null;
			if ( $name ) {
				self::add_quality( $quality, $name, $file['encoding']['quality'] ?? null );
			}
		}
		foreach ( (array) ( $state['versions'] ?? array() ) as $formats ) {
			self::add_quality( $quality, 'webp', $formats['webp']['quality'] ?? null );
		}
	}

	/**
	 * The settings behind the hashes step 12 looks for. Step 9 renamed the
	 * mode only in hashes of the settings current then, so `whitelist` is
	 * tried as well.
	 *
	 * @param array<string, int[]> $quality Qualities to try, by setting.
	 * @return array<string, array{quality: array<string, int>, png_lossy: bool}> By old hash.
	 */
	private static function settings_by_hash( array $quality ): array {
		$mode  = (string) Settings::get()['metadata']['mode'];
		$modes = 'keep-list' === $mode ? array( 'keep-list', 'whitelist' ) : array( $mode );
		$found = array();
		foreach ( $quality['jpeg'] as $jpeg ) {
			foreach ( $quality['webp'] as $webp ) {
				foreach ( $quality['png_lossy'] as $png ) {
					foreach ( array( false, true ) as $png_lossy ) {
						$settings = array(
							'quality'   => array(
								'jpeg'      => $jpeg,
								'webp'      => $webp,
								'png_lossy' => $png,
							),
							'png_lossy' => $png_lossy,
						);
						foreach ( $modes as $try ) {
							$found[ self::whole_hash( $settings['quality'], $png_lossy, $try ) ] = $settings;
						}
					}
				}
			}
		}
		return $found;
	}

	/**
	 * Rewrites the settings hashes in an attachment's state as step 12 wants
	 * them. A version gets the hash of its file's settings, if it was made at
	 * their quality.
	 *
	 * @param array<string, mixed>                                               $state    The `_open_optimizer` meta.
	 * @param array<string, array{quality: array<string, int>, png_lossy: bool}> $settings Settings by old hash.
	 * @return bool Whether anything changed.
	 */
	private static function split_hashes( array &$state, array $settings ): bool {
		$changed = false;
		foreach ( (array) ( $state['files'] ?? array() ) as $key => $file ) {
			$made = $settings[ $file['settings_hash'] ?? '' ] ?? null;
			$mime = (string) ( $file['encoding']['mime'] ?? wp_check_filetype( wp_basename( (string) $key ) )['type'] );
			if ( ! $made || '' === $mime ) {
				continue;
			}
			$lossy                                   = $file['encoding']['lossy'] ?? true;
			$state['files'][ $key ]['settings_hash'] = self::output_hash( $made, $mime, null, ! $lossy );
			$changed                                 = true;

			$version = $state['versions'][ $key ]['webp'] ?? null;
			if ( is_array( $version ) && array_key_exists( 'quality', $version ) && self::output_quality( $made, $mime, 'webp' ) === ( null === $version['quality'] ? null : (int) $version['quality'] ) ) {
				$state['versions'][ $key ]['webp']['settings_hash'] = self::output_hash( $made, $mime, 'webp' );
			}
		}
		foreach ( (array) ( $state['declined'] ?? array() ) as $key => $formats ) {
			$made = $settings[ $formats['webp']['settings_hash'] ?? '' ] ?? null;
			$mime = (string) wp_check_filetype( wp_basename( (string) $key ) )['type'];
			if ( $made && '' !== $mime ) {
				$state['declined'][ $key ]['webp']['settings_hash'] = self::output_hash( $made, $mime, 'webp' );
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * The quality settings give a file or its version, null when lossless.
	 *
	 * @param array{quality: array<string, int>, png_lossy: bool} $settings Settings.
	 * @param string                                              $mime     MIME type of the file.
	 * @param string|null                                         $version  Version format, or null for the file.
	 * @param bool                                                $lossless Whether the file was encoded lossless (a lossless WebP stays so).
	 */
	private static function output_quality( array $settings, string $mime, ?string $version = null, bool $lossless = false ): ?int {
		if ( 'image/png' === $mime ? ! $settings['png_lossy'] : ( $lossless && 'image/webp' === $mime ) ) {
			return null;
		}
		$names = array(
			'image/jpeg' => 'jpeg',
			'image/webp' => 'webp',
			'image/png'  => 'png_lossy',
		);
		return $settings['quality'][ $version ?? ( $names[ $mime ] ?? '' ) ] ?? null;
	}

	/**
	 * The settings hash of schema 12 for a file or its version. Built here, not
	 * with JobService::settings_hash(), so that a later change there can't
	 * change what this step stores.
	 *
	 * @param array{quality: array<string, int>, png_lossy: bool} $settings Settings.
	 * @param string                                              $mime     MIME type of the file.
	 * @param string|null                                         $version  Version format, or null for the file.
	 * @param bool                                                $lossless Whether the file was encoded lossless (a lossless WebP stays so).
	 */
	private static function output_hash( array $settings, string $mime, ?string $version = null, bool $lossless = false ): string {
		return md5(
			(string) wp_json_encode(
				array(
					'quality'  => self::output_quality( $settings, $mime, $version, $lossless ),
					'metadata' => self::metadata_options( (string) Settings::get()['metadata']['mode'] ),
				)
			)
		);
	}

	/**
	 * Step 13: metadata settings are no longer stored in the option (changed
	 * only through the `open_optimizer_settings` filter). Drops the `metadata`
	 * key from the saved option if present.
	 *
	 * @param mixed $cursor Unused: the step runs at once.
	 * @return true
	 * @throws \RuntimeException When the option can't be saved; the step is tried again.
	 */
	public static function metadata_settings( $cursor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Steps take a cursor.
		$stored = get_option( Settings::OPTION );
		if ( is_array( $stored ) && array_key_exists( 'metadata', $stored ) ) {
			unset( $stored['metadata'] );
			self::check_write( update_option( Settings::OPTION, $stored ) );
		}
		return true;
	}

	/**
	 * Step 14: the hold of a restore under way is an option with the time it
	 * runs out, no longer a transient. A restore the update came in the middle
	 * of keeps its originals until its next batch, for the full two minutes:
	 * an object cache doesn't tell how long the transient had left.
	 *
	 * @param mixed $cursor Unused: the step runs at once.
	 * @return true
	 * @throws \RuntimeException When the option can't be saved; the step is tried again.
	 */
	public static function restore_hold( $cursor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Steps take a cursor.
		if ( get_transient( 'open_optimizer_restoring' ) ) {
			$until = time() + 2 * MINUTE_IN_SECONDS;
			if ( (int) get_option( 'open_optimizer_restoring' ) !== $until ) {
				self::check_write( update_option( 'open_optimizer_restoring', $until, false ) );
			}
			delete_transient( 'open_optimizer_restoring' );
		}
		return true;
	}

	/**
	 * Step 15: custom tables move from the two-letter `oo_` prefix to
	 * `opimop_` so they have a distinct prefix. Idempotent: a table that is
	 * already renamed is skipped; an empty destination table left behind by an
	 * interrupted setup is replaced before renaming.
	 *
	 * @param mixed $cursor Unused: the step runs at once.
	 * @return true
	 * @throws \RuntimeException When a table check or rename fails, or both old and non-empty new tables exist.
	 */
	public static function table_prefix( $cursor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Steps take a cursor.
		global $wpdb;
		foreach ( array( 'jobs', 'job_items', 'log', 'bulk_runs', 'bulk_items' ) as $base ) {
			$old = $wpdb->prefix . 'oo_' . $base;
			$new = $wpdb->prefix . 'opimop_' . $base;
			if ( ! self::table_exists( $old ) ) {
				continue;
			}
			if ( self::table_exists( $new ) ) {
				$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table name.
				self::check_read();
				if ( $count > 0 ) {
					throw new \RuntimeException(
						sprintf(
							'Both %s and non-empty %s exist; resolve manually before retrying.',
							esc_html( $old ),
							esc_html( $new )
						)
					);
				}
				self::check_write( $wpdb->query( "DROP TABLE `{$new}`" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Empty destination table before rename.
			}
			self::check_write( $wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Renaming this plugin's table.
		}
		return true;
	}

	/**
	 * Pre-15 table names for a site whose stored schema is still behind step
	 * 15 (empty once the site is on schema 15 or never had the plugin).
	 *
	 * @param int $site_id Site ID.
	 * @return string[] Unprefixed table names.
	 */
	public static function legacy_tables_for_site( int $site_id ): array {
		$stored = is_multisite()
			? (int) get_blog_option( $site_id, Installer::SCHEMA_OPTION, 0 )
			: self::stored();
		return ( $stored > 0 && $stored < 15 ) ? self::PRE_15_TABLES : array();
	}

	/**
	 * Whether a database table with the given full name exists.
	 *
	 * @param string $full_name Prefixed table name.
	 * @throws \RuntimeException When the lookup query fails.
	 */
	private static function table_exists( string $full_name ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $full_name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::check_read();
		return $found === $full_name;
	}

	/**
	 * Resolves a table name for steps written before step 15 renamed `oo_*`
	 * to `opimop_*`: uses `oo_` while that table is still present, and
	 * `opimop_` when re-running over already-migrated tables.
	 *
	 * @param string $base Suffix without prefix (e.g. `jobs`, `log`).
	 */
	private static function pre_prefix_table( string $base ): string {
		global $wpdb;
		return self::table_exists( $wpdb->prefix . 'oo_' . $base ) ? 'oo_' . $base : 'opimop_' . $base;
	}

	/**
	 * Replaces strings in the columns of a plugin table's next batch of rows.
	 *
	 * @param string                               $table   Table name without the prefix.
	 * @param array<string, array<string, string>> $columns Column => ( search => replacement ).
	 * @param int                                  $after   The last ID done.
	 * @return int|null The batch's last ID, or null when no rows are left.
	 * @throws \RuntimeException When the table can't be read or updated.
	 */
	private static function replace_batch( string $table, array $columns, int $after ): ?int {
		global $wpdb;
		$table = JobRepository::table( $table );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE id > %d ORDER BY id LIMIT %d", $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		self::check_read();
		if ( ! $ids ) {
			return null;
		}
		$set = array();
		foreach ( $columns as $column => $pairs ) {
			$value = $column;
			foreach ( $pairs as $search => $replace ) {
				$value = $wpdb->prepare( "REPLACE( {$value}, %s, %s )", $search, $replace ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column name and prepared SQL.
			}
			$set[] = "{$column} = {$value}";
		}
		$last    = (int) end( $ids );
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE id > %d AND id <= %d', $after, $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table, column names and prepared SQL.
		self::check_write( $updated );
		return $last;
	}

	/**
	 * Answers the plugin's REST routes before they run: 409 for a page built
	 * for another REST protocol (it must reload), 503 while the site is
	 * paused (rest_pre_dispatch).
	 *
	 * Pages of releases up to 0.9.10 send no protocol, but like every admin
	 * page they send the REST nonce as a header: they must reload too. Their
	 * runner would lose WebP versions and drop metadata. Beacons (nonce in
	 * the form) and other clients (no nonce) are only checked for the pause.
	 *
	 * @param mixed           $result  Short-circuit value, passed through.
	 * @param mixed           $server  REST server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function gate( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( 0 !== strpos( $request->get_route(), '/' . Plugin::REST_NAMESPACE . '/' ) ) {
			return $result;
		}
		$protocol = $request->get_header( 'X-Open-Optimizer-Protocol' );
		$page     = null !== $protocol || null !== $request->get_header( 'X-WP-Nonce' );
		if ( $page && (string) Plugin::REST_PROTOCOL !== $protocol ) {
			return new WP_Error( 'open_optimizer_updated', __( 'The image optimizer was updated. Reload the page to continue.', 'open-image-optimizer' ), array( 'status' => 409 ) );
		}
		if ( self::paused() ) {
			// It runs before the route's permission check: no error details.
			return new WP_Error( 'open_optimizer_updating', self::message( false ), array( 'status' => 503 ) );
		}
		return $result;
	}

	/**
	 * Says why the plugin is paused, or '' when it isn't.
	 *
	 * @param bool $details Include a failing step's error (only for users who manage the plugin).
	 */
	public static function message( bool $details = true ): string {
		switch ( self::state() ) {
			case 'behind':
				$error = self::last_error();
				if ( '' === $error ) {
					return __( 'The image optimizer is finishing an update. Try again in a moment.', 'open-image-optimizer' );
				}
				return $details
					? sprintf(
						/* translators: %s: error message. */
						__( 'The image optimizer couldn’t finish an update and will try again: %s', 'open-image-optimizer' ),
						$error
					)
					: __( 'The image optimizer couldn’t finish an update and will try again.', 'open-image-optimizer' );
			case 'too-old':
				return __( 'The image optimizer is paused: this site’s data is from an early test release that can’t be updated. Your images haven’t been changed.', 'open-image-optimizer' );
			case 'ahead':
				return __( 'The image optimizer’s data is from a newer release than the one installed, so it is paused. Install that release again, or restore the backup made before the change.', 'open-image-optimizer' );
		}
		return '';
	}

	/**
	 * Shows why the plugin is paused to users who manage it (admin_notices).
	 */
	public static function notice(): void {
		$message = self::message();
		if ( '' === $message || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$type = 'behind' === self::state() && '' === self::last_error() ? 'info' : 'warning';
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}
}
