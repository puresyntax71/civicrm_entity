<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Case.
 */
class CaseWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'case';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'contact_id',
      'creator_id',
      'medium_id',
      'orig_contact_id',
      'case_type',
      'move_to_trash',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareCaseValues($request->params, $request->operation, $request->validationOnly);
  }

  /**
   * Preserves API3 Case client-replacement behavior around API4 update.
   */
  private function prepareCaseValues(array $params, string $operation, bool $validationOnly): array {
    if (isset($params['contact_id']) && !is_array($params['contact_id'])) {
      $params['contact_id'] = [$params['contact_id']];
    }
    if (!empty($params['case_type']) || !empty($params['case_type_id'])) {
      $caseTypes = \CRM_Case_PseudoConstant::caseType('name', FALSE);
      if (empty($params['case_type_id'])) {
        $params['case_type_id'] = array_search($params['case_type'], $caseTypes);
        if (!$params['case_type_id']) {
          $labels = \CRM_Case_PseudoConstant::caseType('title', FALSE);
          $params['case_type_id'] = array_search($params['case_type'], $labels);
        }
      }
      if (empty($params['case_type_id']) || !isset($caseTypes[$params['case_type_id']])) {
        throw new \CRM_Core_Exception('Invalid case type', 'invalid_case_type', [
          'fields' => [empty($params['case_type']) ? 'case_type_id' : 'case_type'],
        ]);
      }
      unset($params['case_type']);
    }
    if ($operation !== 'update') {
      return $params;
    }
    if (array_key_exists('creator_id', $params)) {
      throw new \CRM_Core_Exception('You cannot update creator id', 'immutable_field', [
        'error_code' => 'immutable_field',
        'fields' => ['creator_id'],
      ]);
    }
    if (empty($params['contact_id']) || empty($params['id'])) {
      unset($params['orig_contact_id']);
      return $params;
    }

    $originalIds = array_map('intval', \CRM_Case_BAO_Case::retrieveContactIdsByCaseId((int) $params['id']));
    if (count($originalIds) > 1 && empty($params['orig_contact_id'])) {
      throw new \CRM_Core_Exception('Case is linked with more than one contact id. Provide the required params orig_contact_id to be replaced', 'mandatory_missing', [
        'error_code' => 'mandatory_missing',
        'fields' => ['orig_contact_id'],
      ]);
    }
    $originalId = !empty($params['orig_contact_id'])
      ? (int) $params['orig_contact_id']
      : (int) reset($originalIds);
    if ($originalId && !in_array($originalId, $originalIds, TRUE)) {
      throw new \CRM_Core_Exception('Invalid case contact id (orig_contact_id)', 'invalid_contact', [
        'error_code' => 'invalid_contact',
        'fields' => ['orig_contact_id'],
      ]);
    }
    $contacts = array_values(array_filter(array_map('intval', (array) $params['contact_id'])));
    $mainContactId = (int) reset($contacts);
    if ($mainContactId && !in_array($mainContactId, $originalIds, TRUE) && !$validationOnly) {
      $mergedIds = \CRM_Case_BAO_Case::mergeCases($mainContactId, (int) $params['id'], $originalId, NULL, TRUE);
      $params['id'] = (int) reset($mergedIds);
    }
    unset($params['contact_id'], $params['orig_contact_id']);
    return $params;
  }

}
