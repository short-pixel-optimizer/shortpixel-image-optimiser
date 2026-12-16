<?php
declare(strict_types=1);
namespace ShortPixel\Model;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;

/** Loads a few environment variables handy to have nearby
*
* Notice - This is meant to be loaded via the plugin class. Easy access with wpSPIO()->getEnv().
*/
class EnvironmentModel extends \ShortPixel\Model
{
    // Server and PHP
    public bool $is_nginx;
    public bool $is_apache;
    public bool $is_gd_installed;
    public bool $is_imagick_installed;
    public bool $is_curl_installed;
    private array $disabled_functions = [];

    // MultiSite
    public bool $is_multisite;
    public bool $is_mainsite;
    /** @var bool True when the request runs in the network admin area (false during AJAX requests). */
    public $is_network_admin;

    // Integrations
    public bool $has_nextgen;

    // WordPress
    public bool $is_front = false;
    public bool $is_admin = false;
    public bool $is_ajaxcall = false;
		public bool $is_jsoncall = false;
		public bool $is_croncall = false;

    private bool $screen_is_set = false;
    public bool $is_screen_to_use = false; // where shortpixel optimizer loads
    public bool $is_our_screen = false; // where shortpixel hooks in more complicated functions.
		public bool $is_gutenberg_editor = false;
    public bool $is_classic_editor = false;
    public bool $is_bulk_page = false; // ShortPixel bulk screen.
    
    public ?string $screen_id = null;

    // Debug flag
    public bool $is_debug = false;
		// Is the plugin configured to automatically optimize on upload hook?
    public bool  $is_autoprocess = false;

    protected static $instance;

    public int $executionLimit;
    public int $executionStart;
    public int $memoryLimit;


  /**
   * Populates the environment fields immediately and defers a couple of
   * checks that aren't available at construct time (plugin integrations and
   * the current admin screen) to their respective WordPress hooks.
   */
  public function __construct()
  {
     $this->setServer();
     $this->setWordPress();
     add_action('plugins_loaded', array($this, 'setIntegrations') ); // not set on construct.
     add_action('current_screen', array($this, 'setScreen') );  // Not set on construct
  }

  /**
   * Returns the singleton instance, creating it on first access.
   *
   * @return EnvironmentModel
   */
  public static function getInstance()
  {
    if (is_null(self::$instance))
        self::$instance = new EnvironmentModel();

    /*if (! self::$instance->screen_is_set)
      self::$instance->setScreen(); */

    return self::$instance;
  }

  /** Check ENV is a specific function is allowed. Use this with functions that might be turned off on configurations
  * @param $function String  The name of the function being tested
  * Note: In future this function can be extended with other function edge cases.
  */
  public function is_function_usable($function)
  {
    if (count($this->disabled_functions) == 0)
    {
      $disabled = ini_get('disable_functions');
      $this->disabled_functions = explode(',', $disabled);
    }

    if (isset($this->disabled_functions[$function]))
      return false;

    if (function_exists($function))
      return true;

    return false;
  }

	/**
	 * Checks whether the running PHP version is at least the supplied version.
	 *
	 * @param string $needed Minimum required PHP version, e.g. "7.4".
	 * @return bool True if PHP_VERSION >= $needed.
	 */
	public function checkPHPVersion($needed)
	{
		 if (version_compare(PHP_VERSION, $needed) >= 0 )
		 {
			 return true;
		 }
		 return false;
	}

