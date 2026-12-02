<?php
declare(strict_types=1);
namespace ShortPixel\Controller;


if (! defined('ABSPATH')) {
  exit; // Exit if accessed directly.
}

use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;

class QuotaController
{
  protected static $instance;

  /**
   * Transient that marks the stored quota as fresh. While it exists the
   * stored quota is used as is; once it expires the next request asks the
   * API. It is also set, for a minute, while a request is asking the API,
   * so other requests keep using the stored quota instead of starting a
   * check of their own.
   *
   * @var string
   */
  const CACHE_NAME = 'quotaData';

  /**
   * Option that holds the last quota answer of the API (remote format). It
   * does not expire, so there is always a quota to answer with while a
   * new one is being fetched.
   *
   * @var string
   */
  const OPTION_NAME = 'spio_quota_data';
  /**
   * Whether the quota was loaded in this request, from the cache or from
   * the API. hasQuota() loads it once, on its first call, and then answers
   * from the settings flag.
   *
   * @var bool
   */
  protected $did_quota_load = false;


  /**
   * The quota data (remote format) of this request, once loaded. Null
   * until then, and again after forceCheckRemoteQuota().
   *
   * @var array|null
   */
  protected $quotaData;

  /**
   * Fields getQuota() does arithmetic on. A cached quota counts as complete
   * only when all of them are present and numeric.
   *
   * @var string[]
   */
  const REQUIRED_FIELDS = [
    'APICallsQuota',
    'APICallsMade',
    'APICallsQuotaOneTime',
    'APICallsMadeOneTime',
    'CaptionsCallsQuota',
    'CaptionsCallsMade',
    'CaptionsCallsRemaining',
  ];

  /**
   * Takes the stored quota when it is fresh (the CACHE_NAME transient
   * exists) and holds a complete set, so the request needs no further
   * lookups. Never calls the API: an expired trigger, or an incomplete or
   * legacy stored value, leaves `quotaData` null and the load to
   * getQuotaData() on first use.
   */
  public function __construct()
  {
    $cache = new CacheController();
    $trigger = $cache->getItem(self::CACHE_NAME);
    $storedData = get_option(self::OPTION_NAME, false);

    if ($trigger->exists() && $this->isCompleteQuotaData($storedData)) {
      $this->quotaData = $storedData;
      $this->did_quota_load = true;
    }
  }

  /**
   * Whether the quota data holds every field getQuota() needs, as numbers.
   *
   * @param  mixed $quotaData Quota data (remote format).
   * @return boolean
   */
  private function isCompleteQuotaData($quotaData): bool
  {
    if (! is_array($quotaData)) {
      return false;
    }

    foreach (self::REQUIRED_FIELDS as $field) {
      if (! isset($quotaData[$field]) || ! is_numeric($quotaData[$field])) {
        return false;
      }
    }

    return true;
  }

  /** Singleton instance
   * @return Object QuotaController object
   */
  public static function getInstance()
  {
    if (is_null(self::$instance))
      self::$instance = new QuotaController();

    return self::$instance;
  }


  /**
   * Return if account has any quota left
   *
   * Answers from the `quotaExceeded` setting, which getRemoteQuota() keeps
   * current. The first call of a request loads the quota first (from the
   * cache, or from the API when the cache is cold), so the flag is not
   * older than the cache; this can therefore be a remote call.
   *
   * @todo The did_quota_load mechanism needs a more elegant solution to on-demand loading of possible remote checks. Possibly but not relying on settings, but on quotaData returned. 
   * @return boolean Has quota left
   */
  public function hasQuota()
  {
    $settings = \wpSPIO()->settings();

    if (false === $this->did_quota_load && is_null($this->quotaData)) {
      $this->did_quota_load = true;  // this is preventing a loop, be aware!
      $this->getQuotaData();
    }


    if ($settings->quotaExceeded) {
      return false;
    }
    return true;
  }

