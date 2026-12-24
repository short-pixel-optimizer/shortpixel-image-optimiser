<?php
namespace ShortPixel;
use ShortPixel\Notices\NoticeController as NoticeController;
use ShortPixel\Controller\StatsController as StatsController;
use ShortPixel\Controller\QueueController as QueueController;
use ShortPixel\Controller\AdminNoticesController as AdminNoticesController;
use ShortPixel\Controller\Abilities\AbilitiesController as AbilitiesController;
use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;


if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

$opt = new QueueController();

$q = $opt->getQueue('media');

$env = \wpSPIO()->env();
$fs = \wpSPIO()->filesystem();

// Enable Media Replace gets its own view in this tab. Its data comes only from the action at the end of the tab.
$emrActive = $env->plugin_active('emr');
// `debug-view=emr` in the URL opens that view: EMR redirects back with it after its debug actions.
$emrViewOpen = (true === $emrActive && isset($_GET['debug-view']) && 'emr' === sanitize_key(wp_unslash($_GET['debug-view'])));

$debugUrl = add_query_arg(array('part' => 'debug', 'noheader' => true), $this->url);

if (Log::isManualDebug())
{
  $debugUrl = add_query_arg(['SHORTPIXEL_DEBUG' => sanitize_text_field($_GET['SHORTPIXEL_DEBUG'])], $debugUrl);
}

$logFileUrl = Log::getLogUrl();
?>

