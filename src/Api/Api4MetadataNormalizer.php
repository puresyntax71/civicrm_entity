<?php

namespace Drupal\civicrm_entity\Api;

use Civi\Api4\Utils\CoreUtil;
use Civi\Core\Container;

/**
 * Converts API4 getFields metadata to the legacy CE metadata contract.
 *
 * "Legacy" here means the metadata *shape* CE's field-definition provider
 * reads -- CRM_Utils_Type codes and the keys around them -- not API3 field
 * names. In `api4_native` this still runs: the shape is what
 * FieldDefinitionProvider consumes, and only the names differ.
 *
 * @see docs/api4-native-mode.md
 */
class Api4MetadataNormalizer {

  /**
   * API4 field types which correspond to a stored column.
   *
   * `Field` is a DAO column and `Custom` is a site-defined custom field, both
   * of which CiviCRM Entity exposes as base fields. `Filter` is a search-only
   * pseudo-field with nothing behind it and must never become one. `Extra` is
   * a field API4 implements through a bridge rather than a column; it is
   * rejected here and admitted separately in `api4_native` by
   * admitsAsExtraField().
   *
   * `Custom` was previously rejected along with the pseudo-fields, which meant
   * the removed strict backend silently dropped every custom field on the site.
   *
   * @see \Civi\Api4\Service\Spec\CustomFieldSpec
   * @see docs/remove-manifest-auto-api3-fields.md
   */
  private const array STORED_FIELD_TYPES = ['Field', 'Custom'];

  public function __construct(
    protected CiviEntityFieldMapper $fieldMapper,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
  ) {
  }

  /**
   * Normalizes one API4 field specification to the public CE contract.
   */
  public function normalize(string $entity, array $field): ?array {
    if (!$this->isNativeStoredField($field)) {
      return NULL;
    }
    if (($field['type'] ?? 'Field') === 'Extra' && !$this->capabilityRegistry->isApi4Native()) {
      return NULL;
    }
    $api4Name = $field['name'];
    $name = $this->fieldMapper->recordFromApi4($entity, [$api4Name => NULL]);
    $name = array_key_first($name);
    $dataType = $field['data_type'] ?? 'String';
    // A bridge-backed foreign key arrives as a list: Case's client
    // (`contact_id`, through CaseContact) is `type: Extra`, `fk_entity:
    // Contact`, `data_type: Array`. A foreign key is an integer ID whatever the
    // spelling, and a list of them is a multi-valued one, which is what
    // `serialize` means to FieldDefinitionProvider. Reading `Array` as a string
    // made the Case client a plain text base field in api4_native.
    $listOfKeys = !empty($field['fk_entity']) && (!isset($field['data_type']) || strtolower($dataType) === 'array');
    if ($listOfKeys) {
      $dataType = 'Integer';
    }
    $normalized = $field;
    $normalized['api4_type'] = $field['type'] ?? 'Field';
    $normalized['name'] = $name;
    $normalized['type'] = $this->legacyType($dataType);
    $normalized['data_type'] = $dataType;
    $normalized['title'] = $field['title'] ?? $field['label'] ?? ucwords(str_replace('_', ' ', $name));
    $normalized['description'] = $field['description'] ?? '';
    $normalized['html_type'] = $field['input_type'] ?? NULL;
    $normalized['html'] = ['type' => $field['input_type'] ?? NULL] + ($field['input_attrs'] ?? []);
    if (!empty($field['required'])) {
      $normalized['api.required'] = 1;
    }
    if (!empty($field['options'])) {
      $normalized['pseudoconstant'] = TRUE;
    }
    if (array_key_exists('default_value', $field) && $field['default_value'] !== NULL) {
      $normalized['api.default'] = $field['default_value'];
    }
    if (isset($field['input_attrs']['maxlength'])) {
      $normalized['maxlength'] = $field['input_attrs']['maxlength'];
    }
    // API3 reports a core text area's row count at the top level. API4 reports
    // it among the input attributes, with a custom field's `note_rows`.
    if (isset($field['input_attrs']['rows'])) {
      $normalized['rows'] = (int) $field['input_attrs']['rows'];
    }
    if (!empty($field['fk_entity'])) {
      $normalized['FKApiName'] = $field['fk_entity'];
      // CoreUtil needs a booted CiviCRM; without a DSN it ends the process
      // rather than throwing, which no catch block contains. Every production
      // caller boots CiviCRM first; a unit test does not.
      if (Container::isContainerBooted()) {
        try {
          $dao = CoreUtil::getInfoItem($field['fk_entity'], 'dao');
          if ($dao) {
            $normalized['FKClassName'] = $dao;
          }
        }
        catch (\Throwable) {
        }
      }
    }
    if ($listOfKeys && strtolower((string) ($field['data_type'] ?? '')) === 'array' && empty($field['serialize'])) {
      // Not a serialized column, but the closest structural truth: a list of
      // IDs, multi-valued, which the field definition provider turns into an
      // unlimited-cardinality reference.
      $normalized['serialize'] = \CRM_Core_DAO::SERIALIZE_SEPARATOR_BOOKEND;
    }
    if (!empty($field['serialize'])) {
      // The numeric CRM_Core_DAO::SERIALIZE_* type, not TRUE. Every consumer
      // reads this for truthiness, so passing the type through costs nothing
      // and tells them which shape the column holds: FieldDefinitionProvider
      // needs to know a list-like serialization from an associative one before
      // it can make the field multi-valued.
      //
      // @see docs/outstanding-punch-list.md B9
      $normalized['serialize'] = (int) $field['serialize'];
    }
    return $normalized;
  }

