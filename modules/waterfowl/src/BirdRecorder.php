<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\LogInterface;
use Drupal\quantity\Entity\QuantityInterface;

/**
 * Saves banding, band checks, and birds that died, were sold or moved.
 *
 * An entry looks like this, where every part can be left out:
 * @code
 * [
 *   'id' => 'a UUID that is new for each entry',
 *   'timestamp' => 1767052800,
 *   'checks' => [
 *     (flock asset ID) => [
 *       'seen' => [(animal asset ID) => '1'],
 *       'all' => '1, if all were seen',
 *       'except' => 'red 4, if all but some were seen',
 *       'other' => '17, red 20',
 *       'unbanded' => '6',
 *     ],
 *   ],
 *   'fate' => [(animal asset ID) => 'died'],
 *   'change' => [
 *     'what' => 'moved',
 *     'bands' => '17, 20 to 23',
 *     'color' => 'Red',
 *     'flock' => (group asset ID),
 *     'date' => '2027-03-08',
 *     'note' => 'By the pond',
 *   ],
 *   'young' => [
 *     (animal asset ID) => [
 *       'bands' => '101 to 112',
 *       'color' => 'Red',
 *       'new_color' => 'a color that is not in the settings',
 *       'sex' => 'F',
 *       'flock' => (group asset ID),
 *       'died' => '1',
 *       'sold' => '4',
 *       'to' => 'brooder, outside or outside:(group asset ID)',
 *       'number' => '10',
 *       'answer' => 'later or never',
 *       'date' => '2027-03-08',
 *     ],
 *   ],
 *   'add' => [
 *     'bands' => '1 to 30',
 *     'color' => 'Red',
 *     'new_color' => 'a color that is not in the settings',
 *     'breed' => 'Runner',
 *     'other' => 'a breed that is not in the settings',
 *     'sex' => 'F',
 *     'flock' => (group asset ID),
 *     'counted' => 'yes if they are in the head count of the flock, or no',
 *   ],
 *   'unbanded' => ['flock' => (group asset ID), 'number' => '12'],
 *   'count' => [(group asset ID) => 'all birds in it, such as 52'],
 * ]
 * @endcode
 */
class BirdRecorder extends RecorderBase {

  /**
   * What can happen to a bird that leaves, and how it is written in a log.
   */
  public const array FATES = ['died' => 'Died', 'sold' => 'Sold', 'missing' => 'Missing'];

  /**
   * Name of the field that says why birds were lost.
   */
  public const string CAUSE = 'loss_cause';

  /**
   * How the name of the log that closes the record of young starts.
   */
  public const string FINISHED = 'None left without bands:';

  /**
   * The fields of a log that changes the flock or the place of its assets.
   */
  protected const array MOVES = ['is_group_assignment', 'is_movement'];

