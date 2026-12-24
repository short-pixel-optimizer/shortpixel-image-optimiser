<?php
declare(strict_types=1);

namespace ShortPixel\Controller\Optimizer;

use ShortPixel\Controller\Api\RequestManager;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly.
}

use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;
use ShortPixel\Controller\ResponseController as ResponseController;

use ShortPixel\Model\Queue\QueueItem as QueueItem;

use ShortPixel\Helper\DownloadHelper as DownloadHelper;
use ShortPixel\Model\Image\ImageModel as ImageModel;
use ShortPixel\Helper\UiHelper as UiHelper;


use ShortPixel\Controller\Api\ApiController as ApiController;
use ShortPixel\Controller\ApiKeyController as ApiKeyController;

use ShortPixel\Model\Converter\Converter as Converter;

use ShortPixel\Controller\AjaxController as AjaxController;
use ShortPixel\Controller\Queue\QueueItems;
use ShortPixel\Controller\QuotaController as QuotaController;
use ShortPixel\Controller\StatsController as StatsController;

/**
 * Handles the standard image optimization pipeline: API submission, result processing,
 * file download, and image model updates.
 *
 * This is the primary optimizer subclass. QueueController calls sendToProcessing() which
 * delegates to ApiController::processMediaItem() or processActionItem() depending on the
 * action. After the API responds, handleAPIResult() is called: it branches on action type
 * (optimize/convert_api → handleOptimizeAction(); remove_background/scale_image →
 * handleAction()) and on result status (success, error, partial-success, quota exceeded,
 * timeout). Optimized files are downloaded to temp paths in handleOptimizedItem() and
 * then applied to the image model. On full success the 'shortpixel/image/optimised' hook
 * is fired. Items still having processable URLs after one round-trip are re-enqueued
 * automatically for further processing.
 *
 * @package ShortPixel\Controller\Optimizer
 */
class OptimizeController extends OptimizerBase
{

  /** Binds the optimize API controller and sets the API name for queue result handling. */
  public function __construct()
  {
    parent::__construct();
    $this->api = ApiController::getInstance();
    $this->apiName = 'optimize';
  }

  /**
   * Prepares the queue item for optimization and adds it to the async queue.
   *
   * @param QueueItem $qItem The item to enqueue.
   * @param array     $args  Optimization arguments (e.g. compressionType, smartcrop).
   * @return \stdClass Queue status object from the queue layer.
   */
  public function enQueueItem(QueueItem $qItem, $args = []) : \stdClass
  {
    $queue = $this->getCurrentQueue($qItem);
    $qItem->newOptimizeAction($args);

    $status = $queue->addQueueItem($qItem);
    return $status;
  }


  /** Item check before the enqueueing happens 
   * 
   * @param QueueItem  $qItem 
   * @return bool
  **/
  public function checkItem(QueueItem $qItem) : bool
  {
    /*  $defaults = array(
          'forceExclusion' => false,
          'action' => 'optimize',
      );
      $args = wp_parse_args($args, $defaults); */

    //$fs = \wpSPIO()->filesystem();

    // $json = $this->getJsonResponse();
    $bool = $this->checkImageModel($qItem);

    if (false === $bool) {
      return false;
    }

    $imageModel = $qItem->imageModel;

    // Manual Optimization order should always go trough
    if ($imageModel->isOptimizePrevented() !== false) {
      $imageModel->resetPrevent();
    }

    $is_processable = $imageModel->isProcessable();
    // Allow processable to be overridden when using the manual optimize button
    if (false === $is_processable && true === $imageModel->isUserExcluded() && true === $qItem->data()->forceExclusion) {
      $imageModel->cancelUserExclusions();
      $is_processable = true;
    }

    // If is not processable and not user excluded (user via this way can force an optimize if needed) then don't do it!
    if (false === $is_processable) {
      $qItem->addResult([
        'message' => $imageModel->getProcessableReason(),
        'is_error' => true,
        'is_done' => true,
        'fileStatus' => ImageModel::FILE_STATUS_ERROR,
      ]);
    } else {
      return true;
    }

    return false;
  }

