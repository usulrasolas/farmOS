<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Saves medicines, and changes to how long eggs and birds are held.
 *
 * An entry looks like this, where either part can be left out:
 * @code
 * [
 *   'id' => 'a UUID that is new for each entry',
 *   'timestamp' => 1767052800,
 *   'give' => [
 *     'who' => 'flock:(ID), young:(ID) or feed:(key from FeedGroups)',
 *     'bands' => '17, 20 to 23',
 *     'color' => 'Red',
 *     'apart' => (group asset ID),
 *     'product' => 'The name on the label',
 *     'dose' => 'How much, how, how often',
 *     'date' => '2027-01-02',
 *     'last' => '2027-01-06',
 *     'once' => '1',
 *     'egg_days' => '1',
 *     'bird_days' => '1',
 *     'source' => 'label or vet',
 *     'vet' => 'Name',
 *     'note' => 'What it was for',
 *   ],
 *   'treated' => [
 *     (log ID) => [
 *       'last' => '2027-01-06',
 *       'egg_days' => '1',
 *       'bird_days' => '1',
 *       'source' => 'label or vet',
 *       'vet' => 'Name',
 *       'status' => 'clear or mistake',
 *       'why' => 'The reason',
 *     ],
 *   ],
 * ]
 * @endcode
 */
