<?php
declare(strict_types=1);
namespace ShortPixel\Model\File;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;

use ShortPixel\Helper\UtilHelper as UtilHelper;
use ShortPixel\Model\Image\CustomImageModel;
use ShortPixel\Model\Image\ImageModel;

/* Model for Directories
*
* For all low-level operations on directories
* Private model of FileSystemController. Please get your directories via there.
*
*/

class DirectoryModel extends \ShortPixel\Model
{
  // Directory info
  protected $path;
  protected $name;

  // Directory status
  protected $exists = null;
  protected $is_writable = null;
  protected $is_readable = null;
  protected $is_virtual = null;

  protected $fields = array();

  protected $new_directory_permission = 0755;

	public static $TRUSTED_MODE = false;


  /** Creates a directory model object. DirectoryModel directories don't need to exist on FileSystem
  *
  * When a filepath is given, it  will remove the file part.
  * @param $path String The Path
  */
  public function __construct($path)
  {
      $fs = \wpSPIO()->filesystem();

      // Test if path actually has someting, otherwise just bail.
      $path = (string) $path; // false (failed realpath) and null both mean 'no path'.
      if (strlen(trim($path)) == 0)
      {
        $this->path = ''; // prevent various PHP string-function errors
         return false;
      }

      if ($fs->pathIsUrl($path))
      {
        $pathinfo = pathinfo($path);
        if (isset($pathinfo['extension'])) // check if this is a file, remove the file information.
        {
          $path = $pathinfo['dirname'];
        }

        $this->is_virtual = true;
        $this->is_readable = true; // assume
        $this->exists = true;
      }
      else 
      { 
        
      }

			// When in trusted mode prevent filesystem checks as much as possible.
			if (true === self::$TRUSTED_MODE)
			{
					$this->exists = true;
					$this->is_writable = true;
					$this->is_readable = true;
			}

			// On virtual situation this would remove the slashes on :// , causing issues with offload et al.
			if (true !== $this->is_virtual)
			 	$path = UtilHelper::spNormalizePath($path);

      if (! $this->is_virtual() && ! is_dir($path) ) // path is wrong, *or* simply doesn't exist.
      {
        /* Test for file input.
        * If pathinfo is fed a fullpath, it rips of last entry without setting extension, don't further trust.
        * If it's a file extension is set, then trust.
        */
        $pathinfo = pathinfo($path);


        if (isset($pathinfo['extension']))
        {
          $path = $pathinfo['dirname'];
        }
        elseif (is_file($path))
          $path = dirname($path);
      }

      if (! $this->is_virtual() && ! is_dir($path))
      {
        /* Check if realpath improves things. We support non-existing paths, which realpath fails on, so only apply on result.
        Moved realpath to check after main pathinfo is set. Reason is that symlinked directories which don't include the WordPress upload dir will start to fail in file_model on processpath ( doesn't see it as a wp path, starts to try relative path). Not sure if realpath should be used anyhow in this model /BS
        */
        $testpath = realpath($path);
        if ($testpath)
          $path = $testpath;
      }

      $this->path = trailingslashit($path);

      // Basename doesn't work properly on non-latin ( cyrillic, greek etc )  directory names, returning the parent path instead.
      $dir = new \SplFileInfo($path);
      //basename($this->path);
      $this->name = $dir->getFileName();

  }

  /**
   * Returns the directory's path (with trailing slash) as a string.
   *
   * @return string
   */
  public function __toString()
  {
    return (string) $this->path;
  }

  /** Returns path *with* trailing slash
  *
  * @return String Path with trailing slash
  */
  public function getPath()
  {
    return $this->path;
  }

  /**
   * Returns the directory's last-modification time as a Unix timestamp.
   *
   * @return int|false filemtime() result — false when the directory cannot
   *                   be stat'd.
   */
  public function getModified()
  {
    return filemtime($this->path ?? '');
  }

  /**
  * Get basename of the directory. Without path
  */
  public function getName()
  {
    return $this->name;
  }

  /**
   * Reports whether the directory exists on disk.
   *
   * Lazily caches the result — subsequent calls skip the filesystem hit
   * until a state-changing operation clears the cache.
   *
   * @return bool
   */
  public function exists()
  {
		if (is_null($this->exists))
		{
			$this->exists = file_exists($this->path) && is_dir($this->path);
		}
    return $this->exists;
  }

  /**
   * Reports whether the directory is currently writable.
   *
   * @return bool
   */
  public function is_writable()
  {
		if (is_null($this->is_writable))
		{
    	$this->is_writable = is_writable($this->path);
		}
    return $this->is_writable;
  }


