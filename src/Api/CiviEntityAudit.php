<?php

namespace Drupal\civicrm_entity\Api;

use Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\views\ViewsData;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\civicrm_entity\Schema\CiviEntityReviewedSchema;

/**
 * Builds an evidence-oriented report of CE's API3/API4 routing state.
 */
class CiviEntityAudit {

  /**
   * Counts of configuration references keyed by Drupal entity type ID.
   */
  private ?array $configurationReferences = NULL;

  /**
   * Current base-field names by entity type, memoised per request.
   *
   * @var array<string, string[]>
   */
  private array $currentBaseFieldNames = [];

  /**
   * Names a display may place, by "entity type:bundle:context".
   *
   * @var array<string, string[]>
   */
  private array $displayFieldNames = [];

  /**
   * Whether a Views table is a CE entity type, by table name.
   *
   * @var array<string, bool>
   */
  private array $civiEntityTables = [];

  /**
   * Views data by table name, NULL for a table Views cannot describe.
   *
   * @var array<string, array|null>
   */
  private array $viewsTableData = [];

  public function __construct(
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected Api3EntityClient $api3Client,
    protected Api4EntityClient $api4Client,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected CiviEntitySchemaManifest $schemaManifest,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected Api4WriteAdapterCollection $writeAdapters,
    protected ?CiviEntityReviewedSchema $reviewedSchema = NULL,
    protected ?ViewsData $viewsData = NULL,
    protected ?EntityLastInstalledSchemaRepositoryInterface $lastInstalledSchemaRepository = NULL,
  ) {
  }

  /**
   * Describes the record types of multi-record custom groups.
   *
   * They are not in the capability maps getRows() reports on: each is named
   * after a group, and they exist in `auto` and `api4_native` only.
   *
   * @return array<int, array>
   *   One row per record type: `entity_type`, `group`, `title`, `parent`,
   *   `table`, `fields` (how many), `installed` (NULL when unknown) and
   *   `pages` (whether its parent's pages, and so its own, are enabled).
   *
   * @see docs/multi-record-phase-2-plan.md
   */
  public function getCustomRecordRows(): array {
    $rows = [];
    foreach (SupportedEntities::getInfo() as $entity_type_id => $info) {
      if (!isset($info['custom record'])) {
        continue;
      }
      $record = $info['custom record'];
      $definition = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      $rows[] = [
        'entity_type' => $entity_type_id,
        'group' => $record['group_name'],
        'title' => (string) $record['title'],
        'parent' => $record['parent'],
        'table' => $record['table_name'],
        'fields' => count($record['fields']),
        'installed' => $this->lastInstalledSchemaRepository
          ? $this->lastInstalledSchemaRepository->getLastInstalledDefinition($entity_type_id) !== NULL
          : NULL,
        'pages' => (bool) $definition?->get('civicrm_entity_ui_exposed'),
      ];
    }
    return $rows;
  }

  /**
   * Finds live API3 fields that the fallback shape lacks.
   *
   * Custom fields are site-defined and cannot be frozen in the fallback, so
   * they are never omissions.
   */
  private function getManifestOmissions(string $api3, array $rawFields): array {
    $known = $this->schemaManifest->getKnownNames($api3);
    if (!$known) {
      // An entity the manifest does not cover at all cannot be drifting from
      // it. No fallback shape was recorded.
      return [];
    }
    $omissions = [];
    foreach (array_keys($rawFields) as $rawName) {
      if (!in_array($rawName, $known, TRUE) && !preg_match('/^custom_\d+$/', (string) $rawName)) {
        $omissions[] = (string) $rawName;
      }
    }
    return $omissions;
  }

  /**
   * Base-field names the running backend mode currently derives.
   *
   * Memoised per request: getUnknownConfigurationFields() asks once per field
   * reference in every display and every View, and a rebuild of an entity
   * type's base fields is not cheap enough to repeat that often.
   *
   * @return string[]
   *   Base-field names, or an empty array if the type cannot be described.
   */
  private function getCurrentBaseFieldNames(string $entityType): array {
    if (isset($this->currentBaseFieldNames[$entityType])) {
      return $this->currentBaseFieldNames[$entityType];
    }
    try {
      $this->currentBaseFieldNames[$entityType] = array_keys(
        $this->entityFieldManager->getBaseFieldDefinitions($entityType)
      );
    }
    catch (\Throwable) {
      // An entity type the manager cannot describe has no fields to vouch for
      // the configuration; leave the manifest's answer standing.
      $this->currentBaseFieldNames[$entityType] = [];
    }
    return $this->currentBaseFieldNames[$entityType];
  }

