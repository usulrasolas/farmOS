<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_group\GroupMembershipInterface;
use Drupal\fraction\Fraction;
use Drupal\log\Entity\LogInterface;

/**
 * Changes or removes what a daily round saved.
 *
 * What is removed stays on record as abandoned, so a slip can be undone on the
 * page of the log. Reports and totals count only what is done.
 */
class RoundEditor extends RecorderBase {

  /**
   * How the name of birds without bands that died starts.
   */
  public const string UNBANDED = 'Died without bands:';

  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    TimeInterface $time,
    Units $units,
    protected GroupMembershipInterface $groupMembership,
    protected BirdRegister $register,
  ) {
    parent::__construct($database, $entity_type_manager, $current_user, $time, $units);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuickId(): string {
    return 'daily_round';
  }

  /**
   * Check if a log is an entry of a round.
   *
   * A death that was matched to birds on record is a log of the Birds form.
   */
  public static function isEntry(LogInterface $log): bool {
    $forms = array_column($log->get('quick')->getValue(), 'value');
    return in_array('daily_round', $forms, TRUE) || (in_array('birds', $forms, TRUE) && self::isDeath($log));
  }

  /**
   * Check if a log takes dead birds off record.
   */
  public static function isDeath(LogInterface $log): bool {
    $name = (string) $log->label();
    return $log->bundle() === 'observation' && (str_starts_with($name, self::UNBANDED)
      || ($log->get('is_group_assignment')->value && str_starts_with($name, BirdRecorder::FATES['died'] . ':')));
  }

  /**
   * Get the numbers of an entry that can be changed, in order.
   *
   * @return \Drupal\quantity\Entity\QuantityInterface[]
   *   The quantities. A death has none, because its number belongs to the
   *   birds. It can be removed and entered again.
   */
  public static function amounts(LogInterface $log): array {
    $labels = [...array_values(RoundRecorder::GRADES), RoundRecorder::COUNT, RoundRecorder::FEED, ...array_values(Stock::ON_HAND), ...array_values(Stock::USED), Stock::FEED];
    return array_values(array_filter(
      $log->get('quantity')->referencedEntities(),
      fn ($quantity) => in_array($quantity->get('label')->value, $labels, TRUE),
    ));
  }

  /**
   * Change the numbers of one entry, or remove it.
   *
   * @param array $sent
   *   Has the key "log" with the ID, and either "remove" or "amounts", which
   *   has a number for each of amounts().
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The log that changed.
   *
   * @throws \Drupal\farm_waterfowl\InvalidRoundException
   */
  public function change(array $sent): array {
    $id = $sent['log'] ?? NULL;
    $log = is_scalar($id) && ctype_digit((string) $id) ? $this->entityTypeManager->getStorage('log')->load($id) : NULL;
    if (!$log instanceof LogInterface || !self::isEntry($log) || $log->get('status')->value === 'abandoned' || !$log->access('update', $this->currentUser)) {
      $this->refuse($this->t('This entry is no longer there, or you may not change it. Reload the page.'));
    }
    $transaction = $this->database->startTransaction();
    try {
      ($sent['remove'] ?? FALSE) === TRUE ? $this->remove($log) : $this->setAmounts($log, $sent['amounts'] ?? NULL);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    return [$log];
  }

  /**
   * Set the numbers of an entry.
   */
  protected function setAmounts(LogInterface $log, mixed $values): void {
    $quantities = self::amounts($log);
    if (!is_array($values) || !$quantities || count($values) !== count($quantities)) {
      $this->refuse($this->t('This entry changed since the page was opened. Reload the page.'));
    }
    foreach ($quantities as $delta => $quantity) {
      $label = (string) $quantity->get('label')->value;
      $value = $values[$delta] ?? NULL;
      $value = is_string($value) ? trim($value) : '';
      if ($value === '') {
        $this->refuse($this->t('Enter a number, or remove the entry.'));
      }
      if (in_array($label, [RoundRecorder::FEED, Stock::FEED], TRUE)) {
        if (!preg_match('/^(\d{1,5}(\.\d{0,3})?|\.\d{1,3})$/D', $value)) {
          $this->refuse($this->t('Feed must be a number from 0 to @max, such as 12.5.', ['@max' => self::MAX_NUMBER]));
        }
        $fraction = Fraction::createFromDecimal(sprintf('%.3F', (float) $value));
        $quantity->set('value', ['numerator' => $fraction->getNumerator(), 'denominator' => $fraction->getDenominator()]);
      }
      else {
        $quantity->set('value', ['numerator' => $this->number($value, (string) $log->label(), $label), 'denominator' => 1]);
      }
      $quantity->setNewRevision(TRUE);
      $quantity->save();
    }
    $changed = [];
    foreach ($quantities as $quantity) {
      $changed[$quantity->id()] = $quantity;
    }
    $log->set('quantity', array_map(
      fn ($quantity) => $changed[$quantity->id()] ?? $quantity,
      $log->get('quantity')->referencedEntities(),
    ));
    $this->saveRevision($log, 'Changed on the daily round.');
  }

  /**
   * Remove an entry, and put birds back that it took off record.
   */
  protected function remove(LogInterface $log): void {
    $back = [];
    if ($log->get('is_group_assignment')->value) {
      foreach ($log->get('asset')->referencedEntities() as $bird) {
        // A later log may have said something else about the bird.
        if ($bird->get('archived')->value && $this->groupMembership->getGroupAssignmentLog($bird, $this->time->getCurrentTime())?->id() === $log->id()) {
          if (!$bird->access('update', $this->currentUser)) {
            $this->refuse($this->t('You may not change @bird.', ['@bird' => $bird->label()]));
          }
          $back[] = $bird;
        }
      }
    }
    elseif (str_starts_with((string) $log->label(), self::UNBANDED)) {
      foreach ($log->get('asset')->referencedEntities() as $young) {
        if ($finished = $this->finished($young)) {
          $this->reopen($finished, $young);
          $back[] = $young;
        }
      }
    }
    $log->set('status', 'abandoned');
    $this->saveRevision($log, 'Removed on the daily round.');
    foreach ($back as $bird) {
      $bird->set('archived', FALSE);
      $this->validateAndSave($bird);
    }
  }

  /**
   * Get the log that closed the record of young, if that is the last word.
   */
  protected function finished(AssetInterface $young): ?LogInterface {
    if (!$young->get('archived')->value) {
      return NULL;
    }
    $log = $this->groupMembership->getGroupAssignmentLog($young, $this->time->getCurrentTime() + 1);
    if (!$log || !str_starts_with((string) $log->label(), BirdRecorder::FINISHED)) {
      return NULL;
    }
    if (!$young->access('update', $this->currentUser)) {
      $this->refuse($this->t('You may not change @bird.', ['@bird' => $young->label()]));
    }
    return $log;
  }

  /**
   * Turn the log that closed the record of young into their reminder again.
   */
  protected function reopen(LogInterface $log, AssetInterface $young): void {
    $hatched = (int) $young->get('birthdate')->value;
    $log->set('name', $this->trimString("Band: {$young->label()}", 255));
    $log->set('timestamp', max((int) $log->get('timestamp')->value, $hatched ? $this->register->bandingDue($hatched) : 0));
    $log->set('status', 'pending');
    $log->set('is_group_assignment', FALSE);
    $log->set('is_movement', FALSE);
    $log->set('location', []);
    $this->saveRevision($log, 'Its birds are back on record.');
  }

  /**
   * Save a change, and keep how it was.
   */
  protected function saveRevision(LogInterface $log, string $message): void {
    $log->setNewRevision(TRUE);
    $log->setRevisionLogMessage($message);
    $log->setRevisionUserId((int) $this->currentUser->id());
    $log->setRevisionCreationTime($this->time->getCurrentTime());
    $this->validateAndSave($log);
  }

}