  /**
   * Checks if a plugin is active. This uses the WP is_plugin_active with addiotional checks. Also should be able to provide alternate ways since is_plugin_active is fallible.
   * @param  [type]  $name               Name of the plugin
   * @param  boolean $type                Check against all options ( in case plugin has i.e. pro version, by name )
   * @return boolean  Active or not
   */
	public function plugin_active($name, $type = 'all')
	{
     if (!function_exists('is_plugin_active')) {
      include_once(ABSPATH . 'wp-admin/includes/plugin.php');
     }

     $plugins = [
       'wpml' => 'sitepress-multilingual-cms/sitepress.php',
       'polylang' => ['normal' => 'polylang/polylang.php',
                      'pro' => 'polylang-pro/polylang.php'],
       'spai' => 'shortpixel-adaptive-images/short-pixel-ai.php',
       's3-offload' => ['lite' => 'amazon-s3-and-cloudfront/wordpress-s3.php',
                        'pro' => 'amazon-s3-and-cloudfront-pro/amazon-s3-and-cloudfront-pro.php'],
        'woocommerce' => 'woocommerce/woocommerce.php',
        'envira' => [ 'lite' => 'envira-gallery-lite/envira-gallery-lite.php',
                      'pro' => 'envira-gallery/envira-gallery.php',
                    ],
        'soliquy' => ['lite' => 'soliloquy-lite/soliloquy-lite.php',
                      'pro' => 'soliloquy/soliloquy.php',
                  ],
        'emr' => ['lite' => 'enable-media-replace/enable-media-replace.php',
                  'pro' => 'enable-media-replace-pro/enable-media-replace-pro.php',
                 ],

     ];

     if (false === isset($plugins[$name]))
     {
        return false;
     }

     if (is_array($plugins[$name]))
     {
      $check_plugins = $plugins[$name];
     }
     else {
       $check_plugins = [$plugins[$name]];
     }

     if ($type !== 'all')
     {
        $check_plugins = [$plugins[$name][$type]];
     }

     foreach($check_plugins as $index => $slug)
     {
        if (true === is_plugin_active($slug))
        {
           return true;
        }
     }

     return false;
	}

  /**
   * Reads the 1/5/15-minute system load averages from PHP's sys_getloadavg().
   *
   * Note: the method currently discards the return value — it exists as an
   * environment probe placeholder and returns null.
   *
   * @see https://www.php.net/manual/en/function.sys-getloadavg.php
   *
   * @return void
   */
  public function getSystemLoad()
  {
      $load = sys_getloadavg();
  }

  /**
   * Determines whether WordPress's active image editor is Imagick.
   *
   * Uses wp_get_image_editor() with a bundled test image so the check reflects
   * WP's own decision (which considers extension availability, MIME support,
   * and any filter overrides) rather than a bare extension_loaded('imagick').
   *
   * @see https://github.com/WordPress/WordPress/blob/master/wp-includes/class-wp-image-editor-imagick.php
   *
   * @return bool True if the active editor class is WP_Image_Editor_Imagick.
   */
  public function hasImagick()
  {
    $editor = wp_get_image_editor(\wpSPIO()->plugin_path('res/img/test.jpg'));
    $className = get_class($editor);

    if ($className == 'WP_Image_Editor_Imagick')
      return true;
    else
      return false;
  }

	/**
	 * Reports whether an offload integration (e.g. WP Offload Media) is active.
	 *
	 * @return bool True when the Offloader has resolved to a known offload name.
	 */
	public function hasOffload()
	{
			$off = \ShortPixel\External\Offload\Offloader::getInstance();
			$name = $off->getOffloadName();
			if (is_null($name))
				return false;
			else
				return true;
	}

  /* Return https or http via filter to use for remote requests / download requests. 
  * @return string 
  */
  public function getRequestProtocol() : string
  {
      return apply_filters('shortpixel/env/httpProto', 'https'); 
  }

  /**
   * Returns the identifier of the active offload plugin, if any.
   *
   * @return string|null Offload plugin name, or null when no offload is active.
   */
  public function getOffloadName()
  {
    $off = \ShortPixel\External\Offload\Offloader::getInstance();
    $name = $off->getOffloadName();
    return $name;
  }

  /**
   * Decides whether the plugin should use its "virtual/heavy" filesystem
   * features (which download remote files locally for CPU-intensive operations).
   *
   * Defaults to false when an offload plugin is active (to avoid ping-ponging
   * files back and forth) and true otherwise. Filterable through the
   * "shortpixel/file/virtual/heavy_features" filter.
   *
   * @return bool
   */
  public function useVirtualHeavyFunctions()
  {
      $bool = ($this->hasOffload()) ? false : true; // If has WP Offload, by default don't use.

      $bool = apply_filters('shortpixel/file/virtual/heavy_features', $bool);
      return $bool;
  }

