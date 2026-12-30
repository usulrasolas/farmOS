<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Reminds of lockdown and the hatch, for each batch in the incubator.
 *
 * Both show from the day before they start. They end when the pending log is
 * done, and not when its day has passed. Nothing is stored for them, so batches
 * that were set earlier have them too.
 */
class HatchReminders {

  use StringTranslationTrait;

  public function __construct(
    protected EggBatches $eggBatches,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
  ) {}

  /**
   * List the reminders as links to the Incubation form.
   */
  public function build(): array {
    $url = Url::fromUserInput('/quick/incubation');
    // The path has no route if the form was turned off.
    if (!$url->isRouted() || !$url->access($this->currentUser)) {
      return [];
    }
    $now = $this->time->getCurrentTime();
    $links = [];
    foreach ($this->eggBatches->open() as $data) {
      foreach (['lockdown', 'hatch'] as $step) {
        if (isset($data['due'][$step]) && $line = $this->line($step, $data, $now)) {
          $links[] = ['#type' => 'link', '#title' => $line, '#url' => $url];
        }
      }
    }
    return $links;
  }

  /**
   * Say when a step is due, or nothing if that is more than a day away.
   */
  protected function line(string $step, array $data, int $now): ?TranslatableMarkup {
    $due = (int) $data['due'][$step]->get('timestamp')->value;
    $days = EggBatches::days($now, $due);
    $args = ['@batch' => $data['batch']->label(), '@date' => date('D, M j', $due)];
    if ($step === 'lockdown') {
      return match (TRUE) {
        $days > 1 => NULL,
        $days === 1 => $this->t('Lockdown tomorrow: @batch', $args),
        $days === 0 => $this->t('Lockdown today: @batch', $args),
        default => $this->t('Lockdown was due @date: @batch', $args),
      };
    }
    $watch = $data['watch_from'];
    if ($watch !== NULL) {
      return match (TRUE) {
        EggBatches::days($now, $watch) > 1 => NULL,
        $days >= 0 => $this->t('Watch for the hatch from @start, usually around @date: @batch', ['@start' => date('D, M j', $watch)] + $args),
        default => $this->t('Hatch was due around @date: @batch', $args),
      };
    }
    return match (TRUE) {
      $days > 1 => NULL,
      $days === 1 => $this->t('Hatch due tomorrow: @batch', $args),
      $days === 0 => $this->t('Hatch due today: @batch', $args),
      default => $this->t('Hatch was due @date: @batch', $args),
    };
  }

}
