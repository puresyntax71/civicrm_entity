<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for LocBlock.
 */
class LocBlockWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'loc_block';
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareLocBlockValues($request->params);
  }

  /**
   * Enforces API3 LocBlock's one-of location-record requirement.
   */
  private function prepareLocBlockValues(array $params): array {
    foreach (['address_id', 'phone_id', 'im_id', 'email_id'] as $field) {
      if (!empty($params[$field])) {
        return $params;
      }
    }
    throw new \CRM_Core_Exception(
      'At least one of address_id, phone_id, im_id or email_id is required.',
      'mandatory_missing',
      ['fields' => ['address_id', 'phone_id', 'im_id', 'email_id']],
    );
  }

}
