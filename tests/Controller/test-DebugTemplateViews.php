<?php
/**
 * The views of the Debug tab (class/view/settings/part-debug.php): while
 * Enable Media Replace is active, the tab has a "ShortPixel Image Optimizer"
 * and an "Enable Media Replace" view, switched with radio buttons and CSS
 * only. The ShortPixel view is `.debug-view-spio`; the EMR view is what the
 * `shortpixel/settings/debug/sections` action prints after it.
 *
 * Like DebugTemplateSectionsTest, these tests read the template source
 * instead of rendering it, and the stylesheet source for the CSS side.
 *
 * @package ShortPixel\Tests
 */

use ShortPixel\Model\EnvironmentModel;

class DebugTemplateViewsTest extends WP_UnitTestCase {

	const ACTION = "do_action('shortpixel/settings/debug/sections', remove_query_arg('noheader', \$debugUrl));";

	/** @return string Source of the Debug tab template. */
	private function template() {
		$path = dirname( dirname( __DIR__ ) ) . '/class/view/settings/part-debug.php';
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	/** @return string Source of the settings stylesheet that holds the rules of the tab. */
	private function scss() {
		$path = dirname( dirname( __DIR__ ) ) . '/res/scss/view/_settings.scss';
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	/**
	 * @dataProvider emr_slugs
	 */
	public function test_emr_counts_as_active_with_either_edition( $slug ) {
		$previous = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array( $slug ) );

		try {
			$this->assertTrue( EnvironmentModel::getInstance()->plugin_active( 'emr' ) );
		} finally {
			update_option( 'active_plugins', $previous );
		}
	}

	public function emr_slugs() {
		return array(
			'lite' => array( 'enable-media-replace/enable-media-replace.php' ),
			'pro'  => array( 'enable-media-replace-pro/enable-media-replace-pro.php' ),
		);
	}

	public function test_emr_is_not_active_without_either_edition() {
		$previous = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array( 'woocommerce/woocommerce.php' ) );

		try {
			$this->assertFalse( EnvironmentModel::getInstance()->plugin_active( 'emr' ) );
		} finally {
			update_option( 'active_plugins', $previous );
		}
	}

	public function test_the_view_switch_is_printed_only_while_emr_is_active() {
		$source = $this->template();

		$this->assertSame( 1, substr_count( $source, "\$emrActive = \$env->plugin_active('emr');" ) );

		$if    = strpos( $source, 'if (true === $emrActive): ?>' );
		$endif = strpos( $source, '<?php endif; ?>', (int) $if );
		$this->assertNotFalse( $if );
		$this->assertNotFalse( $endif );

		$switch = substr( $source, $if, $endif - $if );
		$this->assertStringContainsString( '<input type="radio" name="debug-view" id="debug-view-spio" class="debug-view-toggle" <?php checked(false, $emrViewOpen); ?>>', $switch );
		$this->assertStringContainsString( '<input type="radio" name="debug-view" id="debug-view-emr" class="debug-view-toggle" <?php checked(true, $emrViewOpen); ?>>', $switch );
		$this->assertStringContainsString( '<label for="debug-view-spio">', $switch );
		$this->assertStringContainsString( '<label for="debug-view-emr">', $switch );
	}

	/**
	 * The ShortPixel view is open by default; `debug-view=emr` in the URL
	 * (EMR's redirect after one of its debug actions) opens the EMR view, and
	 * only while EMR is active.
	 */
	public function test_the_emr_view_opens_from_the_url_only_while_emr_is_active() {
		$source = $this->template();

		$this->assertSame( 1, substr_count( $source, "\$emrViewOpen = (true === \$emrActive && isset(\$_GET['debug-view']) && 'emr' === sanitize_key(wp_unslash(\$_GET['debug-view'])));" ) );
	}

	/**
	 * `:checked ~` reaches only later siblings: the radio buttons must come
	 * before the menu, the ShortPixel view and the action.
	 */
	public function test_radios_menu_view_and_action_come_in_that_order() {
		$source = $this->template();

		$order = array(
			strpos( $source, 'id="debug-view-spio"' ),
			strpos( $source, 'id="debug-view-emr"' ),
			strpos( $source, '<div class="debug-views">' ),
			strpos( $source, '<div class="debug-view-spio">' ),
			strpos( $source, '</div> <!-- /debug-view-spio -->' ),
			strpos( $source, self::ACTION ),
		);

		foreach ( $order as $position ) {
			$this->assertNotFalse( $position );
		}
		$sorted = $order;
		sort( $sorted );
		$this->assertSame( $sorted, $order );
	}

	/**
	 * The ShortPixel view holds all of the plugin's own debug data: the first
	 * and the last block of it sit inside `.debug-view-spio`.
	 */
	public function test_the_shortpixel_view_holds_the_plugin_debug_data() {
		$source = $this->template();
		$open   = strpos( $source, '<div class="debug-view-spio">' );
		$close  = strpos( $source, '</div> <!-- /debug-view-spio -->' );

		foreach ( array( "<div class='env'>", "<div class='table notices'>", "<div class='debug-key'>" ) as $block ) {
			$at = strpos( $source, $block );
			$this->assertNotFalse( $at, $block );
			$this->assertGreaterThan( $open, $at, $block );
			$this->assertLessThan( $close, $at, $block );
		}
	}

	/**
	 * The settings script sends every form of the page through its AJAX save
	 * (`shortpixel_settings`), which refuses actions it does not know. The
	 * forms printed by the sections action post to their own plugin, so on
	 * the Debug tab only the forms in `.debug-view-spio` are taken over.
	 */
	public function test_the_settings_script_leaves_the_forms_of_other_plugins_alone() {
		$path = dirname( dirname( __DIR__ ) ) . '/res/js/shortpixel-settings.js';
		$this->assertFileExists( $path );
		$js = (string) file_get_contents( $path );

		$start = strpos( $js, 'InitAjaxForm() {' );
		$this->assertNotFalse( $start );
		$body = substr( $js, $start, strpos( $js, 'FormSendEvent.bind(this)', $start ) - $start );

		$this->assertStringContainsString( "if (null !== forms[i].closest('#tab-debug') && null === forms[i].closest('.debug-view-spio')) {", $body );
		$this->assertStringContainsString( 'continue;', $body );
	}

	public function test_the_stylesheet_switches_the_views_without_javascript() {
		$scss = $this->scss();

		$this->assertStringContainsString( '#debug-view-emr:checked ~ .debug-view-spio,', $scss, 'The EMR view hides the ShortPixel view.' );
		$this->assertStringContainsString( '#debug-view-spio:checked ~ .debug-view-spio ~ * {', $scss, 'The ShortPixel view hides everything after it: the EMR view.' );
	}
}
