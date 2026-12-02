<?php
/**
 * Quota check: when the plugin asks the ShortPixel API, and what a check
 * costs while api.shortpixel.com cannot be reached.
 *
 * The quota is loaded on demand: by the first getQuota(),
 * getAvailableQuota() or hasQuota() of a request. It is stored in the
 * `spio_quota_data` option; the `quotaData` transient marks it as fresh.
 * Without that trigger (or without a complete stored quota) the API is
 * asked. `admin_init` does not load it, so admin-ajax.php requests of
 * visitors never reach the API.
 *
 * The transport failure is simulated with `pre_http_request`; no socket is
 * opened. "A new request" is simulated by dropping the QuotaController
 * singleton and the cache items CacheController keeps in a static.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\QuotaController;

class QuotaOutageTest extends SPIO_IntegrationTestCase {

	/** @var array<int, array{method:string,url:string,timeout:mixed}> Requests to api-status.php. */
	private $requests = array();

	/** @var bool False lets the mock API answer as a healthy account. */
	private $unreachable = true;

	/** @var callable|null Runs once, inside the first API request. */
	private $duringFirstRequest = null;

	public function set_up() {
		parent::set_up();
		$this->requests           = array();
		$this->unreachable        = true;
		$this->duringFirstRequest = null;
		// After the mock API (priority 10), so this answer stands.
		add_filter( 'pre_http_request', array( $this, 'interceptApiStatus' ), 99, 3 );
		delete_transient( QuotaController::CACHE_NAME );
		delete_option( QuotaController::OPTION_NAME );
		$this->newRequest();
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'interceptApiStatus' ), 99 );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'shortpixel/quota/remote_fallbacks' );
		delete_transient( QuotaController::CACHE_NAME );
		delete_option( QuotaController::OPTION_NAME );
		$this->newRequest();
		parent::tear_down();
	}

	/** pre_http_request: records api-status.php calls and, by default, fails them at transport level. */
	public function interceptApiStatus( $preempt, $args, $url ) {
		if ( false === strpos( (string) $url, 'api-status.php' ) ) {
			return $preempt;
		}
		$this->requests[] = array(
			'method'  => isset( $args['method'] ) ? $args['method'] : '',
			'url'     => $url,
			'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : null,
		);
		if ( 1 === count( $this->requests ) && null !== $this->duringFirstRequest ) {
			$callback                 = $this->duringFirstRequest;
			$this->duringFirstRequest = null;
			$callback();
		}
		if ( ! $this->unreachable ) {
			return $preempt;
		}
		return new \WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );
	}

	/**
	 * State of a new PHP request: no QuotaController singleton, and none of
	 * the cache items CacheController keeps in a static for a request.
	 */
	private function newRequest(): void {
		\Closure::bind(
			function () {
				self::$instance = null;
			},
			null,
			QuotaController::class
		)();
		\Closure::bind(
			function () {
				self::$cached_items = array();
			},
			null,
			\ShortPixel\Controller\CacheController::class
		)();
	}

	/** A complete quota as an earlier successful check stored it. */
	private function storeQuota( int $monthly ): void {
		update_option(
			QuotaController::OPTION_NAME,
			array(
				'APIKeyValid'            => true,
				'GetSuccess'             => true,
				'Unlimited'              => false,
				'AIUnlimited'            => false,
				'APILastRenewalDate'     => gmdate( 'Y-m-d', time() - 5 * DAY_IN_SECONDS ),
				'DomainCheck'            => 'Accessible',
				'APICallsQuota'          => $monthly,
				'APICallsMade'           => 0,
				'APICallsQuotaOneTime'   => 0,
				'APICallsMadeOneTime'    => 0,
				'APICallsMadeOnTime'     => 0,
				'CaptionsCallsQuota'     => 0,
				'CaptionsCallsMade'      => 0,
				'CaptionsCallsRemaining' => 0,
				'APICallsRemaining'      => $monthly,
			),
			false
		);
	}

	/** Seconds until the refresh trigger expires. */
	private function triggerExpiresIn(): int {
		return (int) get_option( '_transient_timeout_' . QuotaController::CACHE_NAME ) - time();
	}

	/**
	 * `admin_init` also fires for admin-ajax.php requests of visitors who
	 * are not logged in. It must not load the quota: on a cold cache that
	 * is a call to the API, which a storefront request would wait for.
	 */
	public function test_admin_init_of_an_anonymous_ajax_request_does_not_ask_the_api() {
		wp_set_current_user( 0 );
		add_filter( 'wp_doing_ajax', '__return_true' );
		// SENTINELS: a visitor, an AJAX request, a cold cache.
		$this->assertFalse( is_user_logged_in(), 'Sentinel: nobody is logged in.' );
		$this->assertTrue( wp_doing_ajax(), 'Sentinel: an AJAX request.' );
		$this->assertFalse( get_transient( QuotaController::CACHE_NAME ), 'Sentinel: the quota cache is cold.' );
		$this->assertFalse( get_option( QuotaController::OPTION_NAME ), 'Sentinel: no quota is stored.' );
		$this->assertNotFalse( has_action( 'admin_init', array( \wpSPIO(), 'admin_init' ) ), 'Sentinel: the plugin runs on admin_init.' );

		\wpSPIO()->admin_init();

		$this->assertCount( 0, $this->requests, 'admin_init made no request to the API.' );
		$this->assertFalse( get_transient( QuotaController::CACHE_NAME ), 'and cached nothing.' );
		$this->assertFalse( get_option( QuotaController::OPTION_NAME ), 'and stored nothing.' );

		// SENTINEL: a quota load in this state does reach the (recording) API.
		QuotaController::getInstance()->hasQuota();
		$this->assertGreaterThan( 0, count( $this->requests ), 'Sentinel: loading the quota would have been recorded.' );
	}

	/**
	 * `admin_scripts` runs on `admin_enqueue_scripts` of every admin page.
	 * Off the screens SPIO works on, HAS_QUOTA comes from the stored
	 * quotaExceeded flag and the quota is not loaded; on SPIO's screens it
	 * is (the sentinel), so a cold cache there does reach the API.
	 */
	public function test_admin_scripts_loads_the_quota_only_on_spio_screens() {
		$env      = \wpSPIO()->env();
		$original = $env->is_screen_to_use;

		try {
			$env->is_screen_to_use = false;
			\wpSPIO()->admin_scripts( 'profile.php' );
			$this->assertCount( 0, $this->requests, 'An admin page SPIO does not work on makes no request to the API.' );
			$this->assertFalse( get_transient( QuotaController::CACHE_NAME ), 'and caches nothing.' );
			$this->assertFalse( get_option( QuotaController::OPTION_NAME ), 'and stores nothing.' );

			// SENTINEL: on a SPIO screen the same call does load the quota.
			$this->newRequest();
			$env->is_screen_to_use = true;
			\wpSPIO()->admin_scripts( 'upload.php' );
			$this->assertGreaterThan( 0, count( $this->requests ), 'Sentinel: on a SPIO screen the quota is loaded.' );
		} finally {
			$env->is_screen_to_use = $original;
		}
	}

	/**
	 * A check that starts with hasQuota() makes a single attempt against an
	 * unreachable API: one https POST, allowed to wait 10 seconds. With
	 * nothing stored yet, the failure (with the message of the failed
	 * request added) is stored; no socket is probed.
	 */
	public function test_a_check_started_by_hasQuota_makes_a_single_attempt() {
		QuotaController::getInstance()->hasQuota();

		$this->assertSame( array( 'POST' ), wp_list_pluck( $this->requests, 'method' ) );
		$this->assertSame( array( 10 ), wp_list_pluck( $this->requests, 'timeout' ) );
		$this->assertStringStartsWith( 'https://', $this->requests[0]['url'] );

		$stored = get_option( QuotaController::OPTION_NAME );
		$this->assertIsArray( $stored );
		$this->assertFalse( $stored['GetSuccess'] );
		$this->assertStringContainsString( 'Debug info: <i>cURL error 28: Connection timed out</i>', $stored['Message'] );
	}

	/**
	 * A check that starts with getQuota() (or getAvailableQuota()) with
	 * nothing stored makes the same single attempt as hasQuota().
	 * getQuotaData() asks hasQuota() for the refresh time after the remote
	 * call; it must answer from the result just loaded, not start a second
	 * check.
	 */
	public function test_a_check_started_by_getQuota_makes_a_single_attempt() {
		QuotaController::getInstance()->getQuota();

		$this->assertSame( array( 'POST' ), wp_list_pluck( $this->requests, 'method' ) );
	}

	/**
	 * The `shortpixel/quota/remote_fallbacks` filter turns the old fallbacks
	 * back on: three attempts (POST, POST over the other protocol, GET),
	 * each allowed to wait 10 seconds.
	 */
	public function test_the_fallbacks_filter_restores_three_attempts() {
		add_filter( 'shortpixel/quota/remote_fallbacks', '__return_true' );

		QuotaController::getInstance()->hasQuota();

		$this->assertSame( array( 'POST', 'POST', 'GET' ), wp_list_pluck( $this->requests, 'method' ) );
		$this->assertSame( array( 10, 10, 10 ), wp_list_pluck( $this->requests, 'timeout' ) );
		$this->assertStringStartsWith( 'https://', $this->requests[0]['url'] );
		$this->assertStringStartsWith( 'http://', $this->requests[1]['url'], 'The second attempt flips the protocol.' );
	}

	/** With the fallbacks allowed, a first attempt that succeeds is the only one. */
	public function test_the_fallbacks_do_not_run_after_a_successful_first_attempt() {
		add_filter( 'shortpixel/quota/remote_fallbacks', '__return_true' );
		$this->unreachable = false;

		QuotaController::getInstance()->hasQuota();

		$this->assertSame( array( 'POST' ), wp_list_pluck( $this->requests, 'method' ) );
	}

	/**
	 * With a healthy API the first getQuota() on a cold cache makes one
	 * request, and a request with a warm cache makes none.
	 */
	public function test_getQuota_asks_a_healthy_api_once_on_a_cold_cache() {
		$this->unreachable = false;

		$quota = QuotaController::getInstance()->getQuota();

		// SENTINEL: the mock API answered as a paying account.
		$this->assertGreaterThan( 0, $quota->monthly->total, 'Sentinel: the quota was read from the API.' );
		$this->assertCount( 1, $this->requests );

		// A warm cache needs no request at all.
		$this->newRequest();
		QuotaController::getInstance()->getQuota();
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * A second request that arrives while the first one is still waiting for
	 * the API finds the refresh trigger set (the lock) and answers with the
	 * stored quota, without a request of its own. The second request is
	 * simulated inside the first HTTP attempt.
	 */
	public function test_a_concurrent_request_answers_with_the_stored_quota_while_a_check_runs() {
		$this->unreachable = false;
		$this->storeQuota( 1234 );
		$seen                     = null;
		$first                    = QuotaController::getInstance();
		$this->duringFirstRequest = function () use ( &$seen ) {
			$this->newRequest();
			$this->assertNotFalse( get_transient( QuotaController::CACHE_NAME ), 'Sentinel: the lock is set while the first check waits.' );
			$seen = QuotaController::getInstance()->getQuota()->monthly->total;
		};

		$first->hasQuota();

		$this->assertCount( 1, $this->requests, 'Only the first request asked the API.' );
		$this->assertSame( 1234, $seen, 'The second request answered with the stored quota.' );
		$this->assertSame( 10000, get_option( QuotaController::OPTION_NAME )['APICallsQuota'], 'The first request stored the new answer.' );
		$this->assertGreaterThan( 59 * MINUTE_IN_SECONDS, $this->triggerExpiresIn(), 'and set the trigger for an hour.' );
	}

	/**
	 * On the very first check nothing is stored to answer with, so a
	 * concurrent request asks the API too. That happens once per site and is
	 * preferred over answering with zeros.
	 */
	public function test_a_concurrent_request_on_the_first_check_asks_the_api_too() {
		$first                    = QuotaController::getInstance();
		$this->duringFirstRequest = function () {
			$this->newRequest();
			$this->assertNotFalse( get_transient( QuotaController::CACHE_NAME ), 'Sentinel: the lock is set while the first check waits.' );
			QuotaController::getInstance()->hasQuota();
		};

		$first->hasQuota();

		$this->assertCount( 2, $this->requests );
	}

	/**
	 * A failed check is retried after five minutes: requests within that
	 * time do not ask again, the first request after it checks again.
	 */
	public function test_a_failed_quota_check_is_retried_after_five_minutes() {
		QuotaController::getInstance()->hasQuota();
		$this->assertCount( 1, $this->requests, 'Sentinel: the check ran.' );

		$expires = $this->triggerExpiresIn();
		$this->assertGreaterThan( 4 * MINUTE_IN_SECONDS, $expires );
		$this->assertLessThanOrEqual( 5 * MINUTE_IN_SECONDS, $expires );

		// Within that time: a new request does not ask again.
		$this->newRequest();
		QuotaController::getInstance()->hasQuota();
		QuotaController::getInstance()->getQuota();
		$this->assertCount( 1, $this->requests, 'The stored result is used.' );

		// After it: the next request repeats the check.
		delete_transient( QuotaController::CACHE_NAME );
		$this->newRequest();
		QuotaController::getInstance()->hasQuota();
		$this->assertCount( 2, $this->requests );
	}

	/**
	 * When the API cannot be reached, a refresh keeps the quota stored by
	 * an earlier check: the request answers with it, nothing is overwritten
	 * with zeros, and the check is retried after five minutes.
	 */
	public function test_an_unreachable_api_keeps_the_stored_quota() {
		$this->storeQuota( 1234 );

		$quota = QuotaController::getInstance()->getQuota();

		$this->assertCount( 1, $this->requests, 'Sentinel: the refresh was attempted.' );
		$this->assertSame( 1234, $quota->monthly->total, 'The request answers with the stored quota.' );
		$this->assertSame( 1234, get_option( QuotaController::OPTION_NAME )['APICallsQuota'], 'The stored quota is not overwritten.' );
		$this->assertLessThanOrEqual( 5 * MINUTE_IN_SECONDS, $this->triggerExpiresIn(), 'The check is retried after five minutes.' );
	}

	/**
	 * A refusal by the API (here: a wrong key) is a real answer: it replaces
	 * the stored quota, so old credits are not shown for a key the API
	 * rejects.
	 */
	public function test_a_refusal_by_the_api_replaces_the_stored_quota() {
		$this->storeQuota( 1234 );
		$this->unreachable = false;
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				if ( false === strpos( (string) $url, 'api-status.php' ) ) {
					return $preempt;
				}
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => wp_json_encode( array( 'Status' => array( 'Code' => -3, 'Message' => 'Wrong API Key.' ) ) ),
				);
			},
			100,
			3
		);

		$quota = QuotaController::getInstance()->getQuota();

		$this->assertCount( 1, $this->requests, 'Sentinel: the refresh was made.' );
		$this->assertSame( 0, $quota->monthly->total );
		$stored = get_option( QuotaController::OPTION_NAME );
		$this->assertFalse( $stored['GetSuccess'] );
		$this->assertSame( 'Wrong API Key.', $stored['Message'] );
	}

	/**
	 * hasQuota() loads the quota once per request: further calls answer
	 * from the settings flag without touching the cache or the API.
	 */
	public function test_hasQuota_loads_the_quota_once_per_request() {
		$this->unreachable = false;
		$quota             = QuotaController::getInstance();

		$this->assertTrue( $quota->hasQuota() );
		$this->assertCount( 1, $this->requests, 'Sentinel: the first call loaded the quota.' );

		delete_transient( QuotaController::CACHE_NAME );
		\Closure::bind(
			function () {
				self::$cached_items = array();
			},
			null,
			\ShortPixel\Controller\CacheController::class
		)();
		$this->assertTrue( $quota->hasQuota() );
		$this->assertCount( 1, $this->requests, 'No second load in the same request.' );
	}
}
