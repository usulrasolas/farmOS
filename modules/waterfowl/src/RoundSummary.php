<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\log\Entity\LogInterface;

/**
 * Says what daily rounds saved today, so that nothing is entered twice.
 *
 * Eggs and feed that are entered in two rounds on one day are added up. So the
 * form has to show what is already in.
 */
class RoundSummary {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FeedGroups $feedGroups,
    protected TimeInterface $time,
    protected BirdRegister $register,
    protected FlockList $flockList,
    protected AccountInterface $currentUser,
    protected Stock $stock,
  ) {}

  /**
   * The line for eggs and feed that are left. Its two parts start with it too.
   */
  public const string STOCK = 'stock';

  /**
   * Get the line for a flock.
   */
  public static function flockKey(int|string $id): string {
    return "flock-$id";
  }

  /**
   * Get the line for the average count of a flock.
   */
  public static function averageKey(int|string $id): string {
    return "count-$id";
  }

  /**
   * Get the line for a feeding group.
   */
  public static function feedKey(int|string $key): string {
    return "feed-$key";
  }

  /**
   * Write one line for each flock and feeding group that has something.
   *
   * @param string|null $day
   *   A day such as 2027-01-02, or NULL for today.
   *
   * @return string[]
   *   The lines, keyed by flockKey() or feedKey().
   */
  public function today(?string $day = NULL): array {
    return array_map(fn (array $entries) => $this->title($day) . ' ' . implode(' · ', array_column($entries, 'text')), $this->entries($day));
  }

  /**
   * Get every line of the form, for the page that shows them.
   *
   * @return array
   *   Arrays keyed by flockKey(), feedKey() or averageKey(), with a title and
   *   a list of entries. An average has only a title, and isn't of one day.
   */
  public function lines(?string $day = NULL): array {
    $title = $this->title($day);
    return array_map(fn (array $entries) => ['title' => $title, 'entries' => $entries], $this->entries($day))
      + array_map(fn (string $line) => ['title' => $line, 'entries' => []], $this->averages())
      + $this->stockLines();
  }

  /**
   * Get the lines with what is left, which aren't of one day either.
   */
  protected function stockLines(): array {
    $lines = [];
    foreach ($this->stock->lines() as $key => $line) {
      $lines[self::STOCK . "-$key"] = ['title' => $line, 'entries' => []];
    }
    return $lines;
  }

  /**
   * Say which day the entries are of.
   */
  public function title(?string $day = NULL): string {
    return (string) ($this->isToday($day)
      ? $this->t('Saved today:')
      : $this->t('Saved @day:', ['@day' => date('D, M j', (int) strtotime("$day 12:00"))]));
  }

  /**
   * Check if a day is today, which needs no date.
   */
  protected function isToday(?string $day): bool {
    return $day === NULL || $day === date('Y-m-d', $this->time->getCurrentTime());
  }

  /**
   * List what rounds saved on a day, for each flock and feeding group.
   *
   * @param string|null $day
   *   A day such as 2027-01-02, or NULL for today.
   *
   * @return array
   *   Lists keyed by flockKey() or feedKey(). Each entry has the keys id (of
   *   the log), text, url (where the log can be changed, or blank if the user
   *   may not), fields (the numbers that can be changed, as arrays with a label
   *   and a value) and removable.
   */
  public function entries(?string $day = NULL): array {
    $now = $this->time->getCurrentTime();
    $today = $this->isToday($day);
    $start = (int) strtotime(($today ? date('Y-m-d', $now) : $day) . ' 00:00');
    $end = $today ? $now : min($now, (int) strtotime("$day 23:59:59"));
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('quick', ['daily_round', 'birds'], 'IN')
      ->condition('status', 'abandoned', '<>')
      ->condition('timestamp', $start, '>=')
      ->condition('timestamp', $end, '<=')
      ->sort('timestamp')
      ->sort('id')
      ->execute();
    $groups = [];
    foreach ($this->feedGroups->load() as $key => $group) {
      $groups[$this->flocksKey($group['flocks'])] = $key;
    }
    $parts = [];
    foreach ($storage->loadMultiple($ids) as $log) {
      $flocks = $log->get('asset')->referencedEntities();
      if ($this->isFrom($log, 'birds')) {
        // A death that was matched to a bird is a log of the Birds form. The
        // log took the bird out of its flock, so look just before it.
        $flock = $flocks && RoundEditor::isDeath($log) ? $this->register->flock($flocks[0], (int) $log->get('timestamp')->value - 1) : NULL;
        if (!$flock) {
          continue;
        }
        $flocks = [$flock];
      }
      if (RoundNames::isStock($log)) {
        $key = self::STOCK;
      }
      elseif ($log->bundle() === 'input') {
        $group = $groups[$this->flocksKey($flocks)] ?? NULL;
        $key = $group === NULL ? NULL : self::feedKey($group);
      }
      else {
        $key = $flocks && $flocks[0]->bundle() === 'group' ? self::flockKey($flocks[0]->id()) : NULL;
      }
      if ($key !== NULL) {
        // Several people can do rounds, so say who did the ones of others.
        $other = $log->getOwnerId() && $log->getOwnerId() != $this->currentUser->id();
        $values = [
          // Knowing what somebody else counted pulls the next count toward it.
          '@what' => $today && $other && $this->isCount($log) ? $this->t('a head count') : $this->what($log),
          '@time' => date('g:i A', (int) $log->get('timestamp')->value),
        ];
        $values['@name'] = $other ? $log->getOwner()->getDisplayName() : '';
        // What was entered later for an earlier day has no time.
        $text = match (TRUE) {
          $today => $other ? $this->t('@what at @time by @name', $values) : $this->t('@what at @time', array_diff_key($values, ['@name' => ''])),
          default => $other ? $this->t('@what by @name', array_diff_key($values, ['@time' => ''])) : $values['@what'],
        };
        $may = $log->access('update', $this->currentUser);
        $parts[$key][] = [
          'id' => (int) $log->id(),
          'text' => Html::decodeEntities((string) $text),
          'url' => $may ? $log->toUrl('edit-form')->toString() : '',
          'fields' => $may ? $this->fields($log) : [],
          'removable' => $may,
        ];
      }
    }
    return $parts;
  }

  /**
   * List the numbers of a log that can be changed.
   */
  protected function fields(LogInterface $log): array {
    return array_map(function ($quantity) {
      $label = (string) $quantity->get('label')->value;
      $value = (string) (float) $quantity->get('value')->decimal;
      if (in_array($label, [RoundRecorder::FEED, Stock::FEED], TRUE)) {
        $unit = (string) $quantity->get('units')->entity?->label();
        $feed = $quantity->hasField('material_type') ? (string) $quantity->get('material_type')->entity?->label() : '';
        $label = "$feed, $unit";
      }
      return ['label' => $label, 'value' => $value];
    }, RoundEditor::amounts($log));
  }

  /**
   * Write one line for each flock with its running average of head counts.
   *
   * @return string[]
   *   The lines, keyed by averageKey().
   */
  public function averages(): array {
    $now = $this->time->getCurrentTime();
    $lines = [];
    foreach ($this->flockList->load() as ['flock' => $flock]) {
      if ($average = $this->register->average($flock, $now)) {
        $values = [
          '@average' => round($average['average']),
          '@low' => $average['low'],
          '@high' => $average['high'],
          '@recorded' => $average['recorded'],
        ];
        $line = (string) $this->formatPlural($average['counts'], 'Average: about @average, from 1 count.', 'Average: about @average, from @count counts (@low to @high).', $values);
        $lines[self::averageKey($flock->id())] = $line . ($average['recorded'] ? ' ' . $this->t('On record: @recorded.', $values) : '');
      }
    }
    return $lines;
  }

  /**
   * Check whether a quick form made a log.
   */
  protected function isFrom(LogInterface $log, string $form): bool {
    return in_array($form, array_column($log->get('quick')->getValue(), 'value'), TRUE);
  }

  /**
   * Identify some flocks, in any order.
   */
  protected function flocksKey(array $flocks): string {
    $ids = array_map(fn ($flock) => (int) $flock->id(), $flocks);
    sort($ids);
    return implode(',', $ids);
  }

  /**
   * Check whether a log is a head count.
   */
  protected function isCount(LogInterface $log): bool {
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      if ($quantity->get('label')->value === RoundRecorder::COUNT) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Say in a few words what a log is about.
   */
  protected function what(LogInterface $log): string {
    if (RoundNames::isStock($log)) {
      return implode(', ', array_map(fn (string $part) => $part . (RoundNames::isUsed($log) ? ' used' : ' left'), RoundNames::stockParts($log)));
    }
    $amounts = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      $label = (string) $quantity->get('label')->value;
      $value = (float) $quantity->get('value')->decimal;
      if ($label === RoundRecorder::FEED) {
        $feed = $quantity->hasField('material_type') ? $quantity->get('material_type')->entity?->label() : '';
        $amounts[] = trim("$value {$quantity->get('units')->entity?->label()} $feed");
      }
      elseif ($label === RoundRecorder::COUNT) {
        $amounts[] = (string) $this->formatPlural((int) $value, 'about 1 bird', 'about @count birds');
      }
      elseif (in_array($label, RoundRecorder::GRADES, TRUE)) {
        $eggs = mb_strtolower($label);
        $amounts[] = "$value " . ($value === 1.0 ? preg_replace('/s$/', '', $eggs) : $eggs);
      }
    }
    if ($this->isFrom($log, 'birds')) {
      $name = (string) $log->label();
      return str_starts_with($name, RoundEditor::UNBANDED)
        ? (string) $this->t('@number died, no band', ['@number' => array_sum(array_map(fn ($quantity) => (int) $quantity->get('value')->decimal, $log->get('quantity')->referencedEntities()))])
        : lcfirst($name);
    }
    // A problem is named by how it starts, such as "Sick or hurt".
    return $amounts ? implode(', ', $amounts) : mb_strtolower(explode(':', (string) $log->label())[0]);
  }

}
