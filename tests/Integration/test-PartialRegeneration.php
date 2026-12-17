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
		$new = wp_generate_attachment_metadata( $id, get_attached_file( $id ) );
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
	 * Pins a defect: thumbnails that are already optimized are sent to the API
	 * again, and billed again, when another plugin regenerates with an
	 * incomplete size list.
	 *
	 * With `optimizeUnlisted` on, MediaLibraryModel::addUnlisted() compares the
	 * files on disk with the incomplete list, takes the files of all sizes that
	 * are not listed at that moment for new, unlisted thumbnails, and
	 * handleImageUploadHook() queues them under their file names. When the
	 * queue runs, the list is complete again and every result belongs to an
	 * optimized thumbnail, so handleOptimized() drops it. Nothing is stored,
	 * and the next regeneration starts over.
	 *
	 * The regeneration runs without a logged-in user: some plugins do it while
	 * a page is shown to a visitor, so page views alone use up credits.
	 *
	 * @todo Suggested fix, in two parts:
	 *   1. While `wp_generate_attachment_metadata` runs for an attachment that
	 *      was not uploaded in the same request, AdminController's two upload
	 *      hooks load the image without addUnlisted(), start no conversion,
	 *      delete no rows (cleanupDatabase()), and flush the image cache when
	 *      they are done.
	 *   2. ApiController::processMediaItem() returns after it found the item
	 *      not processable, instead of sending the request anyway.
	 * When fixed, the pinned assertions fail; flip them: the queue stays empty
	 * and no file is sent.
	 *
	 * @dataProvider regenerations
	 */
	public function test_regeneration_with_incomplete_size_list_sends_optimized_thumbnails_again_pinned_for_deferred_fix( array $only, $missing, array $expectedListed ) {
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

		// Two rounds: the second one proves that the first one stored nothing.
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

			// THE PIN (1): the image is queued.
			$this->assertTrue( $queued, "Pinned ($round round): fixed? The regeneration queued nothing - flip this pin." );

			// THE PIN (2): the files nobody touched are sent to the API.
			$this->runQueueInSeparateRequests();
			$this->assertSame( $untouched, $this->filesSentSince( $offset ), "Pinned ($round round): fixed? The optimized files were not sent again - flip this pin to an empty list." );
			$this->purgeQueueTable();
		}
	}

	/**
	 * Pins a defect: when a regeneration creates only a NEW size, SPIO forgets
	 * that the other sizes are optimized, and sends and compresses them again.
	 *
	 * The new size has no row yet, so loading the image in the upload hook
	 * saves it. That save ends with cleanupDatabase(), which deletes the rows
	 * of all sizes that are not listed at that moment. No conversion is
	 * involved, and it happens with `optimizeUnlisted` off as well. Unlike in
	 * the test above the results are stored: the files get a second lossy pass.
	 *
	 * @todo Part 1 of the fix above: no row is deleted while the size list is
	 * incomplete. When fixed, the pinned assertions fail; flip them: only the
	 * new size is sent, and the other files do not change.
	 *
	 * @testWith [1]
	 *           [0]
	 */
	public function test_regeneration_of_only_a_new_size_compresses_the_other_sizes_again_pinned_for_deferred_fix( int $unlisted ) {
		\wpSPIO()->settings()->optimizeUnlisted = $unlisted;
		$id     = $this->optimizedImage();
		$medium = $this->sizePath( $id, 'medium' );
		$hash   = md5_file( $medium );
		$sizes  = wp_get_attachment_metadata( $id )['sizes'];
		add_image_size( self::NEW_SIZE, 420, 420, true );

		$offset = count( $this->api->requests );
		$this->assertSame( array( self::NEW_SIZE ), $this->regenerate( $id, array( self::NEW_SIZE ) ), 'Sentinel: only the new size is listed during the filter.' );
		$this->assertSame( $hash, md5_file( $medium ), 'Sentinel: the regeneration did not touch the medium size.' );
		$this->runQueueInSeparateRequests();

		$sent = $this->filesSentSince( $offset );
		$this->assertContains( basename( $this->sizePath( $id, self::NEW_SIZE ) ), $sent, 'Sentinel: the new size is sent.' );

		$all = array( basename( $this->sizePath( $id, self::NEW_SIZE ) ) );
		foreach ( $sizes as $data ) {
			$all[] = $data['file'];
		}
		sort( $all );
		$this->assertSame( $all, $sent, 'Pinned: fixed? Only the new size was sent - flip this pin.' );
		$this->assertNotSame( $hash, md5_file( $medium ), 'Pinned: fixed? The optimized medium file was not compressed again - flip this pin.' );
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
	 * Pins a defect: the automatic AI hook forgets which thumbnails are
	 * optimized when another plugin regenerates with an incomplete size list.
	 *
	 * AdminController::handleAiImageUploadHook() loads the image in the same
	 * window as the optimization hook and can start a PNG to JPG conversion
	 * too. The attempt (refused here: the PNG is transparent) saves the image
	 * with the incomplete list, and the rows of all sizes that are not listed
	 * at that moment are deleted. The files did not change, but the next run
	 * sends them again: billed twice and compressed twice. Only the AI hook is
	 * active here, so a fix that covers only the optimization hook does not
	 * flip this pin.
	 *
	 * @todo Part 1 of the fix above, for this hook as well. When fixed, the
	 * pinned assertion fails; flip it: all rows are the same as before.
	 */
	public function test_ai_hook_conversion_attempt_during_regeneration_forgets_optimized_sizes_pinned_for_deferred_fix() {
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
		$after = $this->sizeRows( $id );
		$this->assertContains( '', $after, 'Sentinel: the row of the main image is still there.' );
		$this->assertNotContains( 'medium', $after, 'Pinned: fixed? The medium size kept its row - flip this pin to assertSame( $before, $after ).' );
	}

	/**
	 * Pins a defect: ApiController::processMediaItem() sends an item although
	 * it just found out that there is nothing left to optimize.
	 *
	 * The method records "Item is already optimized" and continues to the
	 * request. This is the last check before credits are spent, and it does
	 * not depend on the plugin or the code path that queued the item by
	 * mistake. The image here is queued while one thumbnail still needs work,
	 * and is completely optimized when the queue runs.
	 *
	 * @todo Suggested fix: return after the failure result is added. When
	 * fixed, the pinned assertion fails; flip it: no file is sent.
	 */
	public function test_queued_item_without_work_left_is_sent_anyway_pinned_for_deferred_fix() {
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

		$this->assertSame( array( basename( $extra ) ), $this->filesSentSince( $offset ), 'Pinned: fixed? The item was stopped before the request - flip this pin to an empty list.' );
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
}
