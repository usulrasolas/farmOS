<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the move form in a browser.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class MoveTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker'];

  /**
   * Press Save and wait for the status line to say something.
   */
  protected function save(string $text): void {
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $status = "document.querySelector('.daily-round__status')?.textContent";
    $this->assertTrue($this->getSession()->wait(10000, "($status ?? '').includes('$text')"), (string) $this->getSession()->evaluateScript($status));
  }

  /**
   * Get the labels of the answers that show.
   */
  protected function answers(): array {
    return $this->getSession()->evaluateScript("Array.from(document.querySelectorAll('.move__join input')).filter((input) => input.offsetParent).map((input) => input.labels[0].textContent.trim())");
  }

  /**
   * Tap an answer. The Save bar can be over it, which stops a driver's click.
   */
  protected function answer(string $label): void {
    $this->assertContains($label, $this->answers());
    $this->getSession()->executeScript("Array.from(document.querySelectorAll('.move__join label')).find((label) => label.textContent.trim() === '$label').click()");
  }

  /**
   * Pick an option by how it starts.
   */
  protected function pick(string $field, string $name): void {
    $options = $this->getSession()->getPage()->findField($field)->findAll('css', 'option');
    foreach ($options as $option) {
      if (str_starts_with($option->getText(), $name)) {
        $this->getSession()->getPage()->selectFieldOption($field, $option->getValue());
        return;
      }
    }
    $this->fail("There is no option $name.");
  }

  /**
   * The form asks about joining only where another flock lives.
   */
  public function testMove(): void {
    foreach (['Call ducks', 'Farm ducks'] as $name) {
      Asset::create(['type' => 'group', 'name' => $name])->save();
    }
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]));
    $this->drupalGet('quick/birds');
    $page = $this->getSession()->getPage();
    $page->fillField('add[bands]', '1, 2');
    $page->selectFieldOption('add[breed]', 'Runner');
    $page->selectFieldOption('add[flock]', 'Farm ducks');
    $this->save('Added 2: Runner');

    // A flock moves to a place that is typed, and lives there.
    $this->drupalGet('quick/move');
    $this->assertSame([], $this->answers());
    $this->assertFalse($page->findField('move[home]')->isVisible());
    $this->pick('move[who]', 'Call ducks');
    $page->fillField('move[new_place]', 'Call duck pen');
    $page->checkField('move[home]');
    $this->assertSame([], $this->answers());
    $this->save('Moved to Call duck pen, their home: Call ducks');
    $this->assertTrue($this->getSession()->wait(10000, "document.body.textContent.includes('Call ducks (home)')"));

    // Going home needs no answer.
    $this->pick('move[who]', 'Call ducks');
    $this->pick('move[place]', 'Call duck pen');
    $this->assertSame([], $this->answers());

    // Anyone else is asked, and an answer goes away with its question.
    $this->pick('move[who]', 'Farm ducks');
    $this->assertSame(['No, they keep the flock they are in', 'Yes, they join Call ducks'], $this->answers());
    $this->assertSession()->pageTextContains('Call duck pen belongs to Call ducks. Do the birds join that flock?');
    $this->answer('Yes, they join Call ducks');
    $page->selectFieldOption('move[place]', '');
    $this->assertSame([], $this->answers());
    $this->assertNull($page->find('css', '.move__join input:checked'));

    // Without an answer it isn't saved, and can be changed.
    $page->selectFieldOption('move[who]', '');
    $this->getSession()->executeScript("document.querySelectorAll('form.daily-round details').forEach((details) => { details.open = true; });");
    $page->fillField('move[bands]', '1');
    $this->pick('move[place]', 'Call duck pen');
    $this->save('Say whether Runner 1 joins');
    $page->pressButton('Change it');
    $this->assertSame('1', $page->findField('move[bands]')->getValue());
    $this->assertTrue($this->getSession()->wait(5000, "document.querySelector('.move__join input[value=stay]').offsetParent !== null"));
    $this->assertCount(2, $this->answers());
    $this->answer('Yes, they join Call ducks');
    $this->save('Moved to Call duck pen, into Call ducks: Runner 1');

    // A bird can change flocks without a place, and a draft keeps the answer.
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('[name=\"move[bands]\"]')?.value === ''"));
    $this->drupalGet('quick/move');
    $this->getSession()->executeScript("document.querySelectorAll('form.daily-round details').forEach((details) => { details.open = true; });");
    $page->fillField('move[bands]', '1');
    $this->getSession()->executeScript("document.querySelector('.move__all').click()");
    $this->assertSame(['No, they keep the flock they are in', 'Yes, they join Call ducks', 'Yes, they join Farm ducks'], $this->answers());
    $this->answer('Yes, they join Farm ducks');
    $this->drupalGet('quick/move');
    $this->assertCount(3, $this->answers());
    $this->save('Moved to Farm ducks: Runner 1');

    // Adults without bands aren't asked if they are inside, as young are.
    $this->drupalGet('quick/flocks');
    $page->fillField('count[2]', '12');
    $page->pressButton('Save');
    $this->assertSession()->pageTextContains('12 = 2 banded + 10 without bands');
    $this->drupalGet('quick/move');
    $this->assertSession()->fieldNotExists('move[stage]');
    $this->pick('move[who]', 'Farm ducks without bands (10)');
    $page->fillField('move[number]', '4');
    $this->pick('move[place]', 'Call duck pen');
    $this->answer('Yes, they join Call ducks');
    $this->save('Moved 4 to Call duck pen, into Call ducks: Farm ducks without bands');
  }

}
