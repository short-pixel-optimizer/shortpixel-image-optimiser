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

	public function test_isEmpty_reports_entries() {
		$empty = $this->tree . '/empty';
		mkdir( $empty );

		$this->assertTrue( ( new DirectoryModel( $empty ) )->isEmpty() );
		$this->assertFalse( ( new DirectoryModel( $this->tree ) )->isEmpty() );
	}

	public function test_isEmpty_false_for_a_missing_folder() {
		$this->assertFalse( ( new DirectoryModel( $this->tree . '/missing' ) )->isEmpty() );
	}
}