  /**
   * Dispatches the queue item to the ApiController for optimization or to a direct action handler.
   *
   * Routes 'optimize' and 'convert_api' actions through ApiController::processMediaItem(), and
   * 'remove_background'/'scale_image' through ApiController::processActionItem(). Applies
   * forceExclusion user-exclusion override before sending if required.
   *
   * @param QueueItem $qItem The item to send for processing.
   * @return void
   */
  public function sendToProcessing(QueueItem $qItem): void
  {
    $action = $qItem->data()->action;

    if ('optimize' === $action || 'convert_api' ===  $action) {
      $is_processable = $qItem->imageModel->isProcessable();

      // Allow processable to be overridden when using the manual optimize button - ignore when this happens already to be in queue.
      if (false === $is_processable) {
        if (! is_null($qItem->data()->forceExclusion) && true == $qItem->data()->forceExclusion) {
          $qItem->imageModel->cancelUserExclusions();
        }
      }

      $this->api->processMediaItem($qItem, $qItem->imageModel);
    }

    if ('remove_background' === $action || 'scale_image' === $action ) {
      $this->api->processActionItem($qItem);
    }
  }

  /**
   * Processes the API result stored on the queue item after sendToProcessing().
   *
   * Branches first on error/success, then on action type. For errors, maps API status
   * codes to AjaxController error constants and records them on the ResponseController.
   * For successes, delegates to handleOptimizeAction() or handleAction(). Always appends
   * a KB search link to error results and a formatted response message to all results.
   *
   * @param QueueItem $qItem The queue item whose result should be evaluated.
   * @return bool|void Returns false if the image model is invalid; void otherwise.
   */
  public function handleAPIResult(QueueItem $qItem)
  {
    $imageModel = $qItem->imageModel;
    $q = $this->getCurrentQueue($qItem);
    $item_id = $qItem->item_id;
    $action = $qItem->data()->action;

    $bool = $this->checkImageModel($qItem);
    if (false === $bool) {
      return false;
    }

    $qItem->addResult(['apiName' => $this->apiName]);

    // Change - added check on is_error here, because unchanged should not be if error was encountered and block somehow not removed
    if (true === $qItem->block() && false === $qItem->result()->is_error) {

      $qItem->addResult([
        'apiStatus' => RequestManager::STATUS_UNCHANGED,
        'message' => __('Item is waiting (blocked)', 'shortpixel-image-optimiser'),
      ]);
      Log::addWarn('Encountered blocked item, processing success? ', $item_id);
    } else {
      // This used in bulk preview for formatting filename.
      $qItem->addResult(
        ['filename' => $imageModel->getFileName()]
      );

      // Used in WP-CLI
      ResponseController::addData($item_id, 'fileName', $imageModel->getFileName());
    }

    $quotaController = QuotaController::getInstance();

    if (true === $qItem->result()->is_error) {
      Log::addWarn('OptimizeControl - Item has Error', $qItem->result());
      // Check ApiStatus, and see what is what for error
      // https://shortpixel.com/api-docs
      $apistatus = $qItem->result()->apiStatus;

      if ($apistatus == RequestManager::STATUS_ERROR) // File Error - between -100 and -300
      {
        $qItem->addResult(['fileStatus' => ImageModel::FILE_STATUS_ERROR]);
      }
      // Out of Quota (partial / full)
      elseif ($apistatus == RequestManager::STATUS_QUOTA_EXCEEDED) {
        $error_code = AjaxController::NOQUOTA;
        $quotaController->setQuotaExceeded();
      } elseif ($apistatus == RequestManager::STATUS_NO_KEY) {
        $error_code = AjaxController::APIKEY_FAILED;
      } elseif ($apistatus == RequestManager::STATUS_QUEUE_FULL || $apistatus == RequestManager::STATUS_MAINTENANCE) // Full Queue / Maintenance mode
      {
        $error_code = AjaxController::QUEUE_FULL;
      }

      if (isset($error_code)) {
        $qItem->addResult(['error' => $error_code, 'is_error' => true]);
      }

      $response = array(
        'is_error' => true,
        'message' => $qItem->result()->message, // These mostly come from API
      );
      ResponseController::addData($item_id, $response);

      if ($qItem->result()->is_done) {
        $q->itemFailed($qItem, true);
        $this->HandleItemError($qItem);

        ResponseController::addData($qItem->item_id, 'is_done', true);
      }
    }

    // easier to read than a elseif structure. 
    if (false === $qItem->result()->is_error) {

      if ('optimize' === $action || 'convert_api' === $action)
      {
        $this->handleOptimizeAction($qItem);        
      }
      elseif ('remove_background' === $action || 'scale_image' === $action) 
      {
        $this->handleAction($qItem);
      } 
    }

    // Cleaning up the debugger.
    $debugItem = clone $qItem;

    Log::addDebug('Optimizecontrol - QueueItem has a result ', $debugItem->result()->forReturn());

    ResponseController::addData($item_id, [
      'is_error' => $qItem->result()->is_error,
      'is_done' => $qItem->result()->is_done,
      'apiStatus' => $qItem->result()->apiStatus,
      'tries' => $qItem->data()->tries,
    ]);

    if (property_exists($qItem->result(), 'fileStatus')) {
      ResponseController::addData($item_id, 'fileStatus', $qItem->result()->fileStatus);
    }

    // For now here, see how that goes
    $responseMessage = ResponseController::formatQItem($qItem);
    if ($responseMessage !== false && strlen((string) $responseMessage) > 0) {
      $qItem->addResult([
        'message' => $responseMessage,
      ]);
    }

    if ($qItem->result()->is_error) {
      $qItem->addResult([
        'kblink' => UiHelper::getKBSearchLink($qItem->result()->message)
      ]);
    }
  }