  /**
   * Compares live base fields with their explicitly reviewed schema.
   */
  private function getReviewedSchema(string $entityType): array {
    if ($this->reviewedSchema === NULL) {
      return ['status' => 'unreviewed', 'changes' => []];
    }
    try {
      return $this->reviewedSchema->compare(
        $entityType,
        $this->entityFieldManager->getBaseFieldDefinitions($entityType),
      );
    }
    catch (\Throwable) {
      return ['status' => 'unreviewed', 'changes' => []];
    }
  }

  /**
   * Returns one audit row per CE entity type.
   */
  public function getRows(bool $includeFieldDrift = TRUE): array {
    $this->api4Client->initialize();
    $rows = [];
    $unknownConfigurationFields = $this->getUnknownConfigurationFields();
    $enabled = $this->configFactory->get('civicrm_entity.settings')->get('enabled_entity_types') ?? [];
    $components = \Civi::settings()->get('enable_components') ?: [];
    foreach ($this->capabilityRegistry->getDefinitions() as $api3 => $definition) {
      $api4 = $definition['api4'];
      $available = $api4 ? $this->capabilityRegistry->isApi4EntityAvailable($api4) : FALSE;
      $rawActions = [];
      $certified = [];
      $backends = [];
      foreach (['get', 'create', 'update', 'delete'] as $action) {
        if ($available && $this->capabilityRegistry->hasApi4Action($api4, $action)) {
          $rawActions[] = $action;
        }
        if ($this->capabilityRegistry->supportsApi4($api3, $action)) {
          $certified[] = $action;
        }
        $backends[$action] = $this->capabilityRegistry->getBackend($api3, $action);
      }

      $missing = [];
      $extras = [];
      $typeDrift = [];
      $cardinalityDrift = [];
      $fieldError = '';
      $manifestOmissions = [];
      if ($includeFieldDrift && $available) {
        try {
          // missing_from_manifest identifies live fields the fallback shape
          // lacks. Disabling their component could change its base fields.
          // The API3-versus-API4 diff compares the live schemas directly;
          // api3 and auto derive their fields from live API3 metadata.
          $legacyFields = $this->api3Client->getFields($api3, 'create');
          $manifestOmissions = $this->getManifestOmissions($api3, $legacyFields);
          $modernFields = $this->api4Client->getFields($api3, 'create');
          $missing = array_values(array_diff(array_keys($legacyFields), array_keys($modernFields)));
          $extras = array_values(array_diff(array_keys($modernFields), array_keys($legacyFields)));
          foreach (array_intersect(array_keys($legacyFields), array_keys($modernFields)) as $field) {
            if (isset($legacyFields[$field]['type'], $modernFields[$field]['type']) && (int) $legacyFields[$field]['type'] !== (int) $modernFields[$field]['type']) {
              $typeDrift[] = $field;
            }
            $legacyMultiple = (bool) ($legacyFields[$field]['is_multiple'] ?? FALSE);
            $modernMultiple = (bool) ($modernFields[$field]['is_multiple'] ?? FALSE);
            if ($legacyMultiple !== $modernMultiple) {
              $cardinalityDrift[] = $field;
            }
          }
        }
        catch (\Throwable $throwable) {
          $fieldError = $throwable->getMessage();
        }
      }

      $entityType = 'civicrm_' . $api3;
      $adapterFields = $this->writeAdapters->getAdapterFields($api3);
      $providerStatus = $this->getProviderStatus($definition['provider'], $components);
      $registered = $this->entityTypeManager->hasDefinition($entityType);
      $configurationDrift = $unknownConfigurationFields[$api3] ?? [];
      $reviewedSchema = $registered
        ? $this->getReviewedSchema($entityType)
        : ['status' => 'unreviewed', 'changes' => []];
      $status = match (TRUE) {
        !$registered => 'entity-type-missing',
        $reviewedSchema['status'] === 'drift' => 'reviewed-schema-drift',
        (bool) $configurationDrift => 'configuration-drift',
        (bool) $manifestOmissions => 'manifest-incomplete',
        !$available => 'api3-only',
        (bool) $fieldError => 'metadata-error',
        default => 'ok',
      };
      $rows[$api3] = [
        'status' => $status,
        'entity_type' => $entityType,
        'api3' => $api3,
        'api4' => $api4 ?? '-',
        'api4_available' => $available,
        'api4_types' => $available ? $this->capabilityRegistry->getApi4EntityTypes($api4) : [],
        'api4_read_only' => (bool) $definition['api4_read_only'],
        'provider' => $definition['provider'] ?? 'core',
        'provider_status' => $providerStatus,
        'registered' => $registered,
        'enabled' => in_array($entityType, $enabled, TRUE),
        'configuration_references' => $this->countConfigurationReferences($entityType),
        'unknown_configuration_fields' => $configurationDrift,
        'missing_from_manifest' => $manifestOmissions,
        // Retained for consumers that only displayed common-field changes.
        'field_type_drift' => $this->legacyFieldTypeDrift($reviewedSchema['changes'] ?? []),
        'reviewed_schema_status' => $reviewedSchema['status'],
        'reviewed_schema_changes' => $reviewedSchema['changes'],
        'raw_api4_actions' => $rawActions,
        'certified_api4_actions' => $certified,
        'backends' => $backends,
        'aliases' => $this->getAliases($api3),
        'missing_from_api4' => $missing,
        'api4_adapter_fields' => $adapterFields,
        'unadapted_missing_from_api4' => array_values(array_diff($missing, $adapterFields)),
        'api4_extras' => $extras,
        'type_drift' => $typeDrift,
        'cardinality_drift' => $cardinalityDrift,
        'field_error' => $fieldError,
      ];
    }
    return $rows;
  }

