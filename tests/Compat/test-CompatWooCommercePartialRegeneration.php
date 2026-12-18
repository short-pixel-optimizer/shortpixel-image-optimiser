<?php
/**
 * Cross-plugin compatibility: WooCommerce regenerating ONE image size.
 *
 * Runs with the REAL WooCommerce plugin active (bin/test.sh --compat).
 *
 * When a WooCommerce size of an image is missing or no longer matches the
 * shop settings, WooCommerce re-creates that one size during a page view
 * (WC_Regenerate_Images::resize_and_return_image()). It limits
 * wp_generate_attachment_metadata() to that size and puts the other sizes
 * back into the metadata afterwards. WordPress saves the fresh metadata
 * while it creates the files, so while the `wp_generate_attachment_metadata`
 * filter runs, the database lists ONLY the regenerated size.
 *
 * SPIO's upload hook (AdminController::handleImageUploadHook()) runs on that
 * filter and loads the image from the database. Covered here:
 *
 *   - The optimization data of the other sizes stays as it was, with the PNG
 *     to JPG conversion on and off.
 *   - An image that is not optimized yet is converted by the queue, after the
 *     size list is complete again, and gets no second rows.
 *   - Optimized sizes are not sent again.
 *   - The filter SPIO uses as a signal for WooCommerce's background
 *     regeneration returns nothing (pinned defect).
 *
 * The unlisted-thumbnail scan runs once per attachment and PHP process
 * (MediaLibraryModel::$unlistedChecked). A test is one process, so every
 * simulated request starts with newRequest(), which empties that list and
 * the image cache.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\AdminController;
use ShortPixel\Controller\QueueController;
use ShortPixel\Model\Converter\Converter;
use ShortPixel\Model\Image\MediaLibraryModel;

class CompatWooCommercePartialRegenerationTest extends SPIO_IntegrationTestCase {

	/** @var bool Whether this test added the upload hook and has to remove it again. */
	private $addedUploadHook = false;

	public function set_up() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded — run via bin/test.sh --compat.' );
		}

		parent::set_up();

		$this->resetWcSignal();

		$settings                    = \wpSPIO()->settings();
		$settings->backupImages      = 0;
		$settings->processThumbnails = 1;
		$settings->optimizeUnlisted  = 1;
		$settings->png2jpg           = 0;

		// Automatic optimization on upload: SPIO then listens on the
		// wp_generate_attachment_metadata filter.
		\wpSPIO()->env()->is_autoprocess = true;
		$admin                           = AdminController::getInstance();
		if ( false === has_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ) ) ) {
			add_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ), 10, 2 );
			$this->addedUploadHook = true;
		}
	}

	public function tear_down() {
		if ( true === $this->addedUploadHook ) {
			remove_filter( 'wp_generate_attachment_metadata', array( AdminController::getInstance(), 'handleImageUploadHook' ), 10 );
			$this->addedUploadHook = false;
		}
		\wpSPIO()->env()->is_autoprocess = false;
		if ( class_exists( 'WooCommerce' ) ) {
			$this->resetWcSignal();
		}

		parent::tear_down();
	}

	/** The signal is a static flag on SPIO's WooCommerce integration. */
	private function resetWcSignal(): void {
		$signal = new ReflectionProperty( \ShortPixel\Woocommerce::class, 'SIGNAL' );
		$signal->setAccessible( true );
		$signal->setValue( null, false );
	}

	/** Start of a new request: no cached image, no upload remembered, the unlisted scan runs again. */
	private function newRequest(): void {
		\wpSPIO()->filesystem()->flushImageCache();

		$checked = new ReflectionProperty( MediaLibraryModel::class, 'unlistedChecked' );
		$checked->setAccessible( true );
		$checked->setValue( null, array() );

		// An upload is "recent" only in the request that uploaded it.
		$recent = new ReflectionProperty( AdminController::class, 'recentUploads' );
		$recent->setAccessible( true );
		$recent->setValue( null, array() );
	}

	private function freshImageModel( int $attachment_id ) {
		return \wpSPIO()->filesystem()->getImage( $attachment_id, 'media', false );
	}

	/**
	 * Upload a PNG with real transparency and noisy content (800x320, so
	 * WordPress and WooCommerce create several sizes). The PNG to JPG
	 * conversion refuses it with ERROR_TRANSPARENT unless it is forced.
	 */
	private function uploadTransparentPng(): int {
		$path = get_temp_dir() . 'wc-regen-alpha-' . strtolower( wp_generate_password( 8, false ) ) . '.png';

		mt_srand( 42 );
		$img = imagecreatetruecolor( 800, 320 );
		imagesavealpha( $img, true );
		imagealphablending( $img, false );
		imagefill( $img, 0, 0, imagecolorallocatealpha( $img, 0, 0, 0, 127 ) );
		for ( $x = 50; $x < 750; $x++ ) {
			for ( $y = 50; $y < 270; $y++ ) {
				imagesetpixel( $img, $x, $y, imagecolorallocatealpha( $img, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ), 0 ) );
			}
		}
		imagepng( $img, $path );
		$this->assertFileExists( $path );

		$id = $this->uploadFile( $path );
		unlink( $path );
		$this->purgeQueueTable();

		return $id;
	}

	/**
	 * Let the real WooCommerce code re-create the woocommerce_single size of
	 * the attachment, as a page view does when that file is missing.
	 *
	 * @return string[] The size names the database listed while the
	 *                  wp_generate_attachment_metadata filter ran.
	 */
	private function wooCommerceRegeneratesTheSingleSize( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );
		$this->assertArrayHasKey( 'woocommerce_single', $meta['sizes'], 'Precondition: WooCommerce created its single size on upload.' );

		$file = trailingslashit( dirname( get_attached_file( $id ) ) ) . $meta['sizes']['woocommerce_single']['file'];
		unlink( $file );

		$listed = array();
		$spy    = function ( $filtered, $attachment_id ) use ( $id, &$listed ) {
			if ( (int) $attachment_id === $id ) {
				$inDatabase = wp_get_attachment_metadata( $id );
				$listed     = array_keys( isset( $inDatabase['sizes'] ) ? $inDatabase['sizes'] : array() );
			}
			return $filtered;
		};
		add_filter( 'wp_generate_attachment_metadata', $spy, 1, 2 );

		$method = new ReflectionMethod( 'WC_Regenerate_Images', 'resize_and_return_image' );
		$method->setAccessible( true );
		$method->invoke( null, $id, array( '', 1, 1, true ), 'woocommerce_single', false );

		remove_filter( 'wp_generate_attachment_metadata', $spy, 1 );

		$this->assertFileExists( $file, 'Sentinel: WooCommerce re-created the file of its single size.' );

		return $listed;
	}

	/** @return array<string,object> Rows of the attachment, keyed by the size column ('' = main image). */
	private function rowsBySize( int $id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, image_type, size, status, extra_info FROM {$wpdb->prefix}shortpixel_postmeta WHERE attach_id = %d ORDER BY id", $id )
		);

		$bySize = array();
		foreach ( $rows as $row ) {
			$extra         = json_decode( (string) $row->extra_info, true );
			$row->has_file = is_array( $extra ) && array_key_exists( 'file', $extra );
			$bySize[ (string) $row->size ] = $row;
		}
		return $bySize;
	}

	/** File names of the sizes WordPress lists, without the regenerated one. */
	private function otherListedFiles( int $id ): array {
		$meta  = wp_get_attachment_metadata( $id );
		$files = array();
		foreach ( $meta['sizes'] as $name => $data ) {
			if ( 'woocommerce_single' !== $name ) {
				$files[ $name ] = $data['file'];
			}
		}
		return $files;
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

	/** Reducer requests the mock API received. */
	private function reducerRequestCount(): int {
		$count = 0;
		foreach ( $this->api->requests as $request ) {
			if ( false !== strpos( $request['url'], 'reducer' ) ) {
				$count++;
			}
		}
		return $count;
	}

	// -------------------------------------------------------------------
	// Regular behaviour
	// -------------------------------------------------------------------

	/**
	 * Without a conversion attempt the upload hook saves nothing while the
	 * size list is incomplete: the optimization data of the sizes that
	 * WooCommerce did not touch stays as it was, and no file name is
	 * registered as an unlisted thumbnail.
	 */
	public function test_one_size_regeneration_without_conversion_keeps_the_data_of_the_other_sizes() {
		$id = $this->uploadTransparentPng();
		$this->optimizeAttachment( $id );

		$before = $this->rowsBySize( $id );
		$this->assertArrayHasKey( 'medium', $before, 'Precondition: the medium size has its own row.' );
		$this->assertSame( '2', (string) $before['medium']->status, 'Precondition: the medium size is optimized.' );

		$this->newRequest();
		$listed = $this->wooCommerceRegeneratesTheSingleSize( $id );
		$this->assertSame( array( 'woocommerce_single' ), $listed, 'Sentinel: during the filter the database lists only the regenerated size.' );

		$after = $this->rowsBySize( $id );
		foreach ( $this->otherListedFiles( $id ) as $name => $file ) {
			$this->assertArrayHasKey( $name, $after, "The row of '$name' is still there." );
			$this->assertSame( $before[ $name ]->id, $after[ $name ]->id, "The row of '$name' is the same row as before." );
			$this->assertSame( '2', (string) $after[ $name ]->status, "'$name' is still optimized." );
			$this->assertArrayNotHasKey( $file, $after, "The file of '$name' is not registered as an unlisted thumbnail." );
		}
	}

	/**
	 * With the PNG to JPG conversion on, a one-size regeneration leaves no
	 * second row for the files of the listed sizes.
	 *
	 * The image is not optimized yet, so SPIO can not tell which sizes are
	 * missing from the list, and an attempt in the upload hook would save the
	 * image with the files of the other sizes as unlisted thumbnails. The
	 * attempt (refused here: the PNG is transparent) is left to the queue,
	 * which runs when WordPress lists all sizes again.
	 */
	public function test_one_size_regeneration_with_failed_png_conversion_keeps_no_file_name_rows_of_listed_sizes() {
		$id = $this->uploadTransparentPng();

		\wpSPIO()->settings()->png2jpg = 1;
		$this->newRequest();
		$listed = $this->wooCommerceRegeneratesTheSingleSize( $id );

		// SENTINELS: the size list was incomplete during the filter, WordPress lists all sizes again.
		$this->assertSame( array( 'woocommerce_single' ), $listed, 'Sentinel: during the filter the database lists only the regenerated size.' );
		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->getMeta()->convertMeta()->didTry(), 'The upload hook does not try the conversion during a regeneration.' );
		$otherFiles = $this->otherListedFiles( $id );
		$this->assertArrayHasKey( 'medium', $otherFiles, 'Sentinel: WooCommerce put the other sizes back into the metadata.' );

		$rows = $this->rowsBySize( $id );
		foreach ( array_unique( $otherFiles ) as $file ) {
			$this->assertArrayNotHasKey( $file, $rows, "'$file' belongs to a listed size and is not registered as an unlisted thumbnail." );
		}

		// The next optimization run(s).
		$this->runQueueInSeparateRequests();
		$this->newRequest();
		$image = $this->freshImageModel( $id );
		$this->assertSame( Converter::ERROR_TRANSPARENT, $image->getMeta()->convertMeta()->getError(), 'Sentinel: the queue tried the conversion, and it was refused for transparency.' );
		$this->assertTrue( $image->isOptimized(), 'Sentinel: the image was optimized.' );

		$rows = $this->rowsBySize( $id );
		foreach ( $otherFiles as $name => $file ) {
			$this->assertArrayHasKey( $name, $rows, "The listed size '$name' has its own row." );
			$this->assertSame( '2', (string) $rows[ $name ]->status, "The listed size '$name' is optimized." );
			$this->assertArrayNotHasKey( $file, $rows, "No second row is keyed by '$file'." );
		}
	}

	/**
	 * With the PNG to JPG conversion on, a one-size regeneration keeps the
	 * optimized state of the sizes that WooCommerce did not regenerate.
	 *
	 * The image has nothing left to optimize, so the upload hook starts no
	 * conversion. An attempt would save the image while the size list is
	 * incomplete. A row that is lost here means a second lossy pass on the
	 * file, billed twice.
	 */
	public function test_one_size_regeneration_with_png_conversion_on_keeps_optimized_sizes() {
		$id = $this->uploadTransparentPng();
		$this->optimizeAttachment( $id );

		$before = $this->rowsBySize( $id );
		$this->assertSame( '2', (string) $before['medium']->status, 'Precondition: the medium size is optimized.' );
		$mediumFile = trailingslashit( dirname( get_attached_file( $id ) ) ) . wp_get_attachment_metadata( $id )['sizes']['medium']['file'];
		$mediumHash = md5_file( $mediumFile );

		\wpSPIO()->settings()->png2jpg = 1;
		$this->newRequest();
		$listed = $this->wooCommerceRegeneratesTheSingleSize( $id );

		// Read before anything loads the image again: a load re-creates the missing rows as "not optimized".
		$after = $this->rowsBySize( $id );

		// SENTINELS: incomplete size list, and the file of the medium size was not touched.
		$this->assertSame( array( 'woocommerce_single' ), $listed, 'Sentinel: during the filter the database lists only the regenerated size.' );
		$this->assertSame( $mediumHash, md5_file( $mediumFile ), 'Sentinel: the file of the medium size did not change.' );
		$this->assertArrayHasKey( '', $after, 'Sentinel: the row of the main image is still there.' );
		$this->assertSame( $before['']->id, $after['']->id, 'Sentinel: the main image kept its row.' );

		$this->assertArrayHasKey( 'medium', $after, 'The row of the untouched medium size survives the regeneration.' );
		$this->assertSame( $before['medium']->id, $after['medium']->id, 'The medium size keeps its row.' );
		$this->assertSame( '2', (string) $after['medium']->status, 'The medium size is still optimized.' );

		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->getMeta()->convertMeta()->didTry(), 'No conversion is started for an image with nothing to optimize.' );

		$requestsBefore = $this->reducerRequestCount();
		$this->runQueueInSeparateRequests();

		$this->assertSame( $mediumHash, md5_file( $mediumFile ), 'The optimized medium file is not written a second time.' );
		$this->assertSame( $requestsBefore, $this->reducerRequestCount(), 'The run sends no request to the API.' );
	}

	/**
	 * With `optimizeUnlisted` on, both ways WooCommerce regenerates images send
	 * nothing for an optimized image. The plugin-independent tests are in
	 * tests/Integration/test-PartialRegeneration.php.
	 *
	 *   - 'page view': WC_Regenerate_Images::resize_and_return_image()
	 *     re-creates the single size because its file is missing.
	 *   - 'background job': WC_Regenerate_Images_Request handles every product
	 *     image after the shop's image settings changed, or from WooCommerce >
	 *     Status > Tools. No file is missing here, so it creates nothing.
	 *     SPIO's own callback on WooCommerce's size filter is taken off,
	 *     because it returns nothing (see the last test of this file).
	 *
	 * @dataProvider wooCommerceRegenerations
	 */
	public function test_woocommerce_regeneration_does_not_send_optimized_sizes( string $how ) {
		$id = $this->uploadTransparentPng();
		$this->optimizeAttachment( $id );
		$this->purgeQueueTable();
		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), 'Precondition: the image and all its sizes are optimized.' );

		$offset = count( $this->api->requests );
		$this->newRequest();
		if ( 'page view' === $how ) {
			$this->wooCommerceRegeneratesTheSingleSize( $id );
		} else {
			$this->wooCommerceBackgroundJobHandles( $id );
		}

		$this->newRequest();
		$this->assertFalse( $this->freshImageModel( $id )->isProcessable(), 'Sentinel: the image has nothing to optimize.' );

		$this->runQueueInSeparateRequests();
		$sent = array();
		foreach ( array_slice( $this->api->requests, $offset ) as $request ) {
			if ( false !== strpos( $request['url'], 'reducer' ) && ! empty( $request['request']['urllist'] ) ) {
				foreach ( (array) $request['request']['urllist'] as $url ) {
					$sent[] = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
				}
			}
		}

		$this->assertSame( array(), $sent, 'No file is sent to the API.' );
	}

	/** @return array[] */
	public function wooCommerceRegenerations(): array {
		return array(
			'page view'      => array( 'page view' ),
			'background job' => array( 'background job' ),
		);
	}

	/** Let WooCommerce's background regeneration handle one attachment. */
	private function wooCommerceBackgroundJobHandles( int $id ): void {
		global $wp_filter;

		$filter   = 'woocommerce_regenerate_images_intermediate_image_sizes';
		$original = isset( $wp_filter[ $filter ] ) ? clone $wp_filter[ $filter ] : null;
		remove_all_filters( $filter );

		$ran = 0;
		$spy = function ( $meta, $attachment_id ) use ( $id, &$ran ) {
			$ran += (int) ( (int) $attachment_id === $id );
			return $meta;
		};
		add_filter( 'wp_generate_attachment_metadata', $spy, 1, 2 );

		require_once WC_ABSPATH . 'includes/class-wc-regenerate-images-request.php';
		$job  = new WC_Regenerate_Images_Request();
		$task = new ReflectionMethod( $job, 'task' );
		$task->setAccessible( true );
		$task->invoke( $job, array( 'attachment_id' => $id ) );

		remove_filter( 'wp_generate_attachment_metadata', $spy, 1 );
		if ( null !== $original ) {
			$wp_filter[ $filter ] = $original;
		}

		$this->assertSame( 1, $ran, 'Sentinel: the job regenerated the attachment.' );
	}

	// -------------------------------------------------------------------
	// Pinned defects
	// -------------------------------------------------------------------

	/**
	 * Pins a defect: SPIO's callback on WooCommerce's
	 * `woocommerce_regenerate_images_intermediate_image_sizes` FILTER returns
	 * nothing.
	 *
	 * ShortPixel\Woocommerce::signalWC() only sets a flag. WooCommerce's
	 * background regeneration (WC_Regenerate_Images_Request) uses the result
	 * of that filter as the list of sizes to create, gets null, and WordPress
	 * raises "foreach() argument must be of type array|object, null given"
	 * in wp_get_registered_image_subsizes().
	 *
	 * @todo Suggested fix: signalWC( $sizes ) returns $sizes. When fixed,
	 * this test fails; flip it: the filter returns the list it was given.
	 */
	public function test_signal_filter_returns_nothing_to_woocommerce_pinned_for_deferred_fix() {
		$sizes = array( 'woocommerce_thumbnail', 'woocommerce_gallery_thumbnail', 'woocommerce_single' );

		$this->assertNotFalse( has_filter( 'woocommerce_regenerate_images_intermediate_image_sizes' ), 'Sentinel: SPIO listens on the WooCommerce filter.' );

		$result = apply_filters( 'woocommerce_regenerate_images_intermediate_image_sizes', $sizes );

		$this->assertNull( $result, 'Pinned: fixed? The filter returns the list of sizes again — flip this pin to assertSame( $sizes, $result ).' );
	}
}
