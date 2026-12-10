<?php
/**
 * Integration tests: Media File Renamer (MFR) hook touchpoints.
 *
 * Hook-level suite: MFR itself is not installed. simulateMfrRename()
 * replays what MFR does for one rename, in its order:
 *   1. rename each file on disk (main, unscaled original, each size) and
 *      fire `mfrh_path_renamed` after each one;
 *   2. save the new _wp_attached_file and attachment metadata;
 *   3. fire `mfrh_media_renamed`.
 *
 * Under test (class/external/MediaFileRenamer.php): the first
 * `mfrh_path_renamed` only takes a snapshot, `mfrh_media_renamed` moves
 * SPIO's backups and WebP/AVIF companions to the new names and records the
 * new webp/avif names in SPIO's meta.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\Backup\BackupController;

class MediaFileRenamerTest extends SPIO_IntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$settings             = \wpSPIO()->settings();
		$settings->createWebp = 1;
		$settings->createAvif = 1;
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
		return $attachment_id;
	}

	/**
	 * Record SPIO's files for an attachment, keyed by file key:
	 * backup path (own backup files only), webp path, avif path.
	 *
	 * @return array{backup: array<string,string>, webp: array<string,string>, avif: array<string,string>}
	 */
	private function spioFiles( int $attachment_id ): array {
		$model       = $this->freshImageModel( $attachment_id );
		$backupModel = BackupController::getBackupModel( $model );
		$all         = $model->getAllFiles();

		$result = array( 'backup' => array(), 'webp' => array(), 'avif' => array() );
		foreach ( $all['files'] as $key => $fileObj ) {
			$backupFile = $backupModel->getBackupFile( $fileObj );
			if ( is_object( $backupFile ) && $backupFile->exists() ) {
				$result['backup'][ $key ] = $backupFile->getFullPath();
			}
		}
		foreach ( array( 'webp', 'avif' ) as $type ) {
			foreach ( $all[ $type ] as $key => $fileObj ) {
				if ( is_object( $fileObj ) && $fileObj->exists() ) {
					$result[ $type ][ $key ] = $fileObj->getFullPath();
				}
			}
		}
		return $result;
	}

	/**
	 * Replay MFR's rename (engine.php rename()) of one attachment, in its order:
	 *   0. the `mfrh_allow_rename` filter, before any file work;
	 *   1. scaled only: the unscaled original is renamed to
	 *      `<new>-mfrh-original.<ext>`; the hook that follows carries the
	 *      MAIN paths, not the original's;
	 *   2. the main file is renamed to `<new>.<ext>` (no -scaled) + hook;
	 *   3. each size is renamed + hook;
	 *   4. _wp_attached_file and the metadata are saved;
	 *   5. MFR renames the main file's .webp/.avif itself (both
	 *      `name.webp` and `name.jpg.webp` forms) + hook per file;
	 *   6. `mfrh_media_renamed` fires $renamed_calls times (twice when the
	 *      guid is not one of the size URLs).
	 *
	 * @param int    $attachment_id Attachment to rename.
	 * @param string $new_base      New file base, without extension.
	 * @param int    $renamed_calls How often `mfrh_media_renamed` fires.
	 * @return string New main file path.
	 */
	private function simulateMfrRename( int $attachment_id, string $new_base, int $renamed_calls = 1 ): string {
		$meta      = wp_get_attachment_metadata( $attachment_id );
		$old_main  = get_attached_file( $attachment_id );
		$dir       = dirname( $old_main );
		$ext       = pathinfo( $old_main, PATHINFO_EXTENSION );
		$old_noext = pathinfo( $old_main, PATHINFO_FILENAME );
		$new_main  = $dir . '/' . $new_base . '.' . $ext;
		$post      = get_post( $attachment_id, ARRAY_A );

		$this->assertTrue( apply_filters( 'mfrh_allow_rename', true, $attachment_id, null ), 'Sentinel: the rename is allowed.' );

		$is_scaled = ! empty( $meta['original_image'] );
		if ( $is_scaled ) {
			$new_original = preg_replace( '/\-scaled$/', '', $new_base ) . '-mfrh-original.' . $ext;
			$this->assertTrue( rename( $dir . '/' . $meta['original_image'], $dir . '/' . $new_original ), 'Sentinel: MFR renames the original.' );
			do_action( 'mfrh_path_renamed', $post, $old_main, $new_main );
			$meta['original_image'] = $new_original;
		}

		$this->assertTrue( rename( $old_main, $new_main ), 'Sentinel: MFR renames the main file.' );
		do_action( 'mfrh_path_renamed', $post, $old_main, $new_main );
		$meta['file'] = _wp_relative_upload_path( $new_main );

		$size_old = $is_scaled ? preg_replace( '/\-scaled$/', '', $old_noext ) : $old_noext;
		$size_new = $is_scaled ? preg_replace( '/\-scaled$/', '', $new_base ) : $new_base;
		$handled  = array();
		foreach ( $meta['sizes'] as $size => $data ) {
			if ( in_array( $size, $handled, true ) ) {
				continue;
			}
			$old_file = $data['file'];
			$new_file = str_replace( $size_old, $size_new, $old_file );
			$this->assertTrue( rename( $dir . '/' . $old_file, $dir . '/' . $new_file ), "Sentinel: MFR renames size $size." );
			foreach ( $meta['sizes'] as $s => $d ) {
				if ( $d['file'] === $old_file ) {
					$meta['sizes'][ $s ]['file'] = $new_file;
					$handled[]                   = $s;
				}
			}
			do_action( 'mfrh_path_renamed', $post, $dir . '/' . $old_file, $dir . '/' . $new_file );
		}

		update_attached_file( $attachment_id, $new_main );
		wp_update_attachment_metadata( $attachment_id, $meta );

		foreach ( array( '.webp', '.avif' ) as $format ) {
			$alternatives = array(
				array( $dir . '/' . $old_noext . $format, $dir . '/' . $new_base . $format ),
				array( $old_main . $format, $new_main . $format ),
			);
			foreach ( $alternatives as list( $from, $to ) ) {
				if ( file_exists( $from ) && ! file_exists( $to ) ) {
					rename( $from, $to );
					do_action( 'mfrh_path_renamed', $post, $from, $to );
				}
			}
		}

		for ( $i = 0; $i < $renamed_calls; $i++ ) {
			do_action( 'mfrh_media_renamed', $post, $old_main, $new_main, false, 'manual' );
		}

		return $new_main;
	}

	/**
	 * Replay MFR's move (core.php move()) of one attachment to $new_dir:
	 * main file first + hook, then the original (same name) + hook, then
	 * each size + hook, then the metadata, then `mfrh_media_renamed`.
	 *
	 * MFR's own WebP/AVIF step in move() receives the new path relative to
	 * the uploads dir, so its rename normally fails and leaves the files in
	 * place; it is left out here.
	 */
	private function simulateMfrMove( int $attachment_id, string $new_dir ): string {
		$meta     = wp_get_attachment_metadata( $attachment_id );
		$old_main = get_attached_file( $attachment_id );
		$old_dir  = dirname( $old_main );
		$new_dir  = untrailingslashit( $new_dir );
		$new_main = $new_dir . '/' . basename( $old_main );
		$post     = get_post( $attachment_id, ARRAY_A );
		wp_mkdir_p( $new_dir );

		$files = array( basename( $old_main ) );
		if ( ! empty( $meta['original_image'] ) ) {
			$files[] = $meta['original_image'];
		}
		foreach ( $meta['sizes'] as $data ) {
			$files[] = $data['file'];
		}
		foreach ( array_unique( $files ) as $file ) {
			$this->assertTrue( rename( $old_dir . '/' . $file, $new_dir . '/' . $file ), "Sentinel: MFR moves $file." );
			do_action( 'mfrh_path_renamed', $post, $old_dir . '/' . $file, $new_dir . '/' . $file );
		}

		update_attached_file( $attachment_id, $new_main );
		$meta['file'] = _wp_relative_upload_path( $new_main );
		wp_update_attachment_metadata( $attachment_id, $meta );

		do_action( 'mfrh_media_renamed', $post, $old_main, $new_main, false, 'move' );
		return $new_main;
	}

	/** Assert every recorded old SPIO file moved to a file carrying $new_base under $expected_dir. */
	private function assertSpioFilesFollowed( array $before, array $after, string $new_base, string $label ): void {
		foreach ( array( 'backup', 'webp', 'avif' ) as $type ) {
			foreach ( $before[ $type ] as $key => $old_path ) {
				$this->assertFileDoesNotExist( $old_path, "$label: old $type for '$key' is gone." );
				$this->assertArrayHasKey( $key, $after[ $type ], "$label: $type for '$key' is found under the new name." );
				$this->assertStringStartsWith( $new_base, basename( $after[ $type ][ $key ] ), "$label: $type for '$key' carries the new name." );
				$this->assertFileExists( $after[ $type ][ $key ], "$label: new $type for '$key' exists." );
			}
		}
	}

	/** Assert SPIO's stored webp/avif names carry $new_base, for main and every size. */
	private function assertMetaNamesFollowed( int $attachment_id, string $new_base ): void {
		$model   = $this->freshImageModel( $attachment_id );
		$checked = 0;
		$items   = $model->get( 'thumbnails' );
		$items[] = $model;
		if ( $model->hasOriginal() ) {
			$items[] = $model->getOriginalFile();
		}
		foreach ( $items as $item ) {
			foreach ( array( 'webp', 'avif' ) as $type ) {
				$stored = $item->getMeta( $type );
				if ( empty( $stored ) || ! is_string( $stored ) ) {
					continue;
				}
				$checked++;
				$this->assertStringStartsWith( $new_base, $stored, "Stored $type name of " . $item->get( 'name' ) . ' carries the new name.' );
				$this->assertFileExists( $item->getFileDir()->getPath() . $stored, "Stored $type name of " . $item->get( 'name' ) . ' points at an existing file.' );
			}
		}
		$this->assertGreaterThan( 0, $checked, 'Sentinel: stored webp/avif names were checked.' );
	}

	/**
	 * A rename moves every own backup file and every WebP/AVIF companion to
	 * the new name, and SPIO's meta records the new companion names.
	 */
	public function test_rename_moves_backups_and_companions_and_updates_meta() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$before        = $this->spioFiles( $attachment_id );
		$this->assertNotEmpty( $before['backup'], 'Sentinel: the optimized image has backups.' );
		$this->assertNotEmpty( $before['webp'], 'Sentinel: the optimized image has WebP files.' );
		$this->assertNotEmpty( $before['avif'], 'Sentinel: the optimized image has AVIF files.' );

		$this->resetPluginSingletons();
		$new_base = 'mfr-' . strtolower( wp_generate_password( 6, false, false ) );
		$this->simulateMfrRename( $attachment_id, $new_base );

		$after = $this->spioFiles( $attachment_id );
		$this->assertSpioFilesFollowed( $before, $after, $new_base, 'Rename' );
		$this->assertMetaNamesFollowed( $attachment_id, $new_base );
		$this->assertTrue( $this->freshImageModel( $attachment_id )->isRestorable(), 'The renamed image can still be restored.' );
	}

	/**
	 * Scaled upload: the unscaled original (never passed by its key in the
	 * MFR paths) is paired by key, so its backup and companions follow too.
	 */
	public function test_rename_of_scaled_image_covers_the_unscaled_original() {
		$attachment_id = $this->optimizedAttachment( 'fixture-large.jpg' );
		$model         = $this->freshImageModel( $attachment_id );
		$this->assertTrue( $model->isScaled(), 'Sentinel: fixture-large.jpg is scaled.' );
		$original_key = $model->getImageKey( 'original' );

		$before = $this->spioFiles( $attachment_id );
		$this->assertArrayHasKey( $original_key, $before['backup'], 'Sentinel: the unscaled original has a backup.' );
		foreach ( array( 'webp', 'avif' ) as $type ) {
			$this->assertArrayHasKey( $model->getImageKey( 'main' ), $before[ $type ], "Sentinel: the main file has a $type." );
			$this->assertArrayHasKey( $original_key, $before[ $type ], "Sentinel: the unscaled original has a $type." );
		}

		$this->resetPluginSingletons();
		$new_base = 'mfr-scaled-' . strtolower( wp_generate_password( 6, false, false ) );
		$this->simulateMfrRename( $attachment_id, $new_base );

		$after = $this->spioFiles( $attachment_id );
		$this->assertSpioFilesFollowed( $before, $after, $new_base, 'Scaled rename' );
		$this->assertSame( $new_base . '-mfrh-original.jpg', basename( $after['backup'][ $original_key ] ), 'The original backup takes the new name MFR gives the original.' );
		$this->assertMetaNamesFollowed( $attachment_id, $new_base );
	}

	/**
	 * Single-file backup on a scaled image: the only backup belongs to the
	 * unscaled original, and it follows the rename.
	 */
	public function test_single_backup_of_scaled_image_follows_the_rename() {
		\wpSPIO()->settings()->singleFileBackup = true;
		$attachment_id = $this->optimizedAttachment( 'fixture-large.jpg' );
		$original_key  = $this->freshImageModel( $attachment_id )->getImageKey( 'original' );

		$before = $this->spioFiles( $attachment_id );
		$this->assertSame( array( $original_key ), array_keys( $before['backup'] ), 'Sentinel: only the original has a backup file.' );

		$this->resetPluginSingletons();
		$new_base = 'mfr-single-' . strtolower( wp_generate_password( 6, false, false ) );
		$this->simulateMfrRename( $attachment_id, $new_base );

		$after = $this->spioFiles( $attachment_id );
		$this->assertSpioFilesFollowed( $before, $after, $new_base, 'Single backup rename' );
		$this->assertTrue( $this->freshImageModel( $attachment_id )->isRestorable(), 'The renamed image can still be restored.' );
	}

	/**
	 * Single-file backup on a non-scaled image: the main file's backup
	 * follows the rename.
	 */
	public function test_single_backup_of_unscaled_image_follows_the_rename() {
		\wpSPIO()->settings()->singleFileBackup = true;
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$main_key      = $this->freshImageModel( $attachment_id )->getImageKey( 'main' );

		$before = $this->spioFiles( $attachment_id );
		$this->assertSame( array( $main_key ), array_keys( $before['backup'] ), 'Sentinel: only the main file has a backup file.' );

		$this->resetPluginSingletons();
		$new_base = 'mfr-single-' . strtolower( wp_generate_password( 6, false, false ) );
		$this->simulateMfrRename( $attachment_id, $new_base );

		$after = $this->spioFiles( $attachment_id );
		$this->assertSpioFilesFollowed( $before, $after, $new_base, 'Single backup rename' );
		$this->assertTrue( $this->freshImageModel( $attachment_id )->isRestorable(), 'The renamed image can still be restored.' );
	}

	/**
	 * `mfrh_media_renamed` firing twice for one rename does the work once
	 * and leaves the result intact.
	 */
	public function test_second_media_renamed_call_changes_nothing() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$before        = $this->spioFiles( $attachment_id );

		$this->resetPluginSingletons();
		$new_base = 'mfr-twice-' . strtolower( wp_generate_password( 6, false, false ) );
		$this->simulateMfrRename( $attachment_id, $new_base, 2 );

		$after = $this->spioFiles( $attachment_id );
		$this->assertSpioFilesFollowed( $before, $after, $new_base, 'Double hook' );
		$this->assertMetaNamesFollowed( $attachment_id, $new_base );
	}

	/**
	 * `mfrh_media_renamed` without any preceding `mfrh_path_renamed` (no
	 * snapshot) leaves SPIO's files and meta untouched.
	 */
	public function test_media_renamed_without_snapshot_does_nothing() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$before        = $this->spioFiles( $attachment_id );
		$meta_before   = $this->freshImageModel( $attachment_id )->getMeta( 'webp' );

		$this->resetPluginSingletons();
		$file = get_attached_file( $attachment_id );
		do_action( 'mfrh_media_renamed', get_post( $attachment_id, ARRAY_A ), $file, $file, false );

		$this->assertSame( $before, $this->spioFiles( $attachment_id ), 'SPIO files are unchanged.' );
		$this->assertSame( $meta_before, $this->freshImageModel( $attachment_id )->getMeta( 'webp' ), 'Stored webp name is unchanged.' );
	}

	/**
	 * Undo: renaming back to the original name returns every SPIO file to
	 * its original path.
	 */
	public function test_undo_returns_files_to_the_old_names() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$before        = $this->spioFiles( $attachment_id );
		$old_base      = pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME );

		$this->resetPluginSingletons();
		$this->simulateMfrRename( $attachment_id, 'mfr-undo-' . strtolower( wp_generate_password( 6, false, false ) ) );
		$this->resetPluginSingletons();
		$this->simulateMfrRename( $attachment_id, $old_base );

		$this->assertSame( $before, $this->spioFiles( $attachment_id ), 'After undo every SPIO file is back at its old path.' );
		$this->assertMetaNamesFollowed( $attachment_id, $old_base );
	}

	/**
	 * Move to another folder: backups land in the backup directory that
	 * mirrors the new folder, companions next to the moved files.
	 */
	public function test_move_to_another_folder_moves_backups_and_companions() {
		$attachment_id = $this->optimizedAttachment( 'fixture-small.jpg' );
		$before        = $this->spioFiles( $attachment_id );
		$base          = pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME );

		$uploads = wp_upload_dir();
		$new_dir = trailingslashit( $uploads['basedir'] ) . 'mfr-move-' . strtolower( wp_generate_password( 6, false, false ) );

		$this->resetPluginSingletons();
		$this->simulateMfrMove( $attachment_id, $new_dir );

		$after = $this->spioFiles( $attachment_id );
		$this->assertSpioFilesFollowed( $before, $after, $base, 'Move' );
		foreach ( array( 'webp', 'avif' ) as $type ) {
			foreach ( $after[ $type ] as $key => $path ) {
				$this->assertSame( $new_dir, dirname( $path ), "$type for '$key' sits in the new folder." );
			}
		}
		$backup_dir = \wpSPIO()->filesystem()->getBackupDirectory( \wpSPIO()->filesystem()->getFile( get_attached_file( $attachment_id ) ) );
		$this->assertNotFalse( $backup_dir, 'The backup directory for the new folder exists.' );
		foreach ( $after['backup'] as $key => $path ) {
			$this->assertSame( $backup_dir->getPath(), trailingslashit( dirname( $path ) ), "Backup for '$key' sits in the backup directory of the new folder." );
		}
		$this->assertMetaNamesFollowed( $attachment_id, $base );
	}
}
