<?php
namespace ShortPixel;

use ShortPixel\Controller\Backup\BackupController;
use ShortPixel\Model\Backup\BackupModel;
use ShortPixel\Model\Backup\LocalBackupModel;
use ShortPixel\Model\File\FileModel;
use ShortPixel\Model\Image\ImageModel;
use ShortPixel\Model\Image\MediaLibraryModel;
use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;


if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

/**
 * Media File Renamer plugin compatibility.
 *
 * Media File Renamer (MFR) renames an attachment's files on disk (main
 * file, the unscaled original, every thumbnail) and then rewrites the
 * WordPress metadata. SPIO's own files for that attachment are keyed to
 * the OLD names: the backup copies, the WebP/AVIF companions and the
 * webp/avif filenames stored in SPIO's image meta. This class carries
 * them over to the new names.
 *
 * Hook wiring, all within the same request:
 *   - `mfrh_allow_rename` runs at the start of MFR's rename(), before any
 *     file is touched. A snapshot of getAllFiles() is taken there (files,
 *     WebP, AVIF, keyed by size). No file work is done.
 *   - `mfrh_path_renamed` fires once per renamed file, while WordPress
 *     still holds the old metadata. Without a snapshot yet (MFR's move()
 *     has no earlier hook) the first call takes it.
 *   - `mfrh_media_renamed` fires at the end, after the metadata is saved.
 *     A fresh image model is loaded and paired with the snapshot by key
 *     (main, original, each size, each retina), and renameFiles() moves
 *     everything over.
 *
 * Pairing by key does not depend on the paths MFR passes, so the
 * `-scaled` original is covered as well. The same flow serves MFR's undo
 * and its move-to-another-folder action, since both fire the same hooks.
 *
 * `mfrh_media_renamed` can fire twice for one rename. The snapshot is
 * removed before any work starts, so a second call finds nothing to do;
 * every move also checks the source exists and the target does not.
 *
 * Known limitation, caused by an upstream bug in Media File Renamer: on
 * its move-to-another-folder action the WebP/AVIF of the MAIN file are
 * lost. MFR's move() hands its own WebP/AVIF step the new path relative to
 * the uploads dir, so the two files land below PHP's working directory
 * before onMediaRenamed() runs, and SPIO's meta keeps naming them.
 * Thumbnails are not affected, and MFR's rename() passes the absolute path
 * and works. SPIO does not work around this: once MFR passes the absolute
 * path in move() as well, the two files arrive in the new folder and
 * moveCompanion() finds them in place, with no change needed here.
 *
 * Self-boots at file-load time (no singleton wrapper).
 */
class MediaFileRenamer
{

  /**
   * Snapshots of the pre-rename file family, keyed by attachment ID.
   *
   * @var array<int, array{model: MediaLibraryModel, files: array, webp: array, avif: array}>
   */
  protected $snapshots = [];

  /**
   * Register the MFR hooks. No plugin-active gate — the hooks only fire
   * when MFR is installed and running.
   */
  public function __construct()
  {
      // Late priority: only snapshot when no other filter blocked the rename.
      add_filter('mfrh_allow_rename', array($this, 'onAllowRename'), 999, 2);
      add_action('mfrh_path_renamed', array($this, 'onPathRenamed'), 10, 3);
      add_action('mfrh_media_renamed', array($this, 'onMediaRenamed'), 10, 1);
  }

  /**
   * Take the snapshot before MFR's rename touches any file.
   *
   * MFR's rename() renames the unscaled original of a `-scaled` image
   * first, before the first `mfrh_path_renamed`. A snapshot taken at that
   * hook no longer finds the original on disk, so the model loads as not
   * scaled and the original (its backup, its WebP/AVIF) is missing from the
   * family. `mfrh_allow_rename` runs before any file work, so the snapshot
   * here is complete. It replaces any earlier snapshot for the attachment,
   * because nothing has been renamed yet at this point.
   *
   * @param bool               $allowed Whether MFR may rename; returned unchanged.
   * @param array|\WP_Post|int $media   Media as passed to MFR's rename().
   * @return bool
   */
  public function onAllowRename($allowed, $media = null)
  {
      if (true === (bool) $allowed)
      {
         $id = $this->getPostId($media);
         if (false !== $id)
         {
            unset($this->snapshots[$id]);
            $this->takeSnapshot($id);
         }
      }

      return $allowed;
  }

