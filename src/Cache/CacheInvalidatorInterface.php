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

  /**
   * Invalidates everything derived from CiviCRM's custom groups and fields.
   *
   * Beyond the metadata: the entity types, their field definitions, typed data
   * and Views data. A group or field adds fields to the entity it extends or
   * takes them away, and a multi-record group's record type comes and goes
   * with it.
   */
  public function invalidateSchema(): void;

  /**
   * Flushes CiviCRM's cached metadata, and everything derived from it.
   *
   * CiviCRM caches its groups and fields, and a change made to its tables
   * directly -- a database restore or import, an SQL edit -- reaches that
   * cache only when CiviCRM's caches are next flushed.
   */
  public function refreshMetadata(): void;

}