  /**
   * Handles a completed optimize or convert_api result for a queue item.
   *
   * When is_done and STATUS_SUCCESS: downloads temp files via handleOptimizedItem(), updates
   * the image model, fires 'shortpixel_image_optimised' (deprecated) and
   * 'shortpixel/image/optimised' hooks on success. When is_done but is_error: fails the queue
   * item. When is_done and still processable (more thumbnails/formats remain): re-enqueues
   * the item automatically for another round-trip. When not is_done (STATUS_UNCHANGED or
   * STATUS_PARTIAL_SUCCESS): processes any partial files and waits; fails with a timeout
   * message once the queue retry_limit is reached.
   *
   * @param QueueItem $qItem The queue item to handle.
   * @return void
   */
  protected function handleOptimizeAction($qItem)
  {
    $imageModel = $qItem->imageModel;
    $item_id = $qItem->item_id;
    $fs = \wpSPIO()->filesystem(); 
    $q = $this->getCurrentQueue($qItem);
    $statsController = StatsController::getInstance();

    if (true === $qItem->result()->is_done) {
      if ($qItem->result()->apiStatus == RequestManager::STATUS_SUCCESS) // Is done and with success
      {

        // Set the metadata decided on APItime.
        if (false === is_null($qItem->data()->compressionType)) {
          $imageModel->setMeta('compressionType', $qItem->data()->compressionType);
        } else {
          Log::addWarn('Compression Type not set on handleSuccess!');
        }

        if (is_array($qItem->result()->files) && count($qItem->result()->files) > 0) {
          $status = $this->handleOptimizedItem($qItem, $imageModel);
          $qItem->addResult(['improvements' => $imageModel->getImprovements()]);

          if (RequestManager::STATUS_SUCCESS == $status) {
            $qItem->addResult([
              'apiStatus' => RequestManager::STATUS_SUCCESS,
              'fileStatus' => ImageModel::FILE_STATUS_SUCCESS
            ]);

            do_action('shortpixel_image_optimised', $item_id); // Deprecated 
            do_action('shortpixel/image/optimised', $imageModel);
          } elseif (RequestManager::STATUS_CONVERTED == $status) {
            $qItem->addResult([
              'apiStatus' => RequestManager::STATUS_CONVERTED,
              'fileStatus' => ImageModel::FILE_STATUS_SUCCESS
            ]);

            $imageModel = $fs->getMediaImage($qItem->item_id);

            if (! is_null($qItem->data()->compressionTypeRequested)) {
              $qItem->setData('compressionType', $qItem->data()->compressionTypeRequested);
            }
            // Keep compressiontype from object, set in queue, imageModelToQueue
            //$imageModel->setMeta('compressionType', $qItem->data()->compressionType);
          } else {

            $qItem->addResult([
              'apiStatus' => RequestManager::STATUS_ERROR,
              'fileStatus' => ImageModel::FILE_STATUS_ERROR,
              'is_error' => true,
            ]);
          }

          $this->addPreview($qItem);

          // Dump Stats, Dump Quota. Refresh
          $statsController->reset();

          $this->deleteTempFiles($qItem);
        }
        // This was not a request process, just handle it and mark it as done.
        elseif ($qItem->result()->apiStatus == RequestManager::STATUS_NOT_API) {
          // Nothing here.
        } else {
          Log::addWarn('Api returns Success, but result has no files', $qItem->result());
          $message = sprintf(__('Image API returned succes, but without images', 'shortpixel-image-optimiser'), $item_id);
          ResponseController::addData($item_id, 'message', $message);
          $qItem->addResult(['is_error' => true, 'apiStatus' => RequestManager::STATUS_FAIL]);
        }
      }  // Is Done / Handle Success

      // This is_error can happen not from api, but from handleOptimized
      if ($qItem->result()->is_error) {
        Log::addDebug('Item failed, has error on done ', $qItem->result());
        $q->itemFailed($qItem, true);
        $this->HandleItemError($qItem);
      } else {

        // *** RESEND TO PROCESS MORE *** 
        // If this keeps giving issues, probably some trigger is needed and move to QueueController instead.
        if ($imageModel->isProcessable() && $qItem->result()->apiStatus !== RequestManager::STATUS_NOT_API) {
          Log::addDebug('Item with ID' . $item_id . ' still has processables (with dump)', $imageModel->getOptimizeUrls());

          $api = $this->api;

          $optimize_args = [];
          if (! is_null($qItem->data()->compressionType)) {
            $optimize_args['compressionType'] = $qItem->data()->compressionType;
          }
          if (! is_null($qItem->data()->smartcrop)) {
            $optimize_args['smartcrop'] = $qItem->data()->smartcrop;
          }

          // It can happen that only webp /avifs are left for this image. This can't influence the API cache, so dump is not needed. Just don't send empty URLs for processing here.
          $api->dumpMediaItem($qItem);

          // Fetch a new qItem, because of all the left-over-data . Left the old one alone for reporting
          $new_qItem = QueueItems::getImageItem($imageModel);

          $this->enQueueItem($new_qItem, $optimize_args); // requeue for further processing.

        } elseif (RequestManager::STATUS_CONVERTED !== $qItem->result()->apiStatus) {
          $this->finishItemProcess($qItem);
        }
      }
    } else { // Not is_done
      if ($qItem->result()->apiStatus == ApiController::STATUS_UNCHANGED || $qItem->result()->apiStatus === Apicontroller::STATUS_PARTIAL_SUCCESS) {
        $qItem->addResult(['fileStatus' => ImageModel::FILE_STATUS_PENDING]);
        $retry_limit = $q->getShortQ()->getOption('retry_limit');

        if ($qItem->result()->apiStatus === ApiController::STATUS_PARTIAL_SUCCESS) {
          if (property_exists($qItem->result(), 'files') && count($qItem->result()->files) > 0) {
            $this->handleOptimizedItem($qItem, $imageModel);
          } else {
            Log::addWarn('Status is partial success, but no files followed. ', $qItem->result());
          }

          // Let frontend follow unchanged / waiting procedure.
          $qItem->addResult(['apiStatus' => ApiController::STATUS_UNCHANGED]);
        }

        if ($retry_limit == $qItem->data()->tries || $retry_limit == ($qItem->data()->tries - 1)) {
          $message = __('Retry Limit reached. Image might be too large, limit too low or network issues.  ', 'shortpixel-image-optimiser');

          ResponseController::addData($item_id, 'message', $message);
          ResponseController::addData($item_id, 'is_error', true);
          ResponseController::addData($item_id, 'is_done', true);

          $qItem->addResult([
            'apiStatus' => ApiController::ERR_TIMEOUT,
            'fileStatus' => ImageModel::FILE_STATUS_ERROR, 
            'message' => $message,
            'is_error' => true,
            'is_done' => true,
          ]);

          $this->HandleItemError($qItem);
        }
      }
    }
  }

