<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\Controller\AlmanacController;
use Drupal\farm_waterfowl\Controller\ReportController;
use Drupal\farm_waterfowl\FlockReports;
use Drupal\farm_waterfowl\IncubationRecorder;
use Drupal\farm_waterfowl\RoundRecorder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the countdown, the day length on the chart and the predator almanac.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class AlmanacTest extends WaterfowlTestBase {

  /**
   * The farm ducks.
   */
  protected AssetInterface $ducks;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->ducks = $this->createFlock('Farm ducks');
  }

  /**
   * Record an entry that was made at some time.
   */
  protected function save(string $recorder, array $entry, string $time = 'now'): array {
    return \Drupal::service($recorder)->record(['id' => \Drupal::service('uuid')->generate(), 'timestamp' => strtotime($time)] + $entry);
  }

  /**
   * Render something and get its HTML.
   */
  protected function html(array $build): string {
    return (string) \Drupal::service('renderer')->renderInIsolation($build);
  }

  /**
   * The dashboard has an egg for each batch, with the next hatch first.
   */
  public function testCountdown(): void {
    \Drupal::service('router.builder')->rebuild();
    $block = fn () => \Drupal::service('plugin.manager.block')->createInstance('farm_waterfowl_links')->build();
    $this->assertArrayNotHasKey('eggs', $block());
    foreach ([10, 27, 28] as $days) {
      $this->save(IncubationRecorder::class, ['set' => ['flock' => $this->ducks->id(), 'breed' => 'Runner', 'eggs' => '10', 'date' => date('Y-m-d', strtotime("-$days days"))]]);
    }
    $html = $this->html($block()['eggs']);
    preg_match_all('/hatch-egg--(\d)/', $html, $cracks);
    $this->assertSame(['3', '2', '0'], $cracks[1]);
    $text = preg_replace('/\s+/', ' ', strip_tags($html));
    $this->assertStringContainsString('today', $text);
    $this->assertStringContainsString('1 day', $text);
    $this->assertStringContainsString('18 days', $text);
  }

  /**
   * The egg chart has the length of the day, once the farm has a place.
   */
  public function testDayLength(): void {
    $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['table' => '30']]]);
    $page = fn () => $this->html(ReportController::create($this->container)->report(new Request(['period' => 'year'])));
    $this->assertStringNotContainsString('<polyline', $page());
    $this->config('farm_waterfowl.settings')->set('latitude', -33.87)->set('longitude', 151.21)->save();
    $html = $page();
    preg_match('/<polyline points="([^"]+)"/', $html, $points);
    $this->assertCount(12, explode(' ', $points[1]));
    $this->assertStringContainsString('of daylight', $html);
  }

  /**
   * Raids are counted by night, by month and by moon.
   */
  public function testAlmanac(): void {
    $page = fn () => preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $this->html(AlmanacController::create($this->container)->predators()))));
    $this->assertStringContainsString('No loss to a predator', $page());
    $died = fn (string $time, string $number, string $cause) => $this->save(RoundRecorder::class, ['flocks' => [$this->ducks->id() => ['problem' => ['kind' => 'died', 'number' => $number, 'cause' => $cause]]]], $time);
    // Two entries on one day are one raid. The moon was new on August 12.
    $died('2026-08-12 08:00', '3', 'predator');
    $died('2026-08-12 18:00', '1', 'predator');
    $died('2026-03-03 08:00', '2', 'predator');
    $died('2026-03-05 08:00', '7', 'illness');
    $this->assertSame(['2026-03-03' => 2, '2026-08-12' => 4], \Drupal::service(FlockReports::class)->raids(\Drupal::time()->getCurrentTime()));
    $text = $page();
    $this->assertStringContainsString('Mar 1 2', $text);
    $this->assertStringContainsString('Aug 1 4', $text);
    $this->assertStringContainsString('New moon 1 4', $text);
    $this->assertStringContainsString('Full moon 1 2', $text);
    $this->assertStringContainsString('Waxing 0 0', $text);
    $this->assertStringContainsString('20 raids', $text);
  }

}
