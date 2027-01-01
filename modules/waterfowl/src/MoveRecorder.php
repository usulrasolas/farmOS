<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\farm_structure\FarmStructureHelper;
use Drupal\log\Entity\LogInterface;

/**
 * Saves moves of flocks and birds to another place, another flock, or both.
 *
 * An entry looks like this:
 * @code
 * [
 *   'id' => 'a UUID that is new for each entry',
 *   'timestamp' => 1767052800,
 *   'move' => [
 *     'who' => 'flock:(ID) or young:(ID)',
 *     'number' => '10',
 *     'stage' => 'brooder or outside',
 *     'bands' => '17, 20 to 23',
 *     'color' => 'Red',
 *     'place' => (location asset ID),
 *     'new_place' => 'the name of a place that is not on record',
 *     'join' => 'stay, own or flock:(ID)',
 *     'bring' => '1',
 *     'home' => '1',
 *     'date' => '2027-03-08',
 *     'note' => 'Why',
 *   ],
 * ]
 * @endcode
 *
 * Either "who" or "bands" says who moved. "young" is any head count of birds
 * without bands, "number" is how many of them, and "stage" is only for those
 * that are young. "bring", "home" and the answer "own" are for a flock.
 */
class MoveRecorder extends BirdRecorder {

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    Units $units,
    BirdRegister $register,
    Sales $sales,
    protected Places $places,
    protected GroupMembershipInterface $groupMembership,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time, $units, $register, $sales);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return 'move';
  }

  /**
   * {@inheritdoc}
   */
  public function record(array $entry): array {
    return $this->saveOnce($this->checkId($entry), function () use ($entry) {
      $move = $this->validate($entry);
      if ($move['place']?->isNew()) {
        $this->validateAndSave($move['place']);
      }
      return match ($move['kind']) {
        'flock' => $this->saveFlock($move),
        'count' => $this->saveCountMove($move),
        'young' => $this->saveYoung($move['steps'] + ['place' => $move['place'], 'note' => $move['note']]),
        default => [$this->saveBanded($move)],
      };
    });
  }

  /**
   * Check an entry.
   *
   * @return array
   *   An array with the keys kind (flock, young, count or banded), place, join
   *   (the flock to join, or NULL), note, timestamp, and what that kind needs.
   */
  public function validate(array $entry): array {
    $now = $this->checkTime($entry);
    $values = array_filter(is_array($entry['move'] ?? NULL) ? $entry['move'] : [], $this->isFilled(...));
    if (!$values) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    [$kind, $id] = $this->who($values);
    $birds = NULL;
    if ($kind === 'young') {
      $young = $this->entityTypeManager->getStorage('asset')->load($id);
      if ($young instanceof AssetInterface && $this->register->isFlockCount($young, $this->time->getCurrentTime())) {
        $birds = $young;
      }
    }
    $place = $this->place($values);
    $answer = $values['join'] ?? NULL;
    if (!is_string($answer ?? '') || ($answer !== NULL && !in_array($answer, ['stay', 'own'], TRUE) && !str_starts_with($answer, 'flock:'))) {
      $this->refuse($this->t('Whether they join a flock could not be read.'));
    }
    $join = $answer !== NULL && str_starts_with($answer, 'flock:') ? $this->flock(substr($answer, 6)) : NULL;
    if (!$place && !$join && $answer !== 'own') {
      $this->refuse($this->t('Choose the place they go to.'));
    }
    foreach ($kind === 'flock' ? ['number', 'stage'] : ['bring', 'home'] as $key) {
      // The page hides these, so they are left from an earlier choice.
      unset($values[$key]);
    }
    if ($kind !== 'flock' && $answer === 'own') {
      $this->refuse($this->t('Only a flock can become a flock of its own. Add a flock for these birds first, and then choose it.'));
    }
    $move = [
      'kind' => $kind,
      'place' => $place,
      'join' => $join,
      'note' => $this->text($values, 'note'),
    ];
    if ($birds) {
      return ['kind' => 'count'] + $move + $this->validateCountMove($birds, $move, $values, $answer, $now);
    }
    return $move + match ($kind) {
      'flock' => $this->validateFlock($this->flock($id), $move, $values, $answer, $now),
      'young' => $this->validateYoungMove($id, $move, $values, $answer, $now),
      default => $this->validateBanded($move, $values, $answer, $now),
    };
  }

  /**
   * Read who moved.
   *
   * @return array
   *   The kind and the asset ID, which is blank for banded birds.
   */
  protected function who(array $values): array {
    if (isset($values['bands'])) {
      if (isset($values['who'])) {
        $this->refuse($this->t('Pick who moved from the list, or enter band numbers, but not both.'));
      }
      return ['banded', ''];
    }
    if (!isset($values['who'])) {
      $this->refuse($this->t('Choose who moved, or enter their bands.'));
    }
    $who = is_string($values['who']) ? explode(':', $values['who'], 2) : [];
    if (count($who) !== 2 || !in_array($who[0], ['flock', 'young'], TRUE)) {
      $this->refuse($this->t('Who moved could not be read.'));
    }
    return $who;
  }

  /**
   * Find the place they went to, or make a new one that isn't saved yet.
   */
  protected function place(array $values): ?AssetInterface {
    $places = $this->places->load();
    if (isset($values['new_place'])) {
      if (isset($values['place'])) {
        $this->refuse($this->t('Pick a place from the list, or type a new one, but not both.'));
      }
      $name = trim((string) preg_replace('/\s+/u', ' ', $this->text($values, 'new_place', 100)));
      foreach ($places as $place) {
        if (mb_strtolower((string) $place->label()) === mb_strtolower($name)) {
          $this->refuse($this->t('There is already a place called @name. Pick it from the list.', ['@name' => $place->label()]));
        }
      }
      if (!$this->entityTypeManager->getAccessControlHandler('asset')->createAccess('structure', $this->currentUser)) {
        $this->refuse($this->t('You may not add places. Pick one from the list.'));
      }
      // The types can be changed in the settings, so "other" can be gone.
      $types = array_keys(FarmStructureHelper::structureTypeOptions());
      if (!$types) {
        $this->refuse($this->t('A new place needs a structure type, and there are none. Add one in the farmOS settings, or pick a place from the list.'));
      }
      return Asset::create([
        'type' => 'structure',
        'structure_type' => in_array('other', $types, TRUE) ? 'other' : reset($types),
        'name' => $name,
        'is_location' => TRUE,
        'is_fixed' => TRUE,
      ]);
    }
    if (!isset($values['place'])) {
      return NULL;
    }
    return (is_scalar($values['place']) ? $places[$values['place']] ?? NULL : NULL)
      ?? $this->refuse($this->t('That place is no longer on record, or you may not see it. Reload the page.'));
  }

  /**
   * Refuse a move to another flock's place without an answer about joining it.
   *
   * @param \Drupal\asset\Entity\AssetInterface[] $movers
   *   The birds or the flock.
   * @param array $move
   *   What was entered.
   * @param string|null $answer
   *   The answer.
   * @param int $timestamp
   *   When they moved.
   */
  protected function checkAnswer(array $movers, array $move, ?string $answer, int $timestamp): void {
    if ($answer !== NULL || !$move['place'] || $move['place']->isNew()) {
      return;
    }
    $hosts = $this->places->hosts($move['place'], $timestamp);
    foreach ($movers as $mover) {
      // Those that come home don't have to join.
      if ($hosts && !array_intersect_key($this->places->flocks($mover, $timestamp), $hosts)) {
        $this->refuse($this->t('@place belongs to @flocks. Say whether @mover joins that flock or not.', [
          '@place' => $move['place']->label(),
          '@flocks' => $this->listed(array_map(fn (AssetInterface $flock) => (string) $flock->label(), $hosts)),
          '@mover' => $mover->label(),
        ]));
      }
    }
  }

  /**
   * Check a move of banded birds.
   */
  protected function validateBanded(array $move, array $values, ?string $answer, int $now): array {
    $bands = $this->bands($values['bands'], $values['color'] ?? NULL);
    $banded = $this->register->banded();
    // A bird that left before can come back.
    [$birds, $unknown] = $this->find($bands, $banded, $this->register->banded(TRUE));
    if ($unknown) {
      $this->refuse($this->t('Not on record: @bands.', ['@bands' => $this->listed($unknown)]));
    }
    $entered = [];
    $timestamp = $this->date($values['date'] ?? NULL, $now, 'these birds');
    ['timestamp' => $timestamp] = $this->checkChange($birds, 'moved', $move['join'], $timestamp, '', $entered, $now);
    foreach ($birds as $bird) {
      if (!$move['join'] && ($bird->get('archived')->value || !$this->register->flock($bird, $timestamp))) {
        $this->refuse($this->t('@bird isn’t in a flock now. Choose the flock it joins.', ['@bird' => $bird->label()]));
      }
    }
    $this->checkAnswer($birds, $move, $answer, $timestamp);
    return ['birds' => $birds, 'timestamp' => $timestamp];
  }

  /**
   * Save a move of banded birds.
   */
  protected function saveBanded(array $move): LogInterface {
    ['birds' => $birds, 'place' => $place, 'timestamp' => $timestamp] = $move;
    $join = $move['join'];
    // Birds of a pair inside the flock are in it already, and stay in the pair.
    if ($join && !array_filter($birds, fn (AssetInterface $bird) => $bird->get('archived')->value || !isset($this->places->flocks($bird, $timestamp)[$join->id()]))) {
      $join = NULL;
    }
    foreach ($birds as $bird) {
      if ($bird->get('archived')->value) {
        $bird->set('archived', FALSE);
        $this->validateAndSave($bird);
      }
    }
    $where = $place ? $place->label() . ($join ? ", into {$join->label()}" : '') : $move['join']->label();
    $values = [
      'quantity' => [$this->countQuantity('Moved', count($birds), 'birds')],
      'notes' => ['value' => $move['note'], 'format' => 'default'],
    ];
    if ($join) {
      $values += ['is_group_assignment' => TRUE, 'group' => [$join]];
    }
    $values += $place
      ? ['is_movement' => TRUE, 'location' => [$place]]
      : $this->register->follow($birds, $move['join'], $timestamp);
    return $this->saveLog("Moved to $where: {$this->names($birds)}", array_values($birds), $timestamp, $values);
  }

  /**
   * Check a move of young without bands.
   */
  protected function validateYoungMove(string $id, array $move, array $values, ?string $answer, int $now): array {
    $young = $this->entityTypeManager->getStorage('asset')->load($id);
    if ($young instanceof AssetInterface && $young->get('archived')->value) {
      $this->refuse($this->t('There are none left without bands in @young.', ['@young' => $young->label()]));
    }
    $stage = $values['stage'] ?? NULL;
    if (!$move['place']) {
      // Going to a flock without a place is a move to where that flock is.
      $stage = 'outside';
    }
    if (!in_array($stage, ['brooder', 'outside'], TRUE)) {
      $this->refuse($this->t('Say whether the young are inside or outside now. The banding reminder needs it.'));
    }
    $time = $this->time->getCurrentTime();
    $flock = $young instanceof AssetInterface ? $this->register->flock($young, $time) : NULL;
    if ($move['join'] && !($flock && isset($this->places->flocks($flock, $time)[$move['join']->id()]))) {
      $flock = $move['join'];
    }
    $new = [];
    $steps = $this->validateYoung($id, array_filter([
      'to' => $stage . ($flock ? ":{$flock->id()}" : ''),
      'number' => $values['number'] ?? NULL,
      'date' => $values['date'] ?? NULL,
    ], fn (mixed $value) => $value !== NULL), [], $new, $now);
    $this->checkAnswer([$steps['data']['young']], $move, $answer, $steps['timestamp']);
    return ['steps' => $steps, 'timestamp' => $steps['timestamp']];
  }

  /**
   * Check a move of adults without bands, which are a head count of a flock.
   */
  protected function validateCountMove(AssetInterface $birds, array $move, array $values, ?string $answer, int $now): array {
    $time = $this->time->getCurrentTime();
    $data = $this->register->read($birds, $time);
    $names = ['@birds' => $birds->label(), '@left' => $data['number']];
    if (!$birds->access('update', $this->currentUser)) {
      $this->refuse($this->t('You may not change @bird.', ['@bird' => $birds->label()]));
    }
    if ($birds->get('archived')->value || $data['number'] < 1) {
      $this->refuse($this->t('There are none left without bands in @young.', ['@young' => $birds->label()]));
    }
    $number = $this->number($values['number'] ?? NULL, (string) $birds->label(), 'How many moved') ?? $data['number'];
    if ($number < 1 || $number > $data['number']) {
      $this->refuse($this->t('@birds has @left birds left to move.', $names));
    }
    $join = $move['join'];
    if ($join && isset($this->places->flocks($data['flock'], $time)[$join->id()])) {
      if (!$move['place']) {
        $this->refuse($this->t('@flock is part of @join already.', ['@flock' => $birds->label(), '@join' => $join->label()]));
      }
      $join = NULL;
    }
    $timestamp = $this->afterLastMove($birds, $this->date($values['date'] ?? NULL, $now, (string) $birds->label()), $now);
    foreach (array_filter([$data['flock'], $join]) as $flock) {
      // That number was entered with the birds where they are now.
      if ($timestamp !== $now && $timestamp < $this->register->lastCount($flock, $time)) {
        $this->refuse($this->t('That date is before the number of birds in @flock was entered. Enter the number again on the Flocks form instead.', ['@flock' => $flock->label()]));
      }
    }
    $this->checkAnswer([$birds], $move, $answer, $timestamp);
    return ['data' => $data, 'number' => $number, 'into' => $join, 'timestamp' => $timestamp];
  }

  /**
   * Save a move of adults without bands.
   *
   * With U birds in a head count, moving m of them gives U − m there and m
   * more in the one they go to, so the birds on record stay the same number.
   * They get a head count of their own if they are kept in another place than
   * the one they could be added to, or if they are on hold. Otherwise the hold
   * would be lost, or would cover the others from before they came.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs.
   */
  protected function saveCountMove(array $move): array {
    ['data' => $data, 'number' => $number, 'into' => $join, 'place' => $place, 'timestamp' => $timestamp] = $move;
    $from = $data['young'];
    $flock = $join ?? $data['flock'];
    $counts = $this->register->flockCounts($this->time->getCurrentTime());
    $into = $counts[$flock->id()]['young'] ?? NULL;
    $main = $counts[$data['flock']->id()]['young'];
    $all = $number === $data['number'];
    $where = $place ? $place->label() . ($join ? ", into {$join->label()}" : '') : $flock->label();
    $name = "Moved $number to $where: {$from->label()}";
    $values = ['notes' => ['value' => $move['note'], 'format' => 'default']];
    $there = $place ? ['is_movement' => TRUE, 'location' => [$place]] : [];

    $fits = $into && $into->id() !== $from->id()
      && (!$place || isset($this->places->of($into, $timestamp)[$place->id()]))
      && !$this->sales->birdHolds([$from], Holds::day($timestamp));
    if (!$fits && $all && !$join) {
      return [$this->saveLog($name, [$from], $timestamp, $values + $there)];
    }
    if ($fits) {
      $logs[] = $this->saveLog($name, [$from, $into], $timestamp, $values + [
        'quantity' => $this->transfer($number, $from, $into),
      ]);
    }
    else {
      $into = $this->createFlockCount($flock, $into ? (string) ($place ?? $data['flock'])->label() : '');
      $logs[] = $this->saveLog($name, [$into], $timestamp, $values + [
        'quantity' => $this->transfer($number, $from, $into),
        'is_group_assignment' => TRUE,
        'group' => [$flock],
      ] + ($place && !isset($this->places->of($flock, $timestamp)[$place->id()]) ? $there : []));
    }
    if ($all && $from->id() !== $main->id()) {
      // Only the main head count of a flock is kept when it is empty.
      $logs[] = $this->saveLog("None left: {$from->label()}", [$from], $timestamp, [
        'is_group_assignment' => TRUE,
        'group' => [],
      ] + $this->register->follow([$from], NULL, $timestamp));
      $from->set('archived', TRUE);
      $this->validateAndSave($from);
    }
    elseif ($all && ($back = $this->register->follow([$from], $data['flock'], $timestamp))) {
      // Birds that are added to it later are where the flock is.
      $logs[] = $this->saveLog("None left: {$from->label()}", [$from], $timestamp, $back);
    }
    return $logs;
  }

  /**
   * Take birds out of one head count and add them to another.
   */
  protected function transfer(int $number, AssetInterface $from, AssetInterface $into): array {
    return [
      $this->adjust('Split off', $number, $from, 'decrement'),
      $this->adjust('Moved', $number, $into, 'increment'),
    ];
  }

  /**
   * Check a move of a whole flock.
   */
  protected function validateFlock(AssetInterface $flock, array $move, array $values, ?string $answer, int $now): array {
    if (!$flock->access('update', $this->currentUser)) {
      $this->refuse($this->t('You may not change @bird.', ['@bird' => $flock->label()]));
    }
    $join = $move['join'];
    if ($join && isset($this->places->flocks($join, $now)[$flock->id()])) {
      $this->refuse($this->t('@flock can’t join itself or a flock inside it.', ['@flock' => $flock->label()]));
    }
    if ($join && isset($this->places->flocks($flock, $now)[$join->id()])) {
      if (!$move['place']) {
        $this->refuse($this->t('@flock is part of @join already.', ['@flock' => $flock->label(), '@join' => $join->label()]));
      }
      $join = NULL;
    }
    $timestamp = $this->date($values['date'] ?? NULL, $now, (string) $flock->label());
    $fields = ['is_movement', ...($join || $answer === 'own' ? ['is_group_assignment'] : [])];
    $timestamp = $this->afterLastMove($flock, $timestamp, $now, $fields);
    if (isset($values['home']) && !$move['place']) {
      $this->refuse($this->t('Choose the place that is the home of @flock.', ['@flock' => $flock->label()]));
    }
    $this->checkAnswer([$flock], $move, $answer, $timestamp);
    $along = [];
    $apart = [];
    if ($move['place']) {
      if ($timestamp < $now) {
        // A later log of its own would keep a bird where the flock was. Birds
        // that are somewhere else now were moved there after the flock left.
        $here = $this->places->of($flock, $now);
        foreach ($this->groupMembership->getGroupMembers([$flock], TRUE, $now) as $member) {
          if (!$member->get('archived')->value && array_intersect_key($this->places->of($member, $now), $here)) {
            $this->afterLastMove($member, $timestamp, $now, ['is_movement']);
          }
        }
      }
      $this->sortMembers($flock, $this->places->of($flock, $timestamp), $move['place'], isset($values['bring']), $timestamp, $along, $apart);
    }
    return [
      'flock' => $flock,
      'into' => $join,
      'along' => $along,
      'apart' => $apart,
      'own' => $answer === 'own',
      'home' => isset($values['home']),
      'timestamp' => $timestamp,
    ];
  }

  /**
   * Find what is inside a flock, and sort out what isn't where the flock is.
   *
   * @param \Drupal\asset\Entity\AssetInterface $flock
   *   The flock.
   * @param \Drupal\asset\Entity\AssetInterface[] $from
   *   Where the flock was, keyed by ID.
   * @param \Drupal\asset\Entity\AssetInterface $place
   *   Where it goes.
   * @param bool $bring
   *   Whether everything comes along, wherever it was.
   * @param int $timestamp
   *   When it moves.
   * @param array $along
   *   Gets the flocks inside it that come along. Their birds follow them.
   * @param array $apart
   *   Gets what stays, as arrays with the keys places and assets.
   */
  protected function sortMembers(AssetInterface $flock, array $from, AssetInterface $place, bool $bring, int $timestamp, array &$along, array &$apart): void {
    foreach ($this->groupMembership->getGroupMembers([$flock], FALSE, $timestamp) as $id => $member) {
      if ($member->get('archived')->value) {
        continue;
      }
      $where = $this->places->of($member, $timestamp);
      if (!$bring && $where && !array_intersect_key($where, $from) && !isset($where[$place->id()])) {
        $key = implode(',', array_keys($where));
        $apart[$key]['places'] = $where;
        $apart[$key]['assets'][$id] = $member;
        continue;
      }
      if ($member->bundle() === 'group' && !isset($along[$id])) {
        $along[$id] = $member;
        $this->sortMembers($member, $from, $place, $bring, $timestamp, $along, $apart);
      }
    }
  }

  /**
   * Save a move of a whole flock.
   *
   * In farmOS a bird is where it or its flock was moved last. So birds that
   * were kept somewhere else would follow the flock, and a second log keeps
   * them where they are.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs.
   */
  protected function saveFlock(array $move): array {
    ['flock' => $flock, 'place' => $place, 'into' => $join, 'timestamp' => $timestamp] = $move;
    if ($move['home']) {
      $flock->set(Places::HOME, $place);
      $flock->setNewRevision(TRUE);
      $this->validateAndSave($flock);
    }
    $what = array_filter([
      $place ? "Moved to {$place->label()}" . ($move['home'] ? ', their home' : '') : '',
      $join ? ($place ? 'part of ' : 'Part of ') . $join->label() : '',
      $move['own'] ? ($place ? 'now' : 'Now') . ' a flock of its own' : '',
    ]);
    $values = ['notes' => ['value' => $move['note'], 'format' => 'default']];
    if ($place) {
      $values += ['is_movement' => TRUE, 'location' => [$place]];
    }
    $logs = [];
    if ($join || $move['own']) {
      // By itself, so that the flocks inside this one stay in it.
      $logs[] = $this->saveLog(implode(', ', $what) . ": {$flock->label()}", [$flock], $timestamp, $values + [
        'is_group_assignment' => TRUE,
        'group' => $join ? [$join] : [],
      ]);
      if ($move['along']) {
        $logs[] = $this->saveLog("Moved to {$place->label()} with {$flock->label()}: {$this->namesOf($move['along'])}", array_values($move['along']), $timestamp, [
          'is_movement' => TRUE,
          'location' => [$place],
        ]);
      }
    }
    else {
      $logs[] = $this->saveLog(implode(', ', $what) . ": {$flock->label()}", [$flock, ...array_values($move['along'])], $timestamp, $values);
    }
    foreach ($move['apart'] as ['places' => $places, 'assets' => $assets]) {
      $logs[] = $this->saveLog("Stayed in {$this->namesOf($places)}: {$this->namesOf($assets)}", array_values($assets), $timestamp, [
        'is_movement' => TRUE,
        'location' => array_values($places),
      ]);
    }
    return $logs;
  }

  /**
   * List the names of some assets.
   */
  protected function namesOf(array $assets): string {
    return $this->listed(array_map(fn (AssetInterface $asset) => (string) $asset->label(), $assets));
  }

}
