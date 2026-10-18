<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Plugin\views\field;

use Drupal\Core\Form\FormStateInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\display\DisplayPluginBase;
use Drupal\views\Plugin\views\field\EntityField;
use Drupal\views\ViewExecutable;

/**
 * Displays a field whose values CiviCRM keeps as a list in one column.
 *
 * The values are rendered from the loaded entity, all in the same row. A row
 * per value needs a table with a row per value, as a Drupal multi-value field
 * has; CiviCRM's list has none, so the core field handler's per-value rows,
 * its click sorting and its aggregation do not apply.
 *
 * @see docs/list-fields-in-views-plan.md
 */
#[ViewsField("civicrm_entity_list_field")]
class ListField extends EntityField {

  /**
   * {@inheritdoc}
   */
  public function init(ViewExecutable $view, DisplayPluginBase $display, ?array &$options = NULL) {
    if ($options !== NULL) {
      $options['group_rows'] = TRUE;
    }
    parent::init($view, $display, $options);
    $this->options['group_rows'] = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
  public function multiple_options_form(&$form, FormStateInterface $form_state) {
    parent::multiple_options_form($form, $form_state);
    $form['group_rows']['#disabled'] = TRUE;
    $form['group_rows']['#value'] = TRUE;
    $form['group_rows']['#description'] = $this->t('CiviCRM keeps these values as a list in one column, so they are always shown in the same row.');
  }

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
  public function add_field_table($use_groupby) {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function clickSortable(): bool {
    return FALSE;
  }

}
