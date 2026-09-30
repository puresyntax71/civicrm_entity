<?php

namespace Drupal\civicrm_entity\Api\Write;

use Drupal\civicrm_entity\Api\Api4ActionFactoryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;

/**
 * API3-compatible write preparation for Contact.
 */
class ContactWriteAdapter extends Api4WriteAdapterBase {

  public function __construct(
    protected CiviEntityFieldMapper $fieldMapper,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'contact';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'current_employer',
      'dupe_check',
      'skip_greeting_processing',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareContactValues($request->params, $request->operation, $request->validationOnly, $request->actions);
  }

  /**
   * Translates Contact's API3-only compatibility inputs to API4 behavior.
   */
  private function prepareContactValues(array $params, string $operation, bool $validationOnly, Api4ActionFactoryInterface $actions): array {
    $contactType = $params['contact_type'] ?? NULL;
    if (!$contactType && $operation === 'update' && !empty($params['id'])) {
      $contact = $actions->createAction('Contact', 'get')
        ->addSelect('contact_type')
        ->addWhere('id', '=', (int) $params['id'])
        ->setLimit(1)
        ->execute()
        ->first();
      if (!$contact) {
        throw $this->contactCompatibilityException(
          sprintf('Contact id %d not found or is not accessible.', $params['id']),
          'invalid_contact',
          ['id'],
        );
      }
      $contactType = $contact['contact_type'];
      $params['contact_type'] = $contactType;
    }
    $contactType ??= 'Individual';

    $dupeCheck = !empty($params['dupe_check']);
    unset($params['dupe_check']);
    if ($dupeCheck) {
      $this->assertNoContactDuplicates($params, $contactType, $actions);
    }

    $hasCurrentEmployer = array_key_exists('current_employer', $params);
    $currentEmployer = $params['current_employer'] ?? NULL;
    unset($params['current_employer']);
    $hasEmployerId = array_key_exists('employer_id', $params);
    $employerId = $params['employer_id'] ?? NULL;

    if (($hasCurrentEmployer || ($hasEmployerId && $employerId !== NULL && $employerId !== '')) && $contactType !== 'Individual') {
      throw $this->contactCompatibilityException(
        'Current employer can only be set for an Individual contact.',
        'invalid_employer',
        [$hasCurrentEmployer ? 'current_employer' : 'employer_id'],
      );
    }

    if ($hasCurrentEmployer && ($currentEmployer === NULL || $currentEmployer === '')) {
      if (!$hasEmployerId) {
        $params['employer_id'] = NULL;
      }
      return $params;
    }

    if ($hasCurrentEmployer && $this->isIntegerIdentifier($currentEmployer)) {
      $resolvedId = (int) $currentEmployer;
      $hasConcreteEmployerId = $hasEmployerId && $employerId !== NULL && $employerId !== '';
      if ($resolvedId < 1 || ($hasConcreteEmployerId && (int) $employerId !== $resolvedId)) {
        throw $this->contactCompatibilityException(
          'Employer name and Employer id Mismatch',
          'employer_mismatch',
          ['current_employer', 'employer_id'],
        );
      }
      $this->assertOrganization($resolvedId, 'current_employer', $actions);
      $params['employer_id'] = $resolvedId;
      return $params;
    }

    if ($hasCurrentEmployer) {
      $organizationName = trim((string) $currentEmployer);
      if ($organizationName === '') {
        $params['employer_id'] = NULL;
        return $params;
      }
      $duplicates = $actions->createAction('Contact', 'getDuplicates')
        ->setDedupeRule('Organization.Supervised')
        ->setValues(['organization_name' => $organizationName])
        ->execute()
        ->column('id');
      $duplicates = array_values(array_unique(array_map('intval', $duplicates)));

      if ($hasEmployerId && $employerId !== NULL && $employerId !== '') {
        $employerId = (int) $employerId;
        if (!in_array($employerId, $duplicates, TRUE)) {
          throw $this->contactCompatibilityException(
            'Employer name and Employer id Mismatch',
            'employer_mismatch',
            ['current_employer', 'employer_id'],
          );
        }
        $params['employer_id'] = $employerId;
      }
      elseif (count($duplicates) > 1) {
        throw $this->contactCompatibilityException(
          'Found more than one Organisation with same Name.',
          'multiple_employers',
          ['current_employer'],
        );
      }
      elseif ($duplicates) {
        $params['employer_id'] = reset($duplicates);
      }
      elseif (!$validationOnly) {
        $organization = $actions->createAction('Contact', 'create')
          ->setValues([
            'contact_type' => 'Organization',
            'organization_name' => $organizationName,
          ])
          ->execute()
          ->first();
        $params['employer_id'] = (int) $organization['id'];
      }
      else {
        unset($params['employer_id']);
      }
    }
    elseif ($hasEmployerId && $employerId !== NULL && $employerId !== '') {
      $this->assertOrganization((int) $employerId, 'employer_id', $actions);
    }

    return $params;
  }

  /**
   * Runs Contact.getDuplicates with API4 permissions and API4-known fields.
   */
  private function assertNoContactDuplicates(array $params, string $contactType, Api4ActionFactoryInterface $actions): void {
    unset($params['id'], $params['contact_id'], $params['current_employer'], $params['employer_id'], $params['skip_greeting_processing']);
    $values = $this->fieldMapper->valuesToApi4('contact', $params);
    $action = $actions->createAction('Contact', 'getDuplicates')
      ->setDedupeRule($contactType . '.Unsupervised');
    $values = array_intersect_key($values, $action->entityFields());
    $ids = $action->setValues($values)->execute()->column('id');
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if ($ids) {
      throw $this->contactCompatibilityException(
        'Found matching contacts: ' . implode(',', $ids),
        'duplicate',
        ['dupe_check'],
        ['ids' => $ids],
      );
    }
  }

  /**
   * Verifies an employer ID identifies an accessible Organization.
   */
  private function assertOrganization(int $id, string $field, Api4ActionFactoryInterface $actions): void {
    if ($id < 1 || !$actions->createAction('Contact', 'get')
      ->addSelect('id')
      ->addWhere('id', '=', $id)
      ->addWhere('contact_type', '=', 'Organization')
      ->setLimit(1)
      ->execute()
      ->first()) {
      throw $this->contactCompatibilityException(
        sprintf(':%s must reference an Organization.', $field),
        'invalid_employer',
        [$field],
      );
    }
  }

  /**
   * Checks whether a legacy current_employer value is an integer ID.
   */
  private function isIntegerIdentifier(mixed $value): bool {
    return is_int($value) || (is_string($value) && (bool) preg_match('/^\d+$/D', $value));
  }

  /**
   * Creates a structured compatibility exception for gateway normalization.
   */
  private function contactCompatibilityException(string $message, string $code, array $fields, array $data = []): \CRM_Core_Exception {
    return new \CRM_Core_Exception($message, $code, $data + [
      'error_code' => $code,
      'fields' => $fields,
    ]);
  }

}
