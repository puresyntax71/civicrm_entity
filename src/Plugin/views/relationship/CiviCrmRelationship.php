<?php

namespace Drupal\civicrm_entity\Plugin\views\relationship;

use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\Plugin\views\relationship\EntityReverse as CivicrmEntityReverse;
use Drupal\Core\Form\FormStateInterface;
use Drupal\views\Attribute\ViewsRelationship;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Relationship for referencing civicrm_contact and civicrm_relationship.
 */
#[ViewsRelationship("civicrm_entity_civicrm_relationship")]
class CiviCrmRelationship extends CivicrmEntityReverse {

  /**
   * The CiviCRM API.
   */
  protected CiviCrmApiInterface $civicrmApi;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->civicrmApi = $container->get('civicrm_entity.api');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions(): array {
    $options = parent::defineOptions();
    $options['relationship_type'] = ['default' => []];
    $options['relationship_state'] = ['default' => FALSE];
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state) {
    parent::buildOptionsForm($form, $form_state);
    $form['relationship_type'] = [
      '#type' => 'select',
      '#multiple' => TRUE,
      '#title' => $this->t('Choose a specific relationship type(s)'),
      '#default_value' => $this->options['relationship_type'] ?? [],
      '#options' => $this->getRelationshipTypes(),
      '#description' => $this->t('Choose to limit this relationship to one or more specific types of CiviCRM relationship.'),
    ];
    $form['relationship_state'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Limit results only to active relationships?'),
      '#description' => $this->t('Exclude relationships that are inactive.'),
      '#default_value' => !empty($this->options['relationship_state']),
    ];
  }

  /**
   * Get the list of relationship types.
   */
  private function getRelationshipTypes() {
    $relTypes = $this->civicrmApi->get('RelationshipType', [
      'return' => ["id", "label_a_b", "label_b_a"],
      'options' => ['limit' => 0],
    ]);
    $options = [];
    foreach ($relTypes as $info) {
      $options[$info['id']] = "{$info['label_a_b']} | {$info['label_b_a']}";
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    if (!empty($this->options['relationship_type'])) {
      $this->definition['extra'][] = [
        'field' => 'relationship_type_id',
        'value' => $this->options['relationship_type'],
      ];
    }

    if (!empty($this->options['relationship_state'])) {
      $this->definition['extra'][] = [
        'field' => 'is_active',
        'value' => 1,
      ];
    }
    parent::query();
  }

}
