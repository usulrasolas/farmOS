<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\FunctionalJavascript;

use Drupal\asset\Entity\Asset;
use Drupal\file\FileInterface;
use Drupal\log\Entity\Log;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a photo is made small, kept with its entry, and saved.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class PhotoTest extends RoundBrowserTestBase {

  /**
   * Pick a noisy picture, as from the camera, and wait until it is small.
   */
  protected function pick(int $width, int $height): void {
    $this->getSession()->executeScript(<<<JS
      const canvas = Object.assign(document.createElement('canvas'), { width: $width, height: $height });
      const context = canvas.getContext('2d');
      const pixels = context.createImageData($width, $height);
      new Uint32Array(pixels.data.buffer).forEach((_, i, all) => { all[i] = 0xff000000 | Math.random() * 0xffffff; });
      context.putImageData(pixels, 0, 0);
      canvas.toBlob((blob) => {
        const files = new DataTransfer();
        files.items.add(new File([blob], 'duck.png', { type: 'image/png' }));
        const input = document.querySelector('.waterfowl-photo input[type=file]');
        input.files = files.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
      });
      JS);
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.waterfowl-photo img[src^=data]')"));
  }

  /**
   * Get the size of the photo in the form, in characters.
   */
  protected function sent(): int {
    return $this->getSession()->evaluateScript("document.querySelector('[data-photo]').value.length");
  }

  /**
   * A photo waits on the phone with its entry, and is saved with it.
   */
  public function testPhotoOfProblem(): void {
    $page = $this->getSession()->getPage();
    $page->find('css', '.daily-round__problem summary')->click();
    $this->pick(1600, 1200);
    // 200,000 bytes are 266,668 characters.
    $this->assertLessThan(266700, $this->sent());
    $this->assertSame('Save 1 entry', $page->find('css', '.daily-round [type=submit]')->getValue());

    // It can be removed, and what is typed survives a new page.
    // The driver scrolls it below the bar with Save, so click it by script.
    $this->getSession()->executeScript("document.querySelector('.waterfowl-photo button').click()");
    $this->assertSame(0, $this->sent());
    $this->pick(1600, 1200);
    $this->drupalGet('quick/daily_round');
    $this->assertNotNull($page->find('css', '.waterfowl-photo img[src^="data"]'));

    $this->setNetwork("() => Promise.reject(new Error('offline'))");
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('kept on this phone');
    $this->assertSame(0, $this->sent());
    $this->assertNull($page->find('css', '.waterfowl-photo img[src^="data"]'));
    $this->setNetwork('window.realFetch');
    $this->getSession()->executeScript("window.dispatchEvent(new Event('online'))");
    $this->waitForStatus('Saved 1 record');
    $logs = Log::loadMultiple();
    $this->assertCount(1, $logs);
    $file = current($logs)->get('image')->entity;
    $this->assertInstanceOf(FileInterface::class, $file);
    $size = getimagesize($file->getFileUri());
    $this->assertSame([1280, 960], [$size[0], $size[1]]);
  }

  /**
   * With no room for another photo, the entry stays in the form.
   */
  public function testNoRoom(): void {
    $page = $this->getSession()->getPage();
    $this->setNetwork("() => Promise.reject(new Error('offline'))");
    $this->saveEggs('5');
    $this->waitForStatus('kept on this phone');
    $page->find('css', '.daily-round__problem summary')->click();
    $this->pick(400, 300);
    $this->getSession()->executeScript("let fill = 'x'.repeat(1048576); for (let i = 0; fill; i++) { try { localStorage.setItem('fill' + i, fill); } catch (e) { fill = fill.slice(0, fill.length >> 1); } }");
    $sent = $this->sent();
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->waitForStatus('no room');
    $this->assertSame($sent, $this->sent());

    // It goes through once there is room.
    $this->getSession()->executeScript("Object.keys(localStorage).filter((key) => key.startsWith('fill')).forEach((key) => localStorage.removeItem(key))");
    $this->setNetwork('window.realFetch');
    $page->find('css', '.daily-round [type=submit]')->press();
    $this->assertTrue($this->getSession()->wait(10000, "!document.querySelector('.daily-round__line--waiting, .daily-round__line--sending') && document.querySelector('.daily-round__line--saved')"));
    $this->assertSame(2, $this->logCount());
  }

  /**
   * A bird gets its photo on its card.
   */
  public function testPhotoOfBird(): void {
    $breed = Term::create(['vid' => 'animal_type', 'name' => 'Magpie']);
    $breed->save();
    $bird = Asset::create(['type' => 'animal', 'name' => 'Magpie Red 5', 'animal_type' => $breed]);
    $bird->save();
    $this->drupalGet("farm/waterfowl/card/{$bird->id()}");
    $page = $this->getSession()->getPage();
    $this->assertTrue($page->findButton('Print')->isVisible());
    // There is nothing to save before a photo is picked.
    $this->assertFalse($page->findButton('Save photo')->isVisible());
    $this->pick(300, 400);
    $page->pressButton('Save photo');
    $this->assertSession()->waitForText('Photo saved.');
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('img.bird-card__photo').naturalWidth === 300"));
  }

}