  /**
   * Populates all server-level environment fields: web-server type (nginx/apache),
   * GD / Imagick / cURL availability, and the server's memory and execution
   * time limits (converted from PHP shorthand strings into integer
   * bytes/seconds).
   *
   * @return void
   */
  private function setServer()
  {
    $this->is_nginx = ! empty($_SERVER["SERVER_SOFTWARE"]) && strpos(strtolower(wp_unslash($_SERVER["SERVER_SOFTWARE"])), 'nginx') !== false ? true : false;
    $this->is_apache = ! empty($_SERVER["SERVER_SOFTWARE"]) && strpos(strtolower(wp_unslash($_SERVER["SERVER_SOFTWARE"])), 'apache') !== false ? true : false;
    $this->is_gd_installed = function_exists('imagecreatefrompng') && function_exists('imagejpeg');
    $this->is_imagick_installed = (extension_loaded('imagick')) ? true : false;

    $this->is_curl_installed = function_exists('curl_init');

    $this->memoryLimit = $this->unitToInt(ini_get('memory_limit'));

    $this->executionStart = time();
    $this->executionLimit = intval(ini_get('max_execution_time'));

  }


  /**
   * Populates WordPress-related environment fields: multisite / main-site
   * state, front vs. back context, AJAX / JSON / cron request flags, the
   * debug toggle, and the auto-optimize-on-upload setting.
   *
   * @return void
   */
  private function setWordPress()
  {
    $this->is_multisite = (function_exists("is_multisite") && is_multisite()) ? true : false;
    $this->is_mainsite = (function_exists('is_main_site') && true === is_main_site()) ? true : false;
    $this->is_network_admin = (function_exists('is_network_admin') && true === is_network_admin()) ? true : false; 

    $this->determineFrontBack();

    $this->is_ajaxcall = wp_doing_ajax();
		$this->is_jsoncall = wp_is_json_request();
    
		$this->is_croncall = wp_doing_cron();

    $this->is_debug = Log::debugIsActive();

    if (\wpSPIO()->settings()->autoMediaLibrary == 1)
      $this->is_autoprocess = true;



  }

  public function isRestRequest()
  {

    if (function_exists('wp_is_serving_rest_request')) // WP 6.5+
    {
        return wp_is_serving_rest_request();
    }
    return defined('REST_REQUEST') && REST_REQUEST;

  }

  /**
   * Classifies the current request as either admin/AJAX or front-end and
   * sets $this->is_admin / $this->is_front accordingly.
   *
   * @return void
   */
  protected function determineFrontBack()
  {
    if ( is_admin() || wp_doing_ajax() )
      $this->is_admin = true;
    else
      $this->is_front = true;

  }

  /**
   * Records which admin screen the current request is on and decides whether
   * the plugin should hook its UI into that screen.
   *
   * The "use screens" list is a merge of WordPress core screens (upload,
   * attachment, post/page editors) with the plugin's own admin pages
   * (settings, bulk), extended via the "shortpixel/init/optimize_on_screens"
   * filter. Also detects Gutenberg, the classic editor and the bulk screen so
   * downstream code can branch on them.
   *
   * @param \WP_Screen $screen The current screen object supplied by the
   *                           current_screen action.
   * @return void|false Returns false if the plugin's admin pages have not
   *                    yet been registered (e.g. during activation).
   */
  public function setScreen($screen)
  {
    // WordPress pages where we'll be active on.
    // https://codex.wordpress.org/Plugin_API/Admin_Screen_Reference
    $use_screens = array(
        'edit-post_tag', // edit tags
        'upload', // media library
        'attachment', // edit media
        'post', // post screen
        'page', // page editor
        'edit-post', // edit post
        'new-post',  // new post
        'edit-page', // all pages
        'media', // add new item screen
    );

    $use_screens = apply_filters('shortpixel/init/optimize_on_screens', $use_screens, $screen);

    $this->screen_id = $screen->id;
    if(is_array($use_screens) && in_array($screen->id, $use_screens)) {
          $this->is_screen_to_use = true;
    }

    // Our pages.
    $admin_pages = \wpSPIO()->get_admin_pages();
    // the main WP pages where SPIO hooks a lot of functions into, our operating area.
    $wp_pages = array('upload', 'attachment');
    $pages = array_merge($admin_pages, $wp_pages);

    /* pages can be null in certain cases i.e. plugin activation.
    * treat those cases as improper screen set.
    */
    if (is_null($pages))
    {
        return false;
    }
    $screen_id = $screen->id; //(property_exists($screen, 'in_admin') && 'network' === $screen->in_admin) ? str_replace('-network', '',$screen->id) : $screen->id;



    if ( in_array($screen_id, $pages))
    {
       $this->is_screen_to_use = true;
       if (in_array($screen_id, $admin_pages))
       {
       $this->is_our_screen = true;
       }
			 // Strpos instead of full screen id, because the first page (media_page) is not reliable and can change.
       if ( strpos($screen_id, 'wp-short-pixel-bulk') !== false)
        $this->is_bulk_page = true;
    }
		elseif (is_object($screen) && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			  $this->is_screen_to_use = true;
				$this->is_gutenberg_editor = true;
	  }
    // If settings / classic editor is by default, this get is not included, so test-override for now to always load on post, see if other page editor have issues with this.
    // If no issues, at some point this statements should be done uh better.
    elseif (isset($_GET['classic-editor']) || 'post' === $screen_id)
    {
      $this->is_screen_to_use = true;
      $this->is_classic_editor = true;

    }

    $this->screen_is_set = true;
  }

