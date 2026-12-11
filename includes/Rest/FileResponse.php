<?php
/**
 * Binary REST response.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Rest;

use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * A REST response whose body is a file's bytes instead of JSON. The REST
 * server's JSON output is skipped through `rest_pre_serve_request`.
 */
final class FileResponse extends WP_REST_Response {

	/**
	 * File to send.
	 *
	 * @var string
	 */
	public string $path;

	/**
	 * Builds the response.
	 *
	 * @param string $path File to send.
	 * @param string $mime Content type.
	 */
	public function __construct( string $path, string $mime ) {
		$size = is_file( $path ) ? filesize( $path ) : false;
		parent::__construct(
			null,
			200,
			array(
				'Content-Type'           => $mime,
				'Content-Length'         => (string) ( false === $size ? 0 : $size ),
				'Cache-Control'          => 'no-store',
				'X-Content-Type-Options' => 'nosniff',
			)
		);
		$this->path = $path;
	}

	/**
	 * Hooks the output.
	 */
	public static function register(): void {
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve' ), 10, 2 );
	}

	/**
	 * Filter callback: sends the file and tells the server it was served.
	 *
	 * @param bool  $served Whether the request was already served.
	 * @param mixed $result Response.
	 */
	public static function serve( bool $served, $result ): bool {
		if ( $served || ! $result instanceof self ) {
			return $served;
		}
		if ( is_file( $result->path ) && ! is_link( $result->path ) && is_readable( $result->path ) ) {
			readfile( $result->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a local image.
		}
		return true;
	}
}
