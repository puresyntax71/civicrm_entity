<?php

namespace Drupal\civicrm_entity\Api;

use Civi\Api4\CustomField;
use Civi\Api4\Utils\CoreUtil;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\civicrm\Civicrm;

/**
 * Maps stable Drupal/API3 field names to API4 expressions.
 *
 * Every mapping is resolved on demand. The arrays below are memo caches only:
 * a lookup never depends on some earlier call having warmed them, so the same
 * request produces the same mapping regardless of call order.
 *
 * In `api4_native` almost none of this applies: field names are API4's own, so
 * the legacy renames, the derived read joins and the alias handling are all
 * skipped. Custom fields are the exception and are mapped in every mode,
 * because API4 names them `GroupName.FieldName` and a dot cannot be a Drupal
 * base-field name -- Views identifiers are `table.field` and entity-query
 * property paths split on it. `custom_N` is the only legal stable spelling.
 *
 * The mode is read per call rather than resolved once in the constructor:
 * `api_backend` is configuration, the kernel suite changes it mid-test, and a
 * memoised answer would survive the change.
 *
 * @see docs/api4-native-mode.md
 */
class CiviEntityFieldMapper {

  /**
   * Stable read-only fields keyed to their API4 join expressions.
   *
   * These are deliberately not applied by valuesToApi4(). They are CE/API3
   * compatibility fields, not writable API4 record fields, and in
   * `api4_native` they are not fields at all.
   *
   * `email` and `phone` are not base fields either. API3's Contact.get joined
   * the primary email and phone in by default, and callers -- the Rules
   * user-create action among them -- read `email` off a Contact and got it.
   * API4 drops an unknown select silently, so those callers got nothing in
   * every API4-routed mode. Recorded as F15 in docs/fable-51-review.md.
   */
  private const array READ_FIELD_MAP = [
    'address' => [
      'world_region' => 'country_id.region_id:label',
    ],
    'contact' => [
      'current_employer' => 'employer_id.display_name',
      'email' => 'email_primary.email',
      'phone' => 'phone_primary.phone',
    ],
  ];

  /**
   * API3-era field spellings keyed to the API4 field they stand for.
   *
   * Declarative rather than a chain of conditions because two callers need it:
   * the translation itself, and getLegacyRenames(), which has to enumerate
   * every spelling that changes so the configuration rewriter can find them.
   * A condition chain can translate a name but cannot list what it translates.
   *
   * Several of these are API3 search pseudo-filters rather than base fields --
   * `contribution_test` and friends -- so they never appear in the manifest.
   * They still reach the API as entity-query conditions and Views filters,
   * which is exactly why they have to be listed here.
   */
  private const array LEGACY_FIELD_MAP = [
    'contact' => [
      'contact_is_deleted' => 'is_deleted',
    ],
    'contribution' => [
      'contribution_source' => 'source',
      'payment_processor_id' => 'payment_processor',
      'contribution_test' => 'is_test',
    ],
    'participant' => [
      'participant_test' => 'is_test',
    ],
    'pledge' => [
      'pledge_test' => 'is_test',
    ],
    'entity_tag' => [
      'contact_id' => 'entity_id',
    ],
    'case' => [
      'client_id' => 'contact_id',
    ],
  ];

  /**
   * Memo cache of custom field ID => API4 Group.Field name.
   */
  private array $customToApi4 = [];

  /**
   * Memo cache of API4 Group.Field name => legacy custom_N name.
   */
  private array $api4ToCustom = [];

  /**
   * Serialized column names by entity, memoised per request.
   *
   * @var array<string, array<string, int>>
   */
  private array $serializedFields = [];

  public function __construct(
    protected Civicrm $civicrm,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
  ) {
  }

  /**
   * Maps one stable field name to API4.
   */
  public function toApi4(string $entity, string $field): string {
    if (($recordNames = $this->getCustomRecordNames($entity)) !== NULL) {
      return $recordNames[$field] ?? $field;
    }
    $entity = strtolower($entity);
    if (!$this->capabilityRegistry->isApi4Native() && isset(self::READ_FIELD_MAP[$entity][$field])) {
      return self::READ_FIELD_MAP[$entity][$field];
    }
    return $this->valueNameToApi4($entity, $field);
  }