  /**
   * Take the snapshot on the first rename call when none exists yet.
   *
   * Fallback for MFR's move(), which has no hook before its file work. It
   * moves the main file first and the unscaled original later, so the
   * original is still in place here. WordPress still holds the old
   * metadata at this point. Later calls for the same attachment are
   * ignored until onMediaRenamed() has run.
   *
   * @param array|\WP_Post|int $post    Post from MFR (an ARRAY_A post row).
   * @param string             $oldpath Absolute path before the rename (unused).
   * @param string             $newpath Absolute path after the rename (unused).
   * @return void
   */
  public function onPathRenamed($post, $oldpath = '', $newpath = '')
  {
      $id = $this->getPostId($post);
      if (false === $id || isset($this->snapshots[$id]))
      {
         return;
      }

      $this->takeSnapshot($id);
  }

  /**
   * Store getAllFiles() of the attachment (files, WebP, AVIF, by key) and
   * the model they belong to.
   *
   * @param int $id Attachment ID.
   * @return void
   */
  protected function takeSnapshot($id)
  {
      // Uncached: a model cached earlier in the request may be out of date.
      $mediaItem = \wpSPIO()->filesystem()->getMediaImage($id, false);
      if (false === $mediaItem)
      {
         return;
      }

      $allFiles = $mediaItem->getAllFiles();

      $this->snapshots[$id] = [
          'model' => $mediaItem,
          'files' => $allFiles['files'],
          'webp' => $allFiles['webp'],
          'avif' => $allFiles['avif'],
      ];
  }

  /**
   * Carry SPIO's files over once MFR has finished the rename.
   *
   * The snapshot is removed before any work, which makes a second call
   * for the same rename a no-op.
   *
   * @param array|\WP_Post|int $post Post from MFR (an ARRAY_A post row).
   * @return void
   */
  public function onMediaRenamed($post)
  {
      $id = $this->getPostId($post);
      if (false === $id || false === isset($this->snapshots[$id]))
      {
         return;
      }

      $snapshot = $this->snapshots[$id];
      unset($this->snapshots[$id]);

      // Uncached: the cached model still carries the old paths.
      $mediaItem = \wpSPIO()->filesystem()->getMediaImage($id, false);
      if (false === $mediaItem)
      {
         Log::addWarn('Media File Renamer: could not load renamed item ' . $id);
         return;
      }

      $this->renameFiles($snapshot, $mediaItem);
  }

  /**
   * Move SPIO's files from the old family to the new one, pairing by key.
   *
   * For each key present in both the snapshot and the new model:
   *   - the backup file is moved when that file has its own backup (in
   *     single-file backup mode thumbnails have none and are skipped);
   *   - the WebP/AVIF companions that still carry the old name are moved
   *     to the new name, next to the new file;
   *   - the new webp/avif filename is written to SPIO's meta.
   * The meta is saved once at the end, and only when it changed.
   *
   * @param array             $snapshot  Snapshot from onPathRenamed(): model, files, webp, avif.
   * @param MediaLibraryModel $mediaItem Fresh model holding the new names.
   * @return void
   */
  public function renameFiles(array $snapshot, MediaLibraryModel $mediaItem)
  {
      $newFiles = $mediaItem->getAllFiles()['files'];

      // Separate backup models for the old and the new family. The model
      // BackupController caches per ID keeps its backup directory and file
      // list, so it can't serve both sides of a rename.
      $backupController = BackupController::getBackupController();
      $oldBackupModel = new LocalBackupModel($backupController, $snapshot['model']);
      $newBackupModel = new LocalBackupModel($backupController, $mediaItem);

      $metaChanged = false;

      foreach ($snapshot['files'] as $key => $oldFile)
      {
         if (false === isset($newFiles[$key]) || false === is_object($oldFile))
         {
            Log::addDebug('Media File Renamer: no renamed counterpart for ' . $key);
            continue;
         }

         $newFile = $newFiles[$key];

         $this->moveBackup($oldBackupModel, $newBackupModel, $oldFile, $newFile);

         $companionKey = $this->getCompanionKey($key);
         foreach (['webp', 'avif'] as $type)
         {
            if (false === isset($snapshot[$type][$companionKey]))
            {
               continue;
            }

            if (true === $this->moveCompanion($type, $snapshot[$type][$companionKey], $oldFile, $newFile))
            {
               $metaChanged = true;
            }
         }
      }

      if (true === $metaChanged)
      {
         $mediaItem->saveMeta();
      }
  }

