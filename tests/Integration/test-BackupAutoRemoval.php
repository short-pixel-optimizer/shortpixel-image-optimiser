<?php
/**
 * Integration tests: automatic removal of old local backups.
 *
 * LocalBackupController::autoRemoveBackups() runs from the daily cron when
 * "automatically remove backups" is on. It walks the backup folder of the
 * uploads directory (`<backup root>/<uploads path>/<year>/<month>/`) and
 * removes what is older than the retention period: whole year folders
 * before the cutoff year, and the month folders of the cutoff year before
 * the cutoff month.
 *
 * The tests build such folders by hand, with a file in them, run the real
 * cron entry point and look at what is left on disk and at the PHP
 * warnings raised.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\Backup\BackupController;

class BackupAutoRemovalTest extends SPIO_IntegrationTestCase {

	/** @var string[] Folders created by the test, removed in tear_down. */
	private $createdDirs = array();

	/** @var array{0: string, 1: string}|null Backup folder moved away by the test and its temporary place. */
	private $movedBase = null;

	public function tear_down() {
		if ( is_array( $this->movedBase ) && is_dir( $this->movedBase[1] ) && ! is_dir( $this->movedBase[0] ) ) {
			rename( $this->movedBase[1], $this->movedBase[0] );
		}
		$this->movedBase = null;

		foreach ( $this->createdDirs as $dir ) {
			if ( is_dir( $dir ) ) {
				foreach ( glob( $dir . '/spio-autoremove-*' ) ?: array() as $file ) {
					unlink( $file );
				}
				@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- left in place when other files are in it.
			}
		}
		$this->createdDirs = array();
		parent::tear_down();
	}

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	/** The backup folder of the uploads directory, without trailing slash. */
	private function backupBase(): string {
		$relative = \wpSPIO()->filesystem()->getWPUploadBase()->getRelativePath();
		return rtrim( SHORTPIXEL_BACKUP_FOLDER, '/' ) . '/' . trim( $relative, '/' );
	}

	/**
	 * Turn automatic removal on with a retention period whose cutoff month
	 * is not January, so the cutoff year has an older month to remove.
	 *
	 * The cutoff is "now, minus the period, minus one more month" (see
	 * LocalBackupController::getPeriodAr()). The three periods tried give
	 * three different cutoff months, so at most one of them is January.
	 *
	 * @return array{year: int, month: int} Cutoff year and month.
	 */
	private function enableAutoRemoval(): array {
		$periods = array(
			'month'  => 'P1M',
			'3month' => 'P3M',
			'6month' => 'P6M',
		);

		foreach ( $periods as $period => $interval ) {
			$cutoff = ( new \DateTime() )->sub( new \DateInterval( $interval ) )->sub( new \DateInterval( 'P1M' ) );
			if ( (int) $cutoff->format( 'm' ) > 1 ) {
				$settings                          = \wpSPIO()->settings();
				$settings->backupImages            = 1;
				$settings->autoRemoveBackups       = 1;
				$settings->autoRemoveBackupsPeriod = $period;

				return array(
					'year'  => (int) $cutoff->format( 'Y' ),
					'month' => (int) $cutoff->format( 'm' ),
				);
			}
		}

		$this->fail( 'No retention period gives a cutoff month after January.' );
	}

	/**
	 * Create a backup folder for a year and month, optionally with a file.
	 *
	 * @return string Path of the folder.
	 */
	private function makeBackupFolder( int $year, int $month, bool $with_file ): string {
		$dir = sprintf( '%s/%04d/%02d', $this->backupBase(), $year, $month );
		$this->assertTrue( wp_mkdir_p( $dir ), 'Sentinel: the backup folder can be created.' );
		$this->createdDirs[] = $dir;
		$this->createdDirs[] = dirname( $dir );

		if ( $with_file ) {
			file_put_contents( $dir . '/spio-autoremove-backup.jpg', 'backup' );
		}
		return $dir;
	}

	/**
	 * Run the cron entry point and collect the PHP notices and warnings it raises.
	 *
	 * @return string[] The messages raised.
	 */
	private function runCronRemoval(): array {
		$controller = BackupController::getBackupController();
		$this->assertInstanceOf( \ShortPixel\Controller\Backup\LocalBackupController::class, $controller, 'Sentinel: local backups are in use.' );

		$errors = array();
		set_error_handler(
			function ( $errno, $errstr, $errfile, $errline ) use ( &$errors ) {
				$errors[] = $errstr . ' @ ' . basename( $errfile ) . ':' . $errline;
				return true;
			}
		);
		try {
			$controller->cronRemoveBackups();
		} finally {
			restore_error_handler();
		}
		return $errors;
	}

	/**
	 * The "Directory not empty" warnings raised for one folder. Other old
	 * folders of the test install may raise their own; they do not count.
	 *
	 * @param string   $dir    Folder to look for.
	 * @param string[] $errors Messages from runCronRemoval().
	 * @return string[]
	 */
	private function rmdirWarningsFor( string $dir, array $errors ): array {
		$pattern = '#rmdir\(' . preg_quote( rtrim( $dir, '/' ), '#' ) . '/?\): Directory not empty#';
		return array_values( preg_grep( $pattern, $errors ) );
	}

	// -------------------------------------------------------------------
	// What is removed and what is kept
	// -------------------------------------------------------------------

	/** A year folder before the cutoff year is removed with everything in it. */
	public function test_year_folder_before_the_cutoff_year_is_removed_with_its_files() {
		$cutoff = $this->enableAutoRemoval();
		$dir    = $this->makeBackupFolder( $cutoff['year'] - 2, 5, true );

		$this->runCronRemoval();

		$this->assertDirectoryDoesNotExist( $dir, 'The month folder of the old year is gone.' );
		$this->assertDirectoryDoesNotExist( dirname( $dir ), 'The old year folder is gone.' );
	}

	/** The folder of the cutoff month itself is kept, with its files. */
	public function test_folder_of_the_cutoff_month_is_kept() {
		$cutoff = $this->enableAutoRemoval();
		$dir    = $this->makeBackupFolder( $cutoff['year'], $cutoff['month'], true );

		$this->runCronRemoval();

		$this->assertFileExists( $dir . '/spio-autoremove-backup.jpg', 'The backup of the cutoff month is kept.' );
	}

	/** An EMPTY month folder of the cutoff year, before the cutoff month, is removed. */
	public function test_empty_month_folder_before_the_cutoff_month_is_removed() {
		$cutoff = $this->enableAutoRemoval();
		$dir    = $this->makeBackupFolder( $cutoff['year'], $cutoff['month'] - 1, false );

		$errors = $this->runCronRemoval();

		$this->assertDirectoryDoesNotExist( $dir, 'The empty month folder is gone.' );
		$this->assertSame( array(), $this->rmdirWarningsFor( $dir, $errors ), 'No rmdir warning is raised for the empty folder.' );
	}

	// -------------------------------------------------------------------
	// Pinned
	// -------------------------------------------------------------------

	/**
	 * Pins a known defect: a month folder of the cutoff year that is older
	 * than the cutoff month and still holds backups is not removed.
	 * checkRemoveMonth() calls DirectoryModel::delete(), a plain rmdir(),
	 * which only removes an empty folder; PHP raises "Directory not empty"
	 * on every cron run and the backups stay until their whole year is
	 * before the cutoff year. Year folders are removed with
	 * recursiveDelete().
	 * @todo See LocalBackupController::checkRemoveMonth(): remove the month
	 *       folder with its contents (recursiveDelete()).
	 * When fixed, this test fails; flip it: the folder and its file are
	 * gone and no warning is raised.
	 */
	public function test_month_folder_with_backups_before_the_cutoff_month_is_not_removed_pinned_for_deferred_fix() {
		$cutoff = $this->enableAutoRemoval();
		$dir    = $this->makeBackupFolder( $cutoff['year'], $cutoff['month'] - 1, true );

		// SENTINEL: an old year next to it IS removed, so the removal runs and reaches this backup folder.
		$old_year = $this->makeBackupFolder( $cutoff['year'] - 2, 5, true );

		$errors = $this->runCronRemoval();

		$this->assertDirectoryDoesNotExist( $old_year, 'Sentinel: the removal ran.' );

		$this->assertFileExists( $dir . '/spio-autoremove-backup.jpg', 'Pinned: fixed? The old month folder is removed with its backups — flip this pin.' );
		$this->assertCount( 1, $this->rmdirWarningsFor( $dir, $errors ), 'Pinned: PHP raises "Directory not empty" for the folder.' );
	}

	/**
	 * Pins a known defect: when the backup folder of the uploads directory
	 * does not exist (no backup was made yet, or the folder was removed) or
	 * cannot be read, the removal raises "foreach() argument must be of type
	 * array|object, false given" on every cron run (PHP 7.4 words it
	 * "Invalid argument supplied for foreach()").
	 * DirectoryModel::getSubDirectories() answers false for such a folder
	 * and autoRemoveBackups() loops over the answer unchecked.
	 * @todo See LocalBackupController::autoRemoveBackups(): return when
	 *       getSubDirectories() does not answer an array (the same call on
	 *       a year folder is unchecked too).
	 * When fixed, this test fails; flip it: no warning is raised.
	 */
	public function test_missing_backup_folder_raises_a_php_warning_pinned_for_deferred_fix() {
		$this->enableAutoRemoval();
		$base = $this->backupBase();

		if ( is_dir( $base ) ) {
			$this->movedBase = array( $base, $base . '-spio-autoremove-moved' );
			$this->assertTrue( rename( $base, $this->movedBase[1] ), 'Sentinel: the backup folder is moved away.' );
		}
		$this->assertDirectoryDoesNotExist( $base, 'Sentinel: the site has no backup folder for uploads.' );

		$errors = $this->runCronRemoval();

		// PHP 8 and PHP 7.4 word the same warning differently.
		$foreach_warning = '/foreach\(\) argument must be of type array\|object, false given|Invalid argument supplied for foreach\(\)/';
		$this->assertCount( 1, preg_grep( $foreach_warning, $errors ), 'Pinned: fixed? No warning is raised for a missing backup folder — flip this pin.' );
	}
}
