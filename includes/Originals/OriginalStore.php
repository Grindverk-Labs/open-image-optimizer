<?php
/**
 * Byte-for-byte copies of original files.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FilePolicy;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\FileStore;
use OpenOptimizer\Media\SharedFiles;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobService;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Byte-exact local file operations in the originals folder.

/**
 * Keeps each original file before its first replacement, in a directory
 * that mirrors the uploads layout and isn't served as Media Library URLs.
 *
 * Location: `uploads/open-optimizer-originals-<random>/`, overridable with the
 * `OPEN_OPTIMIZER_ORIGINALS_DIR` constant or the `open_optimizer_originals_dir`
 * filter. The random part is stored per site, so every multisite site has
 * its own directory. Apache and IIS are denied by guard files; nginx
 * ignores them, which the Site Health test detects.
 *
 * The manifest lives in the `_open_optimizer_originals` attachment meta.
 */
final class OriginalStore {

	public const SUFFIX_OPTION = 'open_optimizer_originals_suffix';

	public const USAGE_OPTION = 'open_optimizer_originals_bytes';

	/** The default folder's name, before the random part. */
	public const FOLDER = 'open-optimizer-originals-';

	private const GUARDS = array(
		'.htaccess'  => "# Open Image Optimizer original copies are not public.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
		'index.php'  => "<?php\n// Silence is golden.\n",
	);

	/**
	 * Hooks attachment and site deletion.
	 */
	public static function register(): void {
		add_action( 'delete_attachment', array( self::class, 'on_delete_attachment' ) );
		// Before WordPress drops the site's tables (10), which list the originals.
		add_action( 'wp_uninitialize_site', array( self::class, 'on_delete_site' ), 5 );
	}

