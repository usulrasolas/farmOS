<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\asset\Entity\AssetInterface;
use Drupal\log\Entity\LogInterface;

/**
 * Asks about eggs that are unlikely, or that somebody entered already.
 *
 * It only asks. Eggs from a hidden nest can be real, and so can more eggs later
 * on the same day.
 */
class EggCheck {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected BirdRegister $register,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Find the first question about some eggs that wasn't answered yet.
   *
   * @param array $entries
   *   The entries of flocks, from RoundRecorder::validate().
   * @param int $timestamp
   *   When the eggs were gathered.
   * @param int $now
   *   The current time.
   * @param array $sure
   *   The keys of the questions that were answered with yes.
   *
   * @return array|null
   *   NULL, or an array with the keys:
   *   - key: Identifies the question.
   *   - message: The question, as plain text.
   *   - yes: The answer that saves the eggs.
   *   - no: The answer that leaves them out, or NULL if they have to be
   *     corrected instead.
   *   - drop: The names of the boxes to leave out.
   */
  public function question(array $entries, int $timestamp, int $now, array $sure): ?array {
    foreach ($entries as ['flock' => $flock, 'eggs' => $eggs]) {
      if (!array_sum($eggs)) {
        continue;
      }
      $id = $flock->id();
      $logs = $this->logs($flock, $timestamp);
      $again = isset($sure["again-$id"]) ? [] : $this->again($logs, $eggs);
      if ($again) {
        return [
          'key' => "again-$id",
          'message' => $this->plain($this->againMessage($again, $flock)),
          'yes' => $this->plain($this->t('More eggs, add them')),
          'no' => $this->plain($this->t('Same eggs, leave mine out')),
          'drop' => array_map(fn (string $grade) => "flocks[$id][$grade]", array_keys(RoundRecorder::GRADES)),
        ];
      }
      if (!isset($sure["many-$id"]) && ($message = $this->many($flock, $logs, array_sum($eggs), $timestamp, $now))) {
        return [
          'key' => "many-$id",
          'message' => $this->plain($message),
          'yes' => $this->plain($this->t('Yes, save it')),
          'no' => NULL,
          'drop' => [],
        ];
      }
    }
    return NULL;
  }

  /**
   * Find entries that can be about the same eggs.
   *
   * Those are all by the last other person who entered some, or one's own with
   * the same numbers.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs of one person, newest first.
   */
  protected function again(array $logs, array $eggs): array {
    $logs = array_filter($logs, fn (LogInterface $log) => (bool) array_sum($this->eggs($log)));
    foreach ($logs as $log) {
      if ($log->getOwnerId() != $this->currentUser->id()) {
        return array_filter($logs, fn (LogInterface $other) => $other->getOwnerId() == $log->getOwnerId());
      }
    }
    foreach ($logs as $log) {
      if (array_filter($this->eggs($log)) == array_filter($eggs)) {
        return [$log];
      }
    }
    return [];
  }

  /**
   * Ask whether the eggs are the same as those of some logs of one person.
   */
  protected function againMessage(array $logs, AssetInterface $flock): TranslatableMarkup {
    $parts = [];
    foreach (RoundRecorder::GRADES as $grade => $label) {
      $number = array_sum(array_map(fn (LogInterface $log) => $this->eggs($log)[$grade] ?? 0, $logs));
      if ($number) {
        $parts[] = "$number " . ($number === 1 ? preg_replace('/s$/', '', mb_strtolower($label)) : mb_strtolower($label));
      }
    }
    $log = reset($logs);
    $values = [
      '@name' => $log->getOwner()?->getDisplayName() ?? '',
      '@eggs' => implode(', ', $parts),
      '@flock' => $flock->label(),
      '@time' => date('g:i A', (int) $log->get('timestamp')->value),
    ];
    return $log->getOwnerId() == $this->currentUser->id()
      ? $this->t('You entered @eggs for @flock at @time. Are these the same eggs, or more?', array_diff_key($values, ['@name' => '']))
      : $this->t('@name entered @eggs for @flock by @time. Are yours the same eggs, or more?', $values);
  }

