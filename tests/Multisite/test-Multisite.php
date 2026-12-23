<?php
/**
 * Multisite behavior tests.
 *
 * Run under a multisite WordPress test install (WP_MULTISITE=1 — see
 * bin/test.sh --ms). Every test self-skips on a single-site install so
 * accidentally selecting this suite without the env flag yields skips,
 * not failures.
 *
 * Coverage targets the plugin's real multisite surface:
 *   - per-site custom tables (wp_N_shortpixel_*) via $wpdb->prefix;
 *   - per-site 'spio_settings' isolation vs the network-wide 'spio_wpmu'
 *     option (MultiSettingsModel);
 *   - the full optimization pipeline on a subsite, whose uploads live in
 *     uploads/sites/N/ — the path/URL shape most likely to regress;
 *   - the network settings feature: the network admin menu entry, the
 *     network_settings_override_enabled read path on the per-site
 *     SettingsModel (network defaults win by design), super-admin AJAX
 *     access to the site-wide tools, and is_super_admin mapping to
 *     manage_network (regression-tested).
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Helper\InstallHelper;
use ShortPixel\Model\MultiSettingsModel;

class MultisiteTest extends SPIO_IntegrationTestCase {

	public function set_up() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite suite needs a multisite test install — run via bin/test.sh --ms (WP_MULTISITE=1).' );
		}
		parent::set_up();
	}

	public function tear_down() {
		// A mid-test assertion failure can leave us switched to a subsite;
		// unwind before the base tear_down runs its main-site cleanup.
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tear_down();
	}

	/**
	 * Switch to a fresh subsite and give it the same healthy-install
	 * baseline the base class gives the main site: SPIO tables, verified
	 * key, settings, empty queue/meta tables (all per-site on multisite).
	 */
	private function createAndEnterSubsite(): int {
		$blog_id = (int) self::factory()->blog->create();
		switch_to_blog( $blog_id );

		InstallHelper::checkTables();

		update_option(
			'spio_key',
			array(
				'apiKey'      => str_repeat( 'a', 20 ),
				'verifiedKey' => true,
				'apiKeyTried' => '',
			)
		);

		$this->resetPluginSingletons();

		$settings                     = \wpSPIO()->settings();
		$settings->quotaExceeded      = 0;
		$settings->backupImages       = 1;
		$settings->autoMediaLibrary   = 1;
		$settings->redirectedSettings = 1;

		$this->resetPluginSingletons();
		$this->purgeQueueTable();
		$this->purgeMetaTable();

		return $blog_id;
	}

	/** Leave the subsite and drop every per-site cache picked up there. */
	private function leaveSubsite(): void {
		restore_current_blog();
		$this->resetPluginSingletons();
	}

	public function test_environment_detects_multisite() {
		$this->assertTrue( is_multisite() );
		$this->assertTrue( \wpSPIO()->env()->is_multisite );
	}

	public function test_subsite_gets_its_own_shortpixel_tables() {
		global $wpdb;

		$main_prefix = $wpdb->prefix;
		$blog_id     = $this->createAndEnterSubsite();
		$sub_prefix  = $wpdb->prefix;

		$this->assertNotSame( $main_prefix, $sub_prefix, 'switch_to_blog must change the table prefix' );

		// The WP test framework rewrites mid-test DDL to CREATE TEMPORARY
		// TABLE, and temp tables are invisible to SHOW TABLES — so assert
		// queryability instead of catalog presence.
		foreach ( array( 'shortpixel_meta', 'shortpixel_folders', 'shortpixel_postmeta', 'shortpixel_aipostmeta' ) as $table ) {
			$sub_table = $sub_prefix . $table;
			$count     = $wpdb->get_var( "SELECT COUNT(*) FROM `$sub_table`" );
			$this->assertSame( '', $wpdb->last_error, "checkTables() on a subsite must create a queryable $sub_table" );
			$this->assertIsNumeric( $count );
		}

		$this->leaveSubsite();

		// The main site keeps its own set under the base prefix.
		$main_table = $main_prefix . 'shortpixel_meta';
		$this->assertSame(
			$main_table,
			$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $main_table ) )
		);
	}

	public function test_settings_are_isolated_per_site() {
		// Non-default value on the main site (default compressionType is 1).
		// SettingsModel defers its DB write to shutdown — onShutdown() forces
		// the save NOW, before singleton resets/blog switches drop it.
		$settings                  = \wpSPIO()->settings();
		$settings->compressionType = 2;
		$settings->onShutdown();

		$this->createAndEnterSubsite();

		$this->assertEquals(
			1,
			\wpSPIO()->settings()->compressionType,
			'A fresh subsite must start from setting defaults, not the main site values'
		);

		$sub_settings                  = \wpSPIO()->settings();
		$sub_settings->compressionType = 0;
		$sub_settings->onShutdown();

		$this->leaveSubsite();

		$this->assertEquals(
			2,
			\wpSPIO()->settings()->compressionType,
			'Subsite settings writes must not leak into the main site'
		);
	}

	public function test_network_settings_are_shared_across_sites() {
		// Written the way admin_pages() reads it: the raw network option.
		// (Writing through MultiSettingsModel is covered below.)
		update_site_option( 'spio_wpmu', array( 'disable_site_settings_page' => true ) );

		$this->createAndEnterSubsite();

		// Network options are prefix-less (wp_sitemeta) — the same row must
		// be visible from any site. This is what admin_pages() reads to
		// suppress the subsite settings page.
		$network_settings = get_site_option( 'spio_wpmu', array() );
		$this->assertNotEmpty( $network_settings['disable_site_settings_page'] ?? null );

		$this->leaveSubsite();
	}

	/**
	 * SettingsModel's $settings/$option_name are protected and
	 * MultiSettingsModel does not redeclare them (a private redeclaration
	 * would shadow them), so values set through the model reach the
	 * spio_wpmu network option.
	 */
	public function test_multisettings_model_write_persists() {
		delete_site_option( 'spio_wpmu' );
		// Precondition sentinel: no stored network settings.
		$this->assertSame( array(), get_site_option( 'spio_wpmu', array() ) );

		$multi                             = new MultiSettingsModel();
		$multi->disable_site_settings_page = true;
		$multi->onShutdown(); // force the deferred save now

		$stored = get_site_option( 'spio_wpmu', array() );
		$this->assertIsArray( $stored );
		$this->assertArrayHasKey(
			'disable_site_settings_page',
			$stored,
			'A value set through MultiSettingsModel must persist to spio_wpmu.'
		);
		$this->assertTrue( (bool) $stored['disable_site_settings_page'] );
	}

	public function test_subsite_upload_paths_and_urls_use_sites_subdirectory() {
		$blog_id = $this->createAndEnterSubsite();

		$attachment_id = $this->uploadFixture( 'fixture-small.jpg' );
		$path          = get_attached_file( $attachment_id );

		$this->assertStringContainsString(
			'/sites/' . $blog_id . '/',
			$path,
			'Subsite uploads must land in uploads/sites/N/'
		);

		$fs  = \wpSPIO()->filesystem();
		$url = $fs->pathToUrl( $fs->getFile( $path ) );

		$this->assertStringContainsString(
			'/uploads/sites/' . $blog_id . '/',
			$url,
			'pathToUrl must map a subsite file back into the subsite uploads URL'
		);

		wp_delete_attachment( $attachment_id, true );
		$this->uploadedAttachments = array();
		$this->leaveSubsite();
	}

	public function test_optimization_pipeline_runs_on_a_subsite() {
		global $wpdb;

		$blog_id = $this->createAndEnterSubsite();

		$attachment_id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->optimizeAttachment( $attachment_id );

		$imageModel = \wpSPIO()->filesystem()->getImage( $attachment_id, 'media' );
		$this->assertTrue( $imageModel->isOptimized(), 'The queue pipeline must optimize an image uploaded on a subsite' );

		$this->assertNotEmpty(
			$this->api->requests,
			'Optimization must have gone through the (mocked) API'
		);

		// The optimization meta must land in the SUBSITE's own table.
		$meta_rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'shortpixel_postmeta`' );
		$this->assertGreaterThan( 0, $meta_rows, 'Optimization meta must be written to the per-site shortpixel_postmeta table' );

		wp_delete_attachment( $attachment_id, true );
		$this->uploadedAttachments = array();
		$this->leaveSubsite();
	}

	// -------------------------------------------------------------------
	// Network settings feature
	// -------------------------------------------------------------------

	/**
	 * admin_network_pages() must register the ShortPixel submenu under
	 * network Settings and record the page hook (with WPMU's `-network`
	 * screen-id suffix) in $admin_pages so assets load on that screen.
	 */
	public function test_admin_network_pages_registers_network_settings_submenu() {
		global $submenu;

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin_id );
		wp_set_current_user( $admin_id );

		\wpSPIO()->admin_network_pages();

		$slugs = array();
		foreach ( (array) ( $submenu['settings.php'] ?? array() ) as $item ) {
			$slugs[] = $item[2];
		}
		$this->assertContains(
			'shortpixel-network-settings',
			$slugs,
			'admin_network_pages() must register the network settings submenu.'
		);

		$ref = new ReflectionProperty( \ShortPixel\ShortPixelPlugin::class, 'admin_pages' );
		$ref->setAccessible( true );
		$admin_pages = $ref->getValue( \wpSPIO() );

		// The hook prefix differs between a real admin load ('settings_page_')
		// and the test context ('admin_page_', core menus not registered), so
		// match on the stable slug + '-network' tail only.
		$this->assertNotEmpty(
			preg_grep( '/shortpixel-network-settings-network$/', $admin_pages ),
			'The page hook must be recorded with the -network suffix WPMU appends to screen ids.'
		);
	}

	/**
	 * network_settings_override_enabled: when the network stores a value for
	 * a setting, the per-site SettingsModel must return the network value
	 * instead of the site's own stored value.
	 */
	public function test_network_override_makes_site_settings_read_network_value() {
		// Site explicitly stores the opposite value.
		$settings             = \wpSPIO()->settings();
		$settings->createWebp = false;
		$settings->onShutdown();

		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'createWebp'                        => true,
			)
		);
		$this->resetPluginSingletons();

		$this->assertTrue( \wpSPIO()->settings()->isNetworkOverrideEnabled() );
		$this->assertTrue(
			(bool) \wpSPIO()->settings()->createWebp,
			'With the override enabled, a network-stored value must win over the site-stored value.'
		);
	}

	/** With the toggle off, network-stored values must NOT leak into sites. */
	public function test_network_values_do_not_apply_when_override_is_disabled() {
		$settings             = \wpSPIO()->settings();
		$settings->createWebp = false;
		$settings->onShutdown();

		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => false,
				'createWebp'                        => true,
			)
		);
		$this->resetPluginSingletons();

		$this->assertFalse( \wpSPIO()->settings()->isNetworkOverrideEnabled() );
		$this->assertFalse(
			(bool) \wpSPIO()->settings()->createWebp,
			'With the override disabled, the site-stored value must be used.'
		);
	}

	/**
	 * INTENDED behavior (by design):
	 * with the network override enabled, the network level is authoritative for
	 * ALL settings — getNetworkSettingValue() gates on the model SCHEMA, so
	 * settings the network admin never configured resolve to the network model
	 * DEFAULT rather than falling back to the site-stored value.
	 *
	 * Here: the site stores compressionType=2, the network stores ONLY the
	 * toggle, and the site reads the network default (1) — by design.
	 *
	 * A future option may let users choose which settings stay site-level;
	 * revisit this test when that lands.
	 */
	public function test_override_applies_network_defaults_even_for_unstored_settings() {
		$settings                  = \wpSPIO()->settings();
		$settings->compressionType = 2;
		$settings->onShutdown();

		update_site_option( 'spio_wpmu', array( 'network_settings_override_enabled' => true ) );
		$this->resetPluginSingletons();

		$this->assertEquals(
			1,
			\wpSPIO()->settings()->compressionType,
			'With the override enabled the network level is authoritative: unstored settings resolve to the network default (1), not the site-stored value (2). Intended behavior.'
		);
	}

	/**
	 * checkActionAccess() has no is_network_admin request-context gate;
	 * `toolsRemoveAll` / `toolsRemoveBackup` pass the 'is_super_admin' access
	 * level to AccessModel instead. is_network_admin() is always false during
	 * admin-ajax.php, so such a gate would deny even super admins — this
	 * regression test reproduces the AJAX reality (super admin, no network
	 * screen) and asserts access is granted.
	 */
	public function test_super_admin_is_allowed_sitewide_tools_in_ajax_context() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin_id );
		wp_set_current_user( $admin_id );

		// admin-ajax.php reality: no admin screen object is set.
		unset( $GLOBALS['current_screen'] );
		$this->assertFalse( is_network_admin(), 'Precondition: AJAX requests never run as network admin.' );
		$this->assertTrue( \wpSPIO()->env()->is_multisite );

		list( $allowed, $output ) = $this->invokeCheckActionAccess( 'toolsRemoveAll', 'is_super_admin' );

		$this->assertTrue(
			$allowed,
			'A super admin must be allowed to run toolsRemoveAll from the AJAX context. A denial here means the is_network_admin request-context gate (or similar) is back.'
		);
		$this->assertSame( '', $output, 'No JSON error must be emitted on the allowed path.' );
	}

	/**
	 * Regression test: the AccessModel caps map has 'is_super_admin' =>
	 * 'manage_network', which only super admins hold on multisite (without
	 * the entry getCap() falls back to 'manage_options' and a plain subsite
	 * admin could run the site-wide destructive tools — Remove All Data /
	 * Remove Backups). The invocation must be denied.
	 *
	 * Note: on SINGLE-site installs administrators never hold manage_network,
	 * so the mapping differs there — see tests/Integration/test-AjaxHandlers.php.
	 */
	public function test_regular_site_admin_is_denied_sitewide_tools() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->assertFalse( is_super_admin( $admin_id ), 'Precondition: a plain administrator, not a super admin.' );
		unset( $GLOBALS['current_screen'] );
		$this->assertTrue( \wpSPIO()->env()->is_multisite );

		list( $allowed, $output ) = $this->invokeCheckActionAccess( 'toolsRemoveAll', 'is_super_admin' );

		$this->assertFalse(
			$allowed,
			'A regular subsite admin must be DENIED the site-wide destructive tools (is_super_admin => manage_network).'
		);
		$json = json_decode( $output );
		$this->assertSame(
			\ShortPixel\Controller\AjaxController::NO_ACCESS,
			isset( $json->error ) ? $json->error : null,
			'The denial must be reported as a NO_ACCESS JSON error.'
		);
	}

	/**
	 * Invoke AjaxController::checkActionAccess() so that a denial is
	 * observable instead of fatal.
	 *
	 * wp_send_json() terminates with an uncatchable plain `die` outside an
	 * ajax context, and even the default AJAX wp_die handler plain-dies.
	 * Force the ajax path AND swap in a throwing die-handler so the JSON
	 * termination becomes a catchable exception (hooks are restored by the
	 * WP test framework after every test).
	 *
	 * @param string $action The ajax action name to check.
	 * @param string $access The AccessModel access level string.
	 * @return array{0: bool, 1: string} [allowed, captured JSON output].
	 */
	private function invokeCheckActionAccess( $action, $access ) {
		$controller = \ShortPixel\Controller\AjaxController::getInstance();
		$method     = new ReflectionMethod( \ShortPixel\Controller\AjaxController::class, 'checkActionAccess' );
		$method->setAccessible( true );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function ( $message ) {
					throw new WPDieException( is_scalar( $message ) ? (string) $message : 'wp_die' );
				};
			}
		);

		$allowed = false;
		ob_start();
		try {
			$allowed = (bool) $method->invoke( $controller, $action, $access );
		} catch ( WPDieException $e ) {
			$allowed = false;
		}
		$output = ob_get_clean();

		return array( $allowed, $output );
	}

	// -------------------------------------------------------------------
	// Per-subsite API key is isolated from main site
	// -------------------------------------------------------------------

	/**
	 * Each subsite must store its own spio_key option independently.
	 * Writing a different key on the subsite must not alter the main site's key,
	 * and reading the main site's key on the subsite must not be visible.
	 *
	 * NOTE: The multisite harness note applies — SettingsModel defers save to
	 * shutdown; call onShutdown() to force the write before switching blogs.
	 * Delete subsite attachments BEFORE restore_current_blog (leaveSubsite()).
	 *
	 * @see class/Model/ApiKeyModel.php — option_name = 'spio_key' (per-site in multisite)
	 */
	public function test_subsite_api_key_is_isolated_from_main_site() {
		// Confirm main-site baseline: 20 a's from spioSetUpBaseline().
		$main_key = get_option( 'spio_key' );
		$this->assertSame(
			str_repeat( 'a', 20 ),
			$main_key['apiKey'],
			'Precondition: main site has the baseline API key'
		);

		// Create a subsite and give it its own different key.
		$blog_id     = $this->createAndEnterSubsite();
		$subsite_key = str_repeat( 'z', 20 );

		update_option( 'spio_key', array(
			'apiKey'      => $subsite_key,
			'verifiedKey' => true,
			'apiKeyTried' => '',
		) );

		// Force settings save (SettingsModel defers to shutdown hook).
		$settings = \wpSPIO()->settings();
		$settings->onShutdown();

		// Read back the subsite key while still on the subsite.
		$stored_on_subsite = get_option( 'spio_key' );
		$this->assertSame(
			$subsite_key,
			$stored_on_subsite['apiKey'],
			'Subsite spio_key must store the key written on the subsite'
		);

		// Delete any attachments before switching back (multisite harness requirement).
		foreach ( $this->uploadedAttachments as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->uploadedAttachments = array();

		// Switch back to main site.
		$this->leaveSubsite();

		// Main site must still have its original key.
		$main_key_after = get_option( 'spio_key' );
		$this->assertSame(
			str_repeat( 'a', 20 ),
			$main_key_after['apiKey'],
			'Main site spio_key must not be affected by a key written on the subsite'
		);

		// The subsite key must not be visible on the main site option.
		$this->assertNotSame(
			$subsite_key,
			$main_key_after['apiKey'],
			'Subsite key must be isolated and not bleed into the main site spio_key option'
		);
	}

	// -------------------------------------------------------------------
	// Network settings save pipeline (MultiSiteViewController::processSave)
	// -------------------------------------------------------------------

	/**
	 * Run MultiSiteViewController::processSave() against a crafted $_POST and
	 * return the decoded handleAjaxSave() JSON response.
	 *
	 * processSave() terminates through wp_send_json(); the ajax filters below
	 * turn that plain die into a catchable WPDieException (see
	 * invokeCheckActionAccess for the rationale). Persistence to spio_wpmu is
	 * deferred to a PHP shutdown handler in production, so the model flush is
	 * triggered here explicitly on the controller's own model instance.
	 *
	 * @param array $postFields Form fields as posted by the network settings form.
	 * @return object|null Decoded JSON response of handleAjaxSave().
	 */
	private function runNetworkProcessSave( array $postFields ) {
		$_POST = $postFields;

		$controller = new \ShortPixel\Controller\View\MultiSiteViewController();

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function ( $message ) {
					throw new WPDieException( is_scalar( $message ) ? (string) $message : 'wp_die' );
				};
			}
		);

		$method = new ReflectionMethod( \ShortPixel\Controller\View\MultiSiteViewController::class, 'processSave' );
		$method->setAccessible( true );

		$ob_level = ob_get_level();
		ob_start();
		try {
			$method->invoke( $controller );
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		// The save flow (ErrorController fatal capture) can open an extra
		// buffer that the wp_die exception skips closing — unwind to ours,
		// keeping the innermost captured output (the JSON).
		$output = '';
		while ( ob_get_level() > $ob_level ) {
			$output = ob_get_clean() . $output;
		}
		$_POST = array();

		// Flush the controller's own MultiSettingsModel instance the way the
		// registered PHP shutdown handler would at real request end.
		$ref  = new ReflectionObject( $controller );
		$prop = $ref->getProperty( 'model' );
		$prop->setAccessible( true );
		$prop->getValue( $controller )->onShutdown();

		return json_decode( (string) $output );
	}

	/**
	 * The full network save leg: posted fields must be sanitized, applied to
	 * the MultiSettingsModel and persisted into the spio_wpmu network option.
	 */
	public function test_network_save_persists_posted_settings_to_spio_wpmu() {
		$response = $this->runNetworkProcessSave(
			array(
				'network_settings_override_enabled' => 'on',
				'createWebp'                        => 'on',
				'compressionType'                   => '2',
			)
		);

		$this->assertIsObject( $response, 'processSave must terminate through wp_send_json with a JSON body.' );
		$this->assertTrue( $response->result, 'The ajax save response must report success.' );

		$stored = get_site_option( 'spio_wpmu' );
		$this->assertIsArray( $stored, 'The network save must write the spio_wpmu network option.' );
		$this->assertTrue( (bool) $stored['network_settings_override_enabled'], 'The posted override toggle must persist.' );
		$this->assertTrue( (bool) $stored['createWebp'], 'A posted boolean must persist as true.' );
		$this->assertEquals( 2, $stored['compressionType'], 'A posted scalar must persist sanitized.' );
	}

	/**
	 * Regression test: the self-redirect URL built in
	 * MultiSiteViewController::processSave must carry the full
	 * 'shortpixel-network-settings' slug with no embedded whitespace (a
	 * string literal broken across two physical lines would truncate it to
	 * 'shortpixel-' + newline + indentation).
	 *
	 * We can only observe the URL by intercepting handleAjaxSave() — the
	 * production caller passes redirect='self' so the URL never lands in the
	 * JSON body. A subclass captures both args and short-circuits the
	 * response.
	 */
	public function test_process_save_builds_clean_network_redirect_url() {
		delete_site_option( 'spio_wpmu' );

		$capturing = new class extends \ShortPixel\Controller\View\MultiSiteViewController {
			public $capturedUrl = null;
			protected function handleAjaxSave( $redirect, $url = false ) {
				$this->capturedUrl = $url;
				throw new \WPDieException( 'captured' );
			}
		};

		$_POST = array(
			'network_settings_override_enabled' => 'on',
			'compressionType'                   => '1',
		);

		$method = new ReflectionMethod( $capturing, 'processSave' );
		$method->setAccessible( true );

		$ob_level = ob_get_level();
		ob_start();
		try {
			$method->invoke( $capturing );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		while ( ob_get_level() > $ob_level ) {
			ob_end_clean();
		}
		$_POST = array();

		$this->assertNotNull(
			$capturing->capturedUrl,
			'processSave must have called handleAjaxSave with a URL.'
		);

		// The part value is 'overview' by default (base class) because
		// processSave() doesn't seed display_part to 'network' on its own —
		// this test guards the SLUG, so the part value is unconstrained.
		$this->assertMatchesRegularExpression(
			"/settings\\.php\\?page=shortpixel-network-settings(?:&|&amp;)part=\\w+\$/",
			(string) $capturing->capturedUrl,
			'The redirect must carry the full shortpixel-network-settings slug with no embedded whitespace. '
			. 'Actual URL: ' . (string) $capturing->capturedUrl
		);
	}

	/**
	 * Unchecked checkboxes are absent from the POST body; processSave() must
	 * collapse every stored-but-unposted boolean to false (the same behavior
	 * the site-level save has — and the class of bug behind earlier settings
	 * regressions).
	 */
	public function test_network_save_collapses_unposted_booleans_to_false() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'createWebp'                        => true,
			)
		);

		$response = $this->runNetworkProcessSave(
			array(
				// createWebp deliberately NOT posted — an unchecked checkbox.
				'network_settings_override_enabled' => 'on',
				'compressionType'                   => '1',
			)
		);

		$this->assertIsObject( $response );
		$this->assertTrue( $response->result );

		$stored = get_site_option( 'spio_wpmu' );
		$this->assertFalse( (bool) $stored['createWebp'], 'A stored boolean missing from the POST must collapse to false.' );
		$this->assertTrue( (bool) $stored['network_settings_override_enabled'], 'The posted toggle must stay enabled.' );
	}

	// -------------------------------------------------------------------
	// Site settings menu gating (ShortPixelPlugin::admin_pages)
	// -------------------------------------------------------------------

	/**
	 * Register the admin pages as a site admin and report whether the
	 * per-site ShortPixel settings submenu was added.
	 */
	private function siteSettingsMenuRegistered(): bool {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		// Isolate from menu state leaked by other tests in this process.
		$GLOBALS['submenu'] = array();

		\wpSPIO()->admin_pages();

		$entries = isset( $GLOBALS['submenu']['options-general.php'] ) ? $GLOBALS['submenu']['options-general.php'] : array();
		foreach ( $entries as $entry ) {
			if ( isset( $entry[2] ) && 'wp-shortpixel-settings' === $entry[2] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * With network_settings_override_enabled OR disable_site_settings_page
	 * set at network level, admin_pages() must not register the per-site
	 * settings page for subsite admins.
	 */
	public function test_site_settings_menu_is_suppressed_by_network_gating() {
		update_site_option( 'spio_wpmu', array( 'network_settings_override_enabled' => true ) );
		$this->assertFalse( $this->siteSettingsMenuRegistered(), 'The override toggle must hide the site settings menu.' );

		update_site_option( 'spio_wpmu', array( 'disable_site_settings_page' => true ) );
		$this->assertFalse( $this->siteSettingsMenuRegistered(), 'disable_site_settings_page must hide the site settings menu.' );
	}

	/** Without any network gating, the site settings menu must register normally. */
	public function test_site_settings_menu_registers_without_network_gating() {
		update_site_option( 'spio_wpmu', array() );
		$this->assertTrue( $this->siteSettingsMenuRegistered(), 'With no network gating the site settings menu must be present.' );
	}

	// -------------------------------------------------------------------
	// Override scope + isolation
	// -------------------------------------------------------------------

	/**
	 * The network override is stored network-wide, so it must win over the
	 * locally stored value on ANY subsite — not just the main site (which the
	 * earlier override tests cover).
	 */
	public function test_network_override_applies_on_subsite() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'createWebp'                        => true,
			)
		);

		$this->createAndEnterSubsite();

		$settings             = \wpSPIO()->settings();
		$settings->createWebp = false; // site-stored value on the subsite
		$settings->onShutdown();
		$this->resetPluginSingletons();

		$this->assertTrue( \wpSPIO()->settings()->isNetworkOverrideEnabled(), 'The network toggle must be visible from the subsite.' );
		$this->assertTrue(
			(bool) \wpSPIO()->settings()->createWebp,
			'The network-stored value must win over the subsite-stored value.'
		);

		$this->leaveSubsite();
	}

	/**
	 * currentVersion is per-site runtime state: with the override enabled it
	 * must still read the per-site value. If it resolved to the network
	 * default (''), check_plugin_version() would see a mismatch on every
	 * admin_init and rerun InstallHelper::activatePlugin() (dbDelta on all
	 * tables + wp_cache_flush()) on every admin request.
	 */
	public function test_network_override_does_not_mask_site_current_version() {
		$settings                 = \wpSPIO()->settings();
		$settings->currentVersion = SHORTPIXEL_IMAGE_OPTIMISER_VERSION;
		$settings->onShutdown();

		update_site_option( 'spio_wpmu', array( 'network_settings_override_enabled' => true ) );
		$this->resetPluginSingletons();

		$this->assertTrue( \wpSPIO()->settings()->isNetworkOverrideEnabled() );
		$this->assertSame(
			SHORTPIXEL_IMAGE_OPTIMISER_VERSION,
			\wpSPIO()->settings()->currentVersion,
			'currentVersion must come from the per-site option even with the network override enabled.'
		);
	}

	/**
	 * A site-scoped field stays per-site even when the network option does
	 * store a value for it, and a write followed by a read round-trips.
	 */
	public function test_network_override_never_applies_to_site_scoped_fields() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'currentVersion'                    => '0.0.1',
				'unlistedCounter'                   => 7,
				'redirectedSettings'                => 0,
			)
		);
		$this->resetPluginSingletons();

		$settings                     = \wpSPIO()->settings();
		$settings->currentVersion     = '9.9.9';
		$settings->unlistedCounter    = 3;
		$settings->redirectedSettings = 2;

		$this->assertSame( '9.9.9', $settings->currentVersion );
		$this->assertSame( 3, $settings->unlistedCounter );
		$this->assertSame( 2, $settings->redirectedSettings );
	}

	/**
	 * With the override enabled, admin_init must not rerun the install
	 * routine once the site has recorded the current version.
	 */
	public function test_admin_init_does_not_rerun_install_with_network_override() {
		$settings                 = \wpSPIO()->settings();
		$settings->currentVersion = SHORTPIXEL_IMAGE_OPTIMISER_VERSION;
		$settings->onShutdown();

		update_site_option( 'spio_wpmu', array( 'network_settings_override_enabled' => true ) );
		$this->resetPluginSingletons();

		$dbdelta_calls = 0;
		$counter = function ( $value ) use ( &$dbdelta_calls ) {
			++$dbdelta_calls;
			return $value;
		};
		// activatePlugin() is the only caller that reaches dbDelta here; count its queries.
		add_filter( 'dbdelta_queries', $counter );

		$method = new \ReflectionMethod( \wpSPIO(), 'check_plugin_version' );
		$method->setAccessible( true );
		$method->invoke( \wpSPIO() );

		remove_filter( 'dbdelta_queries', $counter );

		$this->assertSame( 0, $dbdelta_calls, 'check_plugin_version() must not call InstallHelper::activatePlugin() when the version is current.' );
	}

	/**
	 * With the network override enabled, the bulk options (WebP, AVIF,
	 * thumbnails, background mode, AI options) read the network value, so
	 * the bulk page shows them locked and the bulk request does not write
	 * them to the per-site option. A selection that reaches the server
	 * anyway (here WebP ticked) changes nothing: the site option stays
	 * untouched and the plugin keeps reading the network value.
	 */
	public function test_bulk_selection_does_not_write_network_overridden_settings_per_site() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'createWebp'                        => false,
			)
		);
		$this->resetPluginSingletons();

		$this->assertTrue( \wpSPIO()->settings()->isNetworkOverrideEnabled(), 'Sentinel: the override is on.' );
		$this->assertTrue( \wpSPIO()->settings()->isNetworkOverridden( 'createWebp' ), 'createWebp is dictated by the network, so the bulk page shows it locked.' );
		$site_before = get_option( 'spio_settings', array() );
		$this->assertFalse( isset( $site_before['createWebp'] ) && true === $site_before['createWebp'], 'Sentinel: the site option does not hold createWebp=true before the bulk request.' );

		$_POST = array(
			'mediaActive'       => 'true',
			'customActive'      => 'false',
			'webpActive'        => 'true',
			'avifActive'        => 'false',
			'aiActive'          => 'false',
			'backgroundProcess' => 'false',
		);

		$json         = new \stdClass();
		$json->media  = new \stdClass();
		$json->custom = new \stdClass();

		$controller = \ShortPixel\Controller\AjaxController::getInstance();
		$method     = new ReflectionMethod( $controller, 'applyBulkSelection' );
		$method->setAccessible( true );
		try {
			$result = $method->invoke( $controller, $json, array() );
		} finally {
			$_POST = array();
		}
		$this->assertTrue( $result->status, 'Sentinel: the bulk selection request succeeded.' );

		// Same request: the bulk run that follows reads the network value.
		$this->assertFalse( \wpSPIO()->settings()->createWebp, 'The bulk run reads the network WebP value.' );

		\wpSPIO()->settings()->onShutdown();
		$this->resetPluginSingletons();

		// Nothing was written per site for the overridden setting.
		$site_after = get_option( 'spio_settings', array() );
		$this->assertFalse( isset( $site_after['createWebp'] ), 'The bulk request must not write a network-overridden setting to the site option.' );

		// The next page load reads the same network value.
		$this->assertFalse( \wpSPIO()->settings()->createWebp, 'The next page load reads the network WebP value.' );
	}

	/**
	 * With the network override enabled, the selection panel of the bulk
	 * page shows every option the network dictates as disabled, with a note
	 * that the network administrator sets them: thumbnails, the three AI
	 * options, WebP, AVIF and background mode. A switch left enabled would
	 * let the user make a choice that is never saved.
	 */
	public function test_bulk_selection_panel_shows_network_overridden_options_locked() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				// Thumbnails off: only then the panel offers the thumbnails switch.
				'processThumbnails'                 => false,
				// AI on: only then the panel offers the AI options.
				'enable_ai'                         => true,
			)
		);
		$this->resetPluginSingletons();

		$settings = \wpSPIO()->settings();
		$this->assertTrue( $settings->isNetworkOverrideEnabled(), 'Sentinel: the override is on.' );
		$this->assertFalse( (bool) $settings->processThumbnails, 'Sentinel: thumbnail processing reads off from the network.' );
		$this->assertTrue( (bool) $settings->enable_ai, 'Sentinel: AI reads on from the network.' );

		$ref        = new ReflectionClass( \ShortPixel\Controller\View\BulkViewController::class );
		$controller = $ref->newInstanceWithoutConstructor();

		$viewProp = new ReflectionProperty( \ShortPixel\ViewController::class, 'view' );
		$viewProp->setAccessible( true );
		$approxMethod = $ref->getMethod( 'getApproxData' );
		$approxMethod->setAccessible( true );
		$view          = new \stdClass();
		$view->notices = null;
		$view->data    = null;
		$view->approx  = $approxMethod->invoke( $controller );
		$viewProp->setValue( $controller, $view );

		$level = ob_get_level();
		ob_start();
		try {
			$controller->loadView( 'bulk/part-selection', false );
			$html = (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}

		$this->assertStringContainsString( 'data-action="CreateBulk"', $html, 'Sentinel: the panel rendered to its last button.' );

		$locked = array(
			'thumbnails_checkbox',
			'autoai_checkbox',
			'aipreserve_checkbox',
			'ai_content_replace_select',
			'webp_checkbox',
			'avif_checkbox',
			'background_checkbox',
		);
		foreach ( $locked as $id ) {
			$this->assertSame( 1, preg_match( '/<(?:input|select)\b[^>]*\bid="' . preg_quote( $id, '/' ) . '"[^>]*>/', $html, $match ), "Sentinel: the panel holds one input or select with id $id." );
			$this->assertMatchesRegularExpression( '/\sdisabled[\s>\/]/', $match[0], "$id is dictated by the network and must be shown disabled." );
		}

		// The media and custom switches are not settings: they stay usable.
		foreach ( array( 'media_checkbox', 'custom_checkbox' ) as $id ) {
			$this->assertSame( 1, preg_match( '/<input\b[^>]*\bid="' . preg_quote( $id, '/' ) . '"[^>]*>/', $html, $match ), "Sentinel: the panel holds one input with id $id." );
			$this->assertStringNotContainsString( 'disabled', $match[0], "$id is not a network setting and must stay enabled." );
		}

		$this->assertSame( 3, substr_count( $html, 'class="network-locked"' ), 'Each of the three option groups (thumbnails, AI, WebP/AVIF/background) carries the network note.' );
	}

	/**
	 * A fresh install removes EXIF by default
	 * (InstallHelper::activatePlugin() writes exif=0 when the site has no
	 * settings yet). With the network override enabled the site reads the
	 * network value, so the install stores the same default in the network
	 * option when that holds no `exif` key: a new site of such a network
	 * removes EXIF, like a new single-site install.
	 */
	public function test_fresh_install_exif_default_applies_under_network_override() {
		update_site_option( 'spio_wpmu', array( 'network_settings_override_enabled' => true ) );

		$blog_id = (int) self::factory()->blog->create();
		switch_to_blog( $blog_id );
		delete_option( 'spio_settings' );
		$this->resetPluginSingletons();

		$this->assertFalse( get_option( 'spio_settings', false ), 'Sentinel: the new site has no settings yet, so this is a fresh install.' );
		$this->assertTrue( \wpSPIO()->settings()->isNetworkOverrideEnabled(), 'Sentinel: the override is visible from the new site.' );

		InstallHelper::activatePlugin();
		\wpSPIO()->settings()->onShutdown();
		$this->resetPluginSingletons();

		// SENTINEL: the fresh-install default was written for this site.
		$stored = get_option( 'spio_settings' );
		$this->assertIsArray( $stored, 'Sentinel: the install stored the site settings.' );
		$this->assertSame( 0, $stored['exif'] ?? null, 'Sentinel: the fresh install stored exif=0 (remove EXIF) for the site.' );

		$network = get_site_option( 'spio_wpmu' );
		$this->assertSame( 0, $network['exif'] ?? null, 'The fresh install stores exif=0 in the network option when it holds no exif key.' );
		$this->assertTrue( $network['network_settings_override_enabled'] ?? null, 'The other network settings are kept.' );

		$this->assertSame( 0, \wpSPIO()->settings()->exif, 'The new site reads exif 0 (remove EXIF) through the network override.' );

		$this->leaveSubsite();
	}

	/**
	 * The fresh-install EXIF default only fills an empty network option: an
	 * `exif` value the network admin saved (here 1, keep EXIF) is kept, and
	 * the overridden new site reads it.
	 */
	public function test_fresh_install_keeps_network_exif_choice() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'exif'                              => 1,
			)
		);

		$blog_id = (int) self::factory()->blog->create();
		switch_to_blog( $blog_id );
		delete_option( 'spio_settings' );
		$this->resetPluginSingletons();

		$this->assertFalse( get_option( 'spio_settings', false ), 'Sentinel: the new site has no settings yet, so this is a fresh install.' );

		InstallHelper::activatePlugin();
		\wpSPIO()->settings()->onShutdown();
		$this->resetPluginSingletons();

		$network = get_site_option( 'spio_wpmu' );
		$this->assertSame( 1, $network['exif'] ?? null, 'The network admin\'s exif choice must not be replaced by the fresh-install default.' );
		$this->assertSame( 1, \wpSPIO()->settings()->exif, 'The new site reads the network exif choice.' );

		$this->leaveSubsite();
	}

	/**
	 * The API key lives in the per-site spio_key option (ApiKeyModel), outside
	 * the SettingsModel schema — the network override must never mask it.
	 * Pinning this explicitly so a refactor that routes the key through the
	 * settings override path gets caught.
	 */
	public function test_api_key_is_not_masked_by_network_override() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'apiKey'                            => str_repeat( 'x', 20 ), // must never be consulted
			)
		);
		$this->resetPluginSingletons();

		$keyControl = \ShortPixel\Controller\ApiKeyController::getInstance();
		$this->assertSame(
			str_repeat( 'a', 20 ),
			$keyControl->getKeyModel()->getKey(),
			'The API key comes from the per-site spio_key option and must not be masked by the network override.'
		);
		$this->assertTrue( $keyControl->keyIsVerified(), 'The site key must stay verified with the override enabled.' );
	}

	// -------------------------------------------------------------------
	// Network settings page rendering
	// -------------------------------------------------------------------

	/**
	 * Render the network settings page and assert the Network Control tab is
	 * functional: the override toggle input exists (part-network-override.php
	 * present) and the form posts the 'save-multi-settings' screen action.
	 */
	public function test_network_settings_page_renders_override_toggle_and_form_action() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin_id );
		wp_set_current_user( $admin_id );

		$_POST = array();

		$controller = new \ShortPixel\Controller\View\MultiSiteViewController();
		ob_start();
		$controller->load();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'id="tab-network"', $html, 'The Network Control tab must render (part-network-override.php present).' );
		$this->assertStringContainsString( 'name="network_settings_override_enabled"', $html, 'The override toggle input must be present.' );
		$this->assertStringContainsString( 'value="save-multi-settings"', $html, 'The form_action field must post the network save action.' );
	}

	// -------------------------------------------------------------------
	// Network value sanitization on the site read path
	// -------------------------------------------------------------------

	/**
	 * Values stored dirty at network level (bad type, markup) must come out
	 * sanitized when a site reads them through the override path
	 * (SettingsModel::__get → MultiSettingsModel::__get → sanitize()).
	 */
	public function test_dirty_network_values_are_sanitized_on_site_read() {
		update_site_option(
			'spio_wpmu',
			array(
				'network_settings_override_enabled' => true,
				'compressionType'                   => '2<script>alert(1)</script>',
				'createWebp'                        => 'yes',
			)
		);
		$this->resetPluginSingletons();

		$settings = \wpSPIO()->settings();
		$this->assertSame( 2, $settings->compressionType, 'A dirty int must be cast clean by the sanitizer on the override read path.' );
		$this->assertTrue( (bool) $settings->createWebp, 'A truthy string must sanitize to a boolean true.' );
	}

	// -------------------------------------------------------------------
	// Network URL rewrite must be idempotent
	// -------------------------------------------------------------------

	/**
	 * Read the protected $url property from a ViewController instance via
	 * reflection (the property is declared protected on the base class and
	 * MultiSiteViewController overrides only the setter).
	 *
	 * @param object $controller Instance to read from.
	 * @return mixed             The stored URL, or null if unset.
	 */
	private function readControllerUrl( object $controller ) {
		$ref  = new ReflectionClass( \ShortPixel\ViewController::class );
		$prop = $ref->getProperty( 'url' );
		$prop->setAccessible( true );
		return $prop->getValue( $controller );
	}

	/**
	 * Regression test: the AJAX save flow reads request_url from
	 * $_POST['request_url'], which is populated from window.location on the
	 * client — and on a network-admin page window.location already contains
	 * '/wp-admin/network/'. An unguarded
	 * str_replace('/wp-admin/', '/wp-admin/network/', $url) would rewrite it
	 * to '…/wp-admin/network/network/…', breaking the redirect after saving
	 * network settings with an API key change.
	 *
	 * MultiSiteViewController::setControllerURL wraps the rewrite in
	 * `if (false === strpos($url, '/wp-admin/network/'))`, making the method
	 * idempotent for callers that already pass a network-admin URL while
	 * preserving the rewrite for callers that don't (single-site
	 * routes that reach the network controller via routing flags).
	 *
	 * Sentinel guards:
	 *   - Two independent call paths (already-network vs plain-admin) are
	 *     exercised on the SAME instance in sequence, so any state-order bug
	 *     surfaces.
	 *   - The plain-admin case asserts the FULL rewritten URL (not just
	 *     "contains network") so a fix that dropped the rewrite entirely
	 *     would fail loudly instead of false-passing on the idempotency
	 *     assertion.
	 *   - The already-network case asserts assertSame (strict identity, no
	 *     coercion) so a stray trim or trailing-slash mutation is caught.
	 */
	public function test_setControllerURL_is_idempotent_for_network_admin_urls() {
		$controller = new \ShortPixel\Controller\View\MultiSiteViewController();

		// Case (i): a plain /wp-admin/ URL (single-site route) must be
		// rewritten to /wp-admin/network/ so the AJAX redirect targets the
		// network settings screen.
		$plain = '/wp-admin/settings.php?page=shortpixel-network-settings&part=network';
		$controller->setControllerURL( $plain );
		$this->assertSame(
			'/wp-admin/network/settings.php?page=shortpixel-network-settings&part=network',
			$this->readControllerUrl( $controller ),
			'A plain /wp-admin/ URL must still be rewritten to /wp-admin/network/ — dropping the rewrite entirely would break single-site → network routing.'
		);

		// Case (ii): a URL already carrying /wp-admin/network/ (the shape
		// AJAX save receives, because window.location on a
		// network-admin page already contains /network/) must pass through
		// UNCHANGED — an unguarded str_replace would double it to
		// /wp-admin/network/network/, breaking the redirect after save.
		$already = '/wp-admin/network/settings.php?page=shortpixel-network-settings&part=network';
		$controller->setControllerURL( $already );
		$stored = $this->readControllerUrl( $controller );
		$this->assertSame(
			$already,
			$stored,
			'A URL that already contains /wp-admin/network/ must pass through unchanged (an unguarded str_replace produces /wp-admin/network/network/, breaking the network-settings redirect).'
		);
		$this->assertStringNotContainsString(
			'/wp-admin/network/network/',
			(string) $stored,
			'Sentinel: the doubled /wp-admin/network/network/ shape must never appear.'
		);
	}
}
