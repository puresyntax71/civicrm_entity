<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Update;

use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\civicrm_entity\Update\CiviEntityTypeInstaller;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests retrying an entity type after core records a partial installation.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CiviEntityTypeInstallerTest extends CivicrmEntityTestBase {

  /**
   * Core writes the entity definition before field discovery, then retries it.
   */
  public function testRetryRemovesPartialDefinitionCreatedBeforeFieldFailure(): void {
    $entityTypeId = 'civicrm_event';
    $definition = $this->container->get('entity_type.manager')->getDefinition($entityTypeId);
    $updateManager = $this->container->get('entity.definition_update_manager');
    $this->assertInstanceOf(EntityDefinitionUpdateManagerInterface::class, $updateManager);
    $repository = $this->container->get('entity.last_installed_schema.repository');
    $this->assertInstanceOf(EntityLastInstalledSchemaRepositoryInterface::class, $repository);
    $lock = $this->container->get('lock');
    $this->assertInstanceOf(LockBackendInterface::class, $lock);
    $keyValueFactory = $this->container->get('keyvalue');
    $this->assertInstanceOf(KeyValueFactoryInterface::class, $keyValueFactory);
    $repository->deleteLastInstalledDefinition($entityTypeId);

    $fieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $fieldManager->expects($this->once())->method('getFieldStorageDefinitions')
      ->with($entityTypeId)
      ->willThrowException(new \RuntimeException('CiviCRM metadata is unavailable.'));
    $listener = $this->property($updateManager, 'entityTypeListener')->getValue($updateManager);
    $listenerFieldManager = $this->property($listener, 'entityFieldManager');
    $originalFieldManager = $listenerFieldManager->getValue($listener);
    $listenerFieldManager->setValue($listener, $fieldManager);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->expects($this->exactly(2))->method('clearCachedDefinitions');
    $entityTypeManager->expects($this->exactly(2))->method('getDefinitions')->willReturn([$entityTypeId => $definition]);
    $installer = new CiviEntityTypeInstaller($entityTypeManager, $updateManager, $repository, $lock, $keyValueFactory);

    try {
      $this->assertSame([
        'installed' => [],
        'failed' => [$entityTypeId => 'CiviCRM metadata is unavailable.'],
      ], $installer->installMissing());
      // EntityTypeListener writes this before asking for base fields. The
      // installer must remove it after the field lookup fails.
      $this->assertNull($updateManager->getEntityType($entityTypeId));
    }
    finally {
      $listenerFieldManager->setValue($listener, $originalFieldManager);
    }

    $this->assertSame([
      'installed' => [$entityTypeId],
      'failed' => [],
    ], $installer->installMissing());
    $this->assertNotNull($updateManager->getEntityType($entityTypeId));
  }

  /**
   * Returns an accessible reflected property, including inherited properties.
   */
  private function property(object $object, string $name): \ReflectionProperty {
    $class = new \ReflectionObject($object);
    while (!$class->hasProperty($name)) {
      $class = $class->getParentClass();
      if (!$class instanceof \ReflectionClass) {
        throw new \LogicException("Property $name was not found.");
      }
    }
    $property = $class->getProperty($name);
    $property->setAccessible(TRUE);
    return $property;
  }

}
