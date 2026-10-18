<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Menu\LocalActionDefault;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * Adds a record of a multi-record custom group from its parent's page.
 *
 * Passes the parent along as `?entity_id=`, which the add form fixes.
 *
 * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordForm::form()
 */
class CustomRecordAddLocalAction extends LocalActionDefault {

  /**
   * {@inheritdoc}
   */
  public function getOptions(RouteMatchInterface $route_match) {
    $options = parent::getOptions($route_match);
    $parent = $route_match->getParameter($this->pluginDefinition['civicrm_parent_type'] ?? '');
    $parent_id = $parent instanceof EntityInterface ? $parent->id() : $parent;
    if (is_scalar($parent_id) && $parent_id !== '') {
      $options['query']['entity_id'] = $parent_id;
    }
    return $options;
  }

}
