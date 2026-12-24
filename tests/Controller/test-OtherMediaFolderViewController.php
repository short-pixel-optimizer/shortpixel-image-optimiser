<?php
/**
 * Tests for ShortPixel\Controller\View\OtherMediaFolderViewController.
 *
 * Focus areas:
 *   - Screen option "Folders per page": registered only on the Folders tab,
 *     saved through setScreenOption(), and read back by the constructor into
 *     $items_per_page.
 *   - The files screen option is not registered on the Folders tab, so the two
 *     tabs do not fight over the one `per_page` slot of the shared page hook.
 *   - Constructor reads the order (asc/desc only) and the search (a string
 *     only) from the request; the hidden fields of the pagination form are
 *     escaped.
 *   - printBulkActions() — outputs the refresh and remove options that
 *     screen-custom.js BulkActionEvent() handles.
 *   - loadItems() — a page past the end (after removing the last folders of
 *     the last page) falls back to the last page instead of an empty list.
 *
 * NOT covered here:
 *   - The bulk actions themselves run client-side (screen-custom.js) via the
 *     existing refreshFolder / removeCustomFolder AJAX actions.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\View\OtherMediaFolderViewController;
use ShortPixel\Controller\View\OtherMediaViewController;
use ShortPixel\Helper\InstallHelper;

class OtherMediaFolderViewControllerTest extends WP_UnitTestCase {

	private function resetInstances(): void {
		foreach ( array( OtherMediaFolderViewController::class, OtherMediaViewController::class ) as $class ) {
			$ref = new ReflectionClass( $class );
			if ( $ref->hasProperty( 'instance' ) ) {
				$p = $ref->getProperty( 'instance' );
				$p->setAccessible( true );
				$p->setValue( null, null );
			}
		}
	}

	private function getProtected( $c, string $prop ) {
		$ref = new ReflectionClass( $c );
		while ( $ref && ! $ref->hasProperty( $prop ) ) {
			$ref = $ref->getParentClass();
		}
		$this->assertNotFalse( $ref, "Property $prop not found on any ancestor" );
		$p = $ref->getProperty( $prop );
		$p->setAccessible( true );
		return $p->getValue( $c );
	}

	public function set_up() {
		parent::set_up();
		wp_set_current_user( 0 );
		$_GET = array();
		$this->resetInstances();
		set_current_screen( 'media_page_wp-short-pixel-custom' );
		// WP_Screen objects are cached per id, so options from an earlier test would linger.
		get_current_screen()->remove_options();
	}

	public function tear_down() {
		wp_set_current_user( 0 );
		$_GET = array();
		$this->resetInstances();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	// -----------------------------------------------------------------
	// Screen option registration
	// -----------------------------------------------------------------

	public function test_addScreenOptions_registers_folders_option_on_folders_tab() {
		$_GET['part'] = 'folders';

		OtherMediaFolderViewController::addScreenOptions();

		$this->assertSame(
			OtherMediaFolderViewController::FOLDERS_PER_PAGE_OPTION,
			get_current_screen()->get_option( 'per_page', 'option' )
		);
	}

	public function test_addScreenOptions_registers_nothing_on_files_tab() {
		$_GET['part'] = 'files';

		OtherMediaFolderViewController::addScreenOptions();

		$this->assertNull( get_current_screen()->get_option( 'per_page' ) );
	}

	public function test_files_screen_option_is_not_registered_on_folders_tab() {
		$_GET['part'] = 'folders';

		// Folders first: if the files option were registered too, it would overwrite this one.
		OtherMediaFolderViewController::addScreenOptions();
		$files = OtherMediaViewController::getInstance();
		$files->addOtherMediaScreenOptions();

		$this->assertSame(
			OtherMediaFolderViewController::FOLDERS_PER_PAGE_OPTION,
			get_current_screen()->get_option( 'per_page', 'option' )
		);
	}

	public function test_files_screen_option_is_registered_without_part() {
		$files = OtherMediaViewController::getInstance();
		$files->addOtherMediaScreenOptions();
		OtherMediaFolderViewController::addScreenOptions();

		$this->assertSame(
			OtherMediaViewController::OTHER_MEDIA_PER_PAGE_OPTION,
			get_current_screen()->get_option( 'per_page', 'option' )
		);
	}

	// -----------------------------------------------------------------
	// setScreenOption
	// -----------------------------------------------------------------

	public function test_setScreenOption_returns_int_value_for_folders_option() {
		$result = OtherMediaFolderViewController::setScreenOption(
			false,
			OtherMediaFolderViewController::FOLDERS_PER_PAGE_OPTION,
			'35'
		);

		$this->assertSame( 35, $result );
	}

	public function test_setScreenOption_passes_status_through_for_other_options() {
		$result = OtherMediaFolderViewController::setScreenOption(
			'original-status',
			OtherMediaViewController::OTHER_MEDIA_PER_PAGE_OPTION,
			'10'
		);

		$this->assertSame( 'original-status', $result );
	}

	// -----------------------------------------------------------------
	// Constructor — per-page preference
	// -----------------------------------------------------------------

	public function test_constructor_defaults_items_per_page_to_20() {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$c = new OtherMediaFolderViewController();

		$this->assertSame( 20, $this->getProtected( $c, 'items_per_page' ) );
	}

	public function test_constructor_reads_items_per_page_from_user_option() {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		update_user_option( $admin_id, OtherMediaFolderViewController::FOLDERS_PER_PAGE_OPTION, 7 );

		$c = new OtherMediaFolderViewController();

		$this->assertSame( 7, $this->getProtected( $c, 'items_per_page' ) );
	}

	public function test_constructor_ignores_files_per_page_option() {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		update_user_option( $admin_id, OtherMediaViewController::OTHER_MEDIA_PER_PAGE_OPTION, 99 );

		$c = new OtherMediaFolderViewController();

		$this->assertSame( 20, $this->getProtected( $c, 'items_per_page' ) );
	}

	// -----------------------------------------------------------------
	// Constructor — order and search from the request
	// -----------------------------------------------------------------

	public function test_constructor_defaults_order_to_desc_and_accepts_asc() {
		$c = new OtherMediaFolderViewController();
		$this->assertSame( 'desc', $this->getProtected( $c, 'order' ) );

		$_GET['order'] = 'asc';
		$c             = new OtherMediaFolderViewController();
		$this->assertSame( 'asc', $this->getProtected( $c, 'order' ) );
	}

	/**
	 * The order ends up in the column heading links and in the hidden
	 * fields of the pagination form, so only the two known directions are
	 * accepted: anything else falls back to the default.
	 *
	 * @dataProvider provideOrderValuesThatAreNotADirection
	 */
	public function test_constructor_falls_back_to_desc_for_an_order_that_is_not_a_direction( $order ) {
		$_GET['order'] = $order;

		$c = new OtherMediaFolderViewController();

		$this->assertSame( 'desc', $this->getProtected( $c, 'order' ) );
	}

	public function provideOrderValuesThatAreNotADirection(): array {
		return array(
			'attribute breakout' => array( 'asc" onmouseover="alert(1)' ),
			'sql fragment'       => array( 'asc; DROP TABLE wp_posts' ),
			'unknown word'       => array( 'sideways' ),
			'array'              => array( array( 'asc' ) ),
		);
	}

	public function test_constructor_captures_search_string_from_GET() {
		$_GET['s'] = 'uploads';

		$c = new OtherMediaFolderViewController();

		$this->assertSame( 'uploads', $this->getProtected( $c, 'search' ) );
	}

	/**
	 * A request can send `s` as an array (`?s[]=x`). That is not a search:
	 * the page must load as if no search was entered.
	 */
	public function test_constructor_sets_search_to_false_when_s_is_not_a_string() {
		$_GET['s'] = array( 'uploads' );

		$c = new OtherMediaFolderViewController();

		$this->assertFalse( $this->getProtected( $c, 'search' ) );
	}

	// -----------------------------------------------------------------
	// getPagination — hidden fields of the form
	// -----------------------------------------------------------------

	/**
	 * The pagination form repeats the current search, order and orderby as
	 * hidden fields. The search text comes from the request and may hold a
	 * quote, which must not be able to close the value attribute.
	 */
	public function test_getPagination_escapes_the_search_text_in_its_hidden_field() {
		$_GET['s'] = 'x" onmouseover="alert(1)';
		$c         = new OtherMediaFolderViewController();

		foreach ( array( 'total_items' => 60, 'items_per_page' => 20, 'currentPage' => 2 ) as $prop => $value ) {
			$p = new ReflectionProperty( $c, $prop );
			$p->setAccessible( true );
			$p->setValue( $c, $value );
		}

		$m = new ReflectionMethod( $c, 'getPagination' );
		$m->setAccessible( true );
		$result = $m->invoke( $c );

		$this->assertIsString( $result );
		$this->assertStringContainsString( '<input type="hidden" name="part" value="folders">', $result, 'Sentinel: the page arguments are printed as hidden fields.' );
		$this->assertStringContainsString( '<input type="hidden" name="s" value="x&quot; onmouseover=&quot;alert(1)">', $result );
		$this->assertStringNotContainsString( 'value="x" onmouseover="alert(1)"', $result );
	}

	// -----------------------------------------------------------------
	// printBulkActions
	// -----------------------------------------------------------------

	public function test_printBulkActions_outputs_refresh_and_remove_options() {
		$c = new OtherMediaFolderViewController();

		ob_start();
		$c->printBulkActions();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'value="shortpixel-folder-refresh"', $output );
		$this->assertStringContainsString( 'value="shortpixel-folder-remove"', $output );
		$this->assertSame( 2, substr_count( $output, '<option ' ) );
	}

	// -----------------------------------------------------------------
	// loadItems — page past the end falls back to the last page
	// -----------------------------------------------------------------

	/**
	 * Inserts $count folder rows and returns a controller showing $per_page
	 * folders on page $paged.
	 */
	private function controllerWithFolders( int $count, int $per_page, int $paged ): OtherMediaFolderViewController {
		global $wpdb;

		InstallHelper::checkTables();
		if ( ! InstallHelper::checkTableExists( 'shortpixel_folders' ) ) {
			$this->markTestSkipped( 'shortpixel_folders table not installed in this test environment.' );
		}

		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'shortpixel_folders' );
		for ( $i = 1; $i <= $count; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'shortpixel_folders',
				array(
					'path'   => '/tmp/sp-folder-test-' . $i . '/',
					'name'   => 'sp-folder-test-' . $i,
					'status' => 0,
				)
			);
		}

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		update_user_option( $admin_id, OtherMediaFolderViewController::FOLDERS_PER_PAGE_OPTION, $per_page );

		$_GET['paged'] = (string) $paged;
		return new OtherMediaFolderViewController();
	}

	private function loadItems( OtherMediaFolderViewController $c ): array {
		$m = new ReflectionMethod( $c, 'loadItems' );
		$m->setAccessible( true );
		return $m->invoke( $c );
	}

	public function test_loadItems_falls_back_to_last_page_when_paged_is_past_the_end() {
		// 5 folders, 2 per page: pages 1-3, page 3 holds one folder.
		$c     = $this->controllerWithFolders( 5, 2, 4 );
		$items = $this->loadItems( $c );

		$this->assertCount( 1, $items );
		$this->assertSame( 3, $this->getProtected( $c, 'currentPage' ) );
	}

	public function test_loadItems_keeps_requested_page_when_it_has_folders() {
		$c     = $this->controllerWithFolders( 5, 2, 2 );
		$items = $this->loadItems( $c );

		$this->assertCount( 2, $items );
		$this->assertSame( 2, $this->getProtected( $c, 'currentPage' ) );
	}

	public function test_loadItems_returns_empty_list_when_there_are_no_folders() {
		$c     = $this->controllerWithFolders( 0, 2, 3 );
		$items = $this->loadItems( $c );

		$this->assertSame( array(), $items );
		$this->assertSame( 3, $this->getProtected( $c, 'currentPage' ) );
	}
}
