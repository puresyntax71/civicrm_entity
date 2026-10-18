<?php

namespace Drupal\civicrm_entity\Plugin\Field;

use Drupal\Core\Field\FieldItemList;

/**
 * The values of a multi-record custom field, one per record.
 *
 * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::applyMultiRecordContract()
 */
class MultiRecordCustomFieldItemList extends FieldItemList {

  use MultiRecordCustomItemListTrait;

}
