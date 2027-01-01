<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\QuickForm;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\Purchases as PurchaseReader;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;
use Drupal\farm_waterfowl\Units;

/**
 * Purchases quick form.
 *
 * Feed and supplies are both in sight, with buttons that fill in what was
 * bought before. A trip to the store can have a few of each.
 */
#[QuickForm(
  id: 'purchases',
  label: new TranslatableMarkup('Purchases'),
  description: new TranslatableMarkup('Record feed and supplies that were bought, and what they cost.'),
  helpText: new TranslatableMarkup('This keeps track of spending. It isn’t an inventory, so nothing is taken off when you feed.'),
  permissions: [
    'create waterfowl_purchase log',
    'see waterfowl money',
  ],
)]
class Purchases extends QuickFormBase {

  use PhoneFormTrait;

  /**
   * How many feeds, and how many supplies, fit in one entry.
   */
  protected const int ROWS = 3;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FeedGroups $feedGroups,
    protected PurchaseReader $purchases,
    protected PurchaseRecorder $recorder,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
    protected Units $units,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form = $this->birdForm($form, 'purchases', 'farm_waterfowl.purchases');
    $form['#attached']['library'][] = 'farm_waterfowl/purchases';
    $form['#attached']['drupalSettings']['farmWaterfowl']['symbol'] = $this->units->symbol();
    $form['#attached']['drupalSettings']['farmWaterfowl']['weight'] = $unit = $this->units->weight();
    $form['#attached']['drupalSettings']['farmWaterfowl']['recent'] = $this->purchases->recent();

    $feeds = $this->feedGroups->feeds();
    $settings = Url::fromRoute('farm_waterfowl.settings');
    $may_set = $settings->access($this->currentUser);
    $form['feed'] = $this->card($this->t('Feed'), 'feed') + ($feeds
      ? $this->rows('feed', $this->t('More feed'), fn (array $parents) => $this->feedFields($parents, array_combine($feeds, $feeds)))
      : []);
    $form['feed']['hint'] = match (TRUE) {
      !$feeds && $may_set => $this->hint($this->t('There are no feeds to pick from yet. <a href=":url">Add your feeds</a> first, and they will show here.', [':url' => $settings->toString()])),
      !$feeds => $this->hint($this->t('There are no feeds to pick from yet. A manager can add them in the waterfowl settings.')),
      $may_set => $this->hint($this->t('Loose feed? Leave Bags blank and enter all the @unit. Another feed? <a href=":url">Add it to the list</a>.', ['@unit' => $unit, ':url' => $settings->toString()])),
      default => $this->hint($this->t('Loose feed? Leave Bags blank and enter all the @unit.', ['@unit' => $unit])),
    };

    $form['supplies'] = $this->card($this->t('Supplies'), 'item') + $this->rows('item', $this->t('More supplies'), $this->itemFields(...));

    $form['trip'] = [
      '#type' => 'details',
      '#title' => $this->t('Where, when or a note'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set']],
      'from' => $this->textField($this->t('Bought from'), ['trip', 'from'], 255),
      'date' => $this->dateField($this->t('Bought on, if not today'), ['trip', 'date'], $this->time->getCurrentTime()),
      'note' => $this->textField($this->t('Short note'), ['trip', 'note'], 1000),
    ];
    $all = Url::fromUserInput('/logs/waterfowl_purchase');
    $form['all'] = [
      '#type' => 'link',
      '#title' => $this->t('All purchases'),
      '#url' => $all,
      '#access' => $all->access($this->currentUser),
    ];
    return $form;
  }

  /**
   * Build a card with room for the buttons that repeat a purchase.
   */
  protected function card(TranslatableMarkup $title, string $part): array {
    return [
      '#type' => 'fieldset',
      '#title' => $title,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__set', "purchases__$part"]],
      'repeat' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['sales__amounts', 'purchases__repeat'], 'data-part' => $part],
      ],
    ];
  }

  /**
   * Build the rows of a card. All but the first open with a tap.
   */
  protected function rows(string $part, TranslatableMarkup $more, callable $fields): array {
    $row = fn (int $number) => [
      '#type' => 'container',
      '#attributes' => ['class' => ['purchases__row']],
    ] + $fields(['bought', "$part$number"]);
    return [
      'first' => $row(1),
      'more' => [
        '#type' => 'details',
        '#title' => $more,
        '#attributes' => ['class' => ['daily-round__more', 'purchases__more']],
        '#weight' => 10,
      ] + array_map($row, range(2, self::ROWS)),
    ];
  }

  /**
   * Build the boxes for one feed.
   */
  protected function feedFields(array $parents, array $feeds): array {
    $size = $this->numberField($this->t('@unit a bag', ['@unit' => $this->units->weight()]), [...$parents, 'size']);
    $size['#attributes']['inputmode'] = 'decimal';
    return [
      'feed' => $this->selectField($this->t('Which feed'), [...$parents, 'feed'], $feeds),
      'amounts' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['daily-round__eggs', 'purchases__amounts']],
        'bags' => $this->numberField($this->t('Bags'), [...$parents, 'bags']),
        'size' => $size,
        'cost' => $this->priceField($this->t('Cost for all, @symbol', ['@symbol' => $this->units->symbol()]), [...$parents, 'cost']),
      ],
    ];
  }

  /**
   * Build the boxes for something else.
   */
  protected function itemFields(array $parents): array {
    $kinds = PurchaseReader::kinds();
    unset($kinds['feed'], $kinds['other']);
    $kind = $this->selectField($this->t('What it’s for'), [...$parents, 'kind'], $kinds);
    $kind['#empty_option'] = $this->t('Other supplies');
    return [
      'name' => $this->textField($this->t('What you bought'), [...$parents, 'name'], 150),
      'amounts' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['birds__pair']],
        'number' => $this->numberField($this->t('How many'), [...$parents, 'number']),
        'cost' => $this->priceField($this->t('Cost for all, @symbol', ['@symbol' => $this->units->symbol()]), [...$parents, 'cost']),
      ],
      'kind' => $kind,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if ($error = $this->validateBirds($form_state->getValues())) {
      $form_state->setErrorByName('', $error);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->submitBirds($form_state->getValues());
  }

}
