<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Lists the eggs and young that can be sold today, as text for buyers.
 *
 * What was promised or is on hold isn't in it. When it isn't sure whether eggs
 * are on hold, they are left out.
 */
class ForSale {

  use StringTranslationTrait;

  /**
   * From this age in weeks on, they aren't called ducklings or goslings.
   */
  protected const int GROWN = 9;

  public function __construct(
    protected Stock $stock,
    protected Sales $sales,
    protected Holds $holds,
    protected BirdRegister $register,
    protected PriceList $prices,
    protected FlockReports $reports,
    protected TimeInterface $time,
    protected Units $units,
  ) {}

  /**
   * Work out what there is.
   *
   * @return array
   *   The key lines has the text for buyers, and notes what was left out. The
   *   notes are for the seller only.
   */
  public function read(): array {
    $promised = $this->promised();
    [$eggs, $egg_notes] = $this->eggs($promised['eggs']);
    [$young, $young_notes] = $this->young($promised);
    $notes = [...$egg_notes, ...$young_notes];
    if ($promised['other']) {
      $notes[] = $this->formatPlural($promised['other'], '1 promised young isn’t tied to a group, so take it off yourself.', '@count promised young aren’t tied to a group, so take them off yourself.');
    }
    // The lines go into a text box and not into a page.
    return ['lines' => array_map(Html::decodeEntities(...), [...$eggs, ...$young]), 'notes' => $notes];
  }

  /**
   * Write the text for buyers, or nothing if there is nothing to sell.
   */
  public function text(): string {
    $lines = $this->read()['lines'];
    if (!$lines) {
      return '';
    }
    $title = (string) $this->t('For sale on @day:', ['@day' => date('D, M j', $this->time->getCurrentTime())]);
    return implode("\n- ", [$title, ...$lines]);
  }

  /**
   * Add up what was promised and not handed over.
   *
   * @return array
   *   Numbers with the keys eggs (by kind), assets (by asset ID) and other.
   */
  protected function promised(): array {
    $promised = ['eggs' => [], 'assets' => [], 'other' => 0];
    foreach ($this->sales->promised() as ['log' => $log]) {
      [$number] = Sales::amounts($log);
      $item = (string) $log->get('sale_item')->value;
      if (Sales::isEggs($log)) {
        $promised['eggs'][$item] = ($promised['eggs'][$item] ?? 0) + $number;
        continue;
      }
      $asset = $log->get('asset')->entity;
      if ($asset && in_array($asset->bundle(), ['animal', 'egg_batch'], TRUE)) {
        $promised['assets'][$asset->id()] = ($promised['assets'][$asset->id()] ?? 0) + $number;
      }
      elseif ($item === 'young') {
        $promised['other'] += $number;
      }
    }
    return $promised;
  }

  /**
   * List the eggs, which are those on hand less the promised and the held ones.
   *
   * @return array
   *   The lines and the notes.
   */
  protected function eggs(array $promised): array {
    $on_hand = $this->stock->eggs();
    if (!$on_hand) {
      return [[], [$this->t('Eggs aren’t in it, because they were never counted. Count them once on the daily round, under what is left.')]];
    }
    $names = ['table' => $this->t('table eggs'), 'hatching' => $this->t('hatching eggs')];
    $held = $this->heldEggs();
    $lines = $notes = [];
    foreach ($on_hand as $kind => $number) {
      if ($number < 0) {
        $notes[] = $this->t('The @eggs don’t add up, so count them again.', ['@eggs' => $names[$kind]]);
        continue;
      }
      if ($held[$kind]) {
        $notes[] = $this->t('Left out: @number @eggs that were laid during a medicine hold.', ['@number' => $held[$kind], '@eggs' => $names[$kind]]);
      }
      $number -= $held[$kind] + ($promised["{$kind}_eggs"] ?? 0);
      if ($number > 0) {
        $lines[] = "$number {$names[$kind]}" . $this->price("{$kind}_eggs");
      }
    }
    return [$lines, $notes];
  }

