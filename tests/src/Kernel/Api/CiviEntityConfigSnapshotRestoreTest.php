<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Drupal\civicrm_entity\Api\CiviEntityConfigSnapshotManagerInterface;
use Drupal\Core\Config\ConfigImporterFactory;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\StorageComparer;
use Drupal\Core\Config\StorageInterface;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests importing a configuration-rewrite snapshot.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CiviEntityConfigSnapshotRestoreTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig('system');
  }

  /**
   * Restore imports deleted values and deletes post-snapshot values.
   */
  public function testRestoreImportsFullSnapshot(): void {
    $storage = $this->container->get('config.storage');
    $storage->write('system.snapshot', ['value' => 'before']);
    $storage->createCollection('language.fr')->write('system.snapshot', ['value' => 'avant']);
    $manager = $this->container->get(CiviEntityConfigSnapshotManagerInterface::class);
    $id = $manager->create();

    $storage->delete('system.snapshot');
    $storage->write('system.after_snapshot', ['value' => 'after']);
    $storage->createCollection('language.fr')->delete('system.snapshot');

    $manager->restore($id);

    $this->assertSame(['value' => 'before'], $storage->read('system.snapshot'));
    $this->assertFalse($storage->exists('system.after_snapshot'));
    $this->assertSame(
      ['value' => 'avant'],
      $storage->createCollection('language.fr')->read('system.snapshot'),
    );
    $this->assertTrue($manager->exists($id));
    $this->assertSame(StorageInterface::DEFAULT_COLLECTION, $storage->getCollectionName());
  }

  /**
   * Other successful imports retain rewrite snapshots for later restoration.
   */
  public function testUnrelatedImportPreservesSnapshot(): void {
    $storage = $this->container->get('config.storage');
    $storage->write('system.snapshot', ['value' => 'before']);
    $manager = $this->container->get(CiviEntityConfigSnapshotManagerInterface::class);
    $id = $manager->create();

    $source = new MemoryStorage();
    foreach ([StorageInterface::DEFAULT_COLLECTION, ...$storage->getAllCollectionNames()] as $collection) {
      $from = $collection === StorageInterface::DEFAULT_COLLECTION ? $storage : $storage->createCollection($collection);
      $to = $collection === StorageInterface::DEFAULT_COLLECTION ? $source : $source->createCollection($collection);
      foreach ($from->readMultiple($from->listAll()) as $name => $data) {
        $to->write($name, $data);
      }
    }
    $source->write('system.unrelated', ['value' => 'imported']);
    $comparer = (new StorageComparer($source, $storage))->createChangelist();
    $this->container->get(ConfigImporterFactory::class)->get($comparer)->import();

    $this->assertTrue($manager->exists($id));
    $storage->delete('system.snapshot');
    $manager->restore($id);
    $this->assertSame(['value' => 'before'], $storage->read('system.snapshot'));
  }

}
