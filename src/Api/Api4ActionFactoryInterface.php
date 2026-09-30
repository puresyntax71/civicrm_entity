<?php

namespace Drupal\civicrm_entity\Api;

/**
 * Builds API4 actions with the module's permission-checking policy applied.
 *
 * Implemented by Api4EntityClient and handed to the write adapters on the
 * write request, so an adapter that has to read or write CiviCRM while it
 * prepares a record -- Mailing's optimistic lock, Contact's employer
 * lookup -- issues the same call the client would, under the same
 * check_permissions setting, and unit tests can intercept it in one place.
 */
interface Api4ActionFactoryInterface {

  /**
   * Creates the concrete API4 action and preserves permission checking.
   *
   * @param string $entity
   *   The API4 entity name, such as 'Contact'.
   * @param string $operation
   *   The API4 action name, such as 'get' or 'getDuplicates'.
   * @param bool|null $checkPermissions
   *   Whether CiviCRM checks permissions, or NULL for the configured default.
   *
   * @return object
   *   The API4 action.
   *
   * @throws \BadMethodCallException
   *   When the entity or the action does not exist in API4.
   */
  public function createAction(string $entity, string $operation, ?bool $checkPermissions = NULL): object;

}
