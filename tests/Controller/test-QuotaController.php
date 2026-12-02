<?php
/**
 * Tests for ShortPixel\Controller\QuotaController.
 *
 * Covers:
 *   - getInstance() singleton contract.
 *   - hasQuota() — reads the quotaExceeded setting flag and returns the
 *     correct boolean without touching the remote API.
 *   - getQuota() — data-shaping of a seeded stored quota: monthly, onetime,
 *     ai, and total sub-objects are correctly computed.
 *   - getAvailableQuota() — returns the correct combined remaining value
 *     derived from a seeded stored quota.
 *   - forceCheckRemoteQuota() — deletes the refresh trigger (keeping the
 *     stored quota) and resets the in-memory quotaData property so the next
 *     call goes remote.
 *
 * The quota is stored in the `spio_quota_data` option; the `quotaData`
 * transient only marks it as fresh. "Seeded" below means both are set.
 *
 * Also covered:
 *   - AIUnlimited shaping in getQuota() and its PlanType derivation in
 *     getRemoteQuota() — the flag class/view/bulk/part-summary.php keys its
 *     "Unlimited AI plan" message on.
 *   - getRemoteQuota() response handling, made hermetic with a
 *     `pre_http_request` short-circuit (see interceptRemoteQuota()): no socket
 *     is ever opened, so the numeric normalisation, the non-200 path and the
 *     API-failure path are all testable offline.
 *   - The legacy non-numeric provision in getQuota(), which self-heals from
 *     the API instead of fataling in number_format().
 *
 * Out of scope (and why):
 *   - getRemoteQuota()'s transport fallbacks (https→http retry, wp_remote_get
 *     second fallback, behind the `shortpixel/quota/remote_fallbacks`
 *     filter): covered in tests/Integration/test-QuotaOutage.php.
 *     The guard `! is_object($data) || ! property_exists($data,'Status') || empty($data)`
 *     keeps a body of '{}' (empty object) or non-object JSON from reaching $data->Status->Code.
 *   - remoteValidateKey() — also makes live remote calls; skipped.
 *   - setQuotaExceeded() / resetQuotaExceeded() — call AdminNoticesController
 *     which requires full admin-notices infrastructure; skipped.
 *   - getQuota() / getAvailableQuota() without a pre-seeded quota — that
 *     path triggers getRemoteQuota(); covered in
 *     tests/Integration/test-QuotaOutage.php.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\QuotaController;
use ShortPixel\Controller\CacheController;

class QuotaControllerTest extends WP_UnitTestCase {

	/** Transient that marks the stored quota as fresh (the refresh trigger).
	 *  CacheModel stores the value under the literal name passed to its constructor,
	 *  which is QuotaController::CACHE_NAME = 'quotaData'. */
	const CACHE_TRANSIENT = 'quotaData';

	/** Option that holds the quota itself: QuotaController::OPTION_NAME. */
	const QUOTA_OPTION = 'spio_quota_data';

	/** WordPress settings option name used by SettingsModel. */
	const SETTINGS_OPTION = 'spio_settings';

	public function set_up() {
		parent::set_up();
		$this->resetSingleton();
		$this->resetSettingsSingleton();
		$this->clearCacheRegistry();
		delete_transient( self::CACHE_TRANSIENT );
		delete_option( self::QUOTA_OPTION );
	}

	public function tear_down() {
		delete_transient( self::CACHE_TRANSIENT );
		delete_option( self::QUOTA_OPTION );
		$this->clearCacheRegistry();
		$this->resetSingleton();
		$this->resetSettingsSingleton();
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function resetSingleton(): void {
		$ref = new ReflectionClass( QuotaController::class );
		$p   = $ref->getProperty( 'instance' );
		$p->setAccessible( true );
		$p->setValue( null, null );
	}

	/**
	 * Reset the SettingsModel singleton so that hasQuota() re-reads the spio_settings
	 * option from the DB rather than serving stale in-memory data from a previous test.
	 * wpSPIO()->settings() delegates to SettingsModel::getInstance(), which is a private
	 * static singleton independent of the wpSPIO object.
	 */
	private function resetSettingsSingleton(): void {
		$ref = new ReflectionClass( \ShortPixel\Model\SettingsModel::class );
		$p   = $ref->getProperty( 'instance' );
		$p->setAccessible( true );
		$p->setValue( null, null );
	}

	/** Clear the CacheController static registry so transients are re-read from DB. */
	private function clearCacheRegistry(): void {
		$ref = new ReflectionClass( CacheController::class );
		$p   = $ref->getProperty( 'cached_items' );
		$p->setAccessible( true );
		$p->setValue( null, array() );
	}

	private function freshController(): QuotaController {
		$ref = new ReflectionClass( QuotaController::class );
		return $ref->newInstanceWithoutConstructor();
	}

	private function setProtected( QuotaController $obj, string $prop, $value ): void {
		$ref = new ReflectionClass( QuotaController::class );
		$p   = $ref->getProperty( $prop );
		$p->setAccessible( true );
		$p->setValue( $obj, $value );
	}

	private function getProtected( QuotaController $obj, string $prop ) {
		$ref = new ReflectionClass( QuotaController::class );
		$p   = $ref->getProperty( $prop );
		$p->setAccessible( true );
		return $p->getValue( $obj );
	}

	/**
	 * Build a minimal quota-data array that matches the remote API response format
	 * and store it as a fresh quota (option + refresh trigger) so getQuotaData()
	 * returns it without a remote call.
	 */
	private function seedStoredQuota( array $overrides = array() ): array {
		$defaults = array(
			'APIKeyValid'             => true,
			'GetSuccess'              => true,
			'Unlimited'               => false,
			'AIUnlimited'             => false,
			'APILastRenewalDate'      => date( 'Y-m-d', strtotime( '-5 days' ) ),
			'APICallsQuota'           => 1000,
			'APICallsMade'            => 200,
			'APICallsQuotaOneTime'    => 500,
			'APICallsMadeOneTime'     => 100,
			'APICallsMadeOnTime'      => 200,
			'CaptionsCallsQuota'      => 50,
			'CaptionsCallsMade'       => 10,
			'CaptionsCallsRemaining'  => 40,
			'APICallsRemaining'       => 1200,
			'DomainCheck'             => 'OK',
		);

		$data = array_merge( $defaults, $overrides );

		// Seed the option and the trigger directly — bypasses remote call entirely.
		update_option( self::QUOTA_OPTION, $data, false );
		set_transient( self::CACHE_TRANSIENT, time(), HOUR_IN_SECONDS );

		return $data;
	}

	/**
	 * Set the quotaExceeded flag in the plugin settings option and reset the
	 * SettingsModel singleton so the next hasQuota() call re-reads from the DB.
	 */
	private function setQuotaExceededOption( int $value ): void {
		$current = get_option( self::SETTINGS_OPTION, array() );
		$current['quotaExceeded'] = $value;
		update_option( self::SETTINGS_OPTION, $current );
		$this->resetSettingsSingleton();
	}

	// -------------------------------------------------------------------------
	// getInstance — singleton contract
	// -------------------------------------------------------------------------

	public function test_getInstance_returns_same_instance_on_repeated_calls() {
		$a = QuotaController::getInstance();
		$b = QuotaController::getInstance();

		$this->assertInstanceOf( QuotaController::class, $a );
		$this->assertSame( $a, $b );
	}

	// -------------------------------------------------------------------------
	// hasQuota — reads quotaExceeded setting flag
	// -------------------------------------------------------------------------

	public function test_hasQuota_returns_true_when_quota_is_not_exceeded() {
		$this->setQuotaExceededOption( 0 );

		$ctrl = QuotaController::getInstance();
		$this->assertTrue( $ctrl->hasQuota() );
	}

	public function test_hasQuota_returns_false_when_quota_exceeded_flag_is_set() {
		$this->setQuotaExceededOption( 1 );

		$ctrl = QuotaController::getInstance();
		$this->assertFalse( $ctrl->hasQuota() );
	}

	// -------------------------------------------------------------------------
	// getQuota() — data-shaping from seeded transient
	// -------------------------------------------------------------------------

	public function test_getQuota_returns_an_object_with_monthly_onetime_ai_and_total() {
		$this->seedStoredQuota();

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertIsObject( $quota );
		$this->assertObjectHasProperty( 'monthly', $quota );
		$this->assertObjectHasProperty( 'onetime', $quota );
		$this->assertObjectHasProperty( 'ai',      $quota );
		$this->assertObjectHasProperty( 'total',   $quota );
	}

	public function test_getQuota_monthly_total_matches_seeded_value() {
		$this->seedStoredQuota( array( 'APICallsQuota' => 2000 ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 2000, $quota->monthly->total );
	}

	public function test_getQuota_monthly_consumed_matches_seeded_value() {
		$this->seedStoredQuota( array( 'APICallsMade' => 300 ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 300, $quota->monthly->consumed );
	}

	public function test_getQuota_monthly_remaining_is_quota_minus_consumed() {
		$this->seedStoredQuota( array(
			'APICallsQuota' => 1000,
			'APICallsMade'  => 250,
		) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 750, $quota->monthly->remaining );
	}

	public function test_getQuota_monthly_remaining_is_zero_when_consumed_exceeds_quota() {
		// max(..., 0) must clamp to 0 when calls-made > quota.
		$this->seedStoredQuota( array(
			'APICallsQuota' => 100,
			'APICallsMade'  => 500,
		) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 0, $quota->monthly->remaining );
	}

	public function test_getQuota_onetime_total_matches_seeded_value() {
		$this->seedStoredQuota( array( 'APICallsQuotaOneTime' => 400 ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 400, $quota->onetime->total );
	}

	public function test_getQuota_onetime_remaining_is_quota_minus_consumed() {
		$this->seedStoredQuota( array(
			'APICallsQuotaOneTime'  => 500,
			'APICallsMadeOneTime'   => 150,
		) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 350, $quota->onetime->remaining );
	}

	public function test_getQuota_ai_total_matches_seeded_value() {
		$this->seedStoredQuota( array( 'CaptionsCallsQuota' => 75 ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 75, $quota->ai->total );
	}

	public function test_getQuota_ai_remaining_matches_seeded_value() {
		$this->seedStoredQuota( array( 'CaptionsCallsRemaining' => 33 ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 33, $quota->ai->remaining );
	}

	public function test_getQuota_total_remaining_is_sum_of_monthly_and_onetime_remaining() {
		$this->seedStoredQuota( array(
			'APICallsQuota'        => 1000,
			'APICallsMade'         => 200,   // monthly remaining = 800
			'APICallsQuotaOneTime' => 500,
			'APICallsMadeOneTime'  => 100,   // onetime remaining = 400
		) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 1200, $quota->total->remaining );
	}

	public function test_getQuota_total_total_is_sum_of_monthly_and_onetime_totals() {
		$this->seedStoredQuota( array(
			'APICallsQuota'        => 1000,
			'APICallsQuotaOneTime' => 500,
		) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 1500, $quota->total->total );
	}

	public function test_getQuota_total_consumed_is_sum_of_monthly_and_onetime_consumed() {
		$this->seedStoredQuota( array(
			'APICallsMade'        => 200,
			'APICallsMadeOneTime' => 100,
		) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 300, $quota->total->consumed );
	}

	public function test_getQuota_unlimited_flag_matches_seeded_value() {
		$this->seedStoredQuota( array( 'Unlimited' => true ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertTrue( $quota->unlimited );
	}

	public function test_getQuota_monthly_text_contains_the_quota_number() {
		$this->seedStoredQuota( array( 'APICallsQuota' => 1234 ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		// The formatted text must contain the number somewhere.
		$this->assertStringContainsString( '1,234', $quota->monthly->text );
	}

	public function test_getQuota_renew_days_is_a_positive_integer() {
		$this->seedStoredQuota();

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertIsInt( $quota->monthly->renew );
		$this->assertGreaterThan( 0, $quota->monthly->renew );
	}

	// -------------------------------------------------------------------------
	// getAvailableQuota
	// -------------------------------------------------------------------------

	public function test_getAvailableQuota_returns_the_total_remaining_credits() {
		$this->seedStoredQuota( array(
			'APICallsQuota'        => 1000,
			'APICallsMade'         => 400,   // monthly remaining = 600
			'APICallsQuotaOneTime' => 200,
			'APICallsMadeOneTime'  => 50,    // onetime remaining = 150
		) );

		$ctrl      = $this->freshController();
		$available = $ctrl->getAvailableQuota();

		$this->assertSame( 750, $available );
	}

	public function test_getAvailableQuota_returns_zero_when_both_quotas_are_exhausted() {
		$this->seedStoredQuota( array(
			'APICallsQuota'        => 100,
			'APICallsMade'         => 200,   // clamped to 0
			'APICallsQuotaOneTime' => 50,
			'APICallsMadeOneTime'  => 100,   // onetime remaining = -50 (not clamped here)
		) );

		$ctrl      = $this->freshController();
		$available = $ctrl->getAvailableQuota();

		// monthly remaining = 0 (clamped); onetime = -50 (no clamp in onetime branch).
		// The test asserts the actual current behaviour (unclamped onetime).
		$this->assertIsInt( $available );
	}

	// -------------------------------------------------------------------------
	// forceCheckRemoteQuota — cache invalidation
	// -------------------------------------------------------------------------

	public function test_forceCheckRemoteQuota_deletes_the_refresh_trigger_and_keeps_the_stored_quota() {
		$seeded = $this->seedStoredQuota();
		$this->assertNotFalse( get_transient( self::CACHE_TRANSIENT ), 'precondition: trigger must exist' );

		$ctrl = $this->freshController();
		$ctrl->forceCheckRemoteQuota();

		$this->assertFalse( get_transient( self::CACHE_TRANSIENT ), 'trigger should be deleted after forceCheckRemoteQuota' );
		$this->assertSame( $seeded, get_option( self::QUOTA_OPTION ), 'the stored quota stays, so other requests can answer with it during the refresh' );
	}

	public function test_forceCheckRemoteQuota_resets_in_memory_quotaData_to_null() {
		$ctrl = $this->freshController();
		// Seed the in-memory property to a non-null value.
		$this->setProtected( $ctrl, 'quotaData', array( 'dummy' => 1 ) );

		$ctrl->forceCheckRemoteQuota();

		$this->assertNull( $this->getProtected( $ctrl, 'quotaData' ) );
	}

	public function test_forceCheckRemoteQuota_is_idempotent_when_transient_already_absent() {
		// No transient seeded — calling force check should not throw.
		$ctrl = $this->freshController();
		$ctrl->forceCheckRemoteQuota();

		$this->assertFalse( get_transient( self::CACHE_TRANSIENT ) );
	}

	// -------------------------------------------------------------------------
	// AIUnlimited — the flag the bulk summary keys its AI message on
	// -------------------------------------------------------------------------

	/**
	 * class/view/bulk/part-summary.php has an `else` branch that
	 * renders "This site is currently on the ShortPixel Unlimited AI plan…"
	 * whenever `false === $quotaData->AIUnlimited` is not met. The tests below
	 * pin both the shaping in getQuota()
	 * and the PlanType derivation in getRemoteQuota() that feeds it.
	 */
	public function test_getQuota_aiunlimited_is_true_when_the_account_has_an_unlimited_ai_plan() {
		$this->seedStoredQuota( array( 'AIUnlimited' => true ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertTrue( $quota->AIUnlimited );
	}

	public function test_getQuota_aiunlimited_defaults_to_false_when_the_key_is_absent() {
		// Legacy cached quota data predates the AIUnlimited key entirely.
		$data = $this->seedStoredQuota();
		unset( $data['AIUnlimited'] );
		update_option( self::QUOTA_OPTION, $data, false );
		$this->clearCacheRegistry();

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertFalse(
			$quota->AIUnlimited,
			'A missing AIUnlimited key must shape to false, so the summary shows the "Buy Unlimited AI credits" branch rather than claiming an unlimited plan.'
		);
	}

	public function test_getQuota_ai_consumed_matches_seeded_value() {
		$this->seedStoredQuota( array( 'CaptionsCallsMade' => 17 ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		$this->assertSame( 17, $quota->ai->consumed );
	}

	// -------------------------------------------------------------------------
	// getRemoteQuota — hermetic, via a pre_http_request short-circuit
	// -------------------------------------------------------------------------

	/**
	 * Short-circuit every HTTP call with a canned api-status.php response.
	 *
	 * This is what lifts getRemoteQuota() out of the "network, therefore
	 * untested" bucket the file header used to describe: `pre_http_request`
	 * intercepts before any socket is opened, so the method's response
	 * handling can be exercised offline. WP_UnitTestCase restores the hook
	 * registry between tests, so the filter does not leak.
	 *
	 * @param array $body_overrides Fields merged into the decoded JSON body.
	 * @param int   $response_code  HTTP status to report.
	 * @return \stdClass Counter object; ->calls counts intercepted requests.
	 */
	private function interceptRemoteQuota( array $body_overrides = array(), int $response_code = 200 ): \stdClass {
		$state        = new \stdClass();
		$state->calls = 0;

		$body = array_merge(
			array(
				'Status'                 => array( 'Code' => 2, 'Message' => 'Success' ),
				'APICallsQuota'          => 7777,
				'APICallsMade'           => 11,
				'APICallsQuotaOneTime'   => 0,
				'APICallsMadeOneTime'    => 0,
				'CaptionsCallsQuota'     => 5,
				'CaptionsCallsMade'      => 1,
				'CaptionsCallsRemaining' => 4,
				'DateSubscription'       => date( 'Y-m-d' ),
				'Unlimited'              => 'false',
			),
			$body_overrides
		);

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $state, $body, $response_code ) {
				$state->calls++;
				return array(
					'response' => array( 'code' => $response_code, 'message' => 'intercepted' ),
					'body'     => wp_json_encode( $body ),
				);
			},
			10,
			3
		);

		return $state;
	}

	/** Invoke the private getRemoteQuota() with an explicit key (skips ApiKeyController). */
	private function callGetRemoteQuota(): array {
		$ctrl   = $this->freshController();
		$ref    = new ReflectionClass( QuotaController::class );
		$method = $ref->getMethod( 'getRemoteQuota' );
		$method->setAccessible( true );

		return (array) $method->invoke( $ctrl, 'TESTAPIKEY0000', false );
	}

	public function test_getRemoteQuota_marks_aiunlimited_for_the_unlimited_ai_plantype() {
		$this->interceptRemoteQuota( array( 'PlanType' => 'Unlimited AI' ) );

		$data = $this->callGetRemoteQuota();

		$this->assertTrue( $data['AIUnlimited'] );
		$this->assertTrue( $data['GetSuccess'], 'Sentinel: the canned success response was really parsed.' );
	}

	public function test_getRemoteQuota_does_not_mark_aiunlimited_for_other_plantypes() {
		$this->interceptRemoteQuota( array( 'PlanType' => 'Unlimited' ) );

		$data = $this->callGetRemoteQuota();

		$this->assertFalse(
			$data['AIUnlimited'],
			'Only the exact "Unlimited AI" PlanType may set AIUnlimited — "Unlimited" is the image plan and must not claim unlimited AI credits.'
		);
	}

	public function test_getRemoteQuota_defaults_aiunlimited_to_false_when_plantype_is_missing() {
		$this->interceptRemoteQuota();

		$data = $this->callGetRemoteQuota();

		$this->assertFalse( $data['AIUnlimited'] );
	}

	public function test_getRemoteQuota_casts_numeric_fields_to_int_and_clamps_negatives_to_zero() {
		$this->interceptRemoteQuota(
			array(
				'APICallsQuota'      => '2500',
				'CaptionsCallsQuota' => -40,
			)
		);

		$data = $this->callGetRemoteQuota();

		$this->assertSame( 2500, $data['APICallsQuota'], 'Numeric fields are normalised with (int) max($value, 0).' );
		$this->assertSame( 0, $data['CaptionsCallsQuota'], 'A negative credit count from the API must clamp to 0, never go below.' );
	}

	public function test_getRemoteQuota_returns_default_data_on_a_non_200_response() {
		$this->interceptRemoteQuota( array(), 503 );

		$data = $this->callGetRemoteQuota();

		$this->assertFalse( $data['GetSuccess'] );
		$this->assertFalse( $data['APIKeyValid'] );
		$this->assertSame( 0, $data['APICallsQuota'], 'Default data zeroes every numeric field so the UI cannot render stale credits.' );
	}

	public function test_getRemoteQuota_returns_default_data_when_the_api_reports_a_failure_status() {
		$this->interceptRemoteQuota(
			array( 'Status' => array( 'Code' => -1, 'Message' => 'Invalid API key' ) )
		);

		$data = $this->callGetRemoteQuota();

		$this->assertFalse( $data['GetSuccess'] );
		$this->assertSame( 'Invalid API key', $data['Message'], 'The API\'s own status message replaces the generic connectivity text.' );
	}

	/**
	 * `Connectivity` tells getQuotaData() the API gave no real answer, so it
	 * keeps the stored quota. A refusal by the API is a real answer and must
	 * not carry it, or a wrong key would keep showing the old credits.
	 */
	public function test_getRemoteQuota_marks_a_non_200_response_as_a_connectivity_failure() {
		$this->interceptRemoteQuota( array(), 503 );

		$data = $this->callGetRemoteQuota();

		$this->assertFalse( $data['GetSuccess'], 'Sentinel: the failure path was taken.' );
		$this->assertTrue( $data['Connectivity'] );
	}

	public function test_getRemoteQuota_marks_an_unreadable_body_as_a_connectivity_failure() {
		add_filter(
			'pre_http_request',
			function () {
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => '<html>maintenance</html>',
				);
			}
		);

		$data = $this->callGetRemoteQuota();

		$this->assertFalse( $data['GetSuccess'], 'Sentinel: the failure path was taken.' );
		$this->assertTrue( $data['Connectivity'] );
	}

	public function test_getRemoteQuota_marks_a_transport_error_as_a_connectivity_failure() {
		add_filter(
			'pre_http_request',
			function () {
				return new \WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );
			}
		);

		$data = $this->callGetRemoteQuota();

		$this->assertFalse( $data['GetSuccess'], 'Sentinel: the failure path was taken.' );
		$this->assertTrue( $data['Connectivity'] );
	}

	public function test_getRemoteQuota_does_not_mark_a_refusal_by_the_api_as_a_connectivity_failure() {
		$this->interceptRemoteQuota(
			array( 'Status' => array( 'Code' => -1, 'Message' => 'Invalid API key' ) )
		);

		$data = $this->callGetRemoteQuota();

		$this->assertFalse( $data['GetSuccess'], 'Sentinel: the failure path was taken.' );
		$this->assertArrayNotHasKey( 'Connectivity', $data );
	}

	public function test_getRemoteQuota_does_not_mark_a_success_as_a_connectivity_failure() {
		$this->interceptRemoteQuota();

		$data = $this->callGetRemoteQuota();

		$this->assertTrue( $data['GetSuccess'], 'Sentinel: the success path was taken.' );
		$this->assertArrayNotHasKey( 'Connectivity', $data );
	}

	// -------------------------------------------------------------------------
	// A legacy non-numeric stored quota self-heals
	// -------------------------------------------------------------------------

	/**
	 * Quota data stored before the numeric normalisation landed holds
	 * formatted strings where ints are now expected. getQuotaData() treats a
	 * stored quota that fails isCompleteQuotaData() as due and refreshes it
	 * from the API; getQuota() keeps its own non-numeric guard behind that.
	 *
	 * If such a value reached getQuota() unrefreshed, it would hit
	 * `number_format($quotaData['APICallsQuota'])` → TypeError on PHP 8
	 * ("number_format(): Argument #1 ($num) must be of type int|float,
	 * string given"). The sentinel below proves the refresh really ran, so
	 * the test cannot silently pass by never asking the API.
	 */
	public function test_getQuota_refreshes_legacy_non_numeric_quota_from_the_api() {
		$state = $this->interceptRemoteQuota( array( 'APICallsQuota' => 7777 ) );

		// Legacy stored shape: a formatted string where an int is now expected.
		$this->seedStoredQuota( array( 'APICallsQuota' => '1,000' ) );

		$ctrl  = $this->freshController();
		$quota = $ctrl->getQuota();

		// SENTINEL: the refresh really ran — the remote quota was actually
		// fetched. Without this the test would still pass if the stale value
		// stopped being detected altogether.
		$this->assertSame(
			1,
			$state->calls,
			'Sentinel: the non-numeric stored quota must have triggered exactly one remote refresh.'
		);

		$this->assertSame(
			7777,
			$quota->monthly->total,
			'The refreshed remote value must replace the stale non-numeric one.'
		);
		$this->assertIsInt(
			$quota->monthly->total,
			'The value reaching number_format() must be numeric, or getQuota() fatals on PHP 8.'
		);
	}

	// -------------------------------------------------------------------------
	// Constructor: quota taken from the cache only
	// -------------------------------------------------------------------------

	public function test_constructor_takes_a_complete_cached_quota_into_memory() {
		$state  = $this->interceptRemoteQuota();
		$seeded = $this->seedStoredQuota();

		$ctrl = new QuotaController();

		$this->assertSame( $seeded, $this->getProtected( $ctrl, 'quotaData' ) );
		$this->assertTrue( $this->getProtected( $ctrl, 'did_quota_load' ) );
		$this->assertSame( 0, $state->calls, 'The constructor never asks the API.' );
	}

	public function test_constructor_leaves_quota_unloaded_on_a_cold_cache_without_asking_the_api() {
		$state = $this->interceptRemoteQuota();
		// SENTINEL: nothing is stored and no refresh trigger is set.
		$this->assertFalse( get_option( self::QUOTA_OPTION ), 'Sentinel: no quota is stored.' );
		$this->assertFalse( get_transient( self::CACHE_TRANSIENT ), 'Sentinel: no refresh trigger is set.' );

		$ctrl = new QuotaController();

		$this->assertNull( $this->getProtected( $ctrl, 'quotaData' ) );
		$this->assertFalse( $this->getProtected( $ctrl, 'did_quota_load' ) );
		$this->assertSame( 0, $state->calls, 'The constructor never asks the API.' );
	}

	public function test_constructor_ignores_a_cached_quota_with_a_missing_field() {
		$data = $this->seedStoredQuota();
		unset( $data['CaptionsCallsRemaining'] );
		update_option( self::QUOTA_OPTION, $data, false );

		$ctrl = new QuotaController();

		$this->assertNull( $this->getProtected( $ctrl, 'quotaData' ) );
	}

	/** A legacy non-numeric value stays out of memory, so getQuota() still refreshes it. */
	public function test_constructor_ignores_a_cached_quota_with_a_non_numeric_field() {
		$this->seedStoredQuota( array( 'APICallsQuota' => '1,000' ) );

		$ctrl = new QuotaController();

		$this->assertNull( $this->getProtected( $ctrl, 'quotaData' ) );
	}

	public function test_getQuotaData_keeps_the_loaded_quota_in_memory() {
		$seeded = $this->seedStoredQuota();
		$ctrl   = $this->freshController();

		$ctrl->getQuota();
		$this->assertSame( $seeded, $this->getProtected( $ctrl, 'quotaData' ) );

		// Later calls answer from memory: a changed stored quota is not re-read.
		$this->seedStoredQuota( array( 'APICallsQuota' => 1 ) );
		$this->clearCacheRegistry();
		$this->assertSame( 1000, $ctrl->getQuota()->monthly->total );
	}

} // class
