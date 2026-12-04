<?php
/**
 * Integration tests: the image WordPress loads into its image editor.
 *
 * ImageEditorController::getImageForEditor() is hooked on the path
 * WordPress loads for the editor. For an optimized image with a backup it
 * answers the backup, so editing starts from the original pixels; without
 * a backup it answers the path WordPress asked for.
 *
 * The tests optimize real images in both backup modes — one backup file
 * per file, and single-file backup (thumbnails share the backup of the
 * main file; for a `-scaled` image the backup belongs to the unscaled
 * original) — and call the hook for the full size and for a thumbnail.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\ImageEditorController;

class ImageEditorBackupTest extends SPIO_IntegrationTestCase {

	/**
	 * Upload and optimize a fixture with backups on.
	 *
	 * @param string $fixture       Fixture file name.
	 * @param bool   $single_backup True for single-file backup.
	 * @return int Attachment id.
	 */
	private function optimizedAttachment( string $fixture, bool $single_backup ): int {
		$settings                   = \wpSPIO()->settings();
		$settings->backupImages     = 1;
		$settings->singleFileBackup = $single_backup;

		$attachment_id = $this->uploadFixture( $fixture );
		$this->optimizeAttachment( $attachment_id );
		$this->purgeQueueTable();
		$this->resetPluginSingletons();

		$model = \wpSPIO()->filesystem()->getMediaImage( $attachment_id, false );
		$this->assertTrue( $model->isOptimized(), 'Sentinel: the image is optimized.' );

		return $attachment_id;
	}

	/** Call the editor hook for one size. */
	private function imageForEditor( int $attachment_id, string $size ) {
		return ImageEditorController::getInstance()->getImageForEditor( get_attached_file( $attachment_id ), $attachment_id, $size );
	}

	/** With one backup per file, the editor gets the backup of the full size and of a thumbnail. */
	public function test_editor_gets_the_backup_with_a_backup_per_file() {
		$attachment_id = $this->optimizedAttachment( 'fixture-large.jpg', false );
		$file          = get_attached_file( $attachment_id );
		$this->assertStringEndsWith( '-scaled.jpg', $file, 'Sentinel: the image is scaled.' );

		$full      = $this->imageForEditor( $attachment_id, 'full' );
		$thumbnail = $this->imageForEditor( $attachment_id, 'thumbnail' );

		$this->assertStringContainsString( 'ShortpixelBackups', (string) $full, 'The full size comes from the backup folder.' );
		$this->assertSame( basename( $file ), basename( (string) $full ), 'It is the backup of the main file.' );
		$this->assertFileExists( $full );
		$this->assertStringContainsString( 'ShortpixelBackups', (string) $thumbnail, 'The thumbnail comes from the backup folder.' );
		$this->assertFileExists( $thumbnail );
	}

	/**
	 * With single-file backup and an image that is not scaled, the editor
	 * gets the backup of the full size; a thumbnail has no backup file of
	 * its own, so the editor gets the path WordPress asked for.
	 */
	public function test_editor_gets_the_backup_of_an_unscaled_image_with_single_file_backup() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg', true );
		$file          = get_attached_file( $attachment_id );

		$full      = $this->imageForEditor( $attachment_id, 'full' );
		$thumbnail = $this->imageForEditor( $attachment_id, 'thumbnail' );

		$this->assertStringContainsString( 'ShortpixelBackups', (string) $full, 'The full size comes from the backup folder.' );
		$this->assertFileExists( $full );
		$this->assertSame( $file, $thumbnail, 'A thumbnail without its own backup answers the given path.' );
	}

	/**
	 * Pins a known defect: with single-file backup, loading the full size
	 * of a `-scaled` image into the image editor is a fatal error ("Call
	 * to a member function getFullPath() on false"; PHP 7.4 says "on
	 * bool"). The only backup
	 * belongs to the unscaled original, so hasBackup() answers true for
	 * the scaled main file through that fallback, while getBackupFile()
	 * answers false because the main file has no backup file of its own;
	 * the 'full' branch uses the answer unchecked. The thumbnail branch
	 * checks is_object() first.
	 * @todo See ImageEditorController::getImageForEditor(): check the
	 *       backup file before using it, as the thumbnail branch does; for
	 *       a scaled image the backup of the original is the one to offer.
	 * When fixed, this test fails; flip it: no error is thrown and the
	 * editor gets an existing file.
	 */
	public function test_full_size_of_a_scaled_image_with_single_file_backup_is_a_fatal_error_pinned_for_deferred_fix() {
		$attachment_id = $this->optimizedAttachment( 'fixture-large.jpg', true );
		$this->assertStringEndsWith( '-scaled.jpg', get_attached_file( $attachment_id ), 'Sentinel: the image is scaled.' );

		// SENTINEL: a thumbnail of the same image loads without an error.
		$this->assertSame( get_attached_file( $attachment_id ), $this->imageForEditor( $attachment_id, 'thumbnail' ), 'Sentinel: the thumbnail answers the given path.' );

		$thrown = null;
		try {
			$this->imageForEditor( $attachment_id, 'full' );
		} catch ( \Error $error ) {
			$thrown = $error;
		}

		$this->assertInstanceOf( \Error::class, $thrown, 'Pinned: fixed? The editor gets an existing file and no error is thrown — flip this pin.' );
		// PHP 8 says "on false", PHP 7.4 "on bool".
		$this->assertMatchesRegularExpression( '/getFullPath\(\) on (false|bool)$/', $thrown->getMessage(), 'Pinned: the backup file is used without a check.' );
	}
}
