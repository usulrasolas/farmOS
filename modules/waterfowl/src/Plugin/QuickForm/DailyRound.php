<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Plugin\QuickForm;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_quick\Attribute\QuickForm;
use Drupal\farm_quick\Plugin\QuickForm\QuickFormBase;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\FeedGroups;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\Holds;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\Places;
use Drupal\farm_waterfowl\Reminders;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\RoundSummary;
use Drupal\farm_waterfowl\Stock;
use Drupal\farm_waterfowl\Traits\PhoneFormTrait;
use Drupal\farm_waterfowl\Traits\ReminderListTrait;
use Drupal\farm_waterfowl\Units;

/**
 * Daily round quick form.
 *
 * The form works as a plain form. With JavaScript, js/daily_round.js sends the
 * round in the background and keeps it on the phone until it is saved.
 */
#[QuickForm(
  id: 'daily_round',
  label: new TranslatableMarkup('Daily round'),
  description: new TranslatableMarkup('Record feed, eggs, estimated bird counts and problems for every flock at once.'),
  helpText: new TranslatableMarkup('Fill in only what you did. Everything is optional.'),
  permissions: [
    'access asset collection',
    'create harvest log',
    'create observation log',
  ],
)]
class DailyRound extends QuickFormBase {

  use PhoneFormTrait;
  use ReminderListTrait;

  /**
   * How many days a flock without birds has to be quiet before it is folded.
   */
  protected const int QUIET_DAYS = 14;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    protected FlockList $flockList,
    protected FeedGroups $feedGroups,
    protected RoundRecorder $recorder,
    protected Places $places,
    protected UuidInterface $uuid,
    protected BirdRegister $register,
    protected Holds $holds,
    protected TimeInterface $time,
    protected Reminders $reminders,
    protected RoundSummary $summary,
    protected Units $units,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {

    // Each page needs its own round ID.
    $form['#cache']['max-age'] = 0;
    $form['#attributes']['class'][] = 'daily-round';

    $flocks = $this->flockList->load();
    if (!$flocks) {
      $form['empty'] = $this->noFlocks('daily_round');
      $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Save'), '#access' => FALSE];
      return $form;
    }

    $form['round_id'] = [
      '#type' => 'hidden',
      '#default_value' => $this->uuid->generate(),
    ];
    if ($holds = $this->holdLines()) {
      $form['holds'] = [
        '#theme' => 'item_list',
        '#items' => $holds,
        '#attributes' => ['class' => ['daily-round__reminders', 'daily-round__holds']],
      ];
    }
    $form += $this->reminderLists($this->reminders->build(), 'daily-round__reminders');
    $form['day'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['daily-round__day']],
      'date' => $this->dateField($this->t('Day, if not today'), ['day', 'date'], $this->time->getCurrentTime()),
    ];
    if ($care = $this->careCard()) {
      $form['care'] = $care;
    }
    // Eggs are gathered in the morning, and the birds are fed in the evening.
    $morning = (int) date('G', $this->time->getCurrentTime()) < 12;
    $today = $this->summary->lines();
    if ($groups = $this->feedGroups->load()) {
      $form['feed'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Feed'),
        '#attributes' => ['class' => ['daily-round__flock', 'daily-round__feed'], 'data-part' => 'feed'],
      ];
      foreach ($groups as $key => $group) {
        $form['feed'][$key] = [
          '#type' => 'fieldset',
          '#title' => $this->name($group['name']),
          '#attributes' => ['class' => ['daily-round__member']],
          'today' => $this->todayLine(RoundSummary::feedKey($key), $today),
          'first' => $this->feedFields($group, $key, 0),
          'more' => [
            '#type' => 'details',
            '#title' => $this->t('Second feed'),
            '#open' => ($group['last'][1] ?? '') !== '',
            '#attributes' => ['class' => ['daily-round__more']],
            'second' => $this->feedFields($group, $key, 1),
          ],
        ];
      }
    }
    elseif ($this->currentUser->hasPermission('create input log')) {
      $form['feed'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Feed'),
        '#attributes' => ['class' => ['daily-round__flock', 'daily-round__feed'], 'data-part' => 'feed'],
        'empty' => $this->noFeedGroups(),
      ];
    }
    if (isset($form['feed'])) {
      // Not 0, which would put it above everything that has no weight.
      $form['feed']['#weight'] = $morning ? 20 : 5;
    }
    $form['flocks'] = ['#tree' => TRUE, '#weight' => 10];
    $quiet = $this->quietFlocks($flocks);
    $counts = $this->register->flockCounts($this->time->getCurrentTime());
    foreach ($flocks as ['flock' => $flock, 'members' => $members]) {
      $card = $this->flockCard($flock, $members, $today, $counts[$flock->id()]['number'] ?? 0);
      if (in_array($flock->id(), $quiet, TRUE)) {
        // One line that opens, after the flocks that have birds.
        $card['#type'] = 'details';
        $card['#title'] = $this->t('@flock: no birds on record', ['@flock' => $flock->label()]);
        $card['#attributes']['class'][] = 'daily-round__quiet';
        $card['#weight'] = 100;
      }
      $form['flocks'][$flock->id()] = $card;
    }

