<?php
/**
 * Uploads through WordPress's client-side media processing.
 *
 * Since WordPress 7.1 the block editor (on a secure connection) creates the
 * image sizes in the browser. The upload then takes several requests:
 *
 *   1. POST /wp/v2/media with generate_sub_sizes=false stores the uploaded
 *      file only. `wp_generate_attachment_metadata` runs with no sizes;
 *      SPIO's upload hooks skip the image.
 *   2. POST /wp/v2/media/<id>/sideload, once per file: the sizes and, for a
 *      big image, the `-scaled` file. The files are on disk, WordPress does
 *      not list them yet. The `-scaled` file becomes the attached file.
 *   3. POST /wp/v2/media/<id>/finalize writes the size list and
 *      `original_image`. `wp_generate_attachment_metadata` runs again, BEFORE
 *      the new metadata is saved. SPIO's upload hooks queue the image here.
 *
 * The tests replay these requests against the real REST routes; the files of
 * the "browser" are made with the WordPress image editor. A test is one PHP
 * process, so every simulated request starts with newRequest().
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\AdminController;
use ShortPixel\Controller\QueueController;
use ShortPixel\Model\Converter\Converter;
use ShortPixel\Model\Image\MediaLibraryModel;

class ClientSideUploadTest extends SPIO_IntegrationTestCase {

	/** @var string[] Hooks this test added and has to remove again. */
	private $addedHooks = array();

	/** @var string Directory with the files the "browser" sends. */
	private $clientDir = '';

	/** @var string File base of the upload, without extension. */
	private $base = '';

	public function set_up() {
		parent::set_up();

		add_filter( 'wp_client_side_media_processing_enabled', '__return_true' );
		$GLOBALS['wp_rest_server'] = null; // The routes are registered with the filter above in place.

		if ( ! isset( rest_get_server()->get_routes()['/wp/v2/media/(?P<id>[\d]+)/finalize'] ) ) {
			$this->markTestSkipped( 'This WordPress version has no client-side media processing (added in 7.1).' );
		}

		$settings                    = \wpSPIO()->settings();
		$settings->backupImages      = 1;
		$settings->processThumbnails = 1;
		$settings->optimizeUnlisted  = 1;
		$settings->png2jpg           = 0;

		// Automatic optimization on upload.
		\wpSPIO()->env()->is_autoprocess = true;
		$admin                           = AdminController::getInstance();
		if ( false === has_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ) ) ) {
			add_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5, 2 );
			$this->addedHooks[] = 'metadata';
		}
		if ( false === has_action( 'add_attachment', array( $admin, 'addAttachmentHook' ) ) ) {
			add_action( 'add_attachment', array( $admin, 'addAttachmentHook' ) );
			$this->addedHooks[] = 'attachment';
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$admin = AdminController::getInstance();
		if ( in_array( 'metadata', $this->addedHooks, true ) ) {
			remove_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5 );
		}
		if ( in_array( 'attachment', $this->addedHooks, true ) ) {
			remove_action( 'add_attachment', array( $admin, 'addAttachmentHook' ) );
		}
		$this->addedHooks = array();

		\wpSPIO()->env()->is_autoprocess = false;
		remove_filter( 'wp_client_side_media_processing_enabled', '__return_true' );
		$GLOBALS['wp_rest_server'] = null;

		if ( '' !== $this->clientDir && is_dir( $this->clientDir ) ) {
			array_map( 'unlink', glob( $this->clientDir . '*' ) );
			rmdir( $this->clientDir );
		}
		$this->clientDir = '';

		parent::tear_down();
	}

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	/** Start of a new request: no cached image, no upload remembered, the unlisted scan runs again. */
	private function newRequest(): void {
		\wpSPIO()->filesystem()->flushImageCache();

		foreach ( array( array( MediaLibraryModel::class, 'unlistedChecked' ), array( AdminController::class, 'recentUploads' ) ) as $static ) {
			$property = new ReflectionProperty( $static[0], $static[1] );
			$property->setAccessible( true );
			$property->setValue( null, array() );
		}
	}

	/** One REST request of the upload, as its own simulated request. */
	private function restRequest( string $route, array $params, string $file = '' ) {
		$this->newRequest();

		$request = new WP_REST_Request( 'POST', $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		if ( '' !== $file ) {
			$request->set_header( 'Content-Type', 'image/png' );
			$request->set_header( 'Content-Disposition', 'attachment; filename=' . basename( $file ) );
			$request->set_body( file_get_contents( $file ) );
		}

		$response = rest_get_server()->dispatch( $request );
		$this->assertLessThan( 300, $response->get_status(), $route . ' failed: ' . wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * Request 1: upload a 2700x2700 PNG without sizes. It is over the big
	 * image limit, so the browser will send a `-scaled` file for it.
	 */
	private function uploadWithoutSizes(): int {
		$this->base      = 'client-upload-' . strtolower( wp_generate_password( 8, false ) );
		$this->clientDir = get_temp_dir() . $this->base . '/';
		mkdir( $this->clientDir );

		$source = $this->clientDir . $this->base . '.png';
		$image  = imagecreatetruecolor( 2700, 2700 );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 235, 235, 225 ) );
		imagefilledrectangle( $image, 300, 300, 2400, 2400, imagecolorallocate( $image, 200, 40, 40 ) );
		imagefilledellipse( $image, 1350, 1350, 900, 900, imagecolorallocate( $image, 20, 90, 200 ) );
		imagepng( $image, $source );

		$data = $this->restRequest( '/wp/v2/media', array( 'generate_sub_sizes' => false, 'convert_format' => false ), $source );
		$id   = (int) $data['id'];

		$this->uploadedAttachments[] = $id;

		$meta = wp_get_attachment_metadata( $id );
		$this->assertTrue( empty( $meta['sizes'] ), 'Sentinel: the upload request created no sizes.' );

		return $id;
	}

	/**
	 * Requests 2..n: send the sizes, as the browser creates them.
	 *
	 * @return array[] The answers of the sideload route, which the finalize request sends back.
	 */
	private function sideloadSizes( int $id ): array {
		$source = $this->clientDir . $this->base . '.png';
		$groups = array(); // Sizes with the same dimensions share one file.

		foreach ( wp_get_registered_image_subsizes() as $name => $size ) {
			$editor = wp_get_image_editor( $source );
			if ( is_wp_error( $editor->resize( $size['width'], $size['height'], $size['crop'] ) ) ) {
				continue;
			}
			$saved                      = $editor->save( $editor->generate_filename( null, $this->clientDir ) );
			$groups[ $saved['path'] ][] = $name;
		}

		$answers = array();
		foreach ( $groups as $path => $names ) {
			$answers[] = $this->restRequest(
				"/wp/v2/media/$id/sideload",
				array( 'image_size' => 1 === count( $names ) ? $names[0] : $names, 'convert_format' => false ),
				$path
			);
		}

		$this->assertFileExists( dirname( get_attached_file( $id ) ) . '/' . $this->base . '-150x150.png', 'Sentinel: the size files are in the uploads folder.' );
		$meta = wp_get_attachment_metadata( $id );
		$this->assertTrue( empty( $meta['sizes'] ), 'Sentinel: WordPress does not list the sideloaded sizes yet.' );

		return $answers;
	}

	/** Sideload the `-scaled` file; it becomes the attached file. */
	private function sideloadScaled( int $id ): array {
		$editor = wp_get_image_editor( $this->clientDir . $this->base . '.png' );
		$editor->resize( 2560, 2560 );
		$saved = $editor->save( $this->clientDir . $this->base . '-scaled.png' );

		$answer = $this->restRequest( "/wp/v2/media/$id/sideload", array( 'image_size' => 'scaled', 'convert_format' => false ), $saved['path'] );

		$this->assertSame( $this->base . '-scaled.png', basename( get_attached_file( $id ) ), 'Sentinel: the scaled file is the attached file now.' );

		return $answer;
	}

	/** Last request: WordPress writes the size list. */
	private function finalizeUpload( int $id, array $subSizes ): void {
		$this->restRequest( "/wp/v2/media/$id/finalize", array( 'sub_sizes' => $subSizes ) );

		$meta = wp_get_attachment_metadata( $id );
		$this->assertArrayHasKey( 'medium', $meta['sizes'], 'Sentinel: after finalize WordPress lists the sizes.' );
		$this->assertSame( $this->base . '.png', $meta['original_image'], 'Sentinel: after finalize the upload is the original image.' );
		$this->assertSame( $this->base . '-scaled.png', basename( $meta['file'] ), 'Sentinel: after finalize the scaled file is the main file.' );
	}

	/** Run the media queue to the end, one simulated request per pass. */
	private function runQueueInSeparateRequests(): void {
		for ( $pass = 0; $pass < 12; $pass++ ) {
			$this->newRequest();
			( new QueueController() )->processQueue( array( 'media' ) );
			if ( ! $this->queueHasWork() ) {
				return;
			}
			$this->backdateQueueItems();
		}
		$this->fail( 'The queue did not finish in 12 passes.' );
	}

	private function freshImageModel( int $id ) {
		$this->newRequest();
		return \wpSPIO()->filesystem()->getImage( $id, 'media' );
	}

	/** @return array<string,object> Rows of the attachment, keyed by image type and size (e.g. '1:medium', '0:', '2:'). */
	private function rows( int $id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, image_type, size, status, extra_info FROM {$wpdb->prefix}shortpixel_postmeta WHERE attach_id = %d ORDER BY id", $id )
		);

		$keyed = array();
		foreach ( $rows as $row ) {
			$keyed[ $row->image_type . ':' . $row->size ] = $row;
		}
		return $keyed;
	}

	/** Optimization requests the mock API received that name this file. */
	private function requestsNaming( string $fileName ): int {
		$count = 0;
		foreach ( $this->api->requests as $request ) {
			if ( false === strpos( $request['url'], 'reducer' ) ) {
				continue;
			}
			$body = isset( $request['args']['body'] ) ? $request['args']['body'] : '';
			$body = is_string( $body ) ? json_decode( $body, true ) : $body;
			$urls = isset( $body['urllist'] ) ? (array) $body['urllist'] : array();
			foreach ( $urls as $url ) {
				if ( basename( (string) strtok( (string) $url, '?' ) ) === $fileName ) {
					$count++;
					break;
				}
			}
		}
		return $count;
	}

	/** File names of the sizes WordPress lists, keyed by size name. */
	private function listedFiles( int $id ): array {
		$meta  = wp_get_attachment_metadata( $id );
		$files = array();
		foreach ( $meta['sizes'] as $name => $data ) {
			$files[ $name ] = $data['file'];
		}
		return $files;
	}

	// -------------------------------------------------------------------
	// Regular behaviour
	// -------------------------------------------------------------------

	/**
	 * When the image is queued by the finalize request, every file is sent
	 * once and has one record: the scaled main file, the original and the
	 * sizes.
	 *
	 * The test empties the queue after the upload request, so that the
	 * finalize request is the one that queues the image.
	 */
	public function test_upload_queued_at_finalize_sends_every_file_once() {
		$id = $this->uploadWithoutSizes();
		$this->purgeQueueTable();

		$subSizes   = $this->sideloadSizes( $id );
		$subSizes[] = $this->sideloadScaled( $id );
		$this->finalizeUpload( $id, $subSizes );

		$this->assertTrue( $this->queueHasWork(), 'The finalize request queues the image.' );
		$this->runQueueInSeparateRequests();

		$image = $this->freshImageModel( $id );
		$this->assertTrue( $image->isOptimized(), 'The image is optimized.' );
		$this->assertFalse( $image->isProcessable(), 'Nothing is left to optimize.' );

		$rows  = $this->rows( $id );
		$files = $this->listedFiles( $id );
		$this->assertCount( count( $files ) + 2, $rows, 'One record per size, plus the main file and the original.' );
		foreach ( $files as $name => $file ) {
			$this->assertArrayHasKey( '1:' . $name, $rows, "The size '$name' has its record." );
			$this->assertSame( '2', (string) $rows[ '1:' . $name ]->status, "The size '$name' is optimized." );
			$this->assertArrayNotHasKey( '1:' . $file, $rows, "No record is keyed by the file name '$file'." );
		}
		$this->assertSame( '2', (string) $rows['2:']->status, 'The original is optimized.' );

		$sizeSent = $this->requestsNaming( $this->base . '-300x300.png' );
		$this->assertGreaterThan( 0, $sizeSent, 'The sizes were sent.' );
		$this->assertSame( $sizeSent, $this->requestsNaming( $this->base . '-scaled.png' ), 'The scaled main file was sent as often as a size.' );
		$this->assertSame( $sizeSent, $this->requestsNaming( $this->base . '.png' ), 'The original was sent as often as a size.' );

		$scaledSize = getimagesize( get_attached_file( $id ) );
		$this->assertSame( 2560, $scaledSize[0], 'The scaled file keeps its width.' );
	}

	/**
	 * Size files that were optimized as unlisted thumbnails, while WordPress
	 * did not list them yet, are not optimized a second time.
	 *
	 * An optimization run between the sideloads and the finalize request
	 * finds the size files on disk and records them under their file names.
	 * Once WordPress lists the sizes, the first load of the image drops those
	 * records and the listed sizes take over the optimized data.
	 */
	public function test_sizes_optimized_before_finalize_are_taken_over_by_the_listed_sizes() {
		$id = $this->uploadWithoutSizes();
		$this->purgeQueueTable(); // This test starts the optimization itself.

		$subSizes = $this->sideloadSizes( $id );

		$this->newRequest();
		$this->optimizeAttachment( $id );

		$unlistedFile = $this->base . '-300x300.png';
		$rows         = $this->rows( $id );
		$this->assertArrayHasKey( '1:' . $unlistedFile, $rows, 'Sentinel: the size file was recorded under its file name.' );
		$this->assertSame( '2', (string) $rows[ '1:' . $unlistedFile ]->status, 'Sentinel: the size file was optimized.' );
		$sentBefore = $this->requestsNaming( $unlistedFile );
		$this->assertGreaterThan( 0, $sentBefore, 'Sentinel: the size file was sent.' );

		$subSizes[] = $this->sideloadScaled( $id );
		$this->finalizeUpload( $id, $subSizes );

		$this->freshImageModel( $id );
		$rows = $this->rows( $id );
		foreach ( $this->listedFiles( $id ) as $name => $file ) {
			$this->assertArrayNotHasKey( '1:' . $file, $rows, "The record keyed by the file name '$file' is gone." );
			$this->assertArrayHasKey( '1:' . $name, $rows, "The size '$name' has its record." );
			$this->assertSame( '2', (string) $rows[ '1:' . $name ]->status, "The size '$name' is optimized." );
		}

		// The next run sends no size a second time.
		$this->newRequest();
		$this->optimizeAttachment( $id );
		$this->assertSame( $sentBefore, $this->requestsNaming( $unlistedFile ), 'The size file is not sent again.' );
	}

	/**
	 * The upload request does not queue the image, the finalize request does.
	 * The scaled file keeps its dimensions, and the scaled file, the original
	 * and the sizes are sent equally often.
	 *
	 * An image queued with the address of the upload would be saved over the
	 * scaled file.
	 */
	public function test_image_is_queued_at_finalize_and_the_scaled_file_keeps_its_dimensions() {
		$id = $this->uploadWithoutSizes();
		$this->assertFalse( $this->queueHasWork(), 'The upload request does not queue the image.' );

		$subSizes   = $this->sideloadSizes( $id );
		$subSizes[] = $this->sideloadScaled( $id );
		$this->assertFalse( $this->queueHasWork(), 'The sideload requests do not queue the image.' );
		$this->finalizeUpload( $id, $subSizes );
		$this->assertTrue( $this->queueHasWork(), 'The finalize request queues the image.' );

		$scaledPath = get_attached_file( $id );
		$scaledSize = getimagesize( $scaledPath );
		$this->assertSame( 2560, $scaledSize[0], 'Sentinel: the scaled file is 2560 pixels wide before the queue runs.' );

		$this->runQueueInSeparateRequests();

		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( 2560, (int) $meta['width'], 'Sentinel: WordPress lists the main image as 2560 pixels wide.' );

		clearstatcache();
		$scaledSize = getimagesize( $scaledPath );
		$this->assertSame( 2560, $scaledSize[0], 'The scaled file keeps its width.' );

		$sizeSent = $this->requestsNaming( $this->base . '-300x300.png' );
		$this->assertGreaterThan( 0, $sizeSent, 'Sentinel: the sizes were sent.' );
		$this->assertSame( $sizeSent, $this->requestsNaming( $this->base . '-scaled.png' ), 'The scaled main file was sent as often as a size.' );
		$this->assertSame( $sizeSent, $this->requestsNaming( $this->base . '.png' ), 'The upload was sent as often as a size.' );
	}

	/**
	 * A queue run between the upload and the scaled file sends nothing. After
	 * the finalize request the scaled file and the original are both sent and
	 * optimized, and a next run does not send the original again.
	 */
	public function test_queue_run_before_the_scaled_file_arrives_does_not_send_the_original_twice() {
		$id = $this->uploadWithoutSizes();
		$this->runQueueInSeparateRequests();

		$original = $this->base . '.png';
		$scaled   = $this->base . '-scaled.png';
		$this->assertSame( 0, $this->requestsNaming( $original ), 'The upload is not sent before the other files arrive.' );
		$this->assertFalse( $this->freshImageModel( $id )->isOptimized(), 'The upload is not optimized before the other files arrive.' );

		$subSizes   = $this->sideloadSizes( $id );
		$subSizes[] = $this->sideloadScaled( $id );
		$this->finalizeUpload( $id, $subSizes );
		$this->runQueueInSeparateRequests();

		$image = $this->freshImageModel( $id );
		$this->assertSame( $scaled, $image->getFileName(), 'Sentinel: the scaled file is the main image.' );
		$this->assertTrue( $image->isScaled(), 'Sentinel: the image has an original.' );

		$this->assertTrue( $image->isOptimized(), 'The scaled main file is optimized.' );
		$this->assertGreaterThan( 0, $this->requestsNaming( $scaled ), 'The scaled main file was sent.' );
		$this->assertTrue( $image->getOriginalFile()->isOptimized(), 'The original is optimized.' );

		$sentBefore = $this->requestsNaming( $original );
		$this->assertGreaterThan( 0, $sentBefore, 'Sentinel: the original was sent.' );
		$this->newRequest();
		$this->optimizeAttachment( $id );
		$this->assertSame( $sentBefore, $this->requestsNaming( $original ), 'The original is not sent a second time.' );
	}

	/**
	 * The finalize request queues the image with its sizes, also when the
	 * queue ran between the upload and the finalize request.
	 */
	public function test_finalize_queues_the_sizes_after_an_earlier_queue_run() {
		$id = $this->uploadWithoutSizes();
		$this->runQueueInSeparateRequests();
		$this->assertFalse( $this->queueHasWork(), 'Sentinel: the queue is empty before the other files arrive.' );

		$subSizes   = $this->sideloadSizes( $id );
		$subSizes[] = $this->sideloadScaled( $id );
		$this->finalizeUpload( $id, $subSizes );

		$this->assertTrue( $this->queueHasWork(), 'The finalize request queues the image.' );

		$this->runQueueInSeparateRequests();
		$this->assertGreaterThan( 0, $this->requestsNaming( $this->base . '-300x300.png' ), 'The sizes are sent.' );

		$image = $this->freshImageModel( $id );
		$this->assertFalse( $image->isProcessable(), 'Nothing is left to optimize.' );
		$rows = $this->rows( $id );
		$this->assertArrayHasKey( '1:medium', $rows, 'Sentinel: the medium size has its record.' );
		$this->assertSame( '2', (string) $rows['1:medium']->status, 'The medium size is optimized.' );
	}

	/**
	 * Sizes that WordPress lists are optimized after finalize when unlisted
	 * thumbnails are off. The finalize request queues the image before the
	 * size list is saved, so the sizes follow in a later round of the queue.
	 */
	public function test_sizes_are_optimized_after_finalize_without_optimize_unlisted() {
		\wpSPIO()->settings()->optimizeUnlisted = 0;

		$id         = $this->uploadWithoutSizes();
		$subSizes   = $this->sideloadSizes( $id );
		$subSizes[] = $this->sideloadScaled( $id );
		$this->finalizeUpload( $id, $subSizes );
		$this->runQueueInSeparateRequests();

		$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), 'Nothing is left to optimize.' );
		$rows = $this->rows( $id );
		foreach ( array_keys( $this->listedFiles( $id ) ) as $name ) {
			$this->assertArrayHasKey( '1:' . $name, $rows, "The size '$name' has its record." );
			$this->assertSame( '2', (string) $rows[ '1:' . $name ]->status, "The size '$name' is optimized." );
		}
	}

	/** The upload request does not convert a PNG: the browser still sends PNG sizes for it. */
	public function test_upload_request_does_not_convert_a_png() {
		\wpSPIO()->settings()->png2jpg = 1;

		$id = $this->uploadWithoutSizes();

		$this->assertSame( $this->base . '.png', basename( get_attached_file( $id ) ), 'The upload is still a PNG.' );
		$this->assertFalse( $this->queueHasWork(), 'The upload request does not queue the image.' );
	}

	/** An upload through the same route with sizes made on the server gets no finalize request and is queued directly. */
	public function test_upload_with_server_side_sizes_is_queued_by_the_upload_request() {
		$source = $this->fixturePath( 'fixture-small.png' );
		$data   = $this->restRequest( '/wp/v2/media', array( 'generate_sub_sizes' => true ), $source );

		$this->uploadedAttachments[] = (int) $data['id'];

		$this->assertTrue( $this->queueHasWork(), 'The upload request queues the image.' );
	}

	/**
	 * The AI upload hook waits for the finalize request as well, and still
	 * queues the image as a recent upload there, so that an AI file name is
	 * applied without the usage check.
	 */
	public function test_ai_upload_hook_queues_a_recent_upload_at_finalize() {
		$settings             = \wpSPIO()->settings();
		$settings->enable_ai  = 1;
		$settings->ai_gen_alt = 1;
		$settings->autoAI     = 1;

		$admin = AdminController::getInstance();
		remove_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5 );
		add_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ), 4, 2 );
		try {
			$id = $this->uploadWithoutSizes();
			$this->assertFalse( $this->queueHasWork(), 'The upload request queues no AI request.' );

			$subSizes   = $this->sideloadSizes( $id );
			$subSizes[] = $this->sideloadScaled( $id );
			$this->finalizeUpload( $id, $subSizes );
		} finally {
			remove_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ), 4 );
			add_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5, 2 );
		}

		$this->assertTrue( $this->queueHasWork(), 'The finalize request queues the AI request.' );

		global $wpdb;
		$value = (string) $wpdb->get_var( $wpdb->prepare( "SELECT value FROM {$wpdb->prefix}shortpixel_queue WHERE item_id = %d", $id ) );
		$this->assertStringContainsString( 'requestAlt', $value, 'Sentinel: the queued item is the AI request.' );
		$this->assertMatchesRegularExpression( '/"recent_upload":\s*true/', $value, 'The AI request is flagged as a recent upload.' );
	}
}
