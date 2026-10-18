<?php

namespace Drupal\civicrm_entity\Api;

use Drupal\civicrm_entity\Cache\CacheTags;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\Core\Cache\CacheBackendInterface;
use Psr\Log\LoggerInterface;

/**
 * Selects a certified backend and normalizes its public behavior.
 */
class CiviEntityApiGateway implements CiviEntityApiGatewayInterface {

  /**
   * Tags on every cached piece of CiviCRM metadata.
   *
   * `config:civicrm_entity.settings` because the backend mode decides the
   * answer, and `civicrm` because a CiviCRM cache flush is the signal that a
   * custom field, option group or component changed. The `civicrm` module
   * invalidates that tag on flush where it carries the cache-invalidator
   * change; elsewhere nothing invalidates it, which is harmless.
   *
   * @see docs/fable-51-review.md F8
   */
  private const array METADATA_CACHE_TAGS = ['config:civicrm_entity.settings', 'civicrm'];

  /**
   * Tags on a cached option list: the metadata tags, plus one of its own.
   *
   * Almost any record can feed an option list, a group or a membership type as
   * much as an option value, so the cache invalidator drops this tag on every
   * CiviCRM write. Dropping the metadata tags that often would take the field
   * lists with them.
   *
   * @see \Drupal\civicrm_entity\Cache\CacheInvalidator::invalidate()
   */
  private const array OPTIONS_CACHE_TAGS = [...self::METADATA_CACHE_TAGS, CacheTags::OPTIONS];

  /**
   * The operations, as this gateway names them, that only read.
   */
  private const array READ_OPERATIONS = ['get', 'count', 'single', 'value', 'options', 'fields'];

  /**
   * Option lists already answered during this request.
   *
   * Keyed by mode, entity and field. Forgotten on every write through this
   * gateway, which is the one way an option list can change mid-request that
   * this module can see.
   *
   * @var array<string, array>
   */
  private array $optionsMemo = [];

