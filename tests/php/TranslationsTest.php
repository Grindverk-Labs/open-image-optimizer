<?php
/**
 * Translations load for the plugin's PHP strings and for every script.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Admin\Assets;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test translation files on local disk.

/**
 * @covers \OpenOptimizer\Admin\Assets
 */
class TranslationsTest extends WP_UnitTestCase {

	private const LOCALE = 'xx_XX';

	/**
	 * Translation files a test wrote.
	 *
	 * @var string[]
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'determine_locale', static fn() => self::LOCALE );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
			if ( 0 === strpos( $file, get_temp_dir() ) ) {
				rmdir( dirname( $file ) );
			}
		}
		unload_textdomain( 'open-image-optimizer' );
		parent::tear_down();
	}

	/**
	 * Writes a translation file and remembers it for clean-up.
	 *
	 * @param string $path     Path.
	 * @param string $contents Contents.
	 */
	private function write( string $path, string $contents ): void {
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $contents );
		$this->files[] = $path;
	}

	public function test_php_strings_use_the_plugin_text_domain(): void {
		$dir = get_temp_dir() . 'oo-l10n-' . wp_generate_password( 6, false );
		$this->write(
			"$dir/open-image-optimizer-" . self::LOCALE . '.l10n.php',
			'<?php return ' . var_export( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a fixture.
				array(
					'domain'   => 'open-image-optimizer',
					'messages' => array( 'Image Optimizer' => 'Bildoptimierer' ),
				),
				true
			) . ';'
		);
		load_textdomain( 'open-image-optimizer', "$dir/open-image-optimizer-" . self::LOCALE . '.mo', self::LOCALE );

		$this->assertSame( 'Bildoptimierer', __( 'Image Optimizer', 'open-image-optimizer' ) );
	}

	/**
	 * Every script the plugin enqueues.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function scripts(): array {
		$names = array( 'bulk', 'logs', 'media', 'queue', 'runner', 'setup' );
		return array_combine( $names, array_map( static fn( $name ) => array( $name ), $names ) );
	}

	/**
	 * @dataProvider scripts
	 *
	 * @param string $name Entry name.
	 */
	public function test_each_script_finds_its_translations_in_the_languages_folder( string $name ): void {
		// WordPress finds the file from the script's URL, which only a plugin
		// inside the plugins folder has (not a git worktree elsewhere).
		if ( ! str_starts_with( (string) realpath( OPEN_OPTIMIZER_DIR ), (string) realpath( WP_PLUGIN_DIR ) ) ) {
			$this->markTestSkipped( 'Needs the plugin inside the plugins folder.' );
		}
		$handle = Assets::enqueue( $name );
		// The file name WordPress.org's language packs use: the script's path
		// relative to the plugin, hashed.
		$json = OPEN_OPTIMIZER_DIR . 'languages/open-image-optimizer-' . self::LOCALE . '-' . md5( "build/{$name}.js" ) . '.json';
		$this->write( $json, '{"locale_data":{"messages":{"":{"domain":"messages"},"Retry":["Erneut"]}}}' );

		// What WordPress uses when it prints the script.
		$script = wp_scripts()->registered[ $handle ];
		$this->assertSame( 'open-image-optimizer', $script->textdomain );
		$loaded = load_script_textdomain( $handle, $script->textdomain, $script->translations_path );

		$this->assertIsString( $loaded );
		$this->assertStringContainsString( 'Erneut', $loaded );
	}
}
