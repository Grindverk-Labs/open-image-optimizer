<?php
/**
 * Byte-for-byte copies of original files.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Originals;

use OpenOptimizer\Media\Copies;
use OpenOptimizer\Media\Disk;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\SharedFiles;
use OpenOptimizer\Media\State;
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
 * ignores them, which the Site Health test detects (S11).
 *
 * The manifest lives in the `_open_optimizer_originals` attachment meta.
 */
final class OriginalStore {

	public const SUFFIX_OPTION = 'open_optimizer_originals_suffix';

	public const USAGE_OPTION = 'open_optimizer_originals_bytes';

	/** Option holding the last exposure() result, for diagnostics. */
	public const EXPOSURE_OPTION = 'open_optimizer_originals_exposure';

	/** The default folder's name, before the random part. */
	public const FOLDER = 'open-optimizer-originals-';

	private const GUARDS = array(
		'.htaccess'  => "# Open Image Optimizer original copies are not public.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
		'index.php'  => "<?php\n// Silence is golden.\n",
	);

	/**
	 * Hooks attachment deletion.
	 */
	public static function register(): void {
		add_action( 'delete_attachment', array( self::class, 'on_delete_attachment' ) );
	}

	/**
	 * Attachments being deleted in this request.
	 *
	 * @var int[]
	 */
	private static array $deleting = array();

