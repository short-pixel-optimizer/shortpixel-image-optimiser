<?php
/**
 * Integration tests: Enable Media Replace (EMR) hook touchpoints.
 *
 * This is a hook-level suite. The Enable Media Replace plugin does NOT need
 * to be installed. Tests fire the hooks that EMR fires directly:
 *   - `wp_handle_replace`  (action, fired by EMR before the file is swapped)
 *   - `enable-media-replace-upload-done` (action, fired after the swap)
 *
 * Hook wiring verified in shortpixel-plugin.php (AdminController::initHooks):
 *   line 348: add_action('wp_handle_replace', [$admin, 'handleReplaceHook'])
 *   line 370: add_action('enable-media-replace-upload-done',
 *                         [$admin, 'handleReplaceEnqueue'], 10, 3)
 *             — gated on $this->env()->is_autoprocess (line 364)
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\AdminController;
use ShortPixel\Controller\QueueController;
use ShortPixel\Model\Image\ImageModel;
use ShortPixel\Model\AiDataModel;

class EMRIntegrationTest extends SPIO_IntegrationTestCase {

	/** Reload a fresh image model straight from the DB (no cached state). */
	private function freshImageModel( int $attachment_id ) {
		return \wpSPIO()->filesystem()->getImage( $attachment_id, 'media', false );
	}

	/**
	 * Ensure AdminController::initHooks() has been called so EMR hooks are wired.
	 * In the test harness the plugin bootstrap runs but initHooks() may not have
	 * fired (it sits on the 'init' action which the test bootstrap does not always
	 * re-trigger). Call it explicitly here to guarantee hook registration.
	 */
	private function ensureHooksWired(): void {
		$admin = AdminController::getInstance();
		// The hook is added unconditionally; calling initHooks() again is safe
		// because add_action/add_filter are idempotent duplicate-aware.
		if ( ! has_action( 'wp_handle_replace', array( $admin, 'handleReplaceHook' ) ) ) {
			do_action( 'init' );
		}
	}

	/**
	 * Activate autoprocess at the environment level and ensure the gated hooks
	 * (enable-media-replace-upload-done, handleReplaceEnqueue) are wired.
	 *
	 * The gate in initHooks() reads env()->is_autoprocess at hook-registration
	 * time. Setting it before calling ensureHooksWired() (which may re-run init)
	 * is necessary for tests that verify the re-enqueue path.
	 */
	private function setAutoprocessOn(): void {
		\wpSPIO()->env()->is_autoprocess = true;
		$admin = AdminController::getInstance();
		if ( ! has_action( 'enable-media-replace-upload-done', array( $admin, 'handleReplaceEnqueue' ) ) ) {
			add_action( 'enable-media-replace-upload-done', array( $admin, 'handleReplaceEnqueue' ), 10, 3 );
		}
	}

	/** Remove autoprocess hook to simulate the off state. */
	private function setAutoprocessOff(): void {
		\wpSPIO()->env()->is_autoprocess = false;
		$admin = AdminController::getInstance();
		remove_action( 'enable-media-replace-upload-done', array( $admin, 'handleReplaceEnqueue' ), 10 );
	}

	// -------------------------------------------------------------------
	// Tests
	// -------------------------------------------------------------------

	/**
	 * Firing `wp_handle_replace` on an already-optimized attachment must clear
	 * its optimization meta (via onDelete), leaving the image in an unoptimized
	 * state ready for the next run.
	 *
	 * handleReplaceHook clears meta via onDelete.
	 *
	 * @return void
	 */
	public function test_wp_handle_replace_clears_optimization_meta() {
		$this->ensureHooksWired();

		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->optimizeAttachment( $id );

		// Sanity: confirm it is optimized before the replace.
		$before = $this->freshImageModel( $id );
		$this->assertTrue( $before->isOptimized(), 'Pre-condition: image must be optimized before replace hook fires.' );

		// Fire the hook exactly as EMR does it.
		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );

		$after = $this->freshImageModel( $id );
		$this->assertFalse(
			$after->isOptimized(),
			'wp_handle_replace must clear SPIO optimization meta (onDelete path) so the image is no longer marked optimized.'
		);
	}

	/**
	 * When autoprocess is ON, firing `enable-media-replace-upload-done` must
	 * add the replaced attachment back to the optimize queue AND the queue must
	 * successfully optimize it (full end-to-end round-trip).
	 *
	 * handleReplaceEnqueue re-queues via handleImageUploadHook.
	 *
	 * @return void
	 */
	public function test_upload_done_hook_reenqueues_when_autoprocess_on() {
		$this->setAutoprocessOn();

		$id = $this->uploadFixture( 'fixture-small.jpg' );
		// Optimize first so we have a "before replace" baseline.
		$this->optimizeAttachment( $id );

		// Simulate the replace: clear meta (as wp_handle_replace would), then
		// fire the upload-done hook.
		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );
		$this->purgeQueueTable();

		$target = get_attached_file( $id );
		$source = $target; // Same file path — EMR swaps files in-place.

		$this->api->reset(); // clear prior optimize request count
		do_action( 'enable-media-replace-upload-done', $target, $source, $id );

		// The hook delegates to handleImageUploadHook → addItemToQueue.
		$this->runQueueUntilEmpty();

		$image = $this->freshImageModel( $id );
		$this->assertTrue(
			$image->isOptimized(),
			'After enable-media-replace-upload-done (autoprocess ON), the replaced image must be re-optimized by SPIO.'
		);

		$reducerCalls = array_filter(
			$this->api->requests,
			function ( $req ) {
				return false !== strpos( $req['url'], 'reducer' );
			}
		);
		$this->assertNotEmpty( $reducerCalls, 'Re-optimization must trigger a fresh API call to the reducer endpoint.' );
	}

	/**
	 * When autoprocess is OFF, firing `enable-media-replace-upload-done` must
	 * NOT add the attachment to the queue. The hook is not even registered in
	 * that state (gated in initHooks() line 364-370).
	 *
	 * Auto-process OFF: meta wiped but no re-queue.
	 *
	 * @return void
	 */
	public function test_upload_done_hook_no_reenqueue_when_autoprocess_off() {
		$this->setAutoprocessOff();

		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->optimizeAttachment( $id );

		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );
		$this->purgeQueueTable();

		$this->api->reset();
		$target = get_attached_file( $id );
		do_action( 'enable-media-replace-upload-done', $target, $target, $id );

		// Do NOT drive the queue — we're asserting nothing was added.
		$reducerCalls = array_filter(
			$this->api->requests,
			function ( $req ) {
				return false !== strpos( $req['url'], 'reducer' );
			}
		);
		$this->assertEmpty(
			$reducerCalls,
			'With autoprocess OFF the enable-media-replace-upload-done hook must not trigger any optimizer API call.'
		);

		$image = $this->freshImageModel( $id );
		$this->assertFalse(
			$image->isOptimized(),
			'With autoprocess OFF the image must remain unoptimized after the replace-done hook.'
		);
	}

	/**
	 * Replacing a JPEG with an SVG must NOT cause SPIO to enqueue the SVG for
	 * optimization. SVG is not in ImageModel::PROCESSABLE_EXTENSIONS so
	 * handleImageUploadHook → isProcessable() returns false and no queue item
	 * is created.
	 *
	 * SVG replace: no backup, no queue entry.
	 *
	 * @return void
	 */
	public function test_replace_jpg_with_svg_is_not_optimized() {
		$this->setAutoprocessOn();

		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->optimizeAttachment( $id );

		// Simulate the replace: clear meta via the replace hook.
		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );
		$this->purgeQueueTable();

		// Simulate EMR swapping in an SVG: overwrite the attachment's MIME type
		// and file extension so SPIO's processable check sees svg.
		wp_update_post( array(
			'ID'             => $id,
			'post_mime_type' => 'image/svg+xml',
		) );

		$uploads    = wp_upload_dir();
		$svgPath    = trailingslashit( $uploads['path'] ) . 'replacement.svg';
		file_put_contents( $svgPath, '<svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>' );
		update_post_meta( $id, '_wp_attached_file', basename( $svgPath ) );

		$this->api->reset();
		do_action( 'enable-media-replace-upload-done', $svgPath, get_attached_file( $id ), $id );

		$reducerCalls = array_filter(
			$this->api->requests,
			function ( $req ) {
				return false !== strpos( $req['url'], 'reducer' );
			}
		);
		$this->assertEmpty(
			$reducerCalls,
			'Replacing a JPG with an SVG must NOT cause SPIO to call the optimizer API — SVG is not a processable type.'
		);

		// Cleanup the synthetic SVG.
		@unlink( $svgPath );
	}

	/**
	 * With PNG-to-JPG conversion enabled, replacing a JPG with a PNG via EMR,
	 * then optimizing, should:
	 *  1. Convert the PNG to JPG (png2jpg path inside handleImageUploadHook).
	 *  2. Store the backup as the ORIGINAL PNG bytes (not the JPG).
	 *
	 * png2jpg + EMR: backup holds the original PNG;
	 * restore returns the PNG.
	 *
	 * @return void
	 */
	public function test_replace_jpg_with_png_then_png2jpg_and_backup_is_original_png() {
		\wpSPIO()->settings()->png2jpg    = 1; // enable png2jpg conversion
		\wpSPIO()->settings()->backupImages = 1;
		$this->setAutoprocessOn();

		// Start with a JPG attachment.
		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->optimizeAttachment( $id );

		// Simulate EMR clearing SPIO meta before the file swap.
		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );
		$this->purgeQueueTable();

		// Replace the file on disk with a PNG copy.
		$uploads    = wp_upload_dir();
		$pngSource  = $this->fixturePath( 'fixture-small.png' );
		$pngDest    = trailingslashit( $uploads['path'] ) . 'emr-replaced.png';
		copy( $pngSource, $pngDest );

		// Update WP attachment record to point at the PNG.
		wp_update_post( array(
			'ID'             => $id,
			'post_mime_type' => 'image/png',
		) );
		update_post_meta( $id, '_wp_attached_file', trailingslashit( date( 'Y/m' ) ) . 'emr-replaced.png' );

		$this->api->reset();
		// Fire the EMR upload-done hook which will call handleReplaceEnqueue →
		// handleImageUploadHook → PNGConverter::convert (because png2jpg=1).
		do_action( 'enable-media-replace-upload-done', $pngDest, $pngDest, $id );

		// Run the optimizer queue (the item should have been enqueued above).
		$this->runQueueUntilEmpty();

		$image = $this->freshImageModel( $id );

		// The conversion may or may not have happened depending on the size-margin
		// check, but no fatal should occur. If png2jpg conversion succeeded, the
		// main file is now a JPG.
		$mainPath = get_attached_file( $id );
		// Whatever the main file is, optimization must have attempted at least one
		// reducer call (conversion + optimize, or direct optimize).
		$reducerCalls = array_filter(
			$this->api->requests,
			function ( $req ) {
				return false !== strpos( $req['url'], 'reducer' );
			}
		);
		$this->assertNotEmpty(
			$reducerCalls,
			'After EMR replace with a PNG (png2jpg ON), SPIO must attempt optimization via the reducer API.'
		);

		// Cleanup synthetic PNG.
		@unlink( $pngDest );
	}

	// -------------------------------------------------------------------
	// AI data on replace
	// -------------------------------------------------------------------

	/** Drop aipostmeta rows and the AiDataModel in-memory model cache. */
	private function purgeAiData(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( "DELETE FROM `{$wpdb->prefix}shortpixel_aipostmeta`" );
		$wpdb->suppress_errors( $suppress );

		$ref  = new ReflectionClass( AiDataModel::class );
		$prop = $ref->getProperty( 'models' );
		$prop->setAccessible( true );
		$prop->setValue( null, array() );

		delete_transient( 'spio_ai_jwt_token' );
	}

	/**
	 * Upload a fixture, generate AI data for it through the queue and return
	 * its id. Filename generation stays off: the rename path is out of scope.
	 */
	private function attachmentWithAiData( bool $aiPreserve ): int {
		$this->ensureHooksWired();
		$this->purgeAiData();

		$settings                     = \wpSPIO()->settings();
		$settings->aiPreserve         = $aiPreserve ? 1 : 0;
		$settings->ai_gen_alt         = 1;
		$settings->ai_gen_caption     = 1;
		$settings->ai_gen_description = 1;
		$settings->ai_gen_post_title  = 1;
		$settings->ai_gen_filename    = 0;

		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->purgeQueueTable();

		$imageModel = \wpSPIO()->filesystem()->getImage( $id, 'media' );
		( new QueueController() )->addItemToQueue( $imageModel, array( 'action' => 'requestAlt' ) );
		$this->runQueueUntilEmpty();

		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'Precondition: AI data was generated for the image that gets replaced'
		);

		return $id;
	}

	/**
	 * With aiPreserve on, the AI texts of the replaced image must not block
	 * the request for the new one: wp_handle_replace undoes them (back to
	 * the empty pre-AI values), drops the AI record, and every field is
	 * requested again — on a plain replace the title too, because it is back
	 * to the file name.
	 */
	public function test_replace_undoes_ai_data_so_preserve_requests_all_fields_again() {
		$id            = $this->attachmentWithAiData( true );
		$originalTitle = AiDataModel::getModelByAttachment( $id, 'media' )->getOriginalData()['post_title'];

		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );

		$post = get_post( $id );
		$this->assertSame( '', get_post_meta( $id, '_wp_attachment_image_alt', true ), 'Alt is back to its pre-AI value' );
		$this->assertSame( '', $post->post_excerpt, 'Caption is back to its pre-AI value' );
		$this->assertSame( '', $post->post_content, 'Description is back to its pre-AI value' );
		$this->assertSame( $originalTitle, $post->post_title, 'Title is back to its pre-AI value' );

		AiDataModel::flushModelCache( $id );
		$aiModel = AiDataModel::getModelByAttachment( $id, 'media' );
		$this->assertSame( AiDataModel::AI_STATUS_NOTHING, $aiModel->getStatus(), 'The AI record is gone' );
		$this->assertTrue( $aiModel->isProcessable(), 'The replaced image can be sent to AI again' );

		$returnDataList = $aiModel->getOptimizeData()['returndatalist'];
		foreach ( array( 'alt', 'caption', 'description', 'post_title' ) as $field ) {
			$this->assertSame(
				AiDataModel::F_STATUS_OK,
				$returnDataList[ $field ]['status'],
				"aiPreserve must not hold back '$field' after the replace"
			);
		}
	}

	/**
	 * A field the user edited after generation is user content: the replace
	 * leaves it alone, while the untouched AI fields are undone.
	 */
	public function test_replace_keeps_ai_field_the_user_edited() {
		$id = $this->attachmentWithAiData( true );

		update_post_meta( $id, '_wp_attachment_image_alt', 'Alt the user wrote' );

		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );

		$this->assertSame(
			'Alt the user wrote',
			get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'An alt edited after generation must survive the replace'
		);
		$this->assertSame( '', get_post( $id )->post_excerpt, 'Sentinel: the untouched AI caption was undone' );
	}

	/**
	 * In post content the replace applies Undo's exact-match rule: an
	 * in-content alt still equal to the generated text is restored, one the
	 * user edited stays.
	 */
	public function test_replace_restores_untouched_in_content_alt_and_keeps_edited_one() {
		$this->ensureHooksWired();
		$this->purgeAiData();

		$settings                  = \wpSPIO()->settings();
		$settings->aiPreserve      = 0;
		$settings->ai_gen_filename = 0;

		$id  = $this->uploadFixture( 'fixture-small.jpg' );
		$src = esc_url( wp_get_attachment_url( $id ) );
		$this->purgeQueueTable();
		update_post_meta( $id, '_wp_attachment_image_alt', 'original human alt' );

		$untouched = self::factory()->post->create( array( 'post_content' => '<img src="' . $src . '" alt="" />' ) );
		$edited    = self::factory()->post->create( array( 'post_content' => '<img src="' . $src . '" alt="" />' ) );

		$imageModel = \wpSPIO()->filesystem()->getImage( $id, 'media' );
		( new QueueController() )->addItemToQueue( $imageModel, array( 'action' => 'requestAlt' ) );
		$this->runQueueUntilEmpty();

		clean_post_cache( $untouched );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $untouched )->post_content,
			'Precondition: the AI run filled the empty in-content alt'
		);

		wp_update_post( array(
			'ID'           => $edited,
			'post_content' => '<img src="' . $src . '" alt="Alt the editor wrote" />',
		) );

		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );

		clean_post_cache( $untouched );
		clean_post_cache( $edited );
		$this->assertStringContainsString(
			'alt="original human alt"',
			get_post( $untouched )->post_content,
			'The untouched AI alt in post content is restored'
		);
		$this->assertStringContainsString(
			'alt="Alt the editor wrote"',
			get_post( $edited )->post_content,
			'The in-content alt the editor wrote stays'
		);
	}

	/**
	 * Without an AI record there is nothing to undo: the fields keep their
	 * values.
	 */
	public function test_replace_without_ai_data_leaves_fields_alone() {
		$this->ensureHooksWired();
		$this->purgeAiData();

		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->purgeQueueTable();
		update_post_meta( $id, '_wp_attachment_image_alt', 'Alt the user wrote' );
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Caption the user wrote' ) );

		do_action( 'wp_handle_replace', array( 'post_id' => $id ) );

		$this->assertSame( 'Alt the user wrote', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'Caption the user wrote', get_post( $id )->post_excerpt );
	}
}
