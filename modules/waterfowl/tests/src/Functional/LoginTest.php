<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Functional;

use Drupal\Tests\farm_test\Functional\FarmBrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests where a login leads.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class LoginTest extends FarmBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker', 'farm_ui_dashboard'];

  /**
   * A login opens the dashboard, or the page that asked for it.
   */
  public function testLogin(): void {
    $this->config('farm_waterfowl.settings')->set('login_dashboard', TRUE)->save();
    $user = $this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]);
    $login = fn (string $path, array $options = []) => $this->drupalGet($path, $options);
    $login('user/login');
    $this->submitForm(['name' => $user->getAccountName(), 'pass' => $user->pass_raw], 'Log in');
    $this->assertSession()->addressEquals('');
    $this->assertSession()->elementExists('css', '.waterfowl-links');

    $login('user/logout/confirm');
    $this->submitForm([], 'Log out');
    $login('user/login', ['query' => ['destination' => '/quick/daily_round']]);
    $this->submitForm(['name' => $user->getAccountName(), 'pass' => $user->pass_raw], 'Log in');
    $this->assertSession()->addressEquals('quick/daily_round');

    // Without the setting, farmOS opens the page that it always does.
    $this->config('farm_waterfowl.settings')->set('login_dashboard', FALSE)->save();
    $login('user/logout/confirm');
    $this->submitForm([], 'Log out');
    $login('user/login');
    $this->submitForm(['name' => $user->getAccountName(), 'pass' => $user->pass_raw], 'Log in');
    $this->assertSession()->addressEquals("user/{$user->id()}");
  }

}
