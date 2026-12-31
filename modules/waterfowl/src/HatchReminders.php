<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Reminds of candling, lockdown and the hatch, for each batch in the incubator.
 *
 * Candling shows from the day it is due, and the other two from the day before
 * they start. They end when the pending log is
 * done, and not when its day has passed. Nothing is stored for them, so batches
 * that were set earlier have them too. Each batch has one line at most.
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
    $starts = [];
    foreach ($this->eggBatches->open() as $data) {
      // Lockdown comes first, until it is time to be ready for the hatch.
      $steps = array_intersect(['candle', 'lockdown', 'hatch'], array_keys($data['due']));
      $start = array_map(fn (string $step) => $step === 'hatch' && $data['watch_from'] !== NULL
        ? $data['watch_from']
        : (int) $data['due'][$step]->get('timestamp')->value, array_combine($steps, $steps));
      $step = isset($start['hatch']) && (!isset($start['lockdown']) || EggBatches::days($now, $start['hatch']) <= 0) ? 'hatch' : 'lockdown';
      // Candling is named only while there is nothing more urgent.
      if (isset($start['candle']) && (!isset($start[$step]) || EggBatches::days($now, $start[$step]) > 1)) {
        $step = 'candle';
      }
      if (isset($start[$step]) && $line = $this->line($step, $data, $now)) {
        if ($step === 'hatch' && isset($start['lockdown'])) {
          $line = $this->t('Not moved to the hatcher yet. @line', ['@line' => $line]);
        }
        $links[] = ['#type' => 'link', '#title' => $line, '#url' => (clone $url)->setOption('fragment', "batch-{$data['batch']->id()}")];
        $starts[] = date('Y-m-d', $start[$step]);
      }
    }
    // The one that started first is the most urgent.
    array_multisort($starts, array_keys($links), $links);
    return $links;
  }

  /**
   * Count down the days to each hatch, with the next one first.
   *
   * @return array
   *   Links to the Incubation form, with an egg that is cracked the more the
   *   nearer the hatch is.
   */
  public function countdown(): array {
    $url = Url::fromUserInput('/quick/incubation');
    if (!$url->isRouted() || !$url->access($this->currentUser)) {
      return [];
    }
    $now = $this->time->getCurrentTime();
    $left = [];
    $batches = $this->eggBatches->open();
    foreach ($batches as $id => $data) {
      if (isset($data['due']['hatch'])) {
        $left[$id] = EggBatches::days($now, (int) $data['due']['hatch']->get('timestamp')->value);
      }
    }
    asort($left);
    $links = [];
    foreach ($left as $id => $days) {
      $cracks = EggArt::cracks($days);
      $links[$id] = [
        '#type' => 'inline_template',
        '#template' => '<a class="hatch-egg hatch-egg--{{ cracks }}" href="{{ url }}">{{ egg }}<strong>{{ days }}</strong><span>{{ breed }}</span></a>',
        '#context' => [
          'cracks' => $cracks,
          'url' => (clone $url)->setOption('fragment', "batch-$id")->toString(),
          'egg' => Markup::create(EggArt::svg($cracks)),
          'days' => match (TRUE) {
            $days < 0 => $this->formatPlural(-$days, '1 day late', '@count days late'),
            $days === 0 => $this->t('today'),
            default => $this->formatPlural($days, '1 day', '@count days'),
          },
          'breed' => (string) $batches[$id]['batch']->get('egg_breed')->entity?->label(),
        ],
      ];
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
    if ($step === 'candle') {
      return match (TRUE) {
        $days > 0 => NULL,
        $days === 0 => $this->t('Candle today: @batch', $args),
        default => $this->t('Candling was due @date: @batch', $args),
      };
    }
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
