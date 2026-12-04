<?php
/**
 * The contract of the Debug tab with other plugins
 * (class/view/settings/part-debug.php): at its end the tab fires
 * `shortpixel/settings/debug/sections` with the URL of the tab, and other
 * ShortPixel plugins print their own debug sections there (Enable Media
 * Replace does).
 *
 * The template needs a loaded settings controller and every piece of debug
 * data, so these tests read its source instead of rendering it: where the
 * action is, what it passes, and that no block of the tab is still open when
 * it fires. A section printed inside an open `.table` block would be laid
 * out as a row of that table.
 *
 * @package ShortPixel\Tests
 */

class DebugTemplateSectionsTest extends WP_UnitTestCase {

	const ACTION = "do_action('shortpixel/settings/debug/sections', remove_query_arg('noheader', \$debugUrl));";

	/** @return string Source of the Debug tab template. */
	private function template() {
		$path = dirname( dirname( __DIR__ ) ) . '/class/view/settings/part-debug.php';
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	public function test_the_debug_tab_fires_the_sections_action_once_with_the_url_of_the_tab() {
		$source = $this->template();

		$this->assertSame( 1, substr_count( $source, 'shortpixel/settings/debug/sections' ) - substr_count( $source, '* `shortpixel/settings/debug/sections`' ), 'One do_action(), apart from mentions in comments.' );
		$this->assertSame( 1, substr_count( $source, self::ACTION ), 'The URL comes without `noheader`: it is a page to come back to, not an action link.' );
	}

	public function test_the_action_is_the_last_thing_inside_the_tab() {
		$source = $this->template();
		$action = strpos( $source, self::ACTION );
		$close  = strrpos( $source, '</section>' );

		$this->assertNotFalse( $action );
		$this->assertNotFalse( $close );
		$this->assertLessThan( $close, $action, 'Inside section#tab-debug: it shows and hides with the tab, and the styles of the tab apply.' );
		$this->assertSame( '?>', trim( substr( $source, $action + strlen( self::ACTION ), $close - $action - strlen( self::ACTION ) ) ), 'Nothing of the tab follows it.' );
	}

	/**
	 * Counts the `<div>` blocks from the start of the tab to the action. The
	 * rows printed in loops open and close in the same iteration, so the
	 * source is balanced exactly when the output is.
	 */
	public function test_every_block_of_the_tab_is_closed_when_the_action_fires() {
		$source = $this->template();
		$start  = strpos( $source, '<section id="tab-debug"' );
		$action = strpos( $source, self::ACTION );
		$this->assertNotFalse( $start );
		$body = substr( $source, $start, $action - $start );

		$open = array();
		preg_match_all( '~<div\b[^>]*>|</div>~', $body, $tags, PREG_OFFSET_CAPTURE );
		$this->assertGreaterThan( 20, count( $tags[0] ), 'Precondition: the blocks of the tab were found.' );
		foreach ( $tags[0] as $tag ) {
			if ( '</div>' === $tag[0] ) {
				$this->assertNotEmpty( $open, 'A closing tag without an open block at offset ' . $tag[1] . '.' );
				array_pop( $open );
			} else {
				$open[] = $tag[0];
			}
		}

		$this->assertSame( array(), $open, 'A block still open here would contain the sections of other plugins.' );
	}
}
