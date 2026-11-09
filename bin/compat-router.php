<?php
/**
 * Router for PHP's built-in server used by bin/compat: serves WordPress like
 * its standard rewrite rules, including a subdirectory multisite's
 * `/<site>/wp-...` paths, which map to the same core files, and denies the
 * originals folders as the dev site's server config does.
 *
 * @package OpenOptimizer
 */

// phpcs:disable -- A development server script, not plugin code.

$oo_root = rtrim( $_SERVER['DOCUMENT_ROOT'], '/' );
$oo_path = '/' . ltrim( (string) parse_url( urldecode( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' );

if ( ! file_exists( $oo_root . $oo_path )
	&& preg_match( '#^/[_0-9a-zA-Z-]+(/wp-(?:admin|includes|content)(?:/.*)?|/wp-[^/]+\.php)$#', $oo_path, $oo_match )
	&& file_exists( $oo_root . $oo_match[1] ) ) {
	$oo_path = $oo_match[1];
}

// The deny rule a site needs for original copies when its server ignores
// .htaccess, for the folder's current name and its name before 0.9.1.
if ( preg_match( '#/open-optimizer-(?:originals|backups)-#', $oo_path ) ) {
	http_response_code( 403 );
	exit;
}

$oo_file = $oo_root . $oo_path;
if ( is_dir( $oo_file ) ) {
	if ( '/' !== substr( $oo_path, -1 ) ) {
		header( 'Location: ' . $_SERVER['REQUEST_URI'] . '/' );
		exit;
	}
	$oo_path .= 'index.php';
	$oo_file .= 'index.php';
}

if ( ! is_file( $oo_file ) ) {
	$oo_path = '/index.php';
	$oo_file = $oo_root . '/index.php';
}

if ( '.php' === substr( $oo_file, -4 ) ) {
	$_SERVER['SCRIPT_NAME']     = $oo_path;
	$_SERVER['PHP_SELF']        = $oo_path;
	$_SERVER['SCRIPT_FILENAME'] = $oo_file;
	chdir( dirname( $oo_file ) );
	require $oo_file;
	return true;
}

$oo_types = array(
	'css'   => 'text/css',
	'js'    => 'text/javascript',
	'mjs'   => 'text/javascript',
	'json'  => 'application/json',
	'wasm'  => 'application/wasm',
	'svg'   => 'image/svg+xml',
	'png'   => 'image/png',
	'jpg'   => 'image/jpeg',
	'jpeg'  => 'image/jpeg',
	'webp'  => 'image/webp',
	'gif'   => 'image/gif',
	'avif'  => 'image/avif',
	'woff'  => 'font/woff',
	'woff2' => 'font/woff2',
	'ico'   => 'image/x-icon',
	'html'  => 'text/html',
	'txt'   => 'text/plain',
);
$oo_ext = strtolower( pathinfo( $oo_file, PATHINFO_EXTENSION ) );
header( 'Content-Type: ' . ( $oo_types[ $oo_ext ] ?? 'application/octet-stream' ) );
header( 'Content-Length: ' . filesize( $oo_file ) );
readfile( $oo_file );
return true;