  /**
   * Count the eggs that were laid during a hold and could still be there.
   *
   * Some of them may have been thrown away and entered as used. Those are taken
   * off twice, which can only make the list too short.
   *
   * @return int[]
   *   Numbers keyed by table and hatching.
   */
  protected function heldEggs(): array {
    $today = Holds::day($this->time->getCurrentTime());
    $from = $this->sales->oldest($today);
    $holds = $this->holds->eggs($from, $today);
    $held = ['table' => 0, 'hatching' => 0];
    if (!$holds) {
      return $held;
    }
    foreach ($this->reports->gathered((int) strtotime($from), $this->time->getCurrentTime()) as $eggs) {
      foreach ($holds as $hold) {
        // Eggs of no flock, or of several, could be of the one on hold.
        if (in_array($eggs['flock'], [NULL, (int) $hold['flock']->id()], TRUE) && HoldMath::overlaps($eggs['day'], $eggs['day'], $hold['from'], $hold['until'])) {
          $held[$eggs['kind']] += $eggs['number'];
          break;
        }
      }
    }
    return $held;
  }

  /**
   * List the young by breed and age.
   *
   * @return array
   *   The lines and the notes.
   */
  protected function young(array $promised): array {
    $now = $this->time->getCurrentTime();
    $today = Holds::day($now);
    $groups = $notes = [];
    foreach ($this->register->young($now) as $id => ['young' => $young, 'number' => $number, 'general' => $general]) {
      // Those are a flock's own birds, and it's up to the seller to offer them.
      if ($general) {
        continue;
      }
      $number -= $promised['assets'][$id] ?? 0;
      // What was promised before the hatch comes off the young of that batch.
      foreach ($young->get('parent')->referencedEntities() as $parent) {
        $off = min(max(0, $number), $promised['assets'][$parent->id()] ?? 0);
        if ($off) {
          $number -= $off;
          $promised['assets'][$parent->id()] -= $off;
        }
      }
      if ($number < 1) {
        continue;
      }
      if ($held = $this->sales->birdHolds([$young], $today)) {
        $notes[] = $this->t('Left out, on hold: @holds.', ['@holds' => implode(', ', $held)]);
        continue;
      }
      $breed = (string) $young->get('animal_type')->entity?->label();
      $hatched = (int) $young->get('birthdate')->value;
      $days = $hatched ? max(0, EggBatches::days($hatched, $now)) : NULL;
      $age = match (TRUE) {
        $days === NULL => NULL,
        $days === 0 => (string) $this->t('hatched today'),
        $days < 14 => (string) $this->formatPlural($days, '1 day old', '@count days old'),
        default => (string) $this->formatPlural(intdiv($days, 7), '1 week old', '@count weeks old'),
      };
      $key = "$breed|$age";
      $groups[$key] ??= ['breed' => $breed, 'age' => $age, 'weeks' => intdiv($days ?? 0, 7), 'days' => $days, 'number' => 0];
      $groups[$key]['number'] += $number;
    }
    ksort($groups);
    $lines = [];
    foreach ($groups as $group) {
      $lines[] = implode(', ', array_filter([$this->name($group), $group['age']])) . $this->price('young', $group['breed'], $group['weeks']);
    }
    return [$lines, $notes];
  }

  /**
   * Write how many there are of what, such as "5 Toulouse goslings".
   */
  protected function name(array $group): string {
    $breed = trim((string) preg_replace('/\b(goose|duck)$/i', '', $group['breed']));
    $goose = (bool) preg_match('/\bgoose$/i', $group['breed']);
    $values = ['@breed' => $breed];
    return (string) match (TRUE) {
      $group['weeks'] >= self::GROWN && $goose => $this->formatPlural($group['number'], '1 young @breed goose', '@count young @breed geese', $values),
      $group['weeks'] >= self::GROWN => $this->formatPlural($group['number'], '1 young @breed duck', '@count young @breed ducks', $values),
      $goose => $this->formatPlural($group['number'], '1 @breed gosling', '@count @breed goslings', $values),
      default => $this->formatPlural($group['number'], '1 @breed duckling', '@count @breed ducklings', $values),
    };
  }

  /**
   * Write the price from the price list, if there is one.
   */
  protected function price(string $kind, string $breed = '', int $weeks = 0): string {
    if (!$price = $this->prices->find($kind, $breed, $weeks)) {
      return '';
    }
    [$amount, $per] = $price;
    $money = $this->units->symbol() . (fmod($amount, 1.0) ? number_format($amount, 2) : number_format($amount));
    return ', ' . ($per === 1
      ? $this->t('@price each', ['@price' => $money])
      : $this->t('@price for @number', ['@price' => $money, '@number' => $per]));
  }

}