  /**
   * Explicitly accepts the current base-field schema for CE entity types.
   *
   * @param string[]|null $entityTypes
   *   Registered CiviCRM Entity IDs to accept, or NULL for all registered CE
   *   entity types.
   *
   * @return array{accepted: string[], invalid: string[]}
   *   Accepted entity IDs, or invalid requested IDs with no write.
   */
  public function acceptReviewedSchema(?array $entityTypes = NULL): array {
    if ($this->reviewedSchema === NULL) {
      return ['accepted' => [], 'invalid' => $entityTypes ?? []];
    }
    if ($entityTypes !== NULL && $entityTypes === []) {
      return ['accepted' => [], 'invalid' => ['']];
    }
    $registered = [];
    foreach ($this->capabilityRegistry->getDefinitions() as $api3 => $definition) {
      $entityType = 'civicrm_' . $api3;
      if ($this->entityTypeManager->hasDefinition($entityType)
        && $this->entityTypeManager->getDefinition($entityType)->getProvider() === 'civicrm_entity') {
        $registered[] = $entityType;
      }
    }
    sort($registered);
    $requested = $entityTypes === NULL ? $registered : array_values(array_unique($entityTypes));
    $invalid = array_values(array_diff($requested, $registered));
    if ($invalid) {
      sort($invalid);
      return ['accepted' => [], 'invalid' => $invalid];
    }
    $definitions = [];
    try {
      foreach ($requested as $entityType) {
        $definitions[$entityType] = $this->entityFieldManager->getBaseFieldDefinitions($entityType);
      }
    }
    catch (\Throwable) {
      return ['accepted' => [], 'invalid' => $requested];
    }
    $this->reviewedSchema->accept($definitions);
    return ['accepted' => $requested, 'invalid' => []];
  }

  /**
   * Returns report totals used by the status UI and acceptance checks.
   */
  public function getSummary(bool $includeFieldDrift = TRUE): array {
    $rows = $this->getRows($includeFieldDrift);
    return [
      'mode' => $this->capabilityRegistry->getMode(),
      'entities' => count($rows),
      'api4_entities' => count(array_filter($rows, static fn(array $row): bool => $row['api4_available'])),
      'api3_only_entities' => count(array_filter($rows, static fn(array $row): bool => !$row['api4_available'])),
      'unregistered_entities' => count(array_filter($rows, static fn(array $row): bool => !$row['registered'])),
      'metadata_errors' => count(array_filter($rows, static fn(array $row): bool => (bool) $row['field_error'])),
      'configuration_drift_entities' => count(array_filter($rows, static fn(array $row): bool => (bool) $row['unknown_configuration_fields'])),
      'manifest_incomplete_entities' => count(array_filter($rows, static fn(array $row): bool => (bool) ($row['missing_from_manifest'] ?? []))),
      'field_type_drift_entities' => count(array_filter($rows, static fn(array $row): bool => (bool) ($row['field_type_drift'] ?? []))),
      'unreviewed_schema_entities' => count(array_filter($rows, static fn(array $row): bool => ($row['reviewed_schema_status'] ?? '') === 'unreviewed')),
      'reviewed_schema_drift_entities' => count(array_filter($rows, static fn(array $row): bool => ($row['reviewed_schema_status'] ?? '') === 'drift')),
    ];
  }

