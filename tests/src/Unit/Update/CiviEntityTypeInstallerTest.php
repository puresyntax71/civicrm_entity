<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Update;

use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\civicrm_entity\Update\CiviEntityTypeInstaller;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests installation of missing CiviCRM Entity definitions.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Update\CiviEntityTypeInstaller
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
final class CiviEntityTypeInstallerTest extends TestCase {

  /**
   * Each missing CiviCRM entity type is installed once; others are skipped.
   *
   * @covers ::installMissing
   */
  public function testInstallsMissingCiviEntityTypesOnce(): void {
    $contact = $this->entityType('civicrm_entity');
    $activity = $this->entityType('civicrm_entity');
    $node = $this->entityType('node');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $installations = [];
    $updateManager->expects($this->exactly(2))->method('installEntityType')
      ->willReturnCallback(static function (EntityTypeInterface $entityType) use (&$installations): void {
        $installations[] = $entityType;
      });

    $result = $this->installer($this->entityTypeManager([
      'node' => $node,
      'civicrm_contact' => $contact,
      'civicrm_activity' => $activity,
    ]), $updateManager)->installMissing();

    $this->assertSame(['civicrm_activity', 'civicrm_contact'], $result['installed']);
    $this->assertSame([], $result['failed']);
    $this->assertSame([$activity, $contact], $installations);
  }

  /**
   * A failed entity type is rolled back and installs on the next attempt.
   *
   * @covers ::installMissing
   */
  public function testFailedEntityTypeRemainsRetryable(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $attempts = 0;
    $updateManager->expects($this->exactly(2))->method('installEntityType')
      ->with($contact)
      ->willReturnCallback(static function () use (&$attempts): void {
        if (++$attempts === 1) {
          throw new \RuntimeException('CiviCRM metadata is unavailable.');
        }
      });
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->once())->method('deleteLastInstalledDefinition')
      ->with('civicrm_contact');
    $installer = $this->installer($this->entityTypeManager(['civicrm_contact' => $contact], 2), $updateManager, $repository);

