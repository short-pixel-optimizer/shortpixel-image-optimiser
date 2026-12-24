<?php
/**
 * A stream wrapper that stands in for an uploads folder which is not a
 * regular folder on the server: WordPress VIP (`vip://wp-content/uploads`,
 * a local wrapper) or an offloader that keeps the uploads in object storage
 * (`s3://`, `gs://`, WP Offload Media's `s3<region>://`, registered with
 * STREAM_IS_URL).
 *
 * Not a test file (no `test-` prefix, so PHPUnit does not collect it); each
 * test file that needs it requires it.
 *
 * `<scheme>://<path>` is the file `<root>/<path>` on disk, where the root is
 * a folder the test hands to SPIO_TestStreamWrapper::register(). Several
 * schemes can be registered at once, each on its own root and each local or
 * remote (STREAM_IS_URL). Every file function PHP and WordPress use on an
 * uploads folder is passed on to the file on disk, so whatever works on the
 * folder works through the wrapper, and a test can look at the result with
 * the plain file functions (SPIO_TestStreamWrapper::path()).
 *
 * Every call PHP makes on the wrapper is counted (SPIO_TestStreamWrapper::$calls),
 * so a test can prove that a path was never probed: on a real remote wrapper
 * each of those calls is an HTTP request.
 *
 * @package Shortpixel_Image_Optimiser
 */

if ( ! class_exists( 'SPIO_TestStreamWrapper', false ) ) {

	/**
	 * The test wrapper.
	 */
	class SPIO_TestStreamWrapper {

		/** @var array<string,string> Folder on disk per registered scheme, without trailing slash. */
		private static $roots = array();

		/** @var int Calls PHP made on any registered scheme since the last reset. */
		public static $calls = 0;

		/** @var resource|null Set by PHP. */
		public $context;

		/** @var resource|null The open file. */
		private $handle = null;

		/** @var resource|null The open directory. */
		private $dir = null;

		/**
		 * Registers the wrapper for a scheme on a folder on disk.
		 *
		 * @param string $scheme The scheme, without '://'.
		 * @param string $root   An existing folder.
		 * @param bool   $remote Register with STREAM_IS_URL, as object-storage wrappers do.
		 */
		public static function register( $scheme, $root, $remote = false ) {
			self::unregister( $scheme );
			self::$roots[ $scheme ] = rtrim( $root, '/' );
			stream_wrapper_register( $scheme, __CLASS__, $remote ? STREAM_IS_URL : 0 );
		}

		/**
		 * Unregisters one scheme, or all of them.
		 *
		 * @param string|null $scheme The scheme, or null for every registered one.
		 */
		public static function unregister( $scheme = null ) {
			$schemes = ( null === $scheme ) ? array_keys( self::$roots ) : array( $scheme );
			foreach ( $schemes as $name ) {
				if ( in_array( $name, stream_get_wrappers(), true ) ) {
					stream_wrapper_unregister( $name );
				}
				unset( self::$roots[ $name ] );
			}
			self::$calls = 0;
		}

		/**
		 * The file on disk behind a wrapper path.
		 *
		 * @param string $uri `<scheme>://a/b.jpg`.
		 * @return string `<root>/a/b.jpg`.
		 */
		public static function path( $uri ) {
			list( $scheme, $rest ) = explode( '://', $uri, 2 );
			return self::$roots[ $scheme ] . '/' . ltrim( $rest, '/' );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors

		public function stream_open( $uri, $mode, $options, &$opened_path ) {
			++self::$calls;
			$handle = @fopen( self::path( $uri ), $mode );
			if ( false === $handle ) {
				return false;
			}
			$this->handle = $handle;
			return true;
		}

		public function stream_read( $count ) {
			return fread( $this->handle, $count );
		}

		public function stream_write( $data ) {
			return fwrite( $this->handle, $data );
		}

		public function stream_eof() {
			return feof( $this->handle );
		}

		public function stream_tell() {
			return ftell( $this->handle );
		}

		public function stream_seek( $offset, $whence = SEEK_SET ) {
			return 0 === fseek( $this->handle, $offset, $whence );
		}

		public function stream_flush() {
			return fflush( $this->handle );
		}

		public function stream_close() {
			fclose( $this->handle );
			$this->handle = null;
		}

		public function stream_stat() {
			return fstat( $this->handle );
		}

		public function stream_lock( $operation ) {
			return true;
		}

		public function stream_truncate( $size ) {
			return ftruncate( $this->handle, $size );
		}

		public function stream_set_option( $option, $arg1, $arg2 ) {
			return false;
		}

		/** No file descriptor to hand out, as with the wrappers of object storage. */
		public function stream_cast( $cast_as ) {
			return false;
		}

		public function stream_metadata( $uri, $option, $value ) {
			++self::$calls;
			$path = self::path( $uri );
			if ( STREAM_META_TOUCH === $option ) {
				return empty( $value ) ? touch( $path ) : touch( $path, $value[0], isset( $value[1] ) ? $value[1] : $value[0] );
			}
			if ( STREAM_META_ACCESS === $option ) {
				return chmod( $path, $value );
			}
			return false;
		}

		public function url_stat( $uri, $flags ) {
			++self::$calls;
			$path = self::path( $uri );
			if ( ! file_exists( $path ) ) {
				return false;
			}
			return ( $flags & STREAM_URL_STAT_LINK ) ? @lstat( $path ) : @stat( $path );
		}

		public function unlink( $uri ) {
			++self::$calls;
			return @unlink( self::path( $uri ) );
		}

		public function rename( $from, $to ) {
			++self::$calls;
			return @rename( self::path( $from ), self::path( $to ) );
		}

		public function mkdir( $uri, $mode, $options ) {
			++self::$calls;
			return @mkdir( self::path( $uri ), $mode, (bool) ( $options & STREAM_MKDIR_RECURSIVE ) );
		}

		public function rmdir( $uri, $options ) {
			++self::$calls;
			return @rmdir( self::path( $uri ) );
		}

		public function dir_opendir( $uri, $options ) {
			++self::$calls;
			$dir = @opendir( self::path( $uri ) );
			if ( false === $dir ) {
				return false;
			}
			$this->dir = $dir;
			return true;
		}

		public function dir_readdir() {
			return readdir( $this->dir );
		}

		public function dir_rewinddir() {
			rewinddir( $this->dir );
			return true;
		}

		public function dir_closedir() {
			closedir( $this->dir );
			$this->dir = null;
			return true;
		}

		// phpcs:enable
	}
}