	/**
	 * Removes a deleted attachment's original copies and its copies in other
	 * formats, unless another attachment keeps using its files: that one
	 * takes over its records and copies.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_delete_attachment( int $attachment_id ): void {
		// Real Media Library deletes a source's shortcuts while the source is being deleted.
		self::$deleting[] = $attachment_id;
		$heir             = SharedFiles::heir( $attachment_id, self::$deleting );
		if ( $heir ) {
			self::hand_over( $attachment_id, $heir );
			return;
		}
		self::purge( $attachment_id );
		// WordPress deletes the files it knows; their copies are ours.
		Copies::delete_all( $attachment_id );
	}

	/**
	 * Gives an attachment's records, last job and original copies to another
	 * attachment with the same files. The giver's entries win: only an owner
	 * has any. The last job's per-file outcomes are keyed by file, so they
	 * still describe the shared files.
	 *
	 * @param int $from Attachment being deleted.
	 * @param int $to   Attachment that keeps the files.
	 */
	private static function hand_over( int $from, int $to ): void {
		$giver    = State::get( $from );
		$manifest = State::originals( $from, true );
		$before   = State::get( $to );
		$state    = array(
			'files'       => $giver['files'] + $before['files'],
			'copies'      => $giver['copies'] + $before['copies'],
			'declined'    => $giver['declined'] + $before['declined'],
			'last_job_id' => max( $giver['last_job_id'], $before['last_job_id'] ),
		);
		if ( $state !== $before ) {
			update_post_meta( $to, State::META, $state );
		}
		if ( $manifest ) {
			update_post_meta( $to, State::ORIGINALS_META, $manifest + State::originals( $to, true ) );
		}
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
	 * the folder is now set elsewhere and copies are still in the default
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
	 * Removes what is left on disk once the copies are deleted: when the
	 * plugin named the directory (the default folder, or a site's folder
	 * under the constant's path), every empty folder in it; then, if nothing
	 * but the guard files is left, the guard files and that directory. A
	 * directory set by the constant on a single site or by the filter is
	 * kept, and so are empty folders in it that no deleted copy was in
	 * (purge_all() removes those). Other files are never touched, and while
	 * any remain (such as a copy made before its manifest was saved, or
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
			static fn( string $name ): bool => isset( self::GUARDS[ $name ] ) && file_get_contents( "$dir/$name" ) === self::GUARDS[ $name ]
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
	 * Removes the folders deleted copies were in, from the deepest up to
	 * the originals folder, as long as they are empty.
	 *
	 * @param string[] $keys Keys of deleted copies.
	 */
	private static function remove_empty_parents( array $keys ): void {
		$root = self::dir();
		foreach ( $keys as $key ) {
			$path = dirname( self::path( $key ) );
			while ( 0 === strpos( $path, $root . '/' ) && ! is_link( $path ) && array() === self::entries( $path ) ) {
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
			if ( ! file_exists( "$dir/$name" ) ) {
				file_put_contents( "$dir/$name", $contents );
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
		$resolve = static function ( string $path ): string {
			// The missing part can't hold symlinks, so its dots are resolved as text.
			$missing = array();
			while ( false === realpath( $path ) && dirname( $path ) !== $path ) {
				array_unshift( $missing, wp_basename( $path ) );
				$path = dirname( $path );
			}
			$real     = realpath( $path );
			$resolved = false === $real ? $path : $real;
			foreach ( $missing as $part ) {
				if ( '..' === $part ) {
					$resolved = dirname( $resolved );
				} elseif ( '.' !== $part && '' !== $part ) {
					$resolved .= '/' . $part;
				}
			}
			return wp_normalize_path( $resolved );
		};
		$dir     = $resolve( self::dir() );
		$path    = $resolve( $path );
		return $path === $dir || 0 === strpos( $path, $dir . '/' );
	}

	/**
	 * Absolute path of an original copy.
	 *
	 * @param string $key File key (path relative to uploads).
	 */
	public static function path( string $key ): string {
		return self::dir() . '/' . $key;
	}

	/**
	 * Where optimization of a file starts: its original copy when there is one,
	 * otherwise the current file.
	 *
	 * @param array<string, mixed> $file FileSet record.
	 */
	public static function source_for( array $file ): string {
		return $file['original'] ? self::path( $file['key'] ) : $file['path'];
	}

	/**
	 * Copies a file before its first replacement. An existing copy is
	 * never overwritten.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $file          FileSet record.
	 * @return bool Whether a verified copy exists afterwards.
	 */
	public static function keep( int $attachment_id, array $file ): bool {
		$manifest = State::originals( $attachment_id, true );
		$key      = $file['key'];
		$target   = self::path( $key );
		if ( ! empty( $manifest[ $key ]['stale'] ) ) {
			// A copy of an earlier version of the file: it must go first.
			if ( ! self::delete_copy( $key ) ) {
				return false;
			}
			self::add_usage( - (int) $manifest[ $key ]['bytes'] );
			unset( $manifest[ $key ] );
		}
		if ( isset( $manifest[ $key ] ) ) {
			// Only an intact copy lets the original be replaced.
			return is_file( $target ) && sha1_file( $target ) === $manifest[ $key ]['sha1'];
		}
		if ( ! self::ensure_dir() || ! wp_mkdir_p( dirname( $target ) ) ) {
			return false;
		}
		if ( is_file( $target ) ) {
			// A copy without a manifest entry (the request died before saving
			// it). Adopt it: if the original was replaced since, it is the only
			// copy left, so it must not be overwritten.
			$sha1 = (string) sha1_file( $target );
		} else {
			$sha1 = (string) sha1_file( $file['path'] );
			if ( ! Disk::replace( $file['path'], $target, $sha1 ) ) {
				return false;
			}
		}
		$manifest[ $key ] = array(
			'file'    => $key,
			'bytes'   => (int) filesize( $target ),
			'sha1'    => $sha1,
			'created' => time(),
		);
		update_post_meta( $attachment_id, State::ORIGINALS_META, $manifest );
		self::add_usage( $manifest[ $key ]['bytes'] );
		return true;
	}

	/**
	 * Puts every copied file back. The copies are kept (S8), so the item can
	 * be optimized again from them. Copies in other formats are deleted,
	 * except those of a file that couldn't be put back.
	 *
	 * A file is only overwritten while it is still the one this plugin wrote
	 * (same checksum as recorded). Anything else, such as a size WordPress
	 * regenerated since, is left alone and reported as skipped.
	 *
	 * Only the attachment's current files are restored: a copy kept under a
	 * name it no longer uses (renamed or deleted by another plugin) is never
	 * written back, so no file appears that nothing references.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{restored: string[], failed: string[], skipped: string[]} File keys.
	 */
	public static function restore( int $attachment_id ): array {
		$result = array(
			'restored' => array(),
			'failed'   => array(),
			'skipped'  => array(),
		);
		$state  = State::get( $attachment_id );
		foreach ( FileSet::for_attachment( $attachment_id, false ) as $key => $file ) {
			if ( ! $file['original'] ) {
				continue;
			}
			$key   = (string) $key;
			$entry = $file['original'];
			$dest  = $file['path'];
			if ( is_file( $dest ) ) {
				clearstatcache( true, $dest );
				if ( sha1_file( $dest ) === $entry['sha1'] ) {
					continue; // Already the original.
				}
				$written = $state['files'][ $key ]['optimized_sha1'] ?? null;
				if ( null === $written || sha1_file( $dest ) !== $written ) {
					$result['skipped'][] = $key;
					continue;
				}
			}
			$ok                                      = Disk::replace( self::path( $key ), $dest, (string) $entry['sha1'] );
			$result[ $ok ? 'restored' : 'failed' ][] = $key;
		}
		if ( $result['restored'] ) {
			Disk::update_filesizes( $attachment_id, $result['restored'] );
			$state = State::get( $attachment_id );
			foreach ( $result['restored'] as $key ) {
				unset( $state['files'][ $key ] );
			}
			update_post_meta( $attachment_id, State::META, $state );
		}
		// Copies in other formats go with the optimization, except those of
		// a file still optimized because it couldn't be put back.
		$copies = Copies::delete_all( $attachment_id, $result['failed'], false );
		Disk::purge_cache( $attachment_id, array_merge( $result['restored'], $copies ) );

		/**
		 * Fires after an attachment's originals were restored.
		 *
		 * @param int                                             $attachment_id Attachment ID.
		 * @param array{restored: string[], failed: string[], skipped: string[]} $result File keys.
		 */
		do_action( 'open_optimizer_restored', $attachment_id, $result );
		return $result;
	}

	/**
	 * Settles records and copies kept under names that are no longer the
	 * attachment's files, after another plugin renamed or deleted them.
	 * Runs before a job starts and before a restore, under the attachment's
	 * lock.
	 *
	 * A name whose file is gone moves to the current file that holds the
	 * bytes last known under it, when nothing is recorded for that file yet:
	 * the file was renamed, so its record and copy follow it. It isn't
	 * optimized a second time, and Restore still brings back the true
	 * original. Otherwise the name is forgotten (record and copy).
	 *
	 * A name whose file still exists is left alone: the file is no longer
	 * this attachment's, but the copy may be its only original. Either way
	 * it is never restored, and its copy is deleted with the attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function reconcile( int $attachment_id ): void {
		$state    = State::get( $attachment_id );
		$manifest = State::originals( $attachment_id, true );
		$current  = array_map( 'strval', array_keys( FileSet::size_names( $attachment_id ) ) );
		$known    = array_map( 'strval', array_keys( $state['files'] + $manifest + $state['copies'] ) );
		$old      = array_diff( $known, $current );
		if ( ! $old ) {
			return;
		}
		// Where a renamed file can have gone: current files nothing is recorded for. Hashed on demand.
		$unclaimed = array_fill_keys( array_diff( $current, $known ), null );
		$gone      = array();
		foreach ( $old as $key ) {
			if ( 0 !== validate_file( $key ) ) {
				continue; // Not a name this plugin wrote; its copy path could leave the folder.
			}
			$path = FileSet::path_for( $key );
			if ( null !== $path && file_exists( $path ) ) {
				continue;
			}
			$to = self::renamed_to( $key, $state, $manifest, $unclaimed );
			if ( null !== $to ) {
				unset( $unclaimed[ $to ] );
				self::move( $attachment_id, $key, $to );
			} else {
				self::forget_file( $attachment_id, $key );
			}
			$gone[] = $key;
		}
		self::remove_empty_parents( $gone );
	}

	/**
	 * The current file a gone name was renamed to: one nothing is recorded
	 * for that holds the bytes last known under the old name (what this
	 * plugin wrote, the original after a restore, or the file a copy in
	 * another format was made from).
	 *
	 * @param string                              $key       Old file key.
	 * @param array<string, mixed>                $state     Optimization state.
	 * @param array<string, array<string, mixed>> $manifest  Copies, with stale ones.
	 * @param array<string, string|null>          $unclaimed Candidate key => SHA-1, null until hashed.
	 * @return string|null Its key, or null.
	 */
	private static function renamed_to( string $key, array $state, array $manifest, array &$unclaimed ): ?string {
		$entry = $manifest[ $key ] ?? null;
		$sha1  = $state['files'][ $key ]['optimized_sha1'] ?? ( $entry && empty( $entry['stale'] ) ? $entry['sha1'] : null );
		if ( ! $sha1 ) {
			// A file kept as it was is known by the copies made from it.
			$sources = array_filter( array_column( (array) ( $state['copies'][ $key ] ?? array() ), 'source_sha1' ) );
			$sha1    = $sources ? (string) reset( $sources ) : null;
		}
		if ( ! $sha1 ) {
			return null;
		}
		foreach ( $unclaimed as $candidate => $hash ) {
			$candidate = (string) $candidate;
			if ( null === $hash ) {
				$path                    = FileSet::path_for( $candidate );
				$hash                    = null !== $path && is_file( $path ) ? (string) sha1_file( $path ) : '';
				$unclaimed[ $candidate ] = $hash;
			}
			if ( $hash === $sha1 ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Moves a file's record, original copy and copies in other formats to
	 * the name it was renamed to.
	 *
	 * The record always moves, so the renamed file is never optimized a
	 * second time. A copy that can't move (something already holds its new
	 * place) is dropped: the file is then optimized with no original, as
	 * with copies turned off, and isn't optimized again.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $from          Old file key.
	 * @param string $to            New file key.
	 */
	private static function move( int $attachment_id, string $from, string $to ): void {
		$manifest = State::originals( $attachment_id, true );
		$entry    = $manifest[ $from ] ?? null;
		$target   = self::path( $to );
		if ( $entry && empty( $entry['stale'] ) && ! file_exists( $target ) && wp_mkdir_p( dirname( $target ) )
			&& @rename( self::path( $from ), $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled below.
			unset( $manifest[ $from ] );
			$manifest[ $to ] = array( 'file' => $to ) + $entry;
			update_post_meta( $attachment_id, State::ORIGINALS_META, $manifest );
		}
		// Its record, and the record of copies it didn't keep (same file, same
		// fingerprint), follow the new name.
		$state = State::get( $attachment_id );
		$moved = false;
		foreach ( array( 'files', 'declined' ) as $part ) {
			if ( isset( $state[ $part ][ $from ] ) ) {
				$state[ $part ][ $to ] = $state[ $part ][ $from ];
				unset( $state[ $part ][ $from ] );
				$moved = true;
			}
		}
		if ( $moved ) {
			update_post_meta( $attachment_id, State::META, $state );
		}
		Copies::move( $attachment_id, $from, $to );
		// A copy left under the old name (stale, or unable to move) goes.
		self::forget_file( $attachment_id, $from );
	}

	/**
	 * Deletes an attachment's original copies and keeps its (optimized) files. An
	 * entry is dropped only once its file is gone (deleted now, or already
	 * missing); a file that can't be deleted keeps its entry, so it stays
	 * tracked and counted.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{freed: int, kept: string[]} Bytes freed, and keys whose files could not be deleted.
	 */
	public static function purge( int $attachment_id ): array {
		$manifest = State::originals( $attachment_id, true );
		$freed    = 0;
		foreach ( $manifest as $key => $entry ) {
			if ( self::delete_copy( (string) $key ) ) {
				$freed += (int) $entry['bytes'];
				unset( $manifest[ $key ] );
			}
		}
		if ( $manifest ) {
			update_post_meta( $attachment_id, State::ORIGINALS_META, $manifest );
		} else {
			delete_post_meta( $attachment_id, State::ORIGINALS_META );
		}
		self::add_usage( -$freed );
		return array(
			'freed' => $freed,
			'kept'  => array_map( 'strval', array_keys( $manifest ) ),
		);
	}

	/**
	 * Forgets one file's optimization: deletes its original copy and its
	 * copies in other formats, and drops its record. Used when WordPress
	 * rewrote the file, so none of them matches it.
	 *
	 * A copy that can't be deleted keeps its entry, marked stale: it is
	 * then neither a source nor restored, and isn't adopted as the new
	 * file's copy. The next copy of the file deletes it first.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           File key.
	 * @return bool Whether there was anything to forget.
	 */
	public static function forget_file( int $attachment_id, string $key ): bool {
		$copied = isset( State::get( $attachment_id )['copies'][ $key ] );
		if ( $copied ) {
			Copies::delete( $attachment_id, $key );
		}
		$manifest = State::originals( $attachment_id, true );
		$state    = State::get( $attachment_id );
		if ( isset( $state['declined'][ $key ] ) ) {
			unset( $state['declined'][ $key ] );
			update_post_meta( $attachment_id, State::META, $state );
		}
		if ( ! isset( $manifest[ $key ] ) && ! isset( $state['files'][ $key ] ) ) {
			return $copied;
		}
		if ( isset( $manifest[ $key ] ) ) {
			if ( self::delete_copy( $key ) ) {
				self::add_usage( - (int) $manifest[ $key ]['bytes'] );
				unset( $manifest[ $key ] );
			} else {
				$manifest[ $key ]['stale'] = true;
			}
			if ( $manifest ) {
				update_post_meta( $attachment_id, State::ORIGINALS_META, $manifest );
			} else {
				delete_post_meta( $attachment_id, State::ORIGINALS_META );
			}
		}
		if ( isset( $state['files'][ $key ] ) ) {
			unset( $state['files'][ $key ] );
			update_post_meta( $attachment_id, State::META, $state );
		}
		return true;
	}

	/**
	 * Deletes one original copy. A key that could leave the originals folder
	 * (`..`, `./`) is refused, so its entry stays tracked.
	 *
	 * @param string $key File key.
	 * @return bool Whether it is gone (deleted now, or already missing).
	 */
	private static function delete_copy( string $key ): bool {
		if ( 0 !== validate_file( $key ) ) {
			return false;
		}
		$path = self::path( $key );
		wp_delete_file( $path );
		clearstatcache( true, $path );
		return ! is_file( $path );
	}

	/**
	 * Deletes every original copy on the site, in batches, and the folders they
	 * leave empty.
	 *
	 * @param int[] $except Attachments whose copies stay.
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
	 * as the copies of an attachment deleted with raw SQL (no hook runs).
	 * Only counted, never deleted: a missing manifest doesn't prove a copy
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
	 * Total bytes held in original copies.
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
		$dir = self::dir();
		$url = self::url();
		if ( null === $url ) {
			// No web-served directory contains it. Without a document root
			// (e.g. from the command line) that can't be known.
			return array(
				'status' => '' === self::document_root() ? 'unknown' : 'protected',
				'url'    => null,
			);
		}

		if ( ! self::ensure_dir() ) {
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
	 * WordPress directory, then the web server's document root. A uploads
	 * URL on another host (a CDN) is skipped.
	 */
	public static function url(): ?string {
		$dir     = self::dir();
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
		if ( null === $url || 0 === strpos( wp_basename( self::dir() ), self::FOLDER ) ) {
			return 'location ~ /' . self::FOLDER . " {\n\tdeny all;\n}";
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return 'location ^~ ' . trailingslashit( $path ) . " {\n\tdeny all;\n}";
	}
}
