<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\Markup;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BandList;
use Drupal\farm_waterfowl\BandLookup;
use Drupal\farm_waterfowl\BirdRegister;
use Drupal\farm_waterfowl\EggArt;
use Drupal\farm_waterfowl\Form\NameForm;
use Drupal\farm_waterfowl\Form\PhotoForm;
use Drupal\farm_waterfowl\Photos;

/**
 * Shows a trading card of a bird, to print.
 */
class CardController extends ControllerBase {

  public function __construct(
    protected BandLookup $lookup,
    protected Photos $photos,
    protected BirdRegister $register,
  ) {}

  /**
   * Show the card, and add a name and a photo to it.
   */
  public function card(AssetInterface $asset): array {
    $about = $this->lookup->about($asset);
    $hatched = (int) $asset->get('birthdate')->value;
    $colors = $this->register->colors();
    $band = BandList::format((string) BirdRegister::band($asset), $colors);
    $names = fn (array $assets) => implode(' × ', array_map(fn (AssetInterface $other) => $other->label(), $assets));
    $facts = array_filter([
      // Without a name the band is the title.
      (string) $this->t('Band') => $about['name'] === '' ? '' : $band,
      (string) $this->t('Hatched') => $hatched ? date('F j, Y', $hatched) : '',
      (string) $this->t('Parents') => $names($about['parents']),
      (string) $this->t('Flock') => $about['flock'] ? $names([$about['flock']]) : '',
    ], fn (string $fact) => $fact !== '');
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['bird-card-page']],
      '#attached' => ['library' => ['farm_waterfowl/card']],
      '#cache' => ['max-age' => 0],
      'card' => [
        '#type' => 'inline_template',
        '#template' => <<<'TWIG'
          <article class="bird-card{{ goose ? ' bird-card--goose' }}">
            <header>
              <h2{{ title|length > 16 ? ' class="bird-card__long"' }}>{{ title }}</h2>
              {% if ring %}<span class="bird-card__ring" style="border-color: {{ ring }}"></span>{% endif %}
            </header>
            <div class="bird-card__window">
              {% if photo %}<img class="bird-card__blur" src="{{ photo }}" alt=""><img class="bird-card__photo" src="{{ photo }}" alt="{{ 'Photo of @bird'|t({'@bird': title}) }}">{% else %}{{ egg }}{% endif %}
            </div>
            {% if breed %}<p class="bird-card__breed">{{ breed }}</p>{% endif %}
            <dl>{% for title, fact in facts %}<div><dt>{{ title }}</dt><dd>{{ fact }}</dd></div>{% endfor %}</dl>
            <footer><span>{{ site }}</span><span>{{ 'No. @number'|t({'@number': number}) }}</span></footer>
          </article>
          TWIG,
        '#context' => [
          'title' => $about['name'] ?: $band ?: $asset->label(),
          'ring' => self::ring(BandList::split($band, $colors)[0]),
          'goose' => (bool) preg_match('/\bgoose\b/i', $about['breed']),
          'breed' => $about['breed'],
          'photo' => $this->photos->newest($asset)?->createFileUrl(),
          'egg' => Markup::create(EggArt::svg(0)),
          'facts' => $facts,
          'site' => $this->config('system.site')->get('name'),
          'number' => sprintf('%03d', $asset->id()),
        ],
      ],
      'tools' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bird-card-page__tools']],
        'name' => $asset->access('update') && $asset->get('nickname')->access('edit') ? $this->formBuilder()->getForm(NameForm::class, $asset) : [],
        'photo' => $asset->access('update') ? $this->formBuilder()->getForm(PhotoForm::class, $asset) : [],
        'print' => [
          '#type' => 'inline_template',
          '#template' => '<button type="button" class="button" data-print hidden>{{ print }}</button>',
          '#context' => ['print' => $this->t('Print')],
        ],
        'record' => [
          '#type' => 'link',
          '#title' => $this->t('Open the full record'),
          '#url' => $asset->toUrl(),
        ],
      ],
    ];
  }

  /**
   * Get the CSS color of a band, or nothing if it can't be one.
   *
   * A browser leaves out a name that it doesn't know.
   */
  protected static function ring(string $color): string {
    $name = strtolower(str_replace(' ', '', $color));
    // CSS has silver and gold, but not copper.
    return $name === 'copper' ? '#b87333' : (preg_match('/^[a-z]+$/D', $name) ? $name : '');
  }

}
