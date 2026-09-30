<?php

namespace Drupal\civicrm_entity\Api;

/**
 * Defines a CiviCRM API backend used by the gateway.
 */
interface CiviEntityClientInterface {

  /**
   * Gets records using API3-compatible parameters and return keys.
   */
  public function get(string $entity, array $params = []): array;

  /**
   * Deletes records matching API3-compatible parameters.
   */
  public function delete(string $entity, array $params): array;

  /**
   * Creates or updates a record and returns an API3-compatible envelope.
   */
  public function save(string $entity, array $params, string $operation): array;

  /**
   * Gets normalized field metadata for a public CE entity type.
   */
  public function getFields(string $entity, string $action = 'create'): array;

  /**
   * Gets selectable values for a field.
   */
  public function getOptions(string $entity, string $fieldName): array;

  /**
   * Counts records matching API3-compatible parameters.
   */
  public function getCount(string $entity, array $params = []): int;

  /**
   * Gets exactly one matching record, or an empty array.
   */
  public function getSingle(string $entity, array $params = []): array;

  /**
   * Gets one field value from exactly one matching record.
   */
  public function getValue(string $entity, array $params = []): mixed;

  /**
   * Initializes CiviCRM before direct API use.
   */
  public function initialize(): void;

}
