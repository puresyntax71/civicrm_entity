<?php

namespace Drupal\civicrm_entity\Validation;

use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;

/**
 * CE-owned metadata, semantic, and API4 event validator.
 */
class CiviEntityValidator implements CiviEntityValidatorInterface {

  private const array CREATE_REQUIRED = [
    'address' => ['contact_id', 'location_type_id'],
    'contact' => ['contact_type'],
    'grant' => ['contact_id', 'grant_type_id', 'amount_total', 'status_id'],
    'campaign' => ['title'],
    'survey' => ['title'],
    'pledge' => ['contact_id', 'amount', 'installments', 'start_date', 'financial_type_id'],
    'pledge_payment' => ['pledge_id', 'status_id'],
    'case' => ['contact_id', 'case_type_id', 'subject'],
    'case_type' => ['name', 'title'],
  ];

  public function __construct(
    protected CiviEntityApiGatewayInterface $gateway,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected CiviEntityFieldMapper $fieldMapper,
    protected Api4ValidationProbe $api4ValidationProbe,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function validate(string $entity, string $operation, array $values): array {
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $entity = $definition['api3'];
    $errors = [];
    if ($this->capabilityRegistry->getBackendForRequest($entity, $operation, $values)
      === CiviEntityCapabilityRegistryInterface::UNSUPPORTED) {
      $reason = $this->capabilityRegistry->getApi4RequestFallbackReason($entity, $operation, $values);
      $errors[$entity . '_validation_error'] = $this->error(
        $reason ?: sprintf('%s does not support %s.%s.', $this->modeLabel(), $entity, $operation),
        'unsupported',
      );
      return $errors;
    }
    try {
      // Check stable aliases for conflicting input before backend mapping.
      $this->fieldMapper->valuesToApi4($entity, $values);
    }
    catch (\InvalidArgumentException $exception) {
      $errors[$entity . '_validation_error'] = $this->error($exception->getMessage(), 'alias_conflict');
      return $errors;
    }

    $fields = $this->gateway->getFields($entity, $operation === 'create' ? 'create' : 'update');
    if ($operation === 'create') {
      $required = self::CREATE_REQUIRED[$entity] ?? [];
      foreach ($required as $name) {
        if (!$this->hasRequiredValue($entity, $name, $values)) {
          $errors[$name] = $this->error(':' . $name . ' field is required.', 'mandatory_missing');
        }
      }
      foreach ($fields as $name => $field) {
        if (!empty($field['api.required'])
          && !array_key_exists('api.default', $field)
          && !$this->hasRequiredValue($entity, (string) $name, $values)) {
          $errors[$name] = $this->error(':' . $name . ' field is required.', 'mandatory_missing');
        }
      }
    }

    foreach ($values as $name => $value) {
      if ($value === NULL || $value === '' || !isset($fields[$name])) {
        continue;
      }
      $field = $fields[$name];
      $maxlength = $field['maxlength'] ?? $field['html']['maxlength'] ?? NULL;
      if ($maxlength && is_scalar($value) && mb_strlen((string) $value) > (int) $maxlength) {
        $errors[$name] = $this->error(sprintf(':%s exceeds the maximum length of %d characters.', $name, $maxlength), 'max_length');
        continue;
      }
      if (!$this->validType($value, (int) ($field['type'] ?? 0))) {
        $errors[$name] = $this->error(':' . $name . ' has an invalid value type.', 'invalid_type');
        continue;
      }
      if (!empty($field['pseudoconstant'])) {
        $this->validateOptionValue($entity, $name, $value, $errors);
      }
    }

    $this->validateEntityRules($entity, $operation, $values, $errors);
    if ($errors) {
      return $errors;
    }

    try {
      foreach ($this->api4ValidationProbe->validate($entity, $operation, $values) as $error) {
        $paths = $error['fields'] ?: [$entity . '_validation_error'];
        foreach ($paths as $path) {
          $errors[$path] = $this->error($error['message'], $error['name']);
        }
      }
    }
    catch (\Throwable $throwable) {
      $handled = FALSE;
      if (method_exists($throwable, 'getErrorData')) {
        $data = $throwable->getErrorData();
        foreach ($data['fields'] ?? [] as $field) {
          $field = $this->fieldMapper->fromApi4($entity, $field);
          $errors[$field] = $this->error($throwable->getMessage(), $data['error_code'] ?? 'invalid');
          $handled = TRUE;
        }
      }
      if (!$handled) {
        $errors[$entity . '_validation_error'] = $this->error($throwable->getMessage(), (string) ($throwable->getCode() ?: 'invalid'));
      }
    }
    return $errors;
  }

  /**
   * Applies CE compatibility rules which API4 metadata cannot express.
   */
  private function validateEntityRules(string $entity, string $operation, array $values, array &$errors): void {
    if ($entity === 'contact') {
      $type = $values['contact_type'] ?? NULL;
      if ($type && !in_array($type, ['Individual', 'Organization', 'Household'], TRUE)) {
        $errors['contact_type'] = $this->error(':contact_type is invalid.', 'invalid_contact_type');
      }
      $nameField = match ($type) {
        'Organization' => 'organization_name',
        'Household' => 'household_name',
        default => NULL,
      };
      if ($operation === 'create' && $nameField && empty($values[$nameField])) {
        $errors[$nameField] = $this->error(':' . $nameField . ' field is required.', 'mandatory_missing');
      }
      if ($operation === 'create' && $type === 'Individual' && empty($values['first_name']) && empty($values['last_name']) && empty($values['display_name'])) {
        $errors['last_name'] = $this->error('At least a first name, last name, or display name is required.', 'mandatory_missing');
      }
      // Deliberately do not reproduce API3 validation's employer creation.
      if (!empty($values['current_employer']) && is_numeric($values['current_employer'])) {
        $organizations = $this->gateway->get('Contact', [
          'id' => (int) $values['current_employer'],
          'contact_type' => 'Organization',
          'options' => ['limit' => 1],
        ]);
        if (!$organizations) {
          $errors['current_employer'] = $this->error(':current_employer must reference an Organization.', 'invalid_employer');
        }
      }
    }
    elseif ($entity === 'activity') {
      if ($operation === 'create'
        && empty($values['activity_type_id'])
        && empty($values['activity_name'])
        && empty($values['activity_label'])) {
        $errors['activity_type_id'] = $this->error(':activity_type_id, :activity_name or :activity_label is required.', 'mandatory_missing');
      }
      if (isset($values['duration']) && (!is_numeric($values['duration']) || $values['duration'] < 0)) {
        $errors['duration'] = $this->error(':duration must be a non-negative number.', 'invalid_duration');
      }
      if (isset($values['duration_minutes']) && !is_numeric($values['duration_minutes'])) {
        $errors['duration_minutes'] = $this->error(':duration_minutes must be numeric.', 'invalid_duration');
      }
    }
    elseif ($entity === 'loc_block'
      && !array_filter(array_intersect_key($values, array_flip([
        'address', 'address_id', 'phone', 'phone_id', 'im', 'im_id', 'email', 'email_id',
      ])))) {
      $errors['loc_block_validation_error'] = $this->error(
        'At least one address, phone, IM, or email record is required.',
        'mandatory_missing',
      );
    }
    elseif ($entity === 'case' && $operation === 'update' && array_key_exists('creator_id', $values)) {
      $errors['creator_id'] = $this->error('You cannot update creator id.', 'immutable_field');
    }
    elseif ($entity === 'pledge_payment' && $operation === 'create'
      && empty($values['id']) && !empty($values['pledge_id'])
      && empty($values['option.create_new'])) {
      $payment = \CRM_Pledge_BAO_PledgePayment::getOldestPledgePayment($values['pledge_id']);
      if (!$payment) {
        $errors['pledge_id'] = $this->error('There are no unmatched payments on this pledge.', 'no_unmatched_payment');
      }
    }
  }

  /**
   * Tests a required value, including API3's stable compatibility aliases.
   */
  private function hasRequiredValue(string $entity, string $name, array $values): bool {
    $alternates = match ([$entity, $name]) {
      ['activity', 'activity_type_id'] => ['activity_name', 'activity_label'],
      ['case', 'case_type_id'] => ['case_type'],
      default => [],
    };
    foreach ([$name, ...$alternates] as $field) {
      if (array_key_exists($field, $values)
        && $values[$field] !== NULL
        && $values[$field] !== ''
        && $values[$field] !== []) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks a scalar value against its frozen structural field type.
   */
  private function validType(mixed $value, int $type): bool {
    if (is_array($value)) {
      foreach ($value as $item) {
        if (!$this->validType($item, $type)) {
          return FALSE;
        }
      }
      return TRUE;
    }
    return match ($type) {
      \CRM_Utils_Type::T_INT => \CRM_Utils_Rule::integer($value),
      \CRM_Utils_Type::T_BOOLEAN => is_bool($value) || in_array($value, [0, 1, '0', '1'], TRUE),
      \CRM_Utils_Type::T_FLOAT => is_numeric($value),
      \CRM_Utils_Type::T_MONEY => \CRM_Utils_Rule::money($value),
      \CRM_Utils_Type::T_EMAIL => \CRM_Utils_Rule::email($value),
      \CRM_Utils_Type::T_URL => \CRM_Utils_Rule::urlish($value),
      \CRM_Utils_Type::T_DATE,
      \CRM_Utils_Type::T_DATE + \CRM_Utils_Type::T_TIME,
      \CRM_Utils_Type::T_TIMESTAMP => is_numeric($value) || strtotime((string) $value) !== FALSE,
      default => is_scalar($value),
    };
  }

  /**
   * Checks values backed by a CiviCRM pseudoconstant option list.
   */
  private function validateOptionValue(string $entity, string $fieldName, mixed $value, array &$errors): void {
    try {
      $options = $this->gateway->getOptions($entity, $fieldName);
    }
    catch (\Throwable) {
      // The API4 validation probe remains authoritative when option metadata
      // is unavailable to the current user or provider.
      return;
    }
    if (!$options) {
      return;
    }
    $allowed = [];
    foreach ($options as $key => $label) {
      $allowed[] = (string) $key;
      if (is_scalar($label)) {
        $allowed[] = (string) $label;
      }
      elseif (is_array($label)) {
        foreach (['id', 'value', 'name', 'label'] as $property) {
          if (isset($label[$property]) && is_scalar($label[$property])) {
            $allowed[] = (string) $label[$property];
          }
        }
      }
    }
    foreach ((array) $value as $candidate) {
      // A boolean's options are 0 and 1, and (string) FALSE is ''.
      if (is_bool($candidate)) {
        $candidate = (int) $candidate;
      }
      if (is_scalar($candidate) && !in_array((string) $candidate, $allowed, TRUE)) {
        $errors[$fieldName] = $this->error(
          ':' . $fieldName . ' is not a valid option.',
          'invalid_option',
        );
        return;
      }
    }
  }

  /**
   * Builds the public CE validation error envelope.
   */
  private function error(string $message, string $code): array {
    return ['message' => $message, 'code' => $code];
  }

  /**
   * Names the configured mode for an operator-facing error message.
   *
   * Native mode reports unsupported operations without falling back to API3.
   */
  private function modeLabel(): string {
    return match ($this->capabilityRegistry->getMode()) {
      CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE => 'API4 native mode',
      CiviEntityCapabilityRegistryInterface::MODE_API3 => 'API3 compatibility mode',
      default => 'Automatic compatibility routing',
    };
  }

}
