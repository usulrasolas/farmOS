<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Form\FormState;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use Drupal\farm_waterfowl\Ledger;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\farm_waterfowl\Stock;
use Drupal\farm_waterfowl\Units;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests for the settings that differ from farm to farm.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class UnitsTest extends WaterfowlTestBase {

  /**
   * Work in euros and kilograms.
   */
  protected function setMetric(): void {
    $this->config('farm_waterfowl.settings')->set('currency', 'EUR')->set('currency_symbol', '€')->set('weight_unit', 'kg')->save();
  }

  /**
   * Save an entry.
   */
  protected function save(string $recorder, array $entry): array {
    return \Drupal::service($recorder)->record(['id' => \Drupal::service('uuid')->generate()] + $entry);
  }

  /**
   * Submit the settings form, with what is on it but for some values.
   */
  protected function submit(array $values): array {
    $form_state = (new FormState())->setValues($values + ['feeds' => 'Layer', 'feed_groups' => []]);
    \Drupal::formBuilder()->submitForm(WaterfowlSettingsForm::class, $form_state);
    return array_keys($form_state->getErrors());
  }

  /**
   * A new site starts with lists that suit any farm.
   */
  public function testNewSite(): void {
    $path = \Drupal::service('extension.list.module')->getPath('farm_waterfowl');
    $new = Yaml::decode((string) file_get_contents("$path/config/install/farm_waterfowl.settings.yml"));
    $this->assertSame(['Starter', 'Grower', 'Layer', 'Scratch'], $new['feeds']);
    $this->assertSame(['Duck', 'Call duck', 'Goose'], array_column($new['breeds'], 'name'));
    $this->assertSame(['USD', '$', 'lb', FALSE], [$new['currency'], $new['currency_symbol'], $new['weight_unit'], $new['login_dashboard']]);
  }

  /**
   * Another currency and weight are used in names, amounts, texts and boxes.
   */
  public function testOtherUnits(): void {
    $this->setMetric();
    $flock = $this->createFlock('Farm ducks');
    [$feed, $straw] = $this->save(PurchaseRecorder::class, [
      'bought' => [
        'feed1' => ['feed' => 'Scratch', 'bags' => '2', 'size' => '25', 'cost' => '€30'],
        'item1' => ['name' => 'Straw', 'cost' => '8'],
      ],
    ]);
    $this->assertSame('Bought 2 × 25 kg Scratch, €30.00 (€0.60 a kg)', $feed->label());
    $this->assertSame('Bought Straw, €8.00', $straw->label());
    $units = array_map(fn ($quantity) => $quantity->get('units')->entity->label(), $feed->get('quantity')->referencedEntities());
    $this->assertSame(['kg', 'EUR', 'bags'], $units);

    [$sale] = $this->save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '12', 'price' => '4', 'flock' => $flock->id()]]]);
    $this->assertStringContainsString('€4.00', (string) $sale->label());
    $this->assertSame(['kg'], array_values(array_filter(array_unique(array_column(\Drupal::service(Ledger::class)->rows((int) date('Y', \Drupal::time()->getCurrentTime())), 'unit')), fn ($unit) => in_array($unit, Units::WEIGHTS, TRUE))));

    // What is left is counted in the same unit as what is bought.
    [$count] = $this->save(RoundRecorder::class, ['stock' => ['feed' => [Stock::feedKey('Scratch') => '40']]]);
    $this->assertStringContainsString('40 kg Scratch', (string) $count->label());
    $this->assertStringContainsString('Scratch 40 kg', \Drupal::service(Stock::class)->lines()['feed']);
    $round = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $this->assertStringContainsString('Scratch left, kg', (string) \Drupal::service('renderer')->renderInIsolation($round));

    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'purchases');
    $this->assertSame(['€', 'kg'], [$form['#attached']['drupalSettings']['farmWaterfowl']['symbol'], $form['#attached']['drupalSettings']['farmWaterfowl']['weight']]);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($form);
    $this->assertStringContainsString('kg a bag', $html);
    $this->assertStringContainsString('Cost for all, €', $html);
    $this->assertDoesNotMatchRegularExpression('/\$|\blb\b/', strip_tags($html));
  }

  /**
   * Money is written with the sign in front, also below zero.
   */
  public function testMoney(): void {
    $units = \Drupal::service(Units::class);
    $this->assertSame(['$1,234.50', '-$0.05', '$0.00'], array_map($units->money(...), [123450, -5, 0]));
  }

  /**
   * The units can be set until there are records in them.
   */
  public function testSettings(): void {
    $get = fn (string $key) => \Drupal::configFactory()->reset()->get('farm_waterfowl.settings')->get($key);
    $this->assertSame(['currency'], $this->submit(['currency' => 'euro']));
    $this->assertSame(['currency_symbol'], $this->submit(['currency_symbol' => '5']));
    $this->assertSame([], $this->submit(['currency' => 'EUR', 'currency_symbol' => '€', 'weight_unit' => 'kg', 'login_dashboard' => 1]));
    $this->assertSame(['EUR', '€', 'kg', TRUE], array_map($get, ['currency', 'currency_symbol', 'weight_unit', 'login_dashboard']));

    // A purchase without feed fixes the currency, and one of feed the weight.
    $this->save(PurchaseRecorder::class, ['bought' => ['item1' => ['name' => 'Straw', 'cost' => '8']]]);
    $form = \Drupal::formBuilder()->getForm(WaterfowlSettingsForm::class);
    $this->assertSame([TRUE, FALSE], [$form['currency']['#disabled'], $form['weight_unit']['#disabled']]);
    $this->save(PurchaseRecorder::class, ['bought' => ['feed1' => ['feed' => 'Layer', 'size' => '25', 'cost' => '8']]]);
    $form = \Drupal::formBuilder()->getForm(WaterfowlSettingsForm::class);
    $this->assertTrue($form['weight_unit']['#disabled']);
    $this->submit(['currency' => 'USD', 'weight_unit' => 'lb']);
    $this->assertSame(['EUR', 'kg'], array_map($get, ['currency', 'weight_unit']));
  }

  /**
   * A site from before these settings stays as it was.
   */
  public function testUpdate(): void {
    $config = $this->config('farm_waterfowl.settings');
    foreach (['currency', 'currency_symbol', 'weight_unit', 'login_dashboard'] as $key) {
      $config->clear($key);
    }
    $config->save();
    $before = $config->getRawData();
    // The code is there before the update runs.
    $units = \Drupal::service(Units::class);
    $this->assertSame(['USD', '$', 'lb'], [$units->currency(), $units->symbol(), $units->weight()]);

    require_once dirname(__DIR__, 3) . '/farm_waterfowl.post_update.php';
    farm_waterfowl_post_update_units();
    $added = ['currency' => 'USD', 'currency_symbol' => '$', 'weight_unit' => 'lb', 'login_dashboard' => TRUE];
    $this->assertEquals($before + $added, $this->config('farm_waterfowl.settings')->getRawData());

    // Running it again changes nothing.
    $this->config('farm_waterfowl.settings')->set('login_dashboard', FALSE)->save();
    farm_waterfowl_post_update_units();
    $this->assertFalse($this->config('farm_waterfowl.settings')->get('login_dashboard'));
  }

}
