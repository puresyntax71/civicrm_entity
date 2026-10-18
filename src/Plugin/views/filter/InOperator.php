<?php

namespace Drupal\civicrm_entity\Plugin\views\filter;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Condition;
use Drupal\Core\Form\FormStateInterface;
use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\Views\ListColumnCondition;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\display\DisplayPluginBase;
use Drupal\views\Plugin\views\filter\InOperator as BaseInOperator;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ViewExecutable;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * An "In" handler to include CiviCRM API.
 *
 * With `multi` in its definition the column holds a CiviCRM list, in the form
 * `serialize` names (bookend by default), and the filter matches its items:
 * "is one of", "is all of", "is none of" (which an empty list passes), and,
 * with `allow empty`, "is empty" for a list with no items. With `free values`
 * there is no option list and the value is typed.
 *
 * @see \Drupal\civicrm_entity\Views\ListColumnCondition
 * @see docs/list-fields-in-views-plan.md
 */
#[ViewsFilter("civicrm_entity_in_operator")]
class InOperator extends BaseInOperator {

  /**
   * Saved operators of other handlers, read on a multi-value filter.
   *
   * Views builds a saved handler from the current Views data, whatever plugin
   * the View was saved with. A list field had core's list or string filter in
   * `api3` and 4.0.x, so a View saved there arrives with their operators.
   *
   * @see \Drupal\views\Plugin\ViewsHandlerManager::getHandler()
   */
  private const MULTI_OPERATOR_ALIASES = [
    'or' => 'in',
    '=' => 'in',
    'not' => 'not in',
    '!=' => 'not in',
    'empty string' => 'empty',
    'not empty string' => 'not empty',
  ];

  /**
   * The CiviCRM API.
   *
   * @var \Drupal\civicrm_entity\CiviCrmApiInterface
   */
  protected $civicrmApi;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $connection;

