<?php
declare(strict_types=1);
namespace ShortPixel\Model\Image;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}

use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;

/**
 * Metadata container for a single thumbnail (or retina variant) within WordPress media.
 *
 * Stores optimization state, sizes, timestamps, and auxiliary file information for one
 * image size. Used as the base class for ImageMeta (the main-image metadata object).
 *
 * @package ShortPixel\Model\Image
 */
class ImageThumbnailMeta
{
	/** @var int|null Primary key of the record in the shortpixel_postmeta table, or null if not yet saved. */
	public ?int $databaseID = null;
	/** @var int Optimization status code (see ImageModel::FILE_STATUS_* constants). */
  public int $status = 0;
	/** @var int|null Compression type used (0 = lossless, 1 = lossy, 2 = glossy), or null if unknown. */
  public ?int $compressionType = null;
	/** @var int|null File size in bytes after optimization, or null if not yet optimized. */
  public ?int $compressedSize = null;
	/** @var int|null File size in bytes before optimization, or null if not recorded. */
  public $originalSize;
//  public $improvement;

	/** @var bool Whether EXIF data was preserved during the last optimization. */
  public $did_keepExif  = false;

	/** @var bool Whether CMYK color profile was converted to RGB during optimization. */
  public $did_cmyk2rgb = false;

	/** @var int|bool Whether the image was resized during optimization. */
  public $resize;
	/** @var int|null Width in pixels the image was resized to, or null if not resized. */
  public $resizeWidth;
	/** @var int|null Height in pixels the image was resized to, or null if not resized. */
  public $resizeHeight;
	/** @var string|null Human-readable resize type (e.g. 'Cover', 'Contain'), or null. */
	public $resizeType;
	/** @var int|null Original image width in pixels before any resize, or null. */
  public $originalWidth;
	/** @var int|null Original image height in pixels before any resize, or null. */
  public $originalHeight;

  /** @var int|null Unix timestamp when the image was added to the SPIO queue. */
  public $tsAdded;
  /** @var int|null Unix timestamp when the image was last optimized. */
  public $tsOptimized;
  /** @var string|int|null WebP companion file name, FILETYPE_BIGGER constant, or null if absent. */
  public $webp;
  /** @var string|int|null AVIF companion file name, FILETYPE_BIGGER constant, or null if absent. */
  public $avif;

  /** @var string|null File path used for unlisted (extra, non-WordPress-registered) thumbnail images. */
  public $file; // **Only for unlisted images. This defines an unlisted image */

  // Only for customImageModel! Exception to prevent having to create a whole class. Second var here, warrants a subclass.
  /** @var float|null Saved compression improvement percentage, used only by CustomImageModel. */
  public $customImprovement;

  /** @var DateTime Dateformatted value when the metadata was saved last time */
  public $lastSave; 

  /**
   * Constructor.
   *
   * Seeds tsAdded with the current Unix timestamp so records always have a
   * non-null creation time even when subclasses forget to set it.
   */
  public function __construct()
  {
     $this->tsAdded = time(); // default
  }


  /**
   * Populate this object's properties from a plain stdClass object (e.g. loaded from DB).
   *
   * Skips the customImprovement field and only copies properties that exist on this class.
   *
   * @param object $object Source object containing property values to import.
   * @return void
   */
  public function fromClass($object)
  {

     foreach($object as $property => $value)
     {
        if ($property == 'customImprovement')
        {  continue;  }

        if (property_exists($this, $property))
        {
          // The database and stored JSON hold numbers as strings; only the int-typed
          // properties are cast, so untyped ones (file names, webp/avif) keep their value.
          $intProperties = $this->getIntProperties();
          if (isset($intProperties[$property]))
          {
            if (is_numeric($value))
            {
              $value = (int) $value;
            }
            elseif (true === $intProperties[$property]) // nullable: '', false and null mean unknown.
            {
              $value = null;
            }
            else // not nullable (status): keep the default instead of an invalid value.
            {
              continue;
            }
          }
          $this->$property = $value;
        }
     }
  }

  /** @var array<string, array<string, bool>> Per class: int-typed property name => allows null. */
  private static $intPropertyCache = [];

  /**
   * Names of the properties declared as int or ?int, mapped to whether they allow null.
   *
   * @return array<string, bool>
   */
  private function getIntProperties(): array
  {
     $class = static::class;
     if (! isset(self::$intPropertyCache[$class]))
     {
        $properties = [];
        foreach ((new \ReflectionClass($this))->getProperties() as $reflectionProperty)
        {
           $type = $reflectionProperty->getType();
           if ($type instanceof \ReflectionNamedType && 'int' === $type->getName())
           {
              $properties[$reflectionProperty->getName()] = $type->allowsNull();
           }
        }
        self::$intPropertyCache[$class] = $properties;
     }
     return self::$intPropertyCache[$class];
  }


  /**
   * Export this object's properties to a plain stdClass for database storage.
   *
   * Skips the customImprovement field and handles the convertMeta sub-object by
   * serialising it via its own toClass() method.
   *
   * @return \stdClass
   */
  public function toClass()
  {
     $class = new \stdClass;
     $vars = get_object_vars($this);

     foreach($vars as $property => $value) // only used by media library.
     {
       if ($property == 'customImprovement')
       {  continue;  }

			 if ($property == 'convertMeta' && property_exists($this, 'convertMeta') && is_null($this->convertMeta))
			 {
				 	continue;
			 }
			 elseif ($property == 'convertMeta') {
			 		$class->$property = $this->$property->toClass();
					continue;
			 }

       $class->$property = $this->$property;
     }

     return $class;
  }
}
