<?php
/**
 * WordPress test-suite configuration. Values can be overridden with
 * environment variables; defaults target the Local development site, whose
 * core files this plugin is installed under.
 *
 * The test suite DROPS AND RECREATES every table in WP_TESTS_DB_NAME.
 *
 * @package OpenOptimizer
 */

define( 'ABSPATH', getenv( 'WP_TESTS_ABSPATH' ) ?: dirname( __DIR__, 4 ) . '/' );

/**
 * Local by Flywheel only accepts socket connections for root. Its site shell
 * (.envrc) exports MYSQL_HOME, whose my.cnf names the socket.
 */
function open_optimizer_local_db_host(): string {
	$cnf = getenv( 'MYSQL_HOME' ) ? getenv( 'MYSQL_HOME' ) . '/my.cnf' : '';
	if ( $cnf && is_readable( $cnf ) && preg_match( '/^socket\s*=\s*(.+)$/m', (string) file_get_contents( $cnf ), $m ) ) {
		return 'localhost:' . trim( $m[1] );
	}
	return 'localhost';
}

/*
 * Each checkout (the main one, at the site's plugins folder, or a git
 * worktree elsewhere) and each mode (single site, multisite) gets its own
 * database, uploads folder and temporary folder, so PHPUnit runs can overlap without touching
 * each other's tables or files (bin/check runs both modes at once).
 */
$open_optimizer_run = '';
$open_optimizer_main = array_filter(
	array(
		realpath( ABSPATH . 'wp-content/plugins/open-image-optimizer' ),
		realpath( ABSPATH . 'wp-content/plugins/open-optimizer' ),
	)
);
if ( ! in_array( realpath( dirname( __DIR__ ) ), $open_optimizer_main, true ) ) {
	// Short: it lengthens every upload's URL, which core caps at 255
	// characters (8 was too long). Six hex digits keep a clash between a
	// handful of worktrees negligible.
	$open_optimizer_run .= '_' . substr( md5( (string) realpath( dirname( __DIR__ ) ) ), 0, 6 );
}
if ( getenv( 'WP_MULTISITE' ) ) {
	$open_optimizer_run .= '_ms';
}
// The uploads folder of this run, inside the site's (see tests/bootstrap.php).
define( 'OPEN_OPTIMIZER_TESTS_UPLOADS', 'oot' . $open_optimizer_run );
// Its temporary folder too: tests use fixed names there (get_temp_dir()).
define( 'WP_TEMP_DIR', rtrim( sys_get_temp_dir(), '/' ) . '/oo-phpunit' . $open_optimizer_run );
if ( ! is_dir( WP_TEMP_DIR ) ) {
	mkdir( WP_TEMP_DIR, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Before WordPress loads.
}
// None of the site's must-use plugins: e2e installs its hook recorder there
// while it runs, which may overlap a PHPUnit run (bin/check runs both at once).
define( 'WPMU_PLUGIN_DIR', WP_TEMP_DIR . '/mu-plugins' );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'local_tests' . $open_optimizer_run );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ?: 'root' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: open_optimizer_local_db_host() );

/**
 * Creates the run's database if it doesn't exist yet: the test suite only
 * empties and fills one.
 */
function open_optimizer_create_db(): void {
	$host   = DB_HOST;
	$socket = null;
	$port   = null;
	if ( preg_match( '/^([^:]*):(.+)$/', $host, $m ) ) {
		$host = $m[1];
		if ( ctype_digit( $m[2] ) ) {
			$port = (int) $m[2];
		} else {
			$socket = $m[2];
		}
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$link = mysqli_connect( $host, DB_USER, DB_PASSWORD, '', $port, $socket ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Before WordPress loads.
	if ( $link ) {
		mysqli_query( $link, 'CREATE DATABASE IF NOT EXISTS `' . str_replace( '`', '', DB_NAME ) . '`' ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Before WordPress loads.
		mysqli_close( $link ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- Before WordPress loads.
	}
}
open_optimizer_create_db();
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );
