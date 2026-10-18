<?php

namespace Drupal\civicrm_entity\Api;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Rewrites configuration when a base field name changes underneath it.
 *
 * Two things rename a CiviCRM Entity base field. Switching `api_backend` can
 * rename base fields, drop them, or add them; and the module's own Views data
 * has been respelled between releases. Nothing else rewrites the configuration
 * that refers to a field by its old name: a view display listing
 * `contribution_source`, or a View filtering on it, keeps pointing at a field
 * the new mode does not have.
 *
 * This plans that rewrite and, when asked, applies it. Planning and applying
 * are separate calls over the same traversal, so the report cannot describe
 * something the write would not do.
 *
 * There are two naming worlds rather than three. `api3` and `auto` present
 * the API3 spellings; `api4_native` presents API4's. A move within the first
 * group changes neither field names nor membership.
 *
 * The traversal covers Search API indexes, base field overrides, entity view
 * and form displays, and the five Views handler sections, in that order. The
 * order is not cosmetic: saving a View computes its dependencies through Views
 * data, and Search API's views-data hook resolves every field of every index,
 * so an index still naming a field the site no longer has makes the first
 * `View::save()` throw. Repairing the indexes first lets the Views saves run.
 *
 * It deliberately does not touch `field.field.*`, whose names are Drupal's own
 * (`field_*`) and unaffected by any of this.
 *
 * @see docs/api4-native-mode.md
 * @see \Drupal\civicrm_entity\Api\CiviEntityAudit::getUnknownConfigurationFields()
 */
class CiviEntityConfigRewriter {

  /**
   * Views-data renames between 4.0.x and 5.0.x, independent of `api_backend`.
   *
   * 4.0.8 published Activity's contact filters as
   * `civicrm_activity.assignee_id` and `civicrm_activity.target_id`,
   * filter-only Views data entries carrying
   * the `civicrm_entity_civicrm_activity_contact_record` plugin. 5.0.x dropped
   * those names and put the same plugin on `assignee_contact_id` and
   * `target_contact_id`, which is what the base fields have always been called.
   * A View authored on 4.0.x therefore has a broken handler the moment `updb`
   * finishes, in every backend mode, and no mode comparison can find it --
   * `assignee_id` was never a base field in any of them, so getRenameMap() has
   * nothing to compare.
   *
   * Hence a table rather than a measurement. It also means the static path
   * needs no CiviCRM metadata at all, so it still runs on a site whose CiviCRM
   * cannot boot.
   *
   * @see civicrm_entity_post_update_5001_rename_activity_contact_views_filters()
   * @see docs/upgrade-test-d11-4x-to-5x.md
   */
  public const array STATIC_RENAMES = [
    'civicrm_activity' => [
      'assignee_id' => 'assignee_contact_id',
      'target_id' => 'target_contact_id',
    ],
  ];

  /**
   * Views handler sections whose entries name a field.
   */
  private const array VIEWS_SECTIONS = [
    'fields',
    'filters',
    'sorts',
    'arguments',
    'relationships',
  ];

  /**
   * The configuration surfaces, in the order they have to be rewritten.
   */
  private const array SURFACES = ['index', 'override', 'display', 'view'];

