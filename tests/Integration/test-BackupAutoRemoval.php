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

	/** @var string[] Symlinks created by the test, removed in tear_down. */
	private $createdLinks = array();

	/** @var string Folder below uploads, outside the backups, that symlinks point at. */
	private $outsideDir = '';

	public function tear_down() {
		foreach ( $this->createdLinks as $link ) {
			if ( is_link( $link ) ) {
				unlink( $link );
			}
		}
		$this->createdLinks = array();

		if ( '' !== $this->outsideDir && is_dir( $this->outsideDir ) ) {
			foreach ( glob( $this->outsideDir . '/*' ) ?: array() as $file ) {
				unlink( $file );
			}
			rmdir( $this->outsideDir );
			rmdir( dirname( $this->outsideDir ) );
		}
		$this->outsideDir = '';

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

	/**
	 * A month folder of the cutoff year that is older than the cutoff month
	 * and still holds backups is removed with them, without a PHP warning.
	 */
	public function test_month_folder_with_backups_before_the_cutoff_month_is_removed() {
		$cutoff = $this->enableAutoRemoval();
		$dir    = $this->makeBackupFolder( $cutoff['year'], $cutoff['month'] - 1, true );

		// SENTINEL: an old year next to it IS removed, so the removal runs and reaches this backup folder.
		$old_year = $this->makeBackupFolder( $cutoff['year'] - 2, 5, true );

		$errors = $this->runCronRemoval();

		$this->assertDirectoryDoesNotExist( $old_year, 'Sentinel: the removal ran.' );

		$this->assertDirectoryDoesNotExist( $dir, 'The old month folder is removed with its backups.' );
		$this->assertSame( array(), $this->rmdirWarningsFor( $dir, $errors ), 'No rmdir warning is raised for the folder.' );
	}

	/**
	 * When the backup folder of the uploads directory does not exist (no
	 * backup was made yet, or the folder was removed), the removal raises no
	 * "foreach() argument must be of type array|object, false given"
	 * warning (PHP 7.4 words it "Invalid argument supplied for foreach()").
	 */
	public function test_missing_backup_folder_raises_no_php_warning() {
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
		$this->assertSame( array(), array_values( preg_grep( $foreach_warning, $errors ) ), 'No foreach warning is raised for a missing backup folder.' );
	}

	// -------------------------------------------------------------------
	// Never outside the backups
	// -------------------------------------------------------------------

	/**
	 * Create a folder below uploads but outside the backups, standing in for
	 * the originals, with one file in it.
	 *
	 * getSubDirectories() answers a symlinked folder under the name of its
	 * target, so the target carries a year or month name, as the originals
	 * in uploads/<year>/<month> do: otherwise the walk skips it on its name
	 * alone and the test proves nothing.
	 *
	 * @param string $name Name of the folder, e.g. '2023' or '05'.
	 * @return string Path of the file.
	 */
	private function makeOutsideFile( string $name ): string {
		$upload           = wp_upload_dir();
		$this->outsideDir = trailingslashit( $upload['basedir'] ) . 'spio-autoremove-originals/' . $name;
		$this->assertTrue( wp_mkdir_p( $this->outsideDir ), 'Sentinel: the outside folder can be created.' );

		$file = $this->outsideDir . '/original.jpg';
		file_put_contents( $file, 'original' );
		return $file;
	}

	private function makeLink( string $target, string $link ): void {
		$this->assertTrue( wp_mkdir_p( dirname( $link ) ), 'Sentinel: the folder of the link can be created.' );
		$this->assertTrue( symlink( $target, $link ), 'Sentinel: the symlink can be created.' );
		$this->createdLinks[] = $link;
	}

	/** A month folder that is a symlink is not followed: the files it points at stay. */
	public function test_symlinked_month_folder_before_the_cutoff_month_is_not_followed() {
		$cutoff   = $this->enableAutoRemoval();
		$original = $this->makeOutsideFile( sprintf( '%02d', $cutoff['month'] - 1 ) );
		$link     = sprintf( '%s/%04d/%02d', $this->backupBase(), $cutoff['year'], $cutoff['month'] - 1 );
		$this->createdDirs[] = dirname( $link );
		$this->makeLink( $this->outsideDir, $link );

		$errors = $this->runCronRemoval();

		$this->assertFileExists( $original, 'The file behind the symlinked month is not removed.' );
		$this->assertSame( array(), $this->rmdirWarningsFor( $this->outsideDir, $errors ), 'No rmdir is tried on the link target.' );
	}

	/** A year folder that is a symlink is not followed: the files it points at stay. */
	public function test_symlinked_year_folder_before_the_cutoff_year_is_not_followed() {
		$cutoff   = $this->enableAutoRemoval();
		$original = $this->makeOutsideFile( sprintf( '%04d', $cutoff['year'] - 2 ) );
		$this->makeLink( $this->outsideDir, sprintf( '%s/%04d', $this->backupBase(), $cutoff['year'] - 2 ) );

		$this->runCronRemoval();

		$this->assertFileExists( $original, 'The file behind the symlinked year is not removed.' );
	}

	/** A symlink inside an old year folder is removed as a link; the files it points at stay. */
	public function test_symlink_inside_an_old_year_folder_is_removed_without_following_it() {
		$cutoff   = $this->enableAutoRemoval();
		$original = $this->makeOutsideFile( '05' );
		$dir      = $this->makeBackupFolder( $cutoff['year'] - 2, 5, true );
		$link     = $dir . '/linked';
		$this->makeLink( $this->outsideDir, $link );

		$this->runCronRemoval();

		$this->assertFileExists( $original, 'The file behind the symlink is not removed.' );
		$this->assertFalse( is_link( $link ), 'The symlink itself is removed.' );
		$this->assertDirectoryDoesNotExist( dirname( $dir ), 'The old year folder is gone.' );
	}

	/** An old month folder with an unexpected subfolder loses its files, keeps the subfolder, and raises no warning. */
	public function test_month_folder_with_a_subfolder_keeps_the_subfolder() {
		$cutoff = $this->enableAutoRemoval();
		$dir    = $this->makeBackupFolder( $cutoff['year'], $cutoff['month'] - 1, true );
		$sub    = $dir . '/extra';
		$this->assertTrue( wp_mkdir_p( $sub ), 'Sentinel: the subfolder can be created.' );
		file_put_contents( $sub . '/spio-autoremove-backup.jpg', 'backup' );
		array_unshift( $this->createdDirs, $sub );

		$errors = $this->runCronRemoval();

		$this->assertFileDoesNotExist( $dir . '/spio-autoremove-backup.jpg', 'The files of the month are removed.' );
		$this->assertFileExists( $sub . '/spio-autoremove-backup.jpg', 'The subfolder is not entered.' );
		$this->assertSame( array(), $this->rmdirWarningsFor( $dir, $errors ), 'No rmdir is tried on the non-empty month.' );
	}
}
