<?php
declare(strict_types=1);
namespace ShortPixel\Controller\View;

use ShortPixel\Controller\Backup\BackupController;
use ShortPixel\Controller\Front\CDNController;
use ShortPixel\Controller\Optimizer\OptimizeAiController;
use ShortPixel\Controller\QueueController;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;

use ShortPixel\Helper\UiHelper as UiHelper;

use ShortPixel\Controller\Queue\QueueItems as QueueItems;
use ShortPixel\Helper\DownloadHelper;
use ShortPixel\Model\AiDataModel;
use ShortPixel\Model\Converter\Converter;
use ShortPixel\Model\File\DirectoryModel;
use ShortPixel\Model\File\FileModel as FileModel;


/**
 * View controller for the ShortPixel meta box on the attachment edit screen.
 *
 * Adds a 'ShortPixel Info' meta box (side panel) to the WordPress attachment
 * edit page via the `add_meta_boxes_attachment` hook. The meta box renders the
 * `view-edit-media` template, which displays compression status, action buttons,
 * image dimensions, conversion and resize statistics, and — when debug mode is
 * active — a detailed diagnostic dump.
 *
 * Also provides addAIAlter() to inject an AI-data button into the attachment
 * fields (hooked to `attachment_fields_to_edit`, currently commented out at
 * the call site).
 *
 * @package ShortPixel\Controller\View
 */
class EditMediaViewController extends \ShortPixel\ViewController
{
      protected $template = 'view-edit-media';

      /** @var int|null WordPress post ID of the attachment being edited. */
      protected $post_id;
      /** @var mixed|null Retained for backward compatibility; not used in the current render path. */
      protected $legacyViewObj;

      /** @var \ShortPixel\Model\Image\MediaLibraryModel|false Image model for the current attachment, or false when not found. */
      protected $imageModel;
      /** @var bool Whether loadHooks() has already been called to avoid double-registration. */
      protected $hooked;

			protected static $instance;

      /**
       * Registers the add_meta_boxes_attachment action hook.
       *
       * Called once from load() via the $this->hooked guard. Sets $this->hooked
       * to true so subsequent load() calls are no-ops.
       *
       * @return void
       */
      protected function loadHooks()
      {
            add_action( 'add_meta_boxes_attachment', array( $this, 'addMetaBox') );
          //  add_action( 'attachment_fields_to_edit', [ $this, 'addAIAlter'], 10, 2);
            $this->hooked = true;
      
      }

      /**
       * Default controller action: registers hooks and enables trusted filesystem mode.
       *
       * Calls loadHooks() if not yet done. Starts trusted mode so the filesystem
       * helper can access attachment files without capability gating during the
       * meta-box render.
       *
       * @return void
       */
      public function load()
      {
        if (! $this->hooked)
          $this->loadHooks();

					$fs = \wpSPIO()->filesystem();
					$fs->startTrustedMode();

      }

      /**
       * Registers the 'ShortPixel Info' side meta box on the attachment edit screen.
       *
       * Callback for the `add_meta_boxes_attachment` action. The meta box calls
       * doMetaBox() to render its content.
       *
       * @return void
       */
      public function addMetaBox()
      {
          add_meta_box(
              'shortpixel_info_box',          // this is HTML id of the box on edit screen
              __('ShortPixel Info', 'shortpixel-image-optimiser'),    // title of the box
              array( $this, 'doMetaBox'),   // function to be called to display the info
              null,//,        // on which edit screen the box should appear
              'side'//'normal',      // part of page where the box should appear
              //'default'      // priority of the box
          );
      }

      /** Wordpress Filter to ( temp ) add a alt button for AI to the interface.
       * 
       * @param array $fields 
       * @param object $post 
       * @return array 
       */
      public function addAIAlter($fields, $post)
      { 
          $post_id = intval($post->ID);
          $fields['aibutton'] = [
              'label' => __('ShortPixel AI Data', 'shortpixel-image-optimiser'), 
              'input' => 'html', 
              'html' => "<a href='javascript:window.ShortPixelProcessor.screen.RequestAlt($post_id)' class='button button-secondary'>" . __('Generate', 'shortpixel-image-optimiser') . "</a>
                 <div class='shortpixel-alt-messagebox' id='shortpixel-ai-messagebox-$post_id'>&nbsp;</div>
               ",
          ];
         
          return $fields;
      }