  /**
   * Retrieves QuotaData object from memory, the stored option or remote source
   *
   * The result is kept in `quotaData` for the rest of the request.
   * The quota itself lives in the OPTION_NAME option; the CACHE_NAME
   * transient only says when it is due for a refresh. A successful answer
   * stays fresh for an hour; a failed one, or one for an account without
   * quota, for five minutes.
   *
   * Before asking the API the trigger is set for a minute, so requests
   * that arrive while this one waits for the API answer with the stored
   * quota instead of starting a check of their own. When nothing complete
   * is stored yet (first check, or legacy data) there is nothing to answer
   * with, so such a request asks the API itself.
   *
   * When the API gave no real answer (`Connectivity` set by
   * getRemoteQuota(): transport error, non-200, unreadable body) the stored
   * quota is kept and used, and the check is retried after five minutes.
   * A real refusal by the API (Status Code other than 2) replaces it.
   * Without a complete stored quota the failure itself is stored.
   *
   * The remote result is kept in `quotaData` before hasQuota() is asked
   * for the refresh time, so hasQuota() answers from the flag that
   * getRemoteQuota() just set instead of starting a second remote check.
   *
   * @return array The quotadata array (remote format)
   */
  private function getQuotaData()
  {
    if (! is_null($this->quotaData)) {
      $this->did_quota_load = true;
      return $this->quotaData;
    }

    $cache = new CacheController();
    $trigger = $cache->getItem(self::CACHE_NAME);
    $quotaData = get_option(self::OPTION_NAME, false);

    if (false === $trigger->exists() || false === $this->isCompleteQuotaData($quotaData)) {
      // Taken right before the remote call: other requests use the stored quota meanwhile.
      $cache->storeItem(self::CACHE_NAME, time(), MINUTE_IN_SECONDS);

      $storedData = $quotaData;
      $quotaData = $this->getRemoteQuota();
      $this->quotaData = $quotaData;
      $this->did_quota_load = true;

      if (false === $this->hasQuota() || false === $quotaData['GetSuccess'])
        $timeout = 5 * MINUTE_IN_SECONDS;
      else {
        $timeout = HOUR_IN_SECONDS;
      }

      // No real answer from the API: keep answering with the stored quota, retry after the timeout.
      if (isset($quotaData['Connectivity']) && true === $quotaData['Connectivity'] && $this->isCompleteQuotaData($storedData)) {
        $quotaData = $storedData;
      } else {
        update_option(self::OPTION_NAME, $quotaData, false);
      }

      $cache->storeItem(self::CACHE_NAME, time(), $timeout);
    }

    $this->quotaData = $quotaData;
    $this->did_quota_load = true;
    return $quotaData;
  }

  /**
   * Retrieve quota information for this account, shaped for the UI.
   *
   * Reads the cached remote payload via getQuotaData() and reshapes its flat
   * API field names into the nested object the views consume:
   *
   *   unlimited    bool    Unlimited IMAGE plan.
   *   AIUnlimited  bool    Unlimited AI plan (set from PlanType in
   *                        getRemoteQuota()). class/view/bulk/part-summary.php
   *                        keys its AI message on this: false renders "Buy
   *                        Unlimited AI credits", true the unlimited notice.
   *   monthly      object  text, total, consumed, remaining (clamped at 0), renew
   *                        (days until the 30-day cycle resets).
   *   onetime      object  text, total, consumed, remaining. NOT clamped.
   *   ai           object  text, total, consumed, remaining. `remaining` is the
   *                        API's own CaptionsCallsRemaining, not total-consumed.
   *   total        object  monthly+onetime totals/consumed/remaining. Excludes
   *                        `ai` — AI credits are a separate pool.
   *
   * The legacy-data provision below calls forceCheckRemoteQuota() and
   * re-fetches into `$quotaData`, so a stale non-numeric value never reaches
   * number_format() (a TypeError on PHP 8).
   *
   * @return object quotadata SPIO format
   */
  public function getQuota()
  {

    $quotaData = $this->getQuotaData();
    $DateNow = time();

    // Provision since we slashes fields and removed numeric, prevent version with old quotaData from crashing.
    if (isset($quotaData['APICallsQuota']) && false === is_numeric($quotaData['APICallsQuota'])) {
      $this->forceCheckRemoteQuota();
      $quotaData = $this->getQuotaData();
    }

    // This check to prevent IIS issue on 32Bit PHP to have complaints (?) .  //https://support.shortpixel.com/conversation/240212
    $DateSubscription = (isset($quotaData['APILastRenewalDate']) && $quotaData['APILastRenewalDate'] != 0) ?
      strtotime($quotaData['APILastRenewalDate']) : false;
    $DaysToReset =  30 - ((int) (($DateNow  - $DateSubscription) / DAY_IN_SECONDS) % 30);

    $quota = (object) [
      'unlimited' => isset($quotaData['Unlimited']) ? $quotaData['Unlimited'] : false,
      'AIUnlimited' => isset($quotaData['AIUnlimited']) ? $quotaData['AIUnlimited'] : false,
      'monthly' => (object) [
        'text' =>  sprintf(__('%s/month', 'shortpixel-image-optimiser'), number_format($quotaData['APICallsQuota']) . __(' credits', 'shortpixel-image-optimiser')),
        'total' =>  $quotaData['APICallsQuota'],
        'consumed' => $quotaData['APICallsMade'],
        'remaining' => max($quotaData['APICallsQuota'] - $quotaData['APICallsMade'], 0),
        'renew' => $DaysToReset,
      ],
      'onetime' => (object) [
        'text' => number_format($quotaData['APICallsQuotaOneTime']) . __(' credits', 'shortpixel-image-optimiser'),
        'total' => $quotaData['APICallsQuotaOneTime'],
        'consumed' => $quotaData['APICallsMadeOneTime'],
        'remaining' => $quotaData['APICallsQuotaOneTime'] - $quotaData['APICallsMadeOneTime'],
      ],
      'ai' => (object) [
        'text' => number_format($quotaData['CaptionsCallsQuota']) . __(' credits / month', 'shortpixel-image-optimiser'),
        'total' => $quotaData['CaptionsCallsQuota'],
        'consumed' => $quotaData['CaptionsCallsMade'],
        'remaining' => $quotaData['CaptionsCallsRemaining'],
      ],
    ];


    $quota->total = (object) [
      'total' => $quota->monthly->total + $quota->onetime->total,
      'consumed'  => $quota->monthly->consumed + $quota->onetime->consumed,
      'remaining' => $quota->monthly->remaining + $quota->onetime->remaining,
    ];


    return $quota;
  }