  /**
   * Move one backup file to the name and directory of the renamed file.
   *
   * The target name comes from BackupModel::getBackupFileName() on the new
   * family, so converted items keep the same naming SPIO uses elsewhere.
   *
   * @param BackupModel $oldBackupModel Backup model bound to the snapshot.
   * @param BackupModel $newBackupModel Backup model bound to the renamed item.
   * @param ImageModel  $oldFile        File from the snapshot.
   * @param ImageModel  $newFile        Same key in the renamed item.
   * @return bool True when a backup file was moved.
   */
  protected function moveBackup(BackupModel $oldBackupModel, BackupModel $newBackupModel, ImageModel $oldFile, ImageModel $newFile) : bool
  {
      $fs = \wpSPIO()->filesystem();

      // getBackupFile() returns false when the file has no backup of its own.
      $backupFile = $oldBackupModel->getBackupFile($oldFile);
      if (false === is_object($backupFile) || false === $backupFile->exists(true))
      {
         return false;
      }

      $backupDirectory = $fs->getBackupDirectory($newFile, true);
      if (false === $backupDirectory)
      {
         Log::addWarn('Media File Renamer: no backup directory for ' . $newFile->getFullPath());
         return false;
      }

      $target = $fs->getFile($backupDirectory->getPath() . $newBackupModel->getBackupFileName($newFile));

      return $this->moveFile($backupFile, $target);
  }

  /**
   * Move a WebP/AVIF companion to the new name and record it in the meta.
   *
   * Only companions that still carry the old name are handled — either
   * `<old base>.webp` or the double extension `<old name>.webp`; the new
   * name keeps the same form. When the target already exists (MFR moved
   * it, or another size shares the file) only the meta is updated.
   *
   * @param string     $type      'webp' or 'avif'.
   * @param mixed      $companion Companion FileModel from the snapshot (true in trusted mode).
   * @param ImageModel $oldFile   File from the snapshot.
   * @param ImageModel $newFile   Same key in the renamed item; receives the meta.
   * @return bool True when the meta of $newFile was set.
   */
  protected function moveCompanion($type, $companion, ImageModel $oldFile, ImageModel $newFile) : bool
  {
      // In trusted mode getImageType() returns true instead of a file.
      if (false === is_object($companion))
      {
         return false;
      }

      $fs = \wpSPIO()->filesystem();
      $companionName = $companion->getFileName();

      if ($companionName === $oldFile->getFileName() . '.' . $type)
      {
         $newName = $newFile->getFileName() . '.' . $type;
      }
      elseif ($companionName === $oldFile->getFileBase() . '.' . $type)
      {
         $newName = $newFile->getFileBase() . '.' . $type;
      }
      else
      {
         Log::addDebug('Media File Renamer: ' . $type . ' does not carry the old name, skipping ' . $companionName);
         return false;
      }

      $source = $fs->getFile($companion->getFullPath());
      $target = $fs->getFile($newFile->getFileDir()->getPath() . $newName);

      if ($source->getFullPath() !== $target->getFullPath() && false === $target->exists(true))
      {
         if (false === $this->moveFile($source, $target))
         {
            return false;
         }
      }

      if (false === $target->exists(true))
      {
         return false;
      }

      $newFile->setMeta($type, $newName);
      return true;
  }

  /**
   * Move a file through FileModel, without overwriting.
   *
   * @param FileModel $source File to move.
   * @param FileModel $target Destination.
   * @return bool True when the file was moved.
   */
  protected function moveFile(FileModel $source, FileModel $target) : bool
  {
      if ($source->getFullPath() === $target->getFullPath())
      {
         return false;
      }

      if (true === $source->is_virtual() || false === $source->exists(true))
      {
         return false;
      }

      if (true === $target->exists(true))
      {
         Log::addWarn('Media File Renamer: target already exists, not moving ' . $source->getFullPath(), $target->getFullPath());
         return false;
      }

      $result = $source->move($target);
      if (false === $result)
      {
         Log::addWarn('Media File Renamer: could not move ' . $source->getFullPath() . ' to ' . $target->getFullPath());
      }

      return (bool) $result;
  }

  /**
   * Map a getAllFiles() 'files' key to its key in the 'webp' / 'avif' lists.
   *
   * Retinas are keyed `retina_<size>` in the file list but `retina-<size>`
   * in the companion lists; every other key is the same in both.
   *
   * @param string|int $key Key from getAllFiles()['files'].
   * @return string|int
   */
  protected function getCompanionKey($key)
  {
      if (is_string($key) && 0 === strpos($key, 'retina_'))
      {
         return 'retina-' . substr($key, strlen('retina_'));
      }

      return $key;
  }

  /**
   * Extract the attachment ID from the post MFR passes along.
   *
   * @param array|\WP_Post|int $post Post row, post object or ID.
   * @return int|false
   */
  protected function getPostId($post)
  {
      if (is_array($post) && isset($post['ID']))
      {
         $id = $post['ID'];
      }
      elseif (is_object($post) && isset($post->ID))
      {
         $id = $post->ID;
      }
      else
      {
         $id = $post;
      }

      return (is_numeric($id) && intval($id) > 0) ? intval($id) : false;
  }

} // class

new MediaFileRenamer();
