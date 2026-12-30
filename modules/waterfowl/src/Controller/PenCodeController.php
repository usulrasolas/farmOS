<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\FlockList;
use Drupal\farm_waterfowl\Places;

/**
 * Prints a code for each pen that opens the daily round at its flock.
 *
 * The browser draws the codes, so that nothing is sent to another site.
 */
class PenCodeController extends ControllerBase {

  public function __construct(
    protected FlockList $flockList,
    protected Places $places,
    protected TimeInterface $time,
  ) {}

  /**
   * Show the codes.
   */
  public function show(): array {
    $flocks = $this->flockList->load();
    $codes = [];
    foreach ($flocks as ['flock' => $flock]) {
      $places = array_map(fn (AssetInterface $place) => (string) $place->label(), $this->places->of($flock, $this->time->getCurrentTime()));
      $codes[] = [
        'id' => $flock->id(),
        'name' => $flock->label(),
        'place' => implode(', ', $places),
        'path' => Url::fromUserInput('/quick/daily_round', ['query' => ['flock' => $flock->id()]])->toString(),
      ];
    }
    return [
      '#type' => 'inline_template',
      '#template' => <<<'TWIG'
        <div class="pen-codes">
          <div class="pen-codes__setup">
            {% if codes %}
              <p>{{ 'Print this page, cut out the codes, and hang each one at its pen. Scanning it with a phone’s camera opens the daily round at that flock. A phone that isn’t logged in asks for the login first.'|t }}</p>
              <label for="pen-codes-address">{{ 'Address of the site'|t }}</label>
              <input id="pen-codes-address" class="form-element form-text" type="url" autocomplete="off">
              <p class="pen-codes__warning" role="status" hidden></p>
              <button class="button button--primary" type="button">{{ 'Print'|t }}</button>
            {% else %}
              <p>{{ 'There is no flock yet.'|t }} <a href="{{ flocks }}">{{ 'Add a flock'|t }}</a></p>
            {% endif %}
          </div>
          <div class="pen-codes__sheet">
            {% for code in codes %}
              <section data-flock="{{ code.id }}" data-path="{{ code.path }}">
                <h2>{{ code.name }}</h2>
                {% if code.place %}<p>{{ code.place }}</p>{% endif %}
                <svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="{{ 'Code for @flock'|t({'@flock': code.name}) }}"></svg>
                <p class="pen-codes__link"></p>
              </section>
            {% endfor %}
          </div>
        </div>
        TWIG,
      '#context' => ['codes' => $codes, 'flocks' => Url::fromUserInput('/quick/flocks')->toString()],
      '#attached' => ['library' => ['farm_waterfowl/pen_codes']],
      '#cache' => ['max-age' => 0],
    ];
  }

}
