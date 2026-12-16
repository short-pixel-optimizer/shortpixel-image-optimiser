<?php
/**
 * Tests for paths on a PHP stream wrapper: how FileSystemController,
 * FileModel, DirectoryModel and UtilHelper::spNormalizePath() handle them.
 *
 * Two kinds of wrapper, both registered for real by SPIO_TestStreamWrapper
 * (tests/StreamWrapperTestDoubles.php) on a sandbox folder:
 *
 *   - a LOCAL wrapper (`spiovip://`, registered without flags), as the
 *     uploads folder on WordPress VIP (`vip://wp-content/uploads`). Such a
 *     path is a file system path: the models run PHP's file functions on it,
 *     through the wrapper.
 *   - a REMOTE wrapper (registered with STREAM_IS_URL), as the object-storage
 *     wrappers of the offloaders: Human Made S3-Uploads (`s3://`), WP Offload
 *     Media (`s3<region>://`, `gs<region>://`), Google Cloud Storage (`gs://`).
 *     Such a path stays a URL: FileModel makes it a virtual file, asks the
 *     offloader through `shortpixel/image/urltopath`, and does not touch the
 *     wrapper at all. On a real remote wrapper every file function is an HTTP
 *     request; the virtual handling exists to prevent those.
 *
 * A local wrapper listed by `shortpixel/filesystem/remote_stream_schemes`
 * (Offloader adds the scheme of a detected offloader's uploads folder there)
 * is handled as remote too.
 *
 * Every test works in its own sandbox under the system temp dir, removed in
 * tear_down(); the wrappers are unregistered and the filters a test adds are
 * removed there too.
 *
 * @package Shortpixel_Image_Optimiser
 */

require_once dirname( __DIR__ ) . '/StreamWrapperTestDoubles.php';

use ShortPixel\Helper\UtilHelper;
use ShortPixel\Model\File\DirectoryModel;
use ShortPixel\Model\File\FileModel;

class StreamWrapperPathsTest extends WP_UnitTestCase {

	/** Local wrapper, as vip://. */
	const LOCAL = 'spiovip';

	/** The uploads month folder on the local wrapper. */
	const LOCAL_FOLDER = 'spiovip://wp-content/uploads/2026/12';

	/** @var string Sandbox directory behind the wrappers. */
	private $sandbox;

	/** @var array Filters added by the test: array( hook, callback, priority ). */
	private $added_filters = array();

	public function set_up() {
		parent::set_up();
		$this->sandbox = sys_get_temp_dir() . '/spio-streamwrapper-' . uniqid();
		mkdir( $this->sandbox . '/wp-content/uploads/2026/12', 0755, true );
		file_put_contents( $this->sandbox . '/wp-content/uploads/2026/12/image.jpg', 'not-really-a-jpeg' );
	}

	public function tear_down() {
		foreach ( $this->added_filters as $filter ) {
			remove_filter( $filter[0], $filter[1], $filter[2] );
		}
		$this->added_filters = array();
		SPIO_TestStreamWrapper::unregister();
		if ( is_dir( $this->sandbox ) ) {
			$this->recursive_rmdir( $this->sandbox );
		}
		parent::tear_down();
	}

