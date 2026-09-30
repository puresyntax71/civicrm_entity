<?php

namespace Drupal\civicrm_entity\Plugin\views\filter;

use Drupal\Core\Database\Query\Condition;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\ViewsHandlerManager;
use Drupal\views\Plugin\views\filter\NumericFilter;
use Drupal\views\Plugin\views\query\Sql;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Filter handler for activity source contact.
 */
#[ViewsFilter("civicrm_entity_civicrm_activity_contact_record")]
class ActivityContactRecord extends NumericFilter {

  /**
   * Constructs an activity contact record filter.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    #[Autowire(service: 'plugin.manager.views.join')]
    protected ViewsHandlerManager $joinPluginManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Activity contact field name to civicrm_activity_contact.record_type_id.
   *
   * @var array
   *
   * Keyed by base-field name. The assignee and target entries were keyed
   * 'assignee_id' and 'target_id' until 2026-08-30, which matched no base
   * field in any backend mode.
   *
   * @see docs/outstanding-punch-list.md B1
   *
   * The actual API call is:
   *
   * @code
   * $result = civicrm_api3('OptionValue', 'get', [
   *   'sequential' => 1,
   *   'option_group_id' => 'activity_contacts',
   * ]);
   * @endcode
   */
  protected $recordTypeMapping = [
    'assignee_contact_id' => 1,
    'source_contact_id' => 2,
    'target_contact_id' => 3,
  ];

  /**
   * {@inheritdoc}
   */
  public function query() {
    $this->ensureMyTable();
    assert($this->query instanceof Sql);
    $civicrm_activity_contact_table = 'civicrm_activity_contact';

    $configuration = [
      'table' => $civicrm_activity_contact_table,
      'field' => 'activity_id',
      'left_table' => $this->tableAlias,
      'left_field' => 'id',
      'operator' => '=',
    ];

    $join = $this->joinPluginManager->createInstance('standard', $configuration);

    $civicrm_activity_contact_table_alias = $this->query->addRelationship($civicrm_activity_contact_table, $join, $this->tableAlias);

    $field = "$civicrm_activity_contact_table_alias.contact_id";
    $info = $this->operators();
    // An unmapped field used to reach the array read below and emit an
    // undefined-key warning, then evaluate to NULL and silently drop the
    // filter -- the view returned every activity and looked like it had
    // applied a filter. Resolve first, and add no condition if there is none.
    $recordType = $this->recordTypeMapping[$this->realField] ?? NULL;

    if (!empty($info[$this->operator]['method']) && $recordType !== NULL) {
      $condition = new Condition('AND');
      $condition->condition($field, $this->value['value'], $this->operator);
      $condition->condition("$civicrm_activity_contact_table_alias.record_type_id", $recordType);

      $this->query->addWhere($this->options['group'], $condition);
    }
  }

}
