<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Update;

use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;

/**
 * Installs CiviCRM Entity definitions that Drupal has not recorded yet.
 */
class CiviEntityTypeInstaller {

  /**
   * Persistent ownership markers for in-progress entity type installation.
   */
  public const ATTEMPT_MARKER_COLLECTION = 'civicrm_entity.entity_type_install_attempt';

  /**
   * Deliberately longer than core's default lease for metadata installation.
   */
  private const LOCK_TIMEOUT = 3600.0;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityDefinitionUpdateManagerInterface $entityDefinitionUpdateManager,
    private readonly EntityLastInstalledSchemaRepositoryInterface $entityLastInstalledSchemaRepository,
    private readonly LockBackendInterface $lock,
    private readonly KeyValueFactoryInterface $keyValueFactory,
  ) {}

  /**
   * Installs every missing CiviCRM Entity entity type once.
   *
   * A failed type deliberately remains absent from Drupal's last-installed
   * definitions, so a later invocation can retry it without reinstalling
   * types that succeeded before the interruption.
   *
   * @param string[]|null $only
   *   The entity type IDs to consider, or NULL for all of them. A cache
   *   rebuild installs only the record types of multi-record custom groups:
   *   installing the rest is post-update 5000's job, and Drush rebuilds
   *   caches before it runs post-updates.
   *
   * @return array{installed: string[], failed: array<string, string>}
   *   Stable installed IDs and failures keyed by entity type ID.
   *
   * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordTypeSynchronizer
   */
  public function installMissing(?array $only = NULL): array {
    $this->entityTypeManager->clearCachedDefinitions();
    $definitions = $this->entityTypeManager->getDefinitions();
    if ($only !== NULL) {
      $definitions = array_intersect_key($definitions, array_flip($only));
    }
    ksort($definitions);
    $installed = [];
    $failed = [];

    foreach ($definitions as $entityTypeId => $entityType) {
      try {
        if ($entityType->getProvider() !== 'civicrm_entity') {
          continue;
        }
      }
      catch (\Throwable $throwable) {
        $failed[$entityTypeId] = $throwable->getMessage();
        continue;
      }

      $lockName = 'civicrm_entity.entity_type_install.' . $entityTypeId;
      try {
        $lockAcquired = $this->lock->acquire($lockName, self::LOCK_TIMEOUT);
      }
      catch (\Throwable $throwable) {
        $failed[$entityTypeId] = 'Unable to acquire installation lock: ' . $throwable->getMessage();
        continue;
      }
      if (!$lockAcquired) {
        $failed[$entityTypeId] = 'Another process is installing this entity type.';
        continue;
      }
      $markerStore = NULL;
      $attemptToken = NULL;
      $installedByThisInvocation = FALSE;
      $rollbackPending = FALSE;
      try {
        $installedDefinitions = $this->keyValueFactory->get('entity.definitions.installed');
        $markerStore = $this->keyValueFactory->get(self::ATTEMPT_MARKER_COLLECTION);
        if ($installedDefinitions->has($entityTypeId . '.entity_type')) {
          // A failed attempt can lose its lease after core records the entity
          // definition but before field definitions are stored. Its marker is
          // durable so the next lock holder can remove that partial state and
          // retry instead of treating it as a completed installation.
          if ($markerStore->has($entityTypeId)
            && !$installedDefinitions->has($entityTypeId . '.field_storage_definitions')) {
            $this->entityLastInstalledSchemaRepository->deleteLastInstalledDefinition($entityTypeId);
            $markerStore->delete($entityTypeId);
          }
          else {
            continue;
          }
        }
        try {
          $lockRenewed = $this->lock->acquire($lockName, self::LOCK_TIMEOUT);
        }
        catch (\Throwable $throwable) {
          $failed[$entityTypeId] = 'Unable to renew installation lock before marking this attempt: ' . $throwable->getMessage();
          continue;
        }
        if (!$lockRenewed) {
          $failed[$entityTypeId] = 'Installation lock renewal failed before marking this attempt.';
          continue;
        }
        $attemptToken = bin2hex(random_bytes(16));
        $markerStore->set($entityTypeId, $attemptToken);
        try {
          $this->entityDefinitionUpdateManager->installEntityType($entityType);
          $installed[] = $entityTypeId;
          $installedByThisInvocation = TRUE;
        }
        catch (\Throwable $throwable) {
          $rollbackPending = TRUE;
          // Base fields can require CiviCRM metadata. Keep only this type
          // pending when metadata is temporarily unavailable.
          $failed[$entityTypeId] = $throwable->getMessage();
          // Core records the entity definition before deriving field
          // definitions. An expired lease may have let another installer take
          // over, so only the owner marker may roll back this attempt.
          try {
            if (!$this->lock->acquire($lockName, self::LOCK_TIMEOUT)) {
              $failed[$entityTypeId] .= ' Rollback skipped because installation lock renewal failed.';
            }
            elseif ($markerStore->get($entityTypeId) === $attemptToken) {
              $this->entityLastInstalledSchemaRepository->deleteLastInstalledDefinition($entityTypeId);
              $rollbackPending = FALSE;
            }
          }
          catch (\Throwable $rollbackThrowable) {
            $rollbackPending = FALSE;
            $failed[$entityTypeId] .= ' Rollback failed: ' . $rollbackThrowable->getMessage();
          }
        }
      }
      catch (\Throwable $throwable) {
        $failed[$entityTypeId] = $throwable->getMessage();
      }
      finally {
        if (!$rollbackPending && $markerStore !== NULL && $attemptToken !== NULL) {
          try {
            if (!$this->lock->acquire($lockName, self::LOCK_TIMEOUT)) {
              $this->recordCleanupFailure($installed, $failed, $entityTypeId, $installedByThisInvocation, 'Attempt marker cleanup skipped because installation lock renewal failed.');
            }
            elseif ($markerStore->get($entityTypeId) === $attemptToken) {
              $markerStore->delete($entityTypeId);
            }
          }
          catch (\Throwable $markerThrowable) {
            $this->recordCleanupFailure($installed, $failed, $entityTypeId, $installedByThisInvocation, 'Attempt marker cleanup failed: ' . $markerThrowable->getMessage());
          }
        }
        try {
          $this->lock->release($lockName);
        }
        catch (\Throwable $releaseThrowable) {
          if (isset($failed[$entityTypeId])) {
            $failed[$entityTypeId] .= ' Lock release failed: ' . $releaseThrowable->getMessage();
          }
          elseif ($installedByThisInvocation) {
            $installed = array_values(array_diff($installed, [$entityTypeId]));
            $failed[$entityTypeId] = 'Installed entity type, but failed to release installation lock: ' . $releaseThrowable->getMessage();
          }
          else {
            $failed[$entityTypeId] = 'Installation lock release failed: ' . $releaseThrowable->getMessage();
          }
        }
      }
    }

    return ['installed' => $installed, 'failed' => $failed];
  }

  /**
   * Records an attempt-marker cleanup failure without claiming clean success.
   *
   * @param string[] $installed
   *   Installed entity type IDs.
   * @param array<string, string> $failed
   *   Failures keyed by entity type ID.
   * @param string $entityTypeId
   *   The entity type whose attempt marker could not be cleaned up.
   * @param bool $installedByThisInvocation
   *   Whether this run installed the entity type, so it is taken back out of
   *   $installed.
   * @param string $message
   *   The failure message, appended to any failure already recorded.
   */
  private function recordCleanupFailure(array &$installed, array &$failed, string $entityTypeId, bool $installedByThisInvocation, string $message): void {
    if (isset($failed[$entityTypeId])) {
      $failed[$entityTypeId] .= ' ' . $message;
      return;
    }
    if ($installedByThisInvocation) {
      $installed = array_values(array_diff($installed, [$entityTypeId]));
    }
    $failed[$entityTypeId] = $message;
  }

}
