<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Maps a record type's fields to the columns CiviCRM gave them.
 *
 * A record's base table is its group's `civicrm_value_*` table, whose column
 * for a field is the field's `column_name` (`label_7`), not its Drupal name
 * (`custom_7`). Views and the entity field handler's sorting and grouping ask
 * the table mapping for columns, so it has to know.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
class CustomRecordTableMapping extends DefaultTableMapping {

  /**
   * {@inheritdoc}
   */
  public function getFieldColumnName(FieldStorageDefinitionInterface $storage_definition, $property_name) {
    $column = $storage_definition->getSetting('civicrm_entity_field_metadata')['column_name'] ?? NULL;
    if ($column && $this->allowsSharedTableStorage($storage_definition) && count($storage_definition->getColumns()) === 1) {
      return $column;
    }
    return parent::getFieldColumnName($storage_definition, $property_name);
  }

}
