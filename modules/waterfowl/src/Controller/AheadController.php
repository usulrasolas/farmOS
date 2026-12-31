<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\Breeds;
use Drupal\farm_waterfowl\ForSale;
use Drupal\farm_waterfowl\HatchMath;
use Drupal\farm_waterfowl\HatchPlan;
use Drupal\farm_waterfowl\Holds;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows what can be sold today, and plans a hatch.
 */
class AheadController extends ControllerBase {

  public function __construct(
    protected ForSale $forSale,
    protected HatchPlan $hatchPlan,
    protected Breeds $breeds,
    protected TimeInterface $time,
  ) {}

  /**
   * Show the text for buyers, to copy or to share.
   */
  public function forSale(): array {
    $text = $this->forSale->text();
    $notes = $this->forSale->read()['notes'];
    return $this->build([
      'text' => $text === '' ? $this->text($this->t('There is nothing on record to sell right now.')) : [
        '#type' => 'inline_template',
        '#template' => '<label for="waterfowl-for-sale">{{ label }}</label><textarea id="waterfowl-for-sale" class="form-element form-textarea" rows="{{ rows }}">{{ text }}</textarea><p class="for-sale__buttons"><button type="button" class="button button--primary" data-for-sale="copy" hidden>{{ copy }}</button> <button type="button" class="button" data-for-sale="share" hidden>{{ share }}</button> <span role="status"></span></p>',
        '#context' => [
          'label' => $this->t('For Facebook or a message. Change it as you like, that isn’t saved.'),
          'text' => $text,
          // Long lines wrap on a phone.
          'rows' => (int) ceil(1.5 * substr_count($text, "\n")) + 2,
          'copy' => $this->t('Copy'),
          'share' => $this->t('Share'),
        ],
        '#attached' => ['library' => ['farm_waterfowl/for_sale']],
      ],
      'notes' => $notes ? ['#theme' => 'item_list', '#title' => $this->t('Only for you'), '#items' => $notes] : [],
      'how' => $this->text($this->t('Eggs are what is left by the records, and young are those without bands. What is promised or on hold isn’t in it. Adult birds aren’t in it either.')),
      'prices' => Url::fromRoute('farm_waterfowl.settings')->access() ? ['#type' => 'link', '#title' => $this->t('Change the price list'), '#url' => Url::fromRoute('farm_waterfowl.settings')] : [],
    ]);
  }

  /**
   * Show how many eggs to set, and when.
   */
  public function plan(Request $request): array {
    $sent = array_map(fn (mixed $value) => is_string($value) ? trim($value) : '', $request->query->all()) + ['breed' => '', 'number' => '', 'day' => ''];
    $breeds = array_keys($this->breeds->load());
    $today = Holds::day($this->time->getCurrentTime());
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $sent['day']) ?: NULL;
    $is_day = $day?->format('Y-m-d') === $sent['day'];
    $number = preg_match('/^[1-9]\d{0,3}$/D', $sent['number']) ? (int) $sent['number'] : NULL;
    $plan = $number && $is_day ? $this->hatchPlan->read($sent['breed'], $number, $sent['day']) : NULL;
    return $this->build([
      'form' => [
        '#type' => 'inline_template',
        '#template' => '<form class="hatch-plan" action="{{ url }}" method="get"><label>{{ number_label }}<input class="form-element" name="number" type="number" inputmode="numeric" min="1" max="9999" value="{{ number }}" required></label><label>{{ breed_label }}<select class="form-element form-element--type-select" name="breed">{% for name in breeds %}<option{{ name == breed ? " selected" }}>{{ name }}</option>{% endfor %}</select></label><label>{{ day_label }}<input class="form-element" name="day" type="date" min="{{ today }}" value="{{ day }}" required></label><button class="button button--primary" type="submit">{{ button }}</button></form>',
        '#context' => [
          'url' => Url::fromRoute('farm_waterfowl.plan')->toString(),
          'number_label' => $this->t('How many young'),
          'breed_label' => $this->t('Breed'),
          'day_label' => $this->t('Hatched by'),
          'button' => $this->t('Plan'),
          'number' => $number,
          'breeds' => $breeds,
          'breed' => $sent['breed'],
          'day' => $is_day ? $sent['day'] : '',
          'today' => $today,
        ],
      ],
      'plan' => $plan ? $this->planCard($plan, $sent['breed'], (int) $number) : [],
    ]);
  }

  /**
   * Build the answer.
   */
  protected function planCard(array $plan, string $breed, int $number): array {
    $values = [
      // Unknown without enough hatches, and then no text has it.
      '@eggs' => (string) $plan['eggs'],
      '@breed' => $breed,
      '@day' => Holds::format($plan['set']),
      '@hatched' => $plan['hatched'],
      '@of' => $plan['of'],
      '@percent' => HatchMath::percent($plan['of'] ? $plan['hatched'] / $plan['of'] : NULL),
      '@number' => $number,
      '@earliest' => Holds::format($plan['earliest']),
    ];
    $rows = [];
    foreach (['set' => $this->t('Set'), 'candle' => $this->t('Candle'), 'lockdown' => $this->t('To the hatcher'), 'hatch' => $this->t('Hatch')] as $step => $title) {
      $rows[] = [$title, Holds::format($plan[$step])];
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'section',
      '#attributes' => ['class' => ['flock-reports__card']],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $plan['eggs'] === NULL ? $this->t('Set the @breed eggs by @day', $values) : $this->t('Set @eggs @breed eggs by @day', $values),
      ],
      'late' => $plan['late'] ? $this->text($this->t('That day is over. Eggs that you set today hatch around @earliest.', $values)) : [],
      'steps' => ['#type' => 'table', '#rows' => $rows, '#sticky' => FALSE],
      'why' => $this->text(match (TRUE) {
        $plan['of'] === 0 => $this->t('How many eggs that takes isn’t known yet. It needs the hatch of at least 30 eggs on record.'),
        $plan['eggs'] === NULL => $this->t('Only @hatched of @of eggs hatched so far, which is too few to say how many eggs would do.', $values),
        $plan['same'] => $this->t('@hatched of @of @breed eggs hatched so far (@percent). With this many eggs, fewer than @number hatch about once in 40 times.', $values),
        default => $this->t('Too few @breed eggs were hatched to go by, so this goes by all breeds: @hatched of @of eggs (@percent). With this many eggs, fewer than @number hatch about once in 40 times.', $values),
      }),
    ];
  }

  /**
   * Build a page.
   */
  protected function build(array $content): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['flock-reports']],
      '#attached' => ['library' => ['farm_waterfowl/reports']],
      '#cache' => ['max-age' => 0],
    ] + $content;
  }

  /**
   * Build a line of text.
   */
  protected function text(\Stringable $text): array {
    return ['#type' => 'html_tag', '#tag' => 'p', '#value' => $text];
  }

}
