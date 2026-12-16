<?php
/**
 * Tests for Offloader::addUploadsStreamScheme(), the
 * `shortpixel/filesystem/remote_stream_schemes` callback Offloader::load()
 * adds when it detects a virtual-filesystem offloader (Stack, S3-Uploads,
 * InfiniteUploads).
 *
 * It marks the scheme of the uploads folder as remote, so the offloader's
 * paths stay virtual files even when its stream wrapper is registered
 * without STREAM_IS_URL. The wrapper is registered for real by
 * SPIO_TestStreamWrapper (tests/StreamWrapperTestDoubles.php), as a LOCAL
 * wrapper: the case STREAM_IS_URL does not cover.
 *
 * @package Shortpixel_Image_Optimiser
 */

require_once dirname( dirname( __DIR__ ) ) . '/StreamWrapperTestDoubles.php';

use ShortPixel\External\Offload\Offloader;

class OffloaderStreamSchemeTest extends WP_UnitTestCase {

	const SCHEME = 'spiooffload';

	/** @var string Sandbox directory behind the wrapper. */
	private $sandbox;

	/** @var callable|null The upload_dir filter, when added. */
	private $upload_dir_filter = null;

	public function set_up() {
		parent::set_up();
		$this->sandbox = sys_get_temp_dir() . '/spio-offloadscheme-' . uniqid();
		mkdir( $this->sandbox . '/uploads/2026/12', 0755, true );
		file_put_contents( $this->sandbox . '/uploads/2026/12/image.jpg', 'not-really-a-jpeg' );
		SPIO_TestStreamWrapper::register( self::SCHEME, $this->sandbox );
	}

	public function tear_down() {
		if ( null !== $this->upload_dir_filter ) {
			remove_filter( 'upload_dir', $this->upload_dir_filter );
			$this->upload_dir_filter = null;
		}
		SPIO_TestStreamWrapper::unregister();
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->sandbox, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $files as $entry ) {
			$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		rmdir( $this->sandbox );
		parent::tear_down();
	}

	/** Puts the uploads folder on the wrapper, as S3-Uploads does (`s3://bucket/uploads`). */
	private function uploads_on_wrapper() {
		$this->upload_dir_filter = function ( $uploads ) {
			$uploads['basedir'] = self::SCHEME . '://uploads';
			$uploads['path']    = self::SCHEME . '://uploads' . $uploads['subdir'];
			return $uploads;
		};
		add_filter( 'upload_dir', $this->upload_dir_filter );
	}

	private function offloader(): Offloader {
		return ( new ReflectionClass( Offloader::class ) )->newInstanceWithoutConstructor();
	}

	public function test_adds_the_scheme_of_an_uploads_folder_on_a_stream() {
		$this->uploads_on_wrapper();

		$this->assertSame( array( 'other', self::SCHEME ), $this->offloader()->addUploadsStreamScheme( array( 'other' ) ) );
	}

	public function test_adds_nothing_for_a_local_uploads_folder() {
		$this->assertFalse( wp_is_stream( wp_get_upload_dir()['basedir'] ), 'Precondition: the uploads folder is a plain folder.' );

		$this->assertSame( array( 'other' ), $this->offloader()->addUploadsStreamScheme( array( 'other' ) ) );
	}

	/**
	 * With the callback hooked (as Offloader::load() does), a path on the
	 * offloader's wrapper is a URL, so FileModel makes it virtual and never
	 * runs a file function on it.
	 */
	public function test_offloader_uploads_on_a_local_flagged_wrapper_stay_virtual() {
		$this->uploads_on_wrapper();
		$path = self::SCHEME . '://uploads/2026/12/image.jpg';
		$fs   = \wpSPIO()->filesystem();
		$this->assertFalse( $fs->pathIsUrl( $path ), 'Precondition: without the callback the path is a file system path.' );

		$offloader = $this->offloader();
		add_filter( 'shortpixel/filesystem/remote_stream_schemes', array( $offloader, 'addUploadsStreamScheme' ) );
		SPIO_TestStreamWrapper::$calls = 0;

		try {
			$this->assertTrue( $fs->pathIsUrl( $path ) );
			$file = new \ShortPixel\Model\File\FileModel( $path );
			$this->assertTrue( $file->is_virtual() );
			$this->assertSame( 0, SPIO_TestStreamWrapper::$calls, 'No file function ran on the wrapper.' );
		} finally {
			remove_filter( 'shortpixel/filesystem/remote_stream_schemes', array( $offloader, 'addUploadsStreamScheme' ) );
		}
	}
}
