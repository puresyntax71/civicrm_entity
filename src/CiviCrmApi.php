<?php

namespace Drupal\civicrm_entity;

use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;

/**
 * The CiviCRM API bridge other modules inject, delegating to the gateway.
 *
 * `civicrm_entity.api` and CiviCrmApiInterface are the service ID and type
 * this module has always exposed, so they are kept as the public surface.
 * Every call is passed to CiviEntityApiGatewayInterface, which selects the
 * API3 or API4 backend per operation.
 */
class CiviCrmApi implements CiviCrmApiInterface {

  /**
   * Constructs a new CiviCrmApi object.
   *
   * @param \Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface $gateway
   *   The backend-neutral API gateway.
   */
  public function __construct(
    protected CiviEntityApiGatewayInterface $gateway,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function get($entity, array $params = []): array {
    return $this->gateway->get($entity, $params);
  }

  /**
   * {@inheritdoc}
   */
  public function delete($entity, array $params): array {
    return $this->gateway->delete($entity, $params);
  }

  /**
   * {@inheritdoc}
   */
  public function save($entity, array $params): array {
    return $this->gateway->save($entity, $params);
  }

  /**
   * {@inheritdoc}
   */
  public function getFields($entity, $action = ''): array {
    return $this->gateway->getFields($entity, $action ?: 'get');
  }

  /**
   * {@inheritdoc}
   */
  public function getOptions($entity, $field_name): array {
    return $this->gateway->getOptions($entity, $field_name);
  }

  /**
   * {@inheritdoc}
   */
  public function getCount($entity, array $params = []): int {
    return $this->gateway->getCount($entity, $params);
  }

  /**
   * {@inheritdoc}
   */
  public function getSingle($entity, array $params = []): array {
    return $this->gateway->getSingle($entity, $params);
  }

  /**
   * {@inheritdoc}
   */
  public function getValue($entity, array $params = []): mixed {
    return $this->gateway->getValue($entity, $params);
  }

  /**
   * {@inheritdoc}
   */
  public function civicrmInitialize() {
    $this->gateway->initialize();
  }

  /**
   * {@inheritdoc}
   */
  public function getCustomFieldMetadata($field_name): array|false {
    return $this->gateway->getCustomFieldMetadata($field_name);
  }

  /**
   * Ensures that CiviCRM is loaded and API function available.
   */
  protected function initialize() {
    $this->gateway->initialize();
  }

}