  /**
   * Maps one writable stable field name to API4.
   */
  private function valueNameToApi4(string $entity, string $field): string {
    if (!$this->capabilityRegistry->isApi4Native()) {
      $field = $this->legacyNameToApi4($entity, $field);
    }
    if (preg_match('/^custom_(\d+)$/', $field, $matches)) {
      return $this->getApi4CustomName((int) $matches[1]) ?: $field;
    }
    return $field;
  }

  /**
   * Resolves an API3-era spelling to the API4 field it stands for.
   *
   * Skipped entirely in `api4_native`, where the caller already speaks API4.
   */
  private function legacyNameToApi4(string $entity, string $field): string {
    // Historical spellings resolve to their canonical base-field name first.
    $field = CiviEntitySchemaManifest::getAliasMap($entity)[$field] ?? $field;
    return self::LEGACY_FIELD_MAP[$entity][$field] ?? $field;
  }

  /**
   * Maps a stable value array to API4 and checks alias conflicts.
   */
  public function valuesToApi4(string $entity, array $values): array {
    $recordNames = $this->getCustomRecordNames($entity);
    $entity = strtolower($entity);
    if ($recordNames === NULL && !$this->capabilityRegistry->isApi4Native()) {
      foreach (CiviEntitySchemaManifest::getAliasMap($entity) as $alias => $canonical) {
        $this->assertAliasesAgree($values, $alias, $canonical);
      }
    }
    // The collision check below still runs in `api4_native`. Nothing collapses
    // to a shared name there except two spellings of the same custom field,
    // and a caller that contradicts itself should still hear about it.
    $mapped = [];
    foreach ($values as $field => $value) {
      $api4Field = $recordNames !== NULL
        ? $recordNames[$field] ?? (string) $field
        : $this->valueNameToApi4($entity, (string) $field);
      if (array_key_exists($api4Field, $mapped) && $mapped[$api4Field] != $value) {
        throw new \InvalidArgumentException(sprintf('Conflicting values were provided for aliases of "%s".', $api4Field));
      }
      $mapped[$api4Field] = $value;
    }
    return $mapped;
  }

  /**
   * Maps an API4 record to stable field names and populates aliases.
   */
  public function recordFromApi4(string $entity, array $record): array {
    // A record keeps API4's values in every mode, as there is no API3 shape
    // for it to be compatible with.
    if (($recordNames = $this->getCustomRecordNames($entity)) !== NULL) {
      $customNames = array_flip($recordNames);
      $mapped = [];
      foreach ($record as $field => $value) {
        $mapped[$customNames[$field] ?? $field] = $value;
      }
      return $mapped;
    }
    $entity = strtolower($entity);
    $native = $this->capabilityRegistry->isApi4Native();
    $readMap = $native ? [] : array_flip(self::READ_FIELD_MAP[$entity] ?? []);
    // Resolved on first sight of an array value, not up front: most records
    // carry none, and the lookup needs CiviCRM booted -- which, with no DSN
    // configured, CiviCRM answers by ending the process rather than throwing.
    $serialized = NULL;
    $mapped = [];
    foreach ($record as $field => $value) {
      $stableField = $readMap[$field] ?? $this->customNameFromApi4((string) $field) ?? $field;
      if (!$native && $entity === 'contribution' && $field === 'source') {
        $stableField = 'contribution_source';
      }
      if (is_array($value)) {
        $serialized ??= $this->getSerializedFields($entity);
        if (isset($serialized[$field])) {
          if ($native) {
            $value = $this->toDrupalSerializedShape($value, $serialized[$field]);
          }
          else {
            $value = $this->toApi3SerializedShape($value, $serialized[$field]);
          }
        }
      }
      $mapped[$stableField] = $value;
    }
    if (!$native) {
      foreach (CiviEntitySchemaManifest::getAliasMap($entity) as $alias => $canonical) {
        if (array_key_exists($canonical, $mapped)) {
          $mapped[$alias] = $mapped[$canonical];
        }
      }
    }
    return $mapped;
  }

