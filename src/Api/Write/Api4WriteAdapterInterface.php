<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * Reproduces one entity's API3 write behaviour ahead of a Core API4 write.
 *
 * Generic API4 CRUD does not do everything API3's per-entity create wrappers
 * did: derive dates, resolve names to IDs, refuse stale updates, translate
 * controls into action setters. An adapter carries that behaviour for one
 * entity. Api4EntityClient::prepareSaveAction() looks the adapter up by the
 * API3 entity name and calls its three phases in order; an entity with no
 * adapter is written exactly as API4 receives it.
 *
 * Adapters are collected as services tagged civicrm_entity.api4_write_adapter
 * and are registered for autoconfiguration, so a module can add one for an
 * entity of its own by declaring a service that implements this interface
 * with autoconfigure enabled, or by tagging it explicitly. Adapters are shared
 * services: keep per-request state on the request, never on the adapter.
 *
 * @see \Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection
 * @see \Drupal\civicrm_entity\Api\Api4EntityClient::prepareSaveAction()
 */
interface Api4WriteAdapterInterface {

  /**
   * The API3 entity name this adapter serves.
   *
   * Must equal the capability registry's key for the entity, such as
   * 'contact' or 'group_contact'; the client looks adapters up with
   * $definition['api3'].
   */
  public function getEntity(): string;

  /**
   * Stable fields this adapter implements rather than API4 record fields.
   *
   * These are the compatibility spellings the audit reports as adapted, so
   * the list is a declaration, not a reflection of what the code touches:
   * a name API3 accepted and this adapter's entity passes through to a BAO
   * (Activity's assignee_contact_id, Contribution's note) belongs here even
   * though no line of the adapter names it. Read by CiviEntityAudit only.
   *
   * @return string[]
   *   Field names in the stable, API3-derived spelling.
   */
  public function getAdapterFields(): array;

  /**
   * Rewrites the API3-shaped parameters before they are mapped to API4.
   *
   * May change $request->params, switch $request->operation (PledgePayment
   * turns a create into an update of the oldest instalment), set aside
   * $request->controls for configureAction(), or throw a CRM_Core_Exception
   * carrying the structured error data the gateway normalises. In validation
   * mode ($request->validationOnly) every lookup must stay read-only.
   */
  public function prepareParams(Api4WriteRequest $request): void;

  /**
   * Adjusts the mapped values, in API4's spelling, before the action is built.
   *
   * Runs after the field mapper, which is what separates it from
   * prepareParams(): the mapper's alias checks and custom-field renames have
   * already happened.
   */
  public function prepareValues(Api4WriteRequest $request): void;

  /**
   * Applies anything set aside in $request->controls to the built action.
   *
   * Called after the update condition is in place and before setValues().
   */
  public function configureAction(object $action, Api4WriteRequest $request): void;

}
