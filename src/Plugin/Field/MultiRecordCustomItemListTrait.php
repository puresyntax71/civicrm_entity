<?php

namespace Drupal\civicrm_entity\Plugin\Field;

use Drupal\civicrm_entity\CiviEntityStorage;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * Computes a multi-record custom field from the entity's records.
 *
 * The storage sets these values for every entity it loads, reading each group
 * once for the whole load, so this only runs for an entity that reached
 * memory some other way. A new entity has no records.
 *
 * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::applyMultiRecordContract()
 * @see \Drupal\civicrm_entity\CiviEntityStorage::loadFromCivicrm()
 */
trait MultiRecordCustomItemListTrait {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue() {
    $entity = $this->getEntity();
    if ($entity->isNew()) {
      return;
    }
    $storage = \Drupal::entityTypeManager()->getStorage($entity->getEntityTypeId());
    if (!$storage instanceof CiviEntityStorage) {
      return;
    }
    foreach ($storage->loadMultiRecordFieldValues($entity, $this->getName()) as $delta => $value) {
      $this->list[$delta] = $this->createItem($delta, $value);
    }
  }

}