<section id="tab-debug" class="<?php echo esc_attr(($this->display_part == 'debug') ? 'active setting-tab' :'setting-tab'); ?>" data-part="debug">
  <h2>
    <?php esc_html_e('Debug','shortpixel-image-optimiser');?>
  </h2>

  <?php
  /* With Enable Media Replace active the tab shows two views, switched in CSS
   * only: the radio buttons come first so that `:checked ~` reaches the menu
   * and both views. The ShortPixel view is `.debug-view-spio`; the EMR view
   * is everything after it (the sections printed by the action at the end),
   * so the action keeps its place as the last thing in the tab. */
  if (true === $emrActive): ?>
  <input type="radio" name="debug-view" id="debug-view-spio" class="debug-view-toggle" <?php checked(false, $emrViewOpen); ?>>
  <input type="radio" name="debug-view" id="debug-view-emr" class="debug-view-toggle" <?php checked(true, $emrViewOpen); ?>>
  <div class="debug-views">
    <label for="debug-view-spio"><?php esc_html_e('ShortPixel Image Optimizer', 'shortpixel-image-optimiser'); ?></label>
    <label for="debug-view-emr"><?php esc_html_e('Enable Media Replace', 'shortpixel-image-optimiser'); ?></label>
  </div>
  <?php endif; ?>

  <div class="debug-view-spio">

  <div class='env'>
    <h3><?php esc_html_e('Environment', 'shortpixel-image-optimiser'); ?></h3>
    <div class='flex'>
      <span>NGINX</span><span><?php var_export($this->is_nginx); ?></span>
      <span>KeyVerified</span><span><?php var_export($view->key->is_verifiedkey); ?></span>
      <span>HtAccess writable</span><span><?php var_export($this->is_htaccess_writable); ?></span>
      <span>Multisite</span><span><?php var_export($this->is_multisite); ?></span>
      <span>Main site</span><span><?php var_export($this->is_mainsite); ?></span>
      <span>Network Admin</span><span><?php var_export($this->is_network_admin); ?></span>
      <span>Constant key</span><span><?php var_export($view->key->is_constant_key); ?></span>
      <span>Hide Key</span><span><?php var_export($view->key->hide_api_key); ?></span>
      <span>Has Nextgen</span><span><?php var_export($this->has_nextgen); ?></span>
			<span>Has Offload</span><span><?php
        $offload = \wpSPIO()->env()->hasOffload();
        var_export($offload);
        if (true === $offload)
        {
            echo ' (' .  \wpSPIO()->env()->getOffloadName() . ') ';
        }


       ?></span>

    </div>
		<div class='flex'>
			<span>GD Installed</span><span><?php var_export($env->is_gd_installed); ?></span>
      <span>Imagick Installed</span><span><?php var_export($env->is_imagick_installed); ?></span>
			<span>Curl Installed</span><span><?php var_export($env->is_curl_installed); ?></span>
		</div>

		<div class='flex'>
				<span>Uploads Base</span><span><?php echo esc_html((defined('SHORTPIXEL_UPLOADS_BASE')) ? SHORTPIXEL_UPLOADS_BASE : 'not defined'); ?></span>
				<span>Uploads Name</span><span><?php echo esc_html((defined('SHORTPIXEL_UPLOADS_NAME')) ? SHORTPIXEL_UPLOADS_NAME : 'not defined'); ?></span>
				<span>Backup Folder</span><span><?php echo esc_html((defined('SHORTPIXEL_BACKUP_FOLDER')) ? SHORTPIXEL_BACKUP_FOLDER : 'not defined'); ?></span>
        <span>LogFile</span><span><?php echo esc_html($logFileUrl); ?></span>
			

        <span>


		</div>
  </div> <!-- /env -->

  <div class='functions'>
    <h3><?php esc_html_e('Functions Usuable', 'shortpixel-image-optimiser'); ?></h3>
    <div class='flex'>
      <span>Finfo open</span><span><?php var_export(\wpSPIO()->env()->is_function_usable('finfo_open')); ?></span>
      <span>MimeContent Type</span><span><?php var_export(\wpSPIO()->env()->is_function_usable('mime_content_type')) ?></span>
      <span>Curl Init</span><span><?php var_export(\wpSPIO()->env()->is_function_usable('curl_init')); ?></span>    
    </div>

  </div>

  <div class='fs'>
    <h3><?php esc_html_e('FileSystem', 'shortpixel-image-optimiser'); ?></h3>
    <div class='flex'>
       <span>WpFileBase</span><span><?php var_export($fs->getWPFileBase()); ?></span>
       <span>Upload Base</span><span><?php var_export($fs->getWPUploadBase()); ?></span>
       <span>WPAbspath</span><span><?php var_export($fs->getWPAbsPath()); ?></span>

    </div>

  </div>

  <div class='settings'>
    <h3><?php esc_html_e('Settings', 'shortpixel-image-optimiser'); ?></h3>
    <?php $local = $this->view->key;

      $local->apiKey = strlen($local->apiKey) . ' chars'; ?>
       <h4>ApiKeySettings</h4>
    <pre><?php var_export($local); ?></pre>

    <h4>ApiKeyModel</h4>
 <pre><?php var_export($this->keyModel->getData()); ?></pre>


    <?php $settings = (array) $this->view->data;
     ksort($settings);
    ?>
    <h4><?php _e('Settings', 'shortpixel-image-optimiser'); ?></h4>
    <pre><?php var_export($settings); ?></pre>

  	<form method="POST" action="<?php 
    echo esc_url(add_query_arg(['sp-action' => 'action_debug_editSetting'],$debugUrl)) ?>">

      <?php wp_nonce_field($this->form_action, 'sp-nonce'); ?>

      <select name="edit_setting">
          <option value="">&nbsp;</option>
      <?php foreach($settings as $name => $value): ?>
        <option value="<?php echo esc_attr($name); ?>"><?php echo esc_html($name); ?></option>
      <?php endforeach; ?>
    </select>
      New Value <input name="new_value" value="">

    <button class='button' type='submit' name="Submit" value="update">Update</button>
    <button class='button' type='submit' name="Submit" value="remove">Remove</button>
