<?php
declare(strict_types=1);
namespace ShortPixel\Model\AdminNotices;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

/**
 * Admin notice prompting the user to migrate legacy (pre-5.0) optimization metadata.
 *
 * @package ShortPixel\Model\AdminNotices
 */
class LegacyNotice extends \ShortPixel\Model\AdminNoticeModel
{
	/** @var string Unique notice key. */
	protected $key = 'MSG_CONVERT_LEGACY';

	/**
	 * Checks whether this notice should be automatically triggered.
	 * Currently disabled; must be triggered manually.
	 *
	 * @return bool Always false.
	 */
	protected function checkTrigger()
	{
		 return false;
	}

	/**
	 * Builds the HTML message explaining the legacy data format and providing
	 * a link to the bulk migration tool.
	 *
	 * @return string HTML message string.
	 */
	protected function getMessage()
	{
		$message = '<p><strong>' .  __('ShortPixel has found items in the media library with an outdated optimization format!', 'shortpixel-image-optimiser') . '</strong></p>';

		$message .= '<p>' . __('Prior to version 5.0, a different format was used to store ShortPixel optimization information. ShortPixel automatically migrates the media library items to the new format when they are opened. %s Please check if your images contain the optimization information after migration. %s Read more %s', 'shortpixel-image-optimiser') . '</p>';

		$message .=  '<p>' . __('It is recommended to migrate all items to the modern format by clicking the button below.', 'shortpixel-image-optimiser') . '</p>';
		$message .= '<p><a href="%s" class="button button-primary">%s</a></p>';

		$read_link = esc_url('https://shortpixel.com/knowledge-base/article/spio-5-tells-me-to-convert-legacy-data-what-is-this/?utm_source=plugin&utm_medium=spio&utm_campaign=plugin_notices');
		$action_link = esc_url(admin_url('upload.php?page=wp-short-pixel-bulk&panel=bulk-migrate'));
		$action_name = __('Migrate optimization data', 'shortpixel-image-optimiser');

		$message = sprintf($message, '<br>', '<a href="' . $read_link . '" target="_blank">', '</a>', $action_link, $action_name);

		return $message;
	}
}
