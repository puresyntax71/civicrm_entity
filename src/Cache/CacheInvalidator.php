<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Cache;

use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\MultiRecordCustomValues;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\TypedData\TypedDataManagerInterface;

/**
 * Invalidates Drupal caches from CiviCRM write operations.
 */
final class CacheInvalidator implements CacheInvalidatorInterface {

  /**
   * CiviCRM entities whose records define the metadata other entities use.
   */
  private const METADATA_ENTITIES = ['CustomField', 'CustomGroup', 'OptionGroup', 'OptionValue'];

  /**
   * CiviCRM entities whose records change what fields a Drupal entity has.
   */
  private const SCHEMA_ENTITIES = ['CustomField', 'CustomGroup'];

  /**
   * References read before a write, keyed by CiviCRM entity name and ID.
   *
   * @var array<string, array<string, array<string, mixed>>>
   */
  private array $captured = [];

  public function __construct(
    private readonly EntityReferenceMapInterface $referenceMap,
    private readonly CiviEntityApiGatewayInterface $gateway,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly MultiRecordCustomValues $multiRecordCustomValues,
    private readonly TypedDataManagerInterface $typedDataManager,
    private readonly CiviEntityCapabilityRegistryInterface $capabilityRegistry,
  ) {}

  /**
   * {@inheritdoc}
   *
   * What this reads, here and in the methods below, decides what is
   * invalidated for everyone, so CiviCRM's permission checks do not apply:
   * it must not depend on who made the write, and a refused read would fail
   * the write itself.
   */
  public function capture(string $civicrm_entity_name, int|string|null $id): void {
    $this->capabilityRegistry->withoutPermissionChecks(fn () => $this->captureReferences($civicrm_entity_name, $id));
  }