  /**
   * Ask whether so many eggs are right, or return NULL if they are likely.
   *
   * Eggs that are in already for that day count too.
   */
  protected function many(AssetInterface $flock, array $logs, int $eggs, int $timestamp, int $now): ?TranslatableMarkup {
    $birds = array_sum($this->register->total($flock, $timestamp, $now));
    $total = $eggs + array_sum(array_map(fn (LogInterface $log) => array_sum($this->eggs($log)), $logs));
    $last = $this->lastDay($flock, $timestamp);
    $limit = EggMath::limit($birds, $last, date('Y-m-d', $timestamp));
    if ($limit === NULL || $total <= $limit) {
      return NULL;
    }
    $values = ['@eggs' => $total, '@flock' => $flock->label(), '@birds' => $birds, '@limit' => $limit];
    return $limit === $birds
      ? $this->t('That makes @eggs eggs for @flock, which has @birds birds. One egg a bird is about the most in a day. Is that right?', array_diff_key($values, ['@limit' => 0]))
      : $this->t('That makes @eggs eggs for @flock, which has @birds birds. Since the last entry they can have laid about @limit. Is that right?', $values);
  }

  /**
   * Load the eggs of a flock that are in for a day.
   *
   * @return \Drupal\log\Entity\LogInterface[]
   *   The logs, newest first.
   */
  protected function logs(AssetInterface $flock, int $timestamp): array {
    $day = date('Y-m-d', $timestamp);
    $storage = $this->entityTypeManager->getStorage('log');
    $ids = $this->query($flock)
      ->condition('timestamp', (int) strtotime("$day 00:00"), '>=')
      ->condition('timestamp', (int) strtotime("$day 23:59:59"), '<=')
      ->execute();
    return array_filter($storage->loadMultiple($ids), fn (LogInterface $log) => (bool) $this->eggs($log));
  }

  /**
   * Get the last day before this one that has eggs of a flock, or NULL.
   */
  protected function lastDay(AssetInterface $flock, int $timestamp): ?string {
    $ids = $this->query($flock)
      ->condition('timestamp', (int) strtotime(date('Y-m-d', $timestamp) . ' 00:00'), '<')
      ->condition('quantity.entity.label', array_values(RoundRecorder::GRADES), 'IN')
      ->range(0, 1)
      ->execute();
    $log = $ids ? $this->entityTypeManager->getStorage('log')->load(reset($ids)) : NULL;
    return $log ? date('Y-m-d', (int) $log->get('timestamp')->value) : NULL;
  }

  /**
   * Look for harvests of a flock, newest first.
   */
  protected function query(AssetInterface $flock): QueryInterface {
    return $this->entityTypeManager->getStorage('log')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'harvest')
      ->condition('status', 'done')
      ->condition('asset.target_id', $flock->id())
      ->sort('timestamp', 'DESC')
      ->sort('id', 'DESC');
  }

  /**
   * Read the eggs of a log, keyed by grade.
   *
   * @return int[]
   *   The numbers. A grade that wasn't entered isn't in it.
   */
  protected function eggs(LogInterface $log): array {
    $eggs = [];
    foreach ($log->get('quantity')->referencedEntities() as $quantity) {
      $grade = array_search($quantity->get('label')->value, RoundRecorder::GRADES, TRUE);
      if ($grade !== FALSE) {
        $eggs[$grade] = ($eggs[$grade] ?? 0) + (int) $quantity->get('value')->decimal;
      }
    }
    return $eggs;
  }

  /**
   * Write some text for a phone, which escapes it itself.
   */
  protected function plain(TranslatableMarkup $text): string {
    return Html::decodeEntities((string) $text);
  }

}
