<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Contribution.
 */
class ContributionWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'contribution';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'payment_processor',
      'note',
      'soft_credit_to',
      'honor_contact_id',
      'honor_type_id',
      'skipRecentView',
      'skipLineItem',
      'batch_id',
      'refund_trxn_id',
      'card_type_id',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareContributionValues($request->params, $request->operation);
  }

  /**
   * Reproduces the API3 Contribution wrapper transformations before API4.
   */
  private function prepareContributionValues(array $params, string $operation): array {
    if (empty($params['skipCleanMoney'])) {
      foreach (['total_amount', 'net_amount', 'fee_amount', 'non_deductible_amount'] as $field) {
        if (isset($params[$field])) {
          $params[$field] = \CRM_Utils_Rule::cleanMoney($params[$field]);
        }
      }
    }
    $params['skipCleanMoney'] = TRUE;

    if ($operation === 'update' && !empty($params['id']) && !empty($params['financial_type_id'])) {
      $errors = [];
      \CRM_Contribute_BAO_Contribution::checkFinancialTypeChange($params['financial_type_id'], $params['id'], $errors);
      if (isset($errors['financial_type_id'])) {
        throw new \CRM_Core_Exception($errors['financial_type_id'], 'invalid_financial_type', [
          'error_code' => 'invalid_financial_type',
          'fields' => ['financial_type_id'],
        ]);
      }
    }
    if ($operation === 'create'
      && !isset($params['tax_amount'])
      && empty($params['line_item'])
      && empty($params['skipLineItem'])
      && !empty($params['financial_type_id'])) {
      $taxRate = \CRM_Core_PseudoConstant::getTaxRates()[$params['financial_type_id']] ?? 0;
      if ($taxRate && isset($params['total_amount'])) {
        $params['tax_amount'] = $params['total_amount'] * ($taxRate / 100);
        $params['total_amount'] += $params['tax_amount'];
      }
    }
    if (!empty($params['soft_credit_to'])) {
      $params['soft_credit'][] = [
        'contact_id' => $params['soft_credit_to'],
        'amount' => $params['total_amount'],
        'soft_credit_type_id' => \CRM_Core_OptionGroup::getDefaultValue('soft_credit_type'),
      ];
    }
    if (!empty($params['honor_contact_id'])) {
      $params['soft_credit'][] = [
        'contact_id' => $params['honor_contact_id'],
        'amount' => $params['total_amount'],
        'soft_credit_type_id' => $params['honor_type_id'] ?? \CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionSoft', 'soft_credit_type_id', 'in_honor_of'),
      ];
    }
    return $params;
  }

}
