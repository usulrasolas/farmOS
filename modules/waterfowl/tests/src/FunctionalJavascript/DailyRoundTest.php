<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use Drupal\FunctionalJavascriptTests\DrupalSelenium2Driver;
use Drupal\Tests\farm_test\FunctionalJavascript\FarmWebDriverTestBase;
use Drupal\asset\Entity\Asset;
use Drupal\log\Entity\Log;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a phone neither loses nor duplicates a round.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class DailyRoundTest extends FarmWebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['farm_waterfowl', 'farm_worker'];

  /**
   * Name of the table egg box.
   */
  protected string $eggs;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $flock = Asset::create(['type' => 'group', 'name' => 'Farm ducks']);
    $flock->save();
    $this->eggs = "flocks[{$flock->id()}][table]";
    $this->drupalLogin($this->createUser([], NULL, FALSE, ['roles' => ['farm_worker']]));
    $this->drupalGet('quick/daily_round');
  }

  /**
   * Count the logs on the server.
   */
  protected function logCount(): int {
    return (int) \Drupal::entityTypeManager()->getStorage('log')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Type a number of table eggs and press Save.
   */
  protected function saveEggs(string $number): void {
    $page = $this->getSession()->getPage();
    $page->fillField($this->eggs, $number);
    $page->find('css', '.daily-round [type=submit]')->press();
  }

  /**
   * Wait for the status line to say something.
   */
  protected function waitForStatus(string $text): void {
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.daily-round__status').textContent.includes('$text')"), $this->getSession()->evaluateScript("document.querySelector('.daily-round__status').textContent"));
  }

  /**
   * Check the state of every message, which a theme uses to style them.
   */
  protected function assertStates(string ...$states): void {
    $this->assertSame($states, $this->getSession()->evaluateScript("Array.from(document.querySelectorAll('.daily-round__status > div'), (line) => line.className.replace('daily-round__line--', ''))"));
  }

  /**
   * Get the value of the table egg box.
   */
  protected function eggValue(): string {
    return $this->getSession()->getPage()->findField($this->eggs)->getValue();
  }

  /**
   * Replace the browser's way to reach the server.
   */
  protected function setNetwork(string $fetch): void {
    $this->getSession()->executeScript("window.realFetch = window.realFetch || window.fetch; window.fetch = $fetch;");
  }

  /**
   * A round is saved without leaving the page, which is then ready for more.
   */
  public function testSave(): void {
    $url = $this->getSession()->getCurrentUrl();
    $this->saveEggs('12');
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(1, $this->logCount());
    $this->assertSame('', $this->eggValue());
    $this->assertSame($url, $this->getSession()->getCurrentUrl());

    // A second round is a new one, even with the same numbers.
    $this->getSession()->executeScript("document.querySelector('.daily-round__status').textContent = ''");
    $this->saveEggs('12');
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(2, $this->logCount());

    // The page says what is already in, also after it is loaded again.
    $today = fn () => $this->getSession()->getPage()->find('css', '.daily-round__today:not(:empty)')?->getText() ?? '';
    $this->assertMatchesRegularExpression('/^Saved today: 12 table eggs at \d+:\d\d [AP]M · 12 table eggs at /', $today());
    $this->drupalGet('quick/daily_round');
    $this->assertMatchesRegularExpression('/^Saved today: 12 table eggs at \d+:\d\d [AP]M · 12 table eggs at /', $today());
  }

  /**
   * Each message says which state it is about.
   */
  public function testMessageStates(): void {
    $this->saveEggs('');
    $this->waitForStatus('Nothing to save yet');
    $this->assertStates('info');
    $this->saveEggs('12');
    $this->waitForStatus('Saved 1 record');
    $this->assertStates('saved');
    $this->saveEggs('x');
    $this->waitForStatus('Not saved');
    $this->assertStates('error');
    $this->getSession()->getPage()->fillField($this->eggs, '5');
    $this->getSession()->getPage()->pressButton('Change it');
    $this->waitForStatus('Save what is in the form first');
    $this->assertStates('info', 'error');
    $this->drupalGet('quick/daily_round');
    $this->waitForStatus('What you typed earlier');
    $this->assertStates('info', 'error');
    $this->setNetwork('() => new Promise(() => {})');
    $this->saveEggs('6');
    $this->waitForStatus('Saving');
    $this->assertStates('sending', 'error');
    $this->drupalGet('quick/daily_round');
    $this->waitForStatus('Saved 1 record');
    $this->setNetwork("() => Promise.reject(new TypeError('offline'))");
    $this->saveEggs('7');
    $this->waitForStatus('kept on this phone');
    $this->assertStates('waiting', 'error');
  }

  /**
   * Tapping Save twice saves once and still shows what was saved.
   */
  public function testDoubleTap(): void {
    $this->saveEggs('12');
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Saved 1 record');
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(1, $this->logCount());
  }

  /**
   * A round entered without a connection survives a reload and sends itself.
   */
  public function testNoConnection(): void {
    $this->setNetwork("() => Promise.reject(new TypeError('offline'))");
    $this->saveEggs('12');
    $this->waitForStatus('What you saved is kept on this phone');
    $this->assertSame(0, $this->logCount());

    $this->drupalGet('quick/daily_round');
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(1, $this->logCount());
  }

  /**
   * If only the server's answer is lost, the resend is not a duplicate.
   */
  public function testLostAnswer(): void {
    $this->setNetwork("(url, options) => window.realFetch(url, options).then((response) => { if (options.method === 'POST') { throw new TypeError('lost'); } return response; })");
    $this->saveEggs('12');
    $this->waitForStatus('What you saved is kept on this phone');
    $this->assertSame(1, $this->logCount());

    $this->setNetwork('window.realFetch');
    $this->getSession()->executeScript("window.dispatchEvent(new Event('online'))");
    $this->waitForStatus('Saved');
    $this->assertSame(1, $this->logCount());
  }

  /**
   * A round the server refuses can be put back in the form and corrected.
   */
  public function testRefusedRound(): void {
    $this->saveEggs('1x');
    $this->waitForStatus('Table eggs for Farm ducks must be a whole number');
    $this->assertSame(0, $this->logCount());

    $this->getSession()->getPage()->pressButton('Change it');
    $this->assertSame('1x', $this->eggValue());
    $this->saveEggs('1');
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(1, $this->logCount());
  }

  /**
   * Put the flock in a feeding group, and open the form.
   */
  protected function openWithFeed(string $unit = 'lb', array $feeds = ['Waterfowl', 'Scratch']): void {
    \Drupal::configFactory()->getEditable('farm_waterfowl.settings')
      ->set('feeds', $feeds)
      ->set('feed_groups', [['flocks' => [(int) explode(']', substr($this->eggs, strlen('flocks[')))[0]], 'unit' => $unit]])
      ->save();
    $this->drupalGet('quick/daily_round');
  }

  /**
   * Find a feed box by row and by the end of its name.
   */
  protected function feedField(int $row, string $name): NodeElement {
    $field = $this->getSession()->getPage()->find('css', ".daily-round__feed [name$='[$row][$name]']");
    $this->assertNotNull($field);
    return $field;
  }

  /**
   * Get the text of the Save button.
   */
  protected function buttonText(): string {
    return $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->getValue();
  }

  /**
   * The feed used last stays picked, and isn't an entry by itself.
   */
  public function testFeedStaysPicked(): void {
    $this->openWithFeed();
    $this->assertSame('', $this->feedField(0, 'type')->getValue());
    $this->feedField(0, 'type')->selectOption('Scratch');
    $this->assertSame('Save', $this->buttonText());
    $this->feedField(0, 'amount')->setValue('40');
    $this->assertSame('Save 1 entry', $this->buttonText());
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Feed: Farm ducks, 40 lb Scratch');

    // The page is ready for the next round.
    $this->assertSame('', $this->feedField(0, 'amount')->getValue());
    $this->assertSame('Scratch', $this->feedField(0, 'type')->getValue());
    $this->assertSame('Save', $this->buttonText());

    // So is a new page, which has nothing to restore and nothing to save.
    $this->drupalGet('quick/daily_round');
    $this->assertSame('Scratch', $this->feedField(0, 'type')->getValue());
    $this->assertSession()->pageTextNotContains('not saved yet');
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Nothing to save yet');

    // A second feed goes in the same log, and its box is open next time.
    $this->assertFalse($this->feedField(1, 'amount')->isVisible());
    $this->getSession()->getPage()->find('css', '.daily-round__more summary')->click();
    $this->feedField(0, 'amount')->setValue('41');
    $this->feedField(1, 'amount')->setValue('5');
    $this->feedField(1, 'type')->selectOption('Waterfowl');
    $this->assertSame('Save 2 entries', $this->buttonText());
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Feed: Farm ducks, 41 lb Scratch, 5 lb Waterfowl');
    $this->assertSame(2, $this->logCount());
    $this->assertTrue($this->feedField(1, 'amount')->isVisible());
  }

  /**
   * When a feed box is gone, the amount typed in it isn't lost silently.
   */
  public function testChangedFeedSettings(): void {
    $this->openWithFeed();
    $this->feedField(0, 'amount')->setValue('41.5');
    $this->feedField(0, 'type')->selectOption('Scratch');
    \Drupal::configFactory()->getEditable('farm_waterfowl.settings')->set('feed_groups.0.unit', 'kg')->save();
    $this->saveEggs('13');
    $this->waitForStatus('enter this feed again: 41.5 Scratch');
    $this->assertSame(0, $this->logCount());

    $this->drupalGet('quick/daily_round');
    $this->waitForStatus('enter this feed again: 41.5 Scratch');
    $this->getSession()->getPage()->pressButton('Change it');
    $this->assertSame('13', $this->eggValue());
    $this->waitForStatus('enter this feed again: 41.5 Scratch');
    $this->assertSame('', $this->feedField(0, 'amount')->getValue());
  }

  /**
   * When a feed is off the list, its amount comes back without a feed.
   */
  public function testRemovedFeed(): void {
    $this->openWithFeed();
    $this->feedField(0, 'amount')->setValue('41.5');
    $this->feedField(0, 'type')->selectOption('Scratch');
    $this->openWithFeed('lb', ['Waterfowl']);
    $this->assertSame('41.5', $this->feedField(0, 'amount')->getValue());
    $this->assertSame('', $this->feedField(0, 'type')->getValue());
    $this->getSession()->getPage()->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Pick which feed Farm ducks had');
    $this->assertSame(0, $this->logCount());
  }

  /**
   * A round is kept when the login has expired, with a link to log in.
   */
  public function testLoggedOut(): void {
    $driver = $this->getSession()->getDriver();
    assert($driver instanceof DrupalSelenium2Driver);
    // Only the login, because another cookie tells the server which test site
    // to use.
    $session = $driver->getWebDriverSession();
    foreach ($session->getAllCookies() as $cookie) {
      if (str_contains($cookie['name'], 'SESS')) {
        $session->deleteCookie($cookie['name']);
      }
    }
    $this->saveEggs('12');
    $this->waitForStatus('What you saved is kept on this phone');
    $this->assertSession()->linkExists('Log in to send it');
    $this->assertSame(0, $this->logCount());
  }

  /**
   * A fault on the server is not reported as a lost connection.
   */
  public function testServerFault(): void {
    $this->setNetwork("(url, options) => options.method === 'POST' ? Promise.resolve(new Response('Sorry', {status: 500})) : window.realFetch(url, options)");
    $this->saveEggs('12');
    $this->waitForStatus('The server had a problem');
    $this->setNetwork('window.realFetch');
    $this->getSession()->executeScript("window.dispatchEvent(new Event('online'))");
    $this->waitForStatus('Saved 1 record');
    $this->assertSame(1, $this->logCount());
  }

  /**
   * Numbers typed but not saved yet survive a reload.
   */
  public function testUnsavedNumbers(): void {
    $this->getSession()->getPage()->fillField($this->eggs, '12');
    $this->drupalGet('quick/daily_round');
    $this->assertSame('12', $this->eggValue());
    $this->waitForStatus('not saved yet');
  }

  /**
   * Yesterday is one tap, says so on the button, and is over after the save.
   */
  public function testYesterday(): void {
    $page = $this->getSession()->getPage();
    $page->pressButton('Yesterday');
    // The day comes from the clock of the phone.
    $day = $page->findField('day[date]')->getValue();
    $this->assertSame($this->getSession()->evaluateScript("new Date(Date.now() - 86400000).toLocaleDateString('sv')"), $day);
    $name = date('D, M j', strtotime($day));
    $this->assertSame("Save for $name", $this->buttonText());
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Nothing to save yet');
    $page->fillField($this->eggs, '7');
    $this->assertSame("Save 1 entry for $name", $this->buttonText());
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Saved 1 record');
    $logs = \Drupal::entityTypeManager()->getStorage('log')->loadMultiple();
    $this->assertSame("$day 12:00", date('Y-m-d H:i', (int) reset($logs)->get('timestamp')->value));
    $this->assertSame('', $page->findField('day[date]')->getValue());
    $this->assertSame('Save', $this->buttonText());

    // What is in for that day shows when it is picked again.
    $line = "document.querySelector('.daily-round__today').textContent";
    $page->pressButton('Yesterday');
    $this->assertTrue($this->getSession()->wait(10000, "$line.includes('Saved $name: 7 table eggs')"), $this->getSession()->evaluateScript($line));
    $page->pressButton('Yesterday');
    $this->assertSame('', $this->getSession()->evaluateScript($line));
  }

  /**
   * A number of today is changed and removed without leaving the page.
   */
  public function testChangeToday(): void {
    $page = $this->getSession()->getPage();
    $this->saveEggs('42');
    $this->waitForStatus('Saved 1 record');
    $line = "document.querySelector('.daily-round__today').textContent";
    $page->find('css', '[data-entry]')->click();
    $box = $page->find('css', '.daily-round__change input');
    $this->assertSame('42', $box->getValue());
    $box->setValue('24');
    // These boxes aren't part of what Save sends.
    $this->assertSame('Save', $this->buttonText());
    $page->pressButton('Save change');
    $this->assertTrue($this->getSession()->wait(10000, "$line.includes('24 table eggs')"));
    $this->assertNull($page->find('css', '.daily-round__change'));

    $page->find('css', '[data-entry]')->click();
    $page->find('css', '.daily-round__change input')->setValue('x');
    $page->pressButton('Save change');
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.daily-round__change').textContent.includes('whole number')"));
    $page->pressButton('Remove');
    $this->assertSame(1, $this->logCount());
    $page->pressButton('Tap again to remove');
    $this->assertTrue($this->getSession()->wait(10000, "$line === ''"));
    $logs = \Drupal::entityTypeManager()->getStorage('log')->loadMultiple();
    $this->assertSame('abandoned', reset($logs)->get('status')->value);
  }

  /**
   * A sick bird is answered with one tap, and then leaves the page.
   */
  public function testSickBird(): void {
    $page = $this->getSession()->getPage();
    $flock = (int) filter_var($this->eggs, FILTER_SANITIZE_NUMBER_INT);
    $log = Log::create([
      'type' => 'observation',
      'name' => 'Sick or hurt: Farm ducks',
      'status' => 'pending',
      'asset' => [$flock],
      'quick' => ['daily_round'],
      'timestamp' => \Drupal::time()->getCurrentTime() - 86400,
    ]);
    $log->save();
    $this->drupalGet('quick/daily_round');
    $page->find('css', '.daily-round__care input[value="better"]')->click();
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('Saved');
    $this->assertNull($page->find('css', '.daily-round__care'));
    \Drupal::entityTypeManager()->getStorage('log')->resetCache();
    $this->assertSame('done', Log::load($log->id())->get('status')->value);
  }

  /**
   * A code at a pen opens the round at its flock.
   */
  public function testPenCode(): void {
    // Another flock has a bird, so that the round folds the one without.
    $breed = Term::create(['vid' => 'animal_type', 'name' => 'Runner']);
    $breed->save();
    $bird = Asset::create(['type' => 'animal', 'name' => 'Duck', 'animal_type' => $breed]);
    $bird->save();
    Log::create([
      'type' => 'observation',
      'name' => 'Added',
      'status' => 'done',
      'timestamp' => \Drupal::time()->getCurrentTime() - 60,
      'asset' => [$bird],
      'group' => [(int) filter_var($this->eggs, FILTER_SANITIZE_NUMBER_INT)],
      'is_group_assignment' => TRUE,
    ])->save();
    $other = Asset::create(['type' => 'group', 'name' => 'Sick pen']);
    $other->save();
    $id = $other->id();
    $page = $this->getSession();
    $this->drupalGet('farm/waterfowl/pen-codes');
    $code = "document.querySelector('[data-flock=\"$id\"]')";
    $this->assertTrue($page->wait(10000, "$code.querySelector('svg path')"));
    $path = "$code.querySelector('svg path').getAttribute('d')";
    $before = $page->evaluateScript($path);
    $link = "$code.querySelector('.pen-codes__link').textContent";
    $this->assertStringEndsWith("/quick/daily_round?flock=$id", $page->evaluateScript($link));

    // Another address makes other codes, and one that can't be used makes none.
    $address = $page->getPage()->findField('Address of the site');
    $address->setValue('https://farm.example.com/');
    $this->assertSame("https://farm.example.com/quick/daily_round?flock=$id", $page->evaluateScript($link));
    $this->assertNotSame($before, $page->evaluateScript($path));
    $address->setValue('farm');
    $this->assertNull($page->evaluateScript("$code.querySelector('svg path')"));
    $address->setValue('http://localhost:8080');
    $this->assertTrue($page->evaluateScript("!document.querySelector('.pen-codes__warning').hidden"));

    // The flock has no birds, so that it is one closed line without the code.
    $this->drupalGet('quick/daily_round', ['query' => ['flock' => $id]]);
    $this->assertTrue($page->wait(10000, "document.querySelector('.daily-round__here')"));
    $this->assertTrue($page->evaluateScript("document.querySelector('.daily-round__here').open && document.querySelector('.daily-round__here').contains(document.getElementsByName('flocks[$id][table]')[0])"));
    // Its first box is on the screen without scrolling.
    $this->assertTrue($page->wait(5000, "window.scrollY > 0 && document.getElementsByName('flocks[$id][table]')[0].getBoundingClientRect().bottom < window.innerHeight"));
  }

}
