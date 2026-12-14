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
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Queue\UploadHook;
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
 * done, the tables get their current shape and uploads that arrived
 * meanwhile are queued.
 *
 * Nothing fires when a plugin is updated (core reactivates it silently), so
 * the stored version is compared with the code's on each request.
 */
final class Migrations {

	/**
	 * Steps by the schema version they bring a site to. Each takes a cursor
	 * (null at first) and returns true when done, or the cursor to resume
	 * from. A step can run more than once and must give the same result.
	 * Steps older than OLDEST are deleted.
	 *
	 * @var array<int, callable(mixed): (true|mixed)>
	 */
	public const STEPS = array();

	/** The oldest schema this release updates from (0.9.9). */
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
	 * Runs the steps a site is behind on, for up to `$seconds`, unless
	 * another request is running them. When none are left, gives the tables
	 * their current shape, stores the current version and starts queueing
	 * the uploads that arrived meanwhile (catch_up()).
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
	 * Answers the plugin's REST routes before they run: 409 for a page built
	 * for another REST protocol (it must reload), 503 while the site is
	 * paused. Requests without the protocol header (beacons, other clients)
	 * are only checked for the pause (rest_pre_dispatch).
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
		if ( null !== $protocol && (string) Plugin::REST_PROTOCOL !== $protocol ) {
			return new WP_Error( 'open_optimizer_updated', __( 'The image optimizer was updated. Reload the page to continue.', 'open-optimizer' ), array( 'status' => 409 ) );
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
					return __( 'The image optimizer is finishing an update. Try again in a moment.', 'open-optimizer' );
				}
				return $details
					? sprintf(
						/* translators: %s: error message. */
						__( 'The image optimizer couldn’t finish an update and will try again: %s', 'open-optimizer' ),
						$error
					)
					: __( 'The image optimizer couldn’t finish an update and will try again.', 'open-optimizer' );
			case 'too-old':
				return __( 'The image optimizer can’t update data from releases before 0.9.9. Install 0.9.9 first, then this release.', 'open-optimizer' );
			case 'ahead':
				return __( 'The image optimizer’s data is from a newer release than the one installed, so it is paused. Install that release again, or restore the backup made before the change.', 'open-optimizer' );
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
