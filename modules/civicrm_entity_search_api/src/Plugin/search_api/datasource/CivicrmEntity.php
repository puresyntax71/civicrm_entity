<?php

namespace Drupal\civicrm_entity_search_api\Plugin\search_api\datasource;

use Drupal\Core\Database\Database;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntity;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Datasource for CiviCRM entity.
 */
class CivicrmEntity extends ContentEntity {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $datasource = parent::create($container, $configuration, $plugin_id, $plugin_definition);

    $civicrm_connection_name = drupal_valid_test_ua() ? 'civicrm_test' : 'civicrm';
    $civicrm_database_info = Database::getConnectionInfo($civicrm_connection_name);
    if (isset($civicrm_database_info['default'])) {
      $datasource->setDatabaseConnection(Database::getConnection('default', $civicrm_connection_name));
    }

    return $datasource;
  }

  /**
   * {@inheritdoc}
   *
   * With civicrm_entity_bundles, an event's or an activity's bundle is
   * computed, not a column, so a datasource limited to some bundles lists
   * its IDs through the entity query, which reads the bundle (punch list
   * J19). Search API takes the same path for `disable_db_tracking`.
   *
   * @see \Drupal\civicrm_entity\Entity\Query\CiviCRM\Query::bundleParameter()
   */
  public function getPartialItemIds($page = NULL, ?array $bundles = NULL, ?array $languages = NULL) {
    if (!$this->getEntityType()->get('civicrm_bundle_property')
      || ($bundles === NULL && count($this->getBundles()) === count($this->getEntityBundles()))) {
      return parent::getPartialItemIds($page, $bundles, $languages);
    }
    $configuration = $this->configuration;
    $this->configuration['disable_db_tracking'] = TRUE;
    try {
      return parent::getPartialItemIds($page, $bundles, $languages);
    }
    finally {
      $this->configuration = $configuration;
    }
  }

  /**
   * {@inheritdoc}
   *
   * Search API lists a type's IDs for tracking straight from its base table.
   * A record type's base table is its own ID, a name Views maps to the
   * group's `civicrm_value_*` table, so here it is the group's table.
   *
   * @see \Drupal\search_api\Plugin\search_api\datasource\ContentEntity::getPartialItemIds()
   * @see \Drupal\civicrm_entity\SupportedEntities::getInfo()
   */
  protected function getEntityType(): EntityTypeInterface {
    $entity_type = parent::getEntityType();
    $table = $entity_type->get('civicrm_custom_record')['table_name'] ?? NULL;
    return $table ? (clone $entity_type)->set('base_table', $table) : $entity_type;
  }

}
