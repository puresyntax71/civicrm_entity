<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Pledge.
 */
class PledgeWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'pledge';
  }

  /**
   * {@inheritdoc}
   */
  public function prepareValues(Api4WriteRequest $request): void {
    $request->values = $this->preparePledgeValues($request->values, $request->operation);
  }

  /**
   * Reproduces API3 Pledge input derivations before API4 required checks.
   */
  private function preparePledgeValues(array $values, string $operation): array {
    if ($operation === 'create') {
      foreach (['contact_id', 'amount', 'installments', 'start_date', 'financial_type_id'] as $required) {
        if (!isset($values[$required]) || $values[$required] === '') {
          throw new \CRM_Core_Exception(sprintf('Mandatory values missing from Pledge: %s', $required), 'mandatory_missing', ['fields' => [$required]]);
        }
      }
      $values['create_date'] ??= date('Y-m-d H:i:s');
      $values['original_installment_amount'] ??= ((float) $values['amount'] / max(1, (int) $values['installments']));
      $values['status_id'] ??= \CRM_Core_PseudoConstant::getKey('CRM_Pledge_BAO_Pledge', 'status_id', 'Pending');
    }
    if (isset($values['original_installment_amount'], $values['installments'])) {
      $values['amount'] = (float) $values['original_installment_amount'] * (int) $values['installments'];
    }
    return $values;
  }

}