  /**
   * Reports whether the directory is currently readable.
   *
   * @return bool
   */
  public function is_readable()
  {
		if (is_null($this->is_readable))
		{
     $this->is_readable = is_readable($this->path);
	  }

    return $this->is_readable;
  }

  /**
   * Reports whether the directory is virtual — i.e. constructed from a URL
   * rather than an existing local path. Set by the constructor.
   *
   * @return bool|null
   */
  public function is_virtual()
  {
      return $this->is_virtual;
  }
  /** Try to obtain the path, minus the installation directory.
  * @return Mixed False if this didn't work, Path as string without basedir if it did. With trailing slash, without starting slash.
  */
  public function getRelativePath()
  {
		// not used anywhere in directory.
    // $upload_dir = wp_upload_dir(null, false);

    if (false === function_exists('get_home_path'))
    {
      require_once ABSPATH . 'wp-admin/includes/file.php';
    }

     $install_dir = \get_home_path();
     if($install_dir == '/') {
       $install_dir = \wpSPIO()->filesystem()->getWPAbsPath();
     }

     $install_dir = trailingslashit($install_dir);

     $path = $this->getPath();
     // try to build relativePath without first slash.
     $relativePath = str_replace($install_dir, '', $path);

     if (is_dir( $install_dir . $relativePath) === false)
     {
        $test_path = $this->reverseConstructPath($path, $install_dir);
        if ($test_path !== false)
        {
            $relativePath = $test_path;
        }
        else {
           if($test_path = $this->constructUsualDirectories($path))
           {
             $relativePath = $test_path;
           }

        }
     }

     // If relativePath has less amount of characters, changes are this worked.
     if (strlen($path) > strlen($relativePath))
     {
       return ltrim(trailingslashit($relativePath), '/');
     }
     return false;
  }


  /**
   * Walks $path from the innermost segment outward, looking for the deepest
   * suffix that resolves as a real directory under $install_path.
   *
   * Used as a fallback strategy by getRelativePath() when direct string
   * subtraction of the install path leaves an unresolvable result.
   *
   * @param string $path         Absolute path to reduce.
   * @param string $install_path Absolute WordPress install root.
   * @return string|false Deepest matching suffix, or false when no suffix resolves.
   */
  private function reverseConstructPath($path, $install_path)
  {
    // Array value to reset index
    $pathar = array_values(array_filter(explode('/', $path)));
    $parts = array();

    if (is_array($pathar))
    {
      // Reverse loop the structure until solid ground is found.
      for ($i = (count($pathar)); $i > 0; $i--)
      {
        $parts[]  = $pathar[$i - 1];
        $testpath = implode('/', array_reverse($parts));
        // if the whole thing exists
        if (is_dir($install_path . $testpath) === true)
        {
          return $testpath;
        }
      }
    }
    return false;

  }


  /* Last Resort function to just reduce path to various known WorPress paths. */
  private function constructUsualDirectories($path)
  {
    $pathar = array_values(array_filter(explode('/', $path))); // array value to reset index
    $testpath = false;
    if ( ($key = array_search('wp-content', $pathar)) !== false)
    {
        $testpath = implode('/', array_slice($pathar, $key));
    }
    elseif ( ($key = array_search('uploads', $pathar)) !== false)
    {
        $testpath = implode('/', array_slice($pathar, $key));
    }

    return $testpath;
  }

  /** Checks the directory into working order
  * Tries to create directory if it doesn't exist
  * Tries to fix file permission if writable is needed
  * @param $check_writable Boolean Directory should be writable
  */
  public function check($check_writable = false)
  {
		 $permission = $this->getPermissionRecursive();

  	 if ($permission === false) // if something wrong, return to default.
		 {
		 		$permission = $this->new_directory_permission;
		 }

     if (! $this->exists())
     {

        Log::addInfo('Directory does not exists. Try to create recursive ' . $this->path . ' with '  . $permission);

        try {
          $result = @mkdir($this->path, $permission , true);
        }
        catch (\Exception $e)
        {
          $result = false; 
          Log::addWarning('Mkdir failed on ' . $this->path, $e);
        }
       
        if (true === $result)
        {
          chmod ($this->path, $permission );
        }
				

        if (! $result)
        {
          $error = error_get_last();
          Log::addWarn('MkDir failed: ' . $error['message'], array($error));
        }
				// reset.
				$this->exists = null;
				$this->is_readable = null;
				$this->is_writable = null;

     }
     if ($this->exists() && $check_writable && ! $this->is_writable())
     {
       chmod($this->path, $permission);
			 if (! $this->is_writable()) // perhaps parent permission is no good.
			 {
			 		chmod($this->path, $this->new_directory_permission);
			 }
     }

     if (! $this->exists())
     {
       Log::addInfo('Directory does not exist :' . $this->path);
       return false;
     }
    if ($check_writable && !$this->is_writable())
    {
        Log::addInfo('Directory not writable :' . $this->path);
        return false;
    }
    return true;
  }

