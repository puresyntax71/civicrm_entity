<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for PledgePayment.
 */
class PledgePaymentWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'pledge_payment';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'option.create_new',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    [$request->params, $request->operation] = $this->preparePledgePaymentValues($request->params, $request->operation);
  }

  /**
   * Maps API3 PledgePayment.create to API4 update of the oldest installment.
   */
  private function preparePledgePaymentValues(array $params, string $operation): array {
    $createNew = !empty($params['option.create_new']);
    unset($params['option.create_new']);
    if ($operation === 'create' && empty($params['id']) && !$createNew) {
      $payment = !empty($params['pledge_id'])
        ? \CRM_Pledge_BAO_PledgePayment::getOldestPledgePayment($params['pledge_id'])
        : [];
      if (!$payment) {
        throw new \CRM_Core_Exception("There are no unmatched payment on this pledge. Pass in the pledge_payment id to specify one or 'option.create_new' to create one", 'no_unmatched_payment', [
          'error_code' => 'no_unmatched_payment',
          'fields' => ['pledge_id'],
        ]);
      }
      $params['id'] = (int) $payment['id'];
      if (isset($payment['currency'])) {
        // API3 merges the scheduled payment over caller input.
        $params['currency'] = $payment['currency'];
      }
      $operation = 'update';
    }
    return [$params, $operation];
  }

}
