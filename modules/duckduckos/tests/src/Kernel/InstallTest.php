<?php

declare(strict_types=1);

namespace Drupal\Tests\duckduckos\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that installing sets the branding and uninstalling puts it back.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class InstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * Gin's settings have a schema only when the theme is installed.
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['gin.settings'];

  /**
   * Test the settings before, during and after.
   */
  public function testInstallAndUninstall(): void {
    $this->installConfig(['system']);
    $this->config('system.site')->set('name', 'Before')->save();
    $this->config('gin.settings')->set('logo.path', 'old.png')->set('enable_darkmode', '0')->save();
    require_once dirname(__DIR__, 3) . '/duckduckos.install';
    $this->container->get('extension.list.module')->reset();

    duckduckos_install(FALSE);
    $this->assertSame('DuckDuckOS', $this->config('system.site')->get('name'));
    $this->assertStringEndsWith('duckduckos/images/logo.svg', $this->config('gin.settings')->get('logo.path'));
    $this->assertSame('auto', $this->config('gin.settings')->get('enable_darkmode'));

    // The address follows the module to another folder, but another logo stays.
    $logo = $this->config('gin.settings')->get('logo.path');
    $this->config('gin.settings')->set('logo.path', 'old/duckduckos/images/logo.svg')->set('favicon.path', 'mine.svg')->save();
    $this->enableModules(['duckduckos']);
    \Drupal::moduleHandler()->invokeAll('rebuild');
    $this->assertSame($logo, $this->config('gin.settings')->get('logo.path'));
    $this->assertSame('mine.svg', $this->config('gin.settings')->get('favicon.path'));

    duckduckos_uninstall(FALSE);
    $this->assertSame('Before', $this->config('system.site')->get('name'));
    $this->assertSame('old.png', $this->config('gin.settings')->get('logo.path'));
    $this->assertSame('0', $this->config('gin.settings')->get('enable_darkmode'));
  }

}
