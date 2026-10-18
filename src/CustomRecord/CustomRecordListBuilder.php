<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\civicrm_entity\CivicrmEntityListBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the records of a multi-record custom group.
 *
 * A record has no title, so the list shows its parent and the group's first
 * fields instead.
 */
class CustomRecordListBuilder extends CivicrmEntityListBuilder {

  /**
   * How many of the group's fields the list shows.
   */
  private const int FIELDS_SHOWN = 3;

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    $instance = parent::createInstance($container, $entity_type);
    $instance->entityFieldManager = $container->get('entity_field.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Not the CiviCRM Entity list's ID and label: a record's label is only its
   * group and number.
   */
  public function buildHeader(): array {
    $header = [
      'id' => $this->t('ID'),
      'entity_id' => $this->t('Belongs to'),
    ];
    foreach ($this->shownFields() as $name => $definition) {
      $header[$name] = $definition->getLabel();
    }
    return $header + EntityListBuilder::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    $parent = $entity->get('entity_id')->entity;
    $row = [
      'id' => $entity->hasLinkTemplate('canonical') ? $entity->toLink((string) $entity->id()) : $entity->id(),
      'entity_id' => $parent ? ($parent->hasLinkTemplate('canonical') ? $parent->toLink() : $parent->label()) : '',
    ];
    // Through the field's formatter, so an option shows its label and a
    // reference the entity's, not what is stored; a field the user may not
    // view shows nothing.
    foreach ($this->shownFields() as $name => $definition) {
      $row[$name] = ['data' => $entity->get($name)->view(['label' => 'hidden'] + $definition->getDisplayOptions('view'))];
    }
    return $row + EntityListBuilder::buildRow($entity);
  }

  /**
   * The group's first fields, in the order CiviCRM gives them.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface[]
   *   Field definitions keyed by `custom_N`.
   */
  private function shownFields(): array {
    $group = $this->entityType->get('civicrm_custom_record');
    $definitions = $this->entityFieldManager->getBaseFieldDefinitions($this->entityTypeId);
    $shown = [];
    foreach (array_keys($group['fields'] ?? []) as $name) {
      if (isset($definitions[$name])) {
        $shown[$name] = $definitions[$name];
      }
      if (count($shown) === self::FIELDS_SHOWN) {
        break;
      }
    }
    return $shown;
  }

}