  /**
   * Reduces reviewed common-field changes to the legacy display row shape.
   */
  private function legacyFieldTypeDrift(array $changes): array {
    $drift = [];
    foreach ($changes['changed'] ?? [] as $field => $dimensions) {
      $drift[$field] = implode(', ', array_map(
        static fn(array $values, string $dimension): string => $dimension . ' ' . $values['before'] . ' => ' . $values['after'],
        $dimensions,
        array_keys($dimensions),
      ));
    }
    return $drift;
  }

  /**
   * Finds configuration naming a base field the CE entity type does not have.
   *
   * The question is deliberately narrow: does this configuration object name
   * something that claims to be a base field of a CiviCRM Entity type and is
   * not one? Anything else a display or a View may legitimately hold -- a
   * Drupal field attached to the type, an extra field a module declares, a
   * Views pseudo-column such as `operations`, a handler on a custom value
   * table -- is not a statement about CiviCRM's schema and is skipped.
   *
   * Before that scoping the 4.0.8 upgrade test found every one of the 53
   * entity types reported as drifting (F-UT12), which pinned all of them to
   * API3 and made `auto` behave exactly like `api3`.
   *
   * @return array<string, string[]>
   *   CiviCRM entity name => "<config id>:<field>" references.
   *
   * @see docs/upgrade-test-d11-4x-to-5x.md
   */
  public function getUnknownConfigurationFields(): array {
    $unknown = [];
    // Extra fields are declared per display context, so a form display is
    // checked against the form set and a view display against the display one.
    foreach (['entity_view_display' => 'display', 'entity_form_display' => 'form'] as $type => $context) {
      if (!$this->entityTypeManager->hasDefinition($type)) {
        continue;
      }
      try {
        $displays = $this->entityTypeManager->getStorage($type)->loadMultiple();
      }
      catch (\Throwable) {
        continue;
      }
      foreach ($displays as $display) {
        $configuration = $display->toArray();
        $entityType = $configuration['targetEntityType'] ?? '';
        if (!str_starts_with($entityType, 'civicrm_')) {
          continue;
        }
        $bundle = (string) ($configuration['bundle'] ?? '') ?: $entityType;
        $placeable = $this->displayFieldNames($entityType, $bundle, $context);
        $components = [
          ...array_keys($configuration['content'] ?? []),
          ...array_keys($configuration['hidden'] ?? []),
        ];
        foreach ($components as $field) {
          if (in_array((string) $field, $placeable, TRUE)) {
            continue;
          }
          $this->indexUnknownField($unknown, $entityType, (string) $field, $display->id());
        }
      }
    }

    if ($this->entityTypeManager->hasDefinition('view')) {
      try {
        $views = $this->entityTypeManager->getStorage('view')->loadMultiple();
      }
      catch (\Throwable) {
        $views = [];
      }
      foreach ($views as $view) {
        $configuration = $view->toArray();
        foreach ($configuration['display'] ?? [] as $display) {
          $options = $display['display_options'] ?? [];
          // `relationships` is deliberately not in the list: its keys are
          // relationship names -- Activity's `contact` bridge, for one -- and
          // a relationship is a join, not a field of the base table.
          foreach (['fields', 'filters', 'sorts', 'arguments'] as $section) {
            foreach ($options[$section] ?? [] as $handler) {
              if (!is_array($handler)) {
                continue;
              }
              $table = (string) ($handler['table'] ?? $configuration['base_table'] ?? '');
              if (!$this->isCiviEntityTable($table)) {
                continue;
              }
              $field = $this->viewsHandlerField($table, $handler);
              if ($field !== NULL) {
                $this->indexUnknownField($unknown, $table, $field, $view->id());
              }
            }
          }
        }
      }
    }

    foreach ($unknown as &$references) {
      $references = array_values(array_unique($references));
    }
    return $unknown;
  }