  /**
   * Whether API4 reports a field `api4_native` would expose as a base field.
   *
   * Public because the configuration rewriter asks the same question from
   * outside the mode: it normally runs while the site is still in a
   * compatibility mode, working out what will exist after the switch.
   *
   * Beyond stored columns and custom fields this admits a writable `Extra`.
   *
   * `Extra` means API4 implements the field through something other than a
   * column on the entity's own table -- Activity's source, target and assignee
   * contacts go through the ActivityContact bridge, Case's client through
   * CaseContact. They are still first-class API4 fields: writable, with a
   * declared foreign key, and accepted on create and update.
   *
   * The compatibility modes derive their schema from API3 metadata, so
   * rejecting these API4-only specs does not remove their Drupal fields.
   * Native mode derives its schema directly from API4; blanket rejection
   * there removed Activity's contact fields outright.
   *
   * A read-only `Extra` stays rejected: a base field that cannot be written is
   * a display artefact rather than schema.
   *
   * @see docs/api4-native-mode.md
   */
  public function isNativeStoredField(array $field): bool {
    $type = $field['type'] ?? 'Field';
    if (in_array($type, self::STORED_FIELD_TYPES, TRUE)) {
      return TRUE;
    }
    return $type === 'Extra' && empty($field['readonly']);
  }

  /**
   * Maps an API4 data type to the corresponding API3 structural type.
   */
  private function legacyType(string $dataType): int {
    return match (strtolower($dataType)) {
      'integer', 'int', 'entityreference', 'contactreference' => \CRM_Utils_Type::T_INT,
      'boolean', 'bool' => \CRM_Utils_Type::T_BOOLEAN,
      'money' => \CRM_Utils_Type::T_MONEY,
      'float', 'decimal', 'number' => \CRM_Utils_Type::T_FLOAT,
      'text', 'memo' => \CRM_Utils_Type::T_TEXT,
      'longtext', 'blob' => \CRM_Utils_Type::T_LONGTEXT,
      'email' => \CRM_Utils_Type::T_EMAIL,
      'url', 'uri' => \CRM_Utils_Type::T_URL,
      'date' => \CRM_Utils_Type::T_DATE,
      'datetime' => \CRM_Utils_Type::T_DATE + \CRM_Utils_Type::T_TIME,
      'timestamp' => \CRM_Utils_Type::T_TIMESTAMP,
      default => \CRM_Utils_Type::T_STRING,
    };
  }

}
