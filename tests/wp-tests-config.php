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

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'local_tests' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ?: 'root' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: open_optimizer_local_db_host() );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );
