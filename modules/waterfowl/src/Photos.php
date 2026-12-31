<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\file\Plugin\Field\FieldType\FileItem;

/**
 * Checks the photos that phones send, and keeps them with a record.
 *
 * A phone makes a photo small and sends it as text, inside the entry that it
 * belongs to. So it is saved together with that entry, or not at all.
 */
class Photos {

  use StringTranslationTrait;

  /**
   * How a photo starts when it is sent.
   */
  protected const string START = 'data:image/jpeg;base64,';

  /**
   * The largest photo in bytes. Phones make it 200,000 or less.
   */
  public const int MAX_BYTES = 1000000;

  /**
   * The longest side in pixels. Phones make it 1280 or less.
   */
  public const int MAX_SIDE = 2048;

  public function __construct(
    protected FileRepositoryInterface $files,
    protected FileSystemInterface $fileSystem,
  ) {}

  /**
   * Read a photo.
   *
   * It is drawn again from its pixels. So nothing else that is in the file is
   * kept, such as where it was taken.
   *
   * @return string|null
   *   The JPEG file, or NULL if there is no photo.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function read(mixed $sent): ?string {
    if ($sent === NULL || $sent === '') {
      return NULL;
    }
    $limit = strlen(self::START) + 4 * (int) ceil(self::MAX_BYTES / 3);
    $data = is_string($sent) && strlen($sent) <= $limit && str_starts_with($sent, self::START) ? base64_decode(substr($sent, strlen(self::START)), TRUE) : FALSE;
    // This reads only the start, so that a huge picture is never unpacked.
    $size = $data ? @getimagesizefromstring($data) : FALSE;
    $image = $size && $size[2] === IMAGETYPE_JPEG && max($size[0], $size[1]) <= self::MAX_SIDE ? @imagecreatefromstring($data) : FALSE;
    if (!$image) {
      $message = $this->t('The photo could not be read. Remove it, or take it again.');
      throw new InvalidRoundException((string) $message);
    }
    ob_start();
    imagejpeg($image, NULL, 85);
    return (string) ob_get_clean();
  }

  /**
   * Add a photo to a log or an asset, after the ones that it has.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The log or asset, which this doesn't save.
   * @param string $jpeg
   *   What read() returned.
   */
  public function add(FieldableEntityInterface $entity, string $jpeg): void {
    $item = $entity->get('image')->appendItem();
    assert($item instanceof FileItem);
    $folder = $item->getUploadLocation();
    $this->fileSystem->prepareDirectory($folder, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $item->setValue(['target_id' => $this->files->writeData($jpeg, $folder . '/photo-' . date('Ymd-His') . '.jpg')->id()]);
  }

  /**
   * Get the newest photo of a log or an asset.
   */
  public function newest(FieldableEntityInterface $entity): ?FileInterface {
    $photos = $entity->get('image')->referencedEntities();
    return end($photos) ?: NULL;
  }

}