  /**
   * Reads the references of a record about to be written.
   */
  private function captureReferences(string $civicrm_entity_name, int|string|null $id): void {
    if ($id === NULL || $id === '' || $civicrm_entity_name === 'EntityTag') {
      return;
    }

    // A record of a multi-record custom group, written through API4. Its
    // entity cannot be found once a delete has removed the row.
    if (str_starts_with($civicrm_entity_name, 'Custom_')) {
      $owner = $this->multiRecordCustomValues->findRecordOwner($civicrm_entity_name, $id);
      if ($owner !== NULL) {
        $this->captured[$civicrm_entity_name][(string) $id] = $owner;
      }
      return;
    }

    if ($this->entityTypeId($civicrm_entity_name) === NULL) {
      return;
    }

    $references = $this->referenceMap->getReferences($civicrm_entity_name);
    if ($references === []) {
      return;
    }

    $fields = array_values(array_unique(array_merge(...array_map(
      static fn (EntityReference $reference): array => $reference->fields(),
      $references,
    ))));

    // CiviCRM's hooks name a contact by its type, for which API3 has no API.
    $api_entity = $this->entityTypeId($civicrm_entity_name) === 'civicrm_contact' ? 'Contact' : $civicrm_entity_name;
    try {
      $values = $this->gateway->getSingle($api_entity, [
        'id' => $id,
        'return' => $fields,
      ]);
    }
    catch (\Throwable) {
      return;
    }

    if ($values !== []) {
      $this->captured[$civicrm_entity_name][(string) $id] = $values;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function invalidate(string $civicrm_entity_name, int|string|null $id, mixed $record = NULL): void {
    $this->capabilityRegistry->withoutPermissionChecks(fn () => $this->invalidateWritten($civicrm_entity_name, $id, $record));
  }

  /**
   * Invalidates what depends on a record just written.
   */
  private function invalidateWritten(string $civicrm_entity_name, int|string|null $id, mixed $record): void {
    // Almost any record can feed an option list, so every write drops them.
    $this->cacheTagsInvalidator->invalidateTags([CacheTags::OPTIONS]);

    if (in_array($civicrm_entity_name, self::SCHEMA_ENTITIES, TRUE)) {
      $this->invalidateSchema();
    }
    elseif (in_array($civicrm_entity_name, self::METADATA_ENTITIES, TRUE)) {
      $this->invalidateMetadata();
    }

    if ($civicrm_entity_name === 'EntityTag') {
      $this->invalidateTagged($id, $record);
      return;
    }

    // hook_civicrm_custom reports a record's create and edit, but an API4
    // delete only as Custom_<Group> with the record's ID.
    // @see \Civi\Api4\Generic\Traits\CustomValueActionTrait::deleteObjects()
    if (str_starts_with($civicrm_entity_name, 'Custom_')) {
      $owner = $this->captured[$civicrm_entity_name][(string) $id] ?? NULL;
      unset($this->captured[$civicrm_entity_name][(string) $id]);
      $owner ??= $id !== NULL ? $this->multiRecordCustomValues->findRecordOwner($civicrm_entity_name, $id) : NULL;
      if ($owner !== NULL) {
        $this->invalidateCustomValue($owner['custom_group_id'], $owner['entity_id']);
      }
      // The deleted record is no longer among its parent's records, so its
      // own tag is invalidated here.
      $record_type_id = SupportedEntities::getEntityType($civicrm_entity_name);
      if ($record_type_id && $id !== NULL && $id !== '') {
        $this->discardStoredValues($record_type_id, (string) $id);
        $this->cacheTagsInvalidator->invalidateTags([$record_type_id . ':' . $id]);
      }
      return;
    }

    $entity_type_id = $this->entityTypeId($civicrm_entity_name);
    if ($entity_type_id === NULL) {
      return;
    }

    $values = $this->recordValues($record);
    $id ??= $values['id'] ?? NULL;

    $tags = [$entity_type_id . '_list'];
    if ($id !== NULL && $id !== '') {
      $tags[] = $entity_type_id . ':' . $id;
      $this->discardStoredValues($entity_type_id, (string) $id);
    }

    foreach ($this->referenceTargets($civicrm_entity_name, $id, $values) as $target) {
      $tags[] = $target;
    }

    $this->cacheTagsInvalidator->invalidateTags(array_values(array_unique($tags)));
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateCustomValue(int|string $custom_group_id, int|string $entity_id): void {
    $this->capabilityRegistry->withoutPermissionChecks(fn () => $this->invalidateCustomValues($custom_group_id, $entity_id));
  }

  /**
   * Invalidates an entity whose custom values were just written.
   */
  private function invalidateCustomValues(int|string $custom_group_id, int|string $entity_id): void {
    $this->invalidateRecords($custom_group_id, $entity_id);

    $entity_type_id = $this->referenceMap->getCustomGroupEntityTypeId($custom_group_id);
    if ($entity_type_id === NULL) {
      return;
    }

    $this->discardStoredValues($entity_type_id, (string) $entity_id);
    $this->cacheTagsInvalidator->invalidateTags([
      $entity_type_id . ':' . $entity_id,
      $entity_type_id . '_list',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateMerge(int|string $main_id, int|string $other_id): void {
    foreach ([$main_id, $other_id] as $id) {
      $this->discardStoredValues('civicrm_contact', (string) $id);
    }

    $this->cacheTagsInvalidator->invalidateTags([
      'civicrm_contact:' . $main_id,
      'civicrm_contact:' . $other_id,
      'civicrm_contact_list',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateMetadata(): void {
    $this->referenceMap->reset();
    SupportedEntities::reset();
    $this->cacheTagsInvalidator->invalidateTags([CacheTags::METADATA, CacheTags::CIVICRM, CacheTags::OPTIONS]);
  }

  /**
   * {@inheritdoc}
   *
   * The entity types are redefined too, as the entity information above
   * already is.
   */
  public function invalidateSchema(): void {
    $this->invalidateMetadata();
    $this->cacheTagsInvalidator->invalidateTags(['entity_field_info', 'views_data']);
    $this->entityTypeManager->clearCachedDefinitions();
    // Typed data derives an `entity:<type>` plugin from each entity type, and
    // validating a record of a type it has not seen yet fails.
    $this->typedDataManager->clearCachedDefinitions();
  }

  /**
   * {@inheritdoc}
   *
   * Only the metadata: CiviCRM's system rebuild would also rebuild Drupal's
   * routes and invalidate its caches.
   */
  public function refreshMetadata(): void {
    $this->gateway->initialize();
    \Civi::rebuild(['metadata' => TRUE])->execute();
    $this->invalidateSchema();
  }

  /**
   * Drops what is cached of a multi-record group's records.
   *
   * CiviCRM's hook_civicrm_custom names the group and the parent, not the
   * record, and a delete from CiviCRM's own screens fires it after the row is
   * gone. So every stored record of the group is discarded -- a group's
   * records are rarely written next to how often they are read -- and the
   * tags of the parent's remaining records are invalidated.
   *
   * @see docs/multi-record-phase-2-plan.md
   */
  private function invalidateRecords(int|string $custom_group_id, int|string $entity_id): void {
    foreach (SupportedEntities::getInfo() as $record_type_id => $info) {
      if ((string) ($info['custom record']['group_id'] ?? '') !== (string) $custom_group_id) {
        continue;
      }
      if (!$this->entityTypeManager->hasDefinition($record_type_id)) {
        return;
      }
      $this->entityTypeManager->getStorage($record_type_id)->resetCache();
      $tags = [$record_type_id . '_list'];
      try {
        $records = $this->gateway->get($info['custom record']['api4'], [
          'entity_id' => $entity_id,
          'return' => ['id'],
          'options' => ['limit' => 0],
        ]);
        foreach (array_keys($records) as $id) {
          $tags[] = $record_type_id . ':' . $id;
        }
      }
      catch (\Throwable) {
        // The list tag still reaches every listing of the group's records.
      }
      $this->cacheTagsInvalidator->invalidateTags($tags);
      return;
    }
  }

  /**
   * Invalidates the records a tag was just added to or removed from.
   */
  private function invalidateTagged(int|string|null $tag_id, mixed $record): void {
    $tags = ['civicrm_entity_tag_list'];
    if ($tag_id !== NULL && $tag_id !== '') {
      $tags[] = 'civicrm_tag:' . $tag_id;
    }

    foreach ($this->taggedRecords($record) as [$entity_type_id, $entity_id]) {
      $this->discardStoredValues($entity_type_id, $entity_id);
      $tags[] = $entity_type_id . ':' . $entity_id;
    }

    $this->cacheTagsInvalidator->invalidateTags(array_values(array_unique($tags)));
  }

  /**
   * Reads tagged records out of the two shapes CiviCRM uses for EntityTag.
   */
  private function taggedRecords(mixed $record): array {
    // In bulk CiviCRM passes [entity IDs, entity table], one at a time it
    // passes a record carrying both.
    if (is_array($record) && isset($record[0], $record[1]) && is_array($record[0]) && is_string($record[1])) {
      return array_map(static fn ($id): array => [$record[1], (string) $id], $record[0]);
    }

    $values = $this->recordValues($record);
    $entity_table = $values['entity_table'] ?? NULL;
    $entity_id = $values['entity_id'] ?? NULL;

    return is_string($entity_table) && $entity_id !== NULL && $entity_id !== ''
      ? [[$entity_table, (string) $entity_id]]
      : [];
  }

  /**
   * Returns the cache tags of every record the written record points at.
   */
  private function referenceTargets(string $civicrm_entity_name, int|string|null $id, array $values): array {
    $references = $this->referenceMap->getReferences($civicrm_entity_name);
    if ($references === []) {
      return [];
    }

    $sources = [$values];
    if ($id !== NULL) {
      $captured = $this->captured[$civicrm_entity_name][(string) $id] ?? NULL;
      unset($this->captured[$civicrm_entity_name][(string) $id]);
      if ($captured !== NULL) {
        $sources[] = $captured;
      }
    }

    $tags = [];
    foreach ($sources as $source) {
      foreach ($references as $reference) {
        $target = $reference->resolve($source);
        if ($target !== NULL && $this->entityTypeManager->hasDefinition($target[0])) {
          $tags[] = $target[0] . ':' . $target[1];
        }
      }
    }

    return $tags;
  }

  /**
   * Drops the cached field values of a single record.
   */
  private function discardStoredValues(string $entity_type_id, string $id): void {
    if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
      return;
    }

    $this->entityTypeManager->getStorage($entity_type_id)->resetCache([$id]);
  }

  /**
   * Normalises the object CiviCRM hands to its hooks into a value array.
   */
  private function recordValues(mixed $record): array {
    if (is_array($record)) {
      return $record;
    }

    return is_object($record) ? get_object_vars($record) : [];
  }

  /**
   * Maps a CiviCRM entity name onto an installed entity type ID.
   */
  private function entityTypeId(string $civicrm_entity_name): ?string {
    $entity_type_id = SupportedEntities::getEntityType($civicrm_entity_name);

    return $entity_type_id === FALSE ? NULL : $entity_type_id;
  }

}