    $this->assertSame(['installed' => [], 'failed' => ['civicrm_contact' => 'CiviCRM metadata is unavailable.']], $installer->installMissing());
    $this->assertSame(['installed' => ['civicrm_contact'], 'failed' => []], $installer->installMissing());
  }

  /**
   * One failing entity type does not stop the others from installing.
   *
   * @covers ::installMissing
   */
  public function testFailureDoesNotAbortLaterEntityTypes(): void {
    $contact = $this->entityType('civicrm_entity');
    $event = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->method('installEntityType')->willReturnCallback(static function (EntityTypeInterface $entityType) use ($contact): void {
      if ($entityType === $contact) {
        throw new \RuntimeException('Contact metadata failed.');
      }
    });
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->once())->method('deleteLastInstalledDefinition')->with('civicrm_contact');

    $this->assertSame([
      'installed' => ['civicrm_event'],
      'failed' => ['civicrm_contact' => 'Contact metadata failed.'],
    ], $this->installer($this->entityTypeManager([
      'civicrm_event' => $event,
      'civicrm_contact' => $contact,
    ]), $updateManager, $repository)->installMissing());
  }

  /**
   * A marker lookup failure during rollback is added to the install error.
   *
   * @covers ::installMissing
   */
  public function testRollbackLookupFailureDoesNotMaskInstallFailure(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->method('installEntityType')->willThrowException(new \RuntimeException('Base fields failed.'));
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->never())->method('deleteLastInstalledDefinition');
    $definitions = $this->createMock(KeyValueStoreInterface::class);
    $definitions->method('has')->willReturn(FALSE);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->method('set');
    $markers->method('get')->willThrowException(new \LogicException('Marker lookup failed.'));

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Base fields failed. Rollback failed: Marker lookup failed. Attempt marker cleanup failed: Marker lookup failed.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository, NULL, $this->keyValues($definitions, $markers),
    )->installMissing());
  }

  /**
   * A repository delete failure during rollback is added to the install error.
   *
   * @covers ::installMissing
   */
  public function testRollbackDeleteFailureDoesNotMaskInstallFailure(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->method('installEntityType')->willThrowException(new \RuntimeException('Base fields failed.'));
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->once())->method('deleteLastInstalledDefinition')
      ->willThrowException(new \LogicException('Repository delete failed.'));

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Base fields failed. Rollback failed: Repository delete failed.'],
    ], $this->installer($this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository)->installMissing());
  }

  /**
   * A definition another process already persisted is not installed again.
   *
   * @covers ::installMissing
   */
  public function testPersistentWinnerSkipsStaleRepositoryView(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->never())->method('installEntityType');
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->never())->method('deleteLastInstalledDefinition');
    $definitions = $this->createMock(KeyValueStoreInterface::class);
    $definitions->expects($this->once())->method('has')->with('civicrm_contact.entity_type')->willReturn(TRUE);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->expects($this->never())->method('set');

    $this->assertSame(['installed' => [], 'failed' => []], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository, NULL, $this->keyValues($definitions, $markers),
    )->installMissing());
  }

  /**
   * A leftover attempt marker does not remove a complete installed definition.
   *
   * @covers ::installMissing
   */
  public function testStaleMarkerDoesNotDeleteCompleteInstalledDefinition(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->never())->method('installEntityType');
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->never())->method('deleteLastInstalledDefinition');
    $definitions = $this->createMock(KeyValueStoreInterface::class);
    $definitions->expects($this->exactly(2))->method('has')
      ->willReturnMap([
        ['civicrm_contact.entity_type', TRUE],
        ['civicrm_contact.field_storage_definitions', TRUE],
      ]);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->expects($this->once())->method('has')->with('civicrm_contact')
      ->willReturn(TRUE);
    $markers->expects($this->never())->method('delete');

    $this->assertSame(['installed' => [], 'failed' => []], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository, NULL, $this->keyValues($definitions, $markers),
    )->installMissing());
  }

  /**
   * A retry removes a marked partial definition and installs it again.
   *
   * @covers ::installMissing
   */
  public function testRetryRemovesMarkedPartialDefinitionBeforeInstalledShortcut(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->once())->method('installEntityType')->with($contact);
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->once())->method('deleteLastInstalledDefinition')
      ->with('civicrm_contact');
    $definitions = $this->createMock(KeyValueStoreInterface::class);
    $definitions->expects($this->exactly(2))->method('has')
      ->willReturnMap([
        ['civicrm_contact.entity_type', TRUE],
        ['civicrm_contact.field_storage_definitions', FALSE],
      ]);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->expects($this->once())->method('has')->with('civicrm_contact')
      ->willReturn(TRUE);
    $attemptToken = NULL;
    $markers->expects($this->once())->method('set')->with('civicrm_contact', $this->isType('string'))
      ->willReturnCallback(static function (string $entityTypeId, string $token) use (&$attemptToken): void {
        $attemptToken = $token;
      });
    $markers->expects($this->once())->method('get')->with('civicrm_contact')
      ->willReturnCallback(static function () use (&$attemptToken): ?string {
        return $attemptToken;
      });
    $markers->expects($this->exactly(2))->method('delete')->with('civicrm_contact');

    $this->assertSame([
      'installed' => ['civicrm_contact'],
      'failed' => [],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]),
      $updateManager,
      $repository,
      NULL,
      $this->keyValues($definitions, $markers),
    )->installMissing());
  }

  /**
   * An attempt whose lock expired leaves the replacing attempt's work alone.
   *
   * @covers ::installMissing
   */
  public function testExpiredLockCannotRollBackWinnerReplacement(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->once())->method('installEntityType')->with($contact)
      ->willThrowException(new \RuntimeException('Base fields failed.'));
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->never())->method('deleteLastInstalledDefinition');
    $definitions = $this->createMock(KeyValueStoreInterface::class);
    $definitions->expects($this->once())->method('has')->with('civicrm_contact.entity_type')->willReturn(FALSE);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->expects($this->once())->method('set')->with('civicrm_contact', $this->isType('string'));
    $markers->expects($this->once())->method('get')->with('civicrm_contact')->willReturn('successor-token');
    $markers->expects($this->never())->method('delete');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->exactly(3))->method('acquire')
      ->with('civicrm_entity.entity_type_install.civicrm_contact', 3600.0)->willReturn(TRUE);
    $lock->expects($this->once())->method('release')->with('civicrm_entity.entity_type_install.civicrm_contact');

    $this->assertSame(['installed' => [], 'failed' => ['civicrm_contact' => 'Base fields failed.']], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository, $lock, $this->keyValues($definitions, $markers),
    )->installMissing());
  }

  /**
   * Losing the lock before the marker is written leaves the winner alone.
   *
   * @covers ::installMissing
   */
  public function testLostRenewalBeforeMarkerWriteDoesNotOverwriteWinner(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->never())->method('installEntityType');
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->never())->method('deleteLastInstalledDefinition');
    $definitions = $this->createMock(KeyValueStoreInterface::class);
    $definitions->method('has')->willReturn(FALSE);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->expects($this->never())->method('set');
    $markers->expects($this->never())->method('delete');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->exactly(2))->method('acquire')->willReturnOnConsecutiveCalls(TRUE, FALSE);
    $lock->expects($this->once())->method('release');

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Installation lock renewal failed before marking this attempt.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository, $lock, $this->keyValues($definitions, $markers),
    )->installMissing());
  }

  /**
   * Losing the lock before rollback keeps the winner's definition.
   *
   * @covers ::installMissing
   */
  public function testLostRenewalBeforeRollbackDoesNotDeleteWinnerDefinition(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->method('installEntityType')->willThrowException(new \RuntimeException('Base fields failed.'));
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->never())->method('deleteLastInstalledDefinition');
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->method('set');
    $markers->expects($this->never())->method('delete');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->exactly(3))->method('acquire')->willReturnOnConsecutiveCalls(TRUE, TRUE, FALSE);
    $lock->expects($this->once())->method('release');

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Base fields failed. Rollback skipped because installation lock renewal failed.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository, $lock, $this->keyValues(NULL, $markers),
    )->installMissing());
  }

  /**
   * Losing the lock before marker cleanup is reported as a failure.
   *
   * @covers ::installMissing
   */
  public function testLostRenewalBeforeCleanupDoesNotClaimSuccessfulInstall(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->method('set');
    $markers->expects($this->never())->method('delete');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->exactly(3))->method('acquire')->willReturnOnConsecutiveCalls(TRUE, TRUE, FALSE);
    $lock->expects($this->once())->method('release');

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Attempt marker cleanup skipped because installation lock renewal failed.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, NULL, $lock, $this->keyValues(NULL, $markers),
    )->installMissing());
  }

  /**
   * A marker lookup failure during cleanup is reported as a failure.
   *
   * @covers ::installMissing
   */
  public function testMarkerCleanupExceptionDoesNotClaimSuccessfulInstall(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $markers->method('set');
    $markers->method('get')->willThrowException(new \LogicException('Marker lookup failed.'));

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Attempt marker cleanup failed: Marker lookup failed.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, NULL, NULL, $this->keyValues(NULL, $markers),
    )->installMissing());
  }

  /**
   * A marker delete failure during cleanup is reported as a failure.
   *
   * @covers ::installMissing
   */
  public function testMarkerCleanupDeleteExceptionDoesNotClaimSuccessfulInstall(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $attemptToken = NULL;
    $markers->method('set')->willReturnCallback(static function (string $entityTypeId, string $token) use (&$attemptToken): void {
      $attemptToken = $token;
    });
    $markers->method('get')->willReturnCallback(static function () use (&$attemptToken): ?string {
      return $attemptToken;
    });
    $markers->method('delete')->willThrowException(new \LogicException('Marker delete failed.'));

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Attempt marker cleanup failed: Marker delete failed.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, NULL, NULL, $this->keyValues(NULL, $markers),
    )->installMissing());
  }

  /**
   * A lock held by another process leaves the definitions untouched.
   *
   * @covers ::installMissing
   */
  public function testBusyInstallationLockDoesNotChangeDefinitions(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->never())->method('installEntityType');
    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->expects($this->never())->method('deleteLastInstalledDefinition');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())->method('acquire')
      ->with('civicrm_entity.entity_type_install.civicrm_contact', 3600.0)->willReturn(FALSE);
    $lock->expects($this->never())->method('release');

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Another process is installing this entity type.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, $repository, $lock,
    )->installMissing());
  }

  /**
   * A lock release failure after an install is reported as a failure.
   *
   * @covers ::installMissing
   */
  public function testLockReleaseFailureDoesNotClaimCleanSuccess(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->once())->method('installEntityType')->with($contact);
    $lock = $this->lock();
    $lock->expects($this->once())->method('release')->willThrowException(new \RuntimeException('Lock release failed.'));

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Installed entity type, but failed to release installation lock: Lock release failed.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, NULL, $lock,
    )->installMissing());
  }

  /**
   * A lock release failure is reported even when nothing was installed.
   *
   * @covers ::installMissing
   */
  public function testReleaseFailureAfterPreexistingDefinitionFails(): void {
    $contact = $this->entityType('civicrm_entity');
    $updateManager = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $updateManager->expects($this->never())->method('installEntityType');
    $definitions = $this->createMock(KeyValueStoreInterface::class);
    $definitions->method('has')->willReturn(TRUE);
    $markers = $this->createMock(KeyValueStoreInterface::class);
    $lock = $this->lock();
    $lock->expects($this->once())->method('release')->willThrowException(new \RuntimeException('Lock release failed.'));

    $this->assertSame([
      'installed' => [],
      'failed' => ['civicrm_contact' => 'Installation lock release failed: Lock release failed.'],
    ], $this->installer(
      $this->entityTypeManager(['civicrm_contact' => $contact]), $updateManager, NULL, $lock, $this->keyValues($definitions, $markers),
    )->installMissing());
  }

  /**
   * Creates an entity type double provided by the given module.
   */
  private function entityType(string $provider): EntityTypeInterface {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('getProvider')->willReturn($provider);
    return $entityType;
  }

  /**
   * Creates an entity type manager double that serves the given definitions.
   */
  private function entityTypeManager(array $definitions, int $calls = 1): EntityTypeManagerInterface {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->expects($this->exactly($calls))->method('clearCachedDefinitions');
    $entityTypeManager->expects($this->exactly($calls))->method('getDefinitions')->willReturn($definitions);
    return $entityTypeManager;
  }

  /**
   * Builds the installer, filling in any collaborator a test leaves out.
   */
  private function installer(EntityTypeManagerInterface $entityTypeManager, EntityDefinitionUpdateManagerInterface $updateManager, ?EntityLastInstalledSchemaRepositoryInterface $repository = NULL, ?LockBackendInterface $lock = NULL, ?KeyValueFactoryInterface $keyValues = NULL): CiviEntityTypeInstaller {
    return new CiviEntityTypeInstaller($entityTypeManager, $updateManager, $repository ?? $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class), $lock ?? $this->lock(), $keyValues ?? $this->keyValues());
  }

  /**
   * Creates a lock backend double that always acquires.
   */
  private function lock(): LockBackendInterface {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    return $lock;
  }

  /**
   * Creates a key/value factory serving the definition and marker stores.
   */
  private function keyValues(?KeyValueStoreInterface $definitions = NULL, ?KeyValueStoreInterface $markers = NULL): KeyValueFactoryInterface {
    if ($definitions === NULL) {
      $definitions = $this->createMock(KeyValueStoreInterface::class);
      $definitions->method('has')->willReturn(FALSE);
    }
    $tokens = [];
    if ($markers === NULL) {
      $markers = $this->createMock(KeyValueStoreInterface::class);
      $markers->method('set')->willReturnCallback(static function (string $entityTypeId, string $token) use (&$tokens): void {
        $tokens[$entityTypeId] = $token;
      });
      $markers->method('get')->willReturnCallback(static function (string $entityTypeId) use (&$tokens): ?string {
        return $tokens[$entityTypeId] ?? NULL;
      });
      $markers->method('delete')->willReturnCallback(static function (string $entityTypeId) use (&$tokens): void {
        unset($tokens[$entityTypeId]);
      });
    }
    $keyValues = $this->createMock(KeyValueFactoryInterface::class);
    $keyValues->method('get')->willReturnCallback(static function (string $collection) use ($definitions, $markers): KeyValueStoreInterface {
      return match ($collection) {
        'entity.definitions.installed' => $definitions,
        CiviEntityTypeInstaller::ATTEMPT_MARKER_COLLECTION => $markers,
      };
    });
    return $keyValues;
  }

}