    $form['stock'] = $this->stockCard($today);

    $form['actions'] = [
      '#type' => 'actions',
      '#weight' => 1000,
      'status' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['daily-round__status'], 'role' => 'status'],
      ],
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Save'),
        '#button_type' => 'primary',
      ],
    ];
    $form['#attached']['library'][] = 'farm_waterfowl/daily_round';
    $form['#attached']['drupalSettings']['farmWaterfowl'] = [
      'uid' => (int) $this->currentUser->id(),
      'saveUrl' => Url::fromRoute('farm_waterfowl.round')->toString(),
      'dayUrl' => Url::fromRoute('farm_waterfowl.round_day')->toString(),
      'changeUrl' => Url::fromRoute('farm_waterfowl.round_change')->toString(),
      'tokenUrl' => Url::fromRoute('system.csrftoken')->toString(),
      'loginUrl' => Url::fromRoute('user.login', [], ['query' => ['destination' => '/quick/daily_round']])->toString(),
    ];
    return $form;
  }

  /**
   * Find the flocks that have no birds and that nobody enters anything for.
   *
   * If no flock has birds, they just weren't entered yet, so none is quiet.
   *
   * @return array
   *   The IDs of the flocks.
   */
  protected function quietFlocks(array $flocks): array {
    $now = $this->time->getCurrentTime();
    $quiet = [];
    foreach ($flocks as ['flock' => $flock, 'members' => $members]) {
      if (!array_sum($this->register->total($flock, $now, $now))) {
        $ids = array_map(fn (AssetInterface $asset) => $asset->id(), [$flock, ...$members]);
        $used = $this->entityTypeManager->getStorage('log')->getQuery()
          ->accessCheck(FALSE)
          ->condition('quick', $this->getQuickId())
          ->condition('status', 'abandoned', '<>')
          ->condition('asset.target_id', $ids, 'IN')
          ->condition('timestamp', $now - self::QUIET_DAYS * 86400, '>')
          ->range(0, 1)
          ->execute();
        $quiet[] = $used ? NULL : $flock->id();
      }
    }
    return count($quiet) < count($flocks) ? array_filter($quiet) : [];
  }

  /**
   * Say why there are no feed boxes.
   */
  protected function noFeedGroups(): array {
    $settings = Url::fromRoute('farm_waterfowl.settings', [], ['query' => ['destination' => '/quick/daily_round']]);
    return $this->hint($settings->access($this->currentUser)
      ? $this->t('To record feed, first <a href=":url">say which flocks eat together</a>.', [':url' => $settings->toString()])
      : $this->t('To record feed, somebody who manages the settings has to say which flocks eat together.'));
  }

  /**
   * Build the boxes for one feed of a feeding group.
   *
   * The feed that the group had last is already picked. PHP makes the key an
   * integer when it happens to have no letters.
   */
  protected function feedFields(array $group, int|string $key, int $row): array {
    $feeds = $this->feedGroups->feeds();
    $amount = $this->numberField($this->t('Amount, @unit', ['@unit' => $group['unit']]), ['feed', $key, $row, 'amount']);
    $amount['#attributes']['inputmode'] = 'decimal';
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['daily-round__feeding']],
      'amount' => $amount,
      'type' => [
        '#type' => 'select',
        '#title' => $this->t('Feed'),
        '#options' => ['' => $this->t('Pick a feed')] + array_combine($feeds, $feeds),
        '#default_value' => $group['last'][$row] ?? '',
        '#parents' => ['feed', $key, $row, 'type'],
      ],
    ];
  }

  /**
   * List the eggs and birds that can't be sold because of a medicine.
   *
   * Everybody who does a round sees them. The link is only for those who may
   * open the form.
   */
  protected function holdLines(): array {
    $lines = [];
    $url = Url::fromUserInput('/quick/medicine');
    $link = $url->access($this->currentUser);
    foreach ($this->holds->current() as $treatment) {
      foreach ($this->holds->describe($treatment) as $line) {
        $text = $this->t('@line (@product)', ['@line' => $line, '@product' => $treatment['product']]);
        $lines[] = $link ? ['#type' => 'link', '#title' => $text, '#url' => $url] : ['#markup' => $text];
      }
    }
    return $lines;
  }

  /**
   * Build the card with the doses to give and the sick birds.
   */
  protected function careCard(): array {
    $card = [
      '#type' => 'fieldset',
      '#title' => $this->t('To look after'),
      '#tree' => TRUE,
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__care']],
    ];
    foreach ($this->reminders->doses() as $id => $dose) {
      $card['doses'][$id] = [
        '#type' => 'container',
        '#attributes' => ['data-care' => ''],
        'given' => [
          '#type' => 'checkbox',
          '#title' => $dose['given'] === NULL ? $this->t('Given now') : $this->t('Given again now'),
          '#field_prefix' => '<p class="daily-round__hint">' . Html::escape($dose['text']) . '</p>',
          '#parents' => ['doses', $id],
        ],
      ];
    }
    foreach ($this->reminders->sick() as $id => $report) {
      $card['open'][$id] = [
        '#type' => 'container',
        '#attributes' => ['data-care' => ''],
        'status' => [
          '#type' => 'radios',
          '#title' => $this->t('Sick or hurt: @report', ['@report' => $report['text']]),
          '#options' => [
            'better' => $this->t('Better'),
            'treated' => $this->t('Treated'),
            'died' => $this->t('Died'),
          ],
          '#attributes' => ['class' => ['birds__choice']],
          '#parents' => ['open', $id, 'status'],
        ],
      ];
    }
    if (isset($card['open'])) {
      $url = Url::fromUserInput('/quick/medicine');
      $card['medicine'] = $url->isRouted() && $url->access($this->currentUser)
        ? $this->hint($this->t('If it got a medicine, enter that on the <a href=":url">Medicine form</a> too, so that its eggs are held back.', [':url' => $url->toString()]))
        : [];
    }
    return isset($card['doses']) || isset($card['open']) ? $card : [];
  }

  /**
   * Build the card with the eggs and the feed that are left.
   */
  protected function stockCard(array $today): array {
    $lines = [];
    foreach (['eggs', 'feed'] as $part) {
      $lines[$part] = $this->todayLine(RoundSummary::STOCK . "-$part", $today);
      $lines[$part]['#attributes']['class'][] = 'daily-round__average';
    }
    $card = [
      '#type' => 'fieldset',
      '#title' => $this->t('What is left'),
      '#attributes' => ['class' => ['daily-round__flock', 'daily-round__stock'], 'data-part' => 'stock'],
      '#weight' => 30,
      'lines' => $lines,
      'start' => isset($today[RoundSummary::STOCK . '-eggs']) ? [] : $this->hint($this->t('Count the eggs you have once. From then on this keeps track of what is gathered, sold, set and used.')),
      'today' => $this->todayLine(RoundSummary::STOCK, $today),
      'used' => [
        '#type' => 'details',
        '#title' => $this->t('Eggs used, broken or given away'),
        '#attributes' => ['class' => ['daily-round__more']],
        'eggs' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['daily-round__eggs']],
          'table' => $this->numberField($this->t('Table eggs'), ['stock', 'used_table']),
          'hatching' => $this->numberField($this->t('Hatching'), ['stock', 'used_hatching']),
        ],
      ],
      'count' => [
        '#type' => 'details',
        '#title' => $this->t('Count is really…'),
        '#attributes' => ['class' => ['daily-round__more']],
        'eggs' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['daily-round__eggs']],
          'table' => $this->numberField($this->t('Table eggs'), ['stock', 'table']),
          'hatching' => $this->numberField($this->t('Hatching'), ['stock', 'hatching']),
        ],
      ],
    ];
    foreach ($this->feedGroups->feeds() as $feed) {
      $key = Stock::feedKey($feed);
      $field = $this->numberField($this->t('@feed left, @unit', ['@feed' => $feed, '@unit' => $this->units->weight()]), ['stock', 'feed', $key]);
      $field['#attributes']['inputmode'] = 'decimal';
      $card['count']['feed'][$key] = $field;
    }
    return $card;
  }

  /**
   * Build the card for one flock and the flocks inside it.
   */
  protected function flockCard(AssetInterface $flock, array $members, array $today, int $unbanded): array {
    $id = $flock->id();
    $places = array_map(fn (AssetInterface $place) => $place->label(), $this->places->movedTo($flock, $this->time->getCurrentTime()));
    $card = [
      '#type' => 'fieldset',
      '#title' => $this->name($flock->label()),
      '#attributes' => ['class' => ['daily-round__flock'], 'data-part' => 'eggs count'],
      'place' => [
        '#plain_text' => implode(', ', $places),
        '#prefix' => '<div class="daily-round__place">',
        '#suffix' => '</div>',
        '#access' => (bool) $places,
      ],
      'today' => $this->todayLine(RoundSummary::flockKey($id), $today),
      'eggs' => $this->eggFields($flock),
    ];

    foreach ($members as $member) {
      $card['members'][$member->id()] = [
        '#type' => 'fieldset',
        '#title' => $this->name($member->label()),
        '#attributes' => ['class' => ['daily-round__member'], 'data-part' => 'eggs'],
        'today' => $this->todayLine(RoundSummary::flockKey($member->id()), $today),
        'eggs' => $this->eggFields($member),
      ];
    }
    if ($members) {
      $card['eggs']['#prefix'] = '<p class="daily-round__hint" data-part="eggs">' . $this->t('Eggs you can’t match to a nest below') . '</p>';
    }

    $card['count'] = $this->numberField($this->t('Birds, about'), ['flocks', $id, 'count']);
    $card['count']['#wrapper_attributes']['data-part'] = 'count';
    // The phone shows it once a number is typed. Counts that were made without
    // knowing the average are worth more in it.
    $card['average'] = $this->todayLine(RoundSummary::averageKey($id), $today);
    $card['average']['#attributes']['class'][] = 'daily-round__average';
    $card['average']['#attributes']['class'][] = 'daily-round__blind';
    $card['average']['#attributes']['data-part'] = 'count';
    $problem = ['flocks', $id, 'problem'];
    $died = ['visible' => [":input[name=\"flocks[$id][problem][kind]\"]" => ['value' => 'died']]];
    $card['problem'] = [
      '#type' => 'details',
      '#title' => $this->t('Problem'),
      '#attributes' => ['class' => ['daily-round__problem']],
      'kind' => [
        '#type' => 'radios',
        '#title' => $this->t('What happened?'),
        '#options' => [
          'died' => $this->t('Died'),
          'sick' => $this->t('Sick or hurt'),
          'other' => $this->t('Other'),
        ],
        '#parents' => [...$problem, 'kind'],
      ],
      'cause' => [
        '#type' => 'radios',
        '#title' => $this->t('Cause'),
        '#options' => ['' => $this->t('Not known')] + BirdRecorder::causes(),
        '#default_value' => '',
        '#parents' => [...$problem, 'cause'],
        '#states' => $died,
      ],
      'number' => $this->numberField($this->t('How many birds'), [...$problem, 'number']),
      'band' => [
        '#type' => 'textfield',
        '#title' => $this->t('Band color and number'),
        '#description' => $this->t('If it died, this takes the bird off record.'),
        '#maxlength' => 64,
        '#attributes' => ['autocomplete' => 'off'],
        '#parents' => [...$problem, 'band'],
      ],
      'keep' => [
        '#type' => 'radios',
        '#title' => $this->formatPlural($unbanded, 'If it had no band, take it off the 1 bird without a band?', 'If it had no band, take it off the @count birds without bands?'),
        '#options' => [
          '' => $this->t('Yes'),
          'yes' => $this->t('No, only report it'),
        ],
        '#default_value' => '',
        '#parents' => [...$problem, 'keep'],
        '#states' => $died,
        '#access' => $unbanded > 0,
      ],
      'note' => [
        '#type' => 'textarea',
        '#title' => $this->t('What you saw'),
        '#rows' => 2,
        '#parents' => [...$problem, 'note'],
      ],
      // The script fills this in and adds the button. Without it there is none.
      'photo' => [
        '#type' => 'hidden',
        '#attributes' => ['data-photo' => TRUE],
        '#parents' => [...$problem, 'photo'],
      ],
    ];
    return $card;
  }

  /**
   * Build the line with what was already saved today.
   *
   * It is there when it is empty too, so that a save can fill it in. Each entry
   * links to its page, and with JavaScript it is changed right here.
   */
  protected function todayLine(string $key, array $today): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => ['class' => ['daily-round__today'], 'data-today' => $key],
      '#value' => '',
    ] + (isset($today[$key]) ? [
      'line' => [
        '#type' => 'inline_template',
        '#template' => '{{ title }}{% for entry in entries %}{{ loop.first ? " " : " · " }}{% if entry.url %}<a href="{{ entry.url }}" data-entry="{{ entry.data }}">{{ entry.text }}</a>{% else %}{{ entry.text }}{% endif %}{% endfor %}',
        '#context' => [
          'title' => $today[$key]['title'],
          'entries' => array_map(fn (array $entry) => $entry + ['data' => json_encode($entry)], $today[$key]['entries']),
        ],
      ],
    ] : []);
  }

  /**
   * Build the egg boxes for a flock.
   */
  protected function eggFields(AssetInterface $flock): array {
    $titles = [
      'table' => $this->t('Table eggs'),
      'hatching' => $this->t('Hatching'),
      'cracked' => $this->t('Cracked'),
    ];
    $fields = ['#type' => 'container', '#attributes' => ['class' => ['daily-round__eggs'], 'data-part' => 'eggs']];
    foreach ($titles as $grade => $title) {
      $fields[$grade] = $this->numberField($title, ['flocks', $flock->id(), $grade]);
    }
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    // Sending the same page again saves nothing, and submitForm() says so.
    if ($this->recorder->wasSaved((string) $form_state->getValue('round_id'))) {
      return;
    }
    try {
      $this->recorder->validate($form_state->getValues());
    }
    catch (InvalidRoundException $e) {
      $form_state->setErrorByName('', $e->getMessage());
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $logs = $this->recorder->record([
      'id' => $form_state->getValue('round_id'),
      'day' => $form_state->getValue('day'),
      'doses' => $form_state->getValue('doses'),
      'open' => $form_state->getValue('open'),
      'stock' => $form_state->getValue('stock'),
      'feed' => $form_state->getValue('feed'),
      'flocks' => $form_state->getValue('flocks'),
    ]);
    if ($logs) {
      $this->messenger()->addStatus($this->formatPlural(count($logs), 'Saved 1 record.', 'Saved @count records.'));
    }
    else {
      $this->messenger()->addWarning($this->t('This page was already saved, so nothing was saved this time. Enter anything new here.'));
    }
  }

}
