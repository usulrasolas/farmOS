<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what keeps a round quick to enter and hard to get wrong.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class RoundComfortTest extends RoundBrowserTestBase {

  /**
   * An entry that the server fails on doesn't hold up the ones after it.
   */
  public function testServerFaultSetsAside(): void {
    // The server can't do the round with 11 eggs.
    $this->setNetwork("(url, options) => (options.body ?? '').includes('\"11\"') ? Promise.resolve(new Response('Sorry', {status: 500})) : window.realFetch(url, options)");
    $this->saveEggs('11');
    $this->waitForStatus('The server had a problem');
    $this->saveEggs('12');
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(1, $this->logCount());
    $this->assertStates('saved', 'waiting');

    // It is still kept, and goes through once the server is well again.
    $this->setNetwork('window.realFetch');
    $this->getSession()->executeScript("window.dispatchEvent(new Event('online'))");
    $this->assertTrue($this->getSession()->wait(10000, "!document.querySelector('.daily-round__line--waiting, .daily-round__line--sending')"));
    $this->assertSame(2, $this->logCount());
  }

  /**
   * Eggs that somebody else entered are left out, or are more.
   */
  public function testSameEggs(): void {
    $page = $this->getSession()->getPage();
    $flock = (int) filter_var($this->eggs, FILTER_SANITIZE_NUMBER_INT);
    $this->saveEggs('26');
    $this->waitForStatus('Saved 1 record');
    $logs = \Drupal::entityTypeManager()->getStorage('log')->loadMultiple();
    reset($logs)->setOwnerId($this->createUser([], 'Sam')->id())->save();

    // The head count goes through without the eggs.
    $page->fillField("flocks[$flock][count]", '40');
    $this->saveEggs('26');
    $this->waitForStatus('Sam entered 26 table eggs');
    $this->assertStates('error');
    $this->assertSame(1, $this->logCount());
    $page->pressButton('Same eggs, leave mine out');
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(2, $this->logCount());

    // With nothing else in it there is nothing left to save.
    $this->saveEggs('26');
    $this->waitForStatus('Sam entered 26 table eggs');
    $page->pressButton('Same eggs, leave mine out');
    $this->waitForStatus('Nothing more was saved');
    $this->assertSame(2, $this->logCount());

    $this->saveEggs('3');
    $this->waitForStatus('Sam entered 26 table eggs');
    // The question is still there on a new page.
    $this->drupalGet('quick/daily_round');
    $this->waitForStatus('Sam entered 26 table eggs');
    $page->pressButton('More eggs, add them');
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(3, $this->logCount());
  }

  /**
   * Others can't see the average before they typed what they counted.
   */
  public function testBlindCount(): void {
    $page = $this->getSession()->getPage();
    $flock = (int) filter_var($this->eggs, FILTER_SANITIZE_NUMBER_INT);
    $count = $page->findField("flocks[$flock][count]");
    $count->setValue('41');
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Saved 1 record');
    $this->drupalGet('quick/daily_round');
    $average = $page->find('css', "[data-today='count-$flock']");
    $this->assertFalse($average->isVisible());
    $count = $page->findField("flocks[$flock][count]");
    $count->setValue('39');
    $this->assertTrue($average->isVisible());
    $this->assertStringContainsString('about 41', $average->getText());
    // Once it was seen, hiding it again would only be confusing.
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Saved 1 record');
    $this->assertTrue($average->isVisible());
    $this->assertStringContainsString('about 40', $average->getText());
  }

  /**
   * List the boxes that can be seen.
   */
  protected function visible(array $boxes): array {
    return array_keys(array_filter($boxes, fn (string $name) => $this->getSession()->getPage()->findField($name)->isVisible()));
  }

  /**
   * The buttons on top leave only what is entered now, and are remembered.
   */
  public function testParts(): void {
    $this->openWithFeed();
    $page = $this->getSession()->getPage();
    $flock = (int) filter_var($this->eggs, FILTER_SANITIZE_NUMBER_INT);
    $feed = array_key_first(\Drupal::service('Drupal\farm_waterfowl\FeedGroups')->load());
    $boxes = [
      'Eggs' => $this->eggs,
      'Feed' => "feed[$feed][0][amount]",
      'Count' => "flocks[$flock][count]",
    ];
    $this->assertSame(['Eggs', 'Feed', 'Count'], $this->visible($boxes));
    foreach (array_keys($boxes) as $part) {
      $page->pressButton($part);
      $this->assertSame([$part], $this->visible($boxes));
    }
    $this->drupalGet('quick/daily_round');
    $this->assertSame(['Count'], $this->visible($boxes));

    // What is typed never disappears, or it would be saved unseen.
    $page->fillField($boxes['Count'], '40');
    $page->pressButton('Eggs');
    $this->assertSame(['Eggs', 'Count'], $this->visible($boxes));
    $page->pressButton('Feed');
    $this->assertSame(['Feed', 'Count'], $this->visible($boxes));
    $page->pressButton('All');
    $this->assertSame(['Eggs', 'Feed', 'Count'], $this->visible($boxes));

    // A code at a pen shows its flock, whatever was picked last.
    $page->fillField($boxes['Count'], '');
    $page->pressButton('Feed');
    $this->drupalGet('quick/daily_round', ['query' => ['flock' => $flock]]);
    // Asked again on purpose, as the page changed in between.
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertSame(['Eggs', 'Feed', 'Count'], $this->visible($boxes));
    $this->drupalGet('quick/daily_round');
    $this->assertSame(['Feed'], $this->visible($boxes));
  }

  /**
   * Enter goes to the next box, and only the button saves.
   */
  public function testEnter(): void {
    $page = $this->getSession()->getPage();
    $box = $page->findField($this->eggs);
    $box->setValue('12');
    $enter = "document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}))";
    $active = 'document.activeElement.name || document.activeElement.type';
    $this->getSession()->executeScript("document.getElementsByName('$this->eggs')[0].focus()");
    $this->assertFalse($this->getSession()->evaluateScript($enter), 'The browser must not submit the form.');
    $this->assertSame(str_replace('table', 'hatching', $this->eggs), $this->getSession()->evaluateScript($active));
    // It ends at the button, past the boxes that are folded away.
    for ($i = 0; $i < 10; $i++) {
      if ($this->getSession()->evaluateScript("document.activeElement.type === 'submit'")) {
        break;
      }
      $this->getSession()->executeScript($enter);
    }
    $this->assertTrue($this->getSession()->evaluateScript("document.activeElement.matches('.daily-round [type=submit]')"));
    $this->assertSame(0, $this->logCount());
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(1, $this->logCount());
  }

}
