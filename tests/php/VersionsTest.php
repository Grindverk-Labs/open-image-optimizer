<?php
/**
 * Versions in other formats: accepting and recording them with a file's result.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\Versions;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Media\PanelStatus;
use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\JobService;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Media\Versions
 * @covers \OpenOptimizer\Queue\JobService
 * @covers \OpenOptimizer\Media\State
 */
class VersionsTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install(); // Temporary tables, dropped after each test.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
	}

	/**
	 * A re-encoded copy of a file, standing in for the browser's output.
	 *
	 * @param string   $path    Source file.
	 * @param string   $mime    Output format.
	 * @param int      $quality Quality.
	 * @param int|null $width   Resize to this width.
	 * @return string Temp path.
	 */
	private function encoded( string $path, string $mime, int $quality, ?int $width = null ): string {
		$editor = wp_get_image_editor( $path );
		$this->assertNotWPError( $editor );
		if ( $width ) {
			$editor->resize( $width, null );
		}
		$editor->set_quality( $quality );
		$saved = $editor->save( $this->temp_path( 'encoded.' . wp_get_default_extension_for_mime_type( $mime ) ), $mime );
		$this->assertIsArray( $saved );
		return $saved['path'];
	}

	/**
	 * Starts a job and leases its item for a file.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $key File key, or '' for the first.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} Item row and lease payload.
	 */
	private function lease( int $id, string $key = '' ): array {
		$job = JobService::start( $id, get_current_user_id() );
		$this->assertIsArray( $job );
		$items = $job['items'];
		$item  = '' === $key ? $items[0] : current( array_filter( $items, static fn( $i ): bool => $i['fileKey'] === $key ) );
		$lease = JobService::claim_item( (array) JobRepository::item( $item['id'] ) );
		$this->assertIsArray( $lease );
		return array( (array) JobRepository::item( $item['id'] ), $lease );
	}

	/**
	 * Records a result with a WebP version.
	 *
	 * @param array<string, mixed>      $item   Leased item.
	 * @param string|null               $file   Optimized file, or null when the worker kept the file.
	 * @param string|null               $version   Uploaded version, or null.
	 * @param array<string, mixed>|null $report The version's report.
	 * @return array<string, mixed> Item result.
	 */
	private function record( array $item, ?string $file, ?string $version, ?array $report = null ): array {
		$result = JobService::record(
			$item,
			array(
				'outcome'  => $file ? 'optimized' : 'skipped',
				'reason'   => $file ? '' : 'not-smaller',
				'versions' => array(
					'webp' => $report ?? array(
						'outcome'  => 'optimized',
						'encoding' => array(
							'mime'    => 'image/webp',
							'lossy'   => true,
							'quality' => 80,
						),
						'metadata' => array( 'unretainable' => array( 'iptc:By-line' ) ),
					),
				),
			),
			$file,
			$version ? array( 'webp' => $version ) : array()
		);
		$this->assertIsArray( $result );
		return $result;
	}

	public function test_a_version_is_written_beside_its_file_and_recorded(): void {
		$id                   = $this->upload( 'photo.jpg' );
		list( $item, $lease ) = $this->lease( $id );
		$this->assertSame( array( 'webp' ), $lease['targets'] );
		$path   = (string) FileSet::path_for( $item['file_key'] );
		$purged = array();
		add_action(
			'open_optimizer_purge_cache',
			static function ( $attachment_id, $urls ) use ( &$purged ): void {
				$purged = array_merge( $purged, $urls );
			},
			10,
			2
		);

		$version = $this->encoded( $path, 'image/webp', 20 );
		$result  = $this->record( $item, $this->encoded( $path, 'image/jpeg', 70 ), $version );

		$this->assertSame( 'done', $result['status'] );
		$this->assertSame( 'done', $result['versions']['webp']['status'] );
		$this->assertSame( array( 'iptc:By-line' ), $result['versions']['webp']['metadata']['unretainable'] );
		$this->assertSame( sha1_file( $version ), sha1_file( $path . '.webp' ) );
		$this->assertSame( 'image/webp', wp_get_image_mime( $path . '.webp' ) );

		$recorded = State::get( $id )['versions'][ $item['file_key'] ]['webp'];
		$this->assertSame( filesize( $version ), $recorded['bytes'] );
		$this->assertSame( array( true, 80 ), array( $recorded['lossy'], $recorded['quality'] ) );
		$this->assertSame( sha1_file( $path ), $recorded['source_sha1'], 'Made from the file now on disk.' );
		clearstatcache();
		$this->assertSame( filesize( $path ), $recorded['source_bytes'] );
		$this->assertSame( array( 'webp' ), array_keys( FileSet::file( $id, $item['file_key'] )['versions'] ) );
		$listed = PanelStatus::for_attachment( $id )['files'][0]['versions'];
		$this->assertSame(
			array(
				'bytes'   => filesize( $version ),
				'lossy'   => true,
				'quality' => 80,
			),
			(array) $listed->webp
		);

		// The attachment still points at the JPEG; its metadata doesn't know the version.
		$this->assertSame( $path, get_attached_file( $id ) );
		$this->assertStringNotContainsString( '.webp', (string) wp_json_encode( wp_get_attachment_metadata( $id ) ) );

		// Every file of the job, then the job finishes and purges the version's URL too.
		foreach ( JobRepository::items( $item['job_id'] ) as $other ) {
			if ( 'queued' === $other['status'] ) {
				$this->record(
					$this->leased( $other ),
					null,
					null,
					array(
						'outcome' => 'skipped',
						'reason'  => 'not-smaller',
					)
				);
			}
		}
		$this->assertContains( wp_get_attachment_url( $id ) . '.webp', $purged );
	}

	/**
	 * An item, leased if it isn't yet.
	 *
	 * @param array<string, mixed> $item Item row.
	 * @return array<string, mixed>
	 */
	private function leased( array $item ): array {
		if ( '' === $item['lease_token'] ) {
			$this->assertIsArray( JobService::claim_item( $item ) );
		}
		return (array) JobRepository::item( $item['id'] );
	}

	public function test_a_kept_file_that_changed_since_the_lease_gets_no_version(): void {
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$path         = (string) FileSet::path_for( $item['file_key'] );
		$version      = $this->encoded( $path, 'image/webp', 20 );
		// Another plugin rewrites it at the same dimensions while the browser works.
		copy( $this->encoded( $path, 'image/jpeg', 50 ), $path );
		$this->assertNotSame( $item['fingerprint'], sha1_file( $path ) );

		$result = $this->record( $item, null, $version );

		$this->assertSame( array( 'skipped', 'stale' ), array( $result['versions']['webp']['status'], $result['versions']['webp']['reason'] ) );
		$this->assertFileDoesNotExist( $path . '.webp' );
		$this->assertSame( array(), State::get( $id )['versions'] );
	}

	public function test_a_version_can_beat_a_file_that_was_kept(): void {
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$path         = (string) FileSet::path_for( $item['file_key'] );
		$before       = sha1_file( $path );

		$result = $this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );

		$this->assertSame( array( 'skipped', 'not-smaller' ), array( $result['status'], $result['reason'] ) );
		$this->assertSame( 'done', $result['versions']['webp']['status'] );
		$this->assertSame( $before, sha1_file( $path ) );
		// The size the version's saving is measured against, as for a replaced file.
		$this->assertSame( filesize( $path ), $result['source_bytes'] );
		$file = FileSet::file( $id, $item['file_key'] );
		$this->assertNull( $file['optimized'], 'The file is not recorded as optimized.' );
		$this->assertTrue( $file['eligible'] );
		$this->assertArrayHasKey( 'webp', $file['versions'] );
		$this->assertSame( $before, State::get( $id )['versions'][ $item['file_key'] ]['webp']['source_sha1'] );
	}

	/**
	 * Rejected versions: none is written, and the file's result stands.
	 */
	public function test_rejected_versions_leave_the_file_result_alone(): void {
		$id   = $this->upload( 'photo.jpg' );
		$path = (string) FileSet::path_for( FileSet::key_for( (string) get_attached_file( $id ) ) );

		$cases = array(
			'mime-mismatch'      => fn(): string => $this->encoded( $path, 'image/jpeg', 20 ),
			'dimensions-changed' => fn(): string => $this->encoded( $path, 'image/webp', 20, 800 ),
			'not-smaller'        => fn(): string => $this->encoded( $path, 'image/webp', 100 ),
		);
		foreach ( $cases as $reason => $make ) {
			list( $item ) = $this->lease( $id );
			$optimized    = $this->encoded( $path, 'image/jpeg', 30 );
			$version      = $make();
			if ( 'not-smaller' === $reason ) {
				$this->assertGreaterThan( filesize( $optimized ), filesize( $version ) );
			}

			$result = $this->record( $item, $optimized, $version );

			$this->assertSame( 'done', $result['status'], $reason );
			$this->assertSame( sha1_file( $optimized ), sha1_file( $path ), $reason );
			$this->assertSame( $reason, $result['versions']['webp']['reason'], $reason );
			$this->assertFileDoesNotExist( $path . '.webp', $reason );
			$this->assertArrayNotHasKey( $item['file_key'], State::get( $id )['versions'], $reason );
			JobService::cancel( $item['job_id'] );
		}
	}

	public function test_an_unrecorded_neighbor_survives_publication_rejection_and_optimization_without_webp(): void {
		$id   = $this->upload( 'photo.jpg' );
		$path = (string) get_attached_file( $id );
		$dest = $path . '.webp';
		file_put_contents( $dest, 'another optimizer' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test fixture.
		try {
			list( $item ) = $this->lease( $id );
			$result       = $this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );
			$this->assertSame( 'failed', $result['versions']['webp']['status'] );
			$this->assertStringEqualsFile( $dest, 'another optimizer' );
			JobService::cancel( $item['job_id'] );

			list( $item ) = $this->lease( $id );
			$this->record( $item, null, null );
			$this->assertStringEqualsFile( $dest, 'another optimizer' );
			JobService::cancel( $item['job_id'] );

			Settings::update( array( 'formats' => array( 'webp' => false ) ) );
			list( $item ) = $this->lease( $id );
			$result       = $this->record( $item, $this->encoded( $path, 'image/jpeg', 70 ), null );
			$this->assertSame( 'done', $result['status'] );
			$this->assertStringEqualsFile( $dest, 'another optimizer' );
			$this->assertSame( array(), State::get( $id )['versions'] );
		} finally {
			wp_delete_file( $dest );
		}
	}

	public function test_a_version_can_be_replaced_only_while_its_bytes_match(): void {
		$id   = $this->upload( 'photo.jpg' );
		$path = (string) get_attached_file( $id );
		$dest = $path . '.webp';
		foreach ( array( 20, 30 ) as $quality ) {
			list( $item ) = $this->lease( $id );
			$upload       = $this->encoded( $path, 'image/webp', $quality );
			$result       = $this->record( $item, null, $upload );
			$this->assertSame( 'done', $result['versions']['webp']['status'] );
			$this->assertFileEquals( $upload, $dest );
			JobService::cancel( $item['job_id'] );
		}

		$foreign = str_repeat( 'x', (int) filesize( $dest ) );
		file_put_contents( $dest, $foreign ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test fixture.
		try {
			list( $item ) = $this->lease( $id );
			$result       = $this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );
			$this->assertSame( 'failed', $result['versions']['webp']['status'] );
			$this->assertStringEqualsFile( $dest, $foreign );
			$this->assertSame( array(), State::get( $id )['versions'] );
		} finally {
			wp_delete_file( $dest );
		}
	}

	public function test_a_failed_registration_withdraws_the_old_version_and_cleans_up_the_new_bytes(): void {
		$id           = $this->upload( 'photo.jpg' );
		$path         = (string) get_attached_file( $id );
		list( $item ) = $this->lease( $id );
		$this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );
		JobService::cancel( $item['job_id'] );
		$this->assertFileExists( $path . '.webp' );

		list( $item ) = $this->lease( $id );
		$key          = $item['file_key'];
		$upload       = $this->encoded( $path, 'image/webp', 30 );
		$sha1         = sha1_file( $upload );
		$veto         = static fn( $check, $object_id, $meta, $value ) => $id === $object_id && State::META === $meta && ( $value['versions'][ $key ]['webp']['sha1'] ?? null ) === $sha1 ? false : $check;
		add_filter( 'update_post_metadata', $veto, 10, 4 );
		try {
			$result = $this->record( $item, null, $upload );
			$this->assertSame( 'version-record-failed', $result['versions']['webp']['reason'] );
			$this->assertArrayNotHasKey( $key, State::get( $id )['versions'] );
			$this->assertFileDoesNotExist( $path . '.webp' );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
		}
	}

	public function test_a_failed_first_registration_reports_bytes_that_cannot_be_cleaned_up(): void {
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$key          = $item['file_key'];
		$path         = (string) FileSet::path_for( $key );
		$dest         = $path . '.webp';
		$upload       = $this->encoded( $path, 'image/webp', 20 );
		$veto         = static fn( $check, $object_id, $meta, $value ) => $id === $object_id && State::META === $meta && isset( $value['versions'][ $key ] ) ? false : $check;
		$block        = static fn( $candidate ) => $candidate === $dest ? '' : $candidate;
		add_filter( 'update_post_metadata', $veto, 10, 4 );
		add_filter( 'wp_delete_file', $block );
		try {
			$result = $this->record( $item, null, $upload );
			$this->assertSame( 'version-delete-failed', $result['versions']['webp']['reason'] );
			$this->assertSame( $key . '.webp', $result['versions']['webp']['detail'] );
			$this->assertFileEquals( $upload, $dest );
			$this->assertArrayNotHasKey( $key, State::get( $id )['versions'] );
		} finally {
			remove_filter( 'update_post_metadata', $veto );
			remove_filter( 'wp_delete_file', $block );
			wp_delete_file( $dest );
		}
	}

	public function test_a_version_the_worker_did_not_make_removes_the_earlier_one(): void {
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$path         = (string) FileSet::path_for( $item['file_key'] );
		$this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );
		$this->assertFileExists( $path . '.webp' );
		JobService::cancel( $item['job_id'] );

		// Optimized again; this time the version wasn't smaller in the browser.
		list( $item ) = $this->lease( $id );
		$result       = $this->record(
			$item,
			$this->encoded( $path, 'image/jpeg', 30 ),
			null,
			array(
				'outcome' => 'skipped',
				'reason'  => 'not-smaller',
			)
		);

		$this->assertSame( array( 'skipped', 'not-smaller' ), array( $result['versions']['webp']['status'], $result['versions']['webp']['reason'] ) );
		$this->assertFileDoesNotExist( $path . '.webp' );
		$this->assertSame( array(), State::get( $id )['versions'] );
	}

	public function test_a_file_that_changed_loses_the_versions_this_run_did_not_make(): void {
		$id     = $this->upload( 'photo.jpg' );
		$path   = (string) get_attached_file( $id );
		$url    = wp_get_attachment_url( $id ) . '.webp';
		$purged = array();
		add_action(
			'open_optimizer_purge_cache',
			static function ( $attachment_id, $urls ) use ( &$purged ): void {
				$purged = array_merge( $purged, $urls );
			},
			10,
			2
		);
		$with_version = function () use ( $id, $path ): void {
			list( $item ) = $this->lease( $id );
			$this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );
			$this->assertFileExists( $path . '.webp' );
			JobService::cancel( $item['job_id'] );
		};

		// Versions off, the file kept as it was: its version still matches.
		$with_version();
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		list( $item ) = $this->lease( $id );
		$this->record( $item, null, null );
		$this->assertFileExists( $path . '.webp' );
		JobService::cancel( $item['job_id'] );

		// Versions off, the file replaced: the version shows the old pixels.
		list( $item ) = $this->lease( $id );
		$purged       = array();
		// Still larger than a version, so one can be made again below.
		$result = $this->record( $item, $this->encoded( $path, 'image/jpeg', 70 ), null );
		$this->assertSame( 'done', $result['status'] );
		$this->assertArrayNotHasKey( 'versions', $result );
		$this->assertFileDoesNotExist( $path . '.webp' );
		$this->assertSame( array(), State::get( $id )['versions'] );
		$this->assertContains( $url, $purged );
		JobService::cancel( $item['job_id'] );

		// Versions on, the file rewritten by someone else while the browser worked.
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$with_version();
		list( $item ) = $this->lease( $id );
		copy( $this->encoded( $path, 'image/jpeg', 50 ), $path );
		$purged = array();
		$result = $this->record( $item, $this->encoded( $path, 'image/jpeg', 30 ), $this->encoded( $path, 'image/webp', 20 ) );
		$this->assertSame( array( 'skipped', 'stale' ), array( $result['status'], $result['reason'] ) );
		$this->assertArrayNotHasKey( 'versions', $result );
		$this->assertFileDoesNotExist( $path . '.webp' );
		$this->assertSame( array(), State::get( $id )['versions'] );
		$this->assertContains( $url, $purged );
	}

	/**
	 * Optimizes an image's main file with versions off, then turns them on
	 * and starts a bulk job for it.
	 *
	 * @param array<string, mixed> $changes Other settings changed with them.
	 * @return array{0: int, 1: string, 2: array<string, mixed>} Attachment ID, main file key, the job.
	 */
	private function optimized_then_bulk( array $changes = array() ): array {
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$path         = (string) FileSet::path_for( $item['file_key'] );
		$this->assertSame( 'done', $this->record( $item, $this->encoded( $path, 'image/jpeg', 70 ), null )['status'] );
		JobService::cancel( $item['job_id'] );

		Settings::update( array( 'formats' => array( 'webp' => true ) ) + $changes );
		$job = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4242 );
		$this->assertIsArray( $job );
		return array( $id, (string) $item['file_key'], $job );
	}

	/**
	 * Leases a job's item for a file.
	 *
	 * @param array<string, mixed> $job Job, from JobService::start().
	 * @param string               $key File key.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} Item row and lease payload.
	 */
	private function lease_file( array $job, string $key ): array {
		$main  = current( array_filter( $job['items'], static fn( $i ): bool => $i['fileKey'] === $key ) );
		$lease = JobService::claim_item( (array) JobRepository::item( $main['id'] ) );
		$this->assertIsArray( $lease );
		return array( (array) JobRepository::item( $main['id'] ), $lease );
	}

	public function test_a_bulk_run_makes_only_the_versions_an_optimized_file_is_missing(): void {
		list( $id, $key, $job ) = $this->optimized_then_bulk();
		$path                   = (string) FileSet::path_for( $key );
		$optimized              = sha1_file( $path );

		// Already optimized with these settings: only its version is asked for.
		$this->assertSame( array( $key ), $job['options']['versionsOnly'] );
		$this->assertSame( JobService::settings_hash( JobService::worker_options(), 'image/jpeg' ), JobService::settings_hash( $job['options'], 'image/jpeg' ), 'Not a change of settings.' );
		list( $item, $lease ) = $this->lease_file( $job, $key );
		$this->assertTrue( $lease['versionsOnly'] );
		$this->assertSame( filesize( $path ), $lease['servedBytes'] );

		// Made from the original; the file stays as it is, even if a runner sends one.
		$version = $this->encoded( OriginalStore::path( $key ), 'image/webp', 20 );
		$result  = $this->record( $item, $this->encoded( $path, 'image/jpeg', 30 ), $version );

		$this->assertSame( array( 'skipped', 'versions-only' ), array( $result['status'], $result['reason'] ) );
		$this->assertSame( $optimized, sha1_file( $path ) );
		$this->assertSame( 'done', $result['versions']['webp']['status'] );
		$this->assertSame( sha1_file( $version ), sha1_file( $path . '.webp' ) );
		$this->assertSame( (int) State::originals( $id )[ $key ]['bytes'], $result['source_bytes'] );
		$this->assertNotContains( 'made from the optimized file: no original kept', $result['versions']['webp']['notes'] );
		$this->assertSame( $optimized, State::get( $id )['files'][ $key ]['optimized_sha1'], 'Still the file optimized before.' );

		// With its version, a later run leaves the file out.
		JobService::cancel( $job['id'] );
		$again = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4243 );
		$this->assertIsArray( $again );
		$this->assertNotContains( $key, $again['options']['versionsOnly'] ?? array() );
	}

	public function test_a_version_only_file_skipped_before_its_versions_keeps_its_reason(): void {
		list( $id, $key, $job ) = $this->optimized_then_bulk();
		list( $item )           = $this->lease_file( $job, $key );
		$result                 = JobService::record(
			$item,
			array(
				'outcome' => 'skipped',
				'reason'  => 'browser-unsupported',
				'detail'  => 'OffscreenCanvas',
			),
			null,
			array()
		);
		$this->assertIsArray( $result );
		$this->assertSame( array( 'skipped', 'browser-unsupported' ), array( $result['status'], $result['reason'] ) );
		$this->assertArrayNotHasKey( 'versions', $result, 'No version was tried, so none failed.' );
		$this->assertFileDoesNotExist( FileSet::path_for( $key ) . '.webp' );
		$this->assertSame( array(), State::get( $id )['versions'] );
	}

	public function test_bulk_does_not_make_again_a_version_that_was_not_smaller(): void {
		list( $id, $key, $job ) = $this->optimized_then_bulk();
		$path                   = (string) FileSet::path_for( $key );
		list( $item )           = $this->lease_file( $job, $key );
		$not_smaller            = array(
			'outcome'  => 'skipped',
			'reason'   => 'not-smaller',
			'encoding' => array(
				'mime'    => 'image/webp',
				'lossy'   => true,
				'quality' => 80,
			),
		);
		$result                 = $this->record( $item, null, null, $not_smaller );
		$this->assertSame( array( 'skipped', 'not-smaller' ), array( $result['versions']['webp']['status'], $result['versions']['webp']['reason'] ) );
		$declined = State::get( $id )['declined'][ $key ]['webp'];
		$this->assertSame( sha1_file( $path ), $declined['source_sha1'], 'The file as served.' );
		$this->assertSame( JobService::settings_hash( $job['options'], 'image/jpeg', 'webp' ), $declined['settings_hash'] );

		// Same file, same settings: the next run leaves it out.
		JobService::cancel( $job['id'] );
		$again = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4243 );
		$this->assertIsArray( $again );
		$this->assertNotContains( $key, $again['options']['versionsOnly'] ?? array() );

		// Made with other settings, it is tried again; a version kept then clears it.
		JobService::cancel( $again['id'] );
		State::record_declined( $id, $key, 'webp', array( 'settings_hash' => 'other' ) + $declined );
		$retry = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4244 );
		$this->assertIsArray( $retry );
		$this->assertContains( $key, $retry['options']['versionsOnly'] );
		list( $item ) = $this->lease_file( $retry, $key );
		$result       = $this->record( $item, null, $this->encoded( OriginalStore::path( $key ), 'image/webp', 20 ) );
		$this->assertSame( 'done', $result['versions']['webp']['status'] );
		$this->assertArrayNotHasKey( 'declined', array_filter( State::get( $id ) ) );
	}

	public function test_without_an_original_versions_are_made_from_the_file_and_say_so(): void {
		Settings::update( array( 'keep_originals' => false ) );
		// Settings changed since: the file isn't optimized again, but gets its version.
		$quality                = array(
			'jpeg'      => 70,
			'webp'      => 80,
			'png_lossy' => 80,
		);
		list( $id, $key, $job ) = $this->optimized_then_bulk( array( 'quality' => $quality ) );
		$path                   = (string) FileSet::path_for( $key );
		$this->assertSame( 'no-original', FileSet::file( $id, $key )['reason'] );
		$this->assertNotSame( JobService::settings_hash( $job['options'], 'image/jpeg' ), State::get( $id )['files'][ $key ]['settings_hash'] );
		$this->assertSame( array( $key ), $job['options']['versionsOnly'] );

		list( $item, $lease ) = $this->lease_file( $job, $key );
		$request              = new WP_REST_Request( 'GET', "/open-optimizer/v1/items/{$item['id']}/source" );
		$request->set_param( 'leaseToken', $lease['leaseToken'] );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status(), 'The file itself is the source.' );

		$result = $this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );
		$this->assertSame( 'done', $result['versions']['webp']['status'] );
		$this->assertContains( 'made from the optimized file: no original kept', $result['versions']['webp']['notes'] );
	}

	public function test_versions_are_ignored_when_not_requested_or_the_file_was_not_settled(): void {
		$id   = $this->upload( 'photo.jpg' );
		$path = (string) get_attached_file( $id );

		// Formats off: the job asks for none and an uploaded version is ignored.
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		list( $item, $lease ) = $this->lease( $id );
		$this->assertSame( array(), $lease['targets'] );
		$result = $this->record( $item, $this->encoded( $path, 'image/jpeg', 30 ), $this->encoded( $path, 'image/webp', 20 ) );
		$this->assertSame( 'done', $result['status'] );
		$this->assertArrayNotHasKey( 'versions', $result );
		$this->assertFileDoesNotExist( $path . '.webp' );
		JobService::cancel( $item['job_id'] );

		// Formats on, but the file failed: its version isn't considered.
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		list( $item ) = $this->lease( $id );
		$result       = $this->record( $item, $this->encoded( $path, 'image/webp', 30 ), $this->encoded( $path, 'image/webp', 20 ) );
		$this->assertSame( 'mime-mismatch', $result['reason'] );
		$this->assertArrayNotHasKey( 'versions', $result );
		$this->assertFileDoesNotExist( $path . '.webp' );
	}

	public function test_original_image_gets_no_version(): void {
		add_filter( 'big_image_size_threshold', static fn() => 1000 );
		$id       = $this->upload( 'photo.jpg' );
		$files    = FileSet::for_attachment( $id );
		$original = (string) array_key_last( $files );
		$this->assertSame( array( 'original_image' ), end( $files )['size_names'] );

		list( $item, $lease ) = $this->lease( $id, $original );
		$this->assertSame( array(), $lease['targets'] );
		$this->assertSame( array( 'webp' ), Versions::targets_for( array( 'targets' => array( 'webp' ) ), $id, (string) array_key_first( $files ) ) );

		$result = $this->record( $item, null, $this->encoded( (string) FileSet::path_for( $original ), 'image/webp', 20 ) );
		$this->assertArrayNotHasKey( 'versions', $result );
		$this->assertFileDoesNotExist( FileSet::path_for( $original ) . '.webp' );
	}

	public function test_only_jpeg_and_png_files_are_asked_for_versions(): void {
		$options = array( 'targets' => array( 'webp' ) );
		$webp    = $this->upload( 'photo.webp' );
		$key     = (string) FileSet::key_for( (string) get_attached_file( $webp ) );
		$this->assertSame( array(), Versions::targets_for( $options, $webp, $key ) );
		// By each file's own name: a JPEG upload's sizes may be written as WebP.
		$jpeg = $this->upload( 'photo.jpg' );
		$main = (string) FileSet::key_for( (string) get_attached_file( $jpeg ) );
		$this->assertSame( array( 'webp' ), Versions::targets_for( $options, $jpeg, $main ) );
		$this->assertSame( array(), Versions::targets_for( $options, $jpeg, preg_replace( '/\.jpg$/', '-300x200.webp', $main ) ) );

		// Nothing asked, so nothing reported as missing.
		list( $item, $lease ) = $this->lease( $webp );
		$this->assertSame( array(), $lease['targets'] );
		$result = $this->record(
			$item,
			null,
			null,
			array(
				'outcome' => 'skipped',
				'reason'  => 'not-smaller',
			)
		);
		$this->assertArrayNotHasKey( 'versions', $result );
	}

	public function test_accept_checks_the_file_it_was_made_from(): void {
		$id      = $this->upload( 'photo.jpg' );
		$path    = (string) get_attached_file( $id );
		$version = $this->encoded( $path, 'image/webp', 20 );

		$this->assertSame( 'missing', Versions::accept( $id, '../../wp-config.php', 'webp', $version, 'h' )['reason'] );
		$this->assertSame( 'missing', Versions::accept( $id, (string) FileSet::key_for( $path ), 'gif', $version, 'h' )['reason'] );

		// No version of a WebP file in WebP.
		$webp = $this->upload( 'photo.webp' );
		$key  = (string) FileSet::key_for( (string) get_attached_file( $webp ) );
		$this->assertSame( 'unsupported-format', Versions::accept( $webp, $key, 'webp', $version, 'h' )['reason'] );
		$this->assertSame( array(), State::get( $webp )['versions'] );
	}

	public function test_a_hash_changes_only_with_the_settings_that_change_that_output(): void {
		$outputs = array(
			'jpeg'      => array( 'image/jpeg', null ),
			'png'       => array( 'image/png', null ),
			'webp'      => array( 'image/webp', null ),
			'jpeg webp' => array( 'image/jpeg', 'webp' ),
			'png webp'  => array( 'image/png', 'webp' ),
		);
		$changed = static function ( array $from, array $to ) use ( $outputs ): array {
			return array_keys( array_filter( $outputs, static fn( $o ): bool => JobService::settings_hash( $from, ...$o ) !== JobService::settings_hash( $to, ...$o ) ) );
		};
		$this->assertSame( JobService::settings_hash( JobService::worker_options(), 'image/jpeg' ), JobService::settings_hash( JobService::worker_options(), 'image/jpeg', null, true ), 'Only a WebP can be either.' );
		$with = static fn( array $change, bool $png_lossy = false ): array => array_replace_recursive( JobService::worker_options( $png_lossy ), $change );
		$off  = $with( array() );
		$on   = $with( array(), true );

		$this->assertSame( array( 'jpeg' ), $changed( $off, $with( array( 'quality' => array( 'jpeg' => 50 ) ) ) ) );
		$this->assertSame( array( 'webp', 'jpeg webp' ), $changed( $off, $with( array( 'quality' => array( 'webp' => 50 ) ) ) ), 'A lossless PNG has a lossless version.' );
		$this->assertSame( array( 'webp', 'jpeg webp', 'png webp' ), $changed( $on, $with( array( 'quality' => array( 'webp' => 50 ) ), true ) ) );
		$this->assertSame( array(), $changed( $off, $with( array( 'quality' => array( 'png_lossy' => 50 ) ) ) ), 'Not used without lossy PNG.' );
		$this->assertSame( array( 'png' ), $changed( $on, $with( array( 'quality' => array( 'png_lossy' => 50 ) ), true ) ) );
		$this->assertSame( array( 'png', 'png webp' ), $changed( $off, $on ) );
		$this->assertSame( array(), $changed( $off, $with( array( 'limits' => array( 'maxBytes' => 1 ) ) ) ) );
		$this->assertSame( array_keys( $outputs ), $changed( $off, $with( array( 'metadata' => array( 'keepIcc' => ! $off['metadata']['keepIcc'] ) ) ) ) );
	}

	public function test_a_new_webp_quality_makes_only_the_versions_again(): void {
		list( $id, $key, $job ) = $this->optimized_then_bulk();
		$path                   = (string) FileSet::path_for( $key );
		$optimized              = sha1_file( $path );
		list( $item )           = $this->lease_file( $job, $key );
		$this->record( $item, null, $this->encoded( OriginalStore::path( $key ), 'image/webp', 20 ) );
		JobService::cancel( $job['id'] );
		$this->assertSame( JobService::settings_hash( $job['options'], 'image/jpeg', 'webp' ), State::get( $id )['versions'][ $key ]['webp']['settings_hash'] );

		Settings::update( array( 'quality' => array( 'webp' => 33 ) ) );
		$again = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4245 );
		$this->assertIsArray( $again );
		$this->assertContains( $key, $again['options']['versionsOnly'] );
		list( $item ) = $this->lease_file( $again, $key );
		$version      = $this->encoded( OriginalStore::path( $key ), 'image/webp', 10 );
		$this->record( $item, null, $version );
		$this->assertSame( $optimized, sha1_file( $path ), 'The file stays as it is.' );
		$this->assertSame( sha1_file( $version ), sha1_file( $path . '.webp' ) );

		JobService::cancel( $again['id'] );
		$last = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4246 );
		$this->assertIsArray( $last );
		$this->assertNotContains( $key, $last['options']['versionsOnly'] ?? array() );
	}

	public function test_bulk_does_not_try_again_a_file_that_was_not_smaller(): void {
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$id   = $this->upload( 'photo.jpg' );
		$user = get_current_user_id();
		$bulk = static fn( int $run ) => JobService::start( $id, $user, false, 'bulk', 'queued', $run );
		$job  = $bulk( 4242 );
		$this->assertIsArray( $job );
		$keys         = array_column( $job['items'], 'fileKey' );
		$key          = $keys[0];
		$path         = (string) FileSet::path_for( $key );
		$plain        = array(
			'outcome' => 'skipped',
			'reason'  => 'not-smaller',
		);
		list( $item ) = $this->lease_file( $job, $key );
		$this->assertSame( 'not-smaller', JobService::record( $item, $plain, null, array() )['reason'] );
		$declined = State::get( $id )['declined'][ $key ][ State::FILE ];
		$this->assertSame( sha1_file( $path ), $declined['source_sha1'] );
		JobService::cancel( $job['id'] );

		// Same file, same settings: left out of a bulk run, not of one the user starts.
		$again = $bulk( 4243 );
		$this->assertSame( array_values( array_diff( $keys, array( $key ) ) ), array_column( $again['items'], 'fileKey' ) );
		JobService::cancel( $again['id'] );
		$manual = JobService::start( $id, $user );
		$this->assertContains( $key, array_column( $manual['items'], 'fileKey' ) );
		JobService::cancel( $manual['id'] );

		// Its versions are still made once they are turned on.
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$versions = $bulk( 4244 );
		$this->assertSame( array( $key ), $versions['options']['versionsOnly'] );
		JobService::cancel( $versions['id'] );

		// Another quality may make it smaller; optimized, the entry goes.
		Settings::update( array( 'quality' => array( 'jpeg' => 50 ) ) );
		$retry = $bulk( 4245 );
		$this->assertArrayNotHasKey( 'versionsOnly', $retry['options'] );
		list( $item ) = $this->lease_file( $retry, $key );
		$this->assertSame( 'done', $this->record( $item, $this->encoded( $path, 'image/jpeg', 30 ), $this->encoded( $path, 'image/webp', 10 ) )['status'] );
		$this->assertArrayNotHasKey( State::FILE, State::get( $id )['declined'][ $key ] ?? array() );
	}

	/**
	 * Optimizes an image's main file, sets another quality, and has a bulk
	 * run offer a new result for it.
	 *
	 * @param callable $offer The original's path => path of the result.
	 * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>} Attachment ID, main file key, the result's path, its outcome.
	 */
	private function optimized_then_offered( callable $offer ): array {
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$key          = (string) $item['file_key'];
		$path         = (string) FileSet::path_for( $key );
		$this->assertSame( 'done', $this->record( $item, $this->encoded( $path, 'image/jpeg', 30 ), null )['status'] );
		JobService::cancel( $item['job_id'] );

		Settings::update( array( 'quality' => array( 'jpeg' => 90 ) ) );
		$job = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4242 );
		$this->assertIsArray( $job );
		list( $item ) = $this->lease_file( $job, $key );
		$upload       = $offer( OriginalStore::path( $key ) );
		$copy         = $upload . '.copy';
		copy( $upload, $copy );
		$result = $this->record( $item, $upload, null );
		JobService::cancel( $job['id'] );
		clearstatcache();
		return array( $id, $key, $copy, $result );
	}

	public function test_a_higher_quality_replaces_the_file_with_a_bigger_one(): void {
		$before                            = 0;
		list( $id, $key, $offer, $result ) = $this->optimized_then_offered(
			function ( string $original ) use ( &$before ): string {
				$offer  = $this->encoded( $original, 'image/jpeg', 60 );
				$before = (int) filesize( $this->encoded( $original, 'image/jpeg', 30 ) );
				return $offer;
			}
		);
		$path                              = (string) FileSet::path_for( $key );
		$this->assertSame( 'done', $result['status'] );
		$this->assertSame( sha1_file( $offer ), sha1_file( $path ) );
		$this->assertGreaterThan( $before, filesize( $path ) );
		$original = State::originals( $id )[ $key ];
		$this->assertLessThan( $original['bytes'], filesize( $path ) );
		$this->assertSame( $original['bytes'], $result['source_bytes'], 'Measured against the original.' );
		$this->assertSame( $original['sha1'], sha1_file( OriginalStore::path( $key ) ), 'Still the first original.' );
		wp_delete_file( $offer );

		// The same settings again never make it bigger.
		$manual       = JobService::start( $id, get_current_user_id() );
		list( $item ) = $this->lease_file( $manual, $key );
		$this->assertSame( 'not-smaller', $this->record( $item, $this->encoded( OriginalStore::path( $key ), 'image/jpeg', 70 ), null )['reason'] );
	}

	public function test_an_automatic_job_never_makes_an_optimized_file_bigger(): void {
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$key          = (string) $item['file_key'];
		$path         = (string) FileSet::path_for( $key );
		$this->assertSame( 'done', $this->record( $item, $this->encoded( $path, 'image/jpeg', 30 ), null )['status'] );
		JobService::cancel( $item['job_id'] );
		$optimized = sha1_file( $path );

		// As when a plugin makes an image's sizes again.
		Settings::update( array( 'quality' => array( 'jpeg' => 90 ) ) );
		$job          = JobService::start( $id, get_current_user_id(), false, 'upload' );
		list( $item ) = $this->lease_file( $job, $key );
		$this->assertSame( 'not-smaller', $this->record( $item, $this->encoded( OriginalStore::path( $key ), 'image/jpeg', 60 ), null )['reason'] );
		$this->assertSame( $optimized, sha1_file( $path ) );
		JobService::cancel( $job['id'] );

		// Not remembered: a bulk run may keep the same result.
		$bulk = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4242 );
		$this->assertContains( $key, array_column( $bulk['items'], 'fileKey' ) );
	}

	public function test_a_result_not_smaller_than_the_original_is_rejected_once(): void {
		list( $id, $key, $offer, $result ) = $this->optimized_then_offered(
			function ( string $original ): string {
				$copy = $this->encoded( $original, 'image/jpeg', 60 );
				copy( $original, $copy );
				return $copy;
			}
		);
		wp_delete_file( $offer );
		$this->assertSame( array( 'skipped', 'not-smaller' ), array( $result['status'], $result['reason'] ) );
		$this->assertSame( State::get( $id )['files'][ $key ]['optimized_sha1'], sha1_file( (string) FileSet::path_for( $key ) ), 'Stays as it was.' );

		$again = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4243 );
		$this->assertIsArray( $again );
		$this->assertNotContains( $key, array_column( $again['items'], 'fileKey' ) );
		JobService::cancel( $again['id'] );

		// Other settings are tried again.
		Settings::update( array( 'quality' => array( 'jpeg' => 50 ) ) );
		$retry = JobService::start( $id, get_current_user_id(), false, 'bulk', 'queued', 4244 );
		$this->assertContains( $key, array_column( $retry['items'], 'fileKey' ) );
	}

	public function test_a_lossless_webp_ignores_the_webp_quality(): void {
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$id   = $this->upload( 'photo.webp' );
		$user = get_current_user_id();
		$job  = JobService::start( $id, $user, false, 'bulk', 'queued', 4242 );
		$keys = array_column( $job['items'], 'fileKey' );
		foreach ( $keys as $key ) {
			list( $item ) = $this->lease_file( $job, $key );
			JobService::record(
				$item,
				array(
					'outcome'  => 'skipped',
					'reason'   => 'not-smaller',
					'encoding' => array(
						'mime'    => 'image/webp',
						'lossy'   => $key !== $keys[0],
						'quality' => $key !== $keys[0] ? 80 : null,
					),
				),
				null,
				array()
			);
		}
		Settings::update( array( 'quality' => array( 'webp' => 50 ) ) );
		$again = JobService::start( $id, $user, false, 'bulk', 'queued', 4243 );
		if ( count( $keys ) > 1 ) {
			$this->assertIsArray( $again );
			$this->assertSame( array_slice( $keys, 1 ), array_column( $again['items'], 'fileKey' ), 'Only the lossy ones.' );
		} else {
			$this->assertWPError( $again );
		}
	}

	public function test_turning_versions_on_keeps_the_settings_hash(): void {
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		$off = JobService::worker_options();
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$on = JobService::worker_options();

		$this->assertSame( array(), $off['targets'] );
		$this->assertSame( array( 'webp' ), $on['targets'] );
		$this->assertSame( JobService::settings_hash( $off, 'image/jpeg' ), JobService::settings_hash( $on, 'image/jpeg' ) );
	}

	/**
	 * Gives every file of an attachment a planted WebP version and its record.
	 *
	 * @param int $id Attachment ID.
	 * @return string[] Version paths.
	 */
	private function planted_versions( int $id ): array {
		$paths = array();
		foreach ( FileSet::for_attachment( $id, false ) as $key => $file ) {
			$path = Versions::path( $file['path'], 'webp' );
			file_put_contents( $path, str_repeat( 'w', 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test fixture.
			State::record_version(
				$id,
				(string) $key,
				'webp',
				array(
					'bytes' => 100,
					'sha1'  => sha1_file( $path ),
				)
			);
			$paths[] = $path;
		}
		return $paths;
	}

	/**
	 * Dispatches a request to the plugin's REST API as a role.
	 *
	 * @param string $role   Role.
	 * @param string $method HTTP method.
	 * @param string $route  Route after the namespace.
	 */
	private function rest( string $role, string $method, string $route ): \WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		return rest_get_server()->dispatch( new WP_REST_Request( $method, '/open-optimizer/v1' . $route ) );
	}

	public function test_a_blocked_deletion_is_reported_once_and_requires_manual_cleanup(): void {
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$key          = $item['file_key'];
		$path         = (string) FileSet::path_for( $key );
		$dest         = $path . '.webp';
		$upload       = $this->encoded( $path, 'image/webp', 20 );
		$this->record( $item, null, $upload );
		JobService::cancel( $item['job_id'] );
		$veto = static fn( $candidate ) => $candidate === $dest ? '' : $candidate;
		add_filter( 'wp_delete_file', $veto );
		try {
			$result = $this->rest( 'administrator', 'DELETE', '/versions' )->get_data();
			$this->assertSame( 0, $result['deleted'] );
			$this->assertSame( 0, $result['files'] );
			$this->assertSame( array( $key . '.webp' => 'delete-failed' ), $result['problems'] );
		} finally {
			remove_filter( 'wp_delete_file', $veto );
		}
		$again = $this->rest( 'administrator', 'DELETE', '/versions' )->get_data();
		$this->assertSame( array(), $again['problems'] );
		$this->assertFileEquals( $upload, $dest );
		list( $item ) = $this->lease( $id );
		$result       = $this->record( $item, null, $this->encoded( $path, 'image/webp', 30 ) );
		$this->assertSame( 'version-conflict', $result['versions']['webp']['reason'] );
		$this->assertFileEquals( $upload, $dest );
		JobService::cancel( $item['job_id'] );

		wp_delete_file( $dest );
		list( $item ) = $this->lease( $id );
		$result       = $this->record( $item, null, $this->encoded( $path, 'image/webp', 30 ) );
		$this->assertSame( 'done', $result['versions']['webp']['status'] );
	}

	public function test_a_blocked_cleanup_does_not_fail_a_successful_jpeg(): void {
		$id           = $this->upload( 'photo.jpg' );
		list( $item ) = $this->lease( $id );
		$path         = (string) FileSet::path_for( $item['file_key'] );
		$this->record( $item, null, $this->encoded( $path, 'image/webp', 20 ) );
		JobService::cancel( $item['job_id'] );
		Settings::update( array( 'formats' => array( 'webp' => false ) ) );
		list( $item ) = $this->lease( $id );
		$veto         = static fn( $candidate ) => $candidate === $path . '.webp' ? '' : $candidate;
		add_filter( 'wp_delete_file', $veto );
		try {
			$result = $this->record( $item, $this->encoded( $path, 'image/jpeg', 70 ), null );
			$this->assertSame( 'done', $result['status'] );
			$this->assertSame( 'version-delete-failed', $result['versions']['webp']['reason'] );
			$this->assertSame( $item['file_key'] . '.webp', $result['versions']['webp']['detail'] );
			$this->assertSame( array(), State::get( $id )['versions'] );
			$this->assertFileExists( $path . '.webp' );
		} finally {
			remove_filter( 'wp_delete_file', $veto );
			wp_delete_file( $path . '.webp' );
		}
	}

	public function test_the_settings_count_and_delete_every_version(): void {
		$first  = $this->upload( 'photo.jpg' );
		$second = $this->upload( 'graphic-alpha.png' );
		$paths  = array_merge( $this->planted_versions( $first ), $this->planted_versions( $second ) );

		$this->assertSame( 403, $this->rest( 'author', 'GET', '/versions' )->get_status() );
		$usage = $this->rest( 'administrator', 'GET', '/versions' )->get_data();
		$this->assertSame(
			array(
				'bytes'  => 100 * count( $paths ),
				'files'  => count( $paths ),
				'images' => 2,
			),
			$usage
		);

		// Not while a job could write new versions behind the deletion.
		$job = JobService::start( $first, get_current_user_id() );
		$this->assertIsArray( $job );
		$this->assertSame( 409, $this->rest( 'administrator', 'DELETE', '/versions' )->get_status() );
		$this->assertFileExists( $paths[0] );
		JobService::cancel( (int) $job['id'] );

		$this->assertSame( 403, $this->rest( 'editor', 'DELETE', '/versions' )->get_status() );
		$deleted = $this->rest( 'administrator', 'DELETE', '/versions' )->get_data();
		$this->assertSame(
			array(
				'deleted'  => 2,
				'problems' => array(),
				'bytes'    => 0,
				'files'    => 0,
				'images'   => 0,
			),
			$deleted
		);
		foreach ( $paths as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertSame( array(), State::get( $first )['versions'] );
		// The files themselves stay.
		$this->assertFileExists( (string) get_attached_file( $first ) );
	}

	public function test_no_versions_while_modern_image_formats_is_active(): void {
		$this->assertFalse( Versions::blocked() );
		$this->assertSame( array( 'webp' ), JobService::worker_options()['targets'] );

		add_filter( 'open_optimizer_versions_blocked', '__return_true' );
		$this->assertSame( array(), Versions::enabled() );
		$this->assertSame( array(), JobService::worker_options()['targets'] );
	}
}
