<?php
declare(strict_types=1);
namespace ShortPixel\Model\AdminNotices;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

use ShortPixel\Controller\StatsController as StatsController;
use ShortPixel\Controller\ApiKeyController as ApiKeyController;
use ShortPixel\Controller\AdminNoticesController as AdminNoticesController;
use ShortPixel\Controller\QuotaController as QuotaController;


/**
 * Admin notice shown when the user's ShortPixel API quota has been exhausted.
 *
 * @package ShortPixel\Model\AdminNotices
 */
class QuotaNoticeReached extends \ShortPixel\Model\AdminNoticeModel
{
	/** @var string Unique notice key. */
	protected $key = 'MSG_QUOTA_REACHED';

	/** @var string Severity level for this notice. */
	protected $errorLevel = 'error';


	/**
	 * Loads the notice and triggers the upgrade popup when the quota-reached notice is active.
	 *
	 * @return void
	 */
	public function load()
	{
     $bool = parent::load();
    
	}

	/**
	 * Checks whether the quota has been reached and resets the monthly/bulk upgrade notices.
	 *
	 * @return bool True when quota is exhausted, false if quota is still available.
	 */
	protected function checkTrigger()
	{
			$quotaController = QuotaController::getInstance();

			if ($quotaController->hasQuota() === true)
				return false;

		  $this->reset('MSG_UPGRADE_MONTH');
			$this->reset('MSG_UPGRADE_BULK');
	    return true;

	}

	/**
	 * Builds the detailed HTML message showing credits consumed, images still pending,
	 * an average compression dial, and action buttons to upgrade or confirm new credits.
	 *
	 * @return string HTML message string.
	 */
	protected function getMessage()
	{
		$statsControl = StatsController::getInstance();
		$averageCompression = $statsControl->getAverageCompression();
		$quotaController = QuotaController::getInstance();

		$keyControl = ApiKeyController::getInstance();

		//$keyModel->loadKey();

		// Without a displayable key the button goes to the plain login page,
		// tagged; with one it logs the user in (no UTMs on that link).
		$login_url = 'https://shortpixel.com/login/?utm_source=plugin&utm_medium=spio&utm_campaign=quota_notice_upgrade';
		$friend_url = 'https://shortpixel.com/login/';

		if ($keyControl->getKeyForDisplay())
		{
			$login_url = 'https://shortpixel.com/login/' . $keyControl->getKeyForDisplay() . '/spio-unlimited';
			$friend_url = $login_url . 'tell-a-friend';
		}

	 $message = '<div class="sp-quota-exceeded-alert"  id="short-pixel-notice-exceed">';

	 if($averageCompression) {

				$message .= '<div style="float:right;">
						<div class="bulk-progress-indicator" style="height: 110px">
								<div style="margin-top:5px">' . __('Average image<br>reduction until now:','shortpixel-image-optimiser') . '</div>
								<div id="sp-avg-optimization"><input type="text" id="sp-avg-optimization-dial" value="' . round($averageCompression) . '" class="dial percentDial" data-dialsize="60"></div>
								<script>
										jQuery(function() {
												if (ShortPixel)
												{
													ShortPixel.percentDial("#sp-avg-optimization-dial", 60);
												}
										});
								</script>
						</div>
				</div>';

		}

			$message .= '<h3>' . __('Quota Exceeded','shortpixel-image-optimiser') . '</h3>';

			$quota = $quotaController->getQuota();

			$creditsUsed = number_format($quota->monthly->consumed + $quota->onetime->consumed);
			$totalOptimized = $statsControl->find('total', 'images');
			$totalImagesToOptimize = number_format($statsControl->totalImagesToOptimize());

			$message .= '<p>' . sprintf(__('The plugin has optimized <strong>%s images</strong> and has been stopped because it has reached the available quota limit.','shortpixel-image-optimiser'),
						$creditsUsed);

			if($totalImagesToOptimize > 0) {

						$message .= sprintf(__('<strong> %s images and thumbnails</strong> have not been optimized by ShortPixel yet.','shortpixel-image-optimiser'), $totalImagesToOptimize  );
				}

			
			$upgradeButton = sprintf('<a href="https://shortpixel.com/pricing?utm_source=plugin&utm_medium=spio&utm_campaign=quota_notice_onetime" target="_blank" class="button button-primary" style="margin-right:10px;" >
							%s </a> ',
				   __('Buy one-time credits', 'shortpixel-image-optimiser'));

			 $message .= sprintf('</p>
					<div>
					%s
					<a class="button button-primary" href="%s"
					 title="%s" target="_blank" style="margin-right:10px;">
					 <strong>%s</strong>
					</a>	
					<button type="button" name="checkQuota" class="button" onclick="ShortPixel.checkQuota()">%s</button>
				</div>', $upgradeButton, 
				esc_url($login_url),
				__('Go to My Account and choose a plan','shortpixel-image-optimiser'),
				__('Upgrade to the Unlimited plan','shortpixel-image-optimiser'),
				__('I bought credits, check again','shortpixel-image-optimiser')
				);

			$message .= '</div>'; /// closing div
			return $message;
	}

}