  /**
   * Handles a completed remove_background or scale_image API result.
   *
   * On STATUS_SUCCESS and when not a preview-only request: downloads the resulting file
   * from the API URL, side-loads it into WordPress via media_handle_sideload(), and stores
   * the new attachment ID in the queue item result. Preview-only requests skip the download
   * and sideload steps. Returns false if the download fails.
   *
   * @param QueueItem $qItem The queue item holding the action result.
   * @return bool|void False on download failure; void otherwise.
   */
  protected function handleAction($qItem) {

    $item_id = $qItem->item_id; 
    $imageModel = $qItem->imageModel;

    $is_preview = (is_array($qItem->data()->paramlist) && isset($qItem->data()->paramlist['preview_only'])) ? $qItem->data()->paramlist['preview_only'] : false ; 
    $apiStatus = $qItem->result()->apiStatus; 

    // @todo When opening all from gutenberg et al, should send the original page / post id and add it to media item.
    $attached_post_id = 0; 

    if (RequestManager::STATUS_SUCCESS === $apiStatus)
    {
        if (false === $is_preview)
        {
          $paramlist = $qItem->data()->paramlist; 

           // Handle image here / copy etc. 
           $downloadHelper = DownloadHelper::getInstance(); 
           $url = $qItem->result()->optimized; 
           $tmpFile = $downloadHelper->downloadFile($url);

           if (false === $tmpFile)
            {
                ResponseController::addData($item_id, 'message', $downloadHelper->getLastError() ); 
                ResponseController::addData($item_id, 'is_error', true  ); 

                return false; 
            }

           $newPostTitle = $paramlist['newPostTitle'];

           if (isset($paramlist['attached_post_id']))
           {
              $attached_post_id = $paramlist['attached_post_id']; 
           }
           
           $fileArray = []; 

           $fileArray['name'] = $paramlist['newFileName']; 
           $fileArray['tmp_name']= $tmpFile->getFullPath(); 
           $fileArray['type'] = $tmpFile->getMime();  // @todo 
           $fileArray['size'] = $tmpFile->getFileSize(); 

           $new_attach_id = media_handle_sideload($fileArray, $attached_post_id, $newPostTitle); 
           
           $qItem->addResult(['new_attach_id' => $new_attach_id] );

           // Finish the process then.
           $this->finishItemProcess($qItem);
           $tmpFile->delete();
        }
    }

  }

