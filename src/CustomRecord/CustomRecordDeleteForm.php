<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\EntityInterface;

/**
 * Deletes a record of a multi-record custom group, returning to its parent.
 */
class CustomRecordDeleteForm extends ContentEntityDeleteForm {

  /**
   * {@inheritdoc}
   */
  protected function getRedirectUrl() {
    $parent = $this->getEntity()->get('entity_id')->entity;
    if ($parent instanceof EntityInterface && $parent->hasLinkTemplate('canonical')) {
      return $parent->toUrl();
    }
    return parent::getRedirectUrl();
  }

}