	/**
	 * Walks up the directory tree until it finds an existing ancestor and
	 * returns that ancestor's permission bits.
	 *
	 * Used when check() needs a permission value for mkdir() but the target
	 * directory does not yet exist (so its own fileperms() call would fail).
	 *
	 * @return int|false Permission bits from the closest existing ancestor,
	 *                   or false when no ancestor could be read.
	 */
	public function getPermissionRecursive()
	{
		  $parent = $this->getParent();
      if (false === $parent)
      {
          return false; 
      }
		  elseif (! $parent->exists())
			{
				 return $parent->getPermissionRecursive();
			}
			else
			{
				 return $parent->getPermissions();
			}

	}

  /* Get files from directory
  * @returns Array|boolean Returns false if something wrong w/ directory, otherwise a files array of FileModel Object.
  */
  public function getFiles($args = array())
  {

    $defaults = [
        'date_newer' => null,
        'date_older' => null, 
        'date_created_older' => null, 
        'exclude_files' => null,
				'include_files' => null,
    ];
    $args = wp_parse_args($args, $defaults);

    // if all filters are set to null, so point in checking those.
    $has_filters = (count(array_filter($args)) > 0) ? true : false;

    if ( ! $this->exists() || ! $this->is_readable() )
      return false;

    $fileArray = [];

    $entries = scandir($this->path, SCANDIR_SORT_NONE);

    if (false !== $entries) {
        // The names in this directory as keys, so the filter can look up companion files without checking the disk.
        $names = (true === $has_filters) ? array_flip($entries) : [];

        foreach ($entries as $entry) {
            if ( ($entry != "." && $entry != "..") && ! is_dir($this->path . $entry) ) {

								$fileObj = new FileModel($this->path . $entry);
								if ($has_filters)
								{
									 if ($this->fileFilter($fileObj, $args, $names) === false)
									 {
									 	$fileObj = null;
								 	 }
								}

								if (! is_null($fileObj))
                	$fileArray[] = $fileObj;
            }
        }
    }

/*
    if ($has_filters)
    {
      $fileArray = array_filter($fileArray, function ($file) use ($args) {
           return $this->fileFilter($file, $args);
       } );
    } */
    return $fileArray;
  }

  /**
   * Decides whether a file should be included in the result of getFiles()
   * given the supplied filter arguments.
   *
   * Supports include/exclude substring matches on the raw path, mtime-based
   * "newer than" / "older than" gates, a ctime-based older gate, and a
   * dedicated dedup step for .webp/.avif files (they are dropped when a
   * companion processable extension of the same basename exists).
   *
   * @param FileModel $file The candidate file.
   * @param array     $args Filter args (see getFiles() defaults).
   * @param array     $names File names present in the directory, as array keys. Without them no companion is found.
   * @return bool True to keep the file in the result set, false to drop it.
   */
  private function fileFilter(FileModel $file, $args, $names = []): bool
  {
     $filter = true;

		 if (! is_null($args['include_files']))
		 {
			  foreach($args['include_files'] as $inc)
				{
						// If any in included is true, filter is good for us.
					 $filter = false;
           if (strpos( strtolower($file->getRawFullPath()), strtolower($inc) ) !== false)
					 {
             $filter = true;
						 break;
					 }
				}
		 }
     if (! is_null($args['date_newer']))
     {
       $modified = $file->getModified();
       if (false === $modified || $modified < $args['date_newer'] )
          $filter = false;
     }
     if (! is_null($args['date_older']))
     {
      $modified = $file->getModified();
      if (false === $modified || $modified > $args['date_older'] )
         $filter = false;
     }
     if (! is_null($args['date_created_older']))
     {
      $created = $file->getCreated();
      if ($created === false || $created > $args['date_created_older'] )
         $filter = false;
     }

     if (! is_null($args['exclude_files']))
     {
        foreach($args['exclude_files'] as $ex)
        {
           if (strpos( strtolower($file->getRawFullPath()), strtolower($ex) ) !== false)
             $filter = false;
        }
     }

     // Filter Avif / Webp files if there is a filebase exists ( i.e. there is a jgp / png file present )
    if ($filter === true && ('webp' === $file->getExtension() || 'avif' === $file->getExtension()))
    {
      foreach (ImageModel::PROCESSABLE_EXTENSIONS as $extension)
      {
        if ($extension !== $file->getExtension() && isset($names[$file->getFileBase() . '.' . $extension]))
        {
           $filter = false;
           break;
        }
      }
    }

     return $filter;
  }

