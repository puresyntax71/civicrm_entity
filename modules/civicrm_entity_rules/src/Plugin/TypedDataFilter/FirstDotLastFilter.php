<?php

namespace Drupal\civicrm_entity_rules\Plugin\TypedDataFilter;

use Drupal\Core\Entity\TypedData\EntityDataDefinitionInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\Core\TypedData\DataDefinitionInterface;
use Drupal\typed_data\Attribute\DataFilter;
use Drupal\typed_data\DataFilterBase;

/**
 * Turns a contact into a username: firstname.lastname.
 */
#[DataFilter(
  id: "firstdotlast",
  label: new TranslatableMarkup("Format username : firstname.lastname")
)]
class FirstDotLastFilter extends DataFilterBase {

  /**
   * {@inheritdoc}
   */
  public function canFilter(DataDefinitionInterface $definition) : bool {
    // Core keeps the type in the EntityType constraint as ['type' => ...]
    // now, so ask the definition for it (punch list J21).
    return $definition instanceof EntityDataDefinitionInterface
      && $definition->getEntityTypeId() === 'civicrm_contact';
  }

  /**
   * {@inheritdoc}
   */
  public function filtersTo(DataDefinitionInterface $definition, array $arguments) : DataDefinitionInterface {
    return DataDefinition::create('string');
  }

  /**
   * {@inheritdoc}
   */
  public function filter(DataDefinitionInterface $definition, $value, array $arguments, ?BubbleableMetadata $bubbleable_metadata = NULL) {
    $login = str_replace(' ', '', strtolower($value->get('first_name')->getString())) . '.' . strtolower($value->get('last_name')->getString());

    return filter_var($login, FILTER_SANITIZE_EMAIL);
  }

}