  /**
   * What the name of a band color looks like.
   */
  public const string COLOR = '/^\pL[\pL ]{0,29}$/uD';

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    Units $units,
    protected BirdRegister $register,
    protected Sales $sales,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time, $units);
  }

  /**
   * List why birds can be lost. A blank means that it isn't known.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The names, by what is stored.
   */
  public static function causes(): array {
    return [
      'predator' => new TranslatableMarkup('Predator'),
      'illness' => new TranslatableMarkup('Illness'),
      'injury' => new TranslatableMarkup('Injury'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return 'birds';
  }

  /**
   * Save an entry.
   *
   * As with incubation, the entry is checked after its ID is claimed, because
   * saving it changes what can be entered next.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   What was done. Empty if this entry was already saved.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function record(array $entry): array {
    return $this->saveOnce($this->checkId($entry), function () use ($entry) {
      $valid = $this->validate($entry);
      $this->register->saveColors();
      $logs = [];
      // A check shows what was there before anything else changed.
      foreach ($valid['checks'] as $check) {
        $logs[] = $this->saveCheck($check);
      }
      foreach ($valid['changes'] as $change) {
        $logs[] = $this->saveChange($change);
      }
      foreach ($valid['young'] as $young) {
        array_push($logs, ...$this->saveYoung($young));
      }
      if ($valid['add']) {
        $logs[] = $this->saveBirds($valid['add']);
      }
      if ($valid['unbanded']) {
        $logs[] = $this->saveUnbanded($valid['unbanded']);
      }
      foreach ($valid['count'] as $count) {
        $logs[] = $this->saveCount($count);
      }
      return $logs;
    });
  }

  /**
   * Check an entry and drop everything that was left blank.
   *
   * @return array
   *   An array with the lists checks, changes, young and count, and with "add"
   *   and "unbanded", which may be NULL.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function validate(array $entry): array {
    $now = $this->checkTime($entry);
    $part = fn (string $key): array => is_array($entry[$key] ?? NULL) ? $entry[$key] : [];
    $filled = fn (mixed $values): array => array_filter(is_array($values) ? $values : [], $this->isFilled(...));

    // New colors come first, because every band is read by the colors.
    $young_values = array_filter(array_map($filled, $part('young')));
    foreach ($young_values as $id => $values) {
      $young_values[$id] = $this->newColor($values);
    }
    $add = $this->newColor($filled($part('add')));
    $banded = $this->register->banded();

    $checks = [];
    foreach ($part('checks') as $id => $values) {
      $values = is_array($values) ? $values : [];
      $values['seen'] = $filled($values['seen'] ?? NULL) ?: NULL;
      if ($values = $filled($values)) {
        $checks[] = $this->validateCheck($id, $values, $banded, $now);
      }
    }

    // Bird ID => what it is entered as, to refuse two answers for one bird.
    $entered = [];
    $changes = [];
    $fates = [];
    foreach ($filled($part('fate')) as $id => $fate) {
      if (!is_string($fate) || !isset(self::FATES[$fate])) {
        $this->refuse($this->t('What happened to one of the birds could not be read.'));
      }
      $bird = $this->entityTypeManager->getStorage('asset')->load($id);
      if (!$bird instanceof AssetInterface || $bird->bundle() !== 'animal' || $bird->get('archived')->value) {
        $this->refuse($this->t('One of these birds is no longer on record. Reload the page.'));
      }
      $fates[$fate][$id] = $bird;
    }
    foreach ($fates as $fate => $birds) {
      $changes[] = $this->checkChange($birds, $fate, NULL, $now, '', $entered, $now);
    }
    if ($change = $filled($part('change'))) {
      $changes[] = $this->validateChange($change, $banded, $entered, $now);
    }

    // The keys of the new bands, to refuse one that is entered twice.
    $new = [];
    $young = [];
    foreach ($young_values as $id => $values) {
      $young[] = $this->validateYoung($id, $values, $banded, $new, $now);
    }
    if ($add) {
      $add = $this->validateAdd($add, $banded, $new, $young, $now);
    }
    if ($unbanded = $filled($part('unbanded'))) {
      $unbanded = $this->validateUnbanded($unbanded, $now);
    }
    $count = $this->validateCounts($part('count'), $now);
    if ($count && ($checks || $changes || $young || $add || $unbanded)) {
      $this->refuse($this->t('Enter the number of birds in a flock by itself.'));
    }

    if (!$checks && !$changes && !$young && !$add && !$unbanded && !$count) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    return [
      'checks' => $checks,
      'changes' => $changes,
      'young' => $young,
      'add' => $add ?: NULL,
      'unbanded' => $unbanded ?: NULL,
      'count' => $count,
    ];
  }

  /**
   * Use a new color, if one was typed, as the color that was picked.
   */
  protected function newColor(array $values): array {
    if (isset($values['new_color'])) {
      $color = is_string($values['new_color']) ? trim((string) preg_replace('/\s+/u', ' ', $values['new_color'])) : '';
      if (!preg_match(self::COLOR, $color)) {
        $this->refuse($this->t('A band color can have only letters and spaces, up to 30.'));
      }
      $values['color'] = $this->register->addColor(mb_strtoupper(mb_substr($color, 0, 1)) . mb_substr($color, 1));
      unset($values['new_color']);
    }
    return $values;
  }

  /**
   * Read a list of bands.
   *
   * @param mixed $text
   *   The text that was typed.
   * @param mixed $picked
   *   The color that was picked for the bands that are typed without one.
   * @param bool $unique
   *   Whether to refuse a band that is typed twice.
   *
   * @return string[]
   *   The bands, keyed by BandList::key().
   */
  protected function bands(mixed $text, mixed $picked = NULL, bool $unique = FALSE): array {
    $colors = $this->register->colors();
    if ($picked !== NULL && !in_array($picked, $colors, TRUE)) {
      $this->refuse($this->t('The band colors changed after this was entered. Reload the page and pick the color again.'));
    }
    if (!is_string($text)) {
      $this->refuse($this->t('The band numbers could not be read.'));
    }
    try {
      $list = BandList::parse($text, $colors, $picked ?? '');
    }
    catch (\DomainException $e) {
      $this->refuse($this->t('“@band” has another color than the one you picked, which is @color.', ['@band' => $e->getMessage(), '@color' => $picked]));
    }
    catch (\RangeException $e) {
      $this->refuse($e->getMessage() === ''
        ? $this->t('That is more than @max bands at once. Check the numbers, or enter them in parts.', ['@max' => BandList::MAX])
        : $this->t('“@run” goes down. Enter the lowest band first.', ['@run' => $e->getMessage()]));
    }
    $bands = [];
    foreach ($list as $band) {
      if (mb_strlen($band) > BandList::MAX_LENGTH) {
        $this->refuse($this->t('“@band…” is too long for a band. Put a comma or a new line between bands.', ['@band' => mb_substr($band, 0, 20)]));
      }
      $key = BandList::key($band, $colors);
      if ($unique && isset($bands[$key])) {
        $this->refuse($this->t('Band @band is entered twice.', ['@band' => $band]));
      }
      $bands[$key] = $band;
    }
    if (!$bands) {
      $this->refuse($this->t('Enter the band numbers.'));
    }
    return $bands;
  }

  /**
   * Read the bands of birds that are not on record yet.
   */
  protected function newBands(mixed $text, mixed $picked, array $banded, array &$new): array {
    $bands = $this->bands($text, $picked, TRUE);
    if ($used = array_intersect_key($banded, $bands)) {
      $this->refuse($this->t('Already on record: @birds.', [
        '@birds' => $this->listed(array_map(fn (AssetInterface $bird) => (string) $bird->label(), $used)),
      ]));
    }
    if ($twice = array_intersect_key($bands, $new)) {
      $this->refuse($this->t('Band @band is entered twice.', ['@band' => reset($twice)]));
    }
    $new += $bands;
    return array_values($bands);
  }

  /**
   * Find the birds with some bands.
   *
   * A number that is typed without a color is enough if only one bird has it.
   * A bird without a color counts too, so "1" isn't taken for that bird if
   * there is also a "Red 1".
   *
   * @param string[] $bands
   *   The bands, from bands().
   * @param \Drupal\asset\Entity\AssetInterface[] ...$groups
   *   The birds to look in, keyed by BandList::key(). A group is used only for
   *   a band that isn't in the ones before it.
   *
   * @return array
   *   The birds keyed by ID, and a list of the bands that no bird has.
   */
  protected function find(array $bands, array ...$groups): array {
    $birds = [];
    $unknown = [];
    foreach ($bands as $key => $band) {
      $matches = [];
      foreach ($groups as $group) {
        if ($matches = $this->named($key, $group) ?: $this->numbered($key, $group)) {
          break;
        }
      }
      if (count($matches) > 1) {
        $this->refuse($this->t('More than one bird has the number @number: @birds. Add the color, or enter the whole name.', [
          '@number' => $band,
          '@birds' => $this->listed(array_map(fn (AssetInterface $bird) => (string) $bird->label(), $matches)),
        ]));
      }
      if ($bird = reset($matches)) {
        $birds[$bird->id()] = $bird;
      }
      else {
        $unknown[] = $band;
      }
    }
    return [$birds, $unknown];
  }

  /**
   * Find birds by their color and number, or by their whole name.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The birds. A band without a color isn't enough to be sure.
   */
  protected function named(string $key, array $known): array {
    if (!str_starts_with($key, '|') && isset($known[$key])) {
      return [$known[$key]];
    }
    $colors = $this->register->colors();
    return array_filter($known, fn (AssetInterface $bird) => BandList::key((string) $bird->label(), $colors) === $key);
  }

  /**
   * Find birds by a number that was typed without a color.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   All birds with the number, whatever their color.
   */
  protected function numbered(string $key, array $known): array {
    return str_starts_with($key, '|')
      ? array_filter($known, fn (string|int $other) => str_ends_with((string) $other, $key), ARRAY_FILTER_USE_KEY)
      : [];
  }

  /**
   * List some names, but not all of them if there are many.
   */
  protected function listed(array $names, int $max = 10): string {
    $names = array_values($names);
    $more = count($names) - $max;
    return implode(', ', array_slice($names, 0, $max)) . ($more > 0 ? " and $more more" : '');
  }

  /**
   * Get the bands of some birds.
   *
   * @return string[]
   *   The bands.
   */
  protected function bandsOf(array $birds): array {
    return array_values(array_map(fn (AssetInterface $bird) => BirdRegister::band($bird) ?? (string) $bird->label(), $birds));
  }

  /**
   * Load a flock that was chosen.
   */
  protected function flock(mixed $id): AssetInterface {
    $flock = is_scalar($id) ? $this->entityTypeManager->getStorage('asset')->load($id) : NULL;
    if (!$flock instanceof AssetInterface || $flock->bundle() !== 'group' || $flock->get('archived')->value || !$flock->access('view', $this->currentUser)) {
      $this->refuse($this->t('That flock no longer exists, or you may not see it.'));
    }
    return $flock;
  }

  /**
   * Read the sex, or NULL if it isn't known.
   */
  protected function sex(mixed $sex): ?string {
    if ($sex !== NULL && !in_array($sex, ['F', 'M'], TRUE)) {
      $this->refuse($this->t('The sex could not be read.'));
    }
    return $sex;
  }

  /**
   * Check a band check of one flock.
   */
  protected function validateCheck(int|string $id, array $values, array $banded, int $now): array {
    $flock = $this->flock($id);
    $name = (string) $flock->label();
    $expected = [];
    foreach ($this->register->members($flock, $now, $now) as $animal) {
      if (BirdRegister::band($animal) !== NULL) {
        $expected[$animal->id()] = $animal;
      }
    }

    $seen = [];
    foreach (array_keys($values['seen'] ?? []) as $bird_id) {
      $bird = $this->entityTypeManager->getStorage('asset')->load($bird_id);
      if (!$bird instanceof AssetInterface || $bird->bundle() !== 'animal' || !$bird->access('view', $this->currentUser)) {
        $this->refuse($this->t('One of the birds ticked for @flock no longer exists.', ['@flock' => $name]));
      }
      $seen[$bird->id()] = $bird;
    }
    $unknown = [];
    if (isset($values['all']) || isset($values['except'])) {
      $not = [];
      if (isset($values['except'])) {
        [$not, $wrong] = $this->find($this->bands($values['except']), array_filter($banded, fn (AssetInterface $bird) => isset($expected[$bird->id()])));
        if ($wrong) {
          $this->refuse($this->t('Not on record in @flock: @bands. Check the numbers you didn’t see.', ['@flock' => $name, '@bands' => $this->listed($wrong)]));
        }
        if (array_intersect_key($not, $seen)) {
          $this->refuse($this->t('A bird in @flock is entered both as seen and as not seen.', ['@flock' => $name]));
        }
      }
      $seen += array_diff_key($expected, $not);
    }
    if (isset($values['other'])) {
      $own = array_filter($banded, fn (AssetInterface $bird) => isset($expected[$bird->id()]));
      [$found, $unknown] = $this->find($this->bands($values['other']), $own, $banded, $this->register->banded(TRUE));
      $seen += $found;
    }
    if ($expected && !$seen && !$unknown && !isset($values['except'])) {
      $this->refuse($this->t('Tick the birds you saw in @flock.', ['@flock' => $name]));
    }
    return [
      'flock' => $flock,
      'expected' => $expected,
      'seen' => $seen,
      'unknown' => $unknown,
      'unbanded' => $this->number($values['unbanded'] ?? NULL, $name, 'Birds without bands'),
      'timestamp' => $now,
    ];
  }

  /**
   * Save a band check.
   *
   * With E the birds on record and S the birds seen, the birds present are
   * E ∩ S, those not seen are E − S, and those not on the list are S − E. This
   * changes no bird. The log names the birds seen, so that it also shows when a
   * bird was last seen.
   */
  protected function saveCheck(array $check): LogInterface {
    ['flock' => $flock, 'expected' => $expected, 'seen' => $seen, 'unknown' => $unknown, 'timestamp' => $timestamp] = $check;
    $present = array_intersect_key($expected, $seen);
    $missing = array_diff_key($expected, $seen);
    $strays = array_diff_key($seen, $expected);
    $extra = count($strays) + count($unknown);

    $notes = [];
    if ($missing) {
      $bands = $this->bandsOf($missing);
      natcasesort($bands);
      $notes[] = 'Not seen: ' . implode(', ', $bands);
    }
    foreach ($strays as $bird) {
      $where = $bird->get('archived')->value ? 'no longer on record' : 'on record in ' . ($this->register->flock($bird, $timestamp)?->label() ?? 'no flock');
      $notes[] = "Not on the list: {$bird->label()}, $where";
    }
    if ($unknown) {
      $notes[] = 'Not on record at all: ' . implode(', ', $unknown);
    }

    $quantities = [
      $this->countQuantity('Banded birds seen', count($present), 'birds'),
      $this->countQuantity('Banded birds not seen', count($missing), 'birds'),
      $this->countQuantity('Not on the list', $extra, 'birds'),
    ];
    if ($check['unbanded'] !== NULL) {
      $quantities[] = $this->countQuantity('Birds without bands', $check['unbanded'], 'birds');
    }
    return $this->saveLog(
      "Band check: {$flock->label()}, " . count($present) . ' of ' . count($expected) . ' seen' . ($extra ? ", $extra not on the list" : ''),
      [$flock, ...array_values($seen)],
      $timestamp,
      [
        'quick' => [BirdRegister::CHECK],
        'quantity' => $quantities,
        'notes' => ['value' => implode("\n\n", $notes), 'format' => 'default'],
      ],
    );
  }

  /**
   * Check what happened to birds that are entered by band.
   */
  protected function validateChange(array $values, array $banded, array &$entered, int $now): array {
    $what = $values['what'] ?? NULL;
    if ($what === NULL) {
      $this->refuse($this->t('Choose what happened to the birds.'));
    }
    if (!is_string($what) || ($what !== 'moved' && !isset(self::FATES[$what]))) {
      $this->refuse($this->t('What happened to one of the birds could not be read.'));
    }
    if ($what === 'moved' && !isset($values['flock'])) {
      $this->refuse($this->t('Choose the flock that the birds moved to.'));
    }
    // Only a bird that comes back can be one that left before.
    $gone = $what === 'moved' ? $this->register->banded(TRUE) : [];
    [$birds, $unknown] = $this->find($this->bands($values['bands'] ?? '', $values['color'] ?? NULL), $banded, $gone);
    if ($unknown) {
      $this->refuse($this->t('Not on record: @bands.', ['@bands' => $this->listed($unknown)]));
    }
    $note = is_string($values['note'] ?? '') ? trim($values['note'] ?? '') : '';
    $timestamp = $this->date($values['date'] ?? NULL, $now, 'these birds');
    $change = $this->checkChange($birds, $what, $what === 'moved' ? $this->flock($values['flock']) : NULL, $timestamp, $note, $entered, $now, $this->text($values, 'why', 1000));
    return ['cause' => $this->cause($values)] + $change;
  }

  /**
   * Read why birds were lost, or NULL if it isn't known.
   */
  protected function cause(array $values): ?string {
    $cause = $values['cause'] ?? NULL;
    if ($cause !== NULL && (!is_string($cause) || !isset(self::causes()[$cause]))) {
      $this->refuse($this->t('The cause could not be read.'));
    }
    return $cause;
  }

  /**
   * Check a death that is reported on the daily round.
   *
   * The report may not be refused for a band that can't be found, because it is
   * all that is known about the bird. So those bands are given back, and also
   * the ones of birds that the user may not change. Taking the wrong bird off
   * record is worse than an open problem, so a number without a color counts
   * only if exactly one bird in the flock has it.
   *
   * @param string $text
   *   The bands as they were typed.
   * @param \Drupal\asset\Entity\AssetInterface $flock
   *   The flock it was reported for.
   * @param string $note
   *   What was seen.
   * @param array $entered
   *   What was entered already, keyed by bird ID.
   * @param int $now
   *   The time of the round.
   * @param string $cause
   *   A key of causes(), or blank.
   *
   * @return array
   *   What saveDeath() takes, or NULL if no bird was found, and a list of the
   *   other bands.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   *   If a bird is entered twice.
   */
  public function checkDeath(string $text, AssetInterface $flock, string $note, array &$entered, int $now, string $cause = ''): array {
    try {
      $bands = $this->bands($text);
    }
    catch (InvalidRoundException) {
      return [NULL, [$text]];
    }
    $banded = $this->register->banded();
    $members = $this->register->members($flock, $now, $now);
    $own = array_filter($banded, fn (AssetInterface $bird) => isset($members[$bird->id()]));
    $birds = [];
    $unknown = [];
    foreach ($bands as $key => $band) {
      $matches = $this->named($key, $own) ?: $this->named($key, $banded) ?: $this->numbered($key, $own);
      $bird = count($matches) === 1 ? reset($matches) : NULL;
      if ($bird?->access('update', $this->currentUser)) {
        $birds[$bird->id()] = $bird;
      }
      else {
        $unknown[] = $band;
      }
    }
    return [$birds ? ['cause' => $cause ?: NULL] + $this->checkChange($birds, 'died', NULL, $now, $note, $entered, $now) : NULL, $unknown];
  }

  /**
   * Save a death that checkDeath() found the birds for.
   */
  public function saveDeath(array $change): LogInterface {
    return $this->saveChange($change);
  }

  /**
   * Check a death without a band that is reported on the daily round.
   *
   * @return array|null
   *   What saveUnbandedDeath() takes, or NULL if the flock has no birds without
   *   bands on record. The number is at most what is on record.
   */
  public function checkUnbandedDeath(AssetInterface $flock, int $number, string $note, array &$taken, int $now, string $cause = ''): ?array {
    $data = $this->register->flockCounts($this->time->getCurrentTime())[$flock->id()] ?? NULL;
    $left = $data ? $data['number'] - ($taken[$flock->id()] ?? 0) : 0;
    if ($left < 1 || !$data['young']->access('update', $this->currentUser)) {
      return NULL;
    }
    $number = min($number, $left);
    $taken[$flock->id()] = ($taken[$flock->id()] ?? 0) + $number;
    return ['birds' => $data['young'], 'number' => $number, 'timestamp' => $now, 'note' => $note, 'cause' => $cause ?: NULL];
  }

  /**
   * Save a death that checkUnbandedDeath() found the birds for.
   */
  public function saveUnbandedDeath(array $death): LogInterface {
    ['birds' => $birds, 'number' => $number] = $death;
    return $this->saveLog(RoundEditor::UNBANDED . " $number of {$birds->label()}", [$birds], $death['timestamp'], [
      'quantity' => [$this->adjust('Died', $number, $birds, 'decrement')],
      'notes' => ['value' => $death['note'], 'format' => 'default'],
      self::CAUSE => $death['cause'],
    ]);
  }

  /**
   * Check that some birds can be changed.
   */
  protected function checkChange(array $birds, string $what, ?AssetInterface $flock, int $timestamp, string $note, array &$entered, int $now, string $why = ''): array {
    $times = [$timestamp];
    foreach ($birds as $id => $bird) {
      if (!$bird->access('update', $this->currentUser)) {
        $this->refuse($this->t('You may not change @bird.', ['@bird' => $bird->label()]));
      }
      if (isset($entered[$id])) {
        $this->refuse($this->t('@bird is entered twice.', ['@bird' => $bird->label()]));
      }
      $entered[$id] = $what;
      $times[] = $this->afterLastMove($bird, $timestamp, $now);
    }
    $timestamp = max($times);
    $held = $what === 'sold' ? $this->sales->birdHolds($birds, Holds::day($timestamp)) : [];
    $this->refuseHeld($held, $why);
    return ['birds' => $birds, 'what' => $what, 'flock' => $flock, 'timestamp' => $timestamp, 'note' => $note, 'held' => $held];
  }

  /**
   * Make sure that a change comes after the last change of flock or place.
   *
   * Otherwise the animal would stay where that last change put it. An earlier
   * day that was chosen is refused. The time of entry can only be earlier when
   * the clocks of two devices differ, so that is corrected.
   */
  protected function afterLastMove(AssetInterface $animal, int $timestamp, int $now, array $fields = self::MOVES): int {
    $last = $this->lastMove($animal, $fields);
    if ($timestamp >= $last) {
      return $timestamp;
    }
    if ($timestamp !== $now) {
      $this->refuse($this->t('That date is before @animal was put where it is now.', ['@animal' => $animal->label()]));
    }
    return $last;
  }

  /**
   * Get when an animal was last put in a flock or a place, or taken out of one.
   */
  protected function lastMove(AssetInterface $animal, array $fields = self::MOVES): int {
    $storage = $this->entityTypeManager->getStorage('log');
    $query = $storage->getQuery()->accessCheck(FALSE);
    $any = $query->orConditionGroup();
    foreach ($fields as $field) {
      $any->condition($field, 1);
    }
    $ids = $query
      ->condition($any)
      ->condition('status', 'done')
      ->condition('asset.target_id', $animal->id())
      ->condition('timestamp', $this->time->getCurrentTime(), '<=')
      ->sort('timestamp', 'DESC')
      ->range(0, 1)
      ->execute();
    return $ids ? (int) $storage->load(reset($ids))->get('timestamp')->value : 0;
  }

  /**
   * Save what happened to some birds.
   *
   * A bird that leaves is archived, and the same log takes it out of its flock.
   */
  protected function saveChange(array $change): LogInterface {
    ['birds' => $birds, 'what' => $what, 'flock' => $flock] = $change;
    foreach ($birds as $bird) {
      if ((bool) $bird->get('archived')->value !== ($what !== 'moved')) {
        $bird->set('archived', $what !== 'moved');
        $this->validateAndSave($bird);
      }
    }
    $title = $what === 'moved' ? "Moved to {$flock->label()}" : self::FATES[$what];
    $name = "$title: " . $this->names($birds);
    $values = [
      'is_group_assignment' => TRUE,
      'group' => $flock ? [$flock] : [],
      'quantity' => [$this->countQuantity($what === 'moved' ? 'Moved' : self::FATES[$what], count($birds), 'birds')],
    ] + $this->register->follow($birds, $flock, $change['timestamp']);
    if ($what === 'sold') {
      return $this->saveSale($name, array_values($birds), $change['timestamp'], ['sale_item' => 'birds'] + $values, ($change['sale'] ?? []) + ['note' => $change['note']]);
    }
    return $this->saveLog($name, array_values($birds), $change['timestamp'], $values + [
      'notes' => ['value' => $change['note'], 'format' => 'default'],
      self::CAUSE => $change['cause'] ?? NULL,
    ]);
  }

  /**
   * Name one bird, or the bands of several.
   */
  protected function names(array $birds): string {
    return count($birds) === 1 ? (string) reset($birds)->label() : count($birds) . ' birds, bands ' . $this->listed($this->bandsOf($birds));
  }

  /**
   * Refuse to sell something on hold, unless the user says why.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup[] $held
   *   What is on hold.
   * @param string $why
   *   The reason, or blank.
   */
  protected function refuseHeld(array $held, string $why): void {
    if ($held && $why === '') {
      $this->refuse($this->t('On hold because of medicine: @held. If it is sold anyway, say why under “Sell something on hold” on the Sales form.', [
        '@held' => $this->listed(array_map(strval(...), $held), 3),
      ]));
    }
  }

  /**
   * Save something that was sold or promised.
   *
   * @param string $name
   *   What it was.
   * @param \Drupal\asset\Entity\AssetInterface[] $assets
   *   The birds, or the flock that laid the eggs.
   * @param int $timestamp
   *   When it was sold.
   * @param array $values
   *   Other values of the log.
   * @param array $sale
   *   Can have the keys buyer, price, note, held, why, promise (the day it is
   *   promised for) and log (the promise that is handed over now).
   */
  protected function saveSale(string $name, array $assets, int $timestamp, array $values, array $sale): LogInterface {
    $buyer = $sale['buyer'] ?? '';
    $price = $sale['price'] ?? NULL;
    if ($price !== NULL) {
      $values['quantity'][] = $this->moneyQuantity(Sales::PRICE, $price);
    }
    $promise = $sale['promise'] ?? NULL;
    $notes = array_filter([
      $sale['note'] ?? '',
      ($sale['held'] ?? []) ? ($promise === NULL ? 'Sold' : 'Promised') . " on hold: {$sale['why']}\n\nOn hold: " . implode('; ', array_map(fn ($line) => Html::decodeEntities((string) $line), $sale['held'])) : '',
    ], fn (string $note) => $note !== '');
    $values += [
      'type' => Sales::TYPE,
      'name' => $this->trimString($name . ($buyer === '' ? '' : " to $buyer") . ($price === NULL ? '' : ", {$this->units->symbol()}$price"), 255),
      'timestamp' => $promise === NULL ? $timestamp : (int) strtotime("$promise 12:00"),
      'status' => $promise === NULL ? 'done' : 'pending',
      'asset' => $assets,
      'buyer' => $buyer,
      'notes' => ['value' => implode("\n\n", $notes), 'format' => 'default'],
    ];
    $log = $sale['log'] ?? NULL;
    if (!$log) {
      return $this->createLog($values);
    }
    unset($values['type']);
    $promised = $log->get('quantity')->referencedEntities();
    foreach ($values as $field => $value) {
      $log->set($field, $value);
    }
    $this->validateAndSave($log);
    // Otherwise the promised amounts would count along with the sold ones.
    $this->entityTypeManager->getStorage('quantity')->delete($promised);
    return $log;
  }

  /**
   * Check what was entered for a group of young.
   */
  protected function validateYoung(int|string $id, array $values, array $banded, array &$new, int $now): array {
    $young = $this->entityTypeManager->getStorage('asset')->load($id);
    if (!$young instanceof AssetInterface || $young->bundle() !== 'animal' || !$young->access('update', $this->currentUser)) {
      $this->refuse($this->t('Some of these young no longer exist, or you may not change them.'));
    }
    $name = (string) $young->label();
    $data = $this->register->read($young, $this->time->getCurrentTime());
    if ($young->get('archived')->value || BirdRegister::band($young) !== NULL || $data['number'] < 1) {
      $this->refuse($this->t('There are none left without bands in @young.', ['@young' => $name]));
    }
    $timestamp = $this->date($values['date'] ?? NULL, $now, $name);
    $hatched = (int) $young->get('birthdate')->value;
    if ($hatched && EggBatches::days($hatched, $timestamp) < 0) {
      $this->refuse($this->t('The date for @young is before they hatched.', ['@young' => $name]));
    }
    if ($data['general']) {
      // The birds were there before their number was entered.
      if (isset($values['bands']) || isset($values['to']) || isset($values['answer'])) {
        $this->refuse($this->t('To band birds of @flock, use “Add banded birds”.', ['@flock' => $data['flock']->label()]));
      }
    }
    else {
      $timestamp = $this->afterLastMove($young, $timestamp, $now);
    }

    $steps = [
      'data' => $data,
      'bands' => isset($values['bands']) ? $this->newBands($values['bands'], $values['color'] ?? NULL, $banded, $new) : [],
      'sex' => $this->sex($values['sex'] ?? NULL),
      'flock' => NULL,
      'died' => (int) $this->number($values['died'] ?? NULL, $name, 'Died'),
      'cause' => $this->cause($values),
      'sold' => (int) $this->number($values['sold'] ?? NULL, $name, 'Sold without bands'),
      'to' => NULL,
      'to_flock' => NULL,
      'number' => 0,
      'answer' => $values['answer'] ?? NULL,
      'timestamp' => $timestamp,
      'now' => $now,
    ];
    if ($steps['bands']) {
      $steps['flock'] = isset($values['flock']) ? $this->flock($values['flock']) : $this->defaultFlock($data, $now);
      if (!$steps['flock']) {
        $this->refuse($this->t('Choose the flock for the birds you banded.'));
      }
    }
    elseif (isset($values['flock']) || isset($values['sex']) || isset($values['color'])) {
      $this->refuse($this->t('Enter the bands for @young.', ['@young' => $name]));
    }

    $left = $data['number'] - count($steps['bands']) - $steps['died'] - $steps['sold'];
    if ($left < 0) {
      $this->refuse($this->t('That is more birds than @young has without bands, which is @number.', ['@young' => $name, '@number' => $data['number']]));
    }

    if (isset($values['to'])) {
      [$steps['to'], $flock_id] = explode(':', is_string($values['to']) ? $values['to'] : '', 2) + [1 => NULL];
      if (!in_array($steps['to'], ['brooder', 'outside'], TRUE)) {
        $this->refuse($this->t('Where @young moved could not be read.', ['@young' => $name]));
      }
      $steps['to_flock'] = $flock_id === NULL ? NULL : $this->flock($flock_id);
      $steps['number'] = $this->number($values['number'] ?? NULL, $name, 'How many moved') ?? $left;
      if ($steps['number'] < 1 || $steps['number'] > $left) {
        $this->refuse($this->t('@young has @left birds left to move.', ['@young' => $name, '@left' => $left]));
      }
    }
    elseif (isset($values['number'])) {
      $this->refuse($this->t('Choose where @young moved.', ['@young' => $name]));
    }

    if (!in_array($steps['answer'], [NULL, 'later', 'never'], TRUE)) {
      $this->refuse($this->t('The answer about banding @young could not be read.', ['@young' => $name]));
    }
    if ($steps['answer'] && $steps['to'] && $steps['number'] < $left) {
      $this->refuse($this->t('Only some of @young moved. Save that first, and then answer about banding for each part.', ['@young' => $name]));
    }
    $steps['held'] = $steps['sold'] ? $this->sales->birdHolds([$young], Holds::day($timestamp)) : [];
    $this->refuseHeld($steps['held'], $this->text($values, 'why', 1000));
    if (!$steps['bands'] && !$steps['died'] && !$steps['sold'] && !$steps['to'] && !$steps['answer']) {
      $this->refuse($this->t('Enter what you did with @young, not only the date.', ['@young' => $name]));
    }
    return $steps + ['left' => $left];
  }

  /**
   * Find the flock for young that get bands, if none was chosen.
   *
   * That is the flock they are in, or else the one their parents are in. For a
   * goose pair, that is the geese and not the pair.
   */
  public function defaultFlock(array $data, int $now): ?AssetInterface {
    if ($data['flock']) {
      return $data['flock'];
    }
    foreach ($data['young']->get('parent')->referencedEntities() as $parent) {
      $flocks = $parent->bundle() === 'egg_batch' ? $parent->get('parent')->referencedEntities() : [$parent];
      foreach ($flocks as $flock) {
        if ($flock->bundle() === 'group') {
          $flock = $this->register->flock($flock, $now) ?? $flock;
          return $flock->get('archived')->value ? NULL : $flock;
        }
      }
    }
    return NULL;
  }

  /**
   * Save what was entered for a group of young.
   *
   * With U young, k banded, d dead and s sold, U − k − d − s are left. If only
   * m of those move, they get their own record, and U − k − d − s − m stay.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs.
   */
  protected function saveYoung(array $steps): array {
    ['data' => $data, 'timestamp' => $timestamp, 'left' => $left, 'number' => $number] = $steps;
    $young = $data['young'];
    $logs = [];

    if ($steps['bands']) {
      $logs[] = $this->saveBirds([
        'bands' => $steps['bands'],
        'breed' => $young->get('animal_type')->entity,
        'sex' => $steps['sex'],
        'flock' => $steps['flock'],
        'timestamp' => $timestamp,
        'birthdate' => $young->get('birthdate')->value,
        'parent' => $young->get('parent')->referencedEntities(),
        'young' => $young,
        // They stay where the young are, unless they go to another flock.
        'place' => $data['flock']?->id() === $steps['flock']->id() ? $this->register->follow([$young], $young, $timestamp) : [],
      ]);
    }
    if ($steps['died']) {
      $logs[] = $this->saveUnbandedDeath(['birds' => $young, 'number' => $steps['died'], 'timestamp' => $timestamp, 'note' => '', 'cause' => $steps['cause']]);
    }
    if ($steps['sold']) {
      $logs[] = $this->saveSale($steps['name'] ?? "Sold {$steps['sold']} of {$young->label()}", [$young], $timestamp, [
        'sale_item' => $data['general'] ? 'birds' : 'young',
        'quantity' => [$this->adjust(Sales::BIRDS, $steps['sold'], $young, 'decrement')],
      ], $steps['sale'] ?? []);
    }
    if ($data['general']) {
      // A flock can get birds without bands again, so its record stays.
      return $logs;
    }
    if ($left === 0) {
      $this->finishYoung($data, $timestamp);
      return $logs;
    }

    $moved = $data;
    if ($steps['to']) {
      $logs[] = $this->saveMove($steps, $moved);
    }
    // A move to the outside asks about banding right away, even after "Not
    // yet", but not after "Not banding these".
    $goes_out = $steps['to'] === 'outside' && $data['stage'] !== 'outside';
    if ($steps['answer'] === 'later') {
      $again = $this->register->daysLater($steps['now'], $this->register->setting('band_again_days'));
      $logs[] = $this->remind($moved, $again);
    }
    elseif ($steps['answer'] === 'never') {
      $logs[] = $this->remind($moved, $steps['now'], 'abandoned');
    }
    elseif ($goes_out && !$data['stopped']) {
      $this->remind($moved, $steps['now']);
    }
    elseif ($number && $number < $left && ($data['due'] || $data['stopped'])) {
      // The birds that were split off keep the same date or answer.
      $this->remind($moved, $data['due'] ?? $steps['now'], $data['stopped'] ? 'abandoned' : 'pending');
    }
    return $logs;
  }

  /**
   * Move young, and split them if only some of them moved.
   *
   * @param array $steps
   *   What was entered.
   * @param array $moved
   *   Set to the data of the young that moved.
   */
  protected function saveMove(array $steps, array &$moved): LogInterface {
    ['data' => $data, 'to' => $to, 'to_flock' => $flock, 'number' => $number, 'timestamp' => $timestamp] = $steps;
    $from = $young = $data['young'];
    $quantities = [];
    if ($number < $steps['left']) {
      $young = Asset::create([
        'type' => 'animal',
        'name' => $this->trimString("{$from->label()}, $to " . date('M j', $timestamp), 255),
        'animal_type' => $from->get('animal_type')->entity,
        'birthdate' => $from->get('birthdate')->value,
        'parent' => $from->get('parent')->referencedEntities(),
      ]);
      $this->validateAndSave($young);
      $quantities = [
        $this->adjust('Split off', $number, $from, 'decrement'),
        $this->adjust('Moved', $number, $young, 'increment'),
      ];
      $moved = ['young' => $young, 'reminder' => NULL];
    }
    $place = $steps['place'] ?? NULL;
    $where = match (TRUE) {
      $place !== NULL => "to {$place->label()}",
      $to === 'brooder' => 'to the brooder',
      default => 'outside',
    };
    if ($flock && $to === 'outside' && (!$place || $flock->id() !== $data['flock']?->id())) {
      $where .= " with {$flock->label()}";
    }
    return $this->createStageLog($young, $to, $flock, $timestamp, "Moved $number $where: {$from->label()}", $quantities, $place
      ? ['is_movement' => TRUE, 'location' => [$place], 'notes' => ['value' => $steps['note'] ?? '', 'format' => 'default']]
      : $this->register->follow([$young], $flock, $timestamp));
  }

  /**
   * Set when to ask about banding again, or stop asking.
   */
  protected function remind(array $data, int $due, string $status = 'pending'): LogInterface {
    $log = $data['reminder'];
    if (!$log) {
      return $this->createBandReminder($data['young'], $due, $status);
    }
    $log->set('timestamp', $due);
    $log->set('status', $status);
    $this->validateAndSave($log);
    return $log;
  }

  /**
   * Close the record of young when none are left without a band.
   */
  protected function finishYoung(array $data, int $timestamp): void {
    $young = $data['young'];
    $log = $data['reminder'] ?? $this->createBandReminder($young, $timestamp);
    $log->set('name', $this->trimString(self::FINISHED . " {$young->label()}", 255));
    // This log is older than the one that put them in a flock, so it needs a
    // later time to count as the last.
    $log->set('timestamp', max($timestamp, ($last = $this->lastMove($young)) ? $last + 1 : 0));
    $log->set('status', 'done');
    $log->set('is_group_assignment', TRUE);
    $log->set('group', []);
    foreach ($this->register->follow([$young], NULL, $timestamp) as $field => $value) {
      $log->set($field, $value);
    }
    $this->validateAndSave($log);
    $young->set('archived', TRUE);
    $this->validateAndSave($young);
  }

  /**
   * Check birds that the farm already has.
   */
  protected function validateAdd(array $values, array $banded, array &$new, array $young, int $now): array {
    $bands = $this->newBands($values['bands'] ?? '', $values['color'] ?? NULL, $banded, $new);
    $breed = $values['other'] ?? $values['breed'] ?? NULL;
    if (!is_string($breed)) {
      $this->refuse($this->t('Choose the breed of the birds.'));
    }
    if (!isset($values['flock'])) {
      $this->refuse($this->t('Choose the flock of the birds.'));
    }
    $flock = $this->flock($values['flock']);
    return [
      'bands' => $bands,
      'breed' => trim($breed),
      'sex' => $this->sex($values['sex'] ?? NULL),
      'flock' => $flock,
      'timestamp' => $now,
      'young' => $this->countedIn($flock, $values['counted'] ?? NULL, count($bands), $young, $now),
    ];
  }

  /**
   * Find the head count that banded birds come out of, if they are in it.
   *
   * With B banded birds and U without bands in a flock, banding k that were
   * counted gives (B + k) + (U − k), which is the same number of birds. Banding
   * k that weren't counted gives k more. Only the user knows which it is.
   *
   * @param \Drupal\asset\Entity\AssetInterface $flock
   *   The flock of the birds.
   * @param mixed $counted
   *   The answer, which is yes, no or NULL.
   * @param int $number
   *   How many are banded.
   * @param array $young
   *   What else is entered, from validateYoung().
   * @param int $now
   *   The time of the entry.
   */
  protected function countedIn(AssetInterface $flock, mixed $counted, int $number, array $young, int $now): ?AssetInterface {
    if (!in_array($counted, [NULL, 'yes', 'no'], TRUE)) {
      $this->refuse($this->t('The answer about birds that were counted could not be read.'));
    }
    $data = $this->register->flockCounts($this->time->getCurrentTime())[$flock->id()] ?? NULL;
    $left = $data['number'] ?? 0;
    foreach ($young as $steps) {
      $left = $data && $steps['data']['young']->id() === $data['young']->id() ? $steps['left'] : $left;
    }
    $names = ['@flock' => $flock->label(), '@number' => $left];
    if ($counted === NULL && $left > 0) {
      $this->refuse($this->t('@flock has @number birds without bands on record. Choose if the birds you banded are among them.', $names));
    }
    if ($counted !== 'yes') {
      return NULL;
    }
    if ($number > $left) {
      $this->refuse($this->t('That is more birds than @flock has without bands, which is @number. Enter how many birds it has on the Flocks form first.', $names));
    }
    return $data['young'];
  }

  /**
   * Check birds without bands that are added to a flock.
   */
  protected function validateUnbanded(array $values, int $now): array {
    if (!isset($values['flock'])) {
      $this->refuse($this->t('Choose the flock of the birds without bands.'));
    }
    $flock = $this->flock($values['flock']);
    $number = $this->number($values['number'] ?? NULL, (string) $flock->label(), 'How many')
      ?: $this->refuse($this->t('Enter how many birds without bands you add to @flock.', ['@flock' => $flock->label()]));
    return ['flock' => $flock, 'number' => $number, 'timestamp' => $now];
  }

  /**
   * Add birds without bands to the head count of a flock.
   */
  protected function saveUnbanded(array $values): LogInterface {
    ['flock' => $flock, 'number' => $number, 'timestamp' => $timestamp] = $values;
    $data = $this->register->flockCounts($this->time->getCurrentTime())[$flock->id()] ?? NULL;
    $birds = $data['young'] ?? $this->createFlockCount($flock);
    return $this->saveLog("Added $number without bands: {$flock->label()}", [$birds], $timestamp, [
      'quantity' => [$this->adjust('Added', $number, $birds, 'increment')],
    ] + ($data ? [] : ['is_group_assignment' => TRUE, 'group' => [$flock]]));
  }

  /**
   * Check how many birds some flocks have in all.
   *
   * With T birds in all, of which R are on record as banded birds or young, or
   * in flocks inside this one, T − R is the head count of the others. The
   * numbers of the flocks inside are worked out first, because they change R.
   */
  protected function validateCounts(array $values, int $now): array {
    $totals = [];
    foreach ($values as $id => $value) {
      $flock = $this->flock($id);
      if (($total = $this->number($value, (string) $flock->label(), 'The number of birds')) !== NULL) {
        $totals[$id] = ['flock' => $flock, 'total' => $total, 'inside' => $this->register->inside($flock, $now)];
      }
    }
    uasort($totals, fn (array $a, array $b) => count($a['inside']) <=> count($b['inside']));
    $counts = $totals ? $this->register->flockCounts($now) : [];
    $changes = [];
    foreach ($totals as $id => ['flock' => $flock, 'total' => $total, 'inside' => $inside]) {
      $old = $counts[$id]['number'] ?? 0;
      $others = array_sum($this->register->total($flock, $now, $now)) - $old;
      foreach ($inside as $member) {
        $others += $changes[$member->id()] ?? 0;
      }
      if ($total < $others) {
        $this->refuse($this->t('@flock has @others birds on record that are banded, young or in a flock inside it, so it can’t have @total in all. If some are gone, enter that on the Birds form.', [
          '@flock' => $flock->label(),
          '@others' => $others,
          '@total' => $total,
        ]));
      }
      $changes[$id] = $total - $others - $old;
      $totals[$id] += ['number' => $total - $others, 'timestamp' => $now, 'birds' => $counts[$id]['young'] ?? NULL];
    }
    return $totals;
  }

  /**
   * Save how many birds a flock has.
   */
  protected function saveCount(array $count): LogInterface {
    ['flock' => $flock, 'total' => $total, 'number' => $number, 'timestamp' => $timestamp, 'birds' => $birds] = $count;
    if (!$birds && $number) {
      $birds = $this->createFlockCount($flock);
      $this->saveLog("Birds without bands: {$flock->label()}", [$birds], $timestamp, [
        'is_group_assignment' => TRUE,
        'group' => [$flock],
      ]);
    }
    return $this->saveLog("Birds in {$flock->label()}: $total", [$flock], $timestamp, [
      'quick' => [BirdRegister::COUNT],
      'quantity' => [
        $this->countQuantity('Birds in all', $total, 'birds'),
        ...($birds ? [$this->adjust('Birds without bands', $number, $birds, 'reset')] : []),
      ],
    ]);
  }

  /**
   * Create the record that keeps the head count of birds without bands.
   */
  protected function createFlockCount(AssetInterface $flock, string $detail = ''): AssetInterface {
    $birds = Asset::create([
      'type' => 'animal',
      'name' => $this->trimString("{$flock->label()} without bands" . ($detail === '' ? '' : ", $detail"), 255),
      // An animal needs a breed, and a flock can have several.
      'animal_type' => $this->createOrLoadTerm('Mixed', 'animal_type'),
    ]);
    $this->validateAndSave($birds);
    return $birds;
  }

  /**
   * Create a record for each band, and put the birds in their flock.
   */
  protected function saveBirds(array $values): LogInterface {
    $breed = is_string($values['breed']) ? $this->createOrLoadTerm($values['breed'], 'animal_type') : $values['breed'];
    $young = $values['young'] ?? NULL;
    $birds = [];
    foreach ($values['bands'] as $band) {
      $bird = Asset::create([
        'type' => 'animal',
        'name' => $this->trimString("{$breed?->label()} $band", 255),
        'animal_type' => $breed,
        'id_tag' => [['id' => $band, 'type' => 'leg_band', 'location' => '']],
        'sex' => $values['sex'],
        'birthdate' => $values['birthdate'] ?? NULL,
        'parent' => $values['parent'] ?? [],
      ]);
      $this->validateAndSave($bird);
      $birds[] = $bird;
    }
    $number = count($birds);
    $name = $young ? "Banded $number: {$young->label()}" : "Added $number: {$breed?->label()}";
    return $this->saveLog("$name, bands " . $this->listed($values['bands']), $birds, $values['timestamp'], [
      'is_group_assignment' => TRUE,
      'group' => [$values['flock']],
      'quantity' => [$young ? $this->adjust('Banded', $number, $young, 'decrement') : $this->countQuantity('Added', $number, 'birds')],
    ] + ($values['place'] ?? []));
  }

  /**
   * Create a quantity that changes a head count.
   */
  protected function adjust(string $label, int $number, AssetInterface $young, string $adjustment): QuantityInterface {
    return $this->countQuantity($label, $number, 'birds', [
      'inventory_adjustment' => $adjustment,
      'inventory_asset' => $young,
    ]);
  }

  /**
   * Save an observation.
   */
  protected function saveLog(string $name, array $assets, int $timestamp, array $values): LogInterface {
    return $this->createLog($values + [
      'type' => 'observation',
      'name' => $this->trimString($name, 255),
      'timestamp' => $timestamp,
      'asset' => $assets,
    ]);
  }

}