  /**
   * Returns API3's shape for a serialized field API4 gave as an array.
   *
   * API4 always unserializes; API3 returns an array only when the value
   * *stored in the column* contains CiviCRM's `^A` separator, and otherwise
   * hands back the raw string. So `tag.used_for` is a comma string in API3 and
   * an array in API4, while `contact.preferred_communication_method` is an
   * array in both. Nothing about the field says which -- the two differ per
   * serialization type, and for SEPARATOR_TRIMMED per *value*, because a
   * single-element trimmed value has no separator in it.
   *
   * Re-serializing and testing for the separator reproduces that exactly,
   * without a second read, for every serialization type CiviCRM defines.
   *
   * This runs in `auto` and `api3`, whose contract is an
   * API3-compatible shape. `api4_native` returns before this point: its
   * contract is API4's shape, and there its base fields are multi-valued to
   * match.
   *
   * Recorded as B9 in docs/outstanding-punch-list.md.
   */
  private function toApi3SerializedShape(array $value, int $serializeType): array|string {
    try {
      $stored = \CRM_Core_DAO::serializeField($value, $serializeType);
    }
    catch (\Throwable) {
      // An unknown serialization type is CiviCRM's to define, not ours to
      // guess at. Leave API4's answer alone rather than mangle it.
      return $value;
    }
    if ($stored === NULL) {
      return $value;
    }
    return str_contains((string) $stored, \CRM_Core_DAO::VALUE_SEPARATOR) ? $value : (string) $stored;
  }

  /**
   * Returns Drupal's scalar shape for an associative serialized field.
   *
   * API4 unserializes every DAO column. List serializations remain Drupal
   * multi-value fields, while JSON, PHP and comma-key-value values are one
   * string_long field and must therefore cross this boundary as CiviCRM's
   * serialized scalar.
   */
  private function toDrupalSerializedShape(array $value, int $serializeType): array|string|null {
    if ($this->isListSerialization($serializeType)) {
      return $value;
    }
    try {
      return \CRM_Core_DAO::serializeField($value, $serializeType);
    }
    catch (\Throwable) {
      // An unknown serialization type is CiviCRM's to define, not ours to
      // guess at. Leave API4's answer alone rather than mangle it.
      return $value;
    }
  }

  /**
   * Whether CiviCRM stores one value per Drupal field delta.
   */
  private function isListSerialization(int $serializeType): bool {
    return in_array($serializeType, [
      \CRM_Core_DAO::SERIALIZE_SEPARATOR_BOOKEND,
      \CRM_Core_DAO::SERIALIZE_SEPARATOR_TRIMMED,
      \CRM_Core_DAO::SERIALIZE_COMMA,
    ], TRUE);
  }

  /**
   * Maps an entity's serialized column names to their serialization type.
   *
   * Read from the DAO rather than from API4 metadata: the DAO's field spec is
   * a static array, so this costs no round trip on a path that runs for every
   * record of every read.
   *
   * Custom fields are absent by construction -- they are not DAO columns --
   * so a serialized custom field keeps API4's array in every mode.
   *
   * @return array<string, int>
   *   API4/column field name => CRM_Core_DAO::SERIALIZE_* constant.
   */
  private function getSerializedFields(string $entity): array {
    if (isset($this->serializedFields[$entity])) {
      return $this->serializedFields[$entity];
    }
    $this->serializedFields[$entity] = [];
    $api4 = $this->capabilityRegistry->getDefinition($entity)['api4'] ?? NULL;
    if (!$api4) {
      return $this->serializedFields[$entity];
    }
    try {
      $dao = \CRM_Core_DAO_AllCoreTables::getDAONameForEntity($api4);
      foreach ($dao ? $dao::fields() : [] as $field) {
        if (!empty($field['serialize']) && !empty($field['name'])) {
          $this->serializedFields[$entity][$field['name']] = (int) $field['serialize'];
        }
      }
    }
    catch (\Throwable) {
      // An entity with no DAO -- a pseudo-entity, or one from an extension
      // that is not installed -- simply has no serialized columns to convert.
    }
    return $this->serializedFields[$entity];
  }

