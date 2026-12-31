<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\Controller\ReportController;
use Drupal\farm_waterfowl\PurchaseRecorder;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\farm_waterfowl\SaleRecorder;
use Drupal\log\Entity\LogInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests who can see what was sold and spent.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class MoneyTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_role', 'farm_worker', 'farm_manager'];

  /**
   * A sale, a purchase and some eggs.
   *
   * @var \Drupal\log\Entity\LogInterface[]
   */
  protected array $logs;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['farm_role', 'farm_worker', 'farm_manager']);
    $flock = $this->createFlock('Farm ducks');
    $save = fn (string $recorder, array $entry): LogInterface => \Drupal::service($recorder)->record(['id' => \Drupal::service('uuid')->generate()] + $entry)[0];
    $this->logs = [
      'eggs' => $save(RoundRecorder::class, ['flocks' => [$flock->id() => ['table' => '24']]]),
      'sale' => $save(SaleRecorder::class, ['sale' => ['eggs' => ['number' => '12', 'price' => '6']]]),
      'purchase' => $save(PurchaseRecorder::class, ['bought' => ['item1' => ['name' => 'Straw', 'cost' => '9']]]),
    ];
  }

  /**
   * Get the kinds of logs and quantities that a user finds in lists.
   */
  protected function listed(AccountInterface $user): array {
    $this->setCurrentUser($user);
    $listed = [];
    foreach (['log', 'quantity'] as $type) {
      $storage = \Drupal::entityTypeManager()->getStorage($type);
      $listed[$type] = count($storage->loadMultiple($storage->getQuery()->accessCheck(TRUE)->execute()));
    }
    return $listed;
  }

  /**
   * A manager has every page of the farm, but not those of the site itself.
   */
  public function testManager(): void {
    $manager = $this->createUser([], NULL, FALSE, ['roles' => ['farm_manager']]);
    $helper = $this->createUser([], NULL, FALSE, ['roles' => ['farm_worker', 'waterfowl_money']]);
    $routes = array_filter(
      array_keys(iterator_to_array(\Drupal::service('router.route_provider')->getAllRoutes())),
      // The pages about one bird or year have a parameter.
      fn (string $name) => preg_match('/^farm(_waterfowl|\.quick)\./', $name) && !in_array($name, ['farm_waterfowl.card', 'farm_waterfowl.money_csv'], TRUE),
    );
    $this->assertContains('farm_waterfowl.settings', $routes);
    $this->assertContains('farm.quick.daily_round', $routes);
    foreach ($routes as $route) {
      $this->assertTrue(Url::fromRoute($route)->access($manager), $route);
    }
    $this->assertFalse(Url::fromRoute('farm_waterfowl.settings')->access($helper));
    foreach (['administer site configuration', 'administer users', 'administer permissions', 'administer modules', 'administer farm settings', 'install farm modules'] as $permission) {
      $this->assertFalse($manager->hasPermission($permission), $permission);
    }
  }

  /**
   * A worker sees no money until they get the role for it.
   */
  public function testRoles(): void {
    $this->assertNotNull(Role::load('waterfowl_money'));
    $worker = $this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]);
    $helper = $this->createUser([], NULL, FALSE, ['roles' => ['farm_worker', 'waterfowl_money']]);
    $manager = $this->createUser([], NULL, FALSE, ['roles' => ['farm_manager']]);
    $everything = $this->listed($manager);
    $this->assertSame(3, $everything['log']);
    $this->assertSame($everything, $this->listed($helper));
    // Only the 24 eggs that were gathered. A list of quantities has the names
    // of the logs, so the number of eggs that were sold would show the price.
    $this->assertSame(['log' => 1, 'quantity' => 1], $this->listed($worker));
    $this->assertGreaterThan(3, $everything['quantity']);

    foreach ([[$worker, FALSE], [$helper, TRUE], [$manager, TRUE]] as [$user, $sees]) {
      $this->setCurrentUser($user);
      $this->assertTrue($this->logs['eggs']->access('view', $user));
      foreach (['sale', 'purchase'] as $name) {
        $this->assertSame($sees, $this->logs[$name]->access('view', $user), $name);
        $this->assertSame($sees, $this->logs[$name]->access('update', $user), $name);
        foreach ($this->logs[$name]->get('quantity')->referencedEntities() as $quantity) {
          $this->assertSame($sees, $quantity->access('view', $user), $quantity->get('label')->value);
        }
      }
      foreach (['farm.quick.sales', 'farm.quick.purchases', 'farm_waterfowl.sales', 'farm_waterfowl.purchases'] as $route) {
        $this->assertSame($sees, Url::fromRoute($route)->access($user), $route);
      }
      $build = ReportController::create($this->container)->report(new Request());
      $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
      $this->assertStringContainsString('Eggs', $html);
      $this->assertSame($sees, str_contains($html, 'Spending'));
      $this->assertSame($sees, isset($build['sales']));
      $this->assertSame($sees, str_contains($html, '$'));
    }
  }

  /**
   * Someone who doesn't see sales can still say that a bird was sold.
   */
  public function testSoldBird(): void {
    $flock = \Drupal::entityTypeManager()->getStorage('asset')->loadByProperties(['name' => 'Farm ducks']);
    $record = fn (array $entry) => \Drupal::service(BirdRecorder::class)->record(['id' => \Drupal::service('uuid')->generate()] + $entry);
    $record(['timestamp' => \Drupal::time()->getCurrentTime() - 60, 'add' => ['bands' => 'red 1', 'breed' => 'Runner', 'flock' => key($flock)]]);
    $this->setCurrentUser($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]));
    $logs = $record(['change' => ['what' => 'sold', 'bands' => 'red 1']]);
    $this->assertSame('waterfowl_sale', $logs[0]->bundle());
    $this->assertSame(1, (int) $logs[0]->get('asset')->referencedEntities()[0]->get('archived')->value);
    // It is over once the bird is saved.
    $this->assertSame(['log' => 2, 'quantity' => 2], $this->listed(\Drupal::currentUser()->getAccount()));
  }

}
