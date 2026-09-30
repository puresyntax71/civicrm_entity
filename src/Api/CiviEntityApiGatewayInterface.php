<?php

namespace Drupal\civicrm_entity\Api;

/**
 * Provides a backend-neutral bridge to CiviCRM entities.
 */
interface CiviEntityApiGatewayInterface {

  /**
   * Gets records, preserving the legacy CiviCRM Entity result shape.
   */
  public function get(string $entity, array $params = []): array;

  /**
   * Deletes records, preserving the legacy result shape.
   */
  public function delete(string $entity, array $params): array;

  /**
   * Creates or updates a record.
   */
  public function save(string $entity, array $params): array;

  /**
   * Gets normalized field metadata.
   */
  public function getFields(string $entity, string $action = 'create'): array;

  /**
   * Gets options for a field.
   */
  public function getOptions(string $entity, string $fieldName): array;

  /**
   * Counts matching records.
   */
  public function getCount(string $entity, array $params = []): int;

  /**
   * Gets exactly one record, or an empty array when no single match exists.
   */
  public function getSingle(string $entity, array $params = []): array;

  /**
   * Gets a scalar value.
   */
  public function getValue(string $entity, array $params = []): mixed;

  /**
   * Initializes CiviCRM.
   */
  public function initialize(): void;

  /**
   * Gets custom-field metadata for a legacy custom_N field name.
   */
  public function getCustomFieldMetadata(string $fieldName): array|false;

}
