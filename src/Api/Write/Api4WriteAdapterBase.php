<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * Base class for write adapters: every phase is a no-op until overridden.
 */
abstract class Api4WriteAdapterBase implements Api4WriteAdapterInterface {

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
  }

  /**
   * {@inheritdoc}
   */
  public function prepareValues(Api4WriteRequest $request): void {
  }

  /**
   * {@inheritdoc}
   */
  public function configureAction(object $action, Api4WriteRequest $request): void {
  }

}