  /**
   * Late-binds third-party integration detection (currently NextGen Gallery)
   * that is not available at construct time.
   *
   * Fired on the plugins_loaded action.
   *
   * @return void
   */
  public function setIntegrations()
  {
    $ng = \ShortPixel\NextGenController::getInstance();
    $this->has_nextgen = $ng->has_nextgen();
  }

  /**
   * Switches the current user's Media Library view mode to "list" the first
   * time this runs for that user, then persists the preference so subsequent
   * invocations are a no-op.
   *
   * @return void
   */
  public function setDefaultViewModeList()
  {
      $settings = \wpSPIO()->settings();
      if( $settings->mediaLibraryViewMode == false)
      {
          $settings->mediaLibraryViewMode = 1;
          $currentUserID = false;
          if ( function_exists('wp_get_current_user') ) {
              $current_user = wp_get_current_user();
              $currentUserID = $current_user->ID;
              update_user_meta($currentUserID, "wp_media_library_mode", "list");
          }
      }

  }

  /**
   * Returns the plugin's slug relative to the WordPress plugins directory —
   * i.e. the "folder/file.php" value expected by is_plugin_active() and
   * similar WordPress APIs.
   *
   * @return string Plugin slug, e.g. "shortpixel-image-optimiser/wp-shortpixel.php".
   *                Empty string when the plugin directory has no parent directory.
   */
  public function getRelativePluginSlug()
  {
      $dir = SHORTPIXEL_PLUGIN_DIR;
      $file = SHORTPIXEL_PLUGIN_FILE;

      $fs = \wpSPIO()->filesystem();

      $plugins_dir = $fs->getDirectory($dir)->getParent();

      $slug = ''; 
      if ($plugins_dir !== false)
      {
        $slug = str_replace($plugins_dir->getPath(), '', $file);
      }

      return $slug;
  }

  /**
   * Returns whether generated WebP files should use the double-extension form
   * ("image.jpg.webp") rather than replacing the extension ("image.webp").
   *
   * Controlled by the SHORTPIXEL_USE_DOUBLE_WEBP_EXTENSION constant, defined
   * in wp-config.php or wp-shortpixel.php.
   *
   * @return bool
   */
  public function useDoubleWebpExtension()
  {
      if (defined('SHORTPIXEL_USE_DOUBLE_WEBP_EXTENSION') && SHORTPIXEL_USE_DOUBLE_WEBP_EXTENSION)
        return true;

      return false;
  }

  /**
   * Returns whether generated AVIF files should use the double-extension form
   * ("image.jpg.avif") rather than replacing the extension ("image.avif").
   *
   * Controlled by the SHORTPIXEL_USE_DOUBLE_AVIF_EXTENSION constant.
   *
   * @return bool
   */
	public function useDoubleAvifExtension()
  {
      if (defined('SHORTPIXEL_USE_DOUBLE_AVIF_EXTENSION') && SHORTPIXEL_USE_DOUBLE_AVIF_EXTENSION)
        return true;

      return false;
  }

