<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Says when the backup of the site stopped working.
 *
 * The backup runs outside this site. After each good one it writes the time to
 * a file, in seconds since 1970. The site only reads that file.
 */
class BackupCheck {

  use StringTranslationTrait;

  /**
   * The name of the setting in settings.php with the path of the file.
   */
  public const string SETTING = 'farm_waterfowl_backup_file';

  /**
   * How old the last good backup can be. One missed night is over that.
   */
  protected const int HOURS = 36;

  public function __construct(
    protected TimeInterface $time,
  ) {}

  /**
   * Get what is wrong, or NULL if all is well or nothing is set up.
   */
  public function warning(): ?TranslatableMarkup {
    $file = Settings::get(self::SETTING);
    if (!is_string($file) || $file === '') {
      return NULL;
    }
    $last = is_readable($file) ? trim((string) file_get_contents($file, length: 100)) : '';
    if (!ctype_digit($last)) {
      return $this->t('It isn’t known when the last good backup was. Look at the backup on the farm’s computer.');
    }
    return $this->time->getCurrentTime() - (int) $last > self::HOURS * 3600
      ? $this->t('No good backup since @time. Look at the backup on the farm’s computer.', ['@time' => date('D, M j, g:i A', (int) $last)])
      : NULL;
  }

}