  /**
   * Names a display may hold which are not a claim about CiviCRM's schema.
   *
   * Two kinds routinely appear and neither is drift. A configurable Drupal
   * field attached to the entity type or one of its bundles is a Drupal field,
   * not a CiviCRM column -- `field_ce_meeting_note` on a bundle display. An
   * extra field declared through hook_entity_extra_field_info is a render
   * element a module adds; Search API's `search_api_excerpt` is on every view
   * display of an indexed type, which alone was enough to report every entity
   * type as drifting.
   *
   * @return string[]
   *   Field names, empty when the entity type cannot be described.
   */
  private function displayFieldNames(string $entityType, string $bundle, string $context): array {
    $key = $entityType . ':' . $bundle . ':' . $context;
    if (isset($this->displayFieldNames[$key])) {
      return $this->displayFieldNames[$key];
    }
    $names = [];
    try {
      // A bundle-scoped display may name a bundle Drupal does not know yet --
      // civicrm_activity.meeting before civicrm_entity_bundles is enabled --
      // and an unknown bundle vouches for nothing, although the extra fields
      // (Search API's excerpt) and the type's own fields apply to every
      // bundle. The type's own bundle is consulted as well, so a display that
      // is merely early is not reported as drift.
      $bundles = array_unique([$bundle, $entityType]);
      foreach ($bundles as $candidate) {
        $names = [...$names, ...array_keys($this->entityFieldManager->getFieldDefinitions($entityType, $candidate))];
        $extra = $this->entityFieldManager->getExtraFields($entityType, $candidate);
        $names = [...$names, ...array_keys($extra[$context] ?? [])];
      }
      $names = array_values(array_unique($names));
    }
    catch (\Throwable) {
      // An entity type the manager cannot describe vouches for nothing. The
      // manifest and base-field checks in indexUnknownField() still apply, so
      // the answer is the one this method gave before it existed.
    }
    return $this->displayFieldNames[$key] = array_map('strval', $names);
  }

  /**
   * Whether a Views table is an entity type this module provides.
   *
   * A View may name any table CiviCRM exposes, and the custom value tables --
   * `civicrm_value_ce_sample_mul_4` -- share the prefix without being entity
   * types. Treating the prefix as proof invented entity types such as
   * `value_ce_sample_mul_4` and reported every handler on them as drift.
   */
  private function isCiviEntityTable(string $table): bool {
    if (!str_starts_with($table, 'civicrm_')) {
      return FALSE;
    }
    if (isset($this->civiEntityTables[$table])) {
      return $this->civiEntityTables[$table];
    }
    $definition = NULL;
    try {
      if ($this->entityTypeManager->hasDefinition($table)) {
        $definition = $this->entityTypeManager->getDefinition($table, FALSE);
      }
    }
    catch (\Throwable) {
      $definition = NULL;
    }
    return $this->civiEntityTables[$table] = $definition !== NULL
      && $definition->getProvider() === 'civicrm_entity';
  }

  /**
   * The base-field name a Views handler refers to, or NULL for none.
   *
   * Views data is the authority on what a handler key means. An entry with an
   * `entity field` names the field it reads; an entry without one is a
   * pseudo-column the plugin computes -- `operations`, `rendered_entity`, a
   * bulk form, the address `distance` and `proximity` filters -- and refers to
   * no field at all. Only when Views cannot answer, because the service is
   * absent or the table has no such key, does the handler's own configuration
   * decide: `entity_field` when Views UI recorded it, otherwise the field key
   * with a `__<property>` column suffix removed, so that `details__value`
   * is checked as `details`.
   */
  private function viewsHandlerField(string $table, array $handler): ?string {
    $configured = (string) ($handler['field'] ?? '');
    if ($configured === '') {
      return NULL;
    }
    $data = $this->getViewsFieldData($table, $configured);
    if ($data !== NULL) {
      return isset($data['entity field']) ? (string) $data['entity field'] : NULL;
    }
    $field = (string) ($handler['entity_field'] ?? '');
    if ($field !== '') {
      return $field;
    }
    $separator = strpos($configured, '__');
    return $separator === FALSE ? $configured : substr($configured, 0, $separator);
  }