  public function __construct(
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected Api3EntityClient $api3Client,
    protected Api4EntityClient $api4Client,
    protected CiviEntityFieldMapper $fieldMapper,
    protected CiviEntitySchemaManifest $schemaManifest,
    protected LoggerInterface $logger,
    protected CacheBackendInterface $cache,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function get(string $entity, array $params = []): array {
    if ($this->isCustomValue($entity) && $this->capabilityRegistry->getMode() !== CiviEntityCapabilityRegistryInterface::MODE_API3) {
      try {
        $result = $this->api4Client->getCustomValues($params);
        if ($result !== NULL) {
          return $result;
        }
        if ($this->capabilityRegistry->isApi4Native()) {
          throw new CiviEntityApiException(sprintf('%s requires a single custom_N field and an entity_id for CustomValue.', $this->modeLabel()), 'api4', $entity, 'get');
        }
      }
      catch (\Throwable $throwable) {
        throw $this->normalizeException($throwable, CiviEntityCapabilityRegistryInterface::API4, $entity, 'get');
      }
    }
    return $this->execute($entity, 'get', fn(CiviEntityClientInterface $client) => $client->get($entity, $params), $params);
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $entity, array $params): array {
    $result = $this->execute($entity, 'delete', fn(CiviEntityClientInterface $client) => $client->delete($entity, $params), $params);
    $this->optionsMemo = [];
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function save(string $entity, array $params): array {
    if ($this->isCustomValue($entity) && $this->capabilityRegistry->getMode() !== CiviEntityCapabilityRegistryInterface::MODE_API3) {
      $operation = !empty($params['id']) ? 'update' : 'create';
      try {
        $result = $this->api4Client->saveCustomValues($params, $operation);
        if ($result !== NULL) {
          return $result;
        }
        if ($this->capabilityRegistry->isApi4Native()) {
          throw new CiviEntityApiException(sprintf('%s requires a single custom_N field and an entity_id for CustomValue.', $this->modeLabel()), 'api4', $entity, $operation);
        }
      }
      catch (\Throwable $throwable) {
        throw $this->normalizeException($throwable, CiviEntityCapabilityRegistryInterface::API4, $entity, $operation);
      }
    }
    $api3 = $this->capabilityRegistry->getDefinition($entity)['api3'];
    // API3 accepts an entity-prefixed spelling of the primary key on these
    // four entities. It is a legacy input spelling, not an API4 field, and on
    // Contact and Case it collides with a real API4 column of the same name,
    // so `api4_native` must not silently reinterpret it as the record ID.
    $idAlias = $this->capabilityRegistry->isApi4Native() ? NULL : match ($api3) {
      'case' => 'case_id',
      'contact' => 'contact_id',
      'contribution' => 'contribution_id',
      'pledge' => 'pledge_id',
      default => NULL,
    };
    if (empty($params['id']) && $idAlias && !empty($params[$idAlias])) {
      $params['id'] = $params[$idAlias];
      unset($params[$idAlias]);
    }
    $operation = !empty($params['id']) ? 'update' : 'create';
    $result = $this->execute($entity, $operation, fn(CiviEntityClientInterface $client) => $client->save($entity, $params, $operation), $params);
    $this->optionsMemo = [];
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function getFields(string $entity, string $action = 'create'): array {
    // Field metadata is requested on every validation and every multi-load,
    // and requires a live metadata round trip. It only
    // changes with the CiviCRM schema, the backend mode or the manifest.
    $cid = implode(':', [
      'civicrm_entity:fields',
      strtolower($entity),
      $action ?: 'get',
      $this->capabilityRegistry->getMode(),
      CiviEntitySchemaManifest::VERSION,
    ]);
    // Deliberately no request-static memo on top of this. A custom field
    // created during the request -- CiviCRM Entity exposes civicrm_custom_field
    // as an entity, so that happens -- must be visible to the definition
    // rebuild that follows it, and a static would survive the cache clear that
    // rebuild performs.
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    $fields = $this->doGetFields($entity, $action);
    $this->cache->set($cid, $fields, CacheBackendInterface::CACHE_PERMANENT, self::METADATA_CACHE_TAGS);
    return $fields;
  }

  /**
   * Resolves field metadata for the selected backend.
   */
  private function doGetFields(string $entity, string $action): array {
    $operation = 'fields';
    // A multi-record group's records exist only in API4, so API4 describes
    // them in `auto` as well: API3 has no Custom_<Group> to ask.
    if (!empty($this->capabilityRegistry->getDefinition($entity)['custom_record'])) {
      try {
        return $this->api4Client->getFields($entity, $action);
      }
      catch (\Throwable $throwable) {
        throw $this->normalizeException($throwable, CiviEntityCapabilityRegistryInterface::API4, $entity, $operation);
      }
    }
    // API4 metadata is the schema in `api4_native`, so filtering it through
    // a signature generated from API3 would defeat the mode.
    if ($this->capabilityRegistry->isApi4Native()) {
      $definition = $this->capabilityRegistry->getDefinition($entity);
      if (!$definition['api4'] || !$this->capabilityRegistry->isApi4EntityAvailable($definition['api4'])) {
        // The one place this mode consults the frozen manifest, and it is not
        // a compromise on the mode so much as the absence of an alternative.
        //
        // CiviCRM Entity registers a Drupal entity type for every entity it
        // declares, and Drupal builds base fields for every registered type on
        // every cache rebuild. Three entities have no API4 equivalent at all
        // (membership_payment, participant_payment, recurring_entity), and any
        // entity belonging to a disabled component is equally undescribable --
        // Case and CaseType without CiviCase, Campaign and Survey without
        // CiviCampaign, Grant without the extension.
        //
        // Raising here meant one such entity aborted the whole rebuild, so a
        // site could enter this mode and then be unable to clear its caches.
        // Returning nothing is no better: an entity type with no `id` base
        // field is broken in a way that surfaces further from the cause.
        //
        // The frozen answer keeps the entity type intact. Nothing pretends to
        // work: every operation on it still reports unsupported, because the
        // capability registry answers that question separately.
        return $this->schemaManifest->fallbackFields($entity);
      }
      try {
        return $this->api4Client->getFields($entity, $action);
      }
      catch (\Throwable $throwable) {
        throw $this->normalizeException($throwable, CiviEntityCapabilityRegistryInterface::API4, $entity, $operation);
      }
    }
    if (!$this->capabilityRegistry->isProviderAvailable($entity)) {
      return $this->schemaManifest->fallbackFields($entity);
    }
    $backend = $this->requireBackend($entity, $operation);
    try {
      // Live API3 metadata is the Drupal schema in `auto` and `api3` alike.
      //
      // `auto` used to additionally call API4 getFields and hang the result on
      // every matching field as `civicrm_entity_api4_metadata`. Nothing ever
      // read it -- not this module, not the audit, not the Views integration --
      // so it bought a second metadata round trip per entity per action, and a
      // second copy of every field spec in the cached array, for nobody. The
      // question it was there to answer, "what does API4 say about this
      // field", is what `drush civicrm-entity:api-audit --fields` reports, on
      // demand rather than on every rebuild.
      //
      // @see docs/outstanding-punch-list.md B7
      return $this->api3Client->getFields($entity, $action);
    }
    catch (\Throwable $throwable) {
      throw $this->normalizeException($throwable, $backend, $entity, $operation);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getOptions(string $entity, string $fieldName): array {
    // Option lists are asked for once per list field on every form and view
    // render, once per loaded entity of a bundled type, and once per
    // pseudoconstant field on every validate. Under API4 each answer cost two
    // uncached getFields round trips, measured at ten times API3's getoptions.
    //
    // @see docs/fable-51-review.md F7
    $memoKey = implode(':', [$this->capabilityRegistry->getMode(), strtolower($entity), $fieldName]);
    if (array_key_exists($memoKey, $this->optionsMemo)) {
      return $this->optionsMemo[$memoKey];
    }
    // The memo dies with the request, and every list field formatter asks for
    // its options, so without a persistent copy rendering a cached entity
    // still bootstraps CiviCRM.
    $cid = implode(':', ['civicrm_entity:options', $memoKey, CiviEntitySchemaManifest::VERSION]);
    if ($cached = $this->cache->get($cid)) {
      return $this->optionsMemo[$memoKey] = $cached->data;
    }
    $options = $this->doGetOptions($entity, $fieldName);
    $this->cache->set($cid, $options, CacheBackendInterface::CACHE_PERMANENT, self::OPTIONS_CACHE_TAGS);
    return $this->optionsMemo[$memoKey] = $options;
  }

  /**
   * Resolves an option list on the selected backend.
   */
  private function doGetOptions(string $entity, string $fieldName): array {
    $backend = $this->requireBackend($entity, 'options');
    try {
      if ($backend === CiviEntityCapabilityRegistryInterface::API4) {
        // Decide field support before executing getFields with loaded options.
        if ($this->isApi4Field($entity, $fieldName)) {
          return $this->api4Client->getOptions($entity, $fieldName);
        }
        if ($this->capabilityRegistry->isApi4Native()) {
          throw new CiviEntityApiException(sprintf('Field "%s" has no API4 option metadata.', $fieldName), 'api4', $entity, 'options');
        }
      }
      return $this->api3Client->getOptions($entity, $fieldName);
    }
    catch (\Throwable $throwable) {
      throw $this->normalizeException($throwable, $backend, $entity, 'options');
    }
  }

  /**
   * Whether API4 describes a field, from a cached list of its field names.
   *
   * The API4 client's getFields() is not cached, and was being called in full
   * for this one membership test on every option lookup. The list is keyed by
   * mode because the normalizer spells names differently in `api4_native`.
   */
  private function isApi4Field(string $entity, string $fieldName): bool {
    $cid = implode(':', [
      'civicrm_entity:api4_field_names',
      strtolower($entity),
      $this->capabilityRegistry->getMode(),
      CiviEntitySchemaManifest::VERSION,
    ]);
    if ($cached = $this->cache->get($cid)) {
      $names = $cached->data;
    }
    else {
      // Base fields are derived from the `create` field list, which admits
      // the writable `Extra` fields API4 implements through a bridge (Case's
      // medium_id, location and duration on CiviCRM 6.16.5). The `get` list
      // alone did not carry them, so an option lookup for a field that was a
      // base field threw "has no API4 option metadata" while a form was being
      // built (upgrade-test finding F-UT24). Both lists count.
      $names = array_values(array_unique([
        ...array_keys($this->api4Client->getFields($entity, 'get')),
        ...array_keys($this->api4Client->getFields($entity, 'create')),
      ]));
      $this->cache->set($cid, $names, CacheBackendInterface::CACHE_PERMANENT, self::METADATA_CACHE_TAGS);
    }
    return in_array($fieldName, $names, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getCount(string $entity, array $params = []): int {
    return $this->execute($entity, 'count', fn(CiviEntityClientInterface $client) => $client->getCount($entity, $params), $params);
  }

  /**
   * {@inheritdoc}
   */
  public function getSingle(string $entity, array $params = []): array {
    return $this->execute($entity, 'single', fn(CiviEntityClientInterface $client) => $client->getSingle($entity, $params), $params);
  }

  /**
   * {@inheritdoc}
   */
  public function getValue(string $entity, array $params = []): mixed {
    if (strtolower($entity) === 'setting') {
      $this->api4Client->initialize();
      return $this->api4Client->getValue($entity, $params);
    }
    return $this->execute($entity, 'value', fn(CiviEntityClientInterface $client) => $client->getValue($entity, $params), $params);
  }

  /**
   * {@inheritdoc}
   */
  public function initialize(): void {
    $this->api4Client->initialize();
  }

  /**
   * {@inheritdoc}
   */
  public function getCustomFieldMetadata(string $fieldName): array|false {
    $metadata = $this->fieldMapper->getCustomFieldMetadata($fieldName);
    if ($metadata !== FALSE) {
      return $metadata;
    }
    if ($this->capabilityRegistry->isApi4Native()) {
      return FALSE;
    }
    if (!preg_match('/^custom_(\d+)$/', $fieldName, $matches)) {
      return FALSE;
    }
    try {
      $fields = $this->api3Client->get('CustomField', [
        'id' => (int) $matches[1],
        'is_active' => 1,
        'sequential' => 1,
      ]);
      $metadata = reset($fields);
      if (!$metadata || empty($metadata['custom_group_id'])) {
        return FALSE;
      }
      $groups = $this->api3Client->get('CustomGroup', [
        'id' => $metadata['custom_group_id'],
        'sequential' => 1,
      ]);
      $group = reset($groups);
      return $metadata + [
        'title' => $group['title'] ?? '',
        'extends' => $group['extends'] ?? NULL,
        'table_name' => $group['table_name'] ?? NULL,
        'is_multiple' => (bool) ($group['is_multiple'] ?? FALSE),
        'max_multiple' => $group['max_multiple'] ?? -1,
      ];
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Whether this name is the CustomValue pseudo-entity, however spelled.
   */
  private function isCustomValue(string $entity): bool {
    // A multi-record group named Value is `Custom_Value`, which compacts to
    // the same letters.
    return preg_replace('/[^a-z0-9]/', '', strtolower($entity)) === 'customvalue'
      && $this->capabilityRegistry->getCustomRecordGroup($entity) === NULL;
  }

  /**
   * Executes one operation on the backend selected before execution.
   */
  private function execute(string $entity, string $operation, callable $callback, array $params = []): mixed {
    $backend = $this->requireBackend($entity, $operation, $params);
    $client = $backend === CiviEntityCapabilityRegistryInterface::API4 ? $this->api4Client : $this->api3Client;
    try {
      return $callback($client);
    }
    catch (\Throwable $throwable) {
      // Deliberately do not retry through the other backend.
      throw $this->normalizeException($throwable, $backend, $entity, $operation, $params);
    }
  }

  /**
   * Resolves a backend or throws a normalized unsupported exception.
   */
  private function requireBackend(string $entity, string $operation, array $params = []): string {
    // A record operation on an entity whose CiviCRM component or extension is
    // disabled is unsupported in every mode, not only the API4-only ones.
    // Routing it to API3 does not fail cleanly: with CiviPledge off, API3's
    // Pledge.get degenerates into a contact query and returns contact rows
    // keyed by NULL, warning on every one. Metadata and options are left
    // alone -- base fields must still exist for the registered entity type,
    // and the manifest answers for them.
    $recordOperations = ['get', 'count', 'single', 'value', 'create', 'update', 'delete'];
    if (in_array($operation, $recordOperations, TRUE) && !$this->capabilityRegistry->isProviderAvailable($entity)) {
      $provider = $this->capabilityRegistry->getDefinition($entity)['provider'] ?? 'its CiviCRM component';
      throw new CiviEntityApiException(
        sprintf('%s.%s is unavailable: %s is not enabled in CiviCRM.', $entity, $operation, $provider),
        'unsupported',
        $entity,
        $operation,
      );
    }
    $backend = $params
      ? $this->capabilityRegistry->getBackendForRequest($entity, $operation, $params)
      : $this->capabilityRegistry->getBackend($entity, $operation);
    if ($backend === CiviEntityCapabilityRegistryInterface::UNSUPPORTED) {
      $reason = $this->capabilityRegistry->getApi4RequestFallbackReason($entity, $operation, $params);
      throw new CiviEntityApiException(
        $reason ?: sprintf('%s does not support %s.%s.', $this->modeLabel(), $entity, $operation),
        'api4',
        $entity,
        $operation,
      );
    }
    return $backend;
  }

  /**
   * Names the configured mode for an operator-facing error message.
   *
   * Deliberately not translated. These strings reach exception messages and
   * the log, not the UI, and the machine name is what an administrator will
   * grep the settings form and `drush civicrm-entity:api-audit` output for.
   */
  private function modeLabel(): string {
    return match ($this->capabilityRegistry->getMode()) {
      CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE => 'API4 native mode',
      CiviEntityCapabilityRegistryInterface::MODE_API3 => 'API3 compatibility mode',
      default => 'Automatic compatibility routing',
    };
  }

  /**
   * Names the fields a unique-constraint violation was actually about.
   *
   * CiviCRM's validation event does not check database constraints, so a
   * duplicate arrives as a save failure rather than a validation failure, and
   * arrives saying only "DB Error: already exists" -- against no field, so a
   * form shows it as a page-level error next to the field that caused it.
   *
   * The offending index is not reliably recoverable from the exception. On a
   * live site the failure is a DBQueryException carrying MySQL's 1062 and the
   * index name in its debug info; inside the kernel suite the same duplicate
   * arrives as a plain CRM_Core_Exception with PEAR's DB_ERROR_ALREADY_EXISTS
   * and no driver detail at all. So the index is not read from the exception:
   * the failure is only used to decide that a duplicate is worth looking for,
   * and the collision is then found by asking the database, which works
   * wherever the query does.
   *
   * This does not make the failure a *validation* failure -- that would need a
   * pre-flight uniqueness query on every validate call, rather than one on the
   * path where a save has already failed. It makes the error land on the right
   * field.
   *
   * Recorded as B3 in docs/outstanding-punch-list.md.
   *
   * @return string[]
   *   Stable CE field names, empty if this was not a duplicate-key failure.
   */
  private function getDuplicateKeyFields(\Throwable $throwable, string $entity, array $params): array {
    if (!$params || !$this->looksLikeDuplicate($throwable)) {
      return [];
    }
    try {
      $api4 = $this->capabilityRegistry->getDefinition($entity)['api4'] ?? NULL;
      $dao = $api4 ? \CRM_Core_DAO_AllCoreTables::getDAONameForEntity($api4) : NULL;
      if (!$dao) {
        return [];
      }
      $table = $dao::getTableName();
      foreach ($dao::indices(FALSE) as $index) {
        if (empty($index['unique']) || empty($index['field'])) {
          continue;
        }
        $fields = $this->matchIndexToParams($index['field'], $params);
        if ($fields !== NULL && $this->rowExists($table, $fields, $params['id'] ?? NULL)) {
          return array_keys($fields);
        }
      }
    }
    catch (\Throwable) {
      // Attribution is a courtesy. Losing it must never replace the real
      // failure with one from the attempt to explain it.
      return [];
    }
    return [];
  }

  /**
   * Whether a failure is worth looking for a duplicate behind.
   *
   * Deliberately broad. A false positive costs one indexed lookup that finds
   * nothing; a false negative costs the attribution.
   */
  private function looksLikeDuplicate(\Throwable $throwable): bool {
    // MySQL ER_DUP_ENTRY, when the driver exception survives.
    if (method_exists($throwable, 'getSQLErrorCode') && $throwable->getSQLErrorCode() === 1062) {
      return TRUE;
    }
    // PEAR DB_ERROR_ALREADY_EXISTS, which is what the kernel suite sees.
    if ($throwable->getCode() === -5) {
      return TRUE;
    }
    return stripos($throwable->getMessage(), 'already exists') !== FALSE;
  }

  /**
   * Maps an index's columns to the submitted values, or NULL if incomplete.
   *
   * An index the caller did not supply every column of cannot be the one that
   * collided on this write.
   *
   * @return array<string, mixed>|null
   *   Column name => submitted value.
   */
  private function matchIndexToParams(array $columns, array $params): ?array {
    $matched = [];
    foreach ($columns as $column) {
      // Index entries can carry a prefix length, as in `name(20)`.
      $column = preg_replace('/\(\d+\)$/', '', (string) $column);
      if (!array_key_exists($column, $params) || $params[$column] === NULL || is_array($params[$column])) {
        return NULL;
      }
      $matched[$column] = $params[$column];
    }
    return $matched ?: NULL;
  }

  /**
   * Whether a row already holds this combination of values.
   */
  private function rowExists(string $table, array $fields, mixed $excludeId): bool {
    $where = [];
    $args = [];
    $position = 0;
    foreach ($fields as $column => $value) {
      $position++;
      $where[] = sprintf('`%s` = %%%d', $column, $position);
      $args[$position] = [$value, is_int($value) ? 'Integer' : 'String'];
    }
    if ($excludeId) {
      $position++;
      $where[] = sprintf('id <> %%%d', $position);
      $args[$position] = [(int) $excludeId, 'Integer'];
    }
    $sql = sprintf('SELECT id FROM `%s` WHERE %s LIMIT 1', $table, implode(' AND ', $where));
    return \CRM_Core_DAO::singleValueQuery($sql, $args) !== NULL;
  }

  /**
   * Converts backend-specific failures to the public CE exception.
   */
  private function normalizeException(\Throwable $throwable, string $backend, string $entity, string $operation, array $params = []): CiviEntityApiException {
    if ($throwable instanceof CiviEntityApiException) {
      return $throwable;
    }
    $fieldErrors = [];
    $errorCode = $throwable->getCode();
    if (method_exists($throwable, 'getErrorData')) {
      $data = $throwable->getErrorData();
      $errorCode = $data['error_code'] ?? $errorCode;
      foreach ($data['fields'] ?? [] as $field) {
        $fieldErrors[$field] = [
          'code' => $errorCode ?: 'invalid',
          'message' => $throwable->getMessage(),
        ];
      }
    }
    if (!$fieldErrors && ($duplicate = $this->getDuplicateKeyFields($throwable, $entity, $params))) {
      $errorCode = 'already_exists';
      foreach ($duplicate as $field) {
        $fieldErrors[$field] = [
          'code' => 'already_exists',
          'message' => 'A record with this value already exists.',
        ];
      }
    }
    // With CiviCRM checking permissions, a read is refused whenever the user
    // may not see what was asked for. That is an answer, not a failure, and
    // each such page would otherwise log errors for every entity on it.
    if (!(in_array($operation, self::READ_OPERATIONS, TRUE) && CiviEntityApiException::isUnauthorizedThrowable($throwable))) {
      $this->logger->error('CiviCRM Entity {backend} {entity}.{operation} failed: {message}', [
        'backend' => $backend,
        'entity' => $entity,
        'operation' => $operation,
        'message' => $throwable->getMessage(),
        'exception' => $throwable,
      ]);
    }
    return new CiviEntityApiException(
      $throwable->getMessage(),
      $backend,
      $entity,
      $operation,
      $fieldErrors,
      $errorCode,
      $throwable,
    );
  }

}
