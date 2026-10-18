<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Plugin\views\argument;

use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormStateInterface;
use Drupal\civicrm_entity\Views\ListColumnCondition;
use Drupal\views\Attribute\ViewsArgument;
use Drupal\views\Plugin\views\argument\StringArgument;
use Drupal\views\Plugin\views\query\Sql;

/**
 * Contextual filter on a column holding a CiviCRM list.
 *
 * Matches the argument against each item of the list, where core's string
 * and numeric arguments compared the whole column and found only rows holding
 * that one item (punch list J32). With "Allow multiple values", `a+b` asks for
 * any of the items and `a,b` for all of them. "Exclude" asks for the opposite,
 * which an empty list passes. Titles use the item labels when the definition
 * names an option list (`options callback`, `options arguments`), as the
 * multi-value filter does.
 *
 * @see \Drupal\civicrm_entity\Views\ListColumnCondition
 * @see docs/list-fields-in-views-plan.md
 */
#[ViewsArgument(
  id: 'civicrm_entity_list'
)]
class ListArgument extends StringArgument {

  /**
   * The item labels, keyed by item.
   *
   * @var array|null
   */
  protected ?array $itemLabels = NULL;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected Connection $connection) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions(): array {
    $options = parent::defineOptions();
    // Saved by core's numeric argument, which multi-country and multi-state
    // custom fields had.
    $options['not'] = ['default' => FALSE];
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state) {
    parent::buildOptionsForm($form, $form_state);
    // An item is matched whole: there are no first letters to group by.
    unset($form['glossary'], $form['limit']);
    $form['not'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Exclude'),
      '#description' => $this->t('If selected, rows holding the items entered are left out instead. A row with no items is never left out.'),
      '#default_value' => !empty($this->options['not']),
      '#group' => 'options][more',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function query($group_by = FALSE) {
    $argument = $this->argument;
    if (!empty($this->options['transform_dash'])) {
      $this->argument = strtr($argument, '-', ' ');
    }
    if (!empty($this->options['break_phrase'])) {
      $this->unpackArgumentValue();
    }
    else {
      $this->value = [$this->argument];
      $this->operator = 'or';
    }
    $this->argument = $argument;
    $this->ensureMyTable();
    assert($this->query instanceof Sql);
    [$snippet, $arguments] = ListColumnCondition::holds(
      $this->connection,
      "$this->tableAlias.$this->realField",
      $this->value,
      $this->operator === 'and',
      !empty($this->options['not']),
      (int) ($this->definition['serialize'] ?? ListColumnCondition::BOOKEND),
      fn () => $this->placeholder(),
    );
    $this->query->addWhereExpression(0, $snippet, $arguments);
  }

  /**
   * {@inheritdoc}
   */
  public function titleQuery() {
    $labels = $this->getItemLabels();
    return array_map(fn ($item) => $labels[$item] ?? $item, $this->value);
  }

  /**
   * {@inheritdoc}
   *
   * An argument that is not a `+` or `,` list of word characters, such as an
   * item holding spaces, is one item rather than none.
   */
  protected function unpackArgumentValue($force_int = FALSE) {
    parent::unpackArgumentValue($force_int);
    if ($this->value === []) {
      $this->value = [$this->argument];
      $this->operator = 'or';
    }
  }

  /**
   * Returns the item labels the definition's option list gives.
   */
  protected function getItemLabels(): array {
    if ($this->itemLabels === NULL) {
      $this->itemLabels = [];
      $callback = $this->definition['options callback'] ?? NULL;
      if ($callback && is_callable($callback)) {
        $options = isset($this->definition['options arguments'])
          ? call_user_func($callback, $this->definition['options arguments'])
          : call_user_func($callback);
        $this->itemLabels = is_array($options) ? $options : [];
      }
    }
    return $this->itemLabels;
  }

}
