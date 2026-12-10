<?php
/**
 * Cross-plugin compatibility: Media File Renamer — real-plugin suite.
 *
 * Runs SPIO against the REAL Media File Renamer (MFR, free, wp.org),
 * downloaded and activated by bin/test.sh --compat. The tests call MFR's
 * own entry points — mfrh_rename(), Meow_MFRH_Core::undo(), mfrh_move() —
 * on images that SPIO optimized with a backup, WebP and AVIF, and check
 * that SPIO's files follow: the backup copies, the WebP/AVIF companions of
 * the main file, the unscaled original and every thumbnail, and the
 * webp/avif names in SPIO's image meta.
 *
 * Under test: class/external/MediaFileRenamer.php. Its hook-level
 * counterpart, which replays MFR's hooks without the plugin, is
 * tests/Integration/test-MediaFileRenamer.php.
 *
 * MFR only registers its automatic hooks (rename on upload, on title
 * change) for a logged-in administrator at `init`. No user is logged in
 * when the test install boots, so the plugin stays passive for the rest of
 * the compat run and only acts when a test calls it.
 *
 * Self-skips when MFR is not loaded.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\Backup\BackupController;

class CompatMediaFileRenamerTest extends SPIO_IntegrationTestCase {

	/** @var string[] Directories MFR's move() created outside uploads, removed in tear_down. */
	private $strayDirs = array();

	public function set_up() {
		if ( ! defined( 'MFRH_VERSION' ) || ! function_exists( 'mfrh_rename' ) ) {
			$this->markTestSkipped( 'Media File Renamer is not loaded — run bin/test.sh --compat.' );
		}
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$settings               = \wpSPIO()->settings();
		$settings->backupImages = 1;
		$settings->createWebp   = 1;
		$settings->createAvif   = 1;
	}

	public function tear_down() {
		foreach ( $this->strayDirs as $dir ) {
			$this->removeTree( $dir );
		}
		$this->strayDirs = array();
		parent::tear_down();
	}

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	/** Delete a directory tree the test created. */
	private function removeTree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir );
	}

	/** Fresh (uncached) image model for an attachment. */
	private function freshImageModel( int $attachment_id ) {
		$this->resetPluginSingletons();
		return \wpSPIO()->filesystem()->getMediaImage( $attachment_id, false );
	}

	/** Upload and optimize a fixture; returns the attachment id. */
	private function optimizedAttachment( string $fixture ): int {
		$attachment_id = $this->uploadFixture( $fixture );
		$this->optimizeAttachment( $attachment_id );
		$this->purgeQueueTable();
		$this->assertTrue( $this->freshImageModel( $attachment_id )->isOptimized(), 'Sentinel: the image is optimized.' );
		return $attachment_id;
	}

	/**
	 * SPIO's view of an attachment, per file key (main, original, each
	 * size): the file, its own backup file, and its WebP/AVIF companions
	 * as recorded in the meta and as found on disk.
	 *
	 * @return array<string, array{path: string, exists: bool, size: int, backup: string, webp_meta: string, webp_exists: bool, webp_path: string, avif_meta: string, avif_exists: bool, avif_path: string}>
	 */
	private function spioState( int $attachment_id ): array {
		$model       = $this->freshImageModel( $attachment_id );
		$backupModel = BackupController::getBackupModel( $model );

		$state = array();
		foreach ( $model->getAllFiles()['files'] as $key => $fileObj ) {
			$backupFile = $backupModel->getBackupFile( $fileObj );
			$webp       = $fileObj->getWebp();
			$avif       = $fileObj->getAvif();

			$state[ $key ] = array(
				'path'        => $fileObj->getFullPath(),
				'exists'      => $fileObj->exists(),
				'size'        => $fileObj->exists() ? (int) filesize( $fileObj->getFullPath() ) : -1,
				'backup'      => ( is_object( $backupFile ) && $backupFile->exists() ) ? $backupFile->getFullPath() : '',
				'webp_meta'   => (string) $fileObj->getMeta( 'webp' ),
				'webp_exists' => is_object( $webp ) && $webp->exists(),
				'webp_path'   => ( is_object( $webp ) && $webp->exists() ) ? $webp->getFullPath() : '',
				'avif_meta'   => (string) $fileObj->getMeta( 'avif' ),
				'avif_exists' => is_object( $avif ) && $avif->exists(),
				'avif_path'   => ( is_object( $avif ) && $avif->exists() ) ? $avif->getFullPath() : '',
			);
		}
		return $state;
	}

	/**
	 * Assert that nothing is left where SPIO's files were: every file,
	 * backup, WebP and AVIF path recorded in $state is gone.
	 */
	private function assertNothingLeftAt( array $state, string $label ): void {
		$checked = 0;
		foreach ( $state as $key => $file ) {
			foreach ( array( 'path', 'backup', 'webp_path', 'avif_path' ) as $what ) {
				if ( '' === $file[ $what ] ) {
					continue;
				}
				++$checked;
				$this->assertFileDoesNotExist( $file[ $what ], "$label: nothing is left at the old $key $what." );
			}
		}
		$this->assertGreaterThan( 0, $checked, 'Sentinel: old paths were checked.' );
	}

	/** File base of the attachment's files, without the `-scaled` suffix. */
	private function fileBase( int $attachment_id ): string {
		return preg_replace( '/-scaled$/', '', pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME ) );
	}

	/** A file base no other test or earlier run has used. */
	private function uniqueBase( string $prefix ): string {
		return $prefix . '-' . strtolower( wp_generate_password( 8, false, false ) );
	}

	/**
	 * Assert that SPIO's files are complete under the names in $state: every
	 * file exists, every key that had a backup, WebP or AVIF before still
	 * has it, and each of them carries $new_base.
	 */
	private function assertSpioFilesCarry( array $before, array $state, string $new_base, string $label ): void {
		$this->assertSame( array_keys( $before ), array_keys( $state ), "$label: the same files are known after the rename." );

		foreach ( $state as $key => $file ) {
			$this->assertTrue( $file['exists'], "$label: the $key file exists." );
			$this->assertStringStartsWith( $new_base, basename( $file['path'] ), "$label: the $key file carries the new name." );

			if ( '' !== $before[ $key ]['backup'] ) {
				$this->assertNotSame( '', $file['backup'], "$label: the $key backup is found." );
				$this->assertStringStartsWith( $new_base, basename( $file['backup'] ), "$label: the $key backup carries the new name." );
			}

			foreach ( array( 'webp', 'avif' ) as $type ) {
				if ( false === $before[ $key ][ $type . '_exists' ] ) {
					continue;
				}
				$this->assertStringStartsWith( $new_base, $file[ $type . '_meta' ], "$label: the $key $type name in the meta carries the new name." );
				$this->assertTrue( $file[ $type . '_exists' ], "$label: the $key $type file is found." );
			}
		}
	}

	/** Sentinel: the state has backups and WebP/AVIF companions to carry over. */
	private function assertHasCompanions( array $state, string $main_key ): void {
		$this->assertTrue( $state[ $main_key ]['webp_exists'], 'Sentinel: the main file has a WebP.' );
		$this->assertTrue( $state[ $main_key ]['avif_exists'], 'Sentinel: the main file has an AVIF.' );
		$this->assertGreaterThan( 1, count( $state ), 'Sentinel: the image has thumbnails.' );
		foreach ( $state as $key => $file ) {
			$this->assertTrue( $file['webp_exists'], "Sentinel: $key has a WebP." );
		}
	}

	/** Rename through MFR and assert that MFR itself reports the new file. */
	private function renameWithMfr( int $attachment_id, string $new_base ): void {
		$extension = pathinfo( get_attached_file( $attachment_id ), PATHINFO_EXTENSION );
		$result    = mfrh_rename( $attachment_id, $new_base . '.' . $extension );

		$this->assertIsArray( $result, 'Sentinel: MFR returned the post.' );
		$this->assertArrayNotHasKey( 'warning', $result, 'Sentinel: MFR did not refuse the rename.' );
		clean_post_cache( $attachment_id );
		$this->assertSame( $new_base . '.' . $extension, basename( get_attached_file( $attachment_id ) ), 'Sentinel: MFR renamed the attachment.' );
	}

	// -------------------------------------------------------------------
	// Rename
	// -------------------------------------------------------------------

	/**
	 * A rename carries the backups, the WebP/AVIF of the main file and of
	 * every thumbnail, and the names in SPIO's meta. Nothing is left under
	 * the old name, and the renamed image restores from its backups.
	 */
	public function test_rename_carries_backups_companions_and_meta() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$main_key      = $this->freshImageModel( $attachment_id )->getImageKey( 'main' );
		$before        = $this->spioState( $attachment_id );
		$this->assertHasCompanions( $before, $main_key );
		foreach ( $before as $key => $file ) {
			$this->assertNotSame( '', $file['backup'], "Sentinel: $key has its own backup." );
		}

		$new_base = $this->uniqueBase( 'mfr-compat' );
		$this->renameWithMfr( $attachment_id, $new_base );

		$after = $this->spioState( $attachment_id );
		$this->assertSpioFilesCarry( $before, $after, $new_base, 'Rename' );
		$this->assertNothingLeftAt( $before, 'Rename' );

		$this->assertTrue( $this->freshImageModel( $attachment_id )->restore(), 'The renamed image restores.' );
		$restored = $this->spioState( $attachment_id );
		foreach ( $restored as $key => $file ) {
			$this->assertGreaterThan( $after[ $key ]['size'], $file['size'], "The $key file is back to its original size." );
		}
	}

	/** MFR's undo returns the backups, the companions and the meta to the old names. */
	public function test_undo_returns_spio_files_to_the_old_names() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$old_base      = $this->fileBase( $attachment_id );
		$before        = $this->spioState( $attachment_id );

		$new_base = $this->uniqueBase( 'mfr-compat' );
		$this->renameWithMfr( $attachment_id, $new_base );
		$renamed = $this->spioState( $attachment_id );
		$this->assertNothingLeftAt( $before, 'Sentinel, rename' );

		$this->resetPluginSingletons();
		$this->assertIsArray( mfrh_get_instance()->undo( $attachment_id ), 'Sentinel: MFR undid the rename.' );
		clean_post_cache( $attachment_id );

		$after = $this->spioState( $attachment_id );
		$this->assertSpioFilesCarry( $before, $after, $old_base, 'Undo' );
		$this->assertNothingLeftAt( $renamed, 'Undo' );
	}

	/**
	 * With single-file backup the thumbnails have no backup file of their
	 * own. MFR's rename completes: the attachment points at the new file,
	 * the main backup and every WebP/AVIF follow.
	 */
	public function test_rename_completes_with_single_file_backup() {
		\wpSPIO()->settings()->singleFileBackup = true;
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$main_key      = $this->freshImageModel( $attachment_id )->getImageKey( 'main' );
		$before        = $this->spioState( $attachment_id );
		$this->assertHasCompanions( $before, $main_key );

		$with_backup = array_keys( array_filter( array_column( $before, 'backup' ) ) );
		$this->assertCount( 1, $with_backup, 'Sentinel: only one file has a backup file of its own.' );
		$this->assertNotSame( '', $before[ $main_key ]['backup'], 'Sentinel: it is the main file.' );

		$new_base = $this->uniqueBase( 'mfr-compat' );
		$this->renameWithMfr( $attachment_id, $new_base );

		$after = $this->spioState( $attachment_id );
		$this->assertSpioFilesCarry( $before, $after, $new_base, 'Single-file backup rename' );
		$this->assertNothingLeftAt( $before, 'Single-file backup rename' );

		$metadata = wp_get_attachment_metadata( $attachment_id );
		foreach ( $metadata['sizes'] as $size => $data ) {
			$this->assertStringStartsWith( $new_base, $data['file'], "MFR saved the new name of size $size." );
		}
	}

	/**
	 * A `-scaled` image: MFR renames the unscaled original to
	 * `<name>-mfrh-original`. Its backup and WebP/AVIF follow, and a restore
	 * brings the original back from that backup.
	 */
	public function test_rename_of_scaled_image_carries_the_unscaled_original() {
		$attachment_id = $this->optimizedAttachment( 'fixture-large.jpg' );
		$model         = $this->freshImageModel( $attachment_id );
		$this->assertTrue( $model->isScaled(), 'Sentinel: the image is scaled.' );
		$main_key     = $model->getImageKey( 'main' );
		$original_key = $model->getImageKey( 'original' );
		$before       = $this->spioState( $attachment_id );
		$this->assertHasCompanions( $before, $main_key );
		$this->assertNotSame( '', $before[ $original_key ]['backup'], 'Sentinel: the original has its own backup.' );

		$new_base = $this->uniqueBase( 'mfr-compat' );
		$this->renameWithMfr( $attachment_id, $new_base );

		$after = $this->spioState( $attachment_id );
		$this->assertSpioFilesCarry( $before, $after, $new_base, 'Scaled rename' );
		$this->assertStringContainsString( '-mfrh-original', basename( $after[ $original_key ]['path'] ), 'Sentinel: MFR gave the original its own name.' );
		$this->assertSame( basename( $after[ $original_key ]['path'] ), basename( $after[ $original_key ]['backup'] ), 'The backup of the original has the name of the original.' );
		$this->assertNothingLeftAt( $before, 'Scaled rename' );

		$this->assertTrue( $this->freshImageModel( $attachment_id )->restore(), 'The renamed image restores.' );
		$restored = $this->spioState( $attachment_id );
		$this->assertGreaterThan( $after[ $original_key ]['size'], $restored[ $original_key ]['size'], 'The unscaled original is back to its original size.' );
	}

	// -------------------------------------------------------------------
	// Move to another folder
	// -------------------------------------------------------------------

	/**
	 * Move an optimized image with MFR to a new uploads subfolder.
	 *
	 * @return array{0: int, 1: string, 2: array, 3: array, 4: string} id, new folder, state before, state after, main key.
	 */
	private function moveWithMfr(): array {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$main_key      = $this->freshImageModel( $attachment_id )->getImageKey( 'main' );
		$before        = $this->spioState( $attachment_id );
		$this->assertHasCompanions( $before, $main_key );

		$folder = $this->uniqueBase( 'spio-mfr-move' );
		// MFR resolves the main file's WebP/AVIF target against PHP's working directory.
		$this->strayDirs[] = getcwd() . '/' . $folder;

		$this->assertTrue( mfrh_move( $attachment_id, '/' . $folder ), 'Sentinel: MFR moved the attachment.' );
		clean_post_cache( $attachment_id );
		$this->assertSame( $folder, basename( dirname( get_attached_file( $attachment_id ) ) ), 'Sentinel: the attachment is in the new folder.' );

		return array( $attachment_id, $folder, $before, $this->spioState( $attachment_id ), $main_key );
	}

	/**
	 * A move to another folder carries every backup to the matching backup
	 * folder and the WebP/AVIF of every thumbnail to the new folder.
	 */
	public function test_move_carries_backups_and_thumbnail_companions() {
		list( , $folder, $before, $after, $main_key ) = $this->moveWithMfr();

		$this->assertSame( array_keys( $before ), array_keys( $after ), 'The same files are known after the move.' );
		foreach ( $after as $key => $file ) {
			$this->assertTrue( $file['exists'], "The $key file exists." );
			$this->assertSame( $folder, basename( dirname( $file['path'] ) ), "The $key file is in the new folder." );
			$this->assertNotSame( '', $file['backup'], "The $key backup is found." );
			$this->assertSame( $folder, basename( dirname( $file['backup'] ) ), "The $key backup is in the matching backup folder." );
			$this->assertFileDoesNotExist( $before[ $key ]['backup'], "The $key backup left the old backup folder." );

			if ( $key === $main_key ) {
				continue; // The main file's WebP/AVIF: upstream bug, see the pinned test below.
			}
			$this->assertTrue( $file['webp_exists'], "The $key WebP is found in the new folder." );
			$this->assertTrue( $file['avif_exists'], "The $key AVIF is found in the new folder." );
		}
	}

	/**
	 * Pins an UPSTREAM defect in Media File Renamer, not in SPIO: after
	 * MFR's move-to-another-folder, the WebP and AVIF of the MAIN file are
	 * gone from uploads, while SPIO's meta still names them. MFR's move()
	 * hands its own WebP/AVIF step the new path relative to the uploads dir,
	 * so PHP resolves it against the working directory and the two files
	 * land in `<working dir>/<folder>/`. When SPIO's work starts they are no
	 * longer next to the image. MFR's rename() passes the absolute path and
	 * works (see the rename tests above). SPIO deliberately has no
	 * workaround; the fix belongs in MFR's move().
	 * When a Media File Renamer release fixes it, this test fails (the suite
	 * downloads the latest stable release); flip it: the main file's WebP
	 * and AVIF are found in the new folder and nothing lands in the working
	 * directory.
	 */
	public function test_move_misplaces_the_main_webp_and_avif_pinned_for_deferred_fix() {
		list( , $folder, $before, $after, $main_key ) = $this->moveWithMfr();
		$stray_dir                                     = getcwd() . '/' . $folder;

		// SENTINEL: MFR put the two files below the working directory.
		$this->assertFileExists( $stray_dir . '/' . $before[ $main_key ]['webp_meta'], 'Sentinel: the main WebP landed below the working directory.' );
		$this->assertFileExists( $stray_dir . '/' . $before[ $main_key ]['avif_meta'], 'Sentinel: the main AVIF landed below the working directory.' );

		// THE PIN: SPIO no longer finds them, and its meta still names them.
		$this->assertFalse( $after[ $main_key ]['webp_exists'], 'Pinned: fixed? The main WebP is found in the new folder — flip this pin.' );
		$this->assertFalse( $after[ $main_key ]['avif_exists'], 'Pinned: fixed? The main AVIF is found in the new folder — flip this pin.' );
		$this->assertSame( $before[ $main_key ]['webp_meta'], $after[ $main_key ]['webp_meta'], 'Pinned: the meta still names the missing WebP.' );
		$this->assertSame( $before[ $main_key ]['avif_meta'], $after[ $main_key ]['avif_meta'], 'Pinned: the meta still names the missing AVIF.' );
	}
}
