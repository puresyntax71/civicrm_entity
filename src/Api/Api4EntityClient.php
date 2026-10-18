<?php

namespace Drupal\civicrm_entity\Api;

use Civi\Api4\CaseContact;
use Civi\Api4\CustomValue;
use Civi\Api4\OptionValue;
use Civi\Api4\Generic\AbstractQueryAction;
use Civi\Api4\Utils\CoreUtil;
use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection;
use Drupal\civicrm_entity\Api\Write\Api4WriteRequest;
use Drupal\civicrm_entity\Api\Write\GroupContactWriteAdapter;

/**
 * Executes normalized CiviCRM API4 operations.
 */
class Api4EntityClient implements CiviEntityClientInterface, Api4ActionFactoryInterface {

  /**
   * API3's implicit row limit for an unbounded get.
   *
   * API4 applies no default limit. Reproducing API3's bound keeps an unranged
   * entity query from becoming a full table scan when the backend changes.
   *
   * @see _civicrm_api3_get_options_from_params()
   */
  private const int DEFAULT_ROW_LIMIT = 25;

  public function __construct(
    protected Civicrm $civicrm,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected CiviEntityFieldMapper $fieldMapper,
    protected Api4MetadataNormalizer $metadataNormalizer,
    protected Api4WriteAdapterCollection $writeAdapters,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function get(string $entity, array $params = []): array {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $action = $this->createAction($definition['api4'], 'get');
    $this->configureQuery($action, $definition['api3'], $params);
    $result = $action->execute();
    $records = [];
    foreach ($result as $record) {
      $records[] = $this->fieldMapper->recordFromApi4($definition['api3'], (array) $record);
    }
    if ($definition['api3'] === 'case' && $records) {
      $this->attachCaseClients($records);
    }
    if (!empty($params['sequential'])) {
      return $records;
    }
    $keyed = [];
    foreach ($records as $delta => $record) {
      $keyed[$record['id'] ?? $delta] = $record;
    }
    return $keyed;
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $entity, array $params): array {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $api3 = $definition['api3'];
    $skipUndelete = !empty($params['skip_undelete']);
    $moveToTrash = !empty($params['move_to_trash']);
    $groupContactMethod = $params['method'] ?? NULL;
    $groupContactTracking = $params['tracking'] ?? NULL;
    unset(
      $params['check_permissions'],
      $params['debug'],
      $params['method'],
      $params['move_to_trash'],
      $params['options'],
      $params['return'],
      $params['sequential'],
      $params['skip_undelete'],
      $params['tracking'],
      $params['version'],
    );
    if ($api3 === 'contribution' && empty($params['id']) && !empty($params['contribution_id'])) {
      $params['id'] = $params['contribution_id'];
      unset($params['contribution_id']);
    }

    // API3 GroupContact.delete means unsubscribe (status=Removed), not a
    // physical bridge-row deletion. Core API4 expresses that as update.
    $actionOperation = $api3 === 'group_contact' ? 'update' : 'delete';
    $action = $this->createAction($definition['api4'], $actionOperation);
    if ($api3 === 'group_contact') {
      $action->setValues(['status' => 'Removed']);
      GroupContactWriteAdapter::applyHistoryControls($action, $groupContactMethod, $groupContactTracking);
    }
    elseif ($api3 === 'contact') {
      $action->setUseTrash(!$skipUndelete);
    }
    elseif ($api3 === 'case') {
      $action->setUseTrash($moveToTrash);
    }
    $this->addConditions($action, $api3, $params);
    $result = $action->execute();
    $records = [];
    foreach ($result as $record) {
      $record = $this->fieldMapper->recordFromApi4($definition['api3'], (array) $record);
      $records[$record['id'] ?? count($records)] = $record;
    }
    return $records;
  }

  /**
   * {@inheritdoc}
   */
  public function save(string $entity, array $params, string $operation): array {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $transaction = in_array($definition['api3'], ['case', 'contact', 'pledge_payment'], TRUE)
      ? new \CRM_Core_Transaction()
      : NULL;
    try {
      $action = $this->prepareSaveAction($entity, $params, $operation);
      $result = $action->execute();
      if ($definition['api3'] === 'pledge_payment') {
        $saved = $result->first() ?: [];
        $pledgeId = $saved['pledge_id'] ?? $params['pledge_id'] ?? NULL;
        if (!$pledgeId && !empty($saved['id'])) {
          $pledgeId = \CRM_Core_DAO::getFieldValue('CRM_Pledge_DAO_PledgePayment', $saved['id'], 'pledge_id');
        }
        if ($pledgeId) {
          \CRM_Pledge_BAO_PledgePayment::updatePledgePaymentStatus((int) $pledgeId);
        }
      }
      $transaction?->commit();
    }
    catch (\Throwable $throwable) {
      $transaction?->rollback()->commit();
      throw $throwable;
    }
    $record = $result->first() ?: [];
    unset($record['check_permissions'], $record['custom']);
    $record = $this->fieldMapper->recordFromApi4($definition['api3'], (array) $record);
    $id = $record['id'] ?? $params['id'] ?? NULL;
    return [
      'is_error' => 0,
      'version' => 4,
      'count' => $record ? 1 : 0,
      'id' => $id,
      'values' => $id !== NULL ? [$id => $record] : [$record],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getFields(string $entity, string $action = 'create'): array {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    if (!$definition['api4']) {
      throw new \BadMethodCallException(sprintf('%s has no API4 entity.', $entity));
    }
    // Base-field discovery runs during container/cache rebuilds where there is
    // no meaningful CiviCRM user. Runtime record operations remain permission
    // checked; schema metadata must be deterministic for every request user.
    $request = $this->createAction($definition['api4'], 'getFields', FALSE);
    $request->setAction($action ?: 'get');
    $fields = [];
    // A record's fields carry bare names (`award`, not `Awards.award`). The
    // mapper renames them for this entity alone; registered here they would
    // rename a same-named field on every other entity.
    $customRecord = !empty($definition['custom_record']);
    foreach ($request->execute() as $field) {
      $field = (array) $field;
      if (!empty($field['custom_field_id']) && !$customRecord) {
        $this->fieldMapper->registerCustomField((int) $field['custom_field_id'], $field['name']);
      }
      $normalized = $this->metadataNormalizer->normalize($definition['api3'], $field);
      if ($normalized && $customRecord) {
        // Read and written in API4's shape in every mode, so defined as
        // `api4_native` defines a field.
        $normalized['custom_record'] = $definition['custom_record'];
      }
      if ($normalized) {
        $fields[$normalized['name']] = $normalized;
      }
    }
    if ($customRecord) {
      return $fields;
    }
    return $fields + $this->getMultiRecordFields($definition['api3'], $action ?: 'get');
  }

  /**
   * Describes an entity's multi-record custom fields as API4 would its own.
   *
   * API4 leaves a multi-record group off the entity it extends: the group is
   * an entity of its own, Custom_<Group>, and Contact's getFields never
   * mentions CeSampleMulti. Each field is read from Custom_<Group> and
   * presented the way API4 presents a single-record field on the entity --
   * `Group.field`, type `Custom` -- so the normalizer names it `custom_N`.
   * `is_multiple` matches the flag API3 getfields puts on the same field.
   *
   * The values are not a column of the entity. The field definition makes
   * them read-only and the storage reads them from the records.
   *
   * @return array<string, array>
   *   Normalized field metadata keyed by `custom_N`.
   *
   * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::applyMultiRecordContract()
   * @see docs/multi-record-custom-groups.md
   */
  private function getMultiRecordFields(string $api3, string $action): array {
    $fields = [];
    foreach (array_keys($this->fieldMapper->getMultiRecordCustomGroups($api3)) as $groupName) {
      $request = CustomValue::getFields($groupName, FALSE)->setAction($action);
      foreach ($request->execute() as $field) {
        $field = (array) $field;
        if (empty($field['custom_field_id'])) {
          continue;
        }
        $field['name'] = $groupName . '.' . $field['name'];
        $field['type'] = 'Custom';
        $this->fieldMapper->registerCustomField((int) $field['custom_field_id'], $field['name']);
        $normalized = $this->metadataNormalizer->normalize($api3, $field);
        if ($normalized) {
          $normalized['is_multiple'] = TRUE;
          $fields[$normalized['name']] = $normalized;
        }
      }
    }
    return $fields;
  }

  /**
   * Lists the field names `api4_native` would expose, whatever the mode.
   *
   * The configured mode decides what getFields() answers: in a compatibility
   * mode it renames API4's fields to their CE spellings and drops `Extra`. The
   * configuration rewriter needs the other answer -- what will exist after a
   * switch to `api4_native` -- while the site is still in a compatibility
   * mode, so this reads the raw specification and applies only the native
   * admission rule.
   *
   * Custom fields come back as `custom_N`, which is their name in every mode.
   * That includes the fields of multi-record groups, which API4 describes on
   * Custom_<Group> rather than on the entity.
   *
   * @return string[]
   *   API4 field names, in API4's own spelling.
   *
   * @see docs/api4-native-mode.md
   */
  public function getNativeFieldNames(string $entity, string $action = 'create'): array {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    if (!$definition['api4']) {
      return [];
    }
    $request = $this->createAction($definition['api4'], 'getFields', FALSE);
    $request->setAction($action ?: 'get');
    $names = [];
    foreach ($request->execute() as $field) {
      $field = (array) $field;
      if (!$this->metadataNormalizer->isNativeStoredField($field)) {
        continue;
      }
      $names[] = !empty($field['custom_field_id'])
        ? 'custom_' . $field['custom_field_id']
        : $field['name'];
    }
    return [...$names, ...array_keys($this->fieldMapper->getMultiRecordCustomFieldNames($definition['api3']))];
  }

  /**
   * {@inheritdoc}
   */
  public function getOptions(string $entity, string $fieldName): array {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $api4Field = $this->fieldMapper->toApi4($definition['api3'], $fieldName);
    // A writable `Extra` field (Case's medium_id) is described for `create`
    // and not for `get`; ask the action that knows the field.
    $field = NULL;
    foreach (['get', 'create'] as $action) {
      $request = $this->createAction($definition['api4'], 'getFields', FALSE);
      $request
        ->setAction($action)
        ->setLoadOptions(TRUE)
        ->addWhere('name', '=', $api4Field)
        ->setLimit(1);
      $field = $request->execute()->first();
      if ($field !== NULL) {
        break;
      }
    }
    // A multi-record custom field is described on its own group's entity.
    $groupName = $field === NULL
      ? $this->fieldMapper->getMultiRecordCustomFieldNames($definition['api3'])[$fieldName] ?? NULL
      : NULL;
    if ($groupName !== NULL) {
      $field = CustomValue::getFields($groupName, FALSE)
        ->setLoadOptions(TRUE)
        ->addWhere('name', '=', substr($api4Field, strlen($groupName) + 1))
        ->setLimit(1)
        ->execute()
        ->first();
    }
    if (is_array($field['options'] ?? NULL)) {
      return $field['options'];
    }
    return !empty($field['custom_field_id']) ? $this->optionGroupOptions((int) $field['custom_field_id']) : [];
  }

  /**
   * The active values of a custom field's option group, in their order.
   *
   * API4 describes an Autocomplete-Select custom field with an option group
   * as a reference to OptionValue and loads no options for it, where API3
   * offers the group's active values (punch list J33).
   *
   * @return array<string, string>
   *   Labels keyed by value; empty for a field without an option group.
   */
  private function optionGroupOptions(int $fieldId): array {
    $groupId = \CRM_Core_BAO_CustomField::getField($fieldId)['option_group_id'] ?? NULL;
    if (!$groupId) {
      return [];
    }
    return OptionValue::get(FALSE)
      ->addSelect('value', 'label')
      ->addWhere('option_group_id', '=', $groupId)
      ->addWhere('is_active', '=', TRUE)
      ->addOrderBy('weight')
      ->execute()
      ->column('label', 'value');
  }

  /**
   * {@inheritdoc}
   */
  public function getCount(string $entity, array $params = []): int {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $action = $this->createAction($definition['api4'], 'get');
    unset($params['return'], $params['sequential']);
    $this->configureQuery($action, $definition['api3'], $params, FALSE, NULL);
    $result = $action->selectRowCount()->execute();
    return $result->countMatched();
  }

  /**
   * {@inheritdoc}
   */
  public function getSingle(string $entity, array $params = []): array {
    $params['sequential'] = TRUE;
    $params['options']['limit'] = 2;
    $records = $this->get($entity, $params);
    return count($records) === 1 ? reset($records) : [];
  }

  /**
   * {@inheritdoc}
   */
  public function getValue(string $entity, array $params = []): mixed {
    $this->initialize();
    if (strtolower($entity) === 'setting') {
      return isset($params['name']) ? \Civi::settings()->get($params['name']) : NULL;
    }
    $return = $params['return'] ?? $params['field'] ?? NULL;
    if (is_array($return)) {
      $return = reset($return);
    }
    if (!$return) {
      return NULL;
    }
    $params['return'] = [$return];
    $record = $this->getSingle($entity, $params);
    return $record[$return] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function initialize(): void {
    $this->civicrm->initialize();
  }

  /**
   * Reads a legacy CustomValue request through API4.
   *
   * API3's CustomValue pseudo-entity addresses one field of one record. API4
   * has two answers for that, depending on the group. A multi-record group is
   * an entity of its own, Custom_<Group>, read here through CustomValue::get.
   * A single-record group is not: its fields hang off the entity the group
   * extends as Group.Field, so that entity is read instead. Both are presented
   * in API3's shape, the field ID as the key and the value(s) under numeric
   * offsets beside it: offset 0 for a single-record group, each record's id
   * for a multi-record one.
   *
   * Returns NULL when the request is not a shape this can serve -- several
   * fields, no entity_id, or a group extending something API4 does not
   * expose -- so the gateway can select API3 in auto mode, or report the
   * request unsupported in the API4-only modes, before any record query runs.
   *
   * Single-record groups were refused here until 2026-09-02; see
   * docs/fable-51-review.md F14.
   */
  public function getCustomValues(array $params): ?array {
    $return = $params['return'] ?? [];
    $return = is_array($return) ? $return : preg_split('/\s*,\s*/', (string) $return);
    $customFields = array_values(array_filter($return, static fn(string $field): bool => (bool) preg_match('/^custom_\d+$/', $field)));
    if (count($customFields) !== 1 || empty($params['entity_id'])) {
      return NULL;
    }
    $metadata = $this->fieldMapper->getCustomFieldMetadata($customFields[0]);
    $groupName = $metadata['custom_group_id.name'] ?? NULL;
    if (!$metadata || !$groupName) {
      return NULL;
    }

    $this->initialize();
    $fieldName = $metadata['name'];
    $fieldId = (int) $metadata['id'];
    if (empty($metadata['is_multiple'])) {
      $class = $this->extendedEntityClass($metadata);
      if (!$class) {
        return NULL;
      }
      $api4Field = $groupName . '.' . $fieldName;
      $record = $class::get($this->checkPermissions())
        ->addSelect($api4Field)
        ->addWhere('id', '=', (int) $params['entity_id'])
        ->execute()
        ->first();
      $value = $record[$api4Field] ?? NULL;
      if ($value === NULL || $value === '' || $value === []) {
        // API3 answers "No values found" with an empty result.
        return [];
      }
      $legacy = [
        'id' => $fieldId,
        'entity_id' => (int) $params['entity_id'],
        'latest' => $value,
        0 => $value,
      ];
      return !empty($params['sequential']) ? [$legacy] : [$fieldId => $legacy];
    }

    $action = CustomValue::get($groupName, $this->checkPermissions())
      ->setSelect(['id', 'entity_id', $fieldName])
      ->addWhere('entity_id', '=', $params['entity_id'])
      ->addOrderBy('id');
    $options = $params['options'] ?? [];
    if (isset($options['limit'])) {
      $action->setLimit((int) $options['limit']);
    }
    if (isset($options['offset'])) {
      $action->setOffset((int) $options['offset']);
    }
    // API3's shape: each value keyed by its record's id, `latest` holding the
    // last record's. CustomEntityField::getDelta() finds a Views row's record
    // by that key. Numbering the values from 0 instead matched the wrong
    // record, or none.
    $legacy = ['entity_id' => (int) $params['entity_id']];
    $entityTable = (string) ($params['entity_table'] ?? '');
    if ($entityTable !== '') {
      $legacy['entity_table'] = str_contains($entityTable, 'civicrm_') ? ucfirst(substr($entityTable, 8)) : $entityTable;
    }
    $values = [];
    foreach ($action->execute() as $record) {
      if (array_key_exists($fieldName, $record)) {
        $values[(int) $record['id']] = $record[$fieldName];
      }
    }
    if (!$values) {
      return [];
    }
    $legacy += [
      'latest' => end($values),
      'id' => $fieldId,
    ];
    $legacy += $values;
    return !empty($params['sequential']) ? [$legacy] : [$fieldId => $legacy];
  }

  /**
   * Writes one custom value through API4, or NULL if it cannot.
   *
   * The mirror of getCustomValues(). Reads reached API4 because the gateway
   * calls that adapter ahead of routing; writes went through the registry
   * instead, and `custom_value` has no API4 entity of its own, so
   * the removed strict backend and `api4_native` refused a create they could
   * serve -- a multi-record group can be read but not written in modes whose
   * whole point is to use API4.
   *
   * Supported for the same shape reads support: exactly one `custom_N` field
   * and an entity_id. A multi-record group's value is a row of its
   * Custom_<Group> entity, addressed by its own `id` on update. A single-record
   * group has no row of its own: writing the field is an update of the entity
   * the group extends, and any `id` is ignored, which is how API3 addressed it
   * too. Single-record groups were refused here until 2026-09-02.
   *
   * Recorded as B11 in docs/outstanding-punch-list.md and F14 in
   * docs/fable-51-review.md.
   *
   * @return array|null
   *   The written record keyed by ID, or NULL if the shape is unsupported.
   */
  public function saveCustomValues(array $params, string $operation): ?array {
    $customFields = [];
    foreach (array_keys($params) as $key) {
      if (preg_match('/^custom_\d+$/', (string) $key)) {
        $customFields[] = (string) $key;
      }
    }
    if (count($customFields) !== 1 || empty($params['entity_id'])) {
      return NULL;
    }
    $metadata = $this->fieldMapper->getCustomFieldMetadata($customFields[0]);
    $groupName = $metadata['custom_group_id.name'] ?? NULL;
    if (!$metadata || !$groupName) {
      return NULL;
    }

    $this->initialize();
    if (empty($metadata['is_multiple'])) {
      $class = $this->extendedEntityClass($metadata);
      if (!$class) {
        return NULL;
      }
      $entityId = (int) $params['entity_id'];
      $api4Field = $groupName . '.' . $metadata['name'];
      $saved = $class::update($this->checkPermissions())
        ->addWhere('id', '=', $entityId)
        ->addValue($api4Field, $params[$customFields[0]])
        ->execute()
        ->first();
      $saved = (array) ($saved ?: []);
      return [
        $entityId => [
          'id' => $entityId,
          'entity_id' => $entityId,
          $customFields[0] => array_key_exists($api4Field, $saved) ? $saved[$api4Field] : $params[$customFields[0]],
        ],
      ];
    }

    $values = [
      'entity_id' => (int) $params['entity_id'],
      $metadata['name'] => $params[$customFields[0]],
    ];
    // API3 addresses an existing row of a multi-record group by its own id.
    $rowId = $params['id'] ?? NULL;
    if ($operation === 'update' && $rowId) {
      unset($values['entity_id']);
      $action = CustomValue::update($groupName, $this->checkPermissions())
        ->addWhere('id', '=', (int) $rowId)
        ->setValues($values);
    }
    else {
      $action = CustomValue::create($groupName, $this->checkPermissions())
        ->setValues($values);
    }

    $records = [];
    foreach ($action->execute() as $record) {
      $record = (array) $record;
      // Present the value under the stable custom_N spelling, as reads do.
      if (array_key_exists($metadata['name'], $record)) {
        $record[$customFields[0]] = $record[$metadata['name']];
      }
      $records[$record['id'] ?? count($records)] = $record;
    }
    return $records;
  }

  /**
   * The API4 class of the entity a custom group extends, if API4 exposes it.
   *
   * CustomGroup.extends names an entity, except for the three contact types,
   * which CiviCRM's own helper folds back to Contact. A group extending
   * something API4 has no class for -- or one whose class cannot read and
   * update -- yields NULL, and the caller falls back as it always did.
   */
  private function extendedEntityClass(array $metadata): ?string {
    $extends = (string) ($metadata['extends'] ?? '');
    if ($extends === '') {
      return NULL;
    }
    try {
      $class = CoreUtil::getApiClass(\CRM_Core_BAO_CustomGroup::getEntityFromExtends($extends));
    }
    catch (\Throwable) {
      return NULL;
    }
    return $class && method_exists($class, 'get') && method_exists($class, 'update') ? $class : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function createAction(string $entity, string $operation, ?bool $checkPermissions = NULL): object {
    // Every multi-record group is served by one class, CustomValue, whose
    // actions take the group's name before the permission flag. Called like
    // any other entity's, the flag became the group name.
    if ($group = $this->capabilityRegistry->getCustomRecordGroup($entity)) {
      if (!method_exists(CustomValue::class, $operation)) {
        throw new \BadMethodCallException(sprintf('API4 %s.%s is unavailable.', $entity, $operation));
      }
      return CustomValue::$operation($group['name'], $checkPermissions ?? $this->checkPermissions());
    }
    $class = CoreUtil::getApiClass($entity);
    if (!$class || !method_exists($class, $operation)) {
      throw new \BadMethodCallException(sprintf('API4 %s.%s is unavailable.', $entity, $operation));
    }
    return $class::$operation($checkPermissions ?? $this->checkPermissions());
  }

  /**
   * Adds each Case's clients as `contact_id`, read from CaseContact.
   *
   * API4 declares `contact_id` on Case as a writable `Extra` field but does not
   * admit it in a select, and leaves it out of the `get` field specification
   * altogether: Case.get with `contact_id` selected returns the row without
   * it, and a return list built from the read specification never asks. A Case
   * has no client column; the clients are CaseContact rows. API3 joined them in
   * as `contact_id`, so every mode but `api3` loaded a case with no client
   * until this was added. It runs on every Case read, whatever the return
   * list, because a Case without its clients is not a Case this module has
   * ever returned; it costs one indexed query per read. The value is a plain
   * list of contact IDs. API3's is keyed from 1, which left the Drupal
   * field's first delta empty; Api3EntityClient re-keys it to match.
   *
   * Recorded as F22 in docs/fable-51-review.md.
   */
  private function attachCaseClients(array &$records): void {
    $ids = array_values(array_filter(array_map(static fn(array $r): ?int => isset($r['id']) ? (int) $r['id'] : NULL, $records)));
    $clients = array_fill_keys($ids, []);
    if ($ids) {
      $rows = CaseContact::get($this->checkPermissions())
        ->addSelect('case_id', 'contact_id')
        ->addWhere('case_id', 'IN', $ids)
        ->addOrderBy('id')
        ->execute();
      foreach ($rows as $row) {
        $clients[(int) $row['case_id']][] = (int) $row['contact_id'];
      }
    }
    foreach ($records as $delta => $record) {
      if (isset($record['id'])) {
        $records[$delta]['contact_id'] = $clients[(int) $record['id']] ?? [];
      }
    }
  }

  /**
   * Whether CiviCRM permission checking is enforced.
   *
   * API4 enables it by default while API3 disables it, so honouring the API4
   * default would silently break anonymous reads, cron and any user without a
   * linked CiviCRM contact the moment an operation moved backends.
   */
  private function checkPermissions(): bool {
    return $this->capabilityRegistry->checkPermissions();
  }

  /**
   * Creates a permission-checked API4 write with CE compatibility applied.
   *
   * The compatibility behaviour lives in the write adapters under Api\Write,
   * one per entity, looked up by API3 entity name; an entity without one is
   * written as API4 receives it. In validation mode all compatibility lookups
   * remain read-only. In particular, a missing named employer is not created.
   */
  public function prepareSaveAction(string $entity, array $params, string $operation, bool $validationOnly = FALSE): object {
    $this->initialize();
    $definition = $this->capabilityRegistry->getDefinition($entity);
    unset(
      $params['check_permissions'],
      $params['debug'],
      $params['options'],
      $params['sequential'],
      $params['version'],
    );

    $request = new Api4WriteRequest($this, $definition['api3'], (string) $definition['api4'], $params, $operation, $validationOnly);
    $adapter = $this->writeAdapters->get($definition['api3']);
    $adapter?->prepareParams($request);
    $request->params = $this->clearCountryLists($request->params);
    $request->values = $this->fieldMapper->valuesToApi4($definition['api3'], $request->params);
    $adapter?->prepareValues($request);

    $action = $this->createAction($definition['api4'], $request->operation);
    if ($request->operation === 'update') {
      $id = $request->values['id'] ?? NULL;
      if (!$id) {
        throw new \InvalidArgumentException(sprintf('An id is required to update %s.', $definition['api4']));
      }
      unset($request->values['id']);
      $action->addWhere('id', '=', $id);
    }
    $adapter?->configureAction($action, $request);
    $action->setValues($request->values);
    return $action;
  }

  /**
   * Gives a cleared multi-value Country or StateProvince field an empty list.
   *
   * CiviCRM turns an empty Country or StateProvince custom value into 0
   * (CRM-3415), so a clear sent as '' stores the list `\x010\x01`, which
   * reads back as country 0. A list of one empty item is stored as
   * `\x01\x01`, a list with no items.
   *
   * @see \CRM_Core_BAO_CustomField::formatCustomField()
   * @see \Drupal\civicrm_entity\Entity\CivicrmEntity::civicrmApiNormalize()
   */
  private function clearCountryLists(array $params): array {
    foreach ($params as $field => $value) {
      if ($value === '' && CiviEntityFieldMapper::isMultiValuePlaceField((string) $field)) {
        $params[$field] = [''];
      }
    }
    return $params;
  }

  /**
   * Applies API3 query parameters to an API4 query action.
   */
  private function configureQuery(object $action, string $entity, array $params, bool $includeSelect = TRUE, ?int $defaultLimit = self::DEFAULT_ROW_LIMIT): void {
    $options = $params['options'] ?? [];
    unset($params['options'], $params['sequential']);
    if ($includeSelect && isset($params['return'])) {
      $return = is_array($params['return']) ? $params['return'] : preg_split('/\s*,\s*/', (string) $params['return']);
      // A multi-record field has no single value on the entity. API4 drops
      // its select silently but keeps the join, so a contact with three
      // records came back as three rows, and getSingle() found none. The
      // storage reads these fields from the records.
      $multiRecord = preg_grep('/^custom_\d+$/', $return)
        ? $this->fieldMapper->getMultiRecordCustomFieldNames($entity)
        : [];
      $select = [];
      foreach (array_filter($return) as $field) {
        if (!isset($multiRecord[$field])) {
          $select[] = $this->fieldMapper->toApi4($entity, (string) $field);
        }
      }
      if ($select) {
        $action->setSelect(array_values(array_unique($select)));
      }
    }
    elseif ($includeSelect && ($derived = $this->fieldMapper->getReadExpressions($entity))) {
      $action->setSelect(['*', ...$derived]);
    }
    unset($params['return']);
    $this->applyApi3QueryDefaults($entity, $params);
    $this->addConditions($action, $entity, $params);
    if (!empty($options['sort'])) {
      foreach (preg_split('/\s*,\s*/', $options['sort']) as $sort) {
        [$field, $direction] = array_pad(preg_split('/\s+/', trim($sort)), 2, 'ASC');
        $action->addOrderBy($this->fieldMapper->toApi4($entity, $field), strtoupper($direction));
      }
    }
    if (isset($options['limit'])) {
      // An explicit 0 means unlimited in both APIs.
      $action->setLimit((int) $options['limit']);
    }
    elseif ($defaultLimit !== NULL) {
      $action->setLimit($defaultLimit);
    }
    if (isset($options['offset'])) {
      $action->setOffset((int) $options['offset']);
    }
  }

  /**
   * Adds normalized API3-style conditions to an API4 query action.
   */
  private function addConditions(object $action, string $entity, array $params): void {
    if (!$action instanceof AbstractQueryAction) {
      throw new \InvalidArgumentException('API4 action does not accept query conditions.');
    }
    foreach ($params as $field => $value) {
      $operator = '=';
      if (is_array($value) && count($value) === 1 && is_string(array_key_first($value))) {
        $operator = strtoupper((string) array_key_first($value));
        $value = reset($value);
      }
      $action->addWhere($this->fieldMapper->toApi4($entity, (string) $field), $operator, $value);
    }
  }

  /**
   * Applies API3 query aliases and defaults which API4 does not imply.
   */
  private function applyApi3QueryDefaults(string $entity, array &$params): void {
    if ($entity === 'contact'
      && !array_key_exists('is_deleted', $params)
      && !array_key_exists('contact_is_deleted', $params)) {
      $params['is_deleted'] = FALSE;
    }
    elseif ($entity === 'contribution') {
      if (!array_key_exists('is_test', $params) && !array_key_exists('contribution_test', $params)) {
        $params['is_test'] = FALSE;
      }
      if (!array_key_exists('is_template', $params)) {
        $params['is_template'] = FALSE;
      }
    }
    elseif ($entity === 'participant'
      && !array_key_exists('is_test', $params)
      && !array_key_exists('participant_test', $params)) {
      $params['is_test'] = FALSE;
    }
    elseif ($entity === 'pledge'
      && !array_key_exists('is_test', $params)
      && !array_key_exists('pledge_test', $params)) {
      $params['is_test'] = FALSE;
    }
    elseif ($entity === 'group_contact' && !array_key_exists('status', $params)) {
      $params['status'] = 'Added';
    }
    elseif (in_array($entity, ['entity_tag', 'note'], TRUE)
      && !array_key_exists('entity_table', $params)) {
      $params['entity_table'] = 'civicrm_contact';
    }
  }

}
