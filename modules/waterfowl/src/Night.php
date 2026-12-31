<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;

/**
 * Knows when it is dark, and whether the birds were shut in.
 *
 * A night goes from noon to noon, so that one tap counts for all of it.
 */
class Night {

  /**
   * Marks the logs of this.
   */
  public const string FORM = 'waterfowl_night';

  /**
   * How long before sunset the button is there already, in seconds.
   */
  protected const int SOON = 2 * 3600;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Get where the farm is, or NULL if it isn't in the settings.
   *
   * @return float[]|null
   *   The latitude and the longitude.
   */
  public function place(): ?array {
    $settings = $this->configFactory->get('farm_waterfowl.settings');
    $place = [$settings->get('latitude'), $settings->get('longitude')];
    return in_array(NULL, $place, TRUE) ? NULL : array_map(floatval(...), $place);
  }

  /**
   * Read this night.
   *
   * @return array|null
   *   NULL without a place. Or an array with the keys:
   *   - soon: Whether it is evening or night.
   *   - dark: Whether the sun is down.
   *   - sunset: When it set or will set.
   *   - log: The log that says that they are shut in, or NULL.
   */
  public function read(): ?array {
    if (!$place = $this->place()) {
      return NULL;
    }
    $now = $this->time->getCurrentTime();
    $noon = $this->noon();
    $sunset = date_sun_info($noon, ...$place)['sunset'];
    $sunrise = date_sun_info((int) strtotime('+1 day', $noon), ...$place)['sunrise'];
    // Near the poles there are days without one.
    if (!is_int($sunset) || !is_int($sunrise)) {
      return NULL;
    }
    return [
      'soon' => $now >= $sunset - self::SOON && $now < $sunrise,
      'dark' => $now >= $sunset && $now < $sunrise,
      'sunset' => $sunset,
      'log' => $this->log($noon),
    ];
  }

  /**
   * Save that the birds are shut in, unless that was done tonight.
   */
  public function shutIn(string $name): void {
    if (!$this->log($this->noon())) {
      Log::create([
        'type' => 'observation',
        'name' => $name,
        'status' => 'done',
        'timestamp' => $this->time->getCurrentTime(),
        'quick' => [self::FORM],
      ])->save();
    }
  }

  /**
   * Get the noon that this night started after.
   */
  protected function noon(): int {
    $now = $this->time->getCurrentTime();
    $noon = (int) strtotime(Holds::day($now) . ' 12:00');
    return $now >= $noon ? $noon : (int) strtotime('-1 day', $noon);
  }

  /**
   * Load the log since a noon.
   */
  protected function log(int $noon): ?LogInterface {
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      // Somebody else can have done it, whoever may see that.
      ->accessCheck(FALSE)
      ->condition('type', 'observation')
      ->condition('status', 'done')
      ->condition('quick', self::FORM)
      ->condition('timestamp', $noon, '>=')
      ->sort('timestamp')
      ->range(0, 1)
      ->execute();
    return $ids ? $storage->load(reset($ids)) : NULL;
  }

}
