<?php

namespace Drupal\civicrm_entity\Plugin\views\field;

use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Drupal\views\ViewExecutable;
use Drupal\views\Plugin\views\display\DisplayPluginBase;
use Drupal\civicrm_entity\CiviCrmApiInterface;

/**
 * Display file link base on CiviCRM.
 */
#[ViewsField("civicrm_entity_activity_attachments")]
class ActivityAttachments extends FieldPluginBase {

  /**
   * The CiviCRM API.
   *
   * @var \Drupal\civicrm_entity\CiviCrmApiInterface
   */
  protected $civicrmApi;

  /**
   * {@inheritdoc}
   */
  public function usesGroupBy() {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, array $plugin_definition, CiviCrmApiInterface $civicrm_api) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->civicrmApi = $civicrm_api;
  }

  /**
   * {@inheritdoc}
   */
  public function init(ViewExecutable $view, DisplayPluginBase $display, ?array &$options = NULL) {
    parent::init($view, $display, $options);
    $this->civicrmApi->civicrmInitialize();
  }

  /**
   * {@inheritdoc}
   *
   * No native return type. FieldHandlerInterface promises
   * `string|MarkupInterface`, but Views field plugins routinely return a render
   * array instead -- core's own EntityField does -- and this one returns an
   * item list. Declaring the promised type would fatal on the first row with an
   * attachment. The annotation records what is actually returned.
   *
   * @return array|null
   *   A render array of attachment links, or NULL when there are none.
   */
  public function render(ResultRow $values) {
    $value = $this->getValue($values);

    if ($value) {
      $items = [];
      foreach (\CRM_Core_BAO_File::getEntityFile('civicrm_activity', $value) as $file) {
        $items[] = [
          '#type' => 'inline_template',
          '#template' => $file['href'],
        ];
      }

      return [
        '#theme' => 'item_list',
        '#items' => $items,
      ];
    }

    return NULL;
  }

}
