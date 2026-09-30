<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for GroupContact.
 *
 * API3's method and tracking are subscription-history controls, not record
 * values; they are captured here and applied to the API4 action's setters
 * once it exists.
 */
class GroupContactWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'group_contact';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'method',
      'tracking',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    foreach (['method', 'tracking'] as $field) {
      if (array_key_exists($field, $request->params)) {
        $request->controls[$field] = (string) $request->params[$field];
        unset($request->params[$field]);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function configureAction(object $action, Api4WriteRequest $request): void {
    self::applyHistoryControls($action, $request->controls['method'] ?? NULL, $request->controls['tracking'] ?? NULL);
  }

  /**
   * Applies API3 GroupContact subscription-history controls to API4.
   *
   * Public and static because Api4EntityClient::delete() needs it too: API3
   * GroupContact.delete means unsubscribe, which API4 expresses as an update
   * with the same controls.
   */
  public static function applyHistoryControls(object $action, ?string $method, ?string $tracking): void {
    if ($method !== NULL) {
      $action->setMethod($method);
    }
    if ($tracking !== NULL) {
      $action->setTracking($tracking);
    }
  }

}
