<?php
/**
 * Media REST endpoint tests.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Originals\OriginalStore;
use OpenOptimizer\Originals\RestoreAll;
use OpenOptimizer\Originals\StaleGuard;
use OpenOptimizer\Install\Installer;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Media\State;
use OpenOptimizer\Queue\JobRepository;
use OpenOptimizer\Queue\Lock;
use OpenOptimizer\Rest\FileResponse;
use OpenOptimizer\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test files on local disk.

/**
 * @covers \OpenOptimizer\Rest\MediaController
 * @covers \OpenOptimizer\Rest\FileResponse
 */
class MediaControllerTest extends WP_UnitTestCase {

	use UploadsFixtures {
		set_up as uploads_set_up;
	}

	/**
	 * Users by role.
	 *
	 * @var array<string, int>
	 */
	private array $users = array();

	public function set_up(): void {
		$this->uploads_set_up();
		Installer::install();
		foreach ( array( 'administrator', 'editor', 'author', 'subscriber' ) as $role ) {
			$this->users[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
		}
		$this->users['other_author'] = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	/**
	 * Dispatches a request as a user.
	 *
	 * @param string               $user   Key in $this->users.
	 * @param string               $method HTTP method.
	 * @param string               $route  Route after the namespace.
	 * @param array<string, mixed> $params Body parameters.
	 * @param array<string, mixed> $files  File parameters.
	 */
	private function as( string $user, string $method, string $route, array $params = array(), array $files = array() ): WP_REST_Response {
		wp_set_current_user( $this->users[ $user ] );
		$request = new WP_REST_Request( $method, '/open-optimizer/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_file_params( $files );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Uploads a fixture owned by a user.
	 *
	 * @param string $user Key in $this->users.
	 */
	private function upload_as( string $user ): int {
		wp_set_current_user( $this->users[ $user ] );
		$id = $this->upload( 'photo.jpg' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_author' => $this->users[ $user ],
			)
		);
		return $id;
	}

	/**
	 * A smaller JPEG with the same dimensions, as a multipart file param.
	 *
	 * @param string $path Original.
	 * @return array<string, array<string, mixed>>
	 */
	private function optimized_upload( string $path ): array {
		$editor = wp_get_image_editor( $path );
		$editor->set_quality( 30 );
		$saved = $editor->save( $this->temp_path( 'optimized.jpg' ), 'image/jpeg' );
		return array(
			'file' => array(
				'name'     => 'blob',
				'type'     => 'image/jpeg',
				'tmp_name' => $saved['path'],
				'error'    => UPLOAD_ERR_OK,
				'size'     => filesize( $saved['path'] ),
			),
		);
	}

	/**
	 * Leases one item as a user, as the runner or a preview does.
	 *
	 * @param string               $user Key in $this->users.
	 * @param array<string, mixed> $item Item from a job payload.
	 * @return array<string, mixed> The item with its lease token.
	 */
	private function leased( string $user, array $item ): array {
		$lease = $this->as( $user, 'POST', "/items/{$item['id']}/claim" );
		$this->assertSame( 200, $lease->get_status() );
		return $item + array( 'leaseToken' => $lease->get_data()['leaseToken'] );
	}

	/**
	 * Runs every item of a job to completion as a user.
	 *
	 * @param string               $user   Key in $this->users.
	 * @param array<string, mixed> $job    Job payload.
	 * @param array<string, mixed> $report Worker report for each file.
	 */
	private function run_job( string $user, array $job, array $report = array( 'outcome' => 'optimized' ) ): void {
		foreach ( $job['items'] as $item ) {
			$item   = $this->leased( $user, $item );
			$source = $this->as( $user, 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => $item['leaseToken'] ) );
			$this->assertInstanceOf( FileResponse::class, $source );
			$response = $this->as(
				$user,
				'POST',
				"/items/{$item['id']}/result",
				array(
					'leaseToken' => $item['leaseToken'],
					'report'     => wp_json_encode( $report ),
				),
				$this->optimized_upload( $source->path )
			);
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 'done', $response->get_data()['item']['status'] );
		}
	}

	public function test_permission_matrix_for_media_status(): void {
		$own = $this->upload_as( 'author' );

		$this->assertSame( 200, $this->as( 'author', 'GET', "/media/$own" )->get_status() );
		$this->assertSame( 403, $this->as( 'other_author', 'GET', "/media/$own" )->get_status() );
		$this->assertSame( 403, $this->as( 'subscriber', 'GET', "/media/$own" )->get_status() );
		$this->assertSame( 200, $this->as( 'editor', 'GET', "/media/$own" )->get_status() );
		$this->assertSame( 200, $this->as( 'administrator', 'GET', "/media/$own" )->get_status() );
		$this->assertSame( 403, $this->as( 'administrator', 'GET', '/media/' . self::factory()->post->create() )->get_status(), 'Not an attachment.' );

		$data = $this->as( 'author', 'GET', "/media/$own" )->get_data();
		$this->assertTrue( $data['supported'] );
		$this->assertSame( $data['totals']['files'], $data['totals']['eligible'] );
		$this->assertFalse( $data['canManage'] );
		$this->assertNull( $data['activeJob'] );
		$this->assertStringNotContainsString( wp_get_upload_dir()['basedir'], (string) wp_json_encode( $data ), 'No server paths.' );
	}

	public function test_a_rewrite_blocks_source_and_preview_and_skips_an_old_worker_result(): void {
		$id   = $this->upload_as( 'author' );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$item = $this->leased( 'author', $job['items'][0] );
		$key  = $item['fileKey'];
		$file = FileSet::file( $id, $key );
		$this->assertTrue( OriginalStore::keep( $id, $file ) );
		$upload  = $this->optimized_upload( $file['path'] );
		$before  = sha1_file( $file['path'] );
		$version = $file['path'] . '.webp';
		file_put_contents( $version, 'old webp' );
		State::record_version(
			$id,
			$key,
			'webp',
			array(
				'bytes' => filesize( $version ),
				'sha1'  => sha1_file( $version ),
			)
		);
		add_post_meta(
			$id,
			StaleGuard::META,
			array(
				'key'   => $key,
				'token' => 'rewrite',
			)
		);

		$source = $this->as( 'author', 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => $item['leaseToken'] ) );
		$this->assertSame( 404, $source->get_status() );
		$this->assertSame( 'stale', $source->get_data()['data']['reason'] );
		$this->assertSame(
			404,
			$this->as(
				'author',
				'GET',
				"/media/$id/file",
				array(
					'key'      => $key,
					'original' => true,
				)
			)->get_status()
		);
		$this->assertSame(
			404,
			$this->as(
				'author',
				'GET',
				"/media/$id/file",
				array(
					'key'    => $key,
					'format' => 'webp',
				)
			)->get_status()
		);

		$result = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode( array( 'outcome' => 'optimized' ) ),
			),
			$upload
		);
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'skipped', $result->get_data()['item']['status'] );
		$this->assertSame( 'stale', $result->get_data()['item']['reason'] );
		$this->assertSame( $before, sha1_file( $file['path'] ) );
		$this->assertSame( array(), StaleGuard::marked( $id ) );
	}

	public function test_a_cancelled_worker_cannot_reconcile_a_pending_rewrite(): void {
		$id   = $this->upload_as( 'author' );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$item = $this->leased( 'author', $job['items'][0] );
		$key  = $item['fileKey'];
		$this->assertTrue( OriginalStore::keep( $id, FileSet::file( $id, $key ) ) );
		add_post_meta(
			$id,
			StaleGuard::META,
			array(
				'key'   => $key,
				'token' => 'rewrite',
			)
		);
		$this->assertSame( 200, $this->as( 'author', 'POST', "/jobs/{$job['id']}/cancel" )->get_status() );

		$result = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode(
					array(
						'outcome' => 'skipped',
						'reason'  => 'stale',
					)
				),
			)
		);
		$this->assertSame( 409, $result->get_status() );
		$this->assertArrayHasKey( $key, StaleGuard::marked( $id ) );
		$this->assertFileExists( OriginalStore::path( $key ) );
	}

	public function test_full_optimize_restore_purge_cycle(): void {
		$id       = $this->upload_as( 'author' );
		$original = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$original[ $key ] = $file['fingerprint'];
		}

		$created = $this->as( 'author', 'POST', "/media/$id/jobs" );
		$this->assertSame( 201, $created->get_status() );
		$job = $created->get_data();
		$this->assertCount( count( $original ), $job['items'] );
		$this->assertSame( 82, $job['options']['quality']['jpeg'] );

		$status = $this->as( 'author', 'GET', "/media/$id" )->get_data();
		$this->assertSame( $job['id'], $status['activeJob']['id'] );
		$this->assertSame( 'queued', $status['activeJob']['status'] );
		$this->assertSame( count( $original ), $status['activeJob']['counts']['total'] );
		$this->assertArrayNotHasKey( 'leaseToken', $job['items'][0], 'Runners lease items when they claim them.' );
		$this->assertSame( array( 'waiting' ), array_values( array_unique( array_column( (array) $status['activeJob']['files'], 'status' ) ) ) );
		$this->assertCount( count( $original ), (array) $status['activeJob']['files'] );

		$this->run_job( 'author', $job );

		$status = $this->as( 'author', 'GET', "/media/$id" )->get_data();
		$this->assertNull( $status['activeJob'] );
		$this->assertSame( count( $original ), $status['totals']['optimized'] );
		$this->assertLessThan( $status['totals']['sourceBytes'], $status['totals']['optimizedBytes'] );

		// Re-optimizing reads the original, not the optimized file.
		$job    = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$first  = $this->leased( 'author', $job['items'][0] );
		$source = $this->as( 'author', 'GET', "/items/{$first['id']}/source", array( 'leaseToken' => $first['leaseToken'] ) );
		$this->assertSame( OriginalStore::path( $first['fileKey'] ), $source->path );
		$this->assertSame( 'no-store', $source->get_headers()['Cache-Control'] );
		$this->assertSame( 'image/jpeg', $source->get_headers()['Content-Type'] );
		$this->assertSame( 409, $this->as( 'author', 'POST', "/media/$id/restore" )->get_status(), 'Busy.' );
		$this->assertSame( 200, $this->as( 'author', 'POST', "/jobs/{$job['id']}/cancel" )->get_status() );

		$restored = $this->as( 'author', 'POST', "/media/$id/restore" );
		$this->assertSame( 200, $restored->get_status() );
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$this->assertSame( $original[ $key ], sha1_file( $file['path'] ), "$key is byte-identical." );
		}
		$this->assertSame( 0, $restored->get_data()['media']['totals']['optimized'] );

		$this->assertSame( 403, $this->as( 'author', 'DELETE', "/media/$id/originals" )->get_status() );
		$purged = $this->as( 'administrator', 'DELETE', "/media/$id/originals" );
		$this->assertGreaterThan( 0, $purged->get_data()['freedBytes'] );
		$this->assertSame( 0, $purged->get_data()['media']['totals']['originals'] );
		$this->assertSame( 400, $this->as( 'author', 'POST', "/media/$id/restore" )->get_status(), 'Nothing to restore.' );
	}

	public function test_an_edited_image_restores_the_files_kept_from_before_the_edit(): void {
		$id       = $this->upload_as( 'author' );
		$original = array();
		foreach ( FileSet::for_attachment( $id ) as $key => $file ) {
			$original[ $key ] = $file['fingerprint'];
		}
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );
		$edited = $this->edit_in_wordpress( $id );

		// The edit's files aren't optimized; the files before it are.
		$totals = $this->as( 'author', 'GET', "/media/$id" )->get_data()['totals'];
		$this->assertSame( 0, $totals['optimized'] );
		$this->assertSame( count( $original ), $totals['originals'] );
		$this->assertSame( count( $original ), $totals['restorable'] );

		$restored = $this->as( 'author', 'POST', "/media/$id/restore" );
		$this->assertSame( 200, $restored->get_status() );
		foreach ( $original as $key => $sha1 ) {
			$this->assertSame( $sha1, sha1_file( FileSet::path_for( $key ) ), "$key is byte-identical." );
		}
		$this->assertSame( 'edited full', file_get_contents( $edited ), 'The edited image stays.' );
		$this->assertSame( 0, $restored->get_data()['media']['totals']['restorable'] );
	}

	public function test_the_status_tells_where_each_file_is_in_the_job(): void {
		$id   = $this->upload_as( 'author' );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$keys = array_column( $job['items'], 'fileKey' );
		$this->run_job( 'author', array( 'items' => array( $job['items'][0] ) ) + $job );
		$this->leased( 'author', $job['items'][1] );

		$files = (array) $this->as( 'author', 'GET', "/media/$id" )->get_data()['activeJob']['files'];
		$this->assertSame( $keys, array_keys( $files ) );
		$this->assertSame( array( 'done', 'working', 'waiting' ), array_column( array_slice( $files, 0, 3 ), 'status' ) );
		$this->assertStringNotContainsString( 'lease', (string) wp_json_encode( $files ), 'No lease tokens.' );
	}

	public function test_preview_jobs_are_held_and_the_last_run_is_reported(): void {
		$id  = $this->upload_as( 'author' );
		$job = $this->as( 'author', 'POST', "/media/$id/jobs", array( 'preview' => true ) )->get_data();
		$this->assertSame( 'held', $job['status'] );
		$this->assertSame( 'held', $this->as( 'author', 'GET', "/media/$id" )->get_data()['activeJob']['status'] );

		$this->assertSame( 'queued', $this->as( 'author', 'POST', "/jobs/{$job['id']}/release" )->get_data()['status'] );
		$this->run_job( 'author', $job );
		$status = $this->as( 'author', 'GET', "/media/$id" )->get_data();
		$this->assertNull( $status['activeJob'] );
		$this->assertSame( array( 'done' ), array_values( array_unique( array_column( (array) $status['lastRun'], 'status' ) ) ) );
		$this->assertCount( count( $job['items'] ), (array) $status['lastRun'] );
	}

	public function test_second_user_gets_409_with_owner_name(): void {
		$id  = $this->upload_as( 'author' );
		$job = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();

		$busy = $this->as( 'editor', 'POST', "/media/$id/jobs" );
		$this->assertSame( 409, $busy->get_status() );
		$this->assertStringContainsString( get_userdata( $this->users['author'] )->display_name, $busy->get_data()['message'] );

		$status = $this->as( 'editor', 'GET', "/media/$id" )->get_data();
		$this->assertFalse( $status['activeJob']['mine'] );
		$this->assertFalse( $status['activeJob']['can']['cancel'] );
		$this->assertArrayNotHasKey( 'items', $status['activeJob'], 'No lease tokens for other users.' );

		$this->assertSame( 403, $this->as( 'editor', 'POST', "/jobs/{$job['id']}/cancel" )->get_status() );
		$first = $this->leased( 'author', $job['items'][0] );
		$this->assertSame( 403, $this->as( 'editor', 'GET', "/items/{$first['id']}/source", array( 'leaseToken' => $first['leaseToken'] ) )->get_status() );

		$this->assertTrue( $this->as( 'administrator', 'GET', "/media/$id" )->get_data()['activeJob']['can']['cancel'] );
		$this->assertSame( 200, $this->as( 'administrator', 'POST', "/jobs/{$job['id']}/cancel" )->get_status() );
		$this->assertSame( 201, $this->as( 'editor', 'POST', "/media/$id/jobs" )->get_status() );
	}

	public function test_result_requires_the_lease_token_and_valid_report(): void {
		$id   = $this->upload_as( 'author' );
		$item = $this->leased( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data()['items'][0] );

		$wrong = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => 'nope',
				'report'     => '{}',
			)
		);
		$this->assertSame( 409, $wrong->get_status() );

		$bad = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => 'not json',
			)
		);
		$this->assertSame( 400, $bad->get_status() );

		$skipped = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode(
					array(
						'outcome' => 'skipped',
						'reason'  => 'not-smaller',
					)
				),
			)
		);
		$this->assertSame( 'skipped', $skipped->get_data()['item']['status'] );
		$this->assertSame( 409, $this->as( 'author', 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => $item['leaseToken'] ) )->get_status(), 'Finished items are closed.' );
	}

	public function test_source_bytes_are_streamed(): void {
		$id   = $this->upload_as( 'author' );
		$item = $this->leased( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data()['items'][0] );

		$response = $this->as( 'author', 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => $item['leaseToken'] ) );
		ob_start();
		$served = FileResponse::serve( false, $response );
		$body   = (string) ob_get_clean();
		$this->assertTrue( $served );
		$this->assertSame( sha1_file( (string) FileSet::path_for( $item['fileKey'] ) ), sha1( $body ) );
		$this->assertFalse( FileResponse::serve( false, new WP_REST_Response() ) );
	}

	public function test_a_file_and_its_original_copy_are_served_for_comparing(): void {
		$id   = $this->upload_as( 'author' );
		$key  = array_key_first( FileSet::for_attachment( $id, false ) );
		$copy = array(
			'key'      => $key,
			'original' => true,
		);
		$this->assertSame( 404, $this->as( 'author', 'GET', "/media/$id/file", $copy )->get_status(), 'No original yet.' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );

		$current = $this->as( 'author', 'GET', "/media/$id/file", array( 'key' => $key ) );
		$this->assertInstanceOf( FileResponse::class, $current );
		$this->assertSame( FileSet::path_for( $key ), $current->path );
		$this->assertSame( 'image/jpeg', $current->get_headers()['Content-Type'] );
		$this->assertSame( 'no-store', $current->get_headers()['Cache-Control'] );
		$original = $this->as( 'author', 'GET', "/media/$id/file", $copy );
		$this->assertSame( OriginalStore::path( $key ), $original->path );

		$this->assertSame( 403, $this->as( 'other_author', 'GET', "/media/$id/file", array( 'key' => $key ) )->get_status() );
		$other = $this->upload_as( 'other_author' );
		$this->assertSame( 404, $this->as( 'author', 'GET', "/media/$id/file", array( 'key' => array_key_first( FileSet::for_attachment( $other, false ) ) ) )->get_status(), 'Only files of this attachment.' );
		$this->assertSame( 404, $this->as( 'author', 'GET', "/media/$id/file", array( 'key' => '../../wp-config.php' ) )->get_status() );
	}

	public function test_each_file_records_how_it_was_encoded(): void {
		$encoding = array(
			'mime'    => 'image/jpeg',
			'lossy'   => true,
			'quality' => 82,
		);
		$report   = static fn( $value ): array => array(
			'outcome'  => 'optimized',
			'encoding' => $value,
		);
		$id       = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data(), $report( $encoding ) );
		foreach ( $this->as( 'author', 'GET', "/media/$id" )->get_data()['files'] as $file ) {
			$this->assertSame( $encoding, $file['optimized']['encoding'], $file['key'] );
		}

		// Not recorded when it doesn't describe the file written, or isn't valid.
		$invalid = array(
			array( 'mime' => 'image/png' ) + $encoding,
			array( 'lossy' => 'yes' ) + $encoding,
			array( 'quality' => 101 ) + $encoding,
			array( 'mime' => 'image/gif' ) + $encoding,
			'lossy',
		);
		foreach ( $invalid as $n => $bad ) {
			$this->as( 'author', 'POST', "/media/$id/restore" );
			$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data(), $report( $bad ) );
			$this->assertArrayNotHasKey( 'encoding', State::get( $id )['files'][ array_key_first( State::get( $id )['files'] ) ], "Case $n." );
		}

		// Lossless: no quality.
		$this->as( 'author', 'POST', "/media/$id/restore" );
		$lossless = array(
			'lossy'   => false,
			'quality' => 82,
		) + $encoding;
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data(), $report( $lossless ) );
		$this->assertNull( State::get( $id )['files'][ array_key_first( State::get( $id )['files'] ) ]['encoding']['quality'] );
	}

	public function test_copy_usage_and_purge_all_are_admin_only(): void {
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );

		$this->assertSame( 403, $this->as( 'editor', 'GET', '/originals/usage' )->get_status() );
		$usage = $this->as( 'administrator', 'GET', '/originals/usage' )->get_data();
		$this->assertGreaterThan( 0, $usage['bytes'] );
		$this->assertSame( 'default', $usage['location'] );
		$this->assertSame( OriginalStore::display_dir(), $usage['folder'] );
		$this->assertSame( OriginalStore::site_subfolder(), $usage['subfolder'] );
		$this->assertSame( '', $usage['leftover'] );
		$this->assertArrayNotHasKey( 'exposure', $usage );

		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => '',
				'response' => array( 'code' => 403 ),
				'cookies'  => array(),
			)
		);
		$checked = $this->as( 'administrator', 'GET', '/originals/usage', array( 'check' => true ) )->get_data();
		$this->assertSame( 'protected', $checked['exposure'] );

		$this->assertSame( 403, $this->as( 'editor', 'DELETE', '/originals' )->get_status() );
		$this->assertSame( 1, $this->as( 'administrator', 'DELETE', '/originals' )->get_data()['purged'] );
		$this->assertSame( 0, OriginalStore::usage() );
	}

	public function test_source_reports_a_missing_copy(): void {
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );
		$item = $this->leased( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data()['items'][0] );
		wp_delete_file( OriginalStore::path( $item['fileKey'] ) );

		$response = $this->as( 'author', 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => $item['leaseToken'] ) );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'open_optimizer_original_missing', $response->get_data()['code'] );
	}

	public function test_an_upload_php_refused_is_skipped_as_too_large(): void {
		$id   = $this->upload_as( 'author' );
		$item = $this->leased( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data()['items'][0] );

		$response = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode( array( 'outcome' => 'optimized' ) ),
			),
			array(
				'file' => array(
					'name'     => 'blob',
					'tmp_name' => '',
					'error'    => UPLOAD_ERR_INI_SIZE,
					'size'     => 0,
				),
			)
		);
		$this->assertSame( 'skipped', $response->get_data()['item']['status'] );
		$this->assertSame( 'upload-too-large', $response->get_data()['item']['reason'] );
	}

	public function test_restore_and_purge_wait_for_the_attachment_lock(): void {
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );

		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Lock::name( $id ) ) ) );
		add_filter( 'open_optimizer_lock_timeout', '__return_zero' );
		$restore = $this->as( 'author', 'POST', "/media/$id/restore" );
		$purge   = $this->as( 'administrator', 'DELETE', "/media/$id/originals" );
		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Lock::name( $id ) ) );
		$other->close();

		$this->assertSame( 'open_optimizer_locked', $restore->get_data()['code'] );
		$this->assertSame( 'open_optimizer_locked', $purge->get_data()['code'] );
		$this->assertNotSame( array(), State::originals( $id ), 'Nothing was touched.' );
		$this->assertSame( 200, $this->as( 'author', 'POST', "/media/$id/restore" )->get_status() );
	}

	public function test_restore_holds_the_attachment_lock_while_building_the_panel(): void {
		global $wpdb;
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );

		$other          = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$expected_owner = $wpdb->get_var( 'SELECT CONNECTION_ID()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named locks are per connection, not cacheable data.
		$restored       = false;
		$panel_owner    = null;
		$on_restored    = static function ( int $restored_id ) use ( $id, &$restored ): void {
			if ( $restored_id === $id ) {
				$restored = true;
			}
		};
		$on_metadata    = static function ( $metadata, int $attachment_id ) use ( $id, $other, &$restored, &$panel_owner ) {
			if ( $attachment_id === $id && $restored && null === $panel_owner ) {
				$panel_owner = $other->get_var( $other->prepare( 'SELECT IS_USED_LOCK(%s)', Lock::name( $id ) ) );
			}
			return $metadata;
		};
		add_action( 'open_optimizer_restored', $on_restored );
		add_filter( 'wp_get_attachment_metadata', $on_metadata, 10, 2 );
		try {
			$response = $this->as( 'author', 'POST', "/media/$id/restore" );
		} finally {
			remove_action( 'open_optimizer_restored', $on_restored );
			remove_filter( 'wp_get_attachment_metadata', $on_metadata, 10 );
			$other->close();
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotNull( $panel_owner, 'The panel is read after the restore while the lock is held.' );
		$this->assertSame( $expected_owner, $panel_owner );
	}

	public function test_purge_all_waits_for_running_jobs(): void {
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );
		$job = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();

		$this->assertSame( 409, $this->as( 'administrator', 'DELETE', '/originals' )->get_status() );
		$this->as( 'author', 'POST', "/jobs/{$job['id']}/cancel" );
		$this->assertSame( 200, $this->as( 'administrator', 'DELETE', '/originals' )->get_status() );
	}

	public function test_restore_all_is_admin_only_waits_for_jobs_and_says_where_to_carry_on(): void {
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );
		$this->assertSame( 1, $this->as( 'administrator', 'GET', '/originals/usage' )->get_data()['restorable'] );
		$job = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();

		$this->assertSame( 403, $this->as( 'editor', 'POST', '/originals/restore' )->get_status() );
		$this->assertSame( 409, $this->as( 'administrator', 'POST', '/originals/restore' )->get_status() );
		$this->as( 'author', 'POST', "/jobs/{$job['id']}/cancel" );
		$batch = $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => 0 ) )->get_data();

		$this->assertSame( $id, $batch['after'] );
		$this->assertTrue( $batch['done'] );
		$this->assertSame( 1, $batch['restored'] );
		$this->assertSame( 0, $this->as( 'administrator', 'GET', '/originals/usage' )->get_data()['restorable'] );
		$this->assertNotSame( array(), State::originals( $id ), 'The originals are kept.' );
	}

	public function test_originals_stay_while_a_restore_is_running(): void {
		// A full batch, so the restore has another request to come.
		$ids = self::factory()->attachment->create_many( RestoreAll::BATCH );
		foreach ( $ids as $id ) {
			update_post_meta( $id, State::ORIGINALS_META, array() );
		}
		$batch = $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => 0 ) )->get_data();
		$this->assertFalse( $batch['done'] );

		$refused = $this->as( 'administrator', 'DELETE', '/originals' );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'open_optimizer_restoring', $refused->get_data()['code'] );
		$this->assertNotSame( '', get_post_meta( $ids[0], State::ORIGINALS_META, true ), 'Nothing was deleted.' );

		// The last batch ends it.
		$batch = $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => $batch['after'] ) )->get_data();
		$this->assertTrue( $batch['done'] );
		$this->assertSame( 200, $this->as( 'administrator', 'DELETE', '/originals' )->get_status() );
	}

	public function test_a_restore_stopped_by_a_job_still_holds_the_originals(): void {
		foreach ( self::factory()->attachment->create_many( RestoreAll::BATCH ) as $attachment ) {
			update_post_meta( $attachment, State::ORIGINALS_META, array() );
		}
		$batch  = $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => 0 ) )->get_data();
		$id     = $this->upload_as( 'author' );
		$job_id = JobRepository::create( 'manual', $this->users['author'], array(), $id, FileSet::for_attachment( $id ) );
		$this->assertGreaterThan( 0, $job_id );
		$this->assertSame( 409, $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => $batch['after'] ) )->get_status() );
		$this->as( 'author', 'POST', "/jobs/$job_id/cancel" );

		// The images it didn't reach can still be put back by starting again.
		$this->assertSame( 'open_optimizer_restoring', $this->as( 'administrator', 'DELETE', '/originals' )->get_data()['code'] ?? '' );
	}

	public function test_per_image_purge_and_new_jobs_are_blocked_while_restore_is_running(): void {
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );
		$originals_before = State::originals( $id );
		$this->assertNotSame( array(), $originals_before );

		// A full batch so the first restore request leaves RestoreAll::RUNNING active.
		foreach ( self::factory()->attachment->create_many( RestoreAll::BATCH ) as $attachment ) {
			update_post_meta( $attachment, State::ORIGINALS_META, array() );
		}
		$batch = $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => 0 ) )->get_data();
		$this->assertFalse( $batch['done'] );

		$purge_refused = $this->as( 'administrator', 'DELETE', "/media/$id/originals" );
		$this->assertSame( 409, $purge_refused->get_status() );
		$this->assertSame( 'open_optimizer_restoring', $purge_refused->get_data()['code'] );
		$this->assertSame( $originals_before, State::originals( $id ), 'Per-image originals stay intact.' );

		$job_refused = $this->as( 'author', 'POST', "/media/$id/jobs" );
		$this->assertSame( 409, $job_refused->get_status() );
		$this->assertSame( 'open_optimizer_restoring', $job_refused->get_data()['code'] );
		$this->assertNull( JobRepository::active_job_for( $id ), 'No job was created during restore.' );

		// Finish remaining batches so RestoreAll::RUNNING is cleared.
		while ( ! $batch['done'] ) {
			$batch = $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => $batch['after'] ) )->get_data();
		}

		$started = $this->as( 'author', 'POST', "/media/$id/jobs" );
		$this->assertSame( 201, $started->get_status() );
		$this->as( 'author', 'POST', "/jobs/{$started->get_data()['id']}/cancel" );

		// A restore activating right as purge acquires the restore gate still blocks deletion.
		$gate_once = false;
		$on_gate   = static function ( string $query ) use ( &$gate_once ): string {
			if ( ! $gate_once && false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, 'restore-gate' ) ) {
				$gate_once = true;
				set_transient( RestoreAll::RUNNING, 1, MINUTE_IN_SECONDS );
			}
			return $query;
		};
		add_filter( 'query', $on_gate );
		try {
			$gate_refused = $this->as( 'administrator', 'DELETE', "/media/$id/originals" );
		} finally {
			remove_filter( 'query', $on_gate );
			delete_transient( RestoreAll::RUNNING );
		}
		$this->assertSame( 409, $gate_refused->get_status() );
		$this->assertSame( 'open_optimizer_restoring', $gate_refused->get_data()['code'] );
		$this->assertSame( $originals_before, State::originals( $id ), 'Gate race leaves originals intact.' );

		$this->assertSame( 200, $this->as( 'administrator', 'DELETE', "/media/$id/originals" )->get_status() );
	}

	public function test_an_abandoned_restore_stops_holding_the_originals(): void {
		foreach ( self::factory()->attachment->create_many( RestoreAll::BATCH ) as $id ) {
			update_post_meta( $id, State::ORIGINALS_META, array() );
		}
		$this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => 0 ) );
		$this->assertSame( 409, $this->as( 'administrator', 'DELETE', '/originals' )->get_status() );
		$this->assertLessThanOrEqual( time() + 2 * MINUTE_IN_SECONDS, (int) get_option( '_transient_timeout_' . RestoreAll::RUNNING ) );

		// Its time is up.
		update_option( '_transient_timeout_' . RestoreAll::RUNNING, time() - 1 );
		$this->assertSame( 200, $this->as( 'administrator', 'DELETE', '/originals' )->get_status() );
	}

	public function test_restore_all_checks_active_jobs_under_the_restore_gate(): void {
		$id     = $this->upload_as( 'author' );
		$once   = false;
		$job_id = 0;
		$author = $this->users['author'];
		$files  = FileSet::for_attachment( $id );
		// Simulate a job landing just before restore_all() enters the restore gate.
		$on_gate = static function ( string $query ) use ( &$once, &$job_id, $author, $id, $files ): string {
			if ( ! $once && false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, 'restore-gate' ) ) {
				$once   = true;
				$job_id = JobRepository::create( 'manual', $author, array(), $id, $files );
			}
			return $query;
		};
		add_filter( 'query', $on_gate );
		try {
			$refused = $this->as( 'administrator', 'POST', '/originals/restore', array( 'after' => 0 ) );
		} finally {
			remove_filter( 'query', $on_gate );
		}
		$this->assertGreaterThan( 0, $job_id );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'open_optimizer_busy', $refused->get_data()['code'] );
		$this->assertFalse( get_transient( RestoreAll::RUNNING ), 'Failed restore start must not set the running marker.' );
	}

	public function test_a_file_without_its_copy_is_not_optimized_again(): void {
		$id = $this->upload_as( 'author' );
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$item = $this->leased( 'author', $job['items'][0] );
		$path = (string) FileSet::path_for( $item['fileKey'] );
		$opt  = $this->optimized_upload( $path );
		// Originals disappear mid-job (e.g. removed outside the plugin).
		delete_post_meta( $id, \OpenOptimizer\Media\State::ORIGINALS_META );

		$source = $this->as( 'author', 'GET', "/items/{$item['id']}/source", array( 'leaseToken' => $item['leaseToken'] ) );
		$this->assertSame( 'open_optimizer_ineligible', $source->get_data()['code'] );
		$this->assertSame( 'no-original', $source->get_data()['data']['reason'] );

		$sha1   = sha1_file( $path );
		$result = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode( array( 'outcome' => 'optimized' ) ),
			),
			$opt
		);
		$this->assertSame( 'no-original', $result->get_data()['item']['reason'] );
		$this->assertSame( $sha1, sha1_file( $path ) );
	}

	public function test_a_webp_version_is_posted_with_the_result_and_listed(): void {
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$id   = $this->upload_as( 'author' );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$item = $this->leased( 'author', $job['items'][0] );
		$path = (string) get_attached_file( $id );

		// A JPEG a little smaller than the upload, and a WebP version smaller than that.
		$editor = wp_get_image_editor( $path );
		$editor->set_quality( 70 );
		$file    = $editor->save( $this->temp_path( 'optimized.jpg' ), 'image/jpeg' );
		$version = $editor->save( $this->temp_path( 'version.webp' ), 'image/webp' );
		$this->assertLessThan( filesize( $file['path'] ), filesize( $version['path'] ) );
		$files    = array(
			'file' => array(
				'name'     => 'blob',
				'type'     => 'image/jpeg',
				'tmp_name' => $file['path'],
				'error'    => UPLOAD_ERR_OK,
				'size'     => filesize( $file['path'] ),
			),
			'webp' => array(
				'name'     => 'version.webp',
				'type'     => 'image/webp',
				'tmp_name' => $version['path'],
				'error'    => UPLOAD_ERR_OK,
				'size'     => filesize( $version['path'] ),
			),
		);
		$response = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode(
					array(
						'outcome'  => 'optimized',
						'versions' => array( 'webp' => array( 'outcome' => 'optimized' ) ),
					)
				),
			),
			$files
		);

		$this->assertSame( 200, $response->get_status() );
		$result = $response->get_data()['item'];
		$this->assertSame( 'done', $result['status'] );
		$this->assertSame( 'done', $result['versions']['webp']['status'] );
		$this->assertFileExists( $path . '.webp' );

		$status = $this->as( 'author', 'GET', "/media/$id" )->get_data();
		$listed = $status['files'];
		$this->assertSame( filesize( $version['path'] ), $listed[0]['versions']->webp['bytes'] );
		$this->assertEquals( (object) array(), $listed[1]['versions'] );
		// Served for comparing, as the file's record lists it; none for a file without one.
		$webp   = array(
			'key'    => $listed[0]['key'],
			'format' => 'webp',
		);
		$served = $this->as( 'author', 'GET', "/media/$id/file", $webp );
		$this->assertInstanceOf( FileResponse::class, $served );
		$this->assertSame( $path . '.webp', $served->path );
		$this->assertSame( 'image/webp', $served->get_headers()['Content-Type'] );
		$this->assertSame( 404, $this->as( 'author', 'GET', "/media/$id/file", array( 'format' => 'webp' ) + array( 'key' => $listed[1]['key'] ) )->get_status() );
		$this->assertSame( 400, $this->as( 'author', 'GET', "/media/$id/file", array( 'format' => 'avif' ) + $webp )->get_status(), 'Only the formats versions are made in.' );
		$this->assertSame( 403, $this->as( 'other_author', 'GET', "/media/$id/file", $webp )->get_status() );
		// The version's outcome in the job, and after it, for the panel.
		$done = array(
			'webp' => array(
				'status' => 'done',
				'reason' => '',
			),
		);
		$this->assertSame( $done, $status['activeJob']['files']->{$item['fileKey']}['versions'] );
		$this->assertArrayNotHasKey( 'versions', $status['activeJob']['files']->{$listed[1]['key']} );
		$this->as( 'author', 'POST', "/jobs/{$job['id']}/cancel" );
		$last = (array) $this->as( 'author', 'GET', "/media/$id" )->get_data()['lastRun'];
		$this->assertSame( $done, $last[ $item['fileKey'] ]['versions'] );
	}

	public function test_the_panel_hears_why_a_file_got_no_copy(): void {
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$id   = $this->upload_as( 'author' );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$item = $this->leased( 'author', $job['items'][0] );
		$this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode(
					array(
						'outcome'  => 'skipped',
						'reason'   => 'not-smaller',
						'versions' => array(
							'webp' => array(
								'outcome' => 'skipped',
								'reason'  => 'gain-map',
							),
						),
					)
				),
			)
		);
		$this->as( 'author', 'POST', "/jobs/{$job['id']}/cancel" );

		$last = (array) $this->as( 'author', 'GET', "/media/$id" )->get_data()['lastRun'];
		$this->assertSame(
			array(
				'webp' => array(
					'status' => 'skipped',
					'reason' => 'gain-map',
				),
			),
			$last[ $item['fileKey'] ]['versions']
		);
		$this->assertFileDoesNotExist( get_attached_file( $id ) . '.webp' );
	}

	public function test_unowned_jobs_cannot_be_cancelled_without_authentication(): void {
		$id     = $this->upload_as( 'author' );
		$job_id = JobRepository::create( 'upload', 0, array(), $id, FileSet::for_attachment( $id ) );
		$this->assertGreaterThan( 0, $job_id );

		wp_set_current_user( 0 );
		$anon = rest_get_server()->dispatch( new WP_REST_Request( 'POST', "/open-optimizer/v1/jobs/$job_id/cancel" ) );
		$this->assertSame( 401, $anon->get_status() );
		$this->assertSame( 'queued', JobRepository::job( $job_id )['status'] );

		$this->assertSame( 403, $this->as( 'author', 'POST', "/jobs/$job_id/cancel" )->get_status() );
		$this->assertSame( 200, $this->as( 'administrator', 'POST', "/jobs/$job_id/cancel" )->get_status() );
	}

	public function test_revoked_optimize_capability_cannot_cancel_previous_job(): void {
		$id  = $this->upload_as( 'author' );
		$job = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();

		$user = get_userdata( $this->users['author'] );
		$user->set_role( 'subscriber' );
		wp_set_current_user( 0 );

		$this->assertSame( 403, $this->as( 'author', 'POST', "/jobs/{$job['id']}/cancel" )->get_status() );
		$this->assertSame( 'queued', JobRepository::job( (int) $job['id'] )['status'] );
	}

	public function test_purge_media_originals_requires_attachment_and_edit_post(): void {
		$post_id = self::factory()->post->create();
		$this->assertSame( 403, $this->as( 'administrator', 'DELETE', "/media/$post_id/originals" )->get_status(), 'Non-attachments are refused.' );

		$own = $this->upload_as( 'author' );
		// Delegate MANAGE to authors (who cannot edit_post on another author's media).
		Settings::update( array( 'capabilities' => array( 'manage' => 'upload_files' ) ) );
		$this->assertSame( 403, $this->as( 'other_author', 'DELETE', "/media/$own/originals" )->get_status() );
		$this->assertSame( 200, $this->as( 'author', 'DELETE', "/media/$own/originals" )->get_status() );
	}

	public function test_a_version_that_is_a_symlink_or_not_an_image_is_refused(): void {
		$id   = $this->upload_as( 'author' );
		$file = $this->first_file( $id );
		$key  = (string) $file['key'];

		// A symlinked version pointing outside uploads.
		$outside = $this->temp_path( 'secret.txt' );
		file_put_contents( $outside, 'secret' );
		$version_link = $file['path'] . '.webp';
		State::record_version(
			$id,
			$key,
			'webp',
			array(
				'bytes' => 6,
				'sha1'  => sha1_file( $outside ),
			)
		);
		$this->assertTrue( symlink( $outside, $version_link ) );
		try {
			$this->assertSame(
				404,
				$this->as(
					'author',
					'GET',
					"/media/$id/file",
					array(
						'key'    => $key,
						'format' => 'webp',
					)
				)->get_status()
			);
		} finally {
			if ( is_link( $version_link ) ) {
				unlink( $version_link );
			}
		}

		// A version inside uploads that isn't an image (no empty Content-Type).
		file_put_contents( $version_link, '<html>not an image</html>' );
		try {
			$this->assertSame(
				404,
				$this->as(
					'author',
					'GET',
					"/media/$id/file",
					array(
						'key'    => $key,
						'format' => 'webp',
					)
				)->get_status()
			);
		} finally {
			wp_delete_file( $version_link );
		}
	}

	public function test_an_original_that_is_a_symlink_or_not_an_image_is_refused(): void {
		$id      = $this->upload_as( 'author' );
		$key     = (string) $this->first_file( $id )['key'];
		$outside = $this->temp_path( 'secret.txt' );
		file_put_contents( $outside, 'secret' );

		// A symlinked original, by both get_file(original=1) and get_source().
		$this->run_job( 'author', $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data() );
		$orig = OriginalStore::path( $key );
		wp_delete_file( $orig );
		$this->assertTrue( symlink( $outside, $orig ) );
		try {
			$this->assertSame(
				404,
				$this->as(
					'author',
					'GET',
					"/media/$id/file",
					array(
						'key'      => $key,
						'original' => true,
					)
				)->get_status()
			);
			$job   = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
			$first = $this->leased( 'author', $job['items'][0] );
			$this->assertSame( 404, $this->as( 'author', 'GET', "/items/{$first['id']}/source", array( 'leaseToken' => $first['leaseToken'] ) )->get_status() );
		} finally {
			if ( is_link( $orig ) ) {
				unlink( $orig );
			}
		}

		// An original that isn't an image, by get_source().
		file_put_contents( $orig, '<html>not an image</html>' );
		try {
			$this->assertSame( 404, $this->as( 'author', 'GET', "/items/{$first['id']}/source", array( 'leaseToken' => $first['leaseToken'] ) )->get_status() );
		} finally {
			wp_delete_file( $orig );
		}
	}

	public function test_result_refuses_an_oversized_report(): void {
		$id   = $this->upload_as( 'author' );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$item = $this->leased( 'author', $job['items'][0] );

		$huge = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode(
					array(
						'outcome' => 'skipped',
						'detail'  => str_repeat( 'a', 70000 ),
					)
				),
			)
		);
		$this->assertSame( 400, $huge->get_status() );
	}

	public function test_result_bounds_report_lists_and_records_version_size_errors(): void {
		Settings::update( array( 'formats' => array( 'webp' => true ) ) );
		$id   = $this->upload_as( 'author' );
		$job  = $this->as( 'author', 'POST', "/media/$id/jobs" )->get_data();
		$item = $this->leased( 'author', $job['items'][0] );

		// Detail and lists are bounded; a nested `file[]` entry is ignored.
		$long_notes = array_fill( 0, 150, str_repeat( 'n', 150 ) );
		$response   = $this->as(
			'author',
			'POST',
			"/items/{$item['id']}/result",
			array(
				'leaseToken' => $item['leaseToken'],
				'report'     => wp_json_encode(
					array(
						'outcome'  => 'skipped',
						'reason'   => 'not-smaller',
						'detail'   => str_repeat( 'd', 800 ),
						'notes'    => $long_notes,
						'versions' => array(
							'webp' => array( 'outcome' => 'optimized' ),
						),
					)
				),
			),
			array(
				'file' => array(
					'name'     => array( 'nested' ),
					'tmp_name' => array( '/tmp/nope' ),
					'error'    => array( UPLOAD_ERR_OK ),
				),
				'webp' => array(
					'name'     => 'version.webp',
					'tmp_name' => '',
					'error'    => UPLOAD_ERR_INI_SIZE,
					'size'     => 0,
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$recorded = $response->get_data()['item'];
		$this->assertSame( 500, strlen( $recorded['detail'] ) );
		$this->assertCount( 100, $recorded['notes'] );
		$this->assertSame( 100, strlen( $recorded['notes'][0] ) );
		$this->assertSame( 'skipped', $recorded['versions']['webp']['status'] );
		$this->assertSame( 'upload-too-large', $recorded['versions']['webp']['reason'] );
	}
}