  /**
   * The logger.
   */
  protected ?LoggerInterface $logger;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, array $plugin_definition, CiviCrmApiInterface $civicrm_api, Connection $connection, #[Autowire(service: 'logger.channel.civicrm_entity')] ?LoggerInterface $logger = NULL) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->civicrmApi = $civicrm_api;
    $this->connection = $connection;
    $this->logger = $logger;
  }

  /**
   * {@inheritdoc}
   */
  public function init(ViewExecutable $view, DisplayPluginBase $display, ?array &$options = NULL) {
    parent::init($view, $display, $options);
    $this->civicrmApi->civicrmInitialize();
    if ($this->isMulti()) {
      $this->operator = $this->options['operator'] = self::MULTI_OPERATOR_ALIASES[$this->operator] ?? $this->operator;
      // A string filter saved a single value as a string.
      if (is_scalar($this->value)) {
        $this->value = $this->options['value'] = $this->value === '' ? [] : [$this->value => $this->value];
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function convertExposedInput(&$input, $selected_group_id = NULL) {
    $result = parent::convertExposedInput($input, $selected_group_id);
    // A grouped filter takes its operator from the chosen group item.
    if ($this->isMulti()) {
      $this->operator = self::MULTI_OPERATOR_ALIASES[$this->operator] ?? $this->operator;
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function getValueOptions(): ?array {
    if (isset($this->valueOptions)) {
      return $this->valueOptions;
    }

    if (!empty($this->definition['free values'])) {
      $this->valueOptions = [];
    }
    elseif (isset($this->definition['options callback']) && is_callable($this->definition['options callback'])) {
      if (isset($this->definition['options arguments'])) {
        // @todo We override the call to only include a single argument since
        // for some reason, if it was an array, they are merged when getting the
        // views data.
        $this->valueOptions = call_user_func_array($this->definition['options callback'], [$this->definition['options arguments']]);
      }
      else {
        $this->valueOptions = call_user_func($this->definition['options callback']);
      }
    }
    else {
      $this->valueOptions = [$this->t('Yes'), $this->t('No')];
    }

    return $this->valueOptions;
  }

  /**
   * {@inheritdoc}
   */
  protected function valueForm(&$form, FormStateInterface $form_state) {
    if (empty($this->definition['free values'])) {
      parent::valueForm($form, $form_state);
      return;
    }
    $values = is_array($this->value) ? array_values($this->value) : [];
    $form['value'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Value'),
      '#description' => $this->t('One item of the list, as CiviCRM stores it.'),
      '#default_value' => $values[0] ?? '',
      '#size' => 30,
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function valueSubmit($form, FormStateInterface $form_state) {
    if (empty($this->definition['free values'])) {
      parent::valueSubmit($form, $form_state);
      return;
    }
    $value = trim((string) $form_state->getValue(['options', 'value']));
    $form_state->setValue(['options', 'value'], $value === '' ? [] : [$value => $value]);
  }

  /**
   * {@inheritdoc}
   */
  public function validate(): array {
    if (empty($this->definition['free values'])) {
      return parent::validate();
    }
    // Typed values have no option list to be checked against.
    if (!in_array($this->operator, $this->operatorValues(0)) && !in_array($this->operator, $this->operatorValues(1))) {
      return [$this->t('The operator is invalid on filter: @filter.', ['@filter' => $this->adminLabel(TRUE)])];
    }
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function adminSummary() {
    if (empty($this->definition['free values']) || $this->isAGroup() || !empty($this->options['exposed'])) {
      return parent::adminSummary();
    }
    $info = $this->operators();
    $values = in_array($this->operator, $this->operatorValues(1)) && is_array($this->value) ? implode(', ', $this->value) : '';
    return ($info[$this->operator]['short'] ?? $this->operator) . ($values !== '' ? ' ' . $values : '');
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    // A saved operator this filter cannot read would add no condition, and
    // the View would list what its filter was meant to hide (punch list J4).
    if ($this->isMulti() && !isset($this->operators()[$this->operator])) {
      $this->ensureMyTable();
      assert($this->query instanceof Sql);
      $this->query->addWhereExpression($this->options['group'], '1 = 0');
      $this->logger?->warning('The @view View filters @field by the operator "@operator", which a multi-value filter does not support; it lists nothing until the filter is saved again.', [
        '@view' => $this->view->storage->id(),
        '@field' => $this->adminLabel(),
        '@operator' => $this->operator,
      ]);
      return;
    }
    parent::query();
  }

  /**
   * {@inheritdoc}
   */
  protected function opSimple() {
    if (empty($this->value)) {
      return;
    }
    $this->ensureMyTable();
    assert($this->query instanceof Sql);
    $values = array_values($this->value);
    $field = "$this->tableAlias.$this->realField";

    if (!$this->isMulti()) {
      $this
        ->query
        ->addWhere($this->options['group'], $field, $values, $this->operator);
      return;
    }

    // An exposed text field left empty arrives as one empty item; like an
    // empty string filter, it filters nothing.
    $values = array_values(array_filter($values, static fn ($value) => (string) $value !== ''));
    if (!$values) {
      return;
    }
    [$snippet, $arguments] = ListColumnCondition::holds(
      $this->connection,
      $field,
      $values,
      $this->operator === 'and',
      $this->operator === 'not in',
      $this->getSerialization(),
      fn () => $this->placeholder(),
    );
    $this->query->addWhereExpression($this->options['group'], $snippet, $arguments);
  }

  /**
   * {@inheritdoc}
   */
  protected function opEmpty() {
    if (!$this->isMulti()) {
      parent::opEmpty();
      return;
    }
    $this->ensureMyTable();
    assert($this->query instanceof Sql);
    $this->query->addWhereExpression($this->options['group'], ListColumnCondition::isEmpty("$this->tableAlias.$this->realField", $this->getSerialization(), $this->operator === 'not empty'));
  }

  /**
   * {@inheritdoc}
   */
  public function operators(): array {
    $operators = parent::operators();
    if ($this->isMulti()) {
      // "Is empty" already means "holds no item" here, so the "empty string"
      // pair below would repeat it.
      $operators['not in']['title'] = $this->t('Is none of');
      return array_slice($operators, 0, 1, TRUE) + [
        'and' => [
          'title' => $this->t('Is all of'),
          'short' => $this->t('all of'),
          'short_single' => $this->t('='),
          'method' => 'opSimple',
          'values' => 1,
        ],
      ] + $operators;
    }
    if (!empty($this->definition['allow empty'])) {
      $operators += [
        'empty string' => [
          'title' => $this->t('Is EMPTY/NULL'),
          'method' => 'opEmptyString',
          'short' => $this->t('empty string'),
          'values' => 0,
        ],
        'not empty string' => [
          'title' => $this->t('Is not EMPTY/NULL'),
          'method' => 'opEmptyString',
          'short' => $this->t('not empty string'),
          'values' => 0,
        ],
      ];
    }
    return $operators;
  }

  /**
   * Operation for empty string.
   */
  protected function opEmptyString() {
    $this->ensureMyTable();
    assert($this->query instanceof Sql);
    $field = "$this->tableAlias.$this->realField";

    if ($this->operator == 'empty string') {
      $operator = "=";
      $nullOP = 'IS NULL';
    }
    else {
      $operator = "!=";
      $nullOP = 'IS NOT NULL';
    }

    $condition = new Condition('OR');
    $condition->condition($field, '', $operator);
    $condition->condition($field, NULL, $nullOP);

    $this->query->addWhere($this->options['group'], $condition);
  }

  /**
   * Whether the column holds a CiviCRM list.
   */
  protected function isMulti(): bool {
    return !empty($this->definition['multi']);
  }

  /**
   * The list form of the column, a \CRM_Core_DAO::SERIALIZE_* value.
   */
  protected function getSerialization(): int {
    return (int) ($this->definition['serialize'] ?? ListColumnCondition::BOOKEND);
  }

}
