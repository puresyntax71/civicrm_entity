<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Cache;

/**
 * Keeps Drupal caches in step with writes made anywhere in CiviCRM.
 */
interface CacheInvalidatorInterface {

  /**
   * Records the references a record holds before it is written.
   */
  public function capture(string $civicrm_entity_name, int|string|null $id): void;

  /**
   * Invalidates everything depending on a written record.
   */
  public function invalidate(string $civicrm_entity_name, int|string|null $id, mixed $record = NULL): void;

  /**
   * Invalidates the entity a custom field value belongs to.
   */
  public function invalidateCustomValue(int|string $custom_group_id, int|string $entity_id): void;

  /**
   * Invalidates both sides of a contact merge.
   */
  public function invalidateMerge(int|string $main_id, int|string $other_id): void;

  /**
   * Invalidates everything derived from CiviCRM metadata.
   */
  public function invalidateMetadata(): void;

}