  /** Get subdirectories from directory
  * * @returns Array|boolean Returns false if something wrong w/ directory, otherwise a files array of DirectoryModel Object.
  */
  public function getSubDirectories()
  {

    if (! $this->exists() || ! $this->is_readable())
    {
      return false;
    }

    $dirIt = new \DirectoryIterator($this->path);
    $dirArray = array();
    foreach ($dirIt as $fileInfo)
    { // IsDot must go first here, or there is possiblity to run into openbasedir restrictions.

       if (! $fileInfo->isDot() && $fileInfo->isDir() && $fileInfo->isReadable())
       {

				 if ('ShortPixel\Model\File\DirectoryOtherMediaModel' == get_called_class())
				 {
				 	$dir = new DirectoryOtherMediaModel($fileInfo->getRealPath());
				 }
				 else
				 {
         	$dir = new DirectoryModel($fileInfo->getRealPath());
				 }

         if ($dir->exists())
         {
            $dirArray[] = $dir;
         }
       }

    }
    return $dirArray;
  }

  /** Check if this dir is a subfolder
  *
  * The paths are first compared as given, so a folder reached through a
  * symlink inside the parent still counts as below it. When that fails, the
  * resolved paths are compared, so that a symlink above or at the parent
  * (an uploads folder linked to a shared folder) does not hide that the
  * folders are nested on disk.
  *
  * @param DirectoryModel The directoryObject that is tested as the parent */
  public function isSubFolderOf(DirectoryModel $dir)
  {
    // the same path, is not a subdir of.
    if ($this->getPath() === $dir->getPath())
      return false;

    // the main path must be followed from the beginning to be a subfolder.
    if (strpos($this->getPath(), $dir->getPath() ) === 0)
    {
      return true;
    }

    return $this->isResolvedSubFolderOf($dir);
  }

  /**
   * Checks if this dir lies below the given dir on disk: both paths are
   * compared with every symlink resolved. Use this, not isSubFolderOf(),
   * where the answer must follow the real location, as when deleting.
   *
   * @param DirectoryModel $dir The directory that is tested as the parent.
   * @return bool
   */
  private function isResolvedSubFolderOf(DirectoryModel $dir)
  {
    $self = $this->getResolvedPath();
    $base = $dir->getResolvedPath();

    if ('' === $self || '' === $base || $self === $base)
      return false;

    return (strpos($self, $base) === 0);
  }

  /**
   * Returns the path with every symlink resolved, with trailing slash.
   *
   * A path that does not exist (yet) is resolved up to its deepest existing
   * folder, and the rest is appended. Virtual (URL), stream-wrapper and
   * relative paths are returned as they are: resolving them would walk to
   * the PHP working directory.
   *
   * @return string
   */
  private function getResolvedPath()
  {
    $path = $this->getPath();
    if ('' === $path || $this->is_virtual() || false !== strpos($path, '://') || ! path_is_absolute($path))
      return $path;

    $path = untrailingslashit($path);
    $tail = '';
    while (false === ($real = realpath($path)))
    {
      $pos = strrpos($path, '/');
      $parent = (false === $pos) ? '' : substr($path, 0, $pos);
      // Nothing on this path exists down to the root (or a drive root): keep it as it is.
      if ('' === $parent || ':' === substr($parent, -1))
        return $this->getPath();

      // strrpos, not basename(): basename fails on non-latin folder names.
      $tail = substr($path, $pos) . $tail;
      $path = $parent;
    }

    return trailingslashit(UtilHelper::spNormalizePath($real . $tail));
  }

  /**
   * Returns the recursive size of the directory in bytes.
   *
   * Walks every file in this directory and each subdirectory via
   * getSubDirectories(). Slow on large trees — the "use sparingly" note is
   * intentional.
   *
   * @return int Total size in bytes.
   */
  public function getFolderSize()
  {
      //  \wpSPIO()->filesystem()->getFilesRecursive($this)
        $size = 0;
        $files = $this->getFiles();

        // GetFiles can return Boolean false on missing directory.
        if (! is_array($files))
        {
           return $size;
        }

        foreach($files as $fileObj)
        {
            $size += $fileObj->getFileSize();
        }
        unset($files); //attempt at performance.

        $subdirs = $this->getSubDirectories();

        foreach($subdirs as $subdir)
        {
             $size += $subdir->getFolderSize();
        }

        return $size;
  }