	private function recursive_rmdir( $dir ) {
		foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $name ) {
			$entry = $dir . '/' . $name;
			if ( is_dir( $entry ) ) {
				$this->recursive_rmdir( $entry );
			} else {
				unlink( $entry );
			}
		}
		rmdir( $dir );
	}

	private function add_test_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		add_filter( $hook, $callback, $priority, $args );
		$this->added_filters[] = array( $hook, $callback, $priority );
	}

	private function register_local() {
		SPIO_TestStreamWrapper::register( self::LOCAL, $this->sandbox );
		$this->assertTrue( wp_is_stream( self::LOCAL_FOLDER ), 'Precondition: WordPress knows the path as a stream.' );
		$this->assertTrue( stream_is_local( self::LOCAL_FOLDER ), 'Precondition: the wrapper is local.' );
		$this->assertTrue( is_file( self::LOCAL_FOLDER . '/image.jpg' ), 'Precondition: PHP sees the file through the wrapper.' );
	}

	private function register_remote( $scheme ) {
		SPIO_TestStreamWrapper::register( $scheme, $this->sandbox, true );
		$path = $scheme . '://wp-content/uploads/2026/12/image.jpg';
		$this->assertTrue( wp_is_stream( $path ), 'Precondition: WordPress knows the path as a stream.' );
		$this->assertFalse( stream_is_local( $path ), 'Precondition: the wrapper is registered with STREAM_IS_URL.' );
		SPIO_TestStreamWrapper::$calls = 0;
		return $path;
	}

	/*
	 * FileSystemController::pathIsUrl() / isStreamWrapperPath()
	 */

	public function test_local_wrapper_path_is_a_file_system_path() {
		$this->register_local();
		$fs = \wpSPIO()->filesystem();

		$this->assertTrue( $fs->isStreamWrapperPath( self::LOCAL_FOLDER . '/image.jpg' ) );
		$this->assertFalse( $fs->pathIsUrl( self::LOCAL_FOLDER . '/image.jpg' ) );
	}

	/**
	 * Human Made S3-Uploads registers `s3`, the AWS SDK and Google Cloud
	 * Storage `s3` / `gs`, WP Offload Media `s3<region>` / `gs<region>`: all
	 * with STREAM_IS_URL.
	 *
	 * @dataProvider remote_scheme_provider
	 */
	public function test_remote_wrapper_path_stays_a_url( $scheme ) {
		$path = $this->register_remote( $scheme );
		$fs   = \wpSPIO()->filesystem();

		$this->assertFalse( $fs->isStreamWrapperPath( $path ) );
		$this->assertTrue( $fs->pathIsUrl( $path ) );
	}

	public function remote_scheme_provider() {
		return array(
			's3 (S3-Uploads, AWS SDK)'      => array( 's3' ),
			'gs (Google Cloud Storage)'     => array( 'gs' ),
			's3<region> (WP Offload Media)' => array( 's3euwest1' ),
			'gs<region> (WP Offload Media)' => array( 'gseuropewest1' ),
		);
	}

	public function test_unregistered_scheme_stays_a_url() {
		$path = 'spionotregistered://bucket/image.jpg';
		$this->assertFalse( wp_is_stream( $path ), 'Precondition: no wrapper is registered for the scheme.' );

		$this->assertTrue( \wpSPIO()->filesystem()->pathIsUrl( $path ) );
	}

	public function test_local_wrapper_listed_as_remote_scheme_stays_a_url() {
		$this->register_local();
		$this->add_test_filter(
			'shortpixel/filesystem/remote_stream_schemes',
			function ( $schemes ) {
				$schemes[] = 'SPIOVIP'; // Compared case-insensitively.
				return $schemes;
			}
		);

		$this->assertTrue( \wpSPIO()->filesystem()->pathIsUrl( self::LOCAL_FOLDER . '/image.jpg' ) );
	}

	public function test_http_url_stays_a_url_when_its_wrapper_is_registered() {
		$this->assertTrue( wp_is_stream( 'https://example.com/image.jpg' ), 'Precondition: PHP registers https.' );

		$this->assertTrue( \wpSPIO()->filesystem()->pathIsUrl( 'https://example.com/image.jpg' ) );
	}

	/*
	 * UtilHelper::spNormalizePath()
	 */

	public function test_normalize_keeps_the_scheme_of_a_local_wrapper_path() {
		$this->register_local();

		$this->assertSame(
			self::LOCAL_FOLDER . '/image.jpg',
			UtilHelper::spNormalizePath( 'spiovip://wp-content//uploads/./2026/12/image.jpg' )
		);
	}

	/*
	 * FileModel on a local wrapper
	 */

	public function test_file_on_local_wrapper_is_a_real_file() {
		$this->register_local();
		$file = new FileModel( self::LOCAL_FOLDER . '/image.jpg' );

		$this->assertFalse( $file->is_virtual() );
		$this->assertTrue( $file->exists() );
		$this->assertSame( self::LOCAL_FOLDER . '/image.jpg', $file->getFullPath() );
		$this->assertSame( 'image.jpg', $file->getFileName() );
		$this->assertSame( 'jpg', $file->getExtension() );
		$this->assertTrue( $file->is_streamwrapper() );
	}

	public function test_debuginfo_lists_is_streamwrapper_after_is_virtual() {
		$this->register_local();
		$info = ( new FileModel( self::LOCAL_FOLDER . '/image.jpg' ) )->__debugInfo();
		$keys = array_keys( $info );

		$this->assertSame( array_search( 'is_virtual', $keys, true ) + 1, array_search( 'is_streamwrapper', $keys, true ) );
		$this->assertFalse( $info['is_virtual'] );
		$this->assertTrue( $info['is_streamwrapper'] );
	}

	public function test_plain_local_file_is_not_a_streamwrapper_file() {
		$file = new FileModel( $this->sandbox . '/wp-content/uploads/2026/12/image.jpg' );

		$this->assertTrue( $file->exists(), 'Precondition: the file is there.' );
		$this->assertFalse( $file->is_streamwrapper() );
	}

	public function test_missing_file_on_local_wrapper_does_not_exist() {
		$this->register_local();
		$file = new FileModel( self::LOCAL_FOLDER . '/missing.jpg' );

		$this->assertFalse( $file->is_virtual() );
		$this->assertFalse( $file->exists() );
		$this->assertSame( self::LOCAL_FOLDER . '/missing.jpg', $file->getFullPath() );
	}

	public function test_file_on_local_wrapper_copies_moves_and_deletes() {
		$this->register_local();
		$source = new FileModel( self::LOCAL_FOLDER . '/image.jpg' );
		$copy   = new FileModel( self::LOCAL_FOLDER . '/copy.jpg' );
		$moved  = new FileModel( self::LOCAL_FOLDER . '/moved.jpg' );

		$this->assertTrue( $source->copy( $copy ), 'copy()' );
		$this->assertFileExists( SPIO_TestStreamWrapper::path( self::LOCAL_FOLDER . '/copy.jpg' ) );

		$this->assertTrue( $copy->move( $moved ), 'move()' );
		$this->assertFileDoesNotExist( SPIO_TestStreamWrapper::path( self::LOCAL_FOLDER . '/copy.jpg' ) );
		$this->assertFileExists( SPIO_TestStreamWrapper::path( self::LOCAL_FOLDER . '/moved.jpg' ) );

		$this->assertTrue( $moved->delete(), 'delete()' );
		$this->assertFileDoesNotExist( SPIO_TestStreamWrapper::path( self::LOCAL_FOLDER . '/moved.jpg' ) );
	}

	/*
	 * DirectoryModel on a local wrapper
	 */

	public function test_directory_on_local_wrapper_keeps_its_path_and_exists() {
		$this->register_local();
		$dir = new DirectoryModel( self::LOCAL_FOLDER );

		$this->assertNotTrue( $dir->is_virtual() ); // Null when the directory was never marked virtual.
		$this->assertSame( self::LOCAL_FOLDER . '/', $dir->getPath() );
		$this->assertTrue( $dir->exists() );
	}

	public function test_missing_directory_on_local_wrapper_is_created_by_check() {
		$this->register_local();
		$dir = new DirectoryModel( self::LOCAL_FOLDER . '/new' );

		// Before check(): with a path off the wrapper, check() would create that folder relative to the working directory.
		$this->assertSame( self::LOCAL_FOLDER . '/new/', $dir->getPath(), 'The folder keeps its wrapper path.' );
		$this->assertFalse( $dir->exists(), 'A missing folder on the wrapper does not exist.' );
		$this->assertTrue( $dir->check() );
		$this->assertDirectoryExists( SPIO_TestStreamWrapper::path( self::LOCAL_FOLDER . '/new' ) );
	}

	/*
	 * FileModel / DirectoryModel on a remote wrapper
	 */

	/**
	 * The offloader answers `shortpixel/image/urltopath` (VirtualFileSystem
	 * answers VIRTUAL_STATELESS for S3-Uploads); the wrapper is never called.
	 *
	 * @dataProvider remote_scheme_provider
	 */
	public function test_file_on_remote_wrapper_is_virtual_and_never_probed( $scheme ) {
		$path  = $this->register_remote( $scheme );
		$asked = array();
		$this->add_test_filter(
			'shortpixel/image/urltopath',
			function ( $bool, $url ) use ( &$asked ) {
				$asked[] = $url;
				return FileModel::$VIRTUAL_STATELESS;
			},
			10,
			2
		);

		$file = new FileModel( $path );

		$this->assertTrue( $file->is_virtual() );
		$this->assertFalse( $file->is_streamwrapper(), 'A remote wrapper path is virtual, not a stream wrapper file.' );
		$this->assertSame( array( $path ), $asked, 'The offloader is asked about the path.' );
		$this->assertTrue( $file->exists() );
		$this->assertTrue( $file->is_writable() );
		$this->assertSame( $path, $file->getFullPath() );
		$this->assertSame( 0, SPIO_TestStreamWrapper::$calls, 'No file function ran on the remote wrapper.' );
	}

	public function test_file_on_remote_wrapper_nobody_answers_for_does_not_exist() {
		$path = $this->register_remote( 's3' );

		$file = new FileModel( $path );

		$this->assertTrue( $file->is_virtual() );
		$this->assertFalse( $file->exists() );
		$this->assertSame( 0, SPIO_TestStreamWrapper::$calls, 'No file function ran on the remote wrapper.' );
	}

	public function test_directory_on_remote_wrapper_is_virtual_and_keeps_its_scheme() {
		$path = $this->register_remote( 's3' );

		$dir = new DirectoryModel( dirname( $path ) );

		$this->assertTrue( $dir->is_virtual() );
		$this->assertSame( 's3://wp-content/uploads/2026/12/', $dir->getPath() );
		$this->assertSame( 0, SPIO_TestStreamWrapper::$calls, 'No file function ran on the remote wrapper.' );
	}
}
