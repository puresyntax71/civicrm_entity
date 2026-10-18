<?php

namespace Drupal\civicrm_entity\Plugin\views\query;

use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\views\Attribute\ViewsQuery;
use Drupal\views\Plugin\views\display\DisplayPluginBase;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ViewExecutable;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Views query plugin for a CiviCRM Entity SQL query.
 */
#[ViewsQuery(
  id: 'civicrm_views_query',
  title: new TranslatableMarkup('CiviCRM SQL Query'),
  help: new TranslatableMarkup('Query will be generated and run using the Drupal database API against the CiviCRM database.')
)]
class CivicrmSql extends Sql {

  /**
   * The CiviCRM service.
   *
   * @var \Drupal\civicrm\Civicrm
   */
  protected $civicrm;

  /**
   * Set the CiviCRM service.
   *
   * @param \Drupal\civicrm\Civicrm $civicrm
   *   The CiviCRM service.
   *
   * @note we use this pattern to avoid constructor overrides.
   */
  public function setCivicrm(Civicrm $civicrm) {
    $this->civicrm = $civicrm;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    assert($instance instanceof self);
    $instance->setCivicrm($container->get('civicrm'));
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function init(ViewExecutable $view, DisplayPluginBase $display, ?array &$options = NULL) {
    // Ensure that Drupal is aware of the CiviCRM database connection.
    // This should be added into the settings.php, but we provide a backwards
    // compatibility layer here.
    // @todo can we get this upstream in the CiviCRM module on initialize?
    $this->civicrm->initialize();
    $connection_name = drupal_valid_test_ua() ? 'civicrm_test' : 'civicrm';
    if (!Database::getConnectionInfo($connection_name)) {
      $civicrm_connection_info = Database::convertDbUrlToConnectionInfo(CIVICRM_DSN, DRUPAL_ROOT);
      Database::addConnectionInfo($connection_name, 'default', $civicrm_connection_info);
    }
    parent::init($view, $display, $options);
  }

  /**
   * {@inheritdoc}
   */
  public function query($get_count = FALSE) {
    $query = parent::query($get_count);
    assert($query instanceof Select);
    $connection = Database::getConnection();

    // A multi-record group's records have a Views table named after their
    // entity type; the rows are in the group's civicrm_value_* table. Named
    // as it is in the CiviCRM database, as QueryHooks::viewsQueryAlter() names
    // CiviCRM tables -- which it has already done to a joined record table,
    // so the name is compared without its database.
    $record_tables = [];
    foreach (SupportedEntities::getInfo() as $entity_type_id => $info) {
      if (isset($info['custom record']['table_name'])) {
        $record_tables[$entity_type_id] = $info['custom record']['table_name'];
      }
    }
    $civicrm_connection = $record_tables ? Database::getConnection('default', drupal_valid_test_ua() ? 'civicrm_test' : 'civicrm') : NULL;

    foreach ($query->getTables() as &$table) {
      if ($civicrm_connection && is_string($table['table'])) {
        $name = str_contains($table['table'], '.') ? substr($table['table'], strrpos($table['table'], '.') + 1) : $table['table'];
        if (isset($record_tables[$name])) {
          $table['table'] = $civicrm_connection->getFullQualifiedTableName($record_tables[$name]);
        }
      }
      // If the table is not prefixed with civicrm_, assume it is a Drupal table
      // and convert it to a fully qualified table name. But, make sure it has
      // not already been converted.
      // Also do not convert any drupal custom fields.
      if ((strpos($table['table'], 'civicrm_') !== 0 && strpos($table['table'], '.') === FALSE) || ((strpos($table['table'], 'civicrm_') === 0 && strpos($table['table'], '__') !== FALSE)) || strpos($table['table'], 'civicrm_value_') === 0) {
        $table['table'] = $connection->getFullQualifiedTableName($table['table']);
      }
    }
    return $query;
  }

  /**
   * {@inheritdoc}
   *
   * A related entity that did not load is left out, as core leaves out one
   * for the row itself. Core sets NULL instead, and getCacheTags() then calls
   * a method on it. CiviCRM refuses to load what the current user may not see
   * while it checks permissions, so a row can relate to such an entity.
   */
  protected function assignEntitiesToResult($ids, array $entities, array $results): array {
    $results = parent::assignEntitiesToResult($ids, $entities, $results);
    foreach ($results as $result) {
      $result->_relationship_entities = array_filter($result->_relationship_entities);
    }
    return $results;
  }

}
