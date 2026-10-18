<?php

namespace Drupal\civicrm_entity\Entity\Sql;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Implementation of the SqlContentEntityStorageSchema for CiviCRM entities.
 *
 * This allows CiviCRM entities to support dedicated field storage while using
 * CiviCRM for full data of the entity.
 */
class CivicrmEntityStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * The storage object for the given entity type.
   *
   * @var \Drupal\civicrm_entity\CiviEntityStorage
   */
  protected $storage;

  /**
   * {@inheritdoc}
   */
  public function onEntityTypeCreate(EntityTypeInterface $entity_type) {
    $this->checkEntityType($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public function onEntityTypeUpdate(EntityTypeInterface $entity_type, EntityTypeInterface $original) {
    $this->checkEntityType($entity_type);
    $this->checkEntityType($original);
  }

  /**
   * {@inheritdoc}
   */
  public function requiresEntityStorageSchemaChanges(EntityTypeInterface $entity_type, EntityTypeInterface $original): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function requiresFieldStorageSchemaChanges(FieldStorageDefinitionInterface $storage_definition, FieldStorageDefinitionInterface $original): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function onFieldableEntityTypeCreate(EntityTypeInterface $entity_type, array $field_storage_definitions) {
  }

  /**
   * {@inheritdoc}
   *
   * Never drops a table: the entity's base table is CiviCRM's, including a
   * multi-record group's `civicrm_value_*` table.
   */
  public function onEntityTypeDelete(EntityTypeInterface $entity_type) {
  }

  /**
   * {@inheritdoc}
   *
   * A base field is a column CiviCRM owns, or no column at all, so its schema
   * is CiviCRM's business. The SQL parent would add the column to CiviCRM's
   * table (upgrade-test finding F-UT13). A configurable field still gets the
   * dedicated table Drupal keeps for it.
   */
  public function onFieldStorageDefinitionCreate(FieldStorageDefinitionInterface $storage_definition) {
    if (!$storage_definition->isBaseField()) {
      parent::onFieldStorageDefinitionCreate($storage_definition);
    }
  }

  /**
   * {@inheritdoc}
   *
   * @see self::onFieldStorageDefinitionCreate()
   */
  public function onFieldStorageDefinitionUpdate(FieldStorageDefinitionInterface $storage_definition, FieldStorageDefinitionInterface $original) {
    if (!$storage_definition->isBaseField()) {
      parent::onFieldStorageDefinitionUpdate($storage_definition, $original);
    }
  }

  /**
   * {@inheritdoc}
   *
   * @see self::onFieldStorageDefinitionCreate()
   */
  public function onFieldStorageDefinitionDelete(FieldStorageDefinitionInterface $storage_definition) {
    if (!$storage_definition->isBaseField()) {
      parent::onFieldStorageDefinitionDelete($storage_definition);
    }
  }

}
