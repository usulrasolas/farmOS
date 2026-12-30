<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Core\Entity\EntityMalformedException;
use Drupal\farm_quick\Form\QuickForm;
use Drupal\farm_waterfowl\Controller\RoundController;
use Drupal\farm_waterfowl\Form\WaterfowlSettingsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests for the daily round form and the route the phone sends rounds to.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class DailyRoundTest extends WaterfowlTestBase {

  /**
   * Send a round the way the phone does.
   */
  protected function send(mixed $body): array {
    $controller = RoundController::create($this->container);
    $response = $controller->save(new Request(content: is_string($body) ? $body : json_encode($body)));
    return [$response->getStatusCode(), json_decode($response->getContent(), TRUE)];
  }

  /**
   * The form has one row per flock, with only egg boxes for goose pairs.
   */
  public function testFormLayout(): void {
    $geese = $this->createFlock('Geese');
    $pair = $this->createFlock('Pair 1');
    $this->assignFlock($pair, $geese);
    $this->moveFlock($geese, $this->createPen('Goose field'));

    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $card = $form['flocks'][$geese->id()];
    $this->assertEquals('Geese', (string) $card['#title']);
    $this->assertEquals('Goose field', $card['place']['#plain_text']);
    $this->assertArrayHasKey('hatching', $card['eggs']);
    $this->assertArrayHasKey('count', $card);
    $this->assertArrayHasKey('problem', $card);
    $member = $card['members'][$pair->id()];
    $this->assertArrayHasKey('table', $member['eggs']);
    $this->assertArrayNotHasKey('count', $member);
    $this->assertArrayNotHasKey('problem', $member);
    $this->assertEquals("flocks[{$pair->id()}][table]", $member['eggs']['table']['#name']);
    $this->assertSame(0, $form['#cache']['max-age']);
  }

  /**
   * A name shows as it was typed, once escaped, on every kind of card.
   */
  public function testNames(): void {
    $flock = $this->createFlock('<b>Runners</b> & "Co"');
    $this->assignFlock($this->createFlock('<b>Pair</b>'), $flock);
    foreach (['daily_round', 'band_check', 'medicine', 'sales', 'birds', 'incubation', 'move'] as $id) {
      $form = \Drupal::formBuilder()->getForm(QuickForm::class, $id);
      $html = (string) \Drupal::service('renderer')->renderInIsolation($form);
      $this->assertStringNotContainsString('<b>', $html, $id);
      $this->assertStringNotContainsString('&amp;lt;b', $html, $id);
      if ($id === 'daily_round') {
        $this->assertStringContainsString('&lt;b&gt;Runners&lt;/b&gt; &amp; &quot;Co&quot;', $html);
        $this->assertStringContainsString('&lt;b&gt;Pair&lt;/b&gt;', $html);
      }
    }
    $form = \Drupal::formBuilder()->getForm(WaterfowlSettingsForm::class);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($form);
    $this->assertStringNotContainsString('<b>', $html);
    $this->assertStringContainsString('&lt;b&gt;Runners&lt;/b&gt;', $html);
    $this->assertStringNotContainsString('&amp;lt;b', $html);
  }

  /**
   * An entry that can't be stored gets an answer that stops the phone.
   */
  public function testNotStorable(): void {
    $request = new Request(content: json_encode(['id' => self::ROUND_ID, 'uid' => (int) \Drupal::currentUser()->id()]));
    $controller = RoundController::create($this->container);
    $receive = fn (\Throwable $e) => (new \ReflectionMethod($controller, 'receive'))->invoke($controller, $request, fn () => throw $e);
    $response = $receive(new EntityMalformedException('internal detail'));
    $this->assertSame(422, $response->getStatusCode());
    $this->assertStringNotContainsString('internal detail', $response->getContent());

    // Any other failure may pass, so the phone has to try again.
    $this->expectException(\RuntimeException::class);
    $receive(new \RuntimeException());
  }

  /**
   * With no flocks set up, the form says what to do.
   */
  public function testNoFlocks(): void {
    $form = \Drupal::formBuilder()->getForm(QuickForm::class, 'daily_round');
    $this->assertArrayHasKey('empty', $form);
    $this->assertFalse($form['actions']['submit']['#access'] ?? TRUE);
  }

  /**
   * The form saves without JavaScript.
   */
  public function testPlainSubmit(): void {
    $geese = $this->createFlock('Geese');
    $pair = $this->createFlock('Pair 1');
    $this->assignFlock($pair, $geese);
    $this->submitQuickForm([
      'round_id' => self::ROUND_ID,
      'flocks' => [
        $geese->id() => ['hatching' => '1', 'count' => '9', 'problem' => ['kind' => 'sick', 'note' => 'Limping']],
        $pair->id() => ['hatching' => '2'],
      ],
    ]);
    $this->assertSame([
      'Eggs: Geese, 1 hatching',
      'Estimated count: Geese, about 9',
      'Sick or hurt: Geese',
      'Eggs: Pair 1, 2 hatching',
    ], array_map(fn ($log) => $log->label(), $this->roundLogs()));
    $this->assertCount(1, \Drupal::messenger()->messagesByType('status'));
  }

  /**
   * An empty form is refused with a message, and so is a bad number.
   */
  public function testPlainSubmitErrors(): void {
    $flock = $this->createFlock('Farm ducks');
    foreach (['', '-4'] as $value) {
      $this->submitQuickForm(['round_id' => self::ROUND_ID, 'flocks' => [$flock->id() => ['table' => $value]]]);
      $this->assertNotEmpty(\Drupal::messenger()->messagesByType('error'));
      \Drupal::messenger()->deleteAll();
    }
    $this->assertCount(0, $this->roundLogs());
  }

  /**
   * Going back and submitting the same page again says it wasn't saved.
   */
  public function testPlainResubmit(): void {
    $flock = $this->createFlock('Farm ducks');
    $values = ['round_id' => self::ROUND_ID, 'flocks' => [$flock->id() => ['table' => '4']]];
    $this->submitQuickForm($values);
    $this->submitQuickForm($values);
    $this->assertCount(1, $this->roundLogs());
    $this->assertCount(1, \Drupal::messenger()->messagesByType('warning'));
  }

  /**
   * The phone gets a clear answer for each outcome.
   */
  public function testSend(): void {
    $flock = $this->createFlock('Farm ducks');
    $round = [
      'uid' => (int) \Drupal::currentUser()->id(),
      'id' => self::ROUND_ID,
      'timestamp' => \Drupal::time()->getCurrentTime() - 600,
      'flocks' => [$flock->id() => ['table' => '4']],
    ];

    [$status, $data] = $this->send($round);
    $this->assertSame(200, $status);
    $this->assertSame(self::ROUND_ID, $data['saved']);
    $this->assertSame('Eggs: Farm ducks, 4 table', $data['logs'][0]['name']);
    $this->assertSame($this->roundLogs()[0]->toUrl()->toString(), $data['logs'][0]['url']);

    // A resend is a success, because the round is safely on the server.
    [$status, $data] = $this->send($round);
    $this->assertSame([200, self::ROUND_ID, []], [$status, $data['saved'], $data['logs']]);
    $this->assertCount(1, $this->roundLogs());

    // The user has to change this one, so the message is for them.
    [$status, $data] = $this->send(['id' => '0b9f3a52-6d0e-4b0c-9a51-6c1c5f0f7a02', 'flocks' => [$flock->id() => ['table' => 'x']]] + $round);
    $this->assertSame(422, $status);
    $this->assertStringContainsString('Farm ducks', $data['message']);

    // Somebody else has logged in on this phone since.
    [$status] = $this->send(['uid' => 999] + $round);
    $this->assertSame(403, $status);

    [$status] = $this->send('not json');
    $this->assertSame(400, $status);
    $this->assertEmpty(\Drupal::messenger()->all());
  }

  /**
   * Only users who may create both kinds of log can send, and never by link.
   */
  public function testRouteAccess(): void {
    $route = \Drupal::service('router.route_provider')->getRouteByName('farm_waterfowl.round');
    $this->assertSame(['POST'], $route->getMethods());
    $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));
    $access = \Drupal::service('access_manager');
    $both = $this->createUser(['access asset collection', 'create harvest log', 'create observation log']);
    $one = $this->createUser(['access asset collection', 'create harvest log']);
    $this->assertTrue($access->checkNamedRoute('farm_waterfowl.round', [], $both));
    $this->assertFalse($access->checkNamedRoute('farm_waterfowl.round', [], $one));
  }

}
