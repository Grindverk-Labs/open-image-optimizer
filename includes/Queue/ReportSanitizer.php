<?php
/**
 * Sanitizes worker optimization reports received over REST.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Queue;

use OpenOptimizer\Media\Copies;
use OpenOptimizer\Media\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps only the known fields of a browser worker report (outcome, reason,
 * detail, timing, metadata lists, notes, encoding, and per-format copy
 * reports), coerced to expected types and sanitized.
 */
final class ReportSanitizer {

	/** Maximum length of a report `detail` string. */
	private const MAX_DETAIL_LENGTH = 500;

	/** Maximum length of a single note or metadata key string. */
	private const MAX_ITEM_LENGTH = 100;

	/** Maximum number of entries in any notes or metadata list. */
	private const MAX_LIST_ITEMS = 100;

	/**
	 * Keeps the known fields of a worker report, sanitized.
	 *
	 * @param array<string, mixed> $report Worker result.
	 * @return array<string, mixed>
	 */
	public static function clean( array $report ): array {
		$clean  = self::clean_outcome( $report );
		$copies = array();
		foreach ( is_array( $report['copies'] ?? null ) ? $report['copies'] : array() as $format => $copy ) {
			if ( isset( Copies::FORMATS[ $format ] ) && is_array( $copy ) ) {
				$copies[ $format ] = self::clean_outcome( $copy );
			}
		}
		if ( $copies ) {
			$clean['copies'] = $copies;
		}
		return $clean;
	}

	/**
	 * The known fields of a worker result for a file or one of its copies.
	 *
	 * @param array<string, mixed> $report Worker result.
	 * @return array<string, mixed>
	 */
	private static function clean_outcome( array $report ): array {
		$trim     = static fn( string $value, int $max ): string => function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
		$strings  = static function ( $values ) use ( $trim ): array {
			$list = array_slice( array_values( array_filter( is_array( $values ) ? $values : array(), 'is_scalar' ) ), 0, self::MAX_LIST_ITEMS );
			return array_map( static fn( $value ): string => $trim( sanitize_text_field( (string) $value ), self::MAX_ITEM_LENGTH ), $list );
		};
		$outcome  = in_array( $report['outcome'] ?? '', array( 'optimized', 'skipped', 'failed' ), true ) ? $report['outcome'] : 'failed';
		$metadata = is_array( $report['metadata'] ?? null ) ? $report['metadata'] : array();
		return array(
			'outcome'    => $outcome,
			'reason'     => substr( sanitize_key( (string) ( $report['reason'] ?? '' ) ), 0, self::MAX_ITEM_LENGTH ),
			'detail'     => $trim( sanitize_text_field( (string) ( $report['detail'] ?? '' ) ), self::MAX_DETAIL_LENGTH ),
			'elapsed_ms' => max( 0, (int) ( $report['elapsedMs'] ?? 0 ) ),
			'metadata'   => array(
				'kept'         => $strings( $metadata['kept'] ?? array() ),
				'dropped'      => $strings( $metadata['dropped'] ?? array() ),
				'unretainable' => $strings( $metadata['unretainable'] ?? array() ),
				'notes'        => $strings( $metadata['notes'] ?? array() ),
			),
			'notes'      => $strings( $report['notes'] ?? array() ),
			'encoding'   => self::clean_encoding( $report['encoding'] ?? null ),
		);
	}

	/**
	 * How the browser says it encoded the file, or null when it didn't say
	 * or said something invalid. It names the output format, so a later
	 * option to change formats fits the same record.
	 *
	 * @param mixed $encoding Worker `encoding`: { mime, lossy, quality }.
	 * @return array{mime: string, lossy: bool, quality: int|null}|null
	 */
	private static function clean_encoding( $encoding ): ?array {
		if ( ! is_array( $encoding ) || ! Support::is_supported_mime( (string) ( $encoding['mime'] ?? '' ) ) || ! is_bool( $encoding['lossy'] ?? null ) ) {
			return null;
		}
		$quality = $encoding['quality'] ?? null;
		if ( $encoding['lossy'] && ( ! is_int( $quality ) || $quality < 0 || $quality > 100 ) ) {
			return null;
		}
		return array(
			'mime'    => (string) $encoding['mime'],
			'lossy'   => $encoding['lossy'],
			'quality' => $encoding['lossy'] ? $quality : null,
		);
	}
}