  /**
   * Get available remaining - total - credits
   * @return int Total remaining credits
   */
  public function getAvailableQuota()
  {
    $quota = $this->getQuota();
    return $quota->total->remaining;
  }

  /**
   * Force to get quotadata from API, even if cache is still active ( use very sparingly )
   * Does not actively fetches it, but removes the refresh trigger, so next call will trigger a remote call.
   * The stored quota is kept: other requests answer with it while that call runs.
   * @return void
   */
  public function forceCheckRemoteQuota()
  {
    $cache = new CacheController();
    $cacheData = $cache->getItem(self::CACHE_NAME);
    $cacheData->delete();
    $this->quotaData = null;
  }

  /**
   * Validate account key in the API via quota check
   *
   * Always asks the API: it does not look at, or take, the refresh lock of
   * getQuotaData(), so a quota refresh running in another request never
   * fails a key validation. The answer is not stored; removing the trigger
   * makes the next getQuotaData() fetch the quota of the new key.
   *
   * @param  string $key               User account key
   * @return array      Quotadata array (remote format) with validated key
   */
  public function remoteValidateKey($key)
  {
    // Remove the cache before checking.
    $this->forceCheckRemoteQuota();
    return $this->getRemoteQuota($key, true);
  }

  /**
   * Called when plugin detects the remote quota has been exceeded.
   * Triggers various call to actions to customer
   */
  public function setQuotaExceeded()
  {
    $settings = \wpSPIO()->settings();
    $settings->quotaExceeded = 1;
    $this->forceCheckRemoteQuota(); // remove the previous cache.
  }

  /**
   * When quota is detected again via remote check, reset all call to actions
   */
  private function resetQuotaExceeded()
  {
    $settings = \wpSPIO()->settings();

    AdminNoticesController::resetAPINotices();

    // Only reset after a quotaExceeded situation, otherwise it keeps popping.
    if ($settings->quotaExceeded == 1) {
      AdminNoticesController::resetQuotaNotices();
    }
    $settings->quotaExceeded = 0;
  }