  /**
   * Maps a single API4 field expression to its stable CE name.
   */
  public function fromApi4(string $entity, string $field): string {
    $mapped = $this->recordFromApi4($entity, [$field => NULL]);
    return (string) array_key_first($mapped);
  }

  /**
   * Lists the API3-era spellings which differ from their API4 field name.
   *
   * Mode-independent on purpose. The configuration rewriter needs the map
   * whichever mode the site is currently in -- typically it runs before the
   * switch, when the mapper is still translating -- so this consults the
   * legacy table directly rather than going through toApi4().
   *
   * Custom fields are deliberately absent: they keep their `custom_N` name in
   * every mode, so nothing referring to one needs rewriting.
   *
   * @param string $entity
   *   The API3 entity name.
   * @param string[] $fieldNames
   *   Candidate field names, normally the entity's compatibility-mode fields.
   *
   * @return array<string, string|null>
   *   Old name => API4 name, or NULL where the field has no API4 equivalent
   *   because CiviCRM Entity derived it rather than CiviCRM reporting it.
   *
   * @see docs/api4-native-mode.md
   */
  public function getLegacyRenames(string $entity, array $fieldNames): array {
    $entity = strtolower($entity);
    $renames = [];
    $candidates = array_unique(array_merge(
      array_map('strval', $fieldNames),
      array_keys(self::LEGACY_FIELD_MAP[$entity] ?? []),
      array_keys(self::READ_FIELD_MAP[$entity] ?? []),
    ));
    foreach ($candidates as $name) {
      $name = (string) $name;
      if (preg_match('/^custom_\d+$/', $name)) {
        continue;
      }
      if (isset(self::READ_FIELD_MAP[$entity][$name])) {
        // A derived read expression, not a column. It is not a field at all
        // in api4_native, so there is no name to rewrite it to.
        $renames[$name] = NULL;
        continue;
      }
      $api4 = $this->legacyNameToApi4($entity, $name);
      if ($api4 !== $name) {
        $renames[$name] = $api4;
      }
    }
    // Historical input spellings are not base fields, but configuration and
    // Views handlers refer to them, so they have to be reported.
    foreach (CiviEntitySchemaManifest::getAliasMap($entity) as $alias => $canonical) {
      if (!array_key_exists($alias, $renames)) {
        $renames[$alias] = $this->legacyNameToApi4($entity, $canonical);
      }
    }
    return $renames;
  }

  /**
   * Returns derived expressions added to an unqualified API4 read.
   */
  public function getReadExpressions(string $entity): array {
    if ($this->capabilityRegistry->isApi4Native()) {
      // No derived joins: an unqualified read selects the entity's own
      // columns and nothing invented on top of them.
      return [];
    }
    return array_values(self::READ_FIELD_MAP[strtolower($entity)] ?? []);
  }

  /**
   * Registers a custom field discovered through API4 getFields.
   */
  public function registerCustomField(int $id, string $api4Name): void {
    $this->customToApi4[$id] = $api4Name;
    $this->api4ToCustom[$api4Name] = 'custom_' . $id;
  }

  /**
   * Whether a custom_N field is a multi-value Country or StateProvince field.
   *
   * CiviCRM turns such a field's empty value into 0 (CRM-3415) and stores the
   * list `\x010\x01`, which reads back as country 0, so it is cleared as a
   * list of one empty item through API4, and not at all through API3 (punch
   * list J13).
   *
   * @see \CRM_Core_BAO_CustomField::formatCustomField()
   * @see docs/outstanding-punch-list.md
   */
  public static function isMultiValuePlaceField(string $fieldName): bool {
    if (!preg_match('/^custom_(\d+)$/', $fieldName, $matches)) {
      return FALSE;
    }
    $field = \CRM_Core_BAO_CustomField::getField((int) $matches[1]);
    return $field && in_array($field['data_type'] ?? NULL, ['Country', 'StateProvince'], TRUE) && !empty($field['serialize']);
  }