	/**
	 * Returns whether "trusted" mode is enabled via the SHORTPIXEL_TRUSTED_MODE
	 * constant. When enabled, certain safety checks and confirmation prompts
	 * are skipped, intended for developer or CLI workflows.
	 *
	 * @return bool
	 */
	public function useTrustedMode()
	{
		 if (defined('SHORTPIXEL_TRUSTED_MODE') && true === SHORTPIXEL_TRUSTED_MODE)
		 {
			 	return true;
		 }
		 return false;
	}


   /**
    * Reports whether the current process has crossed its execution-time
    * budget so the queue processor knows it should stop and reschedule.
    *
    * The threshold is a percentage of max_execution_time (default 90 %,
    * filterable through "spio/process/max_execution"). A non-positive limit
    * means "no limit" and always returns false.
    *
    * @param array $args {
    *     Optional overrides.
    *
    *     @type int $limit Total time budget in seconds. Defaults to the
    *                      environment's captured executionLimit.
    * }
    * @return bool True when elapsed time is over the threshold.
    */
   public function IsOverTimeLimit($args = array())
      {
          $defaults = array(
              'limit' => $this->executionLimit
          );

          $args = wp_parse_args($args, $defaults);
          $limit = $args['limit'];
          $start = $this->executionStart;

          // No Limits
          if ($limit <= 0)
            return false;

          $elapsed = time() - $start; // Seconds elapsed since start of the process.

          if ($elapsed <= 0)
          {
            return false;
          }

          // max execution is the percentage of max execution time one can take upon.
          $limit_perc  = round($limit/100 * apply_filters('spio/process/max_execution', 90));

          if ($limit_perc <= $elapsed)
          {
              Log::addInfo('Process almost over execution time! - ' . $limit_perc . ' usage: ' . $elapsed );
              return true;
          }

          return false;
      }

      /**
       * Reports whether the current process is over its memory budget.
       *
       * Compares memory_get_usage() against a percentage of PHP's memory_limit
       * (default 90 %, filterable through "spio/process/max_memory"). A -1
       * memory limit (unlimited) always returns false.
       *
       * @param int $runCount Iteration counter, used only for diagnostic
       *                      logging when the threshold is crossed.
       * @return bool True when memory usage is over the threshold.
       */
      public function IsOverMemoryLimit($runCount)
      {
          $memory_limit = $this->memoryLimit;
          if (-1 === $memory_limit)
          {
             return false;
          }

          $current_mem = memory_get_usage();

          $percentage_limit = 90;
          $limit = round($memory_limit/100 * apply_filters('spio/process/max_memory', $percentage_limit));

          if ($current_mem >= $limit)
          {
            Log::addInfo('Process over maximum memory! ' . $runCount . ' runs - Current Mem / Limit ' . $current_mem .  ' ' . $limit . ' ( ' . $percentage_limit . ' %)');

             return true;
          }
          else {
            return false;
          }

      }

      /**
       * Converts a PHP shorthand size string (e.g. "128M", "1G") into an
       * integer number of bytes.
       *
       * Returns -1 when the input represents "unlimited" (a negative value,
       * as used by PHP's memory_limit ini directive to disable the cap).
       *
       * @param string $s Shorthand size string.
       * @return int Size in bytes, or -1 for unlimited.
       */
      private function unitToInt($s)
      {
        if ((int) $s < 0)
        {
           return -1; // unlimited
        }

        return (int)preg_replace_callback('/(\-?\d+)(.?)/', function ($m) {
            // Empty unit (plain bytes) short-circuits: strpos() with an empty
            // needle warns on PHP 7.4. A false result (unknown unit) coerces
            // to 0 — same multiplier as bytes — matching previous behaviour.
            $exponent = ('' === $m[2]) ? 0 : (int) strpos('BKMG', $m[2]);
            return $m[1] * pow(1024, $exponent);
        }, strtoupper($s));
      }



}