</form>
  </div>


  <div class='quotadata'>
    <h3><?php esc_html_e('Quota Data', 'shortpixel-image-optimiser'); ?></h3>
    <pre><?php var_export($this->quotaData); ?></pre>
  </div>


  <div class='debug-quota'>
    <a href="<?php echo $this->getActionLink('action_debug_resetquota', ['part' => 'debug']);  ?>" class='button'>
        <?php _e('Clear Quota Data', 'shortpixel-image-optimiser');  ?>
    </a>

  </div>
  <div class="stats env">
      <h3><?php esc_html_e('Stats', 'shortpixel-image-optimiser'); ?></h3>
      <h4>Media</h4>
      <div class='flex'>
        <?php $statsControl = StatsController::getInstance();
        ?>
        <span>Items</span><span><?php echo esc_html($statsControl->find('media', 'items')); ?></span>
        <span>Thumbs</span><span><?php echo esc_html($statsControl->find('media', 'thumbs')); ?></span>
        <span>Images</span><span><?php echo esc_html($statsControl->find('media', 'images')); ?></span>
        <span>ItemsTotal</span><span><?php echo esc_html($statsControl->find('media', 'itemsTotal')); ?></span>
        <span>ThumbsTotal</span><span><?php echo esc_html($statsControl->find('media', 'thumbsTotal')); ?></span>

     </div>
     <h4>Custom</h4>
     <div class='flex'>
       <span>Custom Optimized</span><span><?php echo esc_html($statsControl->find('custom', 'items')); ?></span>
       <span>Custom itemsTotal</span><span><?php echo esc_html($statsControl->find('custom', 'itemsTotal')); ?>
       </span>
     </div>
     <h4>Total</h4>
     <div class='flex'>
        <span>Items</span><span><?php echo esc_html($statsControl->find('total', 'items')); ?></span>
        <span>Images</span><span><?php echo esc_html($statsControl->find('total', 'images')); ?></span>
        <span>Thumbs</span><span><?php echo esc_html($statsControl->find('total', 'thumbs')); ?></span>
     </div>
     <h4>Period</h4>
     <div class='flex'>
        <span>Month #1 </span><span><?php echo esc_html($statsControl->find('period', 'months', '1')); ?></span>
        <span>Month #2 </span><span><?php echo esc_html($statsControl->find('period', 'months', '2')); ?></span>
        <span>Month #3 </span><span><?php echo esc_html($statsControl->find('period', 'months', '3')); ?></span>
        <span>Month #4 </span><span><?php echo esc_html($statsControl->find('period', 'months', '4')); ?></span>
  	</div>
	</div> <!-- stats -->

  <div class='debug-stats'>
    <a href="
    <?php echo $this->getActionLink('action_debug_resetStats', ['part' => 'debug']); ?>" class="button">
    <?php _e('Clear Statistics', 'shortpixel-image-optimiser'); ?>
  </a>

  </div>

  <?php
    $abilitiesController = AbilitiesController::getInstance();
    $abilitiesCatalog = $abilitiesController->getAbilities();
    $abilitiesApiAvailable = $abilitiesController->isApiAvailable();
    $abilitiesInitEnabled = (bool) apply_filters( 'shortpixel/abilities/init', true );
  ?>
  <div class="mcp-abilities env">
    <h3><?php esc_html_e('SPIO MCP Abilities', 'shortpixel-image-optimiser'); ?> (<?php echo esc_html(count($abilitiesCatalog)); ?>)</h3>
    <div class='flex'>
      <span>Abilities API</span><span><?php var_export($abilitiesApiAvailable); ?></span>
      <span>Registration enabled</span><span><?php var_export($abilitiesInitEnabled); ?></span>
    </div>

    <div class='table mcp-abilities-list'>
      <div class='head'>
        <span>Name</span>
        <span>Label</span>
        <span>Permission</span>
        <span>MCP</span>
        <span>Registered</span>
      </div>
      <?php foreach ( $abilitiesCatalog as $abilityName => $abilityArgs ) :
        $permission = 'unknown';
        if ( isset( $abilityArgs['permission_callback'] ) && is_array( $abilityArgs['permission_callback'] ) ) {
          $callbackMethod = $abilityArgs['permission_callback'][1] ?? '';
          if ( 'userCanManage' === $callbackMethod ) {
            $permission = 'manage_options';
          } elseif ( 'userCanOptimize' === $callbackMethod ) {
            $permission = 'edit_others_posts';
          }
        }
        $mcpPublic = ! empty( $abilityArgs['meta']['mcp']['public'] );
        $isRegistered = $abilitiesController->isAbilityRegistered( $abilityName );
      ?>
      <div title="<?php echo esc_attr( $abilityArgs['description'] ?? '' ); ?>">
        <span><?php echo esc_html( $abilityName ); ?></span>
        <span><?php echo esc_html( $abilityArgs['label'] ?? '' ); ?></span>
        <span><?php echo esc_html( $permission ); ?></span>
        <span><?php echo $mcpPublic ? 'Y' : 'N'; ?></span>
        <span><?php echo $isRegistered ? 'Y' : 'N'; ?></span>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <?php $noticeController =  NoticeController::getInstance();
    $notices = $noticeController->getNotices();
  ?>

  <h3>Notices (<?php echo esc_html(count($notices)); ?>)</h3>
  <div class='table notices'>

    <div class='head'>
      <span>ID</span><span>Done</span><span>Dismissed</span><span>Persistent</span><span>Exclude</span><span>Include</span>
    </div>

  <?php foreach ($notices as $noticeObj):
			$exclude = $noticeObj->_debug_getvar('exclude_screens');
			$include = $noticeObj->_debug_getvar('include_screens');

			$exclude = is_array($exclude) ? implode(',', $exclude) : $exclude;
			$include = is_array($include) ? implode(',', $include) : $include;

	?>

  <div>
      <span><?php echo esc_html($noticeObj->getID()); ?></span>
      <span><?php echo ($noticeObj->isDone()) ? 'Y' : 'N'; ?> </span>
      <span><?php echo ($noticeObj->isDismissed()) ? 'Y' : 'N'; ?> </span>
      <span><?php echo ($noticeObj->isPersistent()) ? 'Y' : 'N'; ?> </span>
			 <span><?php echo esc_html($exclude); ?></span>
			 <span><?php echo esc_html($include); ?></span>
  </div>

  <?php endforeach; ?>

  <div class='debug-notices'>
    <a href="<?php echo $this->getActionLink('action_debug_resetNotices', ['part' => 'debug']); ?>" class="button">
      <?php _e('Reset Notices', 'shortpixel-image-optimiser'); ?>
    </a>

  </div>

	<div class='trigger-notices'>
		<form method="POST" action="<?php echo esc_url(add_query_arg(array('sp-action' => 'action_debug_triggerNotice'), $debugUrl)) ?>"
      >
			<?php wp_nonce_field($this->form_action, 'sp-nonce'); ?>
			<?php
				$controller = AdminNoticesController::getInstance();
				$notices = $controller->getAllNotices();

		 ?>
				<select name="notice_constant">
					 <option value="trigger-all">Trigger All</option>

					<?php
          if (is_array($notices))
          {
            foreach($notices as $key => $noticeObj)
						echo "<option value='$key'>$key </option>";
          }
						?>
				</select>
				<button class="button" type="submit">Trigger this Notice</button>

		</form>
	</div>

  <p>&nbsp;</p>

	<div class='table queue-stats'>
		<?php
      $opt = new QueueController();

		 	$statsMedia = $opt->getQueue('media');
			$statsCustom = $opt->getQueue('custom');

      $opt = new QueueController(['is_bulk' => true]);

		 	$bulkMedia = $opt->getQueue('media');
			$bulkCustom = $opt->getQueue('custom');


			$queues = array('media' => $statsMedia, 'custom' => $statsCustom, 'mediaBulk' => $bulkMedia, 'customBulk' => $bulkCustom);

			?>
			  <div class='head'>
					<span>Name</span>
					<span>In Queue</span>
					<span>In process</span>
					<span>Errors</span>
					<span>Fatal</span>
					<span>Done</span>
					<span>Total</span>
          <span>IsCustomOp</span>
				</div>
			<?php

			foreach($queues as $name => $queue):
					$stats = $queue->getStats();
          $options = $queue->getOptions();

          // Lazy options merger to show in titles. 
          $options_txt = false; 

          if (is_array($options))
          {
              $filters = []; 
              
              if(isset($options['filters']) && is_array($options['filters'])) 
              {
                  $filters = $options['filters'];
                  unset($options['filters']); 
              }
              
              
              $options = array_merge($options, $filters); 
              
              foreach($options as $opt => $val)
              {
                $options_txt .= " $opt : $val \n"; 
              }
          }

					echo "<div>";
            if (false !== $options_txt)
            {
                echo "<span title='$options_txt' ><u>" .  esc_html($name) . '</u></span>';
            }
            else
            {
                echo "<span >" .  esc_html($name) . '</span>';
            }

						echo "<span>" .  esc_html($stats->in_queue) . '</span>';
						echo "<span>" .  esc_html($stats->in_process) . '</span>';
						echo "<span>" .  esc_html($stats->errors) . '</span>';
						echo "<span>" .  esc_html($stats->fatal_errors) . '</span>';
						echo "<span>" .  esc_html($stats->done) . '</span>';
						echo "<span>" .  esc_html($stats->total) . '</span>';
            echo "<span>" .  $queue->getCustomDataItem('customOperation') . '</span>';
            
					echo "</div>";

				?>

			<?php endforeach; ?>

  <div class='debug-queue'>
    <form method="POST" action="<?php echo esc_url(add_query_arg(array('sp-action' => 'action_debug_resetQueue'),$debugUrl)) ?>"
      id="shortpixel-form-reset-queue">
			<?php wp_nonce_field($this->form_action, 'sp-nonce'); ?>
      <button class='button' type='submit'>Reset ShortQ</button>
			<select name="queue">
					<option>All</option>
					<?php foreach($queues as $name => $q)
					{
						 echo "<option>" . esc_attr($name) . "</option>";
					}
					?>
			</select>
      <label><input type="checkbox" name="use_uninstall">Uninstall</label>
      </form>
  </div>
