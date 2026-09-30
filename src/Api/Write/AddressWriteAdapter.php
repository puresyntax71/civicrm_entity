<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Address.
 *
 * API3's street_parsing, skip_geocode and fix_address are action controls,
 * not record values; they are captured here and applied to the API4 action's
 * setters once it exists.
 */
class AddressWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'address';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'street_parsing',
      'skip_geocode',
      'fix_address',
      'world_region',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    foreach (['street_parsing', 'skip_geocode', 'fix_address'] as $field) {
      if (array_key_exists($field, $request->params)) {
        $request->controls[$field] = (bool) $request->params[$field];
        unset($request->params[$field]);
      }
    }
    // API3 exposes this derived read value in create metadata, but it has
    // never been a stored Address write field.
    unset($request->params['world_region']);
  }

  /**
   * {@inheritdoc}
   */
  public function configureAction(object $action, Api4WriteRequest $request): void {
    $setters = [
      'street_parsing' => 'setStreetParsing',
      'skip_geocode' => 'setSkipGeocode',
      'fix_address' => 'setFixAddress',
    ];
    foreach ($request->controls as $field => $value) {
      $action->{$setters[$field]}($value);
    }
  }

}
