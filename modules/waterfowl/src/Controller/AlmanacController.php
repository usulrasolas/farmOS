<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\FlockReports;
use Drupal\farm_waterfowl\Sky;

/**
 * Shows when predators came, by month and by moon.
 */
class AlmanacController extends ControllerBase {

  public function __construct(
    protected FlockReports $reports,
    protected TimeInterface $time,
  ) {}

  /**
   * Show the raids of all years.
   */
  public function predators(): array {
    $now = $this->time->getCurrentTime();
    $names = [
      'new' => $this->t('New moon'),
      'waxing' => $this->t('Waxing'),
      'full' => $this->t('Full moon'),
      'waning' => $this->t('Waning'),
    ];
    $phases = array_fill_keys(Sky::PHASES, [0, 0]);
    $months = array_fill(1, 12, [0, 0]);
    $raids = $this->reports->raids($now);
    foreach ($raids as $day => $birds) {
      $noon = (int) strtotime("$day 12:00");
      foreach ([&$months[(int) date('n', $noon)], &$phases[Sky::phase($noon)]] as &$cell) {
        $cell[0]++;
        $cell[1] += $birds;
      }
      unset($cell);
    }
    $rows = fn (array $titles, array $cells) => array_map(fn ($title, array $cell) => [$title, ...$cell], $titles, $cells);
    $header = [$this->t('Raids'), $this->t('Birds')];
    $uneven = Sky::uneven(array_column($phases, 0));
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['flock-reports']],
      '#attached' => ['library' => ['farm_waterfowl/reports']],
      '#cache' => ['max-age' => 0],
      'tonight' => $this->text($this->t('The moon now: @phase, @lit% lit.', [
        '@phase' => mb_strtolower((string) $names[Sky::phase($now)]),
        '@lit' => round(100 * Sky::lit($now)),
      ])),
      'none' => $raids ? [] : $this->text($this->t('No loss to a predator is on record. When you enter a death, choose Predator as the cause, and it shows here.')),
      'moon' => $raids ? $this->card($this->t('By moon'), [
        'table' => ['#type' => 'table', '#header' => [$this->t('Moon'), ...$header], '#rows' => $rows(array_values($names), array_values($phases)), '#sticky' => FALSE],
        'chance' => $this->text(match (TRUE) {
          $uneven === NULL => $this->t('Each takes a quarter of the time, so by chance each has a quarter of the raids. It takes about @enough to tell more, and there are @raids.', ['@enough' => $this->formatPlural(Sky::ENOUGH, '1 raid', '@count raids'), '@raids' => count($raids)]),
          $uneven > Sky::UNEVEN => $this->t('The moon seems to matter: raids are spread this unevenly by chance less than once in 20 times (χ² = @value, over @limit).', ['@value' => round($uneven, 1), '@limit' => Sky::UNEVEN]),
          default => $this->t('This can well be chance (χ² = @value, not over @limit).', ['@value' => round($uneven, 1), '@limit' => Sky::UNEVEN]),
        }),
      ]) : [],
      'months' => $raids ? $this->card($this->t('By month, all years'), [
        'table' => ['#type' => 'table', '#header' => [$this->t('Month'), ...$header], '#rows' => $rows(array_map(fn (int $month) => date('M', mktime(12, 0, 0, $month, 15, 2026)), range(1, 12)), array_values($months)), '#sticky' => FALSE],
      ]) : [],
      'how' => $this->text($this->t('A raid is a day with a loss to a predator, however many birds it took. Birds that went missing aren’t in it. See <a href=":url">flock reports</a> for all losses.', [':url' => Url::fromRoute('farm_waterfowl.reports')->toString()])),
    ];
  }

  /**
   * Build a card.
   */
  protected function card(TranslatableMarkup $title, array $content): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'section',
      '#attributes' => ['class' => ['flock-reports__card']],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $title],
      'content' => $content,
    ];
  }

  /**
   * Build a line of text.
   */
  protected function text(TranslatableMarkup $text): array {
    return ['#type' => 'html_tag', '#tag' => 'p', '#value' => $text];
  }

}
