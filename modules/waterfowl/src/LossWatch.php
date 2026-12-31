<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Says when more birds died than usual, which can be the start of a disease.
 */
class LossWatch {

  use StringTranslationTrait;

  /**
   * Compare these last days with the ones before them.
   */
  protected const int DAYS = 7;
  protected const int BEFORE = 90;

  /**
   * How many days before are enough to say what is usual.
   */
  protected const int ENOUGH = 28;

  /**
   * Where to report sick or dead birds in the United States (USDA APHIS).
   */
  protected const string PHONE = '1-866-536-7593';

  public function __construct(
    protected FlockReports $reports,
    protected TimeInterface $time,
  ) {}

  /**
   * Get the warning, or NULL if there is nothing unusual.
   */
  public function warning(): ?TranslatableMarkup {
    $now = $this->time->getCurrentTime();
    $since = $now - self::DAYS * 86400;
    $deaths = $this->reports->deaths($since + 1, $now);
    if ($deaths < 2) {
      return NULL;
    }
    $usual = 0;
    // With a shorter history, only the days since the first entry count.
    $first = $this->reports->firstEntry();
    $days = $first === NULL ? 0 : min(self::BEFORE, ($since - $first) / 86400);
    if ($days > 0) {
      $usual = $this->reports->deaths($since - self::BEFORE * 86400, $since) * self::DAYS / max(self::DAYS, $days);
    }
    $limit = LossMath::limit($usual);
    if ($deaths < $limit) {
      return NULL;
    }
    $values = [
      '@deaths' => $deaths,
      '@days' => self::DAYS,
      '@before' => (int) $days,
      '@usual' => round($usual, 1),
      '@limit' => $limit,
      '@phone' => self::PHONE,
    ];
    return match (TRUE) {
      $days < self::ENOUGH => $this->t('@deaths birds died in @days days, not counting predators. The records are too short to say what is usual. Ask a vet, or call the USDA at @phone.', $values),
      $usual <= 0 => $this->t('@deaths birds died in @days days, not counting predators. None died in the @before days before that. Ask a vet, or call the USDA at @phone.', $values),
      default => $this->t('@deaths birds died in @days days, not counting predators. About @usual is usual, and by chance it is @limit or more less than once in 100 weeks. Ask a vet, or call the USDA at @phone.', $values),
    };
  }

}
