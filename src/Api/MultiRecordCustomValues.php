<?php

namespace Drupal\civicrm_entity\Api;

use Civi\Api4\CustomValue;
use Drupal\civicrm\Civicrm;
use Psr\Log\LoggerInterface;

/**
 * Reads the values of multi-record custom fields for a set of entities.
 *
 * A multi-record custom group is an API4 entity of its own, Custom_<Group>,
 * one row per record, so the values cannot come from the entity's own read.
 * Each group is read once for every entity being loaded, which keeps a
 * listing of fifty contacts at one query per group rather than fifty.
 *
 * @see \Drupal\civicrm_entity\CiviEntityStorage::loadFromCivicrm()
 * @see docs/multi-record-custom-groups.md
 */
class MultiRecordCustomValues {

  /**
   * Entity IDs per record query.
   *
   * Loading with no IDs loads every entity of a type, and an IN list that
   * long is a query MySQL may refuse.
   */
  private const int CHUNK_SIZE = 500;

  public function __construct(
    protected Civicrm $civicrm,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected CiviEntityFieldMapper $fieldMapper,
    protected LoggerInterface $logger,
  ) {
  }

  /**
   * Reads every multi-record custom field of the given entities.
   *
   * Each field lists its non-empty values in record order, which is the
   * order API3's CustomValue.get returns them in. A serialized field's values
   * are listed one by one, record after record. Deltas therefore do not line
   * up across the fields of one group: an empty value takes no delta.
   *
   * A group that cannot be read is logged and left empty, so a display-only
   * field never fails an entity load.
   *
   * @param string $entity
   *   The CiviCRM entity, in any spelling the capability registry accepts.
   * @param array $ids
   *   Entity IDs.
   *
   * @return array<int, array<string, array>>
   *   Values keyed by entity ID, then by `custom_N`. Every ID and every field
   *   is present, with an empty list when there are no values.
   */
  public function load(string $entity, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $groups = $ids ? $this->fieldMapper->getMultiRecordCustomGroups($entity) : [];
    $empty = [];
    foreach ($groups as $group) {
      $empty += array_fill_keys(array_keys($group['fields']), []);
    }
    $values = array_fill_keys($ids, $empty);
    if (!$empty) {
      return $values;
    }

    $this->civicrm->initialize();
    foreach ($groups as $groupName => $group) {
      try {
        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
          $records = CustomValue::get($groupName, $this->capabilityRegistry->checkPermissions())
            ->setSelect(['id', 'entity_id', ...array_values($group['fields'])])
            ->addWhere('entity_id', 'IN', $chunk)
            ->addOrderBy('id')
            ->execute();
          foreach ($records as $record) {
            $entityId = (int) $record['entity_id'];
            foreach ($group['fields'] as $name => $fieldName) {
              $value = $record[$fieldName] ?? NULL;
              if ($value === NULL || $value === '' || $value === []) {
                continue;
              }
              foreach ((array) $value as $item) {
                $values[$entityId][$name][] = $item;
              }
            }
          }
        }
      }
      catch (\Throwable $throwable) {
        foreach ($ids as $id) {
          $values[$id] = array_fill_keys(array_keys($group['fields']), []) + $values[$id];
        }
        // A group CiviCRM's permissions keep from the user is empty to them.
        if (CiviEntityApiException::isUnauthorizedThrowable($throwable)) {
          continue;
        }
        $this->logger->warning('Unable to read the @group records of @entity: @message', [
          '@group' => $groupName,
          '@entity' => $entity,
          '@message' => $throwable->getMessage(),
        ]);
      }
    }
    return $values;
  }

  /**
   * Finds the entity one record of a multi-record group belongs to.
   *
   * CiviCRM reports an API4 write of such a record through hook_civicrm_pre
   * and hook_civicrm_post as `Custom_<Group>` with the record's own ID, and a
   * delete through nothing else, so the cache invalidator has to work out
   * whose record it was -- before the row is gone.
   *
   * @param string $api4Entity
   *   The record's API4 entity, `Custom_<Group>`.
   * @param int|string $recordId
   *   The record's ID.
   *
   * @return array{custom_group_id: int, entity_id: int}|null
   *   The group and the entity, or NULL when the record does not exist.
   */
  public function findRecordOwner(string $api4Entity, int|string $recordId): ?array {
    if (!str_starts_with($api4Entity, 'Custom_') || !is_numeric($recordId)) {
      return NULL;
    }
    $groupName = substr($api4Entity, strlen('Custom_'));
    $this->civicrm->initialize();
    try {
      $group = \CRM_Core_BAO_CustomGroup::getGroup(['name' => $groupName]);
      $entityId = $group ? CustomValue::get($groupName, FALSE)
        ->addSelect('entity_id')
        ->addWhere('id', '=', (int) $recordId)
        ->execute()
        ->first()['entity_id'] ?? NULL : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
    return $entityId ? ['custom_group_id' => (int) $group['id'], 'entity_id' => (int) $entityId] : NULL;
  }

}
