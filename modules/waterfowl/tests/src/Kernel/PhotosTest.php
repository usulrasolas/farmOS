<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_waterfowl\Kernel;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\asset\Entity\Asset;
use Drupal\asset\Entity\AssetInterface;
use Drupal\farm_waterfowl\Controller\CardController;
use Drupal\farm_waterfowl\Form\NameForm;
use Drupal\farm_waterfowl\Form\PhotoForm;
use Drupal\farm_waterfowl\InvalidRoundException;
use Drupal\farm_waterfowl\Photos;
use Drupal\farm_waterfowl\RoundRecorder;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests photos of problems and birds, and the cards with them.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class PhotosTest extends WaterfowlTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $path = $this->siteDirectory . '/private';
    mkdir($path, 0775);
    $this->setSetting('file_private_path', $path);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    // A farmOS site keeps files where only logins get them.
    $GLOBALS['config']['system.file']['default_scheme'] = 'private';
    \Drupal::configFactory()->clearStaticCache();
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * Make a photo the way that a phone sends it.
   */
  protected function photo(int $width = 40, int $height = 30, string $type = 'jpeg'): string {
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    $type === 'png' ? imagepng($image) : imagejpeg($image);
    return "data:image/$type;base64," . base64_encode((string) ob_get_clean());
  }

  /**
   * Record a problem in a flock.
   */
  protected function problem(AssetInterface $flock, array $problem, ?string $id = NULL): array {
    return \Drupal::service(RoundRecorder::class)->record([
      'id' => $id ?? \Drupal::service('uuid')->generate(),
      'flocks' => [$flock->id() => ['problem' => $problem]],
    ]);
  }

  /**
   * Get the files that are on something.
   */
  protected function files(FieldableEntityInterface $entity): array {
    return array_map(fn ($file) => $file->getFileUri(), $entity->get('image')->referencedEntities());
  }

  /**
   * Create a bird that hatched on a day.
   */
  protected function bird(array $values = []): AssetInterface {
    $breed = Term::create(['vid' => 'animal_type', 'name' => 'Magpie']);
    $breed->save();
    $bird = Asset::create($values + ['type' => 'animal', 'name' => 'Magpie Red 5', 'animal_type' => $breed, 'sex' => 'F', 'birthdate' => strtotime('2026-04-12 12:00')]);
    $bird->save();
    return $bird;
  }

  /**
   * A photo goes on the report of the problem, once, and only logins see it.
   */
  public function testProblemPhoto(): void {
    $flock = $this->createFlock('Farm ducks');
    $id = \Drupal::service('uuid')->generate();
    $entry = ['kind' => 'sick', 'note' => 'Limps', 'photo' => $this->photo()];
    [$log] = $this->problem($flock, $entry, $id);
    $this->assertSame([], $this->problem($flock, $entry, $id));
    $files = $this->files($log);
    $this->assertCount(1, $files);
    $this->assertStringStartsWith('private://farm/log/', $files[0]);
    $this->assertSame([40, 30], array_slice(getimagesize($files[0]), 0, 2));
    $this->assertCount(1, \Drupal::entityTypeManager()->getStorage('file')->loadMultiple());
  }

  /**
   * A photo by itself is a problem too, and a death keeps its photo.
   */
  public function testOtherProblems(): void {
    $flock = $this->createFlock('Farm ducks');
    [$log] = $this->problem($flock, ['photo' => $this->photo()]);
    $this->assertStringStartsWith('Other problem', $log->label());
    $this->assertCount(1, $this->files($log));

    $bird = $this->bird(['id_tag' => [['id' => '5', 'type' => 'leg_band', 'location' => 'Red']]]);
    $this->assignFlock($bird, $flock);
    $logs = $this->problem($flock, ['kind' => 'died', 'band' => 'red 5', 'photo' => $this->photo()]);
    $this->assertCount(1, $logs);
    $this->assertCount(1, $this->files($logs[0]));
  }

  /**
   * Only a small photo is taken, and nothing else is saved with a bad one.
   */
  public function testRefused(): void {
    $flock = $this->createFlock('Farm ducks');
    $jpeg = $this->photo();
    $bad = [
      'text' => 'hello',
      'script' => 'data:text/html;base64,' . base64_encode('<script>'),
      'script as photo' => 'data:image/jpeg;base64,' . base64_encode('<?php echo 1;'),
      'not base64' => 'data:image/jpeg;base64,@@@@',
      'png' => $this->photo(type: 'png'),
      'png named jpeg' => str_replace('png', 'jpeg', $this->photo(type: 'png')),
      'too wide' => $this->photo(Photos::MAX_SIDE + 1, 1),
      'too big' => $jpeg . str_repeat('AAAA', Photos::MAX_BYTES),
      'cut off' => substr($jpeg, 0, 60),
      'list' => [$jpeg],
    ];
    foreach ($bad as $name => $photo) {
      try {
        $this->problem($flock, ['kind' => 'sick', 'photo' => $photo]);
        $this->fail("$name was taken.");
      }
      catch (InvalidRoundException $e) {
        $this->assertStringContainsString('photo', $e->getMessage(), $name);
      }
    }
    $this->assertCount(0, $this->roundLogs());
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('file')->loadMultiple());
  }

  /**
   * What a photo hides, such as where it was taken, isn't kept.
   */
  public function testNothingHidden(): void {
    $jpeg = base64_decode(substr($this->photo(), 23));
    $hidden = 'GPS 12.345';
    $jpeg = substr($jpeg, 0, 2) . "\xFF\xFE" . pack('n', strlen($hidden) + 2) . $hidden . substr($jpeg, 2) . $hidden;
    [$log] = $this->problem($this->createFlock('Farm ducks'), ['photo' => 'data:image/jpeg;base64,' . base64_encode($jpeg)]);
    $this->assertStringNotContainsString($hidden, file_get_contents($this->files($log)[0]));
  }

  /**
   * A bird gets a photo from its card, and the card shows the newest.
   */
  public function testCard(): void {
    $mother = $this->bird(['name' => 'Magpie <Blue> 2']);
    $bird = $this->bird(['parent' => [$mother]]);
    $url = Url::fromRoute('farm_waterfowl.card', ['asset' => $bird->id()])->toString();
    $page = function (string $url) {
      $request = Request::create($url);
      $request->setSession(\Drupal::request()->getSession());
      return \Drupal::service('http_kernel')->handle($request);
    };
    $html = (string) $page($url)->getContent();
    foreach (['Magpie Red 5', 'Magpie, female', 'April 12, 2026', 'Magpie &lt;Blue&gt; 2'] as $text) {
      $this->assertStringContainsString($text, $html);
    }
    $this->assertStringNotContainsString('<img class="bird-card__photo"', $html);

    foreach ([[40, 30], [20, 10]] as $size) {
      $state = (new FormState())->setValues(['photo' => $this->photo(...$size)]);
      \Drupal::formBuilder()->submitForm(PhotoForm::class, $state, $bird);
      $this->assertSame([], $state->getErrors());
    }
    $bird = Asset::load($bird->id());
    $files = $this->files($bird);
    $this->assertCount(2, $files);
    $this->assertStringStartsWith('private://', $files[1]);
    $html = (string) $page($url)->getContent();
    $this->assertStringContainsString('<img class="bird-card__photo"', $html);
    $this->assertStringContainsString(basename($files[1]), $html);

    $state = (new FormState())->setValues(['photo' => 'hello']);
    \Drupal::formBuilder()->submitForm(PhotoForm::class, $state, $bird);
    $this->assertCount(1, $state->getErrors());

    // Until it has a name, the title is what it is known by.
    $title = '<h2>%s</h2>';
    $this->assertStringContainsString('>Magpie Red 5</h2>', $html);
    $bird->set('nickname', ['Mag', 'Maggie'])->save();
    foreach (['  Lady   <Quack> ' => ['Lady <Quack>', 'Maggie'], 'Daisy' => ['Daisy', 'Maggie']] as $typed => $names) {
      $state = (new FormState())->setValues(['name' => $typed]);
      \Drupal::formBuilder()->submitForm(NameForm::class, $state, $bird);
      $this->assertSame([], $state->getErrors());
      $bird = Asset::load($bird->id());
      $this->assertSame($names, array_column($bird->get('nickname')->getValue(), 'value'));
      $this->assertStringContainsString(sprintf($title, Html::escape($names[0])), (string) $page($url)->getContent());
      // The record keeps its own title, by which it is found everywhere else.
      $this->assertSame('Magpie Red 5', $bird->label());
    }
    $state = (new FormState())->setValues(['name' => '']);
    \Drupal::formBuilder()->submitForm(NameForm::class, $state, $bird);
    $this->assertSame(['Maggie'], array_column(Asset::load($bird->id())->get('nickname')->getValue(), 'value'));

    // Only a bird has a card.
    $pen = $this->createPen('Pen');
    $this->assertSame(404, $page(Url::fromRoute('farm_waterfowl.card', ['asset' => $pen->id()])->toString())->getStatusCode());
  }

  /**
   * Who may only look sees the card, but not the button for a photo.
   */
  public function testCardAccess(): void {
    $bird = $this->bird();
    $url = Url::fromRoute('farm_waterfowl.card', ['asset' => $bird->id()]);
    $this->setUpCurrentUser([], ['view any animal asset', 'access content']);
    $this->assertTrue($url->access());
    $build = \Drupal::classResolver(CardController::class)->card($bird);
    $this->assertStringNotContainsString('<form', (string) \Drupal::service('renderer')->renderInIsolation($build));
    $this->setUpCurrentUser([], ['access content']);
    $this->assertFalse($url->access());
  }

}
