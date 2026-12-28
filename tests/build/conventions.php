<?php
/**
 * Project rules no linter knows, checked on the files git tracks and on new
 * ones (bin/check conventions):
 *
 * - no em dashes or emojis;
 * - every hook of the plugin is in docs/hooks.md;
 * - files are written, moved and deleted only by the classes allowed to;
 * - images are only in tests/fixtures (a user's photo can hold a GPS position).
 *
 * Prints `file:line: problem` lines and exits 1 when there are any.
 *
 * Usage: php tests/build/conventions.php [root]
 *
 * @package OpenOptimizer
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.Security.EscapeOutput, WordPress.NamingConventions.PrefixAllGlobals -- A command-line script; WordPress isn't loaded.

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/** Functions that change files. */
const FILE_WRITERS = array( 'file_put_contents', 'fopen', 'rename', 'copy', 'link', 'symlink', 'unlink', 'rmdir', 'move_uploaded_file', 'wp_delete_file', 'wp_delete_file_from_directory' );

/** Which of them each file may call. The first two may call any: image files are written there. */
const MAY_WRITE = array(
	'includes/Media/FileStore.php'         => FILE_WRITERS,
	'includes/Media/Disk.php'              => FILE_WRITERS,
	// The guard files and empty folders of the originals folder.
	'includes/Originals/OriginalStore.php' => array( 'file_put_contents', 'wp_delete_file', 'rmdir' ),
	// The test file the privacy check downloads.
	'includes/Originals/ExposureProbe.php' => array( 'file_put_contents', 'wp_delete_file' ),
);

$root = realpath( $argv[1] ?? dirname( __DIR__, 2 ) );
if ( ! $root || ! chdir( $root ) ) {
	fwrite( STDERR, "conventions: no such folder\n" );
	exit( 2 );
}

/**
 * The files `git ls-files` lists.
 *
 * @param string $options Options, already escaped.
 * @return string[]
 */
function listed( string $options ): array {
	exec( "git ls-files -z $options", $out, $status );
	if ( 0 !== $status ) {
		fwrite( STDERR, "conventions: git ls-files failed\n" );
		exit( 2 );
	}
	return array_filter( explode( "\0", implode( "\n", $out ) ), 'is_file' );
}

/**
 * Calls to global functions in PHP code, not in comments or strings.
 *
 * @param string $code PHP code.
 * @return array<int, array{name: string, line: int, first: string|null, whole: bool, mode: mixed}> `first` is the first argument when it is a string (up to a variable in it, then not `whole`); `mode` is the token of a second argument after a simple first one.
 */
function calls( string $code ): array {
	$tokens = array_values(
		array_filter(
			token_get_all( $code ),
			static fn( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
		)
	);
	$found  = array();
	foreach ( $tokens as $i => $token ) {
		if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) || '(' !== ( $tokens[ $i + 1 ] ?? '' ) ) {
			continue;
		}
		$before = $tokens[ $i - 1 ] ?? '';
		if ( is_array( $before ) && in_array( $before[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW ), true ) ) {
			continue;
		}
		$argument = $tokens[ $i + 2 ] ?? '';
		$first    = null;
		if ( is_array( $argument ) && T_CONSTANT_ENCAPSED_STRING === $argument[0] ) {
			$first = substr( $argument[1], 1, -1 );
		} elseif ( '"' === $argument && is_array( $tokens[ $i + 3 ] ?? '' ) && T_ENCAPSED_AND_WHITESPACE === $tokens[ $i + 3 ][0] ) {
			$first = $tokens[ $i + 3 ][1];
		}
		$found[] = array(
			'name'  => strtolower( ltrim( $token[1], '\\' ) ),
			'line'  => $token[2],
			'first' => $first,
			'mode'  => $tokens[ $i + 4 ] ?? '',
			'whole' => is_array( $argument ),
		);
	}
	return $found;
}

$problems = array();

// Text. Private notes that aren't committed are left alone; rtk wrote its file.
$private = static fn( string $file ): bool => str_starts_with( $file, 'notes/' );
$files   = array_merge( listed( '--cached' ), array_filter( listed( '--others --exclude-standard' ), static fn( string $file ): bool => ! $private( $file ) ) );
foreach ( array_unique( $files ) as $file ) {
	if ( str_starts_with( $file, '.rtk/' ) ) {
		continue;
	}
	$text = (string) file_get_contents( $file );
	if ( str_contains( substr( $text, 0, 8000 ), "\0" ) ) {
		continue; // Binary, as git tells it.
	}
	foreach ( explode( "\n", $text ) as $number => $line ) {
		if ( preg_match( '/\x{2014}/u', $line ) ) {
			$problems[] = sprintf( '%s:%d: em dash: use a comma, a colon or two sentences', $file, $number + 1 );
		}
		// Pictures, and characters turned into one by the selector U+FE0F.
		if ( preg_match( '/[\x{1F000}-\x{1FAFF}\x{2705}\x{274C}\x{274E}\x{2728}\x{2B50}\x{26A1}\x{2753}-\x{2757}\x{FE0F}]/u', $line ) ) {
			$problems[] = sprintf( '%s:%d: emoji: say it in words', $file, $number + 1 );
		}
	}
}

// PHP code.
$hooks = (string) file_get_contents( 'docs/hooks.md' );
foreach ( $files as $file ) {
	if ( ! preg_match( '#^(includes/.*|open-optimizer|uninstall)\.php$#', $file ) ) {
		continue;
	}
	foreach ( calls( (string) file_get_contents( $file ) ) as $call ) {
		if ( in_array( $call['name'], array( 'apply_filters', 'do_action', 'apply_filters_ref_array', 'do_action_ref_array' ), true )
			&& null !== $call['first'] && str_starts_with( $call['first'], 'open_optimizer_' )
			&& ! preg_match( '/`' . preg_quote( $call['first'], '/' ) . ( $call['whole'] ? '`' : '' ) . '/', $hooks ) ) {
			$problems[] = sprintf( '%s:%d: hook %s is not in docs/hooks.md: add a row for it', $file, $call['line'], $call['first'] );
		}
		$reads = 'fopen' === $call['name'] && is_array( $call['mode'] ) && preg_match( '/^[\'"]r[bt]?[\'"]$/', $call['mode'][1] );
		if ( in_array( $call['name'], FILE_WRITERS, true ) && ! $reads && ! in_array( $call['name'], MAY_WRITE[ $file ] ?? array(), true ) ) {
			$problems[] = sprintf( '%s:%d: %s() changes files: image files go through FileStore; for a file of the plugin itself, allow it in tests/build/conventions.php', $file, $call['line'], $call['name'] );
		}
	}
}

// Images: only what is, or would be, committed. New ones count once staged.
foreach ( listed( '--cached' ) as $file ) {
	if ( preg_match( '/\.(jpe?g|png|webp|avif|heic|heif|gif|tiff?|dng)$/i', $file ) && ! str_starts_with( $file, 'tests/fixtures/' ) ) {
		$problems[] = sprintf( '%s:1: image outside tests/fixtures: remove it from the commit (a user\'s photo can hold a GPS position)', $file );
	}
}

echo $problems ? implode( "\n", $problems ) . "\n" : '';
exit( $problems ? 1 : 0 );
