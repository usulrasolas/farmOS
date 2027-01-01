<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityMalformedException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Traits\QuickQuantityTrait;
use Drupal\fraction\Fraction;
use Drupal\log\Entity\Log;
use Drupal\log\Entity\LogInterface;
use Drupal\quantity\Entity\QuantityInterface;

/**
 * Saves what a phone sends, completely or not at all, and at most once.
 */
abstract class RecorderBase {

  use QuickQuantityTrait;
  use StringTranslationTrait;

  /**
   * Largest number accepted, to catch slips such as a repeated digit.
   */
  public const int MAX_NUMBER = 99999;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
    protected Units $units,
  ) {}

  /**
   * The quick form ID recorded on each log.
   */
  abstract public function getQuickId(): string;

  /**
   * Save something in one transaction, unless its ID was saved before.
   *
   * The transaction's first step claims the ID in a table where IDs are unique.
   *
   * @param string $id
   *   A UUID from checkId().
   * @param callable $save
   *   Saves everything and returns the new logs.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs. Empty if the ID was already used.
   */
  protected function saveOnce(string $id, callable $save): array {
    $transaction = $this->database->startTransaction();
    try {
      try {
        $this->database->insert('farm_waterfowl_round')->fields([
          'id' => strtolower($id),
          'uid' => $this->currentUser->id(),
          'created' => $this->time->getCurrentTime(),
        ])->execute();
      }
      catch (IntegrityConstraintViolationException) {
        $transaction->rollBack();
        return [];
      }
      return Money::whileSaving($save);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Check whether an entry was saved before.
   */
  public function wasSaved(string $id): bool {
    return (bool) $this->database->select('farm_waterfowl_round', 'r')
      ->fields('r', ['id'])
      ->condition('id', strtolower($id))
      ->execute()
      ->fetchField();
  }

  /**
   * Get the ID of what was sent.
   */
  protected function checkId(array $sent): string {
    $id = $sent['id'] ?? NULL;
    if (!is_string($id) || !Uuid::isValid($id)) {
      $this->refuse($this->t('This round has no valid ID.'));
    }
    return $id;
  }

  /**
   * Get the time at which it was entered.
   *
   * Phone clocks can be wrong, and farmOS ignores logs dated in the future.
   */
  protected function checkTime(array $sent): int {
    $now = $this->time->getCurrentTime();
    return is_int($sent['timestamp'] ?? NULL) && $sent['timestamp'] > 0 ? min($sent['timestamp'], $now) : $now;
  }

  /**
   * Read a date. Today keeps the time of entry, and an earlier day is at noon.
   */
  protected function date(mixed $date, int $now, string $name): int {
    if ($date === NULL || $date === date('Y-m-d', $now)) {
      return $now;
    }
    $day = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : FALSE;
    if (!$day || $day->format('Y-m-d') !== $date) {
      $this->refuse($this->t('The date for @name could not be read.', ['@name' => $name]));
    }
    $noon = $day->setTime(12, 0)->getTimestamp();
    if ($noon > $now) {
      $this->refuse($this->t('The date for @name is in the future.', ['@name' => $name]));
    }
    return $noon;
  }

  /**
   * Check whether a value was filled in. An unticked box is sent as 0.
   */
  protected function isFilled(mixed $value): bool {
    return !in_array(is_string($value) ? trim($value) : $value, [NULL, '', 0, FALSE], TRUE);
  }

  /**
   * Refuse it, with a message for the user.
   */
  protected function refuse(TranslatableMarkup $message): never {
    throw new InvalidRoundException(Html::decodeEntities((string) $message));
  }

  /**
   * Read a whole number, or NULL if it was left blank.
   */
  protected function number(mixed $value, string $name, string $label): ?int {
    if (is_int($value)) {
      $value = (string) $value;
    }
    $value = is_string($value) ? trim($value) : $value;
    if ($value === NULL || $value === '') {
      return NULL;
    }
    if (!is_string($value) || !ctype_digit($value) || strlen(ltrim($value, '0')) > 5) {
      $this->refuse($this->t('@label for @name must be a whole number from 0 to @max.', [
        '@label' => $label,
        '@name' => $name,
        '@max' => self::MAX_NUMBER,
      ]));
    }
    return (int) $value;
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
   * Read a price or a cost, or NULL if it was left blank.
   */
  protected function price(mixed $price, string $label = 'price'): ?string {
    if ($price === NULL) {
      return NULL;
    }
    $price = is_scalar($price) ? ltrim(trim((string) $price), $this->units->symbol() . ' ') : '';
    if (!preg_match('/^(\d{1,6}(\.\d{0,2})?|\.\d{1,2})$/D', $price)) {
      $this->refuse($this->t('The @label must be a number such as 5 or 12.50, for everything together.', ['@label' => $label]));
    }
    return sprintf('%.2F', (float) $price);
  }

  /**
   * Create a quantity that counts something.
   */
  protected function countQuantity(string $label, int $number, string $units, array $values = []): QuantityInterface {
    return $this->createQuantity($values + [
      'type' => 'standard',
      'measure' => 'count',
      'label' => $label,
      // As a fraction, because createQuantity() drops a plain zero.
      'value' => ['numerator' => $number, 'denominator' => 1],
      'units' => $units,
    ]);
  }

  /**
   * Create a quantity of money.
   */
  protected function moneyQuantity(string $label, string $amount): QuantityInterface {
    $fraction = Fraction::createFromDecimal($amount);
    return $this->createQuantity([
      'type' => 'standard',
      'measure' => 'value',
      'label' => $label,
      'value' => ['numerator' => $fraction->getNumerator(), 'denominator' => $fraction->getDenominator()],
      'units' => $this->units->currency(),
    ]);
  }

  /**
   * Create a log.
   *
   * This doesn't use QuickLogTrait::createLog(), which queues one message per
   * log. Rounds sent in the background would pile those up.
   */
  protected function createLog(array $values): LogInterface {
    $log = Log::create($values + [
      'status' => 'done',
      'quick' => [$this->getQuickId()],
    ]);
    $this->validateAndSave($log);
    return $log;
  }

  /**
   * Create the log that says where some young are from then on.
   *
   * By itself this doesn't change when to ask about banding them.
   *
   * @param \Drupal\asset\Entity\AssetInterface $young
   *   The young.
   * @param string $stage
   *   Either brooder or outside.
   * @param \Drupal\asset\Entity\AssetInterface|null $flock
   *   The flock they are with, or NULL if they are on their own.
   * @param int $timestamp
   *   Since when.
   * @param string $name
   *   The name of the log.
   * @param \Drupal\quantity\Entity\QuantityInterface[] $quantities
   *   Quantities to add.
   * @param array $values
   *   Other values of the log, such as the place.
   */
  protected function createStageLog(AssetInterface $young, string $stage, ?AssetInterface $flock, int $timestamp, string $name, array $quantities = [], array $values = []): LogInterface {
    return $this->createLog($values + [
      'type' => 'incubation',
      'incubation_step' => $stage,
      'name' => $this->trimString($name, 255),
      'timestamp' => $timestamp,
      'asset' => [$young],
      'quantity' => $quantities,
      'is_group_assignment' => TRUE,
      'group' => $flock ? [$flock] : [],
    ]);
  }

  /**
   * Create the reminder to band some young, which is a pending log.
   */
  protected function createBandReminder(AssetInterface $young, int $due, string $status = 'pending'): LogInterface {
    return $this->createLog([
      'type' => 'incubation',
      'incubation_step' => 'band',
      'name' => $this->trimString("Band: {$young->label()}", 255),
      'timestamp' => $due,
      'asset' => [$young],
      'status' => $status,
    ]);
  }

  /**
   * Save an entity if it is valid.
   */
  protected function validateAndSave(FieldableEntityInterface $entity): void {
    $violations = $entity->validate();
    if ($violations->count() > 0) {
      throw new EntityMalformedException("The {$entity->getEntityTypeId()} '{$entity->label()}' failed validation: {$violations->get(0)->getPropertyPath()}: {$violations->get(0)->getMessage()}");
    }
    $entity->save();
  }

}