      /**
       * Renders the ShortPixel meta box content for an attachment.
       *
       * Loads the image model for $post->ID. When the model cannot be found (not an
       * image or file missing), renders the template with an error status message.
       * Otherwise populates $this->view with status text, action buttons, burger-menu
       * list, image dimensions, per-image statistics, and (in debug mode) a full
       * diagnostic dump, then includes the `view-edit-media` template.
       *
       * Action buttons are suppressed when the current user does not have the
       * required ShortPixel capability ($this->userIsAllowed).
       *
       * @param \WP_Post $post The attachment post object.
       * @return bool|void False when the image model cannot be loaded; void otherwise.
       */
       public function dometaBox($post)
      {
          $this->post_id = $post->ID;
					$this->view->debugInfo = array();
					$this->view->debugOpen = array();
					$this->view->debugActions = array();
					$this->view->id = $this->post_id;
					$this->view->list_actions = '';

          $fs = \wpSPIO()->filesystem();
          $this->imageModel = $fs->getMediaImage($this->post_id);

					// Asking for something non-existing.
					if ($this->imageModel === false)
					{
						$this->view->status_message = __('File Error. This could be not an image or the file is missing', 'shortpixel-image-optimiser');

						$this->loadView();
						return false;
					}

          $this->view->status_message = null;

         	$this->view->text = UiHelper::getStatusText($this->imageModel);
          $this->view->list_actions = UiHelper::getListActions($this->imageModel);
          $this->view->image = [ 'width' => $this->imageModel->get('width'), 'height' => $this->imageModel->get('height'), 'extension' => $this->imageModel->getExtension() ];

          if ( count($this->view->list_actions) > 0)
            $this->view->list_actions = UiHelper::renderBurgerList($this->view->list_actions, $this->imageModel);
          else
            $this->view->list_actions = '';

          $this->view->actions = UiHelper::getActions($this->imageModel);
          $this->view->stats = $this->getStatistics();

          if (! $this->userIsAllowed)
          {
            $this->view->actions = array();
            $this->view->list_actions = '';
          }

          if(true === \wpSPIO()->env()->is_debug )
          {
            $this->view->debugInfo = $this->getDebugInfo();
            $this->view->debugOpen = $this->getDebugOpenKeys();
            $this->view->debugActions = $this->getDebugActions();
          }

          $this->loadView();
      }

      /**
       * Returns a success/status text string for the current image model.
       *
       * Delegates to UIHelper::renderSuccessText(). Not currently called from the
       * main render path (doMetaBox() uses UiHelper::getStatusText() instead).
       *
       * @return string HTML status string.
       */
      protected function getStatusMessage()
      {
          return UIHelper::renderSuccessText($this->imageModel);
      }