  /**
   * Fetch the account's quota straight from api.shortpixel.com.
   *
   * POSTs to /v2/api-status.php over the protocol from
   * EnvironmentModel::getRequestProtocol() — the `shortpixel/env/httpProto`
   * filter, 'https' by default. That single attempt is all, unless the
   * `shortpixel/quota/remote_fallbacks` filter returns true (default
   * false): then two fallbacks run on transport failure — the protocol is
   * flipped (https↔http) for a retry, for this request only, nothing is
   * persisted — then a final wp_remote_get with the arguments moved into
   * the query string. The fallbacks are kept for the rare host that needs
   * them and are candidates for removal.
   *
   * Every failure mode — WP_Error, non-200, unparseable body, or a Status
   * Code other than 2 — returns $defaultData: APIKeyValid/GetSuccess false
   * with all numeric fields zeroed. The first three also set
   * `Connectivity` to true: the API gave no real answer, so
   * getQuotaData() keeps the quota it has instead of storing the zeros.
   * An API-supplied Status message replaces the generic connectivity text
   * when there is one; after a transport failure the message of the last
   * WP_Error is appended to it as debug info.
   *
   * Response normalisation: each field in $numericResults is coerced with
   * `(int) max($value, 0)` (missing → 0), APICallsRemaining is recomputed
   * locally from the monthly + one-time pools, and `AIUnlimited` is derived
   * from `PlanType == 'Unlimited AI'` — the flag the bulk summary keys its AI
   * message on. Side effect: sets or resets the quota-exceeded state (and its
   * admin notices) based on the computed remaining credits.
   *
   * Callers reach this through getQuotaData() when a refresh is due (which
   * handles the lock and storage), or through remoteValidateKey(), which
   * bypasses both. This function itself never locks or stores.
   *
   * @todo With the fallbacks enabled, a call against an API that does not
   *       answer makes three attempts in a row with a 10 second timeout
   *       each: up to half a minute for one request. Suggested fix: a
   *       timeout of a few seconds.
   * @todo With the fallbacks enabled, they send the API key over plain
   *       http when the https attempt fails, the last one in the query
   *       string. Suggested fix: keep the fallbacks on https, or remove
   *       them.
   *
   * @param  string $apiKey                 User account key
   * @param  boolean $validate               Api should also validate key or not
   * @return array            Quotadata array (remote format) [with validated key]
   */
  private function getRemoteQuota($apiKey = false, $validate = false)
  {
    if (false === $apiKey && false === $validate) // validation is done by apikeymodel, might result in a loop.
    {
      $keyControl = ApiKeyController::getInstance();
      $apiKey = $keyControl->forceGetApiKey();
    }

    $settings = \wpSPIO()->settings();

    $numericResults = [
      'APICallsMade',
      'APICallsQuota',
      'APICallsMadeOnTime',
      'APICallsQuotaOneTime',
      'APICallsMadeOneTime',
      'CaptionsCallsMade',
      'CaptionsCallsQuota',
      'CaptionsCallsRemaining'
    ];

    $httpProto = \wpSPIO()->env()->getRequestProtocol();

    $requestURL = $httpProto . '://' . SHORTPIXEL_API . '/v2/api-status.php';

    $args = array(
      'timeout' => 10, // wait for 10 secs.
      'body' => array('key' => $apiKey)
    );
    $argsStr = "?key=" . $apiKey;

    $serverAgent = isset($_SERVER['HTTP_USER_AGENT']) ? urlencode(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))) : '';
    $args['body']['useragent'] = "Agent" . $serverAgent;
    $argsStr .= "&useragent=Agent" . $args['body']['useragent'];

    // Only used for keyValidation
    if ($validate) {

      $statsController = StatsController::getInstance();
      $args['body'] = array_merge($args['body'], $statsController->getDomainStats());

      $argsStr .= "&DomainCheck={$args['body']['DomainCheck']}&Info={$args['body']['Info']}&ImagesCount={$args['body']['ImagesCount']}&ThumbsCount={$args['body']['ThumbsCount']}";
    }

    $args['body']['host'] = parse_url(get_site_url(), PHP_URL_HOST);
    $argsStr .= "&host={$args['body']['host']}";
    if (defined('SHORTPIXEL_HTTP_AUTH_USER') && defined('SHORTPIXEL_HTTP_AUTH_PASSWORD')) {
      $args['body']['user'] = stripslashes(SHORTPIXEL_HTTP_AUTH_USER);
      $args['body']['pass'] = stripslashes(SHORTPIXEL_HTTP_AUTH_PASSWORD);
      $argsStr .= '&user=' . urlencode($args['body']['user']) . '&pass=' . urlencode($args['body']['pass']);
    } elseif (! is_null($settings->siteAuthUser) && strlen($settings->siteAuthUser)) {

      $args['body']['user'] = stripslashes($settings->siteAuthUser);
      $args['body']['pass'] = stripslashes($settings->siteAuthPass);
      $argsStr .= '&user=' . urlencode($args['body']['user']) . '&pass=' . urlencode($args['body']['pass']);
    }

    //Try first HTTPS post. add the sslverify = false if https
    if ($httpProto === 'https') {
      $args['sslverify'] = apply_filters('shortpixel/system/sslverify', true);
    }

    $response = wp_remote_post($requestURL, $args);

    /**
     * Whether the quota check may retry over the other protocol, and then
     * as a GET request, when the first attempt fails at transport level.
     * Off by default: a plain https POST works almost everywhere.
     *
     * @param bool $useFallbacks Default false.
     * @param bool $validate     Whether this check also validates a new key.
     */
    $useFallbacks = (bool) apply_filters('shortpixel/quota/remote_fallbacks', false, $validate);

    //some hosting providers won't allow https:// POST connections so we try http:// as well
    if (true === $useFallbacks && is_wp_error($response)) {

      $requestURL = $httpProto == 'https' ?
        str_replace('https://', 'http://', $requestURL) :
        str_replace('http://', 'https://', $requestURL);
      // add or remove the sslverify
      if ($httpProto === 'https') {
        $args['sslverify'] = apply_filters('shortpixel/system/sslverify', true);
      } else {
        unset($args['sslverify']);
      }
      $response = wp_remote_post($requestURL, $args);

      if (!is_wp_error($response)) {
        $httpProto = ($httpProto == 'https' ? 'http' : 'https');
      } else {
      }
    }
    //Second fallback to HTTP get
    if (true === $useFallbacks && is_wp_error($response)) {
      $args['body'] = null;
      $requestURL .= $argsStr;
      $response = wp_remote_get($requestURL, $args);
    }

    $defaultData = [
      "APIKeyValid" => false,
      "Message" => sprintf(__('API Key could not be validated due to a connectivity error.<BR>Your firewall may be blocking us. Please contact your hosting provider and ask them to allow connections from your site to api.shortpixel.com (IP 176.9.21.94).<BR> If you still cannot validate your API Key after this, please %scontact us%s and we will try to help. ', 'shortpixel-image-optimiser'), '<a href="https://shortpixel.com/contact?utm_source=plugin&utm_medium=spio&utm_campaign=connectivity_notice_contact" target="_blank">', '</a>'),
      "DomainCheck" => 'NOT Accessible',
      "GetSuccess" => false,
    ];

    $defaultData = is_array($settings->currentStats) ? array_merge($settings->currentStats, $defaultData) : $defaultData;

    foreach ($numericResults as $numField) {
      $defaultData[$numField] = 0;
    }

    if (is_object($response) && get_class($response) == 'WP_Error') {

      $errstr = $response->get_error_message();
      $defaultData['Message'] .= "<BR>Debug info: <i>$errstr</i>";
      $defaultData['Connectivity'] = true;
      return $defaultData;
    }

    if ($response['response']['code'] != 200) {
      $defaultData['Connectivity'] = true;
      return $defaultData;
    }

    $data = $response['body'];
    $data = json_decode($data);

    if (! is_object($data) || ! property_exists($data, 'Status') || empty($data)) {
      $defaultData['Connectivity'] = true;
      return $defaultData;
    }

    if ($data->Status->Code != 2) {
      $defaultData['Message'] = $data->Status->Message;
      return $defaultData;
    }

    $dataArray = [
      "APIKeyValid" => true,
      "Unlimited" => (property_exists($data, 'Unlimited') && $data->Unlimited == 'true') ? true : false,
      'AIUnlimited' => (property_exists($data, 'PlanType') && $data->PlanType == 'Unlimited AI') ? true : false,
      "APILastRenewalDate" => $data->DateSubscription,
      "DomainCheck" => (isset($data->DomainCheck) ? $data->DomainCheck : null),
      "GetSuccess" => true,
    ];

    foreach ($numericResults as $resultName) {
      if (property_exists($data, $resultName)) {
        $dataArray[$resultName] = (int) max($data->$resultName, 0);
      } else {
        $dataArray[$resultName] = 0;
      }
    }

    $dataArray["APICallsRemaining"] = max($dataArray['APICallsQuota'] - $dataArray['APICallsMade'], 0) + max($dataArray['APICallsQuotaOneTime'] - $dataArray['APICallsMadeOneTime'], 0);

    if ($dataArray['APICallsRemaining'] > 0 || $dataArray['Unlimited']) {
      $this->resetQuotaExceeded();
    } else {
      //activate quota limiting
      $this->setQuotaExceeded();
    }

    return $dataArray;
  }
} // Class