class MedicineRecorder extends BirdRecorder {

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    BirdRegister $register,
    protected FeedGroups $feedGroups,
    protected Holds $holds,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time, $register);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return Holds::FORM;
  }

  /**
   * {@inheritdoc}
   */
  public function record(array $entry): array {
    return $this->saveOnce($this->checkId($entry), function () use ($entry) {
      ['give' => $give, 'treated' => $treated] = $this->validate($entry);
      $logs = array_map($this->saveTreated(...), $treated);
      if ($give) {
        $logs[] = $this->saveGiven($give);
      }
      return $logs;
    });
  }

  /**
   * {@inheritdoc}
   */
  public function validate(array $entry): array {
    $now = $this->checkTime($entry);
    $filled = fn (mixed $values): array => array_filter(is_array($values) ? $values : [], $this->isFilled(...));
    $treated = [];
    foreach (is_array($entry['treated'] ?? NULL) ? $entry['treated'] : [] as $id => $values) {
      if ($values = $filled($values)) {
        $treated[] = $this->validateTreated($id, $values, $now);
      }
    }
    $give = $filled($entry['give'] ?? NULL);
    if (!$treated && !$give) {
      $this->refuse($this->t('Nothing was entered.'));
    }
    return ['give' => $give ? $this->validateGiven($give, $now) : NULL, 'treated' => $treated];
  }

  /**
   * Check a medicine that was given.
   */
  protected function validateGiven(array $values, int $now): array {
    $product = $this->text($values, 'product', 100);
    if ($product === '') {
      $this->refuse($this->t('Enter which medicine it was.'));
    }
    $timestamp = $this->date($values['date'] ?? NULL, $now, $product);
    $targets = $this->targets($values);
    $apart = NULL;
    if (isset($values['apart'])) {
      $apart = $this->flock($values['apart']);
      foreach ($targets as $target) {
        if ($target->bundle() === 'group') {
          $this->refuse($this->t('Only birds that are entered by band, or young, can be kept apart here, and not a whole flock.'));
        }
        $timestamp = $this->afterLastMove($target, $timestamp, $now);
      }
    }
    $start = Holds::day($timestamp);
    $last = isset($values['last']) ? $this->day($values['last']) : NULL;
    if (isset($values['once'])) {
      if ($last !== NULL && $last !== $start) {
        $this->refuse($this->t('Enter the day of the last dose, or tick that it was only one dose, but not both.'));
      }
      $last = $start;
    }
    $this->checkLast($last, $start);
    return [
      'product' => $product,
      'targets' => $targets,
      'apart' => $apart,
      'timestamp' => $timestamp,
      'last' => $last,
      'dose' => $this->text($values, 'dose', 255),
      'note' => $this->text($values, 'note'),
    ] + $this->days($values, $product, NULL);
  }

  /**
   * Find the birds or flocks that got a medicine.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   The assets.
   */
  protected function targets(array $values): array {
    $who = $values['who'] ?? NULL;
    if (isset($values['bands'])) {
      if ($who !== NULL) {
        $this->refuse($this->t('Pick who got it from the list, or enter band numbers, but not both.'));
      }
      $banded = $this->register->banded();
      [$birds, $unknown] = $this->find($this->bands($values['bands'], $values['color'] ?? NULL), $banded, $banded);
      if ($unknown) {
        $this->refuse($this->t('Not on record: @bands.', ['@bands' => $this->listed($unknown)]));
      }
      return array_values($birds);
    }
    if ($who === NULL) {
      $this->refuse($this->t('Choose who got the medicine, or enter their bands.'));
    }
    [$kind, $id] = is_string($who) ? explode(':', $who, 2) + [1 => ''] : ['', ''];
    if ($kind === 'flock') {
      return [$this->flock($id)];
    }
    if ($kind === 'feed') {
      return $this->feedGroups->load()[$id]['flocks']
        ?? $this->refuse($this->t('The feeding groups changed after this was entered. Reload the page and choose again.'));
    }
    $young = $kind === 'young' ? $this->entityTypeManager->getStorage('asset')->load($id) : NULL;
    if (!$young instanceof AssetInterface || $young->bundle() !== 'animal' || $young->get('archived')->value || !$young->access('view', $this->currentUser)) {
      $this->refuse($this->t('The birds you chose are no longer on record. Reload the page.'));
    }
    return [$young];
  }

  /**
   * Read some text.
   */
  protected function text(array $values, string $key, int $max = 5000): string {
    $text = $values[$key] ?? '';
    $text = is_string($text) ? trim($text) : '';
    if (mb_strlen($text) > $max) {
      $this->refuse($this->t('“@text…” is too long.', ['@text' => mb_substr($text, 0, 20)]));
    }
    return $text;
  }

  /**
   * Read a day, which may be in the future.
   */
  protected function day(mixed $value): string {
    $day = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : FALSE;
    if (!$day || $day->format('Y-m-d') !== $value) {
      $this->refuse($this->t('The day of the last dose could not be read.'));
    }
    return $value;
  }

  /**
   * Check that the last dose doesn't come before the first one.
   */
  protected function checkLast(?string $last, string $start): void {
    if ($last !== NULL && $last < $start) {
      $this->refuse($this->t('The last dose can’t be before the first one, which was on @day.', ['@day' => Holds::format($start)]));
    }
  }

  /**
   * Read the days to wait, and who set them.
   *
   * @param array $values
   *   What was entered.
   * @param string $name
   *   What it is for.
   * @param string|null $source
   *   Who set the days that are already on record.
   */
  protected function days(array $values, string $name, ?string $source): array {
    $source = $values['source'] ?? $source;
    if (!in_array($source, [NULL, 'label', 'vet'], TRUE)) {
      $this->refuse($this->t('Who set the days could not be read.'));
    }
    $days = [
      'egg_days' => $this->number($values['egg_days'] ?? NULL, $name, 'Days for eggs'),
      'bird_days' => $this->number($values['bird_days'] ?? NULL, $name, 'Days for birds'),
    ];
    if ($source === NULL && ($days['egg_days'] !== NULL || $days['bird_days'] !== NULL)) {
      $this->refuse($this->t('Choose whether the days come from the label or your vet.'));
    }
    return $days + ['source' => $source, 'vet' => $this->text($values, 'vet', 255)];
  }

  /**
   * Save a medicine that was given.
   */
  protected function saveGiven(array $give): LogInterface {
    $names = array_map(fn (AssetInterface $target) => (string) $target->label(), $give['targets']);
    return $this->createLog([
      'type' => 'medical',
      'name' => $this->trimString("Medicine: {$give['product']}, " . $this->listed($names), 255),
      'timestamp' => $give['timestamp'],
      'asset' => $give['targets'],
      'vet' => $give['vet'],
      'quantity' => [
        $this->createQuantity([
          'type' => 'material',
          'label' => Holds::PRODUCT,
          'material_type' => [$this->createOrLoadTerm($give['product'], 'material_type')],
        ]),
      ],
      'notes' => ['value' => $give['note'], 'format' => 'default'],
      'hold_dose' => $give['dose'],
      'hold_last_dose' => $give['last'],
      'hold_egg_days' => $give['egg_days'],
      'hold_bird_days' => $give['bird_days'],
      'hold_days_from' => $give['source'],
    ] + ($give['apart'] ? ['is_group_assignment' => TRUE, 'group' => [$give['apart']]] : []));
  }

  /**
   * Check a change to a medicine that is on record.
   */
  protected function validateTreated(int|string $id, array $values, int $now): array {
    $log = $this->entityTypeManager->getStorage('log')->load($id);
    if (!$log instanceof LogInterface || $log->bundle() !== 'medical' || $log->get('status')->value !== 'done' || !$log->access('update', $this->currentUser)) {
      $this->refuse($this->t('One of these medicines is no longer on record, or you may not change it. Reload the page.'));
    }
    $old = $this->holds->read($log);
    $name = $old['product'];
    $status = $values['status'] ?? NULL;
    if (!in_array($status, [NULL, 'clear', 'mistake'], TRUE)) {
      $this->refuse($this->t('What to do with the hold for @name could not be read.', ['@name' => $name]));
    }
    $days = $this->days($values, $name, $log->get('hold_days_from')->value);
    $new = [
      'hold_last_dose' => isset($values['last']) ? $this->day($values['last']) : $old['last'],
      'hold_egg_days' => $days['egg_days'] ?? $old['egg_days'],
      'hold_bird_days' => $days['bird_days'] ?? $old['bird_days'],
      'hold_days_from' => $days['source'],
      'hold_cleared' => $status === 'clear' ? Holds::day($now) : $old['cleared'],
    ];
    $this->checkLast($new['hold_last_dose'], $old['start']);

    $why = $this->text($values, 'why');
    $shorter = FALSE;
    foreach (['eggs_until' => 'hold_egg_days', 'birds_until' => 'hold_bird_days'] as $until => $field) {
      $end = HoldMath::until($new['hold_last_dose'], $new[$field], $old['cleared']);
      // An open hold gets its first end when the days become known.
      $shorter = $shorter || ($old[$until] !== NULL && $end !== NULL && $end < $old[$until]);
    }
    if ($why === '' && ($status || $shorter)) {
      $this->refuse($status === 'mistake'
        ? $this->t('Say why @name was a mistake.', ['@name' => $name])
        : $this->t('That ends the hold for @name earlier. Say why.', ['@name' => $name]));
    }
    if (!array_diff_key($values, ['why' => TRUE])) {
      $this->refuse($this->t('Enter what changes for @name, not only why.', ['@name' => $name]));
    }
    return ['log' => $log, 'fields' => $new, 'vet' => $days['vet'], 'status' => $status, 'why' => $why, 'now' => $now, 'product' => $name];
  }

  /**
   * Save a change to a medicine, and keep the old version as a revision.
   */
  protected function saveTreated(array $change): LogInterface {
    ['log' => $log, 'fields' => $fields, 'status' => $status, 'why' => $why] = $change;
    foreach ($fields as $field => $value) {
      $log->set($field, $value);
    }
    if ($change['vet'] !== '') {
      $log->set('vet', $change['vet']);
    }
    if ($status === 'mistake') {
      $log->set('status', 'abandoned');
    }
    $what = match ($status) {
      'clear' => 'Hold cleared',
      'mistake' => 'Entered by mistake',
      default => 'Hold changed',
    };
    $line = Holds::day($change['now']) . " $what" . ($why === '' ? '' : ": $why");
    $log->set('notes', [
      'value' => trim($log->get('notes')->value . "\n\n$line"),
      'format' => $log->get('notes')->format ?? 'default',
    ]);
    $log->setNewRevision(TRUE);
    $log->setRevisionLogMessage($line);
    $log->setRevisionUserId($this->currentUser->id());
    $log->setRevisionCreationTime($this->time->getCurrentTime());
    $this->validateAndSave($log);
    return $log;
  }

}