  /**
   * No-op error handler; error state is already recorded on the queue item result.
   *
   * @param QueueItem $qItem The failed queue item.
   * @return void
   */
  protected function HandleItemError(QueueItem $qItem)
  {
    return;
  }

  /**
   * Downloads optimized image, WebP, and AVIF files from the API and applies them to the image model.
   *
   * Iterates the files array from the queue item result. For each entry it downloads the main
   * image (if STATUS_SUCCESS or STATUS_OPTIMIZED_BIGGER when a converter is active), the WebP
   * variant, and the AVIF variant. Download paths are stored on the queue item data so they
   * survive a partial retry. The item is blocked during the download phase. After downloading,
   * control passes to the converter (if applicable) or directly to ImageModel::handleOptimized().
   *
   * @param QueueItem  $qItem      The queue item being processed.
   * @param ImageModel $imageModel The image model to apply the optimized files to.
   * @return int One of ApiController::STATUS_SUCCESS, STATUS_CONVERTED, or STATUS_FAIL.
   */
  protected function handleOptimizedItem(QueueItem $qItem, $imageModel)
  {
    $imageArray = $qItem->result()->files;

    $downloadHelper = DownloadHelper::getInstance();
    $converter = Converter::getConverter($imageModel, true);

    $q = $this->getCurrentQueue($qItem);
    $this->blockItem($qItem);


    $item_id = $qItem->item_id;

    // @todo Here check if these item_files are persistent ( probablY ) and if so add them to data(), not result();
    // @todo This should be a temporary cast. Perhaps best to include this in QueueItem object with extra functions / checks implementable?
    if (! is_null($qItem->data()->files)) {
      $item_files = (array) $qItem->data()->files;
    } else {
      $item_files = [];
    }


    foreach ($imageArray as $imageName => $image) {
      if (!isset($item_files[$imageName])) {
        $item_files[$imageName] = [];
      }

      // @todo Direct call to file_exists, which should be ok, because tmp, but still could be improved.
      if (isset($item_files[$imageName]['image']) && file_exists($item_files[$imageName]['image'])) {
        // All good.
      }
      // If status is success.  When converting (API) allow files that are bigger
      elseif (
        $image['image']['status'] == ApiController::STATUS_SUCCESS ||
        ($image['image']['status'] == ApiController::STATUS_OPTIMIZED_BIGGER && is_object($converter))
      ) {
        $tempFile = $downloadHelper->downloadFile($image['image']['url']);      
        if (is_object($tempFile)) {
          $item_files[$imageName]['image'] = $tempFile->getFullPath();
          $imageArray[$imageName]['image']['file'] = $tempFile->getFullPath();
        }
        else
        {
          ResponseController::addData($item_id, 'message', $downloadHelper->getLastError() ); 
          ResponseController::addData($item_id, 'is_error', true  ); 
           $imageArray[$imageName]['image']['status'] = RequestManager::STATUS_CONNECTION_ERROR;
        }

      }

      if (!isset($item_files[$imageName]['webp']) && $image['webp']['status'] == ApiController::STATUS_SUCCESS) {
        $tempFile = $downloadHelper->downloadFile($image['webp']['url']);
        if (is_object($tempFile)) {
          $item_files[$imageName]['webp'] = $tempFile->getFullPath();
          $imageArray[$imageName]['webp']['file'] = $tempFile->getFullPath();
        }
      } elseif ($image['webp']['status'] == ApiController::STATUS_OPTIMIZED_BIGGER) {
        $item_files[$imageName]['webp'] = ApiController::STATUS_OPTIMIZED_BIGGER;
      } elseif ($image['webp']['status'] == ApiController::STATUS_NOT_COMPATIBLE) {
        $item_files[$imageName]['webp'] = ApiController::STATUS_NOT_COMPATIBLE;
      }
      //STATUS_NOT_COMPATIBLE

      if (!isset($item_files[$imageName]['avif']) && $image['avif']['status'] == ApiController::STATUS_SUCCESS) {
        $tempFile = $downloadHelper->downloadFile($image['avif']['url']);
        if (is_object($tempFile)) {
          $item_files[$imageName]['avif'] = $tempFile->getFullPath();
          $imageArray[$imageName]['avif']['file'] = $tempFile->getFullPath();
        }
      } elseif ($image['avif']['status'] == ApiController::STATUS_OPTIMIZED_BIGGER) {
        $item_files[$imageName]['avif'] = ApiController::STATUS_OPTIMIZED_BIGGER;
      } elseif ($image['avif']['status'] == ApiController::STATUS_NOT_COMPATIBLE) {
        $item_files[$imageName]['avif'] = ApiController::STATUS_NOT_COMPATIBLE;
      }
    }

    $successData['files'] = $imageArray;
    // Bit strange but imageModel currently expects this.
    $successData['data'] = $qItem->result()->data;
    $qItem->setData('files', $item_files);

    $converter = Converter::getConverter($imageModel, true);

    if (is_object($converter) && $converter->isConverterFor('api')) {
      $optimizedResult = $converter->handleConverted($successData);
      if (true === $optimizedResult) {
        ResponseController::addData($item_id, 'message', __('File Converted', 'shortpixel-image-optimiser'));
        $status = ApiController::STATUS_CONVERTED;
      } else {
        ResponseController::addData($item_id, 'message', __('File conversion failed.', 'shortpixel-image-optimiser'));
        $q->itemFailed($qItem, true);
        Log::addError('File conversion failed with data ', $successData);
        $status = ApiController::STATUS_FAIL;
      }
    } else {
      if (is_object($converter)) {
        $successData = $converter->handleConvertedFilter($successData);
      }

      $optimizedResult = $imageModel->handleOptimized($successData);
      if (true === $optimizedResult)
        $status = ApiController::STATUS_SUCCESS;
      else {
        $status = ApiController::STATUS_FAIL;
      }
    }

    $this->unBlockItem($qItem);

    return $status;
  }

  /**
   * Deletes temporary downloaded files after the image model has processed them.
   *
   * Returns false early (skips deletion) when data()->files is NOT null, which is the
   * condition used to indicate a multi-round partial download is still in progress.
   * Otherwise iterates $qItem->files (a public property, not data()->files) and deletes
   * each path from disk, skipping entries that are numeric status codes (e.g.
   * STATUS_OPTIMIZED_BIGGER) rather than real file paths.
   *
   * @param QueueItem $qItem The queue item whose temp files should be cleaned up.
   * @return bool|void Returns false early when persistent files are still in use; void otherwise.
   */
  protected function deleteTempFiles(QueueItem $qItem)
  {
    if (! is_null($qItem->data()->files)) {
      return false;
    }

    $files = $qItem->files;
    $fs = \wpSPIO()->filesystem();

    foreach ($files as $name => $data) {
      foreach ($data as $tmpPath) {
        if (is_numeric($tmpPath)) // Happens when result is bigger status is set.
          continue;

        $tmpFile = $fs->getFile($tmpPath);
        if ($tmpFile->exists())
          $tmpFile->delete();
      }
    }
  }
} // class
