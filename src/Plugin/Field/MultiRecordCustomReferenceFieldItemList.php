<?php

namespace Drupal\civicrm_entity\Plugin\Field;

use Drupal\Core\Field\EntityReferenceFieldItemList;

/**
 * The references of a multi-record custom field, one per record.
 *
 * A separate class because the entity reference formatters accept only an
 * entity reference item list.
 *
 * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::applyMultiRecordContract()
 */
class MultiRecordCustomReferenceFieldItemList extends EntityReferenceFieldItemList {

  use MultiRecordCustomItemListTrait;

}
