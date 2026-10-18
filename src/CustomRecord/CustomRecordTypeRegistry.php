<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\Core\Entity\EntityTypeInterface;

/**
 * Names and describes the entity types of multi-record custom groups.
 *
 * Each active multi-record group whose extended entity is a registered type
 * gets an entity type of its own, holding the group's records. They exist in
 * `auto` and `api4_native` only: `api3` keeps 4.0.x, which had none.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
final class CustomRecordTypeRegistry {

  /**
   * The prefix of every record type ID.
   */
  public const string PREFIX = 'civicrm_cv_';

  public function __construct(
    private readonly Civicrm $civicrm,
    private readonly CiviEntityCapabilityRegistryInterface $capabilityRegistry,
  ) {
  }

  /**
   * The entity type ID of a group's records.
   *
   * Worked out from the group's name alone and stored nowhere. CiviCRM never
   * changes a group's name once it exists -- CRM_Core_BAO_CustomGroup::create()
   * drops `name` from every update, and its form, API3 and API4 all write
   * through it -- and `UI_name` keeps names unique without regard to case. So
   * the same group has the same ID on every environment, and configuration
   * naming it deploys. Lowercased rather than snake-cased: `CeSample` and
   * `Ce_Sample` would snake-case alike.
   *
   * Past Drupal's 32 characters the name is cut, and a hash of the whole name
   * keeps two long names with a common start apart.
   *
   * @param string $groupName
   *   The custom group's `name`.
   *
   * @return string
   *   The entity type ID, at most 32 characters.
   */
  public static function typeIdForName(string $groupName): string {
    $name = strtolower($groupName);
    $id = self::PREFIX . $name;
    if (strlen($id) <= EntityTypeInterface::ID_MAX_LENGTH) {
      return $id;
    }
    $hash = substr(hash('sha256', $name), 0, 6);
    return substr($id, 0, EntityTypeInterface::ID_MAX_LENGTH - strlen($hash) - 1) . '_' . $hash;
  }

  /**
   * Describes the record types of the groups extending registered types.
   *
   * @param string[] $parentTypeIds
   *   The entity type IDs a group may extend: the registered CiviCRM Entity
   *   types, which are named after their CiviCRM table.
   *
   * @return array<string, array>
   *   Keyed by record type ID: `group_id`, `group_name`, `api4`, `title`,
   *   `table_name`, `parent` (the extended entity type ID), `extends`,
   *   `extends_entity_column_id`, `extends_entity_column_value`,
   *   `max_multiple`, and `fields`, each active field's name within the
   *   group keyed by `custom_N`. Empty in `api3`.
   */
  public function getTypes(array $parentTypeIds): array {
    if ($this->capabilityRegistry->getMode() === CiviEntityCapabilityRegistryInterface::MODE_API3) {
      return [];
    }
    $this->civicrm->initialize();
    try {
      $groups = \CRM_Core_BAO_CustomGroup::getAll(['is_multiple' => TRUE, 'is_active' => TRUE]);
      // The extended entity's table is its CiviCRM Entity type ID, with the
      // contact types folded into civicrm_contact.
      $tables = array_column(\CRM_Core_BAO_CustomGroup::getCustomGroupExtendsOptions(), 'table_name', 'id');
    }
    catch (\Throwable) {
      return [];
    }
    $types = [];
    foreach ($groups as $group) {
      $parent = $tables[$group['extends'] ?? ''] ?? NULL;
      // getAll() leaves only the active fields of an active group.
      if (!$parent || !in_array($parent, $parentTypeIds, TRUE) || empty($group['fields'])) {
        continue;
      }
      $fields = [];
      foreach ($group['fields'] as $field) {
        $fields['custom_' . $field['id']] = $field['name'];
      }
      $types[self::typeIdForName($group['name'])] = [
        'group_id' => (int) $group['id'],
        'group_name' => $group['name'],
        'api4' => 'Custom_' . $group['name'],
        'title' => $group['title'] ?? $group['name'],
        'table_name' => $group['table_name'],
        'parent' => $parent,
        'extends' => $group['extends'],
        'extends_entity_column_id' => $group['extends_entity_column_id'] ?? NULL,
        'extends_entity_column_value' => $group['extends_entity_column_value'] ?? NULL,
        // CiviCRM reads an empty or zero limit as no limit.
        'max_multiple' => !empty($group['max_multiple']) ? (int) $group['max_multiple'] : NULL,
        'fields' => $fields,
      ];
    }
    ksort($types);
    return $types;
  }

}
