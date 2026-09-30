<?php

namespace Drupal\civicrm_entity\Entity;

use Drupal\Core\Entity\EntityConstraintViolationListInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\civicrm_entity\Plugin\Field\ActivityEndDateFieldItemList;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\TypedData\Plugin\DataType\DateTimeIso8601;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItem;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * Entity class for CiviCRM entities.
 *
 * This entity class is not annotated. Plugin definitions are created during
 * the hook_entity_type_build() process. This allows for dynamic creation of
 * multiple entity types that use one single class, without creating redundant
 * class files and annotations.
 *
 * @see \Drupal\civicrm_entity\Hook\EntityHooks::entityTypeBuild()
 */
class CivicrmEntity extends ContentEntityBase {

  /**
   * {@inheritdoc}
   *
   * Several CiviCRM entity types have no natural label: the label key is `id`
   * (price sets, price field values, location blocks) or a column that is
   * often empty (a relationship's description, a line item's label). Core
   * renders an entity's label wherever it links to the entity, and
   * LinkGenerator escapes that title as a string, so a NULL label was a
   * TypeError on every Views page and every view display that linked to one
   * of those entities (upgrade-test finding F-UT9). An empty label falls back
   * to the type's label and the id.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The entity label.
   */
  public function label() {
    try {
      $label = parent::label();
    }
    catch (\Throwable) {
      // The label key names a field this backend mode does not derive.
      $label = NULL;
    }
    if ($label === NULL || $label === '') {
      return trim(sprintf('%s %s', $this->getEntityType()->getSingularLabel(), $this->id() ?? ''));
    }
    return $label;
  }

  /**
   * Flag to denote if the entity is currently going through Drupal CRUD hooks.
   *
   * We need to trigger the Drupal CRUD hooks when entities are edited in Civi,
   * but we need a way to ensure they aren't double triggered when already
   * going through the Drupal CRUD process.
   *
   * @var bool
   */
  /**
   * @codingStandardsIgnoreStart
   */
  public $drupal_crud = FALSE;
  // @codingStandardsIgnoreEnd

