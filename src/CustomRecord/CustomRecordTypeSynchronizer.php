<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\civicrm_entity\Update\CiviEntityTypeInstaller;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps the installed record types in step with CiviCRM's groups.
 *
 * A record type comes and goes with its group: created, disabled, given its
 * first field or its last one taken away, or the site moved into or out of
 * `api3`. Drupal must have installed a type to use it, and reports a pending
 * entity update for an installed type that no longer exists, so each cache
 * rebuild installs the new types and forgets the vanished ones.
 *
 * Neither touches a CiviCRM table: CiviEntityStorage creates and drops
 * nothing, and the storage schema creates nothing.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
final class CustomRecordTypeSynchronizer {

  /**
   * Configuration prefixes that name an entity type after the prefix.
   */
  private const array TYPED_CONFIG_PREFIXES = [
    'core.base_field_override.',
    'core.entity_form_display.',
    'core.entity_view_display.',
    'field.field.',
    'field.storage.',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityLastInstalledSchemaRepositoryInterface $lastInstalledSchemaRepository,
    private readonly CiviEntityTypeInstaller $typeInstaller,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Installs the record types now defined and forgets the vanished ones.
   *
   * A vanished type's last-installed definition is deleted directly rather
   * than through EntityDefinitionUpdateManager::uninstallEntityType(). That
   * dispatches EntityTypeEvents::DELETE, on which Views disables every View
   * whose base table is the type's -- and a group disabled for a while must
   * not cost its Views (decision 4). The only other listener is the storage,
   * whose onEntityTypeDelete() does nothing.
   *
   * @return array{installed: string[], removed: string[], failed: array<string, string>}
   *   The record type IDs installed and removed, and failures keyed by ID.
   *
   * @see \Drupal\views\EventSubscriber\ViewsEntitySchemaSubscriber::onEntityTypeDelete()
   */
  public function synchronize(): array {
    $this->entityTypeManager->clearCachedDefinitions();
    $defined = $this->recordTypeIds($this->entityTypeManager->getDefinitions());
    $installed = $this->recordTypeIds($this->lastInstalledSchemaRepository->getLastInstalledDefinitions());

    $missing = array_values(array_diff($defined, $installed));
    $result = $missing ? $this->typeInstaller->installMissing($missing) : ['installed' => [], 'failed' => []];

    $removed = [];
    foreach (array_diff($installed, $defined) as $entity_type_id) {
      $this->lastInstalledSchemaRepository->deleteLastInstalledDefinition($entity_type_id);
      $removed[] = $entity_type_id;
    }

    if ($result['installed'] || $removed) {
      $this->logger->info('Custom record types installed: @installed; removed: @removed.', [
        '@installed' => implode(', ', $result['installed']) ?: 'none',
        '@removed' => implode(', ', $removed) ?: 'none',
      ]);
    }
    foreach ($result['failed'] as $entity_type_id => $message) {
      $this->logger->error('Custom record type @type could not be installed: @message', [
        '@type' => $entity_type_id,
        '@message' => $message,
      ]);
    }
    return ['installed' => $result['installed'], 'removed' => $removed, 'failed' => $result['failed']];
  }

  /**
   * Lists configuration that names a record type which is not defined.
   *
   * Kept rather than deleted (decision 4): it works again when the group
   * returns, or when the site leaves `api3`.
   *
   * @return string[]
   *   Configuration names, sorted.
   */
  public function getOrphanedConfiguration(): array {
    $definitions = array_filter(
      $this->entityTypeManager->getDefinitions(),
      static fn(EntityTypeInterface $definition): bool => self::isRecordType($definition),
    );
    $orphaned = [];
    foreach (self::TYPED_CONFIG_PREFIXES as $prefix) {
      foreach ($this->configFactory->listAll($prefix . CustomRecordTypeRegistry::PREFIX) as $name) {
        $entity_type_id = strtok(substr($name, strlen($prefix)), '.');
        if (!isset($definitions[$entity_type_id])) {
          $orphaned[] = $name;
        }
      }
    }
    foreach ($this->configFactory->listAll('views.view.') as $name) {
      $base_table = $this->configFactory->get($name)->get('base_table');
      // A record type's Views table is named after it.
      if (is_string($base_table) && str_starts_with($base_table, CustomRecordTypeRegistry::PREFIX) && !isset($definitions[$base_table])) {
        $orphaned[] = $name;
      }
    }
    sort($orphaned);
    return $orphaned;
  }

  /**
   * The IDs of the record types among some entity type definitions.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface[] $definitions
   *   Entity type definitions, keyed by ID.
   *
   * @return string[]
   *   Their record type IDs.
   */
  private function recordTypeIds(array $definitions): array {
    return array_keys(array_filter(
      $definitions,
      static fn(EntityTypeInterface $definition): bool => self::isRecordType($definition),
    ));
  }

  /**
   * Whether a definition is a record type of this module.
   */
  private static function isRecordType(EntityTypeInterface $definition): bool {
    return $definition->getProvider() === 'civicrm_entity'
      && str_starts_with($definition->id(), CustomRecordTypeRegistry::PREFIX);
  }

}