</div> <!--- stats -->

<p></p>

<div class='debug-key'>
  <a href="<?php echo $this->getActionLink('action_debug_removeProcessorKey', ['part' => 'debug']); ?>" 
  class='button'><?php _e('Reset Processor Key', 'shortpixel-image-optimiser'); ?></a>

</div>

<?php // Closes the notices table opened above (`.table.notices`), which holds everything up to here: sections of other plugins start outside it. ?>
</div>

</div> <!-- /debug-view-spio -->

<?php
/**
 * Fires at the end of the Debug tab, after the plugin's own debug data.
 *
 * Other ShortPixel plugins print their own debug sections here (Enable Media
 * Replace does). While Enable Media Replace is active, what is printed here
 * is the "Enable Media Replace" view of the tab, and is hidden in the
 * "ShortPixel Image Optimizer" view. SPIO only fires the action: it does not
 * load or look for the data of the other plugin. A section brings its own
 * heading and handles its own actions: the settings script sends only the
 * forms in `.debug-view-spio` through its AJAX save, so a form printed here
 * submits to its own target. The stylesheet rules of this tab
 * (`.env .flex`, `.table`) apply to it. The tab, and so this action, exists
 * only while debug mode is on.
 *
 * @param string $debugTabUrl URL of this Debug tab (with the manual
 *                            SHORTPIXEL_DEBUG argument when it is in use),
 *                            for links and redirects that come back here.
 *                            With `debug-view=emr` added, the tab opens on
 *                            the Enable Media Replace view.
 */
do_action('shortpixel/settings/debug/sections', remove_query_arg('noheader', $debugUrl));
?>

</section>