  /**
   * One field's Views data, or NULL when Views cannot describe it.
   *
   * Memoised per table: a View names many handlers on the same table and
   * building a table's Views data is not cheap.
   */
  private function getViewsFieldData(string $table, string $field): ?array {
    if ($this->viewsData === NULL) {
      return NULL;
    }
    if (!array_key_exists($table, $this->viewsTableData)) {
      try {
        $data = $this->viewsData->get($table);
      }
      catch (\Throwable) {
        // Views data is built from live CiviCRM metadata, so it can fail for
        // the same reasons a field read can. Fall back to the name checks.
        $data = NULL;
      }
      $this->viewsTableData[$table] = is_array($data) ? $data : NULL;
    }
    $data = $this->viewsTableData[$table] ?? NULL;
    return isset($data[$field]) && is_array($data[$field]) ? $data[$field] : NULL;
  }

  /**
   * Reports whether an entity's extension or component provider is enabled.
   */
  private function getProviderStatus(?string $provider, array $components): string {
    if ($provider === NULL) {
      return 'core';
    }
    if ($provider === 'civigrant') {
      try {
        return \CRM_Extension_System::singleton()->getManager()->getStatus($provider) ?: 'missing';
      }
      catch (\Throwable) {
        return 'unknown';
      }
    }
    return in_array($provider, $components, TRUE) ? 'enabled' : 'disabled';
  }

  /**
   * Returns the stable aliases relevant to an entity.
   */
  private function getAliases(string $entity): array {
    return match ($entity) {
      'activity' => ['assignee_id=assignee_contact_id', 'target_id=target_contact_id'],
      'address' => ['world_region=country_id.region_id:label'],
      'contact' => ['current_employer=employer_id.display_name'],
      'contribution' => ['contribution_source=source'],
      default => [],
    };
  }

  /**
   * Counts field, form, and View configuration references to an entity type.
   */
  private function countConfigurationReferences(string $entityType): int {
    if ($this->configurationReferences === NULL) {
      $this->configurationReferences = [];
      foreach (['entity_view_display', 'entity_form_display', 'view'] as $configEntityType) {
        if (!$this->entityTypeManager->hasDefinition($configEntityType)) {
          continue;
        }
        try {
          foreach ($this->entityTypeManager->getStorage($configEntityType)->loadMultiple() as $configEntity) {
            $this->indexConfigurationValue($configEntity->toArray());
          }
        }
        catch (\Throwable) {
          // An optional configuration provider must not make the audit fail.
        }
      }
    }
    return $this->configurationReferences[$entityType] ?? 0;
  }

  /**
   * Recursively indexes CiviCRM entity type IDs found in configuration.
   */
  private function indexConfigurationValue(mixed $value): void {
    if (is_array($value)) {
      foreach ($value as $child) {
        $this->indexConfigurationValue($child);
      }
      return;
    }
    if (is_string($value) && str_starts_with($value, 'civicrm_')) {
      $this->configurationReferences[$value] = ($this->configurationReferences[$value] ?? 0) + 1;
    }
  }

  /**
   * Records a configured field when it is not a stable or custom CE field.
   */
  private function indexUnknownField(
    array &$unknown,
    string $entityType,
    string $field,
    string $configurationId,
  ): void {
    $entity = substr($entityType, strlen('civicrm_'));
    try {
      $known = $this->schemaManifest->getKnownNames($entity);
    }
    catch (\Throwable) {
      return;
    }
    $moduleFields = ['path', 'bundle'];
    if ($entity === 'activity') {
      $moduleFields[] = 'activity_end_datetime';
    }
    if (in_array($field, [...$known, ...$moduleFields], TRUE)
      || preg_match('/^custom_\d+$/', $field)) {
      return;
    }
    // The manifest retains the API3-era field names, so on its own it reports a
    // field the running mode genuinely provides as drift. `api4_native`
    // derives base fields the manifest never contained -- email_primary,
    // address_primary and the other location joins -- and a display that
    // correctly references one was being reported as configuration drift on a
    // site that was correctly configured.
    //
    // The question this answers is "does configuration name a field that does
    // not exist", so the second place to look is the fields that do.
    //
    // @see docs/outstanding-punch-list.md B12
    if (in_array($field, $this->getCurrentBaseFieldNames($entityType), TRUE)) {
      return;
    }
    $unknown[$entity][] = $configurationId . ':' . $field;
  }

}