  /**
   * Gets normalized metadata for a legacy custom_N field.
   */
  public function getCustomFieldMetadata(string $fieldName): array|false {
    if (!preg_match('/^custom_(\d+)$/', $fieldName, $matches)) {
      return FALSE;
    }
    return $this->getCustomFieldMetadataMultiple([(int) $matches[1]])[(int) $matches[1]] ?? FALSE;
  }

  /**
   * Gets normalized metadata for several custom field IDs at once.
   *
   * Deriving the structure of a custom base field needs the same record the
   * single-field lookup returns, but a contact with fifty custom fields would
   * otherwise cost fifty queries per metadata rebuild.
   *
   * Deliberately not memoised. CiviCRM Entity exposes civicrm_custom_field as
   * an entity, so a custom field created during the request must be visible to
   * the definition rebuild that follows it, and a request-static would survive
   * the cache clear that rebuild performs.
   *
   * @param int[] $ids
   *   Custom field IDs.
   *
   * @return array<int, array>
   *   Metadata keyed by custom field ID. Missing or inactive IDs are absent.
   */
  public function getCustomFieldMetadataMultiple(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
      return [];
    }
    $this->civicrm->initialize();
    try {
      $results = CustomField::get(FALSE)
        ->addSelect('*', 'custom_group_id.name', 'custom_group_id.title', 'custom_group_id.extends', 'custom_group_id.table_name', 'custom_group_id.is_multiple', 'custom_group_id.max_multiple')
        ->addWhere('id', 'IN', $ids)
        ->addWhere('is_active', '=', TRUE)
        ->execute();
    }
    catch (\Throwable) {
      return [];
    }
    $metadata = [];
    foreach ($results as $result) {
      $metadata[(int) $result['id']] = $result + [
        'custom_group_id' => $result['custom_group_id'] ?? NULL,
        'title' => $result['custom_group_id.title'] ?? $result['title'] ?? '',
        'extends' => $result['custom_group_id.extends'] ?? NULL,
        'table_name' => $result['custom_group_id.table_name'] ?? NULL,
        'is_multiple' => (bool) ($result['custom_group_id.is_multiple'] ?? FALSE),
        'max_multiple' => $result['custom_group_id.max_multiple'] ?? -1,
      ];
    }
    return $metadata;
  }

  /**
   * Lists the active multi-record custom groups extending an entity.
   *
   * API4 leaves a multi-record group off the entity it extends -- the group
   * is an API4 entity of its own, Custom_<Group> -- so the entity's getFields
   * never mentions it. CiviCRM's custom group cache answers instead, in every
   * mode alike, and folds Individual, Household and Organization into Contact
   * the way API4 does.
   *
   * Deliberately not memoised, for the reason getCustomFieldMetadataMultiple()
   * gives. The group cache is CiviCRM's own and is cleared when a group or
   * field changes.
   *
   * @param string $entity
   *   The entity, in any spelling the capability registry accepts.
   *
   * @return array<string, array>
   *   Keyed by group name: `id`, `name`, `title`, `table_name`,
   *   `max_multiple`, and `fields`, which maps each active field's `custom_N`
   *   to its name within the group.
   *
   * @see \Civi\Api4\Service\Spec\SpecGatherer::getCustomGroupFilters()
   * @see docs/multi-record-custom-groups.md
   */
  public function getMultiRecordCustomGroups(string $entity): array {
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $api4 = $definition['api4'] ?? NULL;
    // A record is not extended by multi-record groups; its own fields are its
    // columns, and must not be dropped from its select.
    if (!$api4 || !empty($definition['custom_record'])) {
      return [];
    }
    $this->civicrm->initialize();
    try {
      $extends = CoreUtil::getCustomGroupExtends($api4)['extends'] ?? NULL;
      if (!$extends) {
        return [];
      }
      $groups = \CRM_Core_BAO_CustomGroup::getAll([
        'extends' => $extends,
        'is_multiple' => TRUE,
        'is_active' => TRUE,
      ]);
    }
    catch (\Throwable) {
      return [];
    }
    $multiRecord = [];
    foreach ($groups as $group) {
      $fields = [];
      foreach ($group['fields'] ?? [] as $field) {
        $fields['custom_' . $field['id']] = $field['name'];
      }
      if ($fields) {
        $multiRecord[$group['name']] = [
          'id' => (int) $group['id'],
          'name' => $group['name'],
          'title' => $group['title'] ?? $group['name'],
          'table_name' => $group['table_name'] ?? NULL,
          'max_multiple' => isset($group['max_multiple']) && $group['max_multiple'] !== '' ? (int) $group['max_multiple'] : NULL,
          'fields' => $fields,
        ];
      }
    }
    return $multiRecord;
  }

  /**
   * The `custom_N` names of an entity's multi-record custom fields.
   *
   * @return array<string, string>
   *   The group name of each field, keyed by `custom_N`.
   */
  public function getMultiRecordCustomFieldNames(string $entity): array {
    $names = [];
    foreach ($this->getMultiRecordCustomGroups($entity) as $groupName => $group) {
      $names += array_fill_keys(array_keys($group['fields']), $groupName);
    }
    return $names;
  }

  /**
   * A multi-record group's field names, when the entity is its records.
   *
   * API4 names a record's fields without the group (`award`), where the
   * entity a group extends sees `Awards.award`. The shared registry above maps
   * API4 names to `custom_N` for every entity alike, so a bare name kept
   * there would rename a field of the same name on any entity -- a group
   * field called `title` would turn Event's title into `custom_N`. This map
   * is consulted for the record entity alone.
   *
   * @return array<string, string>|null
   *   Each active field's name within the group, keyed by `custom_N`, or NULL
   *   when the entity is not a multi-record group's records.
   */
  private function getCustomRecordNames(string $entity): ?array {
    return $this->capabilityRegistry->getCustomRecordGroup($entity)['fields'] ?? NULL;
  }

  /**
   * Resolves custom_N to the API4 Group.Field expression.
   */
  private function getApi4CustomName(int $id): ?string {
    if (array_key_exists($id, $this->customToApi4)) {
      return $this->customToApi4[$id];
    }
    $metadata = $this->getCustomFieldMetadata('custom_' . $id);
    $groupName = $metadata['custom_group_id.name'] ?? NULL;
    $fieldName = $metadata['name'] ?? NULL;
    $api4Name = $groupName && $fieldName ? $groupName . '.' . $fieldName : NULL;
    $this->customToApi4[$id] = $api4Name;
    if ($api4Name) {
      $this->api4ToCustom[$api4Name] = 'custom_' . $id;
    }
    return $api4Name;
  }

  /**
   * Resolves an API4 Group.Field expression back to custom_N.
   *
   * Resolved on demand so a record read before any metadata call still maps
   * its custom fields to the stable legacy names.
   */
  private function customNameFromApi4(string $api4Name): ?string {
    if (array_key_exists($api4Name, $this->api4ToCustom)) {
      return $this->api4ToCustom[$api4Name];
    }
    if (substr_count($api4Name, '.') !== 1) {
      return NULL;
    }
    [$groupName, $fieldName] = explode('.', $api4Name);
    $this->api4ToCustom[$api4Name] = NULL;
    $this->civicrm->initialize();
    try {
      $id = CustomField::get(FALSE)
        ->addSelect('id')
        ->addWhere('custom_group_id.name', '=', $groupName)
        ->addWhere('name', '=', $fieldName)
        ->setLimit(1)
        ->execute()
        ->first()['id'] ?? NULL;
      if ($id) {
        $this->registerCustomField((int) $id, $api4Name);
      }
    }
    catch (\Throwable) {
      // An unresolvable expression stays unmapped rather than failing a read.
    }
    return $this->api4ToCustom[$api4Name];
  }

  /**
   * Rejects contradictory values supplied through two stable aliases.
   */
  private function assertAliasesAgree(array $values, string $legacy, string $current): void {
    if (array_key_exists($legacy, $values) && array_key_exists($current, $values) && $values[$legacy] != $values[$current]) {
      throw new \InvalidArgumentException(sprintf('Fields "%s" and "%s" are aliases and must have the same value.', $legacy, $current));
    }
  }

}