      /**
       * Collects per-image optimization statistics for display in the meta box.
       *
       * Returns an empty array when the image has not been optimized. Otherwise
       * returns an array of [label, value] pairs covering: EXIF retention,
       * format conversion (or conversion failure reason), resize dimensions,
       * optimization timestamp, and a link to the stats knowledge base article.
       *
       * @return array<int, array{0: string, 1: string}> Rows of [label, value] pairs.
       */
      protected function getStatistics()
      {
        $stats = [];
        $imageObj = $this->imageModel;
        $did_keepExif = $imageObj->getMeta('did_keepExif');

				$did_convert = $imageObj->getMeta()->convertMeta()->isConverted();
        $resize = $imageObj->getMeta('resize');

				// Not optimized, not data.
				if (! $imageObj->isOptimized())
					return array();


        $exifData = UIHelper::getExifDisplayValues($did_keepExif);

        if (is_array($exifData) && isset($exifData['line']))
        {
           $stats[] = [$exifData['line'], ''];
        }


        if (true === $did_convert )
        {
					$ext = $imageObj->getMeta()->convertMeta()->getFileFormat();
          $stats[] = array(  sprintf(__('Converted from %s','shortpixel-image-optimiser'), $ext), '');
        }
				elseif (false !== $imageObj->getMeta()->convertMeta()->didTry()) {
					$ext = $imageObj->getMeta()->convertMeta()->getFileFormat();
					$error = $imageObj->getMeta()->convertMeta()->getError(); // error code.
					$stats[] = array(UiHelper::getConvertErrorReason($error), '');
				}

        if ($resize == true)
        {
            $from = $imageObj->getMeta('originalWidth') . 'x' . $imageObj->getMeta('originalHeight');
            $to  = $imageObj->getMeta('resizeWidth') . 'x' . $imageObj->getMeta('resizeHeight');
						$type = ($imageObj->getMeta('resizeType') !== null) ? '(' . $imageObj->getMeta('resizeType') . ')' : '';
            // %1$s = resize type in brackets, or empty; trim() drops the gap when it is empty.
            $stats[] = array(trim(preg_replace('/\s+/', ' ', sprintf(__('Resized %1$s %2$s to %3$s', 'shortpixel-image-optimiser'), $type, $from, $to))), '');
        }

        $tsOptimized = $imageObj->getMeta('tsOptimized');
        if ($tsOptimized !== null)
          $stats[] = array(__("Optimized on:", 'shortpixel-image-optimiser') . "<br /> ", UiHelper::formatTS($tsOptimized) );

				if ($imageObj->isOptimized())
				{
					$stats[] = array( sprintf(__('%s %s Read more about these stats %s', 'shortpixel-image-optimiser'), '
					<p><img alt="' . esc_attr__('Info', 'shortpixel-image-optimiser') . '" src="' . esc_url( wpSPIO()->plugin_url('res/img/info-icon.png' )) . '" style="margin-bottom: -4px;"/>', '<a href="https://shortpixel.com/knowledge-base/article/the-stats-from-the-shortpixel-column-in-the-media-library-explained/?utm_source=plugin&utm_medium=spio&utm_campaign=plugin_media_library" target="_blank">', '</a></p>'), '');
				}

        return $stats;
      }

      /**
       * Returns the action buttons shown at the bottom of the debug window.
       *
       * Actions change the image, so they are kept apart from the diagnostic rows
       * and ask for confirmation before they run.
       *
       * @return array<string, array{label: string, confirm: string, onclick: string}> Actions keyed by name.
       */
      protected function getDebugActions()
      {
          $actions = [];

          if (OptimizeAiController::getInstance()->isAIEnabled())
          {
            $actions['ai-redo'] = [
              'label' => __('Redo AI Replacement', 'shortpixel-image-optimiser'),
              'confirm' => __('Redo the AI replacement for this image? This sends a new AI request.', 'shortpixel-image-optimiser'),
              'onclick' => 'window.ShortPixelProcessor.screen.RedoAiReplacement(' . intval($this->post_id) . ');',
            ];
          }

          return $actions;
      }

      /**
       * Returns the debug rows the user unfolded in an earlier debug session.
       *
       * The debug window folds every array / object row by default. res/js/shortpixel-debug.js
       * stores the keys of the rows the user opens in the `spio_debug_open` cookie
       * (comma-separated, expires after a day); the view renders those rows with
       * the `open` attribute, so the folding itself needs no JavaScript.
       *
       * @return string[] Row keys (see getDebugInfo()) to render unfolded.
       */
      protected function getDebugOpenKeys()
      {
          if (! isset($_COOKIE['spio_debug_open']))
          {
            return [];
          }

          $raw = sanitize_text_field(wp_unslash($_COOKIE['spio_debug_open']));
          $keys = array_map('sanitize_key', explode(',', $raw));

          return array_values(array_filter($keys));
      }

      /**
       * Collects full diagnostic information for an attachment (debug mode only).
       *
       * Returns an empty array immediately when SPIO debug mode is off. Otherwise
       * builds an array of [label, value] pairs covering: attachment URL and file
       * path, virtual status, image dimensions and MIME type, ShortPixel status flags
       * (processable, optimized, restorable, DB record), conversion metadata, WPML
       * duplicates, queue enqueue data, AI processability (when AI is enabled),
       * backup file locations for the main image and all thumbnails, and the raw
       * WordPress attachment metadata array.
       *
       * Every row has a named key (e.g. 'queue-item', 'backup-data',
       * 'thumbnail-medium'). The view uses the key as the row's CSS class
       * (`debug-<key>`) and, for rows whose value is an array or object, as the
       * id under which the row's folded / unfolded state is kept in the
       * `spio_debug_open` cookie (see getDebugOpenKeys()).
       *
       * Array / object rows carry a third element: a short description of where the
       * data comes from (system · source · meaning), shown next to the row's title.
       *
       * @return array<string, array{0: string, 1: mixed, 2?: string}> Rows of [label, value, description], keyed by row name.
       */
      protected function getDebugInfo()
      {
          if(! \wpSPIO()->env()->is_debug )
          {
            return [];
          }

          $meta = \wp_get_attachment_metadata($this->post_id);

          $fs = \wpSPIO()->filesystem();

					$imageObj = $this->imageModel;

					if ($imageObj->isProcessable())
					{
						 $optimizeData = $imageObj->getOptimizeData();
						 $urls = $optimizeData['urls'];
					}

          $optimizeAiController = OptimizeAiController::getInstance();

					$thumbnails = $imageObj->get('thumbnails');
					$processable = ($imageObj->isProcessable()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> (' . $imageObj->getReason('processable') . ')';
          $optimized = ($imageObj->isOptimized()) ? '<span class="green">Yes</span>' : '<span class="red">No</span>';

					$anyFileType = ($imageObj->isProcessableAnyFileType()) ? '<span class="green">Yes</span>' : '<span class="red">No</span>';
					$restorable = ($imageObj->isRestorable()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> (' . $imageObj->getReason('restorable') . ')';

					$hasrecord = ($imageObj->hasDBRecord()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> ';

          $debugInfo = [];
          $debugInfo['url'] = array(__('URL (get attachment URL)', 'shortpixel_image_optiser'), wp_get_attachment_url($this->post_id));
          $debugInfo['file'] = array(__('File (get attached)', 'shortpixel-image-optimiser'), get_attached_file($this->post_id));

					if ($imageObj->is_virtual())
					{
            $virtual = $imageObj->get('virtual_status');
            if($virtual == FileModel::$VIRTUAL_REMOTE)
              $vtext = 'Remote';
            elseif($virtual == FileModel::$VIRTUAL_STATELESS)
              $vtext = 'Stateless';
            else
              $vtext = 'Not set';

						$debugInfo['virtual'] = array(__('Is Virtual: ', 'shortpixel-image-optimiser') . $vtext, $imageObj->getFullPath() );
					}

					if ($imageObj->is_streamwrapper())
					{
						$debugInfo['streamwrapper'] = array(__('Is Stream Wrapper', 'shortpixel-image-optimiser'), $imageObj->getFullPath(), 'SPIO · FileModel::is_streamwrapper() · the file is on a local stream wrapper (e.g. vip://) and is handled as a file system path');
					}

          $debugInfo['size-mime'] = array(__('Size and Mime (ImageObj)', 'shortpixel-image-optimiser'), $imageObj->get('width') . 'x' . $imageObj->get('height'). ' (' . $imageObj->get('mime') . ')');
          $debugInfo['status'] = array(__('Status (ShortPixel)', 'shortpixel-image-optimiser'), $imageObj->getMeta('status') . ' '   );

					$debugInfo['processable'] = array(__('Processable', 'shortpixel-image-optimiser'), $processable);
          $debugInfo['optimized'] = array(__('Optimized', 'shortpixel-image-optimiser'), $optimized);
					$debugInfo['any-filetype'] = array(__('Avif/Webp needed', 'shortpixel-image-optimiser'), $anyFileType);
					$debugInfo['restorable'] = array(__('Restorable', 'shortpixel-image-optimiser'), $restorable);
					$debugInfo['db-record'] = array(__('Record', 'shortpixel-image-optimiser'), $hasrecord);

          $lastSave = $imageObj->getMeta('lastSave'); 
          if (null !== $lastSave)
          {
             $debugInfo['last-save'] = array(__('Last Saved', 'shortpixel-image-optimiser'), $lastSave);
          }

					if ($imageObj->getMeta()->convertMeta()->didTry())
					{
						 $debugInfo['convert-converted'] = array(__('Converted', 'shortpixel-image-optimiser'), ($imageObj->getMeta()->convertMeta()->isConverted() ?'<span class="green">Yes</span>' : '<span class="red">No</span> '));
						 $debugInfo['convert-checksum'] = array(__('Checksum', 'shortpixel-image-optimiser'), $imageObj->getMeta()->convertMeta()->didTry());
						 $debugInfo['convert-error'] = array(__('Error', 'shortpixel-image-optimiser'), $imageObj->getMeta()->convertMeta()->getError());
					}

          $debugInfo['wpml-duplicates'] = array(__('WPML Duplicates', 'shortpixel-image-optimiser'), json_encode($imageObj->getWPMLDuplicates()) );

					if ($imageObj->getParent() !== false)
					{
						 $debugInfo['wpml-parent'] = array(__('WPML duplicate - Parent: ', 'shortpixel-image-optimiser'), $imageObj->getParent());
					}

					if (isset($urls))
					{
						 $debugInfo['optimize-urls'] = array(__('To Optimize URLS', 'shortpixel-image-optimiser'),  $urls, 'SPIO · ImageModel::getOptimizeData() · URLs of the files the optimization API is asked to process');
					}

          $item = QueueItems::getImageItem($imageObj);

          if ($imageObj->isProcessable())
					{
             $item->setDebug();
             $item->newOptimizeAction();

             $counts = $item->data()->counts;

						 $returnEnqueue = $item->returnEnqueue();

						 $debugInfo['queue-item'] = array(__('Image to Queue', 'shortpixel-image-optimiser'), $returnEnqueue, 'SPIO queue · QueueItem::returnEnqueue() · what an optimize action would enqueue (debug dry run, nothing is queued)');
             $debugInfo['queue-counts'] = [__('Counts', 'shortpixel-image-optimiser'), $counts, 'SPIO queue · QueueItem data()->counts · credits and files (base, WebP, AVIF) that optimization would use'];

					}

          if ( $optimizeAiController->isAIEnabled())
          {
            $aiDataModel = AiDataModel::getModelByAttachment($this->post_id);

            $aiProcessable = ($aiDataModel->isProcessable()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> ';

            $debugInfo['ai-processable'] = ['AI - is Processable', $aiProcessable]; 

            if (true === $aiDataModel->isProcessable())
            {
              $debugInfo['ai-paramlist'] = ['AI - Paramlist', $aiDataModel->getOptimizeData(), 'SPIO AI · AiDataModel::getOptimizeData() · request the AI API would get, built from the AI settings'];            
            }
            else
            {
               $debugInfo['ai-reason'] = ['AI - Reason', $aiDataModel->getProcessableReason(), 'SPIO AI · AiDataModel::getProcessableReason() · why AI cannot process this image'];
            }
            if (true === $aiDataModel->isSomeThingGenerated())
            {
              $debugInfo['ai-generated'] = ['AI - Generated', $aiDataModel->getGeneratedData(), 'SPIO AI · AiDataModel::getGeneratedData() · AI-generated texts, from the shortpixel_aipostmeta table'];
            }

          }

          $backupController = BackupController::getBackupController(); 
          
          $backupModel = $backupController->getModel($imageObj);
          $backupData = $backupModel->getBackupData(); 

          $needs_regen = ($backupModel->needsRegenerate()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> ';

          $debugInfo['backup-needs-regenerate'] = ['Backup thumbnails needs regenerate', $needs_regen]; 
          $debugInfo['backup-data'] = ['BackupData', $backupData, 'SPIO backup · BackupModel::getBackupData() · backup status and file for the main image and every thumbnail, read from disk']; 


          $debugInfo['image-model-metadata'] = array(__('ImageModel Metadata (ShortPixel)', 'shortpixel-image-optimiser'), $imageObj, 'SPIO · MediaLibraryModel object · ShortPixel metadata, from the shortpixel_postmeta table');
					$debugInfo['separator-image-metadata'] = array('', '<hr>');

          $debugInfo['wp-metadata'] = array(__('WordPress Get Attachment Metadata', 'shortpixel-image-optimiser'), $meta, 'WordPress · wp_get_attachment_metadata() · the _wp_attachment_metadata post meta (sizes, file, image_meta)');
					$debugInfo['separator-wp-metadata'] = array('', '<hr>');


						if ($backupModel->hasBackup($imageObj) )
            {
            	$backupFile = $backupModel->getBackupFile($imageObj);
              if (false === is_object($backupFile))
              {
                 $backupFile = $backupModel->getMainBackupFile();
              }
            }
						else {
							 $backupFile = $fs->getFile($fs->getBackupDirectory($imageObj) . $backupModel->getBackupFileName($imageObj));
						}

            $debugInfo['backup-folder'] = array(__('Backup Folder', 'shortpixel-image-optimiser'), (string) $backupFile->getFileDir() );
						if ($backupModel->hasBackup($imageObj))
            {
							$backupText = __('Backup File:', 'shortpixel-image-optimiser');
              $debugInfo['backup-file'] = array( $backupText, (string) $backupFile . '(' . UiHelper::formatBytes($backupFile->getFileSize()) . ')' );

              $debugInfo['backup-main'] = ['Main Backup:', (string) $backupModel->getMainBackupFile()];
            }
              else {
							$backupText = __('Target Backup File after optimization (no backup) ', 'shortpixel-image-optimiser');
              $debugInfo['backup-main-missing'] = array(__("No Main File Backup Available", 'shortpixel-image-optimiser'), '');
              $debugInfo['backup-target'] = [$backupText, (string) $backupFile];
						}

					if ($imageObj->getMeta()->convertMeta()->isConverted())
					{
							//$convertedBackup = ($imageObj->hasBackup(array('forceConverted' => true))) ? '<span class="green">Yes</span>' : '<span class="red">No</span>';
              $convertedBackup = ($backupModel->hasBackup($imageObj)) ? '<span class="green">Yes</span>' : '<span class="red">No</span>';
							$backup = $backupModel->getBackupFile($imageObj);
						 $debugInfo['converted-has-backup'] = array('Has converted backup', $convertedBackup);
						 if (is_object($backup))
						 	$debugInfo['converted-backup'] = array('Backup: ', $backup->getFullPath() );
				}

          if (true === $imageObj->hasOriginal())
          {
             $original = $imageObj->getOriginalFile();
             $debugInfo['original-file'] = array(__('Has Original File: ', 'shortpixel-image-optimiser'), $original->getFullPath()  . '(' . UiHelper::formatBytes($original->getFileSize()) . ')');
             $orbackup = $backupModel->getBackupFile($original);

             $processable = ($original->isProcessable()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> (' . $original->getReason('processable') . ')';
             
             $restorable = ($original->isRestorable()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> (' . 		$original->getReason('restorable') . ')';

             $debugInfo['original-processable'] = ['Original Processable:', $processable];
             $debugInfo['original-restorable'] = ['Original Restorable:', $restorable];


          if ($orbackup)
              $debugInfo['original-backup'] = array(__('Has Backup Original Image', 'shortpixel-image-optimiser'), $orbackup->getFullPath() . '(' . UiHelper::formatBytes($orbackup->getFileSize()) . ')');
						$debugInfo['separator-original'] = array('', '<hr>');
          }


          if (! isset($meta['sizes']) )
          {
             $debugInfo['thumbnails-missing'] = array('',  __('Thumbnails were not generated', 'shortpixel-image-optimiser'));
          }
          else
          {
            foreach($thumbnails as $thumbObj)
            {
							$size = $thumbObj->get('size');

              $display_size = ucfirst(str_replace("_", " ", (string) $size));

              if ($thumbObj === false)
              {
                $debugInfo['thumbnail-missing-' . $size] =  array(__('Thumbnail not found / loaded: ', 'shortpixel-image-optimiser'), $size );
                continue;
              }

            //  $url = $thumbObj->getURL(); 
              $url = $fs->pathToUrl($thumbObj);
              $filename = $thumbObj->getFullPath();
              $fileDir = $thumbObj->getFileDir();

							$backupFile = $backupModel->getBackupFile($thumbObj);
							if ($backupModel->hasBackup($thumbObj) && is_object($backupFile))
							{
								$backup = $backupFile->getFullPath();
								$backupText = __('Backup File:', 'shortpixel-image-optimiser');
							}
							else {
								$backupFile = $fs->getFile($fs->getBackupDirectory($thumbObj) . $backupModel->getBackupFileName($thumbObj));
								$backup = $backupFile->getFullPath();
								$backupText = __('Target Backup File after optimization (no backup) ', 'shortpixel-image-optimiser');
							}

              $width = $thumbObj->get('width');
              $height = $thumbObj->get('height');

					$processable = ($thumbObj->isProcessable()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> (' . $thumbObj->getReason('processable') . ')';
					$restorable = ($thumbObj->isRestorable()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> (' . 		$thumbObj->getReason('restorable') . ')';
					$hasrecord = ($thumbObj->hasDBRecord()) ? '<span class="green">Yes</span>' : '<span class="red">No</span> ';

					$dbid = $thumbObj->getMeta('databaseID');

              $debugInfo['thumbnail-' . $size] = array('', "<div class='" . esc_attr($size) . " previewwrapper'><img src='" . esc_url($url) . "'><p class='label'>
							<b>URL:</b> $url ( $display_size - $width X $height ) <br><b>FileName:</b>  $filename <br>
              <b>FileDir:</b> $fileDir <br> <b> $backupText </b> $backup </p>
							<p><b>Processable: </b> $processable <br> <b>Restorable:</b>  $restorable <br> <b>Record:</b> $hasrecord ($dbid) </p>
							<hr></div>");
            }
          }
          return $debugInfo;
      }



} // controller .