  /**
   * Rows recorded for objects whose rewrite or save threw.
   *
   * @var array[]
   */
  private array $errors = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected CiviEntityFieldMapper $fieldMapper,
    protected Api3EntityClient $api3Client,
    protected Api4EntityClient $api4Client,
    protected ConfigFactoryInterface $configFactory,
    protected EntityFieldManagerInterface $entityFieldManager,
  ) {
  }

  /**
   * Builds the rename map for every registered CiviCRM Entity type.
   *
   * @return array<string, array<string, string|null>>
   *   Drupal entity type ID => old name => new name, or NULL where the field
   *   has no counterpart in the target mode and the configuration entry has to
   *   be dealt with by hand.
   */
  public function getRenameMap(string $from, string $to): array {
    $map = [];
    if ($from === $to) {
      return $map;
    }
    foreach ($this->capabilityRegistry->getDefinitions() as $api3 => $definition) {
      $entityTypeId = 'civicrm_' . $api3;
      if (!$this->entityTypeManager->hasDefinition($entityTypeId)) {
        continue;
      }
      $renames = $this->renamesFor($api3, $from, $to);
      if ($renames) {
        $map[$entityTypeId] = $renames;
      }
    }
    return $map;
  }

  /**
   * Works out what happens to one entity's base fields between two modes.
   *
   * Three things can happen to a name: it survives, it is spelled differently,
   * or the target mode has no such field. Only comparing the two modes' field
   * sets tells the second from the third, which is why this measures rather
   * than deriving everything from the checked-in tables.
   */
  private function renamesFor(string $api3, string $from, string $to): array {
    $fromNames = $this->fieldNamesFor($api3, $from);
    $toNames = $this->fieldNamesFor($api3, $to);
    if (!$fromNames || !$toNames) {
      // An entity whose provider is disabled, or which API4 cannot describe,
      // cannot be planned for. Saying nothing beats reporting every one of its
      // fields as removed.
      return [];
    }
    $target = array_flip($toNames);
    $alternative = $this->alternativeNames($api3, $from, $to);
    $renames = [];
    foreach ($fromNames as $name) {
      // A name that is a base field in both modes is the same field, whatever
      // the translation table says. Identity has to win, because that table
      // carries API3 input spellings which were never base fields --
      // `assignee_id`, `contact_is_deleted`, `client_id` -- and reading it
      // backwards would translate a perfectly good shared name into one that
      // does not exist and report the field as dropped.
      if (isset($target[$name])) {
        continue;
      }
      $new = $alternative[$name] ?? NULL;
      $renames[$name] = $new !== NULL && isset($target[$new]) ? $new : NULL;
    }
    return $renames;
  }

  /**
   * Maps a field name to the other spelling it might have in the target mode.
   *
   * Empty within the API3-spelled group, where the two modes share their
   * names and membership. Across the boundary to or from
   * `api4_native` the field mapper is the authority, and it is asked directly
   * rather than through toApi4() so the answer does not depend on which mode
   * the site happens to be in while this runs.
   *
   * @return array<string, string>
   *   Field name => the name to try instead, for names that have one.
   */
  private function alternativeNames(string $api3, string $from, string $to): array {
    $native = CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE;
    if (($from === $native) === ($to === $native)) {
      return [];
    }
    $compatMode = $from === $native ? $to : $from;
    $legacy = array_filter(
      $this->fieldMapper->getLegacyRenames($api3, $this->fieldNamesFor($api3, $compatMode)),
      static fn(?string $new): bool => $new !== NULL,
    );
    if ($to === $native) {
      return $legacy;
    }
    $reversed = [];
    foreach ($legacy as $old => $new) {
      if (!isset($reversed[$new])) {
        $reversed[$new] = $old;
      }
    }
    return $reversed;
  }

  /**
   * Lists the base field names one mode presents for an entity.
   *
   * Computed without changing the site's configuration, so the command can be
   * run from either side of a switch.
   *
   * @return string[]
   *   Field names, or an empty array when the mode cannot describe the entity.
   */
  private function fieldNamesFor(string $api3, string $mode): array {
    try {
      if ($mode === CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE) {
        return $this->api4Client->getNativeFieldNames($api3);
      }
      // api3 and auto both present live API3 metadata.
      return array_keys($this->api3Client->getFields($api3, 'create'));
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * Plans the rewrite without changing anything.
   *
   * @return array[]
   *   One row per affected reference, with config, entity_type, location, from
   *   and to keys. A NULL `to` means the target mode has no such field. Rows
   *   whose location is `error` carry an extra `error` key and mean the object
   *   named in `config` could not be read or written; see getErrors().
   */
  public function plan(string $from, string $to, ?string $only = NULL): array {
    return $this->traverse($this->getRenameMap($from, $to), $only, FALSE);
  }

  /**
   * Applies the rewrite and returns the rows that were changed.
   *
   * Entries whose target is NULL are reported but never removed. Deleting a
   * display component or a Views handler changes what a page shows, which is an
   * editorial decision rather than a rename.
   *
   * @return array[]
   *   The rows written, in the same shape plan() returns.
   */
  public function apply(string $from, string $to, ?string $only = NULL): array {
    return $this->traverse($this->getRenameMap($from, $to), $only, TRUE);
  }

  /**
   * Plans the release-to-release Views rename without changing anything.
   *
   * Views only, because the names in STATIC_RENAMES were Views data and never
   * base fields: no display, base field override or Search API index has ever
   * been able to carry one. Restricting the traversal keeps the static path
   * free of CiviCRM metadata, so it runs during `updb` on a site whose CiviCRM
   * is not yet available.
   *
   * @param array<string, array<string, string|null>>|null $map
   *   The rename map, defaulting to STATIC_RENAMES. Injectable for tests.
   * @param string|null $only
   *   Limit to one Drupal entity type.
   *
   * @return array[]
   *   Rows in the shape plan() returns.
   */
  public function planStatic(?array $map = NULL, ?string $only = NULL): array {
    return $this->traverse($map ?? self::STATIC_RENAMES, $only, FALSE, ['view']);
  }

  /**
   * Applies the release-to-release Views rename.
   *
   * @param array<string, array<string, string|null>>|null $map
   *   The rename map, defaulting to STATIC_RENAMES. Injectable for tests.
   * @param string|null $only
   *   Limit to one Drupal entity type.
   *
   * @return array[]
   *   The rows written, in the shape plan() returns.
   */
  public function applyStatic(?array $map = NULL, ?string $only = NULL): array {
    return $this->traverse($map ?? self::STATIC_RENAMES, $only, TRUE, ['view']);
  }

  /**
   * Reports the objects the last traversal could not read or write.
   *
   * A rewrite that touches four kinds of configuration cannot stop at the first
   * object that will not save, or a single unrelated broken index leaves the
   * displays rewritten and the Views not. Every object is attempted, failures
   * are collected here, and it is the caller's job to say so and fail.
   *
   * @return array[]
   *   The `error` rows from the last plan(), apply(), planStatic() or
   *   applyStatic() call, each with an `error` key holding the message.
   */
  public function getErrors(): array {
    return $this->errors;
  }

  /**
   * Walks the configuration surfaces, collecting or performing renames.
   *
   * @param array<string, array<string, string|null>> $renameMap
   *   Drupal entity type ID => old name => new name or NULL.
   * @param string|null $only
   *   Limit to one Drupal entity type.
   * @param bool $write
   *   TRUE to save, FALSE to report only.
   * @param string[]|null $surfaces
   *   Which of SURFACES to visit, defaulting to all of them in order.
   *
   * @return array[]
   *   Rows, including any `error` rows.
   */
  private function traverse(array $renameMap, ?string $only, bool $write, ?array $surfaces = NULL): array {
    $this->errors = [];
    $rows = [];
    if (!$renameMap) {
      return $rows;
    }
    foreach ($surfaces ?? self::SURFACES as $surface) {
      $rows = array_merge($rows, match ($surface) {
        'index' => $this->rewriteIndexes($renameMap, $only, $write),
        'override' => $this->rewriteOverrides($renameMap, $only, $write),
        'display' => $this->rewriteDisplays($renameMap, $only, $write),
        'view' => $this->rewriteViews($renameMap, $only, $write),
      });
    }
    return $rows;
  }

  /**
   * Loads every config entity of a type without letting one failure stop it.
   */
  private function loadAll(string $type, array &$rows): array {
    try {
      return $this->entityTypeManager->getStorage($type)->loadMultiple();
    }
    catch (\Throwable $throwable) {
      $rows[] = $this->recordLoadError($type, $throwable);
      return [];
    }
  }

  /**
   * Records a storage failure that prevented a configuration surface loading.
   */
  private function recordLoadError(string $entityTypeId, \Throwable $throwable): array {
    $row = [
      'config' => $entityTypeId,
      'entity_type' => $entityTypeId,
      'location' => 'error',
      'from' => '',
      'to' => NULL,
      'error' => $throwable->getMessage(),
    ];
    $this->errors[] = $row;
    return $row;
  }

  /**
   * Records an object that could not be rewritten, and keeps going.
   *
   * @return array
   *   The error row, so a caller can merge it into its own rows.
   */
  private function recordError(object $entity, string $entityTypeId, \Throwable $throwable): array {
    $row = [
      'config' => method_exists($entity, 'getConfigDependencyName')
        ? $entity->getConfigDependencyName()
        : (method_exists($entity, 'id') ? (string) $entity->id() : ''),
      'entity_type' => $entityTypeId,
      'location' => 'error',
      'from' => '',
      'to' => NULL,
      'error' => $throwable->getMessage(),
    ];
    $this->errors[] = $row;
    return $row;
  }

  /**
   * Adds the complete object change to one existing rename row.
   *
   * A command consumer counts rows, so this deliberately enriches the first
   * successful rename instead of adding an object-level row of its own.
   *
   * @param array[] $rows
   *   The rows for one configuration object.
   * @param array $before
   *   The object's exported values before rewriting.
   * @param array $after
   *   The projected values for a plan, or actual values after a save.
   */
  private function reportObjectChange(array &$rows, array $before, array $after): void {
    foreach ($rows as &$row) {
      if (($row['to'] ?? NULL) !== NULL) {
        $row['object_before'] = $before;
        $row['object_after'] = $after;
        return;
      }
    }
  }

  /**
   * Restores exported configuration values after a failed save.
   *
   * Config entities expose their persisted state through toArray(), while set()
   * lets the same code restore Views, displays, and Search API indexes.
   */
  private function restoreObjectValues(object $object, array $values): void {
    foreach (array_diff_key($object->toArray(), $values) as $key => $_) {
      unset($object->{$key});
    }
    foreach ($values as $key => $value) {
      $object->set($key, $value);
    }
  }

  /**
   * Captures unmodified active configuration for compensation after a write.
   */
  private function captureConfigState(string $name): ?array {
    $config = $this->configFactory->getEditable($name);
    return $config->isNew() ? NULL : $config->getRawData();
  }

  /**
   * Restores active config, including an object a failed write created.
   */
  private function restoreConfigState(string $name, ?array $values): void {
    $config = $this->configFactory->getEditable($name);
    if ($values === NULL) {
      $config->delete();
    }
    else {
      $config->setData($values)->save();
    }
    $this->configFactory->reset($name);
    $this->entityTypeManager->clearCachedDefinitions();
    $this->entityFieldManager->clearCachedFieldDefinitions();
  }

  /**
   * Matches a configured field name against the rename map.
   *
   * Views writes a delta or property suffix onto a handler's field with a
   * double underscore -- `name__value` for a text-with-summary column -- and
   * the part before it is the field. Renaming the prefix and keeping the suffix
   * is the only correct treatment; renaming the whole string would produce a
   * field that does not exist.
   *
   * @return array{0: string, 1: string}|null
   *   The old field name and the suffix to carry over (empty, or beginning with
   *   the double underscore), or NULL when nothing in the map matches.
   */
  private function matchRename(string $field, array $renames): ?array {
    if (array_key_exists($field, $renames)) {
      return [$field, ''];
    }
    $position = strpos($field, '__');
    if ($position !== FALSE) {
      $prefix = substr($field, 0, $position);
      if (array_key_exists($prefix, $renames)) {
        return [$prefix, substr($field, $position)];
      }
    }
    return NULL;
  }

  /**
   * Renames the first segment of a Search API property path.
   *
   * Search API addresses a nested property with colons -- `field:sub:prop` --
   * and only the first segment names a field of the datasource's entity type.
   *
   * Static and public so it can be exercised without Search API installed: the
   * kernel environment here has no `search_api_index` entity type, and a rule
   * this specific should not be the one part of the class with no test.
   *
   * @param string $path
   *   The stored property path.
   * @param array<string, string|null> $renames
   *   Old name => new name or NULL, for the datasource's entity type.
   *
   * @return array{0: string, 1: string|null}|null
   *   The old first segment and the rewritten path, or NULL when the first
   *   segment is not in the map. The path is NULL when the field has no
   *   counterpart and the entry has to be dealt with by hand.
   */
  public static function rewritePropertyPath(string $path, array $renames): ?array {
    $segments = explode(':', $path);
    $first = $segments[0];
    if (!array_key_exists($first, $renames)) {
      return NULL;
    }
    if ($renames[$first] === NULL) {
      return [$first, NULL];
    }
    $segments[0] = $renames[$first];
    return [$first, implode(':', $segments)];
  }

  /**
   * Rewrites Search API index fields, when Search API is installed.
   *
   * First, because saving a View resolves Views data, and Search API's
   * views-data hook resolves every field of every index: one index field whose
   * property path no longer exists makes `View::save()` throw a
   * SearchApiException and takes every later save down with it.
   */
  private function rewriteIndexes(array $renameMap, ?string $only, bool $write): array {
    // The entity type exists only while search_api is enabled, so this is the
    // module check as well as the type check.
    if (!$this->entityTypeManager->hasDefinition('search_api_index')) {
      return [];
    }
    $rows = [];
    foreach ($this->loadAll('search_api_index', $rows) as $index) {
      try {
        $rows = array_merge($rows, $this->rewriteIndex($index, $renameMap, $only, $write));
      }
      catch (\Throwable $throwable) {
        // Search API validates the whole index on save, so an index carrying a
        // second, unrelated unresolvable field refuses to save even once this
        // one is fixed. Report it and carry on to the displays and Views.
        $rows[] = $this->recordError($index, 'search_api_index', $throwable);
      }
    }
    return $rows;
  }

  /**
   * Rewrites the property paths of one index's CiviCRM fields.
   */
  private function rewriteIndex(object $index, array $renameMap, ?string $only, bool $write): array {
    $entityTypes = [];
    foreach (array_keys($index->get('datasource_settings') ?? []) as $datasourceId) {
      if (str_starts_with((string) $datasourceId, 'entity:civicrm_')) {
        $entityTypes[$datasourceId] = substr((string) $datasourceId, strlen('entity:'));
      }
    }
    if (!$entityTypes) {
      return [];
    }
    $rows = [];
    $changed = FALSE;
    $before = $index->toArray();
    $settings = $index->get('field_settings') ?? [];
    $rewritten = [];
    foreach ($settings as $fieldId => $field) {
      $entityTypeId = $entityTypes[$field['datasource_id'] ?? ''] ?? NULL;
      if ($entityTypeId === NULL || ($only !== NULL && $entityTypeId !== $only)) {
        continue;
      }
      $path = (string) ($field['property_path'] ?? '');
      $result = $path === '' ? NULL : self::rewritePropertyPath($path, $renameMap[$entityTypeId] ?? []);
      $candidate = $field;
      $targetPath = $result[1] ?? $path;
      if ($result !== NULL && $result[1] !== NULL) {
        $candidate['property_path'] = $result[1];
      }
      $key = ($field['datasource_id'] ?? '') . ':' . $targetPath;
      if (isset($rewritten[$key]) && $rewritten[$key] !== $candidate) {
        throw $this->collision($index, 'Search API property path ' . $targetPath);
      }
      $rewritten[$key] = $candidate;
    }
    foreach ($settings as $fieldId => $field) {
      $entityTypeId = $entityTypes[$field['datasource_id'] ?? ''] ?? NULL;
      if ($entityTypeId === NULL || ($only !== NULL && $entityTypeId !== $only)) {
        continue;
      }
      $path = (string) ($field['property_path'] ?? '');
      $result = $path === ''
        ? NULL
        : self::rewritePropertyPath($path, $renameMap[$entityTypeId] ?? []);
      if ($result === NULL) {
        continue;
      }
      $rows[] = [
        'config' => $index->getConfigDependencyName(),
        'entity_type' => $entityTypeId,
        'location' => 'index.field_settings.' . $fieldId,
        'from' => $path,
        'to' => $result[1],
      ];
      if ($result[1] === NULL) {
        continue;
      }
      $settings[$fieldId]['property_path'] = $result[1];
      $changed = TRUE;
    }
    if ($write && $changed) {
      $rawBefore = $this->captureConfigState($index->getConfigDependencyName());
      $index->set('field_settings', $settings);
      try {
        $index->save();
      }
      catch (\Throwable $throwable) {
        $this->restoreObjectValues($index, $before);
        $this->restoreConfigState($index->getConfigDependencyName(), $rawBefore);
        throw $throwable;
      }
      $this->reportObjectChange($rows, $before, $index->toArray());
    }
    elseif ($changed) {
      $after = $before;
      $after['field_settings'] = $settings;
      $this->reportObjectChange($rows, $before, $after);
    }
    return $rows;
  }

  /**
   * Moves base field overrides onto the renamed field.
   *
   * An override is keyed by the field name in its ID as well as its
   * `field_name`, and both are immutable, so this is a create-and-delete rather
   * than a rename. The new one is cloned from the old one's exported values,
   * which is equivalent to building it with
   * BaseFieldOverride::createFromBaseFieldDefinition() and copying the
   * overridable properties across, and does not need the new base field to be
   * derivable before the values are assembled.
   *
   * The new override is saved before the old one is deleted: if the save fails
   * the site still has its override, which is the better of the two failures.
   */
  private function rewriteOverrides(array $renameMap, ?string $only, bool $write): array {
    if (!$this->entityTypeManager->hasDefinition('base_field_override')) {
      return [];
    }
    $rows = [];
    $overrides = $this->loadAll('base_field_override', $rows);
    $existing = [];
    foreach ($overrides as $candidate) {
      $existing[$candidate->id()] = $candidate;
    }
    foreach ($overrides as $override) {
      $entityTypeId = '';
      try {
        $entityTypeId = $override->getTargetEntityTypeId();
        if (!str_starts_with($entityTypeId, 'civicrm_')
          || ($only !== NULL && $entityTypeId !== $only)) {
          continue;
        }
        $field = $override->getName();
        $renames = $renameMap[$entityTypeId] ?? [];
        if (!array_key_exists($field, $renames)) {
          continue;
        }
        $target = $renames[$field];
        if ($target === NULL) {
          $rows[] = [
            'config' => $override->getConfigDependencyName(),
            'entity_type' => $entityTypeId,
            'location' => 'override',
            'from' => $field,
            'to' => $target,
          ];
          continue;
        }
        $values = $override->toArray();
        unset($values['uuid'], $values['dependencies'], $values['_core']);
        $values['id'] = $entityTypeId . '.' . $override->getTargetBundle() . '.' . $target;
        $values['field_name'] = $target;
        $destination = $existing[$values['id']] ?? NULL;
        if ($destination !== NULL && $destination !== $override) {
          $destinationValues = $destination->toArray();
          unset($destinationValues['uuid'], $destinationValues['dependencies'], $destinationValues['_core']);
          if ($destinationValues !== $values) {
            throw $this->collision($override, 'base field override ' . $values['id']);
          }
          $rows[] = [
            'config' => $override->getConfigDependencyName(),
            'entity_type' => $entityTypeId,
            'location' => 'override',
            'from' => $field,
            'to' => $target,
          ];
          if ($write) {
            $before = $this->captureConfigState($override->getConfigDependencyName());
            try {
              $this->deleteConfigObject($override->getConfigDependencyName());
            }
            catch (\Throwable $throwable) {
              $this->restoreConfigState($override->getConfigDependencyName(), $before);
              throw $throwable;
            }
          }
          continue;
        }
        if (!$write) {
          $rows[] = [
            'config' => $override->getConfigDependencyName(),
            'entity_type' => $entityTypeId,
            'location' => 'override',
            'from' => $field,
            'to' => $target,
          ];
          continue;
        }
        $rows[] = [
          'config' => $override->getConfigDependencyName(),
          'entity_type' => $entityTypeId,
          'location' => 'override',
          'from' => $field,
          'to' => $target,
        ];
        $sourceName = $override->getConfigDependencyName();
        $sourceBefore = $this->captureConfigState($sourceName);
        $destination = $this->entityTypeManager->getStorage('base_field_override')->create($values);
        $destinationName = $destination->getConfigDependencyName();
        $destinationBefore = $this->captureConfigState($destinationName);
        try {
          $destination->save();
          // The old override's base field no longer exists in the target
          // mode, and BaseFieldOverride::postDelete() hands that (NULL)
          // definition to the storage's onFieldDefinitionUpdate(), which is a
          // TypeError with no guard to reach for. Nothing needs notifying about
          // a field that is gone, so the configuration object is removed
          // directly and the field definition caches are cleared, which is all
          // the entity hook does.
          $this->deleteConfigObject($sourceName);
        }
        catch (\Throwable $throwable) {
          $this->restoreConfigState($destinationName, $destinationBefore);
          $this->restoreConfigState($sourceName, $sourceBefore);
          throw $throwable;
        }
      }
      catch (\Throwable $throwable) {
        $rows[] = $this->recordError($override, $entityTypeId, $throwable);
      }
    }
    return $rows;
  }

  /**
   * Removes a configuration object without running its entity hooks.
   *
   * Used for a base field override whose field no longer exists: its entity
   * delete hook would notify the storage about a NULL field definition.
   */
  protected function deleteConfigObject(string $name): void {
    $this->configFactory->getEditable($name)->delete();
    $this->configFactory->reset($name);
    $this->entityTypeManager->clearCachedDefinitions();
    $this->entityFieldManager->clearCachedFieldDefinitions();
  }

  /**
   * Renames component keys in every entity view and form display.
   */
  private function rewriteDisplays(array $renameMap, ?string $only, bool $write): array {
    $rows = [];
    foreach (['entity_view_display', 'entity_form_display'] as $type) {
      if (!$this->entityTypeManager->hasDefinition($type)) {
        continue;
      }
      foreach ($this->loadAll($type, $rows) as $display) {
        $entityTypeId = '';
        try {
          $entityTypeId = $display->getTargetEntityTypeId();
          if ($only !== NULL && $entityTypeId !== $only) {
            continue;
          }
          $renames = $renameMap[$entityTypeId] ?? [];
          if (!$renames) {
            continue;
          }
          $rows = array_merge($rows, $this->rewriteDisplay($display, $renames, $write));
        }
        catch (\Throwable $throwable) {
          $rows[] = $this->recordError($display, $entityTypeId, $throwable);
        }
      }
    }
    return $rows;
  }

  /**
   * Renames handler entries in every View.
   */
  private function rewriteViews(array $renameMap, ?string $only, bool $write): array {
    if (!$this->entityTypeManager->hasDefinition('view')) {
      return [];
    }
    $rows = [];
    foreach ($this->loadAll('view', $rows) as $view) {
      try {
        $rows = array_merge($rows, $this->rewriteView($view, $renameMap, $only, $write));
      }
      catch (\Throwable $throwable) {
        $rows[] = $this->recordError($view, '', $throwable);
      }
    }
    return $rows;
  }

  /**
   * Renames component keys in one display.
   */
  private function rewriteDisplay(object $display, array $renames, bool $write): array {
    $rows = [];
    $changed = FALSE;
    $before = $display->toArray();
    $after = $before;
    $projected = [];
    foreach (['content', 'hidden'] as $section) {
      foreach ($display->get($section) ?? [] as $field => $component) {
        $target = $renames[$field] ?? NULL;
        $key = array_key_exists($field, $renames) && $target !== NULL ? $target : $field;
        if (array_key_exists($key, $projected) && $projected[$key] !== $component) {
          throw $this->collision($display, 'display key ' . $key);
        }
        $projected[$key] = $component;
      }
    }
    foreach (['content', 'hidden'] as $section) {
      $components = $display->get($section) ?? [];
      $rebuilt = [];
      $sectionChanged = FALSE;
      foreach ($components as $field => $component) {
        if (!array_key_exists($field, $renames)) {
          $rebuilt[$field] = $component;
          continue;
        }
        $target = $renames[$field];
        $rows[] = [
          'config' => $display->getConfigDependencyName(),
          'entity_type' => $display->getTargetEntityTypeId(),
          'location' => $section,
          'from' => $field,
          'to' => $target,
        ];
        if ($target === NULL) {
          // No counterpart: leave it in place and let the operator decide.
          $rebuilt[$field] = $component;
          continue;
        }
        $rebuilt[$target] = $component;
        $sectionChanged = TRUE;
        $changed = TRUE;
      }
      if ($write && $sectionChanged) {
        $display->set($section, $rebuilt);
      }
      if ($sectionChanged) {
        $after[$section] = $rebuilt;
      }
    }
    if ($write && $changed) {
      $rawBefore = $this->captureConfigState($display->getConfigDependencyName());
      try {
        $display->save();
      }
      catch (\Throwable $throwable) {
        $this->restoreObjectValues($display, $before);
        $this->restoreConfigState($display->getConfigDependencyName(), $rawBefore);
        throw $throwable;
      }
      $this->reportObjectChange($rows, $before, $display->toArray());
    }
    elseif ($changed) {
      $this->reportObjectChange($rows, $before, $after);
    }
    return $rows;
  }

  /**
   * Renames handler entries in one view.
   *
   * Two passes. The first rewrites the handlers themselves and records how the
   * `fields` keys moved; the second applies that key map to the style plugin,
   * whose `columns`, `info`, `default` and `grouping` all address a field by
   * its handler key. The key map is collected across the whole view rather than
   * per display, because a display can override the style while inheriting the
   * fields it names.
   */
  private function rewriteView(object $view, array $renameMap, ?string $only, bool $write): array {
    $rows = [];
    $changed = FALSE;
    $before = $view->toArray();
    $displays = $view->get('display') ?? [];
    $keyMap = [];
    $keyTables = [];

    $this->assertViewHasNoCollisions($view, $renameMap, $only);

    foreach ($displays as $displayId => $display) {
      foreach (self::VIEWS_SECTIONS as $section) {
        $handlers = $display['display_options'][$section] ?? [];
        if (!$handlers) {
          continue;
        }
        $rebuilt = [];
        $sectionChanged = FALSE;
        foreach ($handlers as $key => $handler) {
          $table = $handler['table'] ?? $view->get('base_table');
          $field = (string) ($handler['field'] ?? '');
          $renames = $renameMap[$table] ?? [];
          $match = $field === '' ? NULL : $this->matchRename($field, $renames);
          if ($match === NULL || ($only !== NULL && $table !== $only)) {
            $rebuilt[$key] = $handler;
            continue;
          }
          [$old, $suffix] = $match;
          $target = $renames[$old];
          $location = $displayId . '.' . $section;
          $rows[] = [
            'config' => $view->getConfigDependencyName(),
            'entity_type' => $table,
            'location' => $location,
            'from' => $field,
            'to' => $target === NULL ? NULL : $target . $suffix,
          ];
          if ($target === NULL) {
            $rebuilt[$key] = $handler;
            continue;
          }
          $handler['field'] = $target . $suffix;
          $rows = array_merge(
            $rows,
            $this->rewriteHandlerReferences($handler, $renames, $view->getConfigDependencyName(), $table, $location),
          );
          // Views keys a handler by its field ID, and duplicate handlers get a
          // numeric suffix. Rename the key only when it is the bare field name,
          // so a deliberate `source_1` alias is not silently collapsed onto
          // another handler's key.
          $newKey = $key === $field ? $target . $suffix : $key;
          if ($newKey !== $key && $section === 'fields') {
            $keyMap[$key] = $newKey;
            $keyTables[$key] = $table;
          }
          $rebuilt[$newKey] = $handler;
          $sectionChanged = TRUE;
          $changed = TRUE;
        }
        if ($sectionChanged) {
          $displays[$displayId]['display_options'][$section] = $rebuilt;
        }
      }
    }

    if ($keyMap) {
      foreach (array_keys($displays) as $displayId) {
        $styleRows = $this->rewriteStyleOptions(
          $displays[$displayId],
          $keyMap,
          $keyTables,
          $view->getConfigDependencyName(),
          (string) $displayId,
          TRUE,
        );
        if ($styleRows) {
          $rows = array_merge($rows, $styleRows);
          $changed = TRUE;
        }
      }
    }

    if ($write && $changed) {
      $rawBefore = $this->captureConfigState($view->getConfigDependencyName());
      $view->set('display', $displays);
      try {
        $view->save();
      }
      catch (\Throwable $throwable) {
        $this->restoreObjectValues($view, $before);
        $this->restoreConfigState($view->getConfigDependencyName(), $rawBefore);
        throw $throwable;
      }
      $this->reportObjectChange($rows, $before, $view->toArray());
    }
    elseif ($changed) {
      $after = $before;
      $after['display'] = $displays;
      $this->reportObjectChange($rows, $before, $after);
    }
    return $rows;
  }

  /**
   * Prevents a View rewrite from overwriting an existing handler or style key.
   */
  private function assertViewHasNoCollisions(object $view, array $renameMap, ?string $only): void {
    $displays = $view->get('display') ?? [];
    $keyMap = [];
    foreach ($displays as $displayId => $display) {
      foreach (self::VIEWS_SECTIONS as $section) {
        $projected = [];
        foreach ($display['display_options'][$section] ?? [] as $key => $handler) {
          $table = $handler['table'] ?? $view->get('base_table');
          $field = (string) ($handler['field'] ?? '');
          $renames = $renameMap[$table] ?? [];
          $match = $field === '' ? NULL : $this->matchRename($field, $renames);
          $newKey = $key;
          if ($match !== NULL && ($only === NULL || $table === $only) && $renames[$match[0]] !== NULL) {
            $target = $renames[$match[0]] . $match[1];
            $handler['field'] = $target;
            $this->rewriteHandlerReferences($handler, $renames, '', $table, '');
            $newKey = $key === $field ? $target : $key;
            if ($section === 'fields' && $newKey !== $key) {
              $keyMap[$key] = $newKey;
            }
          }
          if (array_key_exists($newKey, $projected) && $projected[$newKey] !== $handler) {
            throw $this->collision($view, 'Views ' . $displayId . '.' . $section . ' key ' . $newKey);
          }
          $projected[$newKey] = $handler;
        }
      }
    }
    foreach ($displays as $displayId => $display) {
      $options = $display['display_options']['style']['options'] ?? [];
      foreach (['columns', 'info'] as $option) {
        if (!isset($options[$option]) || !is_array($options[$option])) {
          continue;
        }
        $projected = [];
        foreach ($options[$option] as $key => $value) {
          $newKey = $keyMap[(string) $key] ?? (string) $key;
          $newValue = $option === 'columns' && is_string($value) ? ($keyMap[$value] ?? $value) : $value;
          if (array_key_exists($newKey, $projected) && $projected[$newKey] !== $newValue) {
            throw $this->collision($view, 'Views ' . $displayId . '.style.' . $option . ' key ' . $newKey);
          }
          $projected[$newKey] = $newValue;
        }
      }
    }
  }

  /**
   * Builds the consistent error used for a lossy configuration rewrite.
   */
  private function collision(object $entity, string $destination): \RuntimeException {
    return new \RuntimeException('Configuration rewrite collision at ' . $destination . '.');
  }

  /**
   * Follows a handler's other references to the name that just changed.
   *
   * A Views handler names its field more than once. `entity_field` repeats it
   * for the entity-field handlers; a filter exposed to the visitor keeps the
   * name in `expose.identifier`, and the operator's own form element in
   * `expose.operator_id`, which is conventionally the identifier with `_op`
   * appended. Renaming `field` alone leaves an exposed filter whose URL
   * parameter still says `assignee_id` pointing at a handler that no longer
   * answers to it.
   *
   * Only reached for a handler whose own field matched, so an unrelated
   * handler that happens to expose a colliding identifier is left alone.
   *
   * @param array $handler
   *   The handler, modified in place.
   * @param array<string, string|null> $renames
   *   Old name => new name or NULL, for the handler's table.
   * @param string $config
   *   The View's configuration object name, for the rows.
   * @param string $table
   *   The Views table, which is the Drupal entity type ID.
   * @param string $location
   *   The `<display>.<section>` the handler is in, which the rows extend.
   *
   * @return array[]
   *   One row per additional reference rewritten.
   */
  private function rewriteHandlerReferences(array &$handler, array $renames, string $config, string $table, string $location): array {
    $rows = [];
    $row = static function (string $where, string $from, string $to) use ($config, $table, $location, &$rows): void {
      $rows[] = [
        'config' => $config,
        'entity_type' => $table,
        'location' => $location . '.' . $where,
        'from' => $from,
        'to' => $to,
      ];
    };

    $entityField = $handler['entity_field'] ?? NULL;
    if (is_string($entityField) && ($new = $this->renamed($entityField, $renames)) !== NULL) {
      $handler['entity_field'] = $new;
      $row('entity_field', $entityField, $new);
    }

    $identifier = $handler['expose']['identifier'] ?? NULL;
    if (is_string($identifier) && ($new = $this->renamed($identifier, $renames)) !== NULL) {
      $handler['expose']['identifier'] = $new;
      $row('expose.identifier', $identifier, $new);
    }

    $operator = $handler['expose']['operator_id'] ?? NULL;
    if (is_string($operator) && str_ends_with($operator, '_op')
      && ($new = $this->renamed(substr($operator, 0, -3), $renames)) !== NULL) {
      $handler['expose']['operator_id'] = $new . '_op';
      $row('expose.operator_id', $operator, $new . '_op');
    }

    return $rows;
  }

  /**
   * Returns the new spelling of a name, or NULL if it does not change.
   *
   * NULL covers both "not in the map" and "no counterpart", which are the same
   * answer here: leave the string alone.
   */
  private function renamed(string $name, array $renames): ?string {
    $match = $this->matchRename($name, $renames);
    if ($match === NULL || $renames[$match[0]] === NULL) {
      return NULL;
    }
    $new = $renames[$match[0]] . $match[1];
    return $new === $name ? NULL : $new;
  }

  /**
   * Applies a `fields` key map to one display's style plugin options.
   *
   * The table style addresses a field by its handler key in four places, and
   * `columns` does it on both sides of the pair: the key is the field, the
   * value is the field whose column it is merged into. A rename that stops at
   * the handler leaves a table whose columns name a handler that is gone, which
   * Views renders as an empty table rather than an error.
   *
   * `filter_groups` needs nothing: it is keyed by group ID, not by field.
   *
   * @param array $display
   *   The display, modified in place when $write.
   * @param array<string, string> $keyMap
   *   Old handler key => new handler key, from the `fields` section.
   * @param array<string, string> $keyTables
   *   Old handler key => the Views table it came from, for the rows.
   * @param string $config
   *   The View's configuration object name, for the rows.
   * @param string $displayId
   *   The display being rewritten, which the rows' location starts with.
   * @param bool $write
   *   TRUE to modify $display, FALSE to report only.
   *
   * @return array[]
   *   One row per changed reference.
   */
  private function rewriteStyleOptions(array &$display, array $keyMap, array $keyTables, string $config, string $displayId, bool $write): array {
    $options = $display['display_options']['style']['options'] ?? NULL;
    if (!is_array($options)) {
      return [];
    }
    $rows = [];
    $row = static function (string $where, string $from, string $to) use ($config, $keyTables, $displayId, &$rows): void {
      $rows[] = [
        'config' => $config,
        'entity_type' => $keyTables[$from] ?? '',
        'location' => $displayId . '.style.' . $where,
        'from' => $from,
        'to' => $to,
      ];
    };

    if (isset($options['columns']) && is_array($options['columns'])) {
      $rebuilt = [];
      foreach ($options['columns'] as $key => $value) {
        $newKey = $keyMap[(string) $key] ?? (string) $key;
        $newValue = is_string($value) ? ($keyMap[$value] ?? $value) : $value;
        if ($newKey !== (string) $key) {
          $row('columns', (string) $key, $newKey);
        }
        // The common case is a column mapped to itself, where the key and the
        // value are the same string; reporting that twice would only inflate
        // the count.
        if ($newValue !== $value && $value !== $key) {
          $row('columns', (string) $value, (string) $newValue);
        }
        $rebuilt[$newKey] = $newValue;
      }
      $options['columns'] = $rebuilt;
    }

    if (isset($options['info']) && is_array($options['info'])) {
      $rebuilt = [];
      foreach ($options['info'] as $key => $value) {
        $newKey = $keyMap[(string) $key] ?? (string) $key;
        if ($newKey !== (string) $key) {
          $row('info', (string) $key, $newKey);
        }
        $rebuilt[$newKey] = $value;
      }
      $options['info'] = $rebuilt;
    }

    if (isset($options['default']) && is_string($options['default'])
      && isset($keyMap[$options['default']])) {
      $row('default', $options['default'], $keyMap[$options['default']]);
      $options['default'] = $keyMap[$options['default']];
    }

    if (isset($options['grouping']) && is_array($options['grouping'])) {
      foreach ($options['grouping'] as $delta => $grouping) {
        $field = $grouping['field'] ?? NULL;
        if (is_string($field) && isset($keyMap[$field])) {
          $row('grouping', $field, $keyMap[$field]);
          $options['grouping'][$delta]['field'] = $keyMap[$field];
        }
      }
    }

    if ($write && $rows) {
      $display['display_options']['style']['options'] = $options;
    }
    return $rows;
  }

}
