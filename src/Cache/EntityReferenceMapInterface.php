<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Cache;

/**
 * Maps CiviCRM records onto the records they reference.
 */
interface EntityReferenceMapInterface {

  /**
   * Returns the references held by a CiviCRM entity.
   *
   * @return \Drupal\civicrm_entity\Cache\EntityReference[]
   *   The references, one per foreign key the entity holds.
   */
  public function getReferences(string $civicrm_entity_name): array;

  /**
   * Returns the entity type ID a custom group extends, or NULL if unsupported.
   */
  public function getCustomGroupEntityTypeId(int|string $custom_group_id): ?string;

  /**
   * Discards the derived map.
   */
  public function reset(): void;

}
