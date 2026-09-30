<?php

namespace Drupal\civicrm_entity\Validation;

/**
 * Validates CiviCRM Entity values without persisting them.
 */
interface CiviEntityValidatorInterface {

  /**
   * Returns errors keyed by stable Drupal field name or an entity error key.
   */
  public function validate(string $entity, string $operation, array $values): array;

}
