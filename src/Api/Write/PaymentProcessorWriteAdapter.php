<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for PaymentProcessor.
 */
class PaymentProcessorWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'payment_processor';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'financial_account_id',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->preparePaymentProcessorValues($request->params, $request->operation);
  }

  /**
   * Supplies API3's required/default pseudo-field to API4 PaymentProcessor.
   */
  private function preparePaymentProcessorValues(array $params, string $operation): array {
    if ($operation === 'create' && empty($params['financial_account_id'])) {
      $params['financial_account_id'] = \CRM_Financial_BAO_PaymentProcessor::getDefaultFinancialAccountID();
    }
    if ($operation === 'update' && isset($params['id'], $params['is_active'])) {
      $current = \CRM_Core_DAO::getFieldValue(
        'CRM_Financial_DAO_PaymentProcessor',
        $params['id'],
        'is_active',
      );
      if ((bool) $current === (bool) $params['is_active']) {
        // CiviCRM 6.18 treats the presence of is_active as a change and tries
        // to update a paired test processor, even when no such record exists.
        unset($params['is_active']);
      }
    }
    return $params;
  }

}
