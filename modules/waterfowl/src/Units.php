<?php

declare(strict_types=1);

namespace Drupal\farm_waterfowl;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Says in which currency and weight the farm works, and writes money.
 */
class Units {

  /**
   * The weights to pick from.
   */
  public const array WEIGHTS = ['lb', 'kg'];

  /**
   * What is used if the settings say nothing.
   */
  protected const array DEFAULTS = ['currency' => 'USD', 'currency_symbol' => '$', 'weight_unit' => 'lb'];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Get the code of the currency, which is the unit of each amount of money.
   */
  public function currency(): string {
    return $this->setting('currency');
  }

  /**
   * Get what is written in front of an amount of money.
   */
  public function symbol(): string {
    return $this->setting('currency_symbol');
  }

  /**
   * Get the unit that feed is bought and counted in.
   */
  public function weight(): string {
    return $this->setting('weight_unit');
  }

  /**
   * Write an amount that is in hundredths, such as cents.
   */
  public function money(float $cents): string {
    return ($cents < 0 ? '-' : '') . $this->symbol() . number_format(abs($cents) / 100, 2);
  }

  /**
   * Read a setting.
   */
  protected function setting(string $name): string {
    return (string) ($this->configFactory->get('farm_waterfowl.settings')->get($name) ?: self::DEFAULTS[$name]);
  }

}
