<?php
/**
 * Integration tests: another plugin regenerates thumbnails of an image that
 * is already optimized.
 *
 * Many plugins regenerate with the same three steps:
 *
 *   1. limit `intermediate_image_sizes_advanced` to the sizes they want;
 *   2. call wp_generate_attachment_metadata();
 *   3. put the sizes they left out back into the result and save it.
 *
 * In step 2 WordPress stores the metadata with an empty size list and adds
 * the sizes one by one, so until step 3 the database lists only the sizes
 * created in this call, or none at all. SPIO's upload hooks run on the
 * `wp_generate_attachment_metadata` filter, inside that window, and load the
 * image from the database.
 *
 * No partner plugin is needed here: the tests make the same calls. The
 * variants differ in what is left of the size list, see regenerations().
 * The real WooCommerce code runs in
 * tests/Compat/test-CompatWooCommercePartialRegeneration.php.
 *
 * The unlisted-thumbnail scan runs once per attachment and PHP process, and
 * AdminController remembers the uploads of the running request. A test is one
 * process, so every simulated request starts with newRequest().
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\AdminController;
use ShortPixel\Controller\QueueController;
use ShortPixel\Model\Image\MediaLibraryModel;

class PartialRegenerationTest extends SPIO_IntegrationTestCase {

	/** Image size that is larger than the test image, so WordPress never creates it. */
	const TOO_LARGE_SIZE = 'spio_test_too_large';

	/** Image size that a test registers after the image was optimized. */
	const NEW_SIZE = 'spio_test_new_size';

	/** @var array[] Hooks this test added: [ hook, callback, priority ]. */
	private $addedHooks = array();

	public function set_up() {
		parent::set_up();

		$settings                    = \wpSPIO()->settings();
		$settings->backupImages      = 0;
		$settings->processThumbnails = 1;
		$settings->optimizeUnlisted  = 1;
		$settings->png2jpg           = 0;
		$settings->createWebp        = 0;
		$settings->createAvif        = 0;

		// Automatic optimization on upload, wired as in shortpixel-plugin.php.
		\wpSPIO()->env()->is_autoprocess = true;
		$admin                           = AdminController::getInstance();
		$this->addHook( 'add_attachment', array( $admin, 'addAttachmentHook' ), 10, 1 );
		$this->addHook( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5, 2 );
	}

	public function tear_down() {
		foreach ( $this->addedHooks as $hook ) {
			remove_filter( $hook[0], $hook[1], $hook[2] );
		}
		$this->addedHooks = array();

		remove_image_size( self::TOO_LARGE_SIZE );
		remove_image_size( self::NEW_SIZE );
		\wpSPIO()->env()->is_autoprocess = false;
		$this->newRequest();

		parent::tear_down();
	}

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	/** Add a hook unless the plugin already did. */
	private function addHook( string $hook, array $callback, int $priority, int $args ): void {
		if ( false === has_filter( $hook, $callback ) ) {
			add_filter( $hook, $callback, $priority, $args );
			$this->addedHooks[] = array( $hook, $callback, $priority );
		}
	}

	/** Start of a new request: nothing cached, no upload remembered, the unlisted scan runs again. */
	private function newRequest(): void {
		\wpSPIO()->filesystem()->flushImageCache();

		foreach ( array(
			array( MediaLibraryModel::class, 'unlistedChecked' ),
			array( AdminController::class, 'recentUploads' ),
		) as $static ) {
			$property = new ReflectionProperty( $static[0], $static[1] );
			$property->setAccessible( true );
			$property->setValue( null, array() );
		}
	}

	private function freshImageModel( int $attachment_id ) {
		return \wpSPIO()->filesystem()->getImage( $attachment_id, 'media', false );
	}

	/** Upload an 800x800 JPG with noise, so WordPress creates several sizes. */
	private function uploadJpg(): int {
		$path = get_temp_dir() . 'partial-regen-' . strtolower( wp_generate_password( 8, false ) ) . '.jpg';

		mt_srand( 42 );
		$img = imagecreatetruecolor( 800, 800 );
		for ( $x = 0; $x < 800; $x += 4 ) {
			for ( $y = 0; $y < 800; $y += 4 ) {
				imagefilledrectangle( $img, $x, $y, $x + 3, $y + 3, imagecolorallocate( $img, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
			}
		}
		imagejpeg( $img, $path, 95 );
		$this->assertFileExists( $path );

		$id = $this->uploadFile( $path );
		unlink( $path );

		return $id;
	}

	/** Upload an 800x320 PNG with transparency, which the PNG to JPG conversion refuses. */
	private function uploadTransparentPng(): int {
		$path = get_temp_dir() . 'partial-regen-' . strtolower( wp_generate_password( 8, false ) ) . '.png';

		mt_srand( 42 );
		$img = imagecreatetruecolor( 800, 320 );
		imagesavealpha( $img, true );
		imagealphablending( $img, false );
		imagefill( $img, 0, 0, imagecolorallocatealpha( $img, 0, 0, 0, 127 ) );
		for ( $x = 48; $x < 752; $x += 4 ) {
			for ( $y = 48; $y < 272; $y += 4 ) {
				imagefilledrectangle( $img, $x, $y, $x + 3, $y + 3, imagecolorallocatealpha( $img, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ), 0 ) );
			}
		}
		imagepng( $img, $path );
		$this->assertFileExists( $path );

		$id = $this->uploadFile( $path );
		unlink( $path );

		return $id;
	}

	/** @return array<int,string> Size names of the attachment's rows ('' = main image), keyed by row ID. */
	private function sizeRows( int $id ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, size FROM {$wpdb->prefix}shortpixel_postmeta WHERE attach_id = %d ORDER BY id", $id ) );
		return array_map( 'strval', wp_list_pluck( $rows, 'size', 'id' ) );
	}

	/** An image that is completely optimized, in an earlier request. */
	private function optimizedImage(): int {
		$id = $this->uploadJpg();
		$this->newRequest();
		$this->optimizeAttachment( $id );
		$this->purgeQueueTable();
		$this->newRequest();

		$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), 'Precondition: the image and all its thumbnails are optimized.' );
		$this->newRequest();

		return $id;
	}

	/** Absolute path of one listed size. */
	private function sizePath( int $id, string $size ): string {
		$meta = wp_get_attachment_metadata( $id );
		$this->assertArrayHasKey( $size, $meta['sizes'], "Precondition: WordPress lists the size '$size'." );
		return trailingslashit( dirname( get_attached_file( $id ) ) ) . $meta['sizes'][ $size ]['file'];
	}

	/**
	 * Regenerate the way other plugins do.
	 *
	 * @param int      $id     Attachment.
	 * @param string[] $only   Size names to create; the others are left out and put back afterwards.
	 * @return string[] Size names the database listed while the filter ran.
	 */
	private function regenerate( int $id, array $only ): array {
		$old = wp_get_attachment_metadata( $id );

		$limit = function ( $sizes ) use ( $only ) {
			return array_intersect_key( $sizes, array_flip( $only ) );
		};
		$listed = null;
		$spy    = function ( $meta, $attachment_id ) use ( $id, &$listed ) {
			if ( (int) $attachment_id === $id ) {
				$stored = wp_get_attachment_metadata( $id );
				$listed = array_keys( isset( $stored['sizes'] ) ? $stored['sizes'] : array() );
			}
			return $meta;
		};

		add_filter( 'intermediate_image_sizes_advanced', $limit, 999 );
		add_filter( 'wp_generate_attachment_metadata', $spy, 1, 2 );
		$new = wp_generate_attachment_metadata( $id, wp_get_original_image_path( $id ) );
		remove_filter( 'wp_generate_attachment_metadata', $spy, 1 );
		remove_filter( 'intermediate_image_sizes_advanced', $limit, 999 );

		foreach ( $old['sizes'] as $name => $data ) {
			if ( empty( $new['sizes'][ $name ] ) ) {
				$new['sizes'][ $name ] = $data;
			}
		}
		wp_update_attachment_metadata( $id, $new );

		$this->assertIsArray( $listed, 'Sentinel: the wp_generate_attachment_metadata filter ran.' );
		return $listed;
	}

	/** Run the media queue to the end, one simulated request per pass. */
	private function runQueueInSeparateRequests(): void {
		for ( $pass = 0; $pass < 10; $pass++ ) {
			$this->newRequest();
			( new QueueController() )->processQueue( array( 'media' ) );
			if ( ! $this->queueHasWork() ) {
				return;
			}
			$this->backdateQueueItems();
		}
		$this->fail( 'The queue did not finish in 10 passes.' );
	}

	/** File names sent to the optimization API since request number $offset, each once. */
	private function filesSentSince( int $offset ): array {
		$files = array();
		foreach ( array_slice( $this->api->requests, $offset ) as $request ) {
			if ( false === strpos( $request['url'], 'reducer' ) || empty( $request['request']['urllist'] ) ) {
				continue;
			}
			foreach ( (array) $request['request']['urllist'] as $url ) {
				$files[] = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
			}
		}
		$files = array_values( array_unique( $files ) );
		sort( $files );
		return $files;
	}

	/**
	 * What other plugins leave of the size list.
	 *
	 * @return array[] [ sizes to create, size whose file is missing, sizes listed while the filter runs ]
	 */
	public function regenerations(): array {
		return array(
			// A size was never created because the image is too small for it, so it is "missing" on every check.
			'the wanted size can not be created'    => array( array( self::TOO_LARGE_SIZE ), null, array() ),
			// "Only create missing thumbnails" on an image that misses none.
			'nothing is missing'                    => array( array(), null, array() ),
			// One file is missing or has the wrong dimensions.
			'one size is created, the others stay'  => array( array( 'medium' ), 'medium', array( 'medium' ) ),
		);
	}

	// -------------------------------------------------------------------
	// Pinned defects
	// -------------------------------------------------------------------

	/**
	 * Thumbnails that are already optimized are neither queued nor sent when
	 * another plugin regenerates with an incomplete size list.
	 *
	 * MediaLibraryModel::loadMeta() keeps the optimized sizes that WordPress
	 * does not list at that moment, so addUnlisted() does not take their files
	 * for new, unlisted thumbnails.
	 *
	 * @dataProvider regenerations
	 */
	public function test_regeneration_with_incomplete_size_list_does_not_send_optimized_thumbnails( array $only, $missing, array $expectedListed ) {
		add_image_size( self::TOO_LARGE_SIZE, 1600, 1600, true );
		$id = $this->optimizedImage();

		$untouched = array();
		foreach ( wp_get_attachment_metadata( $id )['sizes'] as $name => $data ) {
			if ( $name !== $missing ) {
				$untouched[] = $data['file'];
			}
		}
		sort( $untouched );
		$this->assertGreaterThanOrEqual( 2, count( $untouched ), 'Precondition: at least two sizes are not regenerated.' );
		$sizesBefore = array_keys( wp_get_attachment_metadata( $id )['sizes'] );

		wp_set_current_user( 0 );

		// Two rounds: the first one leaves nothing behind that changes the second.
		foreach ( array( 'first', 'second' ) as $round ) {
			if ( null !== $missing ) {
				unlink( $this->sizePath( $id, $missing ) );
			}
			$offset = count( $this->api->requests );

			$this->newRequest();
			$listed = $this->regenerate( $id, $only );
			$queued = $this->queueHasWork();

			// SENTINELS: the list was incomplete in the filter and is complete again, and the image has nothing to optimize.
			$this->assertSame( $expectedListed, $listed, "Sentinel ($round round): the size list during the filter." );
			$this->assertEqualsCanonicalizing( $sizesBefore, array_keys( wp_get_attachment_metadata( $id )['sizes'] ), "Sentinel ($round round): all sizes are listed again." );
			$this->newRequest();
			$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), "Sentinel ($round round): the image has nothing to optimize." );

			$this->assertFalse( $queued, "The regeneration queues nothing ($round round)." );
			$this->runQueueInSeparateRequests();
			$this->assertSame( array(), $this->filesSentSince( $offset ), "No file is sent ($round round)." );
			$this->purgeQueueTable();
		}
	}

	/**
	 * When a regeneration creates only a NEW size, only that size is sent.
	 *
	 * The new size has no row yet, so loading the image in the upload hook
	 * saves it, and that save ends with cleanupDatabase(). The rows of the
	 * sizes that are not listed at that moment have to survive it, with
	 * `optimizeUnlisted` on and off.
	 *
	 * @testWith [1]
	 *           [0]
	 */
	public function test_regeneration_of_only_a_new_size_sends_only_the_new_size( int $unlisted ) {
		\wpSPIO()->settings()->optimizeUnlisted = $unlisted;
		$id     = $this->optimizedImage();
		$medium = $this->sizePath( $id, 'medium' );
		$hash   = md5_file( $medium );
		add_image_size( self::NEW_SIZE, 420, 420, true );

		$offset = count( $this->api->requests );
		$this->assertSame( array( self::NEW_SIZE ), $this->regenerate( $id, array( self::NEW_SIZE ) ), 'Sentinel: only the new size is listed during the filter.' );
		$this->assertSame( $hash, md5_file( $medium ), 'Sentinel: the regeneration did not touch the medium size.' );
		$this->runQueueInSeparateRequests();

		$this->assertSame( array( basename( $this->sizePath( $id, self::NEW_SIZE ) ) ), $this->filesSentSince( $offset ), 'Only the new size is sent.' );
		$this->assertSame( $hash, md5_file( $medium ), 'The optimized medium file is not compressed again.' );
	}

	/**
	 * Pins a defect: a thumbnail that is created again under the same size name
	 * is never optimized again.
	 *
	 * The row of the size still says "optimized", although the file it
	 * describes was replaced. Neither the upload hook nor a later manual or
	 * bulk optimization sends the new file. Only plugins that report the
	 * sizes to SPIO (`rta/image/thumbnails_regenerated`) are handled.
	 *
	 * @todo Suggested fix: in the upload hook, reset the data of every listed
	 * size whose file no longer has the recorded `compressedSize`, keep its
	 * `databaseID`, save, and load the image again. When fixed, the pinned
	 * assertions fail; flip them: the new file is sent and optimized.
	 *
	 * @testWith ["all sizes"]
	 *           ["one missing file"]
	 */
	public function test_regenerated_thumbnail_is_not_optimized_again_pinned_for_deferred_fix( string $what ) {
		$id     = $this->optimizedImage();
		$sizes  = array_keys( wp_get_attachment_metadata( $id )['sizes'] );
		$medium = $this->sizePath( $id, 'medium' );
		$hash   = md5_file( $medium );

		if ( 'one missing file' === $what ) {
			unlink( $medium );
			$sizes = array( 'medium' );
		}
		$offset = count( $this->api->requests );
		$this->regenerate( $id, $sizes );
		$fresh = md5_file( $medium );
		$this->assertNotSame( $hash, $fresh, 'Sentinel: the optimized file was replaced by a new one.' );

		// Automatic optimization, then a manual one in a later request.
		$this->runQueueInSeparateRequests();
		$this->purgeQueueTable();
		$this->newRequest();
		( new QueueController() )->addItemToQueue( $this->freshImageModel( $id ) );
		$this->runQueueInSeparateRequests();

		$this->assertNotContains( basename( $medium ), $this->filesSentSince( $offset ), 'Pinned: fixed? The new file was sent - flip this pin.' );
		$this->assertSame( $fresh, md5_file( $medium ), 'Pinned: fixed? The new file was optimized - flip this pin.' );
	}

	/**
	 * The automatic AI hook keeps the rows of all optimized sizes when another
	 * plugin regenerates with an incomplete size list.
	 *
	 * AdminController::handleAiImageUploadHook() loads the image in the same
	 * window as the optimization hook and starts a PNG to JPG conversion when
	 * the image has something to optimize. That attempt would save the image
	 * while the list is incomplete. Only the AI hook is active here.
	 */
	public function test_ai_hook_during_regeneration_keeps_optimized_sizes() {
		$admin = AdminController::getInstance();
		remove_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5 );
		$this->addedHooks[] = array( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ), 4 );

		$id = $this->uploadTransparentPng();
		$this->newRequest();
		$this->optimizeAttachment( $id );
		$this->purgeQueueTable();

		$before = $this->sizeRows( $id );
		$this->assertContains( 'medium', $before, 'Precondition: the medium size has its own row.' );

		\wpSPIO()->settings()->png2jpg = 1;
		add_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ), 4, 2 );
		$this->newRequest();
		$this->assertSame( array(), $this->regenerate( $id, array() ), 'Sentinel: no size is listed during the filter.' );

		// Read before anything loads the image again: a load re-creates the missing rows as "not optimized".
		$this->assertSame( $before, $this->sizeRows( $id ), 'All rows are the same as before.' );
	}

	/**
	 * ApiController::processMediaItem() does not send an item that has nothing
	 * left to optimize.
	 *
	 * This is the last check before credits are spent, and it does not depend
	 * on the plugin or the code path that queued the item by mistake. The
	 * image here is queued while one thumbnail still needs work, and is
	 * completely optimized when the queue runs.
	 */
	public function test_queued_item_without_work_left_is_not_sent() {
		$id   = $this->optimizedImage();
		$file = basename( $this->sizePath( $id, 'medium' ) );

		// A copy of the thumbnail that WordPress does not list: the image has work, and is queued.
		$extra = dirname( get_attached_file( $id ) ) . '/' . preg_replace( '/-\d+x\d+\.jpg$/', '-311x311.jpg', $file );
		copy( $this->sizePath( $id, 'medium' ), $extra );
		$this->newRequest();
		( new QueueController() )->addItemToQueue( $this->freshImageModel( $id ) );
		$this->assertTrue( $this->queueHasWork(), 'Sentinel: the image is queued.' );

		// The work disappears before the queue runs.
		unlink( $extra );
		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), 'Sentinel: nothing is left to optimize.' );

		$offset = count( $this->api->requests );
		$this->newRequest();
		( new QueueController() )->processQueue( array( 'media' ) );

		$this->assertSame( array(), $this->filesSentSince( $offset ), 'The item is stopped before the request.' );
	}

	// -------------------------------------------------------------------
	// Regular behaviour a fix has to keep
	// -------------------------------------------------------------------

	/**
	 * With `optimizeUnlisted` off the same regenerations queue nothing.
	 *
	 * @todo The data set "one size is created" also meets the defect pinned in
	 * test_regenerated_thumbnail_is_not_optimized_again_pinned_for_deferred_fix:
	 * once that is fixed, the created file has to be queued.
	 *
	 * @dataProvider regenerations
	 */
	public function test_regeneration_queues_nothing_when_unlisted_thumbnails_are_off( array $only, $missing, array $expectedListed ) {
		add_image_size( self::TOO_LARGE_SIZE, 1600, 1600, true );
		$id = $this->optimizedImage();
		\wpSPIO()->settings()->optimizeUnlisted = 0;

		if ( null !== $missing ) {
			unlink( $this->sizePath( $id, $missing ) );
		}
		$this->newRequest();
		$this->assertSame( $expectedListed, $this->regenerate( $id, $only ), 'Sentinel: the size list during the filter.' );
		$this->assertFalse( $this->queueHasWork(), 'An optimized image is not queued.' );
	}

	/** A new upload is queued, and the main image and every size are sent once. */
	public function test_new_upload_is_queued_with_all_sizes() {
		$this->newRequest();
		$offset = count( $this->api->requests );
		$id     = $this->uploadJpg();

		$this->assertTrue( $this->queueHasWork(), 'The upload is queued.' );

		$expected = array( basename( get_attached_file( $id ) ) );
		foreach ( wp_get_attachment_metadata( $id )['sizes'] as $data ) {
			$expected[] = $data['file'];
		}
		sort( $expected );

		$this->runQueueInSeparateRequests();
		$this->assertSame( $expected, $this->filesSentSince( $offset ), 'The main image and all sizes are sent.' );
	}

	/**
	 * A size that did not exist before is optimized when a regeneration
	 * creates it, and it is the only file that is sent. All sizes are created
	 * here, so the size list is complete during the filter.
	 *
	 * @todo The other sizes are created again too, and are not sent because of
	 * the defect pinned in
	 * test_regenerated_thumbnail_is_not_optimized_again_pinned_for_deferred_fix.
	 * Once that is fixed, all sizes have to be sent.
	 */
	public function test_full_regeneration_sends_only_the_new_size() {
		$id = $this->optimizedImage();
		add_image_size( self::NEW_SIZE, 420, 420, true );

		$offset = count( $this->api->requests );
		$sizes  = array_merge( array_keys( wp_get_attachment_metadata( $id )['sizes'] ), array( self::NEW_SIZE ) );
		$this->assertEqualsCanonicalizing( $sizes, $this->regenerate( $id, $sizes ), 'Sentinel: the size list is complete during the filter.' );

		$this->assertTrue( $this->queueHasWork(), 'The image with the new size is queued.' );
		$this->runQueueInSeparateRequests();
		$this->assertSame( array( basename( $this->sizePath( $id, self::NEW_SIZE ) ) ), $this->filesSentSince( $offset ), 'Only the new size is sent.' );
	}

	/**
	 * A plugin that applies the filter itself, with the stored size list
	 * intact, queues nothing.
	 */
	public function test_filter_applied_directly_with_complete_size_list_queues_nothing() {
		$id = $this->optimizedImage();

		apply_filters( 'wp_generate_attachment_metadata', wp_get_attachment_metadata( $id ), $id, 'create' );

		$this->assertFalse( $this->queueHasWork(), 'An optimized image is not queued.' );
	}

	/** Outside a regeneration, a thumbnail that WordPress really does not list is still found and sent, once. */
	public function test_really_unlisted_thumbnail_is_sent_once() {
		$id    = $this->optimizedImage();
		$path  = $this->sizePath( $id, 'medium' );
		$extra = preg_replace( '/-\d+x\d+\.jpg$/', '-311x311.jpg', $path );
		copy( $path, $extra );

		$offset = count( $this->api->requests );
		$this->newRequest();
		( new QueueController() )->addItemToQueue( $this->freshImageModel( $id ) );
		$this->runQueueInSeparateRequests();
		$this->assertSame( array( basename( $extra ) ), $this->filesSentSince( $offset ), 'The unlisted file is sent, and nothing else.' );

		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), 'The unlisted file is recorded as optimized.' );
	}

	// -------------------------------------------------------------------
	// Unlisted files that get listed, and unscaled originals
	// -------------------------------------------------------------------

	/**
	 * An optimized image with a copy of the medium file that WordPress does
	 * not list. The copy is registered as an unlisted thumbnail.
	 *
	 * @return array [ attachment ID, path of the copy ]
	 */
	private function imageWithUnlistedFile( bool $optimized ): array {
		$id    = $this->optimizedImage();
		$path  = $this->sizePath( $id, 'medium' );
		$extra = preg_replace( '/-\d+x\d+\.jpg$/', '-311x311.jpg', $path );
		copy( $path, $extra );

		$this->newRequest();
		$image = $this->freshImageModel( $id );
		if ( true === $optimized ) {
			( new QueueController() )->addItemToQueue( $image );
			$this->runQueueInSeparateRequests();
			$this->purgeQueueTable();
		} else {
			$image->saveMeta();
		}
		$this->assertContains( basename( $extra ), $this->sizeRows( $id ), 'Precondition: the file has a row under its file name.' );

		return array( $id, $extra );
	}

	/** WordPress lists the file under a size name, as after the plugin that owns the size is active again. */
	private function listFile( int $id, string $path ): void {
		$meta = wp_get_attachment_metadata( $id );

		$meta['sizes'][ self::NEW_SIZE ] = array(
			'file'      => basename( $path ),
			'width'     => 311,
			'height'    => 311,
			'mime-type' => 'image/jpeg',
		);
		wp_update_attachment_metadata( $id, $meta );
		$this->newRequest();
	}

	/** An optimized unlisted file that gets listed keeps its optimized data, under the size name only. */
	public function test_listed_size_takes_over_the_data_of_the_optimized_unlisted_file() {
		list( $id, $extra ) = $this->imageWithUnlistedFile( true );
		$this->listFile( $id, $extra );

		$offset = count( $this->api->requests );
		$image  = $this->freshImageModel( $id );
		$this->assertFalse( $image->isProcessable(), 'Nothing is left to optimize.' );
		$this->assertTrue( $image->getThumbnail( self::NEW_SIZE )->isOptimized(), 'The listed size is optimized.' );

		$rows = $this->sizeRows( $id );
		$this->assertContains( self::NEW_SIZE, $rows, 'The listed size has a row.' );
		$this->assertNotContains( basename( $extra ), $rows, 'The row under the file name is gone.' );

		( new QueueController() )->addItemToQueue( $image );
		$this->runQueueInSeparateRequests();
		$this->assertSame( array(), $this->filesSentSince( $offset ), 'The file is not sent again.' );
	}

	/** A file that was replaced since its optimization is sent, once, for the listed size. */
	public function test_listed_size_is_sent_when_the_unlisted_file_was_replaced() {
		list( $id, $extra ) = $this->imageWithUnlistedFile( true );
		$img = imagecreatetruecolor( 311, 311 );
		imagefilledrectangle( $img, 20, 20, 200, 200, imagecolorallocate( $img, 200, 30, 30 ) );
		imagejpeg( $img, $extra, 100 );
		$this->listFile( $id, $extra );

		$offset = count( $this->api->requests );
		$this->assertFalse( $this->freshImageModel( $id )->getThumbnail( self::NEW_SIZE )->isOptimized(), 'The new file is not optimized.' );
		( new QueueController() )->addItemToQueue( $this->freshImageModel( $id ) );
		$this->runQueueInSeparateRequests();

		$this->assertSame( array( basename( $extra ) ), $this->filesSentSince( $offset ), 'Only the new file is sent.' );
		$this->assertNotContains( basename( $extra ), $this->sizeRows( $id ), 'The row under the file name is gone.' );
	}

	/** An unlisted file that was never optimized is dropped when it gets listed, and is sent once. */
	public function test_not_optimized_unlisted_file_is_dropped_when_it_is_listed() {
		list( $id, $extra ) = $this->imageWithUnlistedFile( false );
		$this->listFile( $id, $extra );

		$image = $this->freshImageModel( $id );
		$this->assertFalse( $image->getThumbnail( basename( $extra ) ), 'The file is not an unlisted thumbnail anymore.' );

		$offset = count( $this->api->requests );
		( new QueueController() )->addItemToQueue( $image );
		$this->runQueueInSeparateRequests();

		$this->assertSame( array( basename( $extra ) ), $this->filesSentSince( $offset ), 'The file is sent.' );
		$rows = $this->sizeRows( $id );
		$this->assertContains( self::NEW_SIZE, $rows, 'The listed size has a row.' );
		$this->assertNotContains( basename( $extra ), $rows, 'The row under the file name is gone.' );
		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), 'Nothing is left to optimize.' );
	}

	/** The thumbnails of a -scaled image are named after the unscaled original; a regeneration queues nothing. */
	public function test_regeneration_of_a_scaled_image_queues_nothing() {
		$threshold = function () {
			return 600;
		};
		add_filter( 'big_image_size_threshold', $threshold );
		try {
			$id = $this->optimizedImage();
			$this->assertStringContainsString( '-scaled.jpg', get_attached_file( $id ), 'Precondition: the image is scaled.' );
			$before = $this->sizeRows( $id );

			$this->assertSame( array(), $this->regenerate( $id, array() ), 'Sentinel: no size is listed during the filter.' );
			$this->assertFalse( $this->queueHasWork(), 'Nothing is queued.' );
			$this->assertSame( $before, $this->sizeRows( $id ), 'All rows are the same as before.' );
		} finally {
			remove_filter( 'big_image_size_threshold', $threshold );
		}
	}

	/**
	 * Rows named after the file of a listed size, without the `file` marker,
	 * are ignored on load and gone after the next save.
	 */
	public function test_file_name_rows_without_marker_are_dropped_for_listed_sizes() {
		global $wpdb;

		$id     = $this->optimizedImage();
		$before = $this->sizeRows( $id );
		$sizes  = wp_get_attachment_metadata( $id )['sizes'];
		$table  = $wpdb->prefix . 'shortpixel_postmeta';
		foreach ( $sizes as $name => $data ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE attach_id = %d AND size = %s", $id, $name ), ARRAY_A );
			unset( $row['id'] );
			$row['size'] = $data['file'];
			$wpdb->insert( $table, $row );
		}
		$this->assertCount( count( $before ) + count( $sizes ), $this->sizeRows( $id ), 'Precondition: every size has a second row under its file name.' );

		$this->newRequest();
		$image = $this->freshImageModel( $id );
		$this->assertEqualsCanonicalizing( array_keys( $sizes ), array_keys( $image->get( 'thumbnails' ) ), 'Only the listed sizes are loaded.' );
		$this->assertFalse( $image->isProcessable(), 'Nothing is left to optimize.' );

		$image->saveMeta();
		$this->assertSame( $before, $this->sizeRows( $id ), 'Only the original rows are left.' );
	}

	// -------------------------------------------------------------------
	// PNG to JPG conversion
	// -------------------------------------------------------------------

	/** Upload an 800x320 PNG without transparency, with a JPG that is clearly smaller. */
	private function uploadOpaquePng(): int {
		$path = get_temp_dir() . 'partial-regen-' . strtolower( wp_generate_password( 8, false ) ) . '.png';

		mt_srand( 42 );
		$img = imagecreatetruecolor( 800, 320 );
		for ( $x = 0; $x < 800; $x++ ) {
			for ( $y = 0; $y < 320; $y++ ) {
				imagesetpixel( $img, $x, $y, imagecolorallocate( $img, mt_rand( 0, 40 ) + intdiv( $x, 4 ), mt_rand( 0, 40 ) + intdiv( $y, 2 ), mt_rand( 60, 100 ) ) );
			}
		}
		imagepng( $img, $path );
		$this->assertFileExists( $path );

		$id = $this->uploadFile( $path );
		unlink( $path );

		return $id;
	}

	/** @return string[] Extensions of the main file and all listed sizes, each once. Every file has to exist. */
	private function fileExtensions( int $id ): array {
		$main  = get_attached_file( $id );
		$files = array( $main );
		foreach ( wp_get_attachment_metadata( $id )['sizes'] as $data ) {
			$files[] = dirname( $main ) . '/' . $data['file'];
		}
		$extensions = array();
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
			$extensions[] = pathinfo( $file, PATHINFO_EXTENSION );
		}
		return array_values( array_unique( $extensions ) );
	}

	/** @return array[] [ active upload hooks, state of the image ] */
	public function conversions(): array {
		$sets = array();
		foreach ( array( 'optimize', 'ai', 'both' ) as $hooks ) {
			foreach ( array( 'optimized', 'new size', 'not optimized' ) as $state ) {
				$sets[ "$hooks hook(s), $state" ] = array( $hooks, $state );
			}
		}
		return $sets;
	}

	/**
	 * The upload hooks start no PNG to JPG conversion during a regeneration.
	 *
	 * The plugin that regenerates puts its old size list back afterwards, so
	 * a conversion at that moment ends with a JPG main file and PNG
	 * thumbnails. The optimize hook queues an image that has something to
	 * optimize, and the queue converts the whole image. With only the AI hook
	 * active the image stays a PNG.
	 *
	 * @dataProvider conversions
	 */
	public function test_regeneration_leaves_the_png_conversion_to_the_queue( string $hooks, string $state ) {
		$admin = AdminController::getInstance();
		remove_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5 );

		$id  = $this->uploadOpaquePng();
		$png = file_get_contents( get_attached_file( $id ) );
		$this->newRequest();
		if ( 'not optimized' !== $state ) {
			$this->optimizeAttachment( $id );
			file_put_contents( get_attached_file( $id ), $png ); // The mock API returns a JPG, which can not be converted.
		}
		$this->purgeQueueTable();
		$before = $this->sizeRows( $id );

		\wpSPIO()->settings()->png2jpg = 1;
		if ( 'optimize' !== $hooks ) {
			$this->addHook( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ), 4, 2 );
		}
		if ( 'ai' !== $hooks ) {
			$this->addHook( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 5, 2 );
		}
		$only = array();
		if ( 'new size' === $state ) {
			add_image_size( self::NEW_SIZE, 200, 100, true );
			$only = array( self::NEW_SIZE );
		}

		$this->newRequest();
		$this->assertSame( $only, $this->regenerate( $id, $only ), 'Sentinel: the size list during the filter.' );
		$this->assertSame( array(), array_diff_key( $before, $this->sizeRows( $id ) ), 'No row is lost.' );
		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->getMeta()->convertMeta()->didTry(), 'No conversion is tried during the regeneration.' );
		$this->assertSame( array( 'png' ), $this->fileExtensions( $id ), 'All files are still PNG.' );

		$this->runQueueInSeparateRequests();
		$expected = ( 'ai' === $hooks || 'optimized' === $state ) ? 'png' : 'jpg';
		$this->assertSame( array( $expected ), $this->fileExtensions( $id ), 'The main file and all sizes have the same type after the queue ran.' );
	}
}
