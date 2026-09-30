<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\civicrm_entity\Api\CiviEntityConfigSnapshotManager;
use Drupal\Core\Config\ConfigImporterFactory;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\StorageInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests recoverable configuration-rewrite snapshots.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\CiviEntityConfigSnapshotManager
 */
#[Group('civicrm_entity')]
final class CiviEntityConfigSnapshotManagerTest extends TestCase {

  /**
   * Snapshots retain raw data from default and named active collections.
   *
   * @covers ::create
   * @covers ::exists
   * @covers ::restore
   */
  public function testCreateUsesUuidRecordKeyAndUnknownRestoreDoesNotWrite(): void {
    $active = new MemoryStorage();
    $active->write('civicrm_entity.settings', ['api_backend' => 'api3']);
    $active->createCollection('language.fr')->write('system.site', ['name' => 'French site']);
    $snapshot = new MemoryStorage();
    $uuid = $this->createStub(UuidInterface::class);
    $uuid->method('generate')->willReturn('67c5df80-754e-4d2a-bf81-6c34a7d32fb6');

    $manager = new CiviEntityConfigSnapshotManager(
      $active,
      $snapshot,
      $uuid,
      (new \ReflectionClass(ConfigImporterFactory::class))->newInstanceWithoutConstructor(),
    );

    $id = $manager->create();

    $this->assertSame('67c5df80-754e-4d2a-bf81-6c34a7d32fb6', $id);
    $this->assertTrue($manager->exists($id));
    $this->assertSame([
      'collections' => [
        StorageInterface::DEFAULT_COLLECTION => [
          'civicrm_entity.settings' => ['api_backend' => 'api3'],
        ],
        'language.fr' => [
          'system.site' => ['name' => 'French site'],
        ],
      ],
    ], $snapshot->createCollection(CiviEntityConfigSnapshotManager::COLLECTION)->read('snapshot.' . $id));
    $this->assertSame([CiviEntityConfigSnapshotManager::COLLECTION], $snapshot->getAllCollectionNames());

    $manager->restore('unknown');

    $this->assertSame(['civicrm_entity.settings'], $active->listAll());
    $this->assertSame(['snapshot.' . $id], $snapshot->createCollection(CiviEntityConfigSnapshotManager::COLLECTION)->listAll());
  }

}
