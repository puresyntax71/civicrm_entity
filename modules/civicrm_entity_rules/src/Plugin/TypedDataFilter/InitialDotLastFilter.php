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
 * Turns a contact into a username: initials.lastname.
 */
#[DataFilter(
  id: "initialdotlast",
  label: new TranslatableMarkup("Drupal Username : initial.lastname.")
)]
class InitialDotLastFilter extends DataFilterBase {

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
    $c = preg_match_all("/(?<=\b)[a-z]/i", ($value->get('first_name')->getString()), $m);
    if ($c > 0) {
      $login = strtolower(implode('', $m[0])) . '.' . strtolower($value->get('last_name')->getString());
    }
    else {
      $login = strtolower($value->get('last_name')->getString());
    }

    return filter_var($login, FILTER_SANITIZE_EMAIL);
  }

}
