<?php
/**
 * Log REST endpoints.
 *
 * @package OpenOptimizer
 */

namespace OpenOptimizer\Tests;

use OpenOptimizer\Install\Installer;
use OpenOptimizer\Log\Logger;
use OpenOptimizer\Media\FileSet;
use OpenOptimizer\Queue\JobService;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \OpenOptimizer\Rest\LogsController
 */
class LogsControllerTest extends WP_UnitTestCase {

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
		foreach ( array( 'administrator', 'author', 'subscriber' ) as $role ) {
			$this->users[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
		}
	}

	/**
	 * Dispatches a request as a user.
	 *
	 * @param string               $user   Key in $this->users.
	 * @param string               $method HTTP method.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function as( string $user, string $method, array $params = array() ): WP_REST_Response {
		wp_set_current_user( $this->users[ $user ] );
		$request = new WP_REST_Request( $method, '/open-optimizer/v1/logs' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Uploads an image and cancels a job for it as a user, which logs it.
	 *
	 * @param string $user Key in $this->users.
	 * @return int Attachment ID.
	 */
	private function logged( string $user ): int {
		wp_set_current_user( $this->users[ $user ] );
		$id = $this->upload( 'photo.jpg' );
		JobService::cancel( (int) JobService::start( $id, $this->users[ $user ] )['id'] );
		return $id;
	}

	public function test_authors_see_their_own_records_and_admins_all(): void {
		$mine   = $this->logged( 'author' );
		$theirs = $this->logged( 'administrator' );

		$this->assertSame( 403, $this->as( 'subscriber', 'GET' )->get_status() );
		$own = $this->as( 'author', 'GET' )->get_data();
		$this->assertSame( 1, $own['total'] );
		$this->assertSame( $mine, $own['rows'][0]['attachment']['id'] );

		$all = $this->as( 'administrator', 'GET' )->get_data();
		$this->assertSame( 2, $all['total'] );
		$this->assertSame( $theirs, $all['rows'][0]['attachment']['id'] );
		$this->assertSame( 1, $this->as( 'administrator', 'GET', array( 'user' => $this->users['author'] ) )->get_data()['total'] );
	}

	public function test_rename_failure_is_visible_to_admins_without_job_settings(): void {
		$id  = $this->upload( 'photo.jpg' );
		$old = '2025/01/old.jpg';
		$new = '2025/01/new.jpg';
		$this->assertTrue( Logger::log_original_rename_failure( $id, $old, $new ) );

		$this->assertSame( 0, $this->as( 'author', 'GET' )->get_data()['total'] );
		$row = $this->as( 'administrator', 'GET', array( 'attachment' => $id ) )->get_data()['rows'][0];
		$this->assertSame( 'failed', $row['outcome'] );
		$this->assertSame( 'original-failed', $row['reason'] );
		$this->assertNull( $row['settings'] );
		$this->assertSame( $old, $row['files'][0]['key'] );
		$this->assertStringContainsString( $old, $row['files'][0]['detail'] );
		$this->assertStringContainsString( $new, $row['files'][0]['detail'] );
	}

	public function test_a_record_describes_the_image_user_settings_and_files(): void {
		$id  = $this->logged( 'administrator' );
		$row = $this->as( 'administrator', 'GET', array( 'attachment' => $id ) )->get_data()['rows'][0];

		$this->assertSame( 'cancelled', $row['outcome'] );
		$this->assertTrue( $row['attachment']['exists'] );
		$this->assertSame( get_the_title( $id ), $row['attachment']['title'] );
		$this->assertNotEmpty( $row['attachment']['thumb'] );
		$this->assertSame( get_userdata( $this->users['administrator'] )->display_name, $row['user']['name'] );
		$this->assertSame( 82, $row['settings']['jpeg'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $row['createdAt'] );
		$this->assertSame( array( 'full' ), $row['files'][0]['sizeNames'] );
		$this->assertSame( 'cancelled', $row['files'][0]['status'] );
		$this->assertSame( array(), $row['settings']['versions'] );
		$this->assertEquals( (object) array(), $row['files'][0]['versions'] );

		wp_delete_attachment( $id, true );
		$gone = $this->as( 'administrator', 'GET', array( 'attachment' => $id ) )->get_data()['rows'][0]['attachment'];
		$this->assertFalse( $gone['exists'] );
		$this->assertSame( 'photo.jpg', preg_replace( '/-\d+(?=\.jpg$)/', '', $gone['file'] ), 'Named by its file.' );
	}

	public function test_a_record_lists_each_files_versions(): void {
		$id   = $this->upload( 'photo.jpg' );
		$keys = array_keys( FileSet::for_attachment( $id, false ) );
		$item = static fn( string $key, array $result ): array => array(
			'attachment_id' => $id,
			'file_key'      => $key,
			'status'        => 'done',
			'result'        => $result + array(
				'source_bytes'    => 1000,
				'optimized_bytes' => 600,
			),
		);
		Logger::log_job(
			array(
				'id'       => 1,
				'owner_id' => $this->users['administrator'],
				'options'  => array( 'targets' => array( 'webp' ) ),
			),
			array(
				$item(
					$keys[0],
					array(
						'versions' => array(
							'webp' => array(
								'status'   => 'done',
								'bytes'    => 400,
								'metadata' => array( 'unretainable' => array( 'IPTC' ) ),
							),
						),
					)
				),
				$item(
					$keys[1],
					array(
						'versions' => array(
							'webp' => array(
								'status' => 'skipped',
								'reason' => 'orientation',
								'detail' => 'EXIF orientation 6',
							),
						),
					)
				),
				$item( $keys[2], array() ),
			)
		);

		$row = $this->as( 'administrator', 'GET', array( 'attachment' => $id ) )->get_data()['rows'][0];
		$this->assertSame( array( 'webp' ), $row['settings']['versions'] );
		$this->assertSame(
			array(
				'status'       => 'done',
				'reason'       => '',
				'detail'       => '',
				'bytes'        => 400,
				'unretainable' => array( 'IPTC' ),
			),
			$row['files'][0]['versions']->webp
		);
		$this->assertSame( 'orientation', $row['files'][1]['versions']->webp['reason'] );
		$this->assertSame( 'EXIF orientation 6', $row['files'][1]['versions']->webp['detail'] );
		$this->assertEquals( (object) array(), $row['files'][2]['versions'] );
	}

	public function test_paging_and_outcome_filter(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->logged( 'administrator' );
		}
		$page = $this->as(
			'administrator',
			'GET',
			array(
				'per_page' => 2,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( 2, $page['pages'] );
		$this->assertCount( 1, $page['rows'] );
		$this->assertSame( 0, $this->as( 'administrator', 'GET', array( 'outcome' => 'failed' ) )->get_data()['total'] );
		$this->assertSame( 400, $this->as( 'administrator', 'GET', array( 'outcome' => 'bogus' ) )->get_status() );
	}

	public function test_only_managers_delete_all_records(): void {
		$this->logged( 'author' );
		$this->assertSame( 403, $this->as( 'author', 'DELETE' )->get_status() );
		$this->assertSame( 1, $this->as( 'administrator', 'DELETE' )->get_data()['deleted'] );
		$this->assertSame( 0, $this->as( 'administrator', 'GET' )->get_data()['total'] );
	}

	public function test_user_with_view_all_logs_only_can_read_logs(): void {
		$this->logged( 'author' );
		\OpenOptimizer\Settings\Settings::update(
			array(
				'capabilities' => array(
					'optimize'      => 'manage_options',
					'view_all_logs' => 'read',
				),
			)
		);
		$response = $this->as( 'subscriber', 'GET' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['total'] );
	}
}