	/**
	 * Removes a deleted site's originals when they are kept outside its
	 * uploads, which WordPress deletes itself. A folder another site uses too
	 * (a filter that returns one path for several sites) is left alone: that
	 * site's original can have the same name there. The site's jobs are stopped
	 * first: a result saved meanwhile would keep an original nothing lists once
	 * the tables are gone.
	 *
	 * @param \WP_Site $site Site being deleted.
	 */
	public static function on_delete_site( \WP_Site $site ): void {
		if ( 'default' === self::location() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		if ( ! self::is_shared() ) {
			JobService::stop_all();
			self::purge_all();
			self::remove_empty_dirs();
		}
		restore_current_blog();
	}

	/**
	 * Whether another site keeps its originals in the current site's folder.
	 * Only a filter can do that: the constant gives each site its own.
	 */
	private static function is_shared(): bool {
		if ( 'filter' !== self::location() ) {
			return false;
		}
		$resolve = static fn( string $dir ): string => (string) ( realpath( $dir ) ? realpath( $dir ) : $dir );
		$own     = $resolve( self::dir() );
		foreach ( get_sites(
			array(
				'fields'       => 'ids',
				'number'       => 0,
				'site__not_in' => array( get_current_blog_id() ),
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			// Set on install and kept while originals are left. Asked first:
			// dir() would create it on a site that never had the plugin.
			$same = false !== get_option( self::SUFFIX_OPTION ) && $resolve( self::dir() ) === $own;
			restore_current_blog();
			if ( $same ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Attachments being deleted in this request.
	 *
	 * @var int[]
	 */
	private static array $deleting = array();

	/**
	 * Removes a deleted attachment's originals and its versions in other
	 * formats, unless another attachment keeps using its files: that one
	 * takes over its records, originals and versions.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_delete_attachment( int $attachment_id ): void {
		// Real Media Library deletes a source's shortcuts while the source is being deleted.
		self::$deleting[] = $attachment_id;
		$heir             = SharedFiles::heir( $attachment_id, self::$deleting );
		if ( $heir ) {
			State::hand_over( $attachment_id, $heir );
			return;
		}
		self::purge( $attachment_id );
		// WordPress deletes the files it knows; their versions are ours.
		Versions::report_problems( Versions::delete_all( $attachment_id ) );
	}

	/**
	 * The originals folder for the current site (no trailing slash).
	 */
	public static function dir(): string {
		/**
		 * Filters the originals folder. Prefer a location outside the web
		 * root when the server ignores .htaccess (nginx).
		 *
		 * @param string $dir Absolute path, no trailing slash.
		 */
		return untrailingslashit( wp_normalize_path( (string) apply_filters( 'open_optimizer_originals_dir', self::unfiltered_dir() ) ) );
	}

	/**
	 * The path set by OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php, or ''.
	 */
	public static function constant_dir(): string {
		return defined( 'OPEN_OPTIMIZER_ORIGINALS_DIR' ) ? (string) OPEN_OPTIMIZER_ORIGINALS_DIR : '';
	}

	/**
	 * Where the folder is set: by a filter, a constant, or the default.
	 *
	 * @return string filter, constant or default.
	 */
	public static function location(): string {
		if ( has_filter( 'open_optimizer_originals_dir' ) ) {
			return 'filter';
		}
		return '' === self::constant_dir() ? 'default' : 'constant';
	}

	/**
	 * The directory before the filter: the per-site folder under the
	 * constant's path, or the default one in uploads.
	 */
	private static function unfiltered_dir(): string {
		if ( '' !== self::constant_dir() ) {
			$dir = untrailingslashit( self::constant_dir() );
			if ( is_multisite() ) {
				$dir .= '/' . self::site_subfolder();
			}
			return $dir;
		}
		return self::uploads_dir() . '/' . self::FOLDER . self::suffix();
	}

	/**
	 * The current site's folder under the constant's path on multisite
	 * (`site-<ID>`), or '' on a single site.
	 */
	public static function site_subfolder(): string {
		return is_multisite() ? 'site-' . get_current_blog_id() : '';
	}

	/**
	 * The folder, relative to the WordPress root when it is inside it, for
	 * telling administrators what to move.
	 */
	public static function display_dir(): string {
		return self::display_path( self::dir() );
	}

	/**
	 * The default folder in uploads, relative to the WordPress root, when
	 * the folder is now set elsewhere and originals are still in the default
	 * one, where they are no longer found; otherwise ''.
	 */
	public static function leftover_dir(): string {
		// Read without creating it: no stored suffix means no default folder.
		$suffix = get_option( self::SUFFIX_OPTION );
		if ( ! is_string( $suffix ) || 1 !== preg_match( '/^[a-z0-9]{24}$/', $suffix ) ) {
			return '';
		}
		$default = wp_normalize_path( self::uploads_dir() ) . '/' . self::FOLDER . $suffix;
		if ( self::dir() === $default || ! is_dir( $default ) ) {
			return '';
		}
		foreach ( self::entries( $default ) ?? array() as $name ) {
			if ( ! isset( self::GUARDS[ $name ] ) && self::holds_files( "$default/$name" ) ) {
				return self::display_path( $default );
			}
		}
		return '';
	}

	/**
	 * A path relative to the WordPress root when it is inside it.
	 *
	 * @param string $path Absolute, normalized path.
	 */
	private static function display_path( string $path ): string {
		$root = trailingslashit( wp_normalize_path( (string) ( realpath( ABSPATH ) ? realpath( ABSPATH ) : ABSPATH ) ) );
		return str_starts_with( $path . '/', $root ) ? substr( $path, strlen( $root ) ) : $path;
	}

	/**
	 * The uploads folder the default folder is in, without symlinks.
	 */
	public static function uploads_dir(): string {
		$base = wp_get_upload_dir()['basedir'];
		return realpath( $base ) ? realpath( $base ) : $base;
	}

	/**
	 * Removes what is left on disk once the originals are deleted: when the
	 * plugin named the directory (the default folder, or a site's folder
	 * under the constant's path), every empty folder in it; then, if nothing
	 * but the guard files is left, the guard files and that directory. A
	 * directory set by the constant on a single site or by the filter is
	 * kept, and so are empty folders in it that no deleted original was in
	 * (purge_all() removes those). Other files are never touched, and while
	 * any remain (such as an original made before its manifest was saved, or
	 * a folder that can't be read) the guards stay to protect them.
	 * Empty folders don't keep the guards.
	 *
	 * @return bool Whether nothing is left that the guards protect.
	 */
	public static function remove_empty_dirs(): bool {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return true;
		}
		$owned = ( '' === self::constant_dir() || is_multisite() )
			&& wp_normalize_path( self::unfiltered_dir() ) === $dir;
		if ( $owned ) {
			self::remove_empty_children( $dir );
		}
		$left = self::entries( $dir );
		if ( null === $left ) {
			return false;
		}
		$guards = array_filter(
			$left,
			static fn( string $name ): bool => isset( self::GUARDS[ $name ] )
				&& ! is_link( "$dir/$name" )
				&& is_file( "$dir/$name" )
				&& file_get_contents( "$dir/$name" ) === self::GUARDS[ $name ]
		);
		foreach ( array_diff( $left, $guards ) as $name ) {
			if ( self::holds_files( "$dir/$name" ) ) {
				return false;
			}
		}
		foreach ( $guards as $name ) {
			wp_delete_file( "$dir/$name" );
		}
		if ( $owned && array() === self::entries( $dir ) ) {
			rmdir( $dir );
		}
		return true;
	}

	/**
	 * Whether a path is, or contains, anything but empty folders. A folder
	 * that can't be read counts as holding files.
	 *
	 * @param string $path Path.
	 */
	private static function holds_files( string $path ): bool {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			return true;
		}
		$entries = self::entries( $path );
		if ( null === $entries ) {
			return true;
		}
		foreach ( $entries as $name ) {
			if ( self::holds_files( "$path/$name" ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Removes the empty folders below a directory, deepest first.
	 *
	 * @param string $dir Directory.
	 */
	private static function remove_empty_children( string $dir ): void {
		foreach ( self::entries( $dir ) ?? array() as $name ) {
			$path = "$dir/$name";
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::remove_empty_children( $path );
				if ( array() === self::entries( $path ) ) {
					rmdir( $path );
				}
			}
		}
	}

	/**
	 * Removes the folders deleted originals were in, from the deepest up to
	 * the originals folder, as long as they are empty.
	 *
	 * @param string[] $keys Keys of deleted originals.
	 */
	public static function remove_empty_parents( array $keys ): void {
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( ! FilePolicy::is_safe_original_key( $key ) ) {
				continue;
			}
			$path = dirname( self::path( $key ) );
			while ( FilePolicy::inside_originals( $path, false ) && ! is_link( $path ) && array() === self::entries( $path ) ) {
				rmdir( $path );
				$path = dirname( $path );
			}
		}
	}

	/**
	 * A directory's entries without `.` and `..`.
	 *
	 * @param string $dir Directory.
	 * @return string[]|null Null when it can't be read.
	 */
	private static function entries( string $dir ): ?array {
		$names = is_dir( $dir ) && is_readable( $dir ) ? scandir( $dir ) : false;
		return false === $names ? null : array_values( array_diff( $names, array( '.', '..' ) ) );
	}

	/**
	 * The random part of the default directory name, created once per site.
	 * Concurrent first requests must agree on it, so it is inserted only if
	 * absent and then read back: whichever insert landed first wins.
	 */
	public static function suffix(): string {
		global $wpdb;
		$valid  = static fn( $value ): bool => is_string( $value ) && 1 === preg_match( '/^[a-z0-9]{24}$/', $value );
		$suffix = get_option( self::SUFFIX_OPTION );
		if ( $valid( $suffix ) ) {
			return $suffix;
		}
		$candidate = strtolower( wp_generate_password( 24, false ) );
		// add_option() overwrites on a duplicate key; INSERT IGNORE keeps the first value.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::SUFFIX_OPTION, $candidate ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic first write; caches are cleared below.
		wp_cache_delete( self::SUFFIX_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$suffix = get_option( self::SUFFIX_OPTION );
		if ( ! $valid( $suffix ) ) {
			// A damaged stored value: replace it.
			update_option( self::SUFFIX_OPTION, $candidate, false );
			$suffix = $candidate;
		}
		return $suffix;
	}

	/**
	 * Creates the directory and its guard files when missing.
	 */
	public static function ensure_dir(): bool {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		foreach ( self::GUARDS as $name => $contents ) {
			$guard = "$dir/$name";
			if ( is_link( $guard ) || ( file_exists( $guard ) && ! is_file( $guard ) ) ) {
				return false;
			}
			if ( ! file_exists( $guard ) && false === @file_put_contents( $guard, $contents ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the return value.
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a path is the originals folder or inside it, after resolving
	 * symlinks and `..` (a missing path by its nearest existing parent).
	 *
	 * @param string $path Absolute path.
	 */
	public static function contains( string $path ): bool {
		return FilePolicy::inside_originals( $path, true );
	}

	/**
	 * Absolute path of an original.
	 *
	 * @param string $key File key (path relative to uploads).
	 */
	public static function path( string $key ): string {
		return self::dir() . '/' . $key;
	}

	/**
	 * A new name for the original of a file that is gone, in the same folder.
	 * Under its own name, a later upload called the same would take it for its
	 * original (keep()). WordPress strips `~` from upload names, so an upload
	 * can't be called like this.
	 *
	 * @param string $key File key.
	 */
	public static function kept_key( string $key ): string {
		$suffix = '~oo-kept-' . strtolower( wp_generate_password( 8, false ) );
		return (string) preg_replace( '/(\.[^.\/]+)?$/', $suffix . '$1', $key, 1 );
	}

	/**
	 * Whether a key is from kept_key().
	 *
	 * @param string $key File key.
	 */
	public static function is_kept_key( string $key ): bool {
		return 1 === preg_match( '/~oo-kept-[a-z0-9]{8}(?:\.[^.\/]+)?$/', $key );
	}

	/**
	 * Where optimization of a file starts: its original when there is one,
	 * otherwise the current file.
	 *
	 * @param array<string, mixed> $file FileSet record.
	 */
	public static function source_for( array $file ): string {
		return $file['original'] ? self::path( $file['key'] ) : $file['path'];
	}

	/**
	 * Copies a file before its first replacement. An existing original is
	 * never overwritten.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $file          FileSet record.
	 * @return bool Whether a verified original exists afterwards.
	 */
	public static function keep( int $attachment_id, array $file ): bool {
		$manifest = State::originals( $attachment_id, true );
		$key      = (string) $file['key'];
		if ( ! FilePolicy::is_safe_original_key( $key ) ) {
			return false;
		}
		$target = self::path( $key );
		if ( is_link( $target ) ) {
			return false;
		}
		if ( ! empty( $manifest[ $key ]['stale'] ) ) {
			// The original of an earlier version of the file: it must go first.
			if ( null === self::remove_listed( $attachment_id, $manifest, $key ) || isset( $manifest[ $key ] ) ) {
				return false;
			}
		}
		if ( isset( $manifest[ $key ] ) ) {
			// Only an intact original lets the original be replaced.
			return is_file( $target ) && sha1_file( $target ) === $manifest[ $key ]['sha1'];
		}
		if ( ! self::ensure_dir() || ! wp_mkdir_p( dirname( $target ) ) ) {
			return false;
		}
		if ( is_file( $target ) ) {
			// An original without a manifest entry (the request died before saving
			// it). Adopt it: if the original was replaced since, it is the only
			// original left, so it must not be overwritten.
			$sha1 = (string) sha1_file( $target );
		} else {
			$sha1 = (string) sha1_file( $file['path'] );
			if ( ! FileStore::write_original( $file['path'], $target, $sha1 ) ) {
				return false;
			}
		}
		$manifest[ $key ] = array(
			'file'    => $key,
			'bytes'   => (int) filesize( $target ),
			'sha1'    => $sha1,
			'created' => time(),
		);
		if ( ! State::save_originals( $attachment_id, $manifest ) ) {
			return false;
		}
		self::add_usage( $manifest[ $key ]['bytes'] );
		return true;
	}

	/**
	 * Puts every copied file back. The originals are kept, so the item can
	 * be optimized again from them. Versions in other formats are deleted,
	 * except those of a file that couldn't be put back.
	 *
	 * A file is only overwritten while it is still the one this plugin wrote
	 * (same checksum as recorded). Anything else, such as a size WordPress
	 * regenerated since, is left alone and reported as skipped.
	 *
	 * Only the attachment's current files are restored, and the files
	 * WordPress keeps from before an edit (FileSet::backups()): an original
	 * kept under a name nothing uses any more (renamed or deleted by another
	 * plugin) is never written back, so no file appears that nothing
	 * references.
	 *
	 * @param int                                 $attachment_id Attachment ID.
	 * @param array<string, array<string, mixed>> $files         Attachment files and edit backups after reconciliation.
	 * @return array{restored: string[], failed: string[], skipped: string[], problems?: array<string, string>} File keys and WebP cleanup issues.
	 */
	public static function restore( int $attachment_id, array $files ): array {
		$result = array(
			'restored' => array(),
			'failed'   => array(),
			'skipped'  => array(),
		);
		foreach ( $files as $key => $file ) {
			if ( ! $file['original'] ) {
				continue;
			}
			$key      = (string) $key;
			$decision = FilePolicy::restore_decision( $file, $file['optimized'] );
			if ( FilePolicy::RESTORE_ALREADY_ORIGINAL === $decision ) {
				continue;
			}
			if ( FilePolicy::RESTORE_MODIFIED === $decision ) {
				$result['skipped'][] = $key;
				continue;
			}
			$ok                                      = FileStore::restore_original( self::path( $key ), (string) $file['path'], (string) $file['original']['sha1'] );
			$result[ $ok ? 'restored' : 'failed' ][] = $key;
		}
		if ( $result['restored'] ) {
			Disk::update_filesizes( $attachment_id, $result['restored'] );
			State::forget_files( $attachment_id, $result['restored'] );
		}
		// Versions in other formats go with the optimization, except those of
		// a file still optimized because it couldn't be put back.
		$versions = Versions::delete_all( $attachment_id, $result['failed'], false );
		Disk::purge_cache( $attachment_id, array_merge( $result['restored'], array_keys( $versions ) ) );

		/**
		 * Fires after an attachment's originals were restored.
		 *
		 * @param int                                             $attachment_id Attachment ID.
		 * @param array{restored: string[], failed: string[], skipped: string[]} $result File keys.
		 */
		do_action( 'open_optimizer_restored', $attachment_id, $result );
		$problems = Versions::problems( $versions );
		if ( $problems ) {
			$result['problems'] = $problems;
		}
		return $result;
	}

	/**
	 * Deletes an attachment's originals and keeps its (optimized) files. An
	 * entry is dropped only once its file is gone (deleted now, or already
	 * missing); a file that can't be deleted keeps its entry, so it stays
	 * tracked and counted.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{freed: int, kept: string[]} Bytes freed, and keys whose files could not be deleted.
	 */
	public static function purge( int $attachment_id ): array {
		$manifest = State::originals( $attachment_id, true );
		$freed    = self::remove_listed( $attachment_id, $manifest );
		return array(
			'freed' => $freed ?? 0,
			'kept'  => array_map( 'strval', array_keys( $manifest ) ),
		);
	}

	/**
	 * Purges all listed copies or discards one obsolete copy. Only an
	 * obsolete copy that remains on disk must be hidden from restore.
	 *
	 * @param int                                 $attachment_id Attachment ID.
	 * @param array<string, array<string, mixed>> $manifest      Updated only after saving.
	 * @param string|null                         $obsolete      Rewritten file key, or null for a purge.
	 * @return int|null Bytes removed from the manifest, or null on a failed save.
	 */
	private static function remove_listed( int $attachment_id, array &$manifest, ?string $obsolete = null ): ?int {
		$remaining = $manifest;
		$freed     = 0;
		foreach ( null === $obsolete ? array_keys( $manifest ) : array( $obsolete ) as $key ) {
			if ( FileStore::delete_original_file( (string) $key ) ) {
				$freed += (int) $manifest[ $key ]['bytes'];
				unset( $remaining[ $key ] );
			} elseif ( null !== $obsolete ) {
				$remaining[ $key ]['stale'] = true;
			}
		}
		if ( $remaining !== $manifest ) {
			if ( ! State::save_originals( $attachment_id, $remaining ) ) {
				return null;
			}
			$manifest = $remaining;
			self::add_usage( -$freed );
		}
		return $freed;
	}

	/**
	 * Discards the saved copy of a file that was rewritten or removed.
	 *
	 * An original that can't be deleted keeps its entry, marked stale: it is
	 * then neither a source nor restored, and isn't adopted as the new
	 * file's original. The next original of the file deletes it first.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 * @return bool|WP_Error Whether a copy was listed, or a manifest error.
	 */
	public static function discard_obsolete( int $attachment_id, string $key ) {
		$manifest     = State::originals( $attachment_id, true );
		$had_original = isset( $manifest[ $key ] );
		if ( $had_original && null === self::remove_listed( $attachment_id, $manifest, $key ) ) {
			return new WP_Error( 'open_optimizer_db_error', __( 'Could not update the list of originals. Try again.', 'open-image-optimizer' ), array( 'status' => 500 ) );
		}
		return $had_original;
	}

	/**
	 * Deletes every original on the site, in batches, and the folders they
	 * leave empty.
	 *
	 * @param int[] $except Attachments whose originals stay.
	 * @return int Attachments purged.
	 */
	public static function purge_all( array $except = array() ): int {
		global $wpdb;
		$count = 0;
		$after = 0;
		// Page by ID: attachments whose files can't be deleted keep their
		// manifest, and must not be fetched again.
		do {
			$ids = array_map(
				'intval',
				$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Admin action, batched by ID.
					$wpdb->prepare(
						"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT 100",
						State::ORIGINALS_META,
						$after
					)
				)
			);
			foreach ( $ids as $id ) {
				$after = $id;
				if ( in_array( $id, $except, true ) ) {
					continue;
				}
				$keys = array_map( 'strval', array_keys( State::originals( $id, true ) ) );
				self::remove_empty_parents( array_diff( $keys, self::purge( $id )['kept'] ) );
				++$count;
			}
		} while ( $ids );
		self::recalculate_usage();
		return $count;
	}

	/**
	 * Sets the usage total from the manifests themselves, correcting any
	 * drift in the running total.
	 */
	public static function recalculate_usage(): int {
		global $wpdb;
		$total = 0;
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", State::ORIGINALS_META ) ) as $value ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Admin action.
			$manifest = maybe_unserialize( $value );
			foreach ( is_array( $manifest ) ? $manifest : array() as $entry ) {
				$total += (int) ( $entry['bytes'] ?? 0 );
			}
		}
		update_option( self::USAGE_OPTION, $total, false );
		return $total;
	}

	/**
	 * Files in the originals folder that no attachment's manifest lists, such
	 * as the originals of an attachment deleted with raw SQL (no hook runs).
	 * Only counted, never deleted: a missing manifest doesn't prove an original
	 * is unwanted (a database restored from a backup lists it again).
	 *
	 * @return array{files: int, bytes: int}|null Null when part of the folder can't be read.
	 */
	public static function unreferenced(): ?array {
		global $wpdb;
		$found = array(
			'files' => 0,
			'bytes' => 0,
		);
		$dir   = self::dir();
		if ( ! is_dir( $dir ) ) {
			return $found;
		}
		$listed = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", State::ORIGINALS_META ) ) as $value ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Diagnostics, on demand.
			$manifest = maybe_unserialize( $value );
			foreach ( is_array( $manifest ) ? $manifest : array() as $key => $entry ) {
				$listed[ (string) $key ] = true;
			}
		}
		// A folder that can't be opened throws, at the top or deeper: the
		// count is then unknown rather than too low.
		try {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( ! $file->isFile() || $file->isLink() ) {
					continue;
				}
				$key = substr( wp_normalize_path( $file->getPathname() ), strlen( $dir ) + 1 );
				if ( isset( $listed[ $key ] ) || isset( self::GUARDS[ $key ] ) ) {
					continue;
				}
				++$found['files'];
				$found['bytes'] += (int) $file->getSize();
			}
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}
		return $found;
	}

	/**
	 * Total bytes held in originals.
	 */
	public static function usage(): int {
		return max( 0, (int) get_option( self::USAGE_OPTION, 0 ) );
	}

	/**
	 * Adjusts the cached usage total.
	 *
	 * @param int $bytes Change in bytes.
	 */
	private static function add_usage( int $bytes ): void {
		if ( $bytes ) {
			update_option( self::USAGE_OPTION, max( 0, self::usage() + $bytes ), false );
		}
	}
}
