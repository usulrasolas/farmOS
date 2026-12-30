<?php

declare(strict_types=1);

namespace Drupal\farm_ui_term\EventSubscriber;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\term_merge\TermMergeEventNames;
use Drupal\term_merge\TermsMergedEvent;
use Drupal\term_reference_change\ReferenceFinderInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps logs up to date with their quantities when terms are merged.
 *
 * Merging a term saves a new revision of each quantity that references it. Logs
 * reference a specific revision, so without this they would keep showing the
 * old one, with a reference to a term that is deleted after the merge.
 */
class TermMergeEventSubscriber implements EventSubscriberInterface {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ReferenceFinderInterface $referenceFinder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      TermMergeEventNames::TERMS_MERGED => 'termsMerged',
    ];
  }

  /**
   * Update the quantity revision in logs after terms are merged.
   *
   * @param \Drupal\term_merge\TermsMergedEvent $event
   *   The terms merged event.
   */
  public function termsMerged(TermsMergedEvent $event): void {

    // Bail if logs do not have quantities.
    if (!$this->entityTypeManager->hasDefinition('log') || !isset($this->entityFieldManager->getBaseFieldDefinitions('log')['quantity'])) {
      return;
    }

    // Get the current revision of quantities that reference the target term.
    $revisions = [];
    foreach ($this->referenceFinder->findReferencesFor($event->getTargetTerm())['quantity'] ?? [] as $quantity) {
      $revisions[$quantity->id()] = $quantity->getRevisionId();
    }
    if (empty($revisions)) {
      return;
    }

    // Update logs that reference an older revision of any of them.
    $log_storage = $this->entityTypeManager->getStorage('log');
    $log_ids = $log_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('quantity.target_id', array_keys($revisions), 'IN')
      ->execute();
    /** @var \Drupal\log\Entity\LogInterface $log */
    foreach ($log_storage->loadMultiple($log_ids) as $log) {
      $changed = FALSE;
      $values = $log->get('quantity')->getValue();
      foreach ($values as &$value) {
        $revision = $revisions[$value['target_id']] ?? $value['target_revision_id'];
        if ($revision != $value['target_revision_id']) {
          $value = ['target_id' => $value['target_id'], 'target_revision_id' => $revision];
          $changed = TRUE;
        }
      }
      unset($value);
      if ($changed) {
        $log->set('quantity', $values);
        $log->setNewRevision(TRUE);
        $log->setRevisionLogMessage($this->t('Updated quantities after terms were merged into %term.', ['%term' => $event->getTargetTerm()->label()])->render());
        $log->save();
      }
    }
  }

}