  /**
   * {@inheritdoc}
   */
  public function save(): int {
    // Set ::drupal_crud to indicate save is coming from Drupal.
    try {
      $this->drupal_crud = TRUE;
      $result = parent::save();
    }
    finally {
      $this->drupal_crud = FALSE;
    }

    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function delete() {
    // Set ::drupal_crud to indicate delete is coming from Drupal.
    try {
      $this->drupal_crud = TRUE;
      parent::delete();
    }
    finally {
      $this->drupal_crud = FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function preCreate(EntityStorageInterface $storage, array &$values) {
    // If the `bundle` property is missing during the create operation, Drupal
    // will error – even if our bundle is computed on other required fields.
    // This ensures the values array has the bundle property set.
    $entity_type = $storage->getEntityType();
    if ($entity_type->hasKey('bundle')) {
      $bundle_key = $entity_type->getKey('bundle');
      $bundle_property = $entity_type->get('civicrm_bundle_property');
      /** @var \Drupal\civicrm_entity\CiviCrmApiInterface $civicrm_api */
      $civicrm_api = \Drupal::service('civicrm_entity.api');
      $options = $civicrm_api->getOptions($entity_type->get('civicrm_entity'), $bundle_property);
      $transliteration = \Drupal::transliteration();

      if (isset($values[$bundle_key]) && $values[$bundle_key] !== $entity_type->id()) {
        if (!isset($values[$bundle_property])) {
          foreach ($options as $raw => $label) {
            if (SupportedEntities::optionToMachineName($label, $transliteration) === $values[$bundle_key]) {
              $values[$bundle_property] = $raw;
              break;
            }
          }
        }
        return;
      }

      if (isset($values[$bundle_key]) && $values[$bundle_key] === $entity_type->id()) {
        $raw_bundle_value = key($options);
      }
      else {
        $raw_bundle_value = $values[$bundle_property] ?? key($options);
      }

      $bundle_value = $options[$raw_bundle_value];
      $machine_name = SupportedEntities::optionToMachineName($bundle_value, $transliteration);
      $values[$bundle_key] = $machine_name;
      // Ensure the bundle property is set for CiviCRM.
      if (!isset($values[$bundle_property])) {
        $values[$bundle_property] = $raw_bundle_value;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = [];
    $civicrm_entity_info = SupportedEntities::getInfo()[$entity_type->id()];
    $civicrm_required_fields = !empty($civicrm_entity_info['required']) ? $civicrm_entity_info['required'] : [];
    $field_definition_provider = \Drupal::service('civicrm_entity.field_definition_provider');
    $civicrm_fields = \Drupal::service('civicrm_entity.api')->getFields($entity_type->get('civicrm_entity'), 'create');

    foreach ($civicrm_fields as $name => $civicrm_field) {
      // Apply any additional field data provided by the module.
      if (!empty($civicrm_entity_info['fields'][$name])) {
        $civicrm_field = $civicrm_entity_info['fields'][$name] + $civicrm_field;
      }

      $fields[$name] = $field_definition_provider->getBaseFieldDefinition($civicrm_field);
      $fields[$name]->setRequired(isset($civicrm_required_fields[$name]));

      if (str_starts_with($name, 'custom_')) {
        [, $custom_field_id] = explode('_', $name, 2);
        if (is_numeric($custom_field_id)) {
          if ($values = \Drupal::service('civicrm_entity.api')->getCustomFieldMetadata($name)) {
            $fields[$name]->setSetting('civicrm_entity_field_metadata', $values);
            // Read from the CustomField record rather than the field metadata.
            // API4 getFields spells the flag `required`, while the record
            // supplies `is_required` consistently in every mode.
            $fields[$name]->setRequired((bool) ($values['is_required'] ?? FALSE));
          }
        }
      }
    }

    // Provide a computed base field that takes the activity start time and
    // appends the duration to calculated and end time.
    if ($entity_type->id() === 'civicrm_activity') {
      $fields['activity_end_datetime'] = BaseFieldDefinition::create('datetime')
        ->setLabel(t('Activity End Date'))
        ->setSetting('datetime_type', DateTimeItem::DATETIME_TYPE_DATETIME)
        ->setComputed(TRUE)
        ->setDisplayOptions('view', [
          'type' => 'datetime_default',
          'weight' => 0,
        ])
        ->setDisplayConfigurable('form', FALSE)
        ->setClass(ActivityEndDateFieldItemList::class);
    }
    $module_handler = \Drupal::getContainer()->get('module_handler');
    if ($module_handler->moduleExists('path')) {
      $config = \Drupal::config('civicrm_entity.settings');
      $enabled_entity_types = $config->get('enabled_entity_types') ?: [];
      if (in_array($entity_type->id(), $enabled_entity_types)) {
        $fields['path'] = BaseFieldDefinition::create('path')
          ->setLabel(t('URL alias'))
          ->setDisplayOptions('form', ['type' => 'path', 'weight' => 30])
          ->setDisplayConfigurable('form', TRUE)
          ->setComputed(TRUE);
      }
    }
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function validate(): EntityConstraintViolationListInterface {
    $violations = parent::validate();

    $params = $this->civicrmApiNormalize();

    $validator = \Drupal::getContainer()->get('civicrm_entity.validator');
    $civicrm_entity_type = $this->getEntityType()->get('civicrm_entity');
    $operation = $this->isNew() ? 'create' : 'update';
    $civicrm_violations = $validator->validate($civicrm_entity_type, $operation, $params);
    if ($civicrm_violations) {
      foreach ($civicrm_violations as $civicrm_field => $civicrm_violation) {
        $definition = $this->getFieldDefinition($civicrm_field);
        // Use Drupal's translation system to safely format the message.
        $field_label = $definition ? $definition->getLabel() : $this->getEntityType()->getLabel();
        $message = $civicrm_violation['message'] ?? '';
        // Create a TranslatableMarkup object to safely handle the replacement.
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        $translated_message = new TranslatableMarkup($message, [
          ':' . $civicrm_field => $field_label,
        ]);
        $violation = new ConstraintViolation(
          $translated_message,
          $translated_message,
          [],
          '',
          $definition ? $civicrm_field : '',
          $definition ? ($params[$civicrm_field] ?? NULL) : $params
        );
        $violations->add($violation);
      }
    }

    return $violations;
  }

  /**
   * Normalize CiviCRM API data.
   */
  public function civicrmApiNormalize() {
    $params = [];
    /** @var \Drupal\Core\Field\FieldItemListInterface $items */
    foreach ($this->getFields() as $field_name => $items) {
      if ($field_name == 'path' && (!$this->hasLinkTemplate('canonical') || !$this->hasLinkTemplate('edit-form'))) {
        continue;
      }

      $storage_definition = $items->getFieldDefinition()->getFieldStorageDefinition();

      if (!$storage_definition->isBaseField()) {
        // Do not try to pass any FieldConfig (or else) to CiviCRM API.
        continue;
      }

      if ($storage_definition->getType() == 'metatag_computed') {
        continue;
      }

      $serializeType = $storage_definition->getSetting('civicrm_entity_serialize');
      $associativeSerialization = $serializeType
        && $storage_definition->getCardinality() === 1
        && in_array((int) $serializeType, [
          \CRM_Core_DAO::SERIALIZE_JSON,
          \CRM_Core_DAO::SERIALIZE_PHP,
          \CRM_Core_DAO::SERIALIZE_COMMA_KEY_VALUE,
        ], TRUE);
      if (!$associativeSerialization) {
        $items->filterEmptyItems();
      }
      if ($items->isEmpty() && !$associativeSerialization) {
        continue;
      }
      if ($items->isEmpty() && $items->getValue() === []) {
        // An empty serialized field is an intentional clear, unlike an empty
        // ordinary field which remains absent from the API request.
        $params[$field_name] = NULL;
        continue;
      }

      $main_property_name = $storage_definition->getMainPropertyName();
      $list = [];
      /** @var \Drupal\Core\Field\FieldItemInterface $item */
      foreach ($items as $delta => $item) {
        $main_property = $item->get($main_property_name);
        if ($main_property instanceof DateTimeIso8601 && !is_array($main_property->getValue())) {
          // CiviCRM wants the datetime in the timezone of the user, but Drupal
          // stores it in UTC.
          $value = (new \DateTime($main_property->getValue(), new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        }
        else {
          $value = $main_property->getValue();
        }
        $list[$delta] = $value;
      }

      // Remove the wrapping array if the field is single-valued.
      if ($storage_definition->getCardinality() === 1) {
        $list = reset($list);
      }
      if (is_string($list) && $serializeType) {
        try {
          // CRM_Utils_CommaKV turns an empty string into ['' => '']; CiviCRM
          // itself serializes an empty map as that string, so retain the
          // intended empty map rather than inventing a key on write.
          $list = $list === '' ? [] : \CRM_Core_DAO::unSerializeField($list, (int) $serializeType);
        }
        catch (\Throwable) {
          // Keep CiviCRM's scalar if an extension defines an unknown format.
        }
      }
      if ($associativeSerialization || ($list !== NULL && $list !== '' && $list !== [])) {
        $params[$field_name] = $list;
      }
    }

    return $params;
  }

  /**
   * Get raw value.
   */
  public function getRawValue($field) {
    return $this->values[$field] ?? '';
  }

}
