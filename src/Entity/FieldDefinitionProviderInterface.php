<?php

namespace Drupal\civicrm_entity\Entity;

use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Field Definition Provider interface.
 */
interface FieldDefinitionProviderInterface {

  /**
   * Gets an entity base field definition from a CiviCRM field definition.
   *
   * @param array $civicrm_field
   *   The CiviCRM field definition.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition
   *   The base field definition.
   */
  public function getBaseFieldDefinition(array $civicrm_field);

  /**
   * Makes a base field present a multi-record custom field, read-only.
   *
   * @param \Drupal\Core\Field\BaseFieldDefinition $field
   *   The definition getBaseFieldDefinition() built for the field.
   * @param string $group_name
   *   The name of the field's custom group.
   *
   * @see docs/multi-record-custom-groups.md
   */
  public function applyMultiRecordContract(BaseFieldDefinition $field, string $group_name): void;

}
