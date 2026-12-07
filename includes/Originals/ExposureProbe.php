<?php
/**
 * Loopback HTTP exposure probe for the originals folder.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Local probe file in the originals folder.

/**
 * Checks whether files in the originals folder can be downloaded over HTTP
 * (S11) by writing a temporary token file and requesting it from this site's
 * own host (a loopback request, never a third party such as a CDN), and
 * generates the matching nginx deny rule.
 */
final class ExposureProbe {

	/** Option holding the last exposure() result, for diagnostics. */
	public const EXPOSURE_OPTION = 'open_optimizer_originals_exposure';

	/**
	 * Whether an original copy can be downloaded over HTTP. Writes a probe file and
	 * requests it from the site itself (a loopback request, never a third
	 * party such as a CDN).
	 *
	 * @return array{status: string, url: string|null} status: protected, exposed, or unknown.
	 */
	public static function exposure(): array {
		$result = self::probe_exposure();
		update_option(
			self::EXPOSURE_OPTION,
			array(
				'status'     => $result['status'],
				'checked_at' => time(),
			),
			false
		);
		return $result;
	}

	/**
	 * The last exposure() result on this site.
	 *
	 * @return array{status: string, checked_at: int}|null
	 */
	public static function last_exposure(): ?array {
		$last = get_option( self::EXPOSURE_OPTION );
		return is_array( $last ) && isset( $last['status'], $last['checked_at'] ) ? array(
			'status'     => (string) $last['status'],
			'checked_at' => (int) $last['checked_at'],
		) : null;
	}

	/**
	 * Runs the exposure check.
	 *
	 * @return array{status: string, url: string|null}
	 */
	private static function probe_exposure(): array {
		$dir = OriginalStore::dir();
		$url = self::url();
		if ( null === $url ) {
			// No web-served directory contains it. Without a document root
			// (e.g. from the command line) that can't be known.
			return array(
				'status' => '' === self::document_root() ? 'unknown' : 'protected',
				'url'    => null,
			);
		}

		if ( ! OriginalStore::ensure_dir() ) {
			return array(
				'status' => 'unknown',
				'url'    => null,
			);
		}
		$token = wp_generate_password( 32, false );
		$name  = 'probe-' . strtolower( wp_generate_password( 12, false ) ) . '.jpg';
		file_put_contents( "$dir/$name", $token );
		$url      = "$url/$name";
		$response = self::local_get( $url );
		wp_delete_file( "$dir/$name" );

		// Only a denial proves protection; errors, login pages and other
		// answers are inconclusive.
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code && false !== strpos( wp_remote_retrieve_body( $response ), $token ) ) {
			$status = 'exposed';
		} elseif ( in_array( $code, array( 401, 403, 404, 410 ), true ) ) {
			$status = 'protected';
		} else {
			$status = 'unknown';
		}
		return array(
			'status' => $status,
			'url'    => $url,
		);
	}

	/**
	 * GETs a URL on this site, following up to three redirects (e.g. http to
	 * https) as long as they stay on this site.
	 *
	 * @param string $url URL.
	 * @return array<string, mixed>|WP_Error Response; an error for a redirect elsewhere.
	 */
	private static function local_get( string $url ) {
		for ( $hops = 0; $hops <= 3; $hops++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 10,
					'redirection' => 0,
					/** This filter is documented in wp-includes/class-wp-http-streams.php */
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
				)
			);
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$location = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_header( $response, 'location' );
			if ( $code < 300 || $code > 399 || '' === $location ) {
				return $response;
			}
			$url = \WP_Http::make_absolute_url( $location, $url );
			if ( ! self::is_local( $url ) ) {
				return new WP_Error( 'open_optimizer_offsite_redirect', 'Redirected to another host.' );
			}
		}
		return new WP_Error( 'open_optimizer_redirect_loop', 'Too many redirects.' );
	}

	/**
	 * URL of the originals folder on this site's own host, or null when no
	 * directory the site serves contains it. Tried in order: uploads, the
	 * WordPress directory, then the web server's document root. An uploads
	 * URL on another host (a CDN) is skipped.
	 */
	public static function url(): ?string {
		$dir     = OriginalStore::dir();
		$uploads = wp_get_upload_dir();
		$home    = (array) wp_parse_url( home_url() );
		$origin  = ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$roots   = array(
			array( (string) $uploads['basedir'], (string) $uploads['baseurl'] ),
			array( ABSPATH, site_url() ),
			array( self::document_root(), $origin ),
		);
		foreach ( $roots as list( $root, $root_url ) ) {
			$root = '' === $root ? '' : wp_normalize_path( untrailingslashit( (string) ( realpath( $root ) ? realpath( $root ) : $root ) ) );
			if ( '' !== $root && self::is_local( $root_url ) && 0 === strpos( $dir . '/', $root . '/' ) ) {
				return untrailingslashit( $root_url ) . substr( $dir, strlen( $root ) );
			}
		}
		return null;
	}

	/**
	 * Whether a URL is on this site's own host.
	 *
	 * @param string $url URL.
	 */
	private static function is_local( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' !== $host && in_array( $host, array( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) ), true );
	}

	/**
	 * The web server's document root, or '' when unknown.
	 */
	private static function document_root(): string {
		$root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A path, only compared.
		return '' !== $root && is_dir( $root ) ? $root : '';
	}

	/**
	 * An nginx rule that denies the originals folder. The default folder name
	 * gets a pattern that covers every site of a network; any other location
	 * gets a rule for its own URL path.
	 */
	public static function nginx_rule(): string {
		$url = self::url();
		if ( null === $url || 0 === strpos( wp_basename( OriginalStore::dir() ), OriginalStore::FOLDER ) ) {
			return 'location ~ /' . OriginalStore::FOLDER . " {\n\tdeny all;\n}";
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return 'location ^~ ' . trailingslashit( $path ) . " {\n\tdeny all;\n}";
	}
}
