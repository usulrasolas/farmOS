<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\BirdRecorder;
use Drupal\farm_waterfowl\Controller\RoundController;
use Drupal\farm_waterfowl\RoundRecorder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the questions about eggs that are unlikely or in already.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class EggQuestionTest extends WaterfowlTestBase {

  /**
   * The farm ducks, with 44 birds.
   */
  protected AssetInterface $ducks;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('system', ['sequences']);
    $this->ducks = $this->createFlock('Farm ducks');
    $this->setCurrentUser($this->createUser([], 'Sam', TRUE));
    \Drupal::service(BirdRecorder::class)->record([
      'id' => \Drupal::service('uuid')->generate(),
      'timestamp' => \Drupal::time()->getCurrentTime() - 30 * 86400,
      'count' => [$this->ducks->id() => '44'],
    ]);
  }

  /**
   * Make a round with eggs of the farm ducks.
   */
  protected function round(array $eggs, array $more = []): array {
    return ['id' => \Drupal::service('uuid')->generate(), 'flocks' => [$this->ducks->id() => $eggs]] + $more;
  }

  /**
   * Save a round without being asked.
   */
  protected function save(array $eggs, array $more = []): array {
    return \Drupal::service(RoundRecorder::class)->record($this->round($eggs, $more));
  }

  /**
   * Send a round as a phone does.
   */
  protected function send(array $round): array {
    $request = Request::create('/farm/waterfowl/round', 'POST', content: json_encode($round + ['uid' => (int) \Drupal::currentUser()->id()]));
    $response = \Drupal::classResolver(RoundController::class)->save($request);
    return [$response->getStatusCode(), json_decode($response->getContent(), TRUE)];
  }

  /**
   * Get a day before today.
   */
  protected function daysAgo(int $days): array {
    return ['day' => ['date' => date('Y-m-d', strtotime("-$days days", \Drupal::time()->getCurrentTime()))]];
  }

  /**
   * More than one egg a bird each day asks, and saves once that is confirmed.
   */
  public function testUnlikely(): void {
    $key = 'many-' . $this->ducks->id();
    $this->save(['table' => '26'], $this->daysAgo(1));
    [$status, $answer] = $this->send($round = $this->round(['table' => '250', 'hatching' => '10']));
    $this->assertSame(422, $status);
    $this->assertSame($key, $answer['question']['key']);
    $this->assertSame($answer['message'], $answer['question']['message']);
    $this->assertStringContainsString('260 eggs for Farm ducks', $answer['message']);
    $this->assertStringContainsString('44 birds', $answer['message']);
    $this->assertCount(1, $this->roundLogs());

    [$status, $answer] = $this->send(['sure' => [$key => '1']] + $round);
    $this->assertSame(200, $status);
    $this->assertSame($round['id'], $answer['saved']);
    $this->assertCount(2, $this->roundLogs());

    // If the answer got lost, the phone sends it again, and isn't asked.
    [$status, $answer] = $this->send($round);
    $this->assertSame(200, $status);
    $this->assertSame($round['id'], $answer['saved']);
    $this->assertCount(2, $this->roundLogs());
  }

  /**
   * What the birds can have laid isn't asked about.
   */
  public function testLikely(): void {
    $ask = fn (array $round) => \Drupal::service(RoundRecorder::class)->question($round);
    $this->save(['table' => '26'], $this->daysAgo(3));
    // Three days since the last entry, so 3 × 44 = 132.
    $this->assertNull($ask($this->round(['table' => '132'])));
    $this->assertNotNull($ask($this->round(['table' => '133'])));
    // For the day after that entry it is one day.
    $this->assertNull($ask($this->round(['table' => '44'], $this->daysAgo(2))));
    $this->assertNotNull($ask($this->round(['table' => '45'], $this->daysAgo(2))));
    // What is in for the same day counts too: 100 + 33 is more than 132.
    $this->save(['table' => '100']);
    $this->assertNull($ask($this->round(['cracked' => '32'])));
    $this->assertNotNull($ask($this->round(['cracked' => '33'])));

    // Without birds on record there is nothing to compare with.
    $geese = $this->createFlock('Geese');
    $this->assertNull($ask(['flocks' => [$geese->id() => ['table' => '500']]]));
    // Counts and feed aren't eggs.
    $this->assertNull($ask($this->round(['count' => '500'])));
  }

  /**
   * Eggs that somebody else entered on that day ask whether they are the same.
   */
  public function testTwice(): void {
    $id = $this->ducks->id();
    $this->save(['table' => '20', 'hatching' => '6']);
    // The same person gathers again, with another number.
    $this->assertSame(200, $this->send($this->round(['table' => '4']))[0]);
    // The same numbers again look like the same eggs.
    [$status, $answer] = $this->send($this->round(['table' => '4']));
    $this->assertSame(422, $status);
    $this->assertStringStartsWith('You entered 4 table eggs', $answer['message']);

    $this->setCurrentUser($this->createUser([], 'Alex', TRUE));
    [$status, $answer] = $this->send($round = $this->round(['table' => '5', 'count' => '43']));
    $this->assertSame(422, $status);
    $this->assertMatchesRegularExpression('/^Sam entered 24 table eggs, 6 hatching eggs for Farm ducks by \d+:\d\d [AP]M\./', $answer['message']);
    $this->assertSame("again-$id", $answer['question']['key']);
    // Leaving them out keeps the head count.
    $this->assertSame(["flocks[$id][table]", "flocks[$id][hatching]", "flocks[$id][cracked]"], $answer['question']['drop']);
    $this->assertSame(200, $this->send(['sure' => ["again-$id" => '1']] + $round)[0]);

    // Another day, and a round without eggs, have nothing to do with it.
    $this->assertSame(200, $this->send($this->round(['table' => '20'], $this->daysAgo(1)))[0]);
    $this->assertSame(200, $this->send($this->round(['count' => '43']))[0]);
    // Each question needs its own answer.
    [, $answer] = $this->send($this->round(['table' => '100'], ['sure' => ["again-$id" => '1']]));
    $this->assertSame("many-$id", $answer['question']['key']);
  }

}
