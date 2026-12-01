<?php
/**
 * Plugin settings.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Settings;

use OpenOptimizer\Media\MaxSize;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, sanitizes, and stores the per-site settings option.
 */
final class Settings {

	public const OPTION = 'open_optimizer_settings';

	/**
	 * Default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'setup_complete' => false,
			'automatic'      => true,
			'keep_originals' => true,
			'quality'        => array(
				'jpeg'      => 82,
				'webp'      => 80,
				'png_lossy' => 80,
			),
			// Copies in other formats beside each file.
			'formats'        => array(
				'webp' => false,
			),
			// How copies are served: picture (with the file as fallback) or swap (URLs replaced).
			'delivery'       => 'picture',
			// The largest size WordPress keeps as an upload's main image (see MaxSize).
			'max_size'       => array(
				'mode'           => 'default',
				'px'             => 2560,
				'keep_full_size' => true,
			),
			'metadata'       => array(
				'mode'            => 'whitelist',
				'keep_icc'        => true,
				'embedded'        => array(
					// Rights.
					'exif:Copyright',
					'exif:Artist',
					'iptc:CopyrightNotice',
					'iptc:By-line',
					'iptc:Credit',
					'iptc:Source',
					'xmp:dc:rights',
					'xmp:dc:creator',
					'xmp:photoshop:Credit',
					'xmp:photoshop:Source',
					'xmp:xmpRights:UsageTerms',
					'xmp:xmpRights:WebStatement',
					'xmp:xmpRights:Marked',
					'xmp:plus:Licensor',
					'xmp:Iptc4xmpCore:CreatorContactInfo',
					// Layout: render-affecting tags.
					'exif:Orientation',
					'exif:XResolution',
					'exif:YResolution',
					'exif:ResolutionUnit',
					'exif:ColorSpace',
					// Layout: focal point and crop regions.
					'xmp:mwg-rs:Regions',
					'xmp:Iptc4xmpExt:ImageRegion',
				),
				'attachment_meta' => array( 'image_meta' ),
			),
			'limits'         => array(
				'max_bytes'      => 25 * MB_IN_BYTES,
				'max_megapixels' => 24,
			),
			'log_retention'  => array(
				'max_records' => 10000,
				'max_days'    => 90,
			),
			'capabilities'   => array(
				'manage'        => 'manage_options',
				'optimize'      => 'upload_files',
				'view_all_logs' => 'manage_options',
			),
			'uninstall'      => array(
				'images'   => 'keep',
				'settings' => false,
				'logs'     => false,
				'queue'    => false,
				'records'  => false,
			),
		);
	}

	/**
	 * Returns the effective settings for the current site.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$merged = self::stored();

		/**
		 * Filters the effective plugin settings.
		 *
		 * @param array $settings Settings merged over defaults.
		 */
		return (array) apply_filters( 'open_optimizer_settings', $merged );
	}

	/**
	 * The saved settings merged over defaults, before the filter: what the
	 * settings screen edits, so saving it doesn't store filtered values.
	 *
	 * @return array<string, mixed>
	 */
	public static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return self::merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Sanitizes and saves a partial update.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @return array<string, mixed> Saved settings.
	 */
	public static function update( array $changes ): array {
		$current = get_option( self::OPTION, array() );
		$current = self::merge( self::defaults(), is_array( $current ) ? $current : array() );
		$clean   = self::sanitize( self::merge( $current, $changes ) );
		update_option( self::OPTION, $clean );
		return self::get();
	}

	/**
	 * Whether the setup screen has been confirmed on this site.
	 */
	public static function is_setup_complete(): bool {
		return (bool) self::get()['setup_complete'];
	}

	/**
	 * Recursively merges associative arrays. Lists (whitelists) are replaced,
	 * not merged. A non-array where the base holds an array is ignored, so a
	 * malformed payload can't change a section's shape.
	 *
	 * @param array<string, mixed> $base     Base values.
	 * @param array<string, mixed> $override Overrides.
	 * @return array<string, mixed>
	 */
	private static function merge( array $base, array $override ): array {
		foreach ( $override as $key => $value ) {
			if ( ! array_key_exists( $key, $base ) || ( is_array( $base[ $key ] ) && ! is_array( $value ) ) ) {
				continue;
			}
			if ( is_array( $value ) && is_array( $base[ $key ] ) && array_values( $base[ $key ] ) !== $base[ $key ] ) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	/**
	 * Coerces every field to its expected type and range.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return array<string, mixed>
	 */
	private static function sanitize( array $s ): array {
		$quality = static fn( $v ): int => max( 1, min( 100, (int) $v ) );
		$keys    = static fn( $v ): array => array_values(
			array_unique(
				array_filter(
					array_map(
						static fn( $k ): string => preg_replace( '/[^A-Za-z0-9:_\-.]/', '', (string) $k ),
						is_array( $v ) ? $v : array()
					)
				)
			)
		);

		$s['setup_complete'] = (bool) $s['setup_complete'];
		$s['automatic']      = (bool) $s['automatic'];
		$s['keep_originals'] = (bool) $s['keep_originals'];

		foreach ( array( 'jpeg', 'webp', 'png_lossy' ) as $format ) {
			$s['quality'][ $format ] = $quality( $s['quality'][ $format ] );
		}

		foreach ( $s['formats'] as $format => $on ) {
			$s['formats'][ $format ] = (bool) $on;
		}
		$s['delivery'] = in_array( $s['delivery'], array( 'picture', 'swap' ), true ) ? $s['delivery'] : 'picture';

		$s['max_size']['mode']           = in_array( $s['max_size']['mode'], array( 'default', 'custom', 'off' ), true ) ? $s['max_size']['mode'] : 'default';
		$s['max_size']['px']             = max( MaxSize::MIN, min( MaxSize::MAX, (int) $s['max_size']['px'] ) );
		$s['max_size']['keep_full_size'] = (bool) $s['max_size']['keep_full_size'];

		$mode                              = $s['metadata']['mode'];
		$s['metadata']['mode']             = in_array( $mode, array( 'whitelist', 'all', 'strip' ), true ) ? $mode : 'whitelist';
		$s['metadata']['keep_icc']         = (bool) $s['metadata']['keep_icc'];
		$s['metadata']['embedded']         = $keys( $s['metadata']['embedded'] );
		$s['metadata']['attachment_meta']  = $keys( $s['metadata']['attachment_meta'] );
		$s['limits']['max_bytes']          = max( MB_IN_BYTES, (int) $s['limits']['max_bytes'] );
		$s['limits']['max_megapixels']     = max( 1, (int) $s['limits']['max_megapixels'] );
		$s['log_retention']['max_records'] = max( 100, (int) $s['log_retention']['max_records'] );
		$s['log_retention']['max_days']    = max( 0, (int) $s['log_retention']['max_days'] );

		foreach ( $s['capabilities'] as $name => $cap ) {
			$s['capabilities'][ $name ] = sanitize_key( (string) $cap );
		}
		foreach ( $s['uninstall'] as $name => $remove ) {
			$s['uninstall'][ $name ] = 'images' === $name
				? ( in_array( $remove, array( 'keep', 'delete', 'restore' ), true ) ? $remove : 'keep' )
				: (bool) $remove;
		}

		return $s;
	}
}
