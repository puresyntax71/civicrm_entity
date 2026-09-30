<?php

namespace Drupal\civicrm_entity\Api\Write;

use Drupal\civicrm_entity\Api\Api4ActionFactoryInterface;

/**
 * One API4 write as it passes through the compatibility adapters.
 *
 * Adapters are shared, stateless services; everything about the write in
 * hand lives here. The client builds one per prepareSaveAction() call and
 * hands it to the entity's adapter three times: before field mapping, after
 * it, and once the API4 action exists.
 */
final class Api4WriteRequest {

  /**
   * The values after field mapping, in API4's spelling.
   *
   * Empty until the client has mapped the prepared parameters.
   */
  public array $values = [];

  /**
   * Action controls an adapter set aside for configureAction().
   *
   * API3 passed some options alongside the record (Address's street_parsing,
   * GroupContact's tracking) which API4 takes as action setters rather than
   * values. An adapter removes them from the parameters and keeps them here.
   */
  public array $controls = [];

  public function __construct(
    public readonly Api4ActionFactoryInterface $actions,
    public readonly string $entity,
    public readonly string $api4Entity,
    public array $params,
    public string $operation,
    public readonly bool $validationOnly = FALSE,
  ) {
  }

}
