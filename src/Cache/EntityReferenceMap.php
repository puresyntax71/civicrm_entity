<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Cache;

use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Cache\CacheBackendInterface;

/**
 * Derives the reference map from CiviCRM's own field metadata.
 */
final class EntityReferenceMap implements EntityReferenceMapInterface {

  private const CACHE_ID = 'civicrm_entity:references';

  /**
   * Extra references CiviCRM's field metadata does not describe.
   */
  private const SUPPLEMENTAL_REFERENCES = [
    'Relationship' => ['contact_id_a' => 'civicrm_contact', 'contact_id_b' => 'civicrm_contact'],
    'GroupContact' => ['contact_id' => 'civicrm_contact', 'group_id' => 'civicrm_group'],
    'ActivityContact' => ['contact_id' => 'civicrm_contact', 'activity_id' => 'civicrm_activity'],
  ];

  /**
   * References keyed by CiviCRM entity name, or NULL before the first read.
   *
   * @var array<string, \Drupal\civicrm_entity\Cache\EntityReference[]>|null
   */
  private ?array $references = NULL;

  /**
   * Entity type IDs keyed by custom group ID.
   *
   * @var array<string, string|null>
   */
  private array $customGroupEntityTypes = [];

  public function __construct(
    private readonly CiviEntityApiGatewayInterface $gateway,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getReferences(string $civicrm_entity_name): array {
    if ($this->references === NULL) {
      $cached = $this->cache->get(self::CACHE_ID);
      $this->references = $cached === FALSE ? [] : $cached->data;
    }

    if (!array_key_exists($civicrm_entity_name, $this->references)) {
      $this->references[$civicrm_entity_name] = $this->derive($civicrm_entity_name);
      $this->cache->set(self::CACHE_ID, $this->references, CacheBackendInterface::CACHE_PERMANENT, [
        CacheTags::METADATA,
        CacheTags::BACKEND,
      ]);
    }

    return $this->references[$civicrm_entity_name];
  }

  /**
   * {@inheritdoc}
   */
  public function getCustomGroupEntityTypeId(int|string $custom_group_id): ?string {
    $key = (string) $custom_group_id;
    if (!array_key_exists($key, $this->customGroupEntityTypes)) {
      $groups = $this->gateway->get('CustomGroup', ['id' => $custom_group_id, 'return' => ['extends']]);
      $group = reset($groups);
      $extends = is_array($group) ? ($group['extends'] ?? NULL) : NULL;
      $entity_type_id = is_string($extends) ? SupportedEntities::getEntityType($extends) : FALSE;
      $this->customGroupEntityTypes[$key] = $entity_type_id === FALSE ? NULL : $entity_type_id;
    }

    return $this->customGroupEntityTypes[$key];
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->references = NULL;
    $this->customGroupEntityTypes = [];
    $this->cache->delete(self::CACHE_ID);
  }

  /**
   * Builds the references for one CiviCRM entity.
   */
  private function derive(string $civicrm_entity_name): array {
    $this->gateway->initialize();

    try {
      $fields = $this->gateway->getFields($civicrm_entity_name, 'get');
    }
    catch (\Throwable) {
      return [];
    }

    $names = [];
    foreach ($fields as $field) {
      if (isset($field['name']) && is_string($field['name'])) {
        $names[$field['name']] = $field;
      }
    }

    $references = [];
    $supported = SupportedEntities::getInfo();
    foreach ($names as $name => $field) {
      if ($name === 'entity_id' && isset($names['entity_table'])) {
        $references[$name] = EntityReference::polymorphic('entity_id', 'entity_table');
        continue;
      }

      $target = $this->targetEntityTypeId($field, $supported);
      if ($target !== NULL) {
        $references[$name] = EntityReference::fixed($name, $target);
      }
    }

    foreach (self::SUPPLEMENTAL_REFERENCES[$civicrm_entity_name] ?? [] as $name => $target) {
      if (!isset($references[$name]) && isset($supported[$target])) {
        $references[$name] = EntityReference::fixed($name, $target);
      }
    }

    return array_values($references);
  }

  /**
   * Resolves a field's foreign key metadata to a supported entity type ID.
   */
  private function targetEntityTypeId(array $field, array $supported): ?string {
    $table = NULL;
    // API3 metadata names the DAO class, API4 metadata names the entity.
    if (!empty($field['FKClassName']) && is_string($field['FKClassName'])) {
      $table = \CRM_Core_DAO_AllCoreTables::getTableForClass($field['FKClassName']);
    }
    elseif (!empty($field['FKApiName']) && is_string($field['FKApiName'])) {
      $table = \CRM_Core_DAO_AllCoreTables::getTableForEntityName($field['FKApiName']);
    }

    return is_string($table) && isset($supported[$table]) ? $table : NULL;
  }

}