  /**
   * Returns the parent directory of this path.
   *
   * The filesystem root and an empty path have no parent: dirname() returns
   * the path itself for them, and the method answers false. Callers that walk
   * up the tree (getPermissionRecursive()) rely on that to stop.
   *
   * @return DirectoryModel|false The parent directory, or false when there is none.
   */
  public function getParent()
  {
      $path = $this->getPath();
      $parentPath = dirname($path);


      // At the end of the destination.
      if ($path === $parentPath)
      {
         return false; 
      }

      $parentDir = new DirectoryModel($parentPath);

      return $parentDir;
  }

	/**
	 * Returns the directory's raw permission bits from fileperms().
	 *
	 * Unlike FileModel::getPermissions() this does not mask with 0777 —
	 * callers that want just the mode bits should mask themselves.
	 *
	 * @return int|false Raw fileperms() value, or false when the directory
	 *                   does not exist or cannot be read.
	 */
	public function getPermissions()
	{
			if (! $this->exists())
			{
				 Log::addWarning('Directory not existing (fileperms): '. $this->getPath() );
				 return false;
			}
		  $perms = fileperms($this->getPath());

			if ($perms !== false)
			{
				return $perms;
			}
			else
				return false;

	}

  /**
   * Removes the (empty) directory via PHP's rmdir().
   *
   * Non-empty directories will fail — use recursiveDelete() when the
   * contents also need to be removed.
   *
   * @return bool
   */
  public function delete()
  {
     return rmdir($this->getPath());
  }

  /**
   * Removes the directory with everything in it. Use with care; this is
   * mostly used to clear the backups.
   *
   * Only a directory below the WordPress uploads folder is removed. A symlink
   * in the tree is removed as a link and never followed:
   * getSubDirectories() resolves a linked folder to its target, which can lie
   * anywhere, the originals in the uploads folder included. A subfolder is
   * only entered when its resolved path is below this directory, and the
   * directory itself is only removed once it is empty, so a refused part of
   * the tree is left in place without a PHP warning.
   *
   * Both guards compare resolved paths (isResolvedSubFolderOf()), so that a
   * symlinked uploads folder works, and a directory that is itself reached
   * through a link pointing out of uploads is refused before anything in it
   * is removed.
   *
   * @return bool True when the directory is gone.
   */
  public function recursiveDelete()
  {
       if (! $this->exists() || ! $this->is_writable())
         return false;

       // This is a security measure to prevent unintended wipes.
       $wpdir = \wpSPIO()->filesystem()->getWPUploadBase();
       if (! $this->isResolvedSubFolderOf($wpdir))
        return false;

       $this->removeLinks();

       $files = $this->getFiles();
       $subdirs = $this->getSubDirectories();

       if (is_array($files))
       {
         foreach($files as $file)
          $file->delete();
       }

       if (is_array($subdirs))
       {
         foreach($subdirs as $subdir)
         {
            if (! $subdir->isResolvedSubFolderOf($this))
            {
               Log::addWarn('Recursive delete: not entering a folder outside ' . $this->getPath(), $subdir->getPath());
               continue;
            }
            $subdir->recursiveDelete();
         }
       }

       if (! $this->isEmpty())
       {
          Log::addWarn('Recursive delete: directory is not empty, not removed', $this->getPath());
          return false;
       }

       return $this->delete();
  }

  /**
   * Reports whether the directory holds no entries at all (files, folders
   * or links). An unreadable directory is not reported empty.
   *
   * @return bool
   */
  public function isEmpty()
  {
      $entries = is_dir($this->getPath()) ? scandir($this->getPath()) : false;
      if (false === $entries)
      {
        return false;
      }

      return (count(array_diff($entries, ['.', '..'])) === 0);
  }

  /**
   * Removes the symlinks directly in this directory, as links: their
   * targets are not touched.
   *
   * @return void
   */
  private function removeLinks()
  {
      if (! $this->is_readable())
      {
        return;
      }

      foreach (new \DirectoryIterator($this->getPath()) as $entry)
      {
         // isDot must go first, see getSubDirectories().
         if ($entry->isDot() || ! $entry->isLink())
         {
           continue;
         }

         $link = $entry->getPathname();
         // Windows removes a link to a folder with rmdir(), everything else with unlink().
         $removed = ('Windows' === PHP_OS_FAMILY && is_dir($link)) ? rmdir($link) : unlink($link);
         if (! $removed)
         {
           Log::addWarn('Recursive delete: could not remove link', $link);
         }
      }
  }

}
