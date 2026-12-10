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
	 * With single-file backup and a `-scaled` image, the only backup
	 * belongs to the unscaled original: the scaled main file has no backup
	 * file of its own. For the full size the editor gets the backup of the
	 * original, and no error is thrown.
	 */
	public function test_full_size_of_a_scaled_image_with_single_file_backup_is_the_backup_of_the_original() {
		$attachment_id = $this->optimizedAttachment( 'fixture-large.jpg', true );
		$file          = get_attached_file( $attachment_id );
		$this->assertStringEndsWith( '-scaled.jpg', $file, 'Sentinel: the image is scaled.' );

		$original = wp_get_original_image_path( $attachment_id );
		$this->assertNotSame( $file, $original, 'Sentinel: the image has an unscaled original.' );

		// SENTINEL: a thumbnail of the same image answers the given path.
		$this->assertSame( $file, $this->imageForEditor( $attachment_id, 'thumbnail' ), 'Sentinel: the thumbnail answers the given path.' );

		$thrown = null;
		$full   = null;
		try {
			$full = $this->imageForEditor( $attachment_id, 'full' );
		} catch ( \Error $error ) {
			$thrown = $error;
		}

		$this->assertNull( $thrown, 'Loading the full size throws no error.' );
		$this->assertIsString( $full, 'The editor gets a path.' );
		$this->assertStringContainsString( 'ShortpixelBackups', $full, 'The full size comes from the backup folder.' );
		$this->assertSame( basename( $original ), basename( $full ), 'It is the backup of the unscaled original.' );
		$this->assertFileExists( $full );
	}

	/**
	 * With single-file backup and a `-scaled` image whose only backup file
	 * (that of the unscaled original) is gone from disk, there is nothing
	 * to offer: the editor gets the path WordPress asked for, as a string,
	 * for the full size and for a thumbnail.
	 */
	public function test_scaled_image_with_single_file_backup_and_a_missing_backup_file_answers_the_given_path() {
		$attachment_id = $this->optimizedAttachment( 'fixture-large.jpg', true );
		$file          = get_attached_file( $attachment_id );
		$this->assertStringEndsWith( '-scaled.jpg', $file, 'Sentinel: the image is scaled.' );

		$backup = $this->imageForEditor( $attachment_id, 'full' );
		$this->assertIsString( $backup, 'Sentinel: the editor gets a path while the backup exists.' );
		$this->assertStringContainsString( 'ShortpixelBackups', $backup, 'Sentinel: that path is the backup.' );
		$this->assertFileExists( $backup, 'Sentinel: the backup is on disk.' );

		unlink( $backup );
		clearstatcache();
		$this->resetPluginSingletons();

		$this->assertSame( $file, $this->imageForEditor( $attachment_id, 'full' ), 'The full size answers the given path.' );
		$this->assertSame( $file, $this->imageForEditor( $attachment_id, 'thumbnail' ), 'The thumbnail answers the given path.' );
	}
}
