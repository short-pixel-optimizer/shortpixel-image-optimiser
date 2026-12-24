<?php
/**
 * Tests for ShortPixel\Model\File\DirectoryModel::recursiveDelete() and
 * isEmpty().
 *
 * recursiveDelete() refuses anything outside the WordPress uploads folder,
 * so the trees are built below uploads (not in a temp sandbox like
 * test-DirectoryModel.php). A second folder below uploads stands in for the
 * originals that symlinks in the tree point at.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Model\File\DirectoryModel;

class DirectoryModelRecursiveDeleteTest extends WP_UnitTestCase {

	/** @var string Tree to delete. */
	private $tree;

	/** @var string Folder outside the tree, with a file that must survive. */
	private $outside;

	public function set_up() {
		parent::set_up();
		$upload        = wp_upload_dir();
		$base          = trailingslashit( $upload['basedir'] ) . 'spio-recursive-delete-' . uniqid();
		$this->tree    = $base . '/tree';
		$this->outside = $base . '/outside';
		wp_mkdir_p( $this->tree . '/sub' );
		wp_mkdir_p( $this->outside );
		file_put_contents( $this->tree . '/a.jpg', 'x' );
		file_put_contents( $this->tree . '/sub/b.jpg', 'x' );
		file_put_contents( $this->outside . '/original.jpg', 'original' );
	}

	public function tear_down() {
		$this->removeTree( dirname( $this->tree ) );
		parent::tear_down();
	}

	private function removeTree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) {
			$this->removeTree( $path . '/' . $entry );
		}
		rmdir( $path );
	}

	public function test_recursiveDelete_removes_the_tree_and_answers_true() {
		$dir = new DirectoryModel( $this->tree );

		$this->assertTrue( $dir->recursiveDelete() );
		$this->assertDirectoryDoesNotExist( $this->tree );
	}

	public function test_recursiveDelete_removes_a_symlinked_folder_as_a_link_only() {
		symlink( $this->outside, $this->tree . '/sub/linked' );

		$dir = new DirectoryModel( $this->tree );

		$this->assertTrue( $dir->recursiveDelete() );
		$this->assertDirectoryDoesNotExist( $this->tree );
		$this->assertFileExists( $this->outside . '/original.jpg', 'The link target is not touched.' );
	}

	public function test_recursiveDelete_removes_a_symlinked_file_as_a_link_only() {
		symlink( $this->outside . '/original.jpg', $this->tree . '/linked.jpg' );

		$dir = new DirectoryModel( $this->tree );

		$this->assertTrue( $dir->recursiveDelete() );
		$this->assertFileExists( $this->outside . '/original.jpg', 'The link target is not touched.' );
	}

	public function test_recursiveDelete_removes_a_dangling_symlink() {
		symlink( $this->outside . '/missing', $this->tree . '/dangling' );

		$dir = new DirectoryModel( $this->tree );

		$this->assertTrue( $dir->recursiveDelete() );
		$this->assertDirectoryDoesNotExist( $this->tree );
	}

	public function test_recursiveDelete_refuses_a_folder_outside_uploads() {
		$sandbox = sys_get_temp_dir() . '/spio-recursive-delete-' . uniqid();
		mkdir( $sandbox );
		file_put_contents( $sandbox . '/keep.txt', 'x' );

		try {
			$this->assertFalse( ( new DirectoryModel( $sandbox ) )->recursiveDelete() );
			$this->assertFileExists( $sandbox . '/keep.txt' );
		} finally {
			unlink( $sandbox . '/keep.txt' );
			rmdir( $sandbox );
		}
	}

	/**
	 * A directory whose path lies below uploads, but which is itself a link
	 * to a folder outside uploads, is refused before anything in it is
	 * removed: the guard follows the real location, not the path.
	 */
	public function test_recursiveDelete_refuses_a_folder_linked_out_of_uploads() {
		$sandbox = sys_get_temp_dir() . '/spio-recursive-delete-' . uniqid();
		mkdir( $sandbox . '/sub', 0755, true );
		file_put_contents( $sandbox . '/keep.txt', 'x' );
		file_put_contents( $sandbox . '/sub/keep.txt', 'x' );
		$link = dirname( $this->tree ) . '/linked-out';
		$this->assertTrue( symlink( $sandbox, $link ), 'Sentinel: the link out of uploads is created.' );

		try {
			$this->assertFalse( ( new DirectoryModel( $link ) )->recursiveDelete() );
			$this->assertFileExists( $sandbox . '/keep.txt', 'The files directly in the link target stay.' );
			$this->assertFileExists( $sandbox . '/sub/keep.txt', 'The subfolders of the link target stay.' );
		} finally {
			unlink( $link );
			unlink( $sandbox . '/sub/keep.txt' );
			unlink( $sandbox . '/keep.txt' );
			rmdir( $sandbox . '/sub' );
			rmdir( $sandbox );
		}
	}

	public function test_isEmpty_reports_entries() {
		$empty = $this->tree . '/empty';
		mkdir( $empty );

		$this->assertTrue( ( new DirectoryModel( $empty ) )->isEmpty() );
		$this->assertFalse( ( new DirectoryModel( $this->tree ) )->isEmpty() );
	}

	public function test_isEmpty_false_for_a_missing_folder() {
		$this->assertFalse( ( new DirectoryModel( $this->tree . '/missing' ) )->isEmpty() );
	}

	/**
	 * When the uploads folder is reached through a symlink (deployments that
	 * link `uploads` to a shared folder), getSubDirectories() answers
	 * resolved paths while wp_upload_dir() answers the path through the
	 * link. Both guards compare resolved paths, so the whole tree is removed.
	 */
	public function test_recursiveDelete_removes_the_tree_below_a_symlinked_uploads_folder() {
		$upload = wp_upload_dir();
		$real   = untrailingslashit( $upload['basedir'] );
		$link   = $real . '-link-' . uniqid();
		$this->assertTrue( symlink( $real, $link ), 'Sentinel: the symlink to the uploads folder is created.' );

		$viaLink = function ( $dirs ) use ( $real, $link ) {
			foreach ( array( 'basedir', 'path' ) as $key ) {
				$dirs[ $key ] = $link . substr( $dirs[ $key ], strlen( $real ) );
			}
			return $dirs;
		};
		add_filter( 'upload_dir', $viaLink );

		try {
			$tree = $link . substr( $this->tree, strlen( $real ) );
			$this->assertSame( $link, untrailingslashit( wp_upload_dir()['basedir'] ), 'Sentinel: WordPress reports the uploads folder through the link.' );
			$this->assertNotSame( $tree, realpath( $tree ), 'Sentinel: the path of the tree is not its resolved path.' );
			$this->assertFileExists( $tree . '/sub/b.jpg', 'Sentinel: the tree is reachable through the link.' );

			$result = ( new DirectoryModel( $tree ) )->recursiveDelete();

			$this->assertTrue( $result, 'The tree below a symlinked uploads folder is removed.' );
			$this->assertDirectoryDoesNotExist( $this->tree, 'The subfolders are entered and the tree is gone.' );
		} finally {
			remove_filter( 'upload_dir', $viaLink );
			unlink( $link );
		}
	}
}
