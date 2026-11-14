<?php

namespace Drupal\civicrm_entity;

use Drupal\Core\Entity\Sql\TableMappingInterface;
use Drupal\civicrm_entity\Api\CiviEntityApiException;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\MultiRecordCustomValues;
use Drupal\civicrm_entity\CustomRecord\CustomRecordTableMapping;
use Drupal\civicrm_entity\Entity\CivicrmCustomRecord;
use Drupal\civicrm_entity\Entity\CivicrmEntity;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItem;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\filter\FilterFormatRepositoryInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Defines entity class for external CiviCRM entities.
 */
class CiviEntityStorage extends SqlContentEntityStorage implements LoggerAwareInterface {

  use LoggerAwareTrait;

  /**
   * The CiviCRM API.
   *
   * @var \Drupal\civicrm_entity\CiviCrmApiInterface
   */
  protected $civicrmApi;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The filter format repository.
   *
   * @var \Drupal\filter\FilterFormatRepositoryInterface
   */
  protected $filterFormatRepository;

  /**
   * Reads the values of multi-record custom fields.
   */
  protected MultiRecordCustomValues $multiRecordCustomValues;

  /**
   * The backend settings, among them whether CiviCRM checks permissions.
   */
  protected CiviEntityCapabilityRegistryInterface $capabilityRegistry;

  /**
   * The writes Drupal has in progress, by entity type.
   *
   * Drupal fires the entity hooks for a write it makes itself. CiviCRM then
   * reports the same write through its pre and post hooks, which name an
   * entity and an ID, and CiviCrmEventSubscriber builds or loads an entity of
   * its own from them, never the one Drupal is writing. So a forwarded hook
   * is recognised by entity type and ID instead, and the subscriber asks
   * before it loads anything:
   * - `ids`: the IDs Drupal is updating or deleting, with how many such
   *   writes of each are open.
   * - `creates`: one entry per create Drupal has open, innermost last:
   *   whether its pre hook has been seen, and the IDs of the new entities
   *   whose post hooks are held until the API call returns the ID of Drupal's
   *   own, with the tokens of the entities presaved for them.
   *
   * Static, so that a subscriber left on CiviCRM's dispatcher by an earlier
   * container, with that container's storage, still finds them.
   *
   * @var array<string, array{ids?: array<string, int>, creates?: list<array{pre: bool, held: string[], tokens: array<string, string>}>}>
   */
  protected static array $drupalWrites = [];

  /**
   * The param a forwarded pre hook adds to name the entity it presaved.
   *
   * CiviCRM passes its params to the pre hook by reference and the same
   * params to the post hook, so the token finds the presaved entity there,
   * whatever the record's fields.
   *
   * @see self::$civiWrites
   */
  public const WRITE_TOKEN = 'civicrm_entity_write_token';

  /**
   * How many presaved entities a type keeps for post hooks still to come.
   *
   * A write that fails after its pre hook never claims its entity. The
   * oldest are forgotten first.
   */
  private const CIVI_WRITES_LIMIT = 100;

  /**
   * Read-specification names a load never asks for, keyed for array_diff_key().
   *
   * API3 lists Contact.get's `group` and `tag` filters with the fields it
   * reads. They are not fields. Returning them joins the group, smart group
   * cache and tag tables for every contact loaded, and their values (group
   * IDs and tag names) only ever reached the entity as undeclared properties.
   * API4 calls its own `groups` and `tags`, which this does not affect.
   */
  public const array API3_GET_FILTERS = ['group' => TRUE, 'tag' => TRUE];

  /**
   * The entities presaved for CiviCRM's own writes, by entity type.
   *
   * CiviCRM's pre hook comes before it writes and its post hook after.
   * Presave runs in the pre hook, on an entity holding the values being
   * written, and what it changes goes back into CiviCRM's params. The entity
   * is kept here for the post hook, which saves its Drupal fields and fires
   * the insert or update hooks on it:
   * - `tokens`: each kept entity, by the token its pre hook put in the params.
   * - `ids`: the token kept for an update, by entity ID, for a post hook
   *   CiviCRM fires without params, as its contact form does.
   *
   * Static, as self::$drupalWrites is.
   *
   * @var array<string, array{tokens?: array<string, \Drupal\civicrm_entity\Entity\CivicrmEntity>, ids?: array<string, string>}>
   *
   * @see self::civiPreSave()
   * @see self::claimCiviWrite()
   */
  protected static array $civiWrites = [];

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->setLogger($container->get('logger.channel.civicrm_entity'));
    $instance->civicrmApi = $container->get('civicrm_entity.api');
    $instance->multiRecordCustomValues = $container->get('civicrm_entity.multi_record_custom_values');
    $instance->capabilityRegistry = $container->get('civicrm_entity.capability_registry');
    $instance->configFactory = $container->get('config.factory');
    $instance->filterFormatRepository = $container->get(FilterFormatRepositoryInterface::class);
    $instance->cacheBackend = $container->get('cache.civicrm_entity');
    return $instance;
  }

  /**
   * Gets the CiviCRM API.
   *
   * @return \Drupal\civicrm_entity\CiviCrmApiInterface
   *   The CiviCRM APi.
   */
  private function getCiviCrmApi() {
    return $this->civicrmApi;
  }

  /**
   * Gets the config factory.
   *
   * @return \Drupal\Core\Config\ConfigFactoryInterface
   *   The configuration factory service.
   */
  private function getConfigFactory() {
    return $this->configFactory;
  }

  /**
   * Initializes table name variables.
   */
  protected function initTableLayout() {
    $this->tableMapping = NULL;
    $this->revisionKey = NULL;
    $this->revisionTable = NULL;
    $this->dataTable = NULL;
    $this->revisionDataTable = NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function doDelete($entities) {
    /** @var \Drupal\Core\Entity\EntityInterface $entity */
    foreach ($entities as $entity) {
      try {
        $params['id'] = $entity->id();
        $this->duringDrupalWrite((string) $entity->id(), fn () => $this->getCiviCrmApi()->delete($this->entityType->get('civicrm_entity'), $params));
      }
      catch (\Exception $e) {
        throw $e;
      }
    }
    $this->doDeleteFieldItems($entities);
  }

  /**
   * {@inheritdoc}
   */
  protected function doDeleteFieldItems($entities) {
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $this->getTableMapping();

    foreach ($entities as $entity) {
      foreach ($this->entityFieldManager->getFieldDefinitions($entity->getEntityTypeId(), $entity->bundle()) as $field_definition) {
        $storage_definition = $field_definition->getFieldStorageDefinition();
        if (!$table_mapping->requiresDedicatedTableStorage($storage_definition)) {
          continue;
        }
        $table_name = $table_mapping->getDedicatedDataTableName($storage_definition);
        $this->database->delete($table_name)
          ->condition('entity_id', $entity->id())
          ->execute();
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function doSave($id, EntityInterface $entity): bool|int {
    /** @var \Drupal\civicrm_entity\Entity\CivicrmEntity $entity */
    $return = $entity->isNew() ? SAVED_NEW : SAVED_UPDATED;

    $params = $entity->civicrmApiNormalize();
    $non_base_fields = $this->nonBaseFieldNames($entity);

    $save = fn () => $this->getCiviCrmApi()->save($this->entityType->get('civicrm_entity'), $params);
    $result = $entity->isNew()
      ? $this->duringDrupalCreate($save)
      : $this->duringDrupalWrite((string) $entity->id(), $save);
    if ($entity->isNew()) {
      $entity->{$this->idKey} = (string) $result['id'];
    }
    $this->refreshFromCivicrm($entity);
    $this->doSaveFieldItems($entity, $non_base_fields);

    return $return;
  }

  /**
   * {@inheritdoc}
   *
   * @throws \Drupal\Core\Entity\Sql\SqlContentEntityStorageException
   */
  protected function doLoadMultiple(?array $ids = NULL): array {
    // loadMultiple(NULL) means every entity. Resolve the IDs and fall through
    // so that cached entities are reused the same way as for a keyed load.
    if ($ids === NULL) {
      $civicrm_entity_name = $this->entityType->get('civicrm_entity');
      try {
        $all = $this->getCiviCrmApi()->get($civicrm_entity_name, [
          'return' => ['id'],
          'options' => ['limit' => 0],
        ]);
      }
      catch (\Throwable $exception) {
        if (CiviEntityApiException::isUnauthorizedThrowable($exception)) {
          return [];
        }
        throw new EntityStorageException("Unable to enumerate $civicrm_entity_name entities from CiviCRM.", 0, $exception);
      }
      $ids = array_keys($all);
    }

    $ids = $this->cleanIds($ids);
    if (empty($ids)) {
      return [];
    }

    $entities = $this->getFromPersistentCache($ids);
    if (!empty($ids)) {
      $fetched = $this->loadFromCivicrm($ids);
      $this->setPersistentCache($fetched);
      $entities += $fetched;
    }

    return $entities;
  }

  /**
   * {@inheritdoc}
   *
   * Not while CiviCRM checks permissions: what loads then is what the current
   * user may see, and the persistent cache is everyone's.
   */
  protected function getFromPersistentCache(?array &$ids = NULL): array {
    return $this->capabilityRegistry->checkPermissions() ? [] : parent::getFromPersistentCache($ids);
  }

  /**
   * {@inheritdoc}
   *
   * @see self::getFromPersistentCache()
   */
  protected function setPersistentCache($entities): void {
    if (!$this->capabilityRegistry->checkPermissions()) {
      parent::setPersistentCache($entities);
    }
  }

  /**
   * Fetches entities from CiviCRM by ID.
   *
   * @return \Drupal\civicrm_entity\Entity\CivicrmEntity[]
   *   The entities, keyed by ID.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  protected function loadFromCivicrm(array $ids): array {
    $civicrm_entity_name = $this->entityType->get('civicrm_entity');

    // An entity whose provider is disabled, or which the backend cannot
    // describe, yields no metadata; read it unrestricted rather than fail.
    try {
      $fields = $this->getCiviCrmApi()->getFields($civicrm_entity_name);
    }
    catch (\Throwable $exception) {
      throw new EntityStorageException("Unable to retrieve fields for $civicrm_entity_name entities from CiviCRM.", 0, $exception);
    }
    $fields = is_array($fields) ? $fields : [];

    $options = [
      'id' => ['IN' => $ids],
      'options' => ['limit' => 0],
    ];
    // Multi-record custom fields are not a column of the entity; they are
    // read from the records below. Only the definitions decide which fields
    // those are, so `api3`, which defines none, reads exactly as before.
    $multi_record_fields = $this->getMultiRecordFieldDefinitions();
    // The participant API rejects an explicit return list.
    if ($fields && $civicrm_entity_name !== 'participant') {
      $options['return'] = array_keys(array_diff_key($fields, $multi_record_fields, self::API3_GET_FILTERS));
    }

    try {
      $records = $this->getCiviCrmApi()->get($civicrm_entity_name, $options);
    }
    catch (\Throwable $exception) {
      // With CiviCRM checking permissions, a refused read means the current
      // user may not see these entities: none load, as when they do not exist.
      if (CiviEntityApiException::isUnauthorizedThrowable($exception)) {
        return [];
      }
      throw new EntityStorageException("Unable to retrieve $civicrm_entity_name entities from CiviCRM.", 0, $exception);
    }
    $multi_record_values = $multi_record_fields && $records
      ? $this->multiRecordCustomValues->load($civicrm_entity_name, $ids)
      : [];

    $entities = [];
    foreach ($records as $record) {
      if ($civicrm_entity_name === 'participant') {
        $record = $this->stripParticipantPrefixes($record);
      }

      $aliased = [];
      foreach ($fields as $name => $field) {
        if (isset($record[$name])) {
          $aliased[$field['name']] = $record[$name];
        }
      }

      // Every multi-record field gets a value, an empty list included, so no
      // entity computes its own.
      foreach ($multi_record_fields as $name => $definition) {
        $record[$name] = $this->prepareMultiRecordItems($definition, $multi_record_values[(int) ($record['id'] ?? 0)][$name] ?? []);
        unset($aliased[$name]);
      }

      $entity = $this->prepareLoadedEntity($record + $aliased);
      $entities[$entity->id()] = $entity;
    }

    return $entities;
  }

  /**
   * The entity type's multi-record custom fields, keyed by name.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface[]
   *   The base fields carrying the multi-record contract.
   *
   * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::applyMultiRecordContract()
   */
  private function getMultiRecordFieldDefinitions(): array {
    return array_filter(
      $this->entityFieldManager->getBaseFieldDefinitions($this->entityTypeId),
      static fn(FieldDefinitionInterface $definition): bool => (bool) $definition->getSetting('civicrm_entity_multi_record_group'),
    );
  }

  /**
   * Reads one multi-record custom field of a loaded entity.
   *
   * The computed item list's fallback, for an entity that did not come
   * through loadFromCivicrm(), which sets these values for the whole load.
   *
   * @return array
   *   Item values, ready for the field.
   *
   * @see \Drupal\civicrm_entity\Plugin\Field\MultiRecordCustomItemListTrait
   */
  public function loadMultiRecordFieldValues(ContentEntityInterface $entity, string $field_name): array {
    $values = $this->multiRecordCustomValues->load($this->entityType->get('civicrm_entity'), [$entity->id()]);
    return $this->prepareMultiRecordItems($entity->getFieldDefinition($field_name), $values[(int) $entity->id()][$field_name] ?? []);
  }

  /**
   * Converts a multi-record custom field's values from CiviCRM to Drupal.
   *
   * The same conversions initFieldValues() applies to the entity's own
   * fields, which skips these: dates to UTC, money cleaned, long text given
   * the configured format. Applied here, once, so the bulk load and the
   * computed fallback produce the same items.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The field.
   * @param array $values
   *   Values as CiviCRM returns them, one per delta.
   *
   * @return array
   *   Item values.
   */
  private function prepareMultiRecordItems(FieldDefinitionInterface $definition, array $values): array {
    $metadata = $definition->getSetting('civicrm_entity_field_metadata') ?: [];
    $data_type = $metadata['data_type'] ?? NULL;
    $items = [];
    foreach ($values as $value) {
      if ($definition->getType() === 'datetime') {
        if ($value === 'null') {
          continue;
        }
        $value = is_numeric($value)
          ? (new \DateTime())->setTimestamp((int) $value)->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT)
          : $this->civicrmDateToUtc($definition, (string) $value);
      }
      elseif ($definition->getType() === 'text_long') {
        $value = [
          'value' => $value,
          'format' => $this->getConfigFactory()->get('civicrm_entity.settings')->get('filter_format')
            ?: $this->filterFormatRepository->getFallbackFormatId(),
        ];
      }
      elseif (in_array($data_type, ['Float', 'Money'], TRUE)) {
        $value = \CRM_Utils_Rule::cleanMoney($value);
      }
      $items[] = $value;
    }
    return $items;
  }

  /**
   * Converts a CiviCRM date or date-time value to Drupal's UTC storage form.
   *
   * CiviCRM stores a date-time in the site's timezone; Drupal stores UTC. A
   * date alone has no timezone and only changes format.
   */
  private function civicrmDateToUtc(FieldDefinitionInterface $definition, string $value): string {
    $datetime_format = $definition->getSetting('datetime_type') === DateTimeItem::DATETIME_TYPE_DATE ? DateTimeItemInterface::DATE_STORAGE_FORMAT : DateTimeItemInterface::DATETIME_STORAGE_FORMAT;
    $default_timezone = $definition->getSetting('datetime_type') === DateTimeItem::DATETIME_TYPE_DATE ? DateTimeItemInterface::STORAGE_TIMEZONE : $this->getConfigFactory()->get('system.date')->get('timezone.default') ?? date_default_timezone_get();
    return (new \DateTime($value, new \DateTimeZone($default_timezone)))->setTimezone(new \DateTimeZone('UTC'))->format($datetime_format);
  }

  /**
   * Drops the participant_ prefix the participant API adds to its own fields.
   */
  private function stripParticipantPrefixes(array $record): array {
    $values = [];
    foreach ($record as $key => $value) {
      $values[str_starts_with($key, 'participant_') ? substr($key, strlen('participant_')) : $key] = $value;
    }

    return $values;
  }

  /**
   * Prepares a loaded entity.
   *
   * @param array $civicrm_entity
   *   The entity data.
   *
   * @return \Drupal\civicrm_entity\Entity\CivicrmEntity
   *   The prepared entity.
   *
   * @throws \Drupal\Core\Entity\Sql\SqlContentEntityStorageException
   */
  protected function prepareLoadedEntity(array $civicrm_entity) {
    $this->loadFromDedicatedTables($civicrm_entity);
    $bundle = FALSE;
    if ($this->bundleKey) {
      $bundle_property = $this->entityType->get('civicrm_bundle_property');
      if (!isset($civicrm_entity[$bundle_property])) {
        throw new EntityStorageException('Missing bundle for entity type ' . $this->entityTypeId);
      }
      $bundle_value = $civicrm_entity[$bundle_property];
      $options = $this->civicrmApi->getOptions($this->entityType->get('civicrm_entity'), $bundle_property);
      $bundle = $options[$bundle_value];

      $transliteration = \Drupal::transliteration();
      $bundle = SupportedEntities::optionToMachineName($bundle, $transliteration);
    }
    $entity_class = $this->getEntityClass();
    $entity = new $entity_class([], $this->entityTypeId, $bundle);
    // Use initFieldValues to fix CiviCRM data array to Drupal.
    $this->initFieldValues($entity, $civicrm_entity);
    if ($entity instanceof CivicrmEntity) {
      $entity->markLoadedFromCivicrm();
    }
    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  protected function getQueryServiceName(): string {
    return 'entity.query.civicrm_entity';
  }

  /**
   * {@inheritdoc}
   *
   * @throws \Drupal\Core\Entity\Sql\SqlContentEntityStorageException
   */
  public function countFieldData($storage_definition, $as_bool = FALSE): bool|int {
    // The table mapping contains stale data during a request when a field
    // storage definition is added, so bypass the internal storage definitions
    // and fetch the table mapping using the passed in storage definition.
    // @todo Fix this in https://www.drupal.org/node/2705205.
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $this->getTableMapping();

    if ($table_mapping->requiresDedicatedTableStorage($storage_definition)) {
      $is_deleted = $storage_definition instanceof FieldStorageConfigInterface && $storage_definition->isDeleted();
      $table_name = $table_mapping->getDedicatedDataTableName($storage_definition, $is_deleted);
      $query = $this->database->select($table_name, 't');
      $or = $query->orConditionGroup();
      foreach ($storage_definition->getColumns() as $column_name => $data) {
        $or->isNotNull($table_mapping->getFieldColumnName($storage_definition, $column_name));
      }
      $query->condition($or);
      if (!$as_bool) {
        $query
          ->fields('t', ['entity_id'])
          ->distinct(TRUE);
      }
    }

    // @todo Find a way to count field data also for fields having custom
    //   storage. See https://www.drupal.org/node/2337753.
    $count = 0;
    if (isset($query)) {
      // If we are performing the query just to check if the field has data
      // limit the number of rows.
      if ($as_bool) {
        $query
          ->range(0, 1)
          ->addExpression('1');
      }
      else {
        // Otherwise count the number of rows.
        $query = $query->countQuery();
      }
      $count = $query->execute()->fetchField();
    }
    return $as_bool ? (bool) $count : (int) $count;
  }

  /**
   * {@inheritdoc}
   */
  public function hasData(): bool {
    if (($component = $this->entityType->get('component')) !== NULL) {
      $components = $this->getCiviCrmApi()->getValue('Setting', ['name' => 'enable_components']);
      return !in_array($component, $components) ? FALSE :
        $this->getCiviCrmApi()->getCount($this->entityType->get('civicrm_entity')) > 0;
    }
    else {
      $enabled_components_as_entity = $this->getConfigFactory()->get('civicrm_entity.settings')->get('enabled_entity_types');
      $component = $this->entityType->get('civicrm_entity');
      return !in_array($component, $enabled_components_as_entity) ? FALSE :
        $this->getCiviCrmApi()->getCount($this->entityType->get('civicrm_entity')) > 0;
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function doLoadRevisionFieldItems($revision_id) {}

  /**
   * {@inheritdoc}
   */
  protected function doSaveFieldItems(ContentEntityInterface $entity, array $names = []) {
    $update = !$entity->isNew();
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $this->getTableMapping();
    $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($this->entityTypeId);
    $dedicated_table_fields = [];

    // Collect the name of fields to be written in dedicated tables and check
    // whether shared table records need to be updated.
    foreach ($names as $name) {
      $storage_definition = $storage_definitions[$name];
      if ($table_mapping->requiresDedicatedTableStorage($storage_definition)) {
        $dedicated_table_fields[] = $name;
      }
    }

    // Update dedicated table records if necessary.
    if ($dedicated_table_fields) {
      $names = is_array($dedicated_table_fields) ? $dedicated_table_fields : [];
      $this->saveToDedicatedTables($entity, $update, $names);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function doDeleteRevisionFieldItems(ContentEntityInterface $revision) {}

  /**
   * {@inheritdoc}
   */
  public function onFieldStorageDefinitionCreate(FieldStorageDefinitionInterface $storage_definition) {
    $this->wrapSchemaException(function () use ($storage_definition) {
      $this->getStorageSchema()->onFieldStorageDefinitionCreate($storage_definition);
    });
  }

  /**
   * {@inheritdoc}
   */
  public function onFieldStorageDefinitionDelete(FieldStorageDefinitionInterface $storage_definition) {
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $this->getTableMapping(
      $this->entityFieldManager->getActiveFieldStorageDefinitions($this->entityType->id())
    );

    if ($storage_definition instanceof FieldStorageConfigInterface && $table_mapping->requiresDedicatedTableStorage($storage_definition)) {
      // Mark all data associated with the field for deletion.
      $table = $table_mapping->getDedicatedDataTableName($storage_definition);
      $this->database->update($table)
        ->fields(['deleted' => 1])
        ->execute();
    }

    // Update the field schema.
    $this->wrapSchemaException(function () use ($storage_definition) {
      $this->getStorageSchema()->onFieldStorageDefinitionDelete($storage_definition);
    });
  }

  /**
   * {@inheritdoc}
   *
   * Provide any additional processing of values from CiviCRM API.
   */
  protected function initFieldValues(ContentEntityInterface $entity, array $values = [], array $field_names = []) {
    parent::initFieldValues($entity, $values, $field_names);
    $civicrm_entity_settings = $this->getConfigFactory()->get('civicrm_entity.settings');
    $field_definitions = $entity->getFieldDefinitions();
    foreach ($field_definitions as $definition) {
      if ($definition->getType() == 'metatag_computed') {
        continue;
      }
      // Already converted by prepareMultiRecordItems().
      if ($definition->getSetting('civicrm_entity_multi_record_group')) {
        continue;
      }

      if ($definition->getName() == 'path' && (!$entity->hasLinkTemplate('canonical') || !$entity->hasLinkTemplate('edit-form'))) {
        continue;
      }

      $items = $entity->get($definition->getName());
      if ($items->isEmpty()) {
        continue;
      }
      $main_property_name = $definition->getFieldStorageDefinition()->getMainPropertyName();

      // Set a default format for text fields.
      if ($definition->getType() === 'text_long') {
        $filter_format = $civicrm_entity_settings->get('filter_format')
          ?: $this->filterFormatRepository->getFallbackFormatId();

        $item_values = $items->getValue();
        foreach ($item_values as $delta => $item) {
          $item_values[$delta]['format'] = $filter_format;
        }
        $items->setValue($item_values);
      }
      // Fix DateTime values for Drupal format.
      elseif ($definition->getType() === 'datetime') {
        $item_values = $items->getValue();
        foreach ($item_values as $delta => $item) {
          // On Contribution entities, there are dates sometimes set to the
          // string value of 'null'.
          if ($item[$main_property_name] === 'null') {
            $item_values[$delta][$main_property_name] = NULL;
          }
          // The form CiviCRM gives a date it is about to write, as its pre
          // hook passes it: YmdHis. Read as a number, it is no timestamp.
          elseif (is_string($item[$main_property_name]) && preg_match('/^\d{14}$/', $item[$main_property_name])) {
            $date = \DateTime::createFromFormat('YmdHis', $item[$main_property_name]);
            $item_values[$delta][$main_property_name] = $date && (int) $item[$main_property_name] !== 0
              ? $this->civicrmDateToUtc($definition, $date->format('Y-m-d H:i:s'))
              : NULL;
          }
          // Handle if the value provided is a timestamp.
          // @note: This only occurred during test migrations.
          elseif (is_numeric($item[$main_property_name])) {
            $item_values[$delta][$main_property_name] = (new \DateTime())->setTimestamp($item[$main_property_name])->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT);
          }
          else {
            $item_values[$delta][$main_property_name] = $this->civicrmDateToUtc($definition, (string) $item[$main_property_name]);
          }
        }
        $items->setValue($item_values);
      }
    }

    // Handle special cases for field definitions.
    foreach ($field_definitions as $definition) {
      if ($definition->getSetting('civicrm_entity_multi_record_group')) {
        continue;
      }
      $data_types = ['Float', 'Money'];
      if (($field_metadata = $definition->getSetting('civicrm_entity_field_metadata')) && isset($field_metadata['custom_group_id']) && in_array($field_metadata['data_type'], $data_types)) {
        $items = $entity->get($definition->getName());
        $item_values = $items->getValue();
        if (!empty($item_values)) {
          $ret = [];
          foreach ($item_values as $value) {
            $v = \CRM_Utils_Rule::cleanMoney($value['value']);
            $ret[] = ['value' => $v];
          }
          if (!empty($ret)) {
            $items->setValue($ret);
          }
        }
      }
      elseif (($field_metadata = $definition->getSetting('civicrm_entity_field_metadata')) && isset($field_metadata['custom_group_id']) && $field_metadata['data_type'] === 'File') {
        $items = $entity->get($definition->getName());
        $item_values = $items->getValue();

        if (!empty($item_values)) {
          $ret = [];
          foreach ($item_values as $value) {
            if (!isset($value['fid'])) {
              continue;
            }

            $ret[] = ['value' => $value['fid']];
          }

          if (!empty($ret)) {
            $items->setValue($ret);
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getTableMapping(?array $storage_definitions = NULL): TableMappingInterface {
    $table_mapping = $this->tableMapping;

    if ($table_mapping) {
      return $table_mapping;
    }

    // A multi-record group's records sit in its civicrm_value_* table, whose
    // columns CiviCRM names, not Drupal.
    $table_mapping_class = $this->entityType->get('civicrm_custom_record') ? CustomRecordTableMapping::class : DefaultTableMapping::class;
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions($this->entityTypeId);
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping|\Drupal\Core\Entity\Sql\TemporaryTableMapping $table_mapping */
    $table_mapping = new $table_mapping_class($this->entityType, $definitions);

    // Add dedicated tables.
    $dedicated_table_definitions = array_filter($definitions, function (FieldStorageDefinitionInterface $definition) use ($table_mapping) {
      return $table_mapping->requiresDedicatedTableStorage($definition);
    });
    $extra_columns = [
      'bundle',
      'deleted',
      'entity_id',
      'revision_id',
      'langcode',
      'delta',
    ];
    foreach ($dedicated_table_definitions as $field_name => $definition) {
      $tables = [$table_mapping->getDedicatedDataTableName($definition)];
      foreach ($tables as $table_name) {
        $table_mapping->setFieldNames($table_name, [$field_name]);
        $table_mapping->setExtraColumns($table_name, $extra_columns);
      }
    }
    $this->tableMapping = $table_mapping;
    return $table_mapping;
  }

  /**
   * Loads values of fields stored in dedicated tables for a group of entities.
   *
   * @param array &$values
   *   An array of values keyed by entity ID.
   *   defaults to FALSE.
   * @param bool $load_from_revision
   *   Boolean to load from revision.
   * @param array &$translations
   *   List of translations, keyed on the entity ID.
   *
   * @throws \Drupal\Core\Entity\Sql\SqlContentEntityStorageException
   */
  protected function loadFromDedicatedTables(array &$values, $load_from_revision = FALSE, &$translations = []) {
    if (empty($values)) {
      return;
    }

    // Collect impacted fields.
    $storage_definitions = [];
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $this->getTableMapping();

    $definitions = $this->entityFieldManager->getFieldDefinitions($this->entityTypeId, $this->entityTypeId);
    foreach ($definitions as $field_name => $field_definition) {
      $storage_definition = $field_definition->getFieldStorageDefinition();
      if ($table_mapping->requiresDedicatedTableStorage($storage_definition)) {
        $storage_definitions[$field_name] = $storage_definition;
      }
    }

    // Load field data.
    $langcodes = array_keys($this->languageManager->getLanguages(LanguageInterface::STATE_ALL));
    foreach ($storage_definitions as $field_name => $storage_definition) {
      $table = $table_mapping->getDedicatedDataTableName($storage_definition);

      // Ensure that only values having valid languages are retrieved. Since we
      // are loading values for multiple entities, we cannot limit the query to
      // the available translations.
      $results = $this->database->select($table, 't')
        ->fields('t')
        ->condition('entity_id', [$values[$this->getEntityType()->getKey('id')]], 'IN')
        ->condition('deleted', 0)
        ->condition('langcode', $langcodes, 'IN')
        ->orderBy('delta')
        ->execute();

      foreach ($results as $row) {
        if (!isset($values[$field_name])) {
          $values[$field_name] = [];
        }

        if ($storage_definition->getCardinality() == FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED || count($values[$field_name]) < $storage_definition->getCardinality()) {
          $item = [];
          // For each column declared by the field, populate the item from the
          // prefixed database column.
          foreach ($storage_definition->getColumns() as $column => $attributes) {
            $column_name = $table_mapping->getFieldColumnName($storage_definition, $column);
            // Unserialize the value if specified in the column schema.
            $item[$column] = (!empty($attributes['serialize'])) ? unserialize($row->$column_name) : $row->$column_name;
          }

          // Add the item to the field values for the entity.
          $values[$field_name][] = $item;
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function requiresEntityStorageSchemaChanges(EntityTypeInterface $entity_type, EntityTypeInterface $original): bool {
    // The entity base table is managed by CiviCRM.
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function requiresEntityDataMigration(EntityTypeInterface $entity_type, EntityTypeInterface $original): bool {
    // The entity base table is managed by CiviCRM.
    return FALSE;
  }

  /**
   * Saves values of fields that use dedicated tables.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param bool $update
   *   TRUE if the entity is being updated, FALSE if it is being inserted.
   * @param string[] $names
   *   (optional) The names of the fields to be stored. Defaults to all the
   *   available fields.
   *
   * @throws \Drupal\Core\Entity\Sql\SqlContentEntityStorageException
   */
  protected function saveToDedicatedTables(ContentEntityInterface $entity, $update = TRUE, $names = []) {
    $vid = $entity->getRevisionId();
    $id = $entity->id();
    $bundle = $entity->bundle();
    $entity_type = $entity->getEntityTypeId();
    $default_langcode = $entity->getUntranslated()->language()->getId();
    $translation_langcodes = array_keys($entity->getTranslationLanguages());
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $this->getTableMapping();

    if (!isset($vid)) {
      $vid = $id;
    }

    $original = $entity->getOriginal();

    // Determine which fields should be actually stored.
    $definitions = $this->entityFieldManager->getFieldDefinitions($entity_type, $bundle);
    if ($names) {
      $definitions = array_intersect_key($definitions, array_flip($names));
    }

    foreach ($definitions as $field_name => $field_definition) {
      $storage_definition = $field_definition->getFieldStorageDefinition();
      if (!$table_mapping->requiresDedicatedTableStorage($storage_definition)) {
        continue;
      }

      // When updating an existing revision, keep the existing records if the
      // field values did not change.
      if (!$entity->isNewRevision() && $original && !$this->hasFieldValueChanged($field_definition, $entity, $original)) {
        continue;
      }

      $table_name = $table_mapping->getDedicatedDataTableName($storage_definition);
      $revision_name = $table_mapping->getDedicatedRevisionTableName($storage_definition);

      // Delete and insert, rather than update, in case a value was added.
      if ($update) {
        // Only overwrite the field's base table if saving the default revision
        // of an entity.
        if ($entity->isDefaultRevision()) {
          $this->database->delete($table_name)
            ->condition('entity_id', $id)
            ->execute();
        }
        if ($this->entityType->isRevisionable()) {
          $this->database->delete($revision_name)
            ->condition('entity_id', $id)
            ->condition('revision_id', $vid)
            ->execute();
        }
      }

      // Prepare the multi-insert query.
      $do_insert = FALSE;
      $columns = ['entity_id', 'revision_id', 'bundle', 'delta', 'langcode'];
      foreach ($storage_definition->getColumns() as $column => $attributes) {
        $columns[] = $table_mapping->getFieldColumnName($storage_definition, $column);
      }
      $query = $this->database->insert($table_name)->fields($columns);
      if ($this->entityType->isRevisionable()) {
        $revision_query = $this->database->insert($revision_name)->fields($columns);
      }

      $langcodes = $field_definition->isTranslatable() ? $translation_langcodes : [$default_langcode];
      foreach ($langcodes as $langcode) {
        $delta_count = 0;
        $items = $entity->getTranslation($langcode)->get($field_name);
        $items->filterEmptyItems();
        foreach ($items as $delta => $item) {
          // We now know we have something to insert.
          $do_insert = TRUE;
          $record = [
            'entity_id' => $id,
            'revision_id' => $vid,
            'bundle' => $bundle,
            'delta' => $delta,
            'langcode' => $langcode,
          ];
          foreach ($storage_definition->getColumns() as $column => $attributes) {
            $column_name = $table_mapping->getFieldColumnName($storage_definition, $column);
            // Serialize the value if specified in the column schema.
            $value = $item->$column;
            if (!empty($attributes['serialize'])) {
              $value = serialize($value);
            }
            $record[$column_name] = SqlContentEntityStorageSchema::castValue($attributes, $value);
          }
          $query->values($record);
          if ($this->entityType->isRevisionable() && isset($revision_query)) {
            $revision_query->values($record);
          }

          if ($storage_definition->getCardinality() != FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED && ++$delta_count == $storage_definition->getCardinality()) {
            break;
          }
        }
      }

      // Execute the query if we have values to insert.
      if ($do_insert) {
        // Only overwrite the field's base table if saving the default revision
        // of an entity.
        if ($entity->isDefaultRevision()) {
          $query->execute();
        }
        if ($this->entityType->isRevisionable() && isset($revision_query)) {
          $revision_query->execute();
        }
      }
    }
  }

  /**
   * Allows CiviCRM hook to invoke presave.
   *
   * Given CiviCRM's params, the write is presaved as Drupal presaves its own:
   * an update's params are applied to the stored entity first, so presave
   * sees the values being written; what presave changes is written back into
   * the params, which CiviCRM reads again after its pre hook; and the entity
   * is kept for the post hook, which saves its Drupal fields.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to save: one built from a create's params, or the stored one
   *   of an update, with its original set.
   * @param array|null $params
   *   CiviCRM's params for the write of one record, by reference, or NULL to
   *   only fire the hooks.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity identifier is invalid.
   *
   * @see \Drupal\Core\Entity\ContentEntityStorageBase::doPreSave
   * @see self::claimCiviWrite()
   */
  public function civiPreSave(EntityInterface $entity, ?array &$params = NULL) {
    if ($this->isDrupalWritingRecord($entity) || $this->isDrupalWriting($entity) || $this->claimDrupalCreate($entity)) {
      return;
    }
    if ($params === NULL || !$entity instanceof CivicrmEntity) {
      $this->doPreSave($entity);
      return;
    }
    if (!$entity->isNew()) {
      $this->applyCivicrmParams($entity, $params);
    }
    $before = $this->writableValues($entity);
    $this->doPreSave($entity);
    $this->writeBack($entity, $before, $params);
    $this->keepCiviWrite($entity, $params);
  }

  /**
   * Takes the entity presaved for one of CiviCRM's writes, once it is made.
   *
   * A created entity gets its ID. What CiviCRM stored is copied back, as for
   * Drupal's own save, and the Drupal fields, which CiviCRM knows nothing of,
   * are saved.
   *
   * @param int|string $id
   *   The ID CiviCRM's post hook names.
   * @param bool $update
   *   Whether the write updated an existing entity.
   * @param mixed $params
   *   The params CiviCRM's post hook passes, if any.
   *
   * @return \Drupal\civicrm_entity\Entity\CivicrmEntity|null
   *   The entity, ready for the insert or update hooks with its original
   *   still set, or NULL if none was kept for the write or its record is
   *   gone.
   *
   * @see self::civiPreSave()
   */
  public function claimCiviWrite(int|string $id, bool $update, mixed $params = NULL): ?CivicrmEntity {
    $kept = self::$civiWrites[$this->entityTypeId] ?? [];
    if (is_array($params)) {
      // Params without a token belong to a write that kept nothing.
      $token = is_string($params[self::WRITE_TOKEN] ?? NULL) ? $params[self::WRITE_TOKEN] : NULL;
    }
    else {
      $token = $update ? ($kept['ids'][(string) $id] ?? NULL) : NULL;
    }
    $entity = $token === NULL ? NULL : ($kept['tokens'][$token] ?? NULL);
    // A created entity has no ID yet; an updated one must be this one.
    if (!$entity || ($update ? $entity->isNew() || (string) $entity->id() !== (string) $id : !$entity->isNew())) {
      return NULL;
    }
    $this->forgetCiviWrite($token);
    if (!$update) {
      $entity->{$this->idKey} = (string) $id;
      // Saved as new, as is Drupal's own create, until the post-save hooks.
      $entity->enforceIsNew();
    }
    if (!$this->refreshFromCivicrm($entity)) {
      return NULL;
    }
    $this->doSaveFieldItems($entity, $this->nonBaseFieldNames($entity));
    return $entity;
  }

  /**
   * Applies the params of CiviCRM's update to the stored entity.
   *
   * They are converted as a create's params are, by building an entity from
   * them, and only the fields they name change. A value that is not a field
   * value, such as a contact form's email blocks, is left out.
   */
  private function applyCivicrmParams(CivicrmEntity $entity, array $params): void {
    $values = [];
    $cleared = [];
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      $storage_definition = $definition->getFieldStorageDefinition();
      if ($name === $this->idKey || $definition->isComputed() || !$storage_definition->isBaseField()
        || $definition->getSetting('civicrm_entity_multi_record_group')
        || !$this->civicrmParamValue($definition, $params, $value)) {
        continue;
      }
      if ($value === NULL || $value === '' || $value === 'null' || $value === []) {
        $cleared[] = $name;
        continue;
      }
      $serialize = (int) $storage_definition->getSetting('civicrm_entity_serialize');
      if (is_string($value) && $serialize) {
        // A single associative value stays CiviCRM's to read.
        if ($storage_definition->getCardinality() === 1) {
          continue;
        }
        $value = \CRM_Core_DAO::unSerializeField($value, $serialize);
      }
      if (is_array($value) && (!array_is_list($value) || array_filter($value, 'is_array'))) {
        continue;
      }
      $values[$name] = $value;
    }
    if ($values) {
      $converted = $this->doCreate($values + ($this->bundleKey ? [$this->bundleKey => $entity->bundle()] : []));
      foreach (array_keys($values) as $name) {
        $entity->set($name, $converted->get($name)->getValue());
      }
    }
    foreach ($cleared as $name) {
      $entity->set($name, NULL);
    }
  }

  /**
   * Finds the value CiviCRM's params give a field.
   *
   * A custom field's value is in the `custom` param once an API has prepared
   * the write, formatted as CiviCRM stores it, and in its `custom_N` param
   * before that, as a form submits it.
   *
   * @return bool
   *   TRUE if the params name the field; $value then holds its value.
   */
  private function civicrmParamValue(FieldDefinitionInterface $definition, array $params, mixed &$value): bool {
    $name = $definition->getName();
    if (!$this->isCustomField($definition)) {
      if (!array_key_exists($name, $params)) {
        return FALSE;
      }
      $value = $params[$name];
      return TRUE;
    }
    $rows = $params['custom'][(int) substr($name, 7)] ?? NULL;
    if (is_array($rows) && is_array($row = reset($rows)) && array_key_exists('value', $row)) {
      $value = $row['value'];
      return TRUE;
    }
    if (array_key_exists($name, $params)) {
      $value = $params[$name];
      // A form's checkboxes come as each option, ticked or not.
      if (is_array($value) && !array_is_list($value)) {
        $value = array_keys(array_filter($value));
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Whether a field is one of the entity's own single-record custom fields.
   */
  private function isCustomField(FieldDefinitionInterface $definition): bool {
    $metadata = $definition->getSetting('civicrm_entity_field_metadata') ?: [];
    return isset($metadata['custom_group_id']) && str_starts_with($definition->getName(), 'custom_');
  }

  /**
   * The values a write to CiviCRM would send that presave may change.
   *
   * Neither the ID, computed or read-only fields, nor custom fields of
   * multi-record groups or holding files, whose writes are records and
   * uploads of their own.
   */
  private function writableValues(CivicrmEntity $entity): array {
    $values = $entity->civicrmApiNormalize();
    foreach (array_keys($values) as $name) {
      $definition = $entity->getFieldDefinition($name);
      $metadata = $definition?->getSetting('civicrm_entity_field_metadata') ?: [];
      if (!$definition || $name === $this->idKey || $definition->isComputed() || $definition->isReadOnly()
        || ($this->isCustomField($definition) && (!empty($metadata['is_multiple']) || ($metadata['data_type'] ?? NULL) === 'File'))) {
        unset($values[$name]);
      }
    }
    return $values;
  }

  /**
   * Writes the changes presave made into CiviCRM's params.
   *
   * CiviCRM reads its params again after the pre hook, so the write under way
   * saves them. A custom field's value goes into both forms CiviCRM may read:
   * the `custom` param an API formatted before the hook, and the `custom_N`
   * param a form formats after it.
   *
   * @param \Drupal\civicrm_entity\Entity\CivicrmEntity $entity
   *   The presaved entity.
   * @param array $before
   *   Its writable values before presave.
   * @param array $params
   *   CiviCRM's params, by reference.
   *
   * @see \CRM_Core_DAO::writeRecord()
   * @see \CRM_Contact_Form_Contact::postProcess()
   */
  private function writeBack(CivicrmEntity $entity, array $before, array &$params): void {
    foreach ($this->writableValues($entity) + array_fill_keys(array_keys($before), '') as $name => $value) {
      if (array_key_exists($name, $before) ? $before[$name] == $value : $value === '') {
        continue;
      }
      $definition = $entity->getFieldDefinition($name);
      if (!$this->isCustomField($definition)) {
        $params[$name] = $value;
        continue;
      }
      $metadata = $definition->getSetting('civicrm_entity_field_metadata');
      $params[$name] = is_array($value) && ($metadata['html_type'] ?? NULL) === 'CheckBox' ? array_fill_keys($value, 1) : $value;
      $custom_field_id = (int) substr($name, 7);
      unset($params['custom'][$custom_field_id]);
      \CRM_Core_BAO_CustomField::formatCustomField($custom_field_id, $params['custom'], $value, NULL, NULL, $entity->id() ?: NULL, FALSE, FALSE, TRUE, FALSE);
    }
  }

  /**
   * Keeps a presaved entity for CiviCRM's post hook, by a token in the params.
   */
  private function keepCiviWrite(CivicrmEntity $entity, array &$params): void {
    $token = bin2hex(random_bytes(8));
    $params[self::WRITE_TOKEN] = $token;
    self::$civiWrites[$this->entityTypeId]['tokens'][$token] = $entity;
    if (!$entity->isNew()) {
      self::$civiWrites[$this->entityTypeId]['ids'][(string) $entity->id()] = $token;
    }
    while (count(self::$civiWrites[$this->entityTypeId]['tokens']) > self::CIVI_WRITES_LIMIT) {
      $this->forgetCiviWrite((string) array_key_first(self::$civiWrites[$this->entityTypeId]['tokens']));
    }
  }

  /**
   * Forgets a kept entity.
   */
  private function forgetCiviWrite(string $token): void {
    unset(self::$civiWrites[$this->entityTypeId]['tokens'][$token]);
    self::$civiWrites[$this->entityTypeId]['ids'] = array_diff(self::$civiWrites[$this->entityTypeId]['ids'] ?? [], [$token]);
  }

  /**
   * The names of the entity's fields Drupal stores, not CiviCRM.
   *
   * @return string[]
   *   The field names.
   */
  private function nonBaseFieldNames(EntityInterface $entity): array {
    if (!$entity instanceof ContentEntityInterface) {
      return [];
    }
    return array_keys(array_filter($entity->getFieldDefinitions(), static fn (FieldDefinitionInterface $definition): bool => !$definition->getFieldStorageDefinition()->isBaseField()));
  }

  /**
   * Allows CiviCRM hook to invoke postsave.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The saved entity.
   * @param bool $update
   *   Specifies whether the entity is being updated or created.
   *
   * @see \Drupal\Core\Entity\ContentEntityStorageBase::doPostSave
   */
  public function civiPostSave(EntityInterface $entity, $update) {
    if ($this->isDrupalWritingRecord($entity) || $this->isDrupalWriting($entity) || (!$update && $this->holdCreatedId($entity->id()))) {
      return;
    }
    $this->doPostSave($entity, $update);
  }

  /**
   * Allows CiviCRM hook to invoke predelete.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to be deleted.
   *
   * @see \Drupal\Core\Entity\EntityStorageInterface::delete
   */
  public function civiPreDelete(EntityInterface $entity) {
    if ($this->isDrupalWritingRecord($entity) || $this->isDrupalWriting($entity)) {
      return;
    }
    CivicrmEntity::preDelete($this, [$entity]);
    $this->invokeHook('predelete', $entity);
  }

  /**
   * Allows CiviCRM hook to invoke delete.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity deleted.
   *
   * @see \Drupal\Core\Entity\EntityStorageInterface::delete
   */
  public function civiPostDelete(EntityInterface $entity) {
    if ($this->isDrupalWritingRecord($entity) || $this->isDrupalWriting($entity)) {
      return;
    }
    $this->doDeleteFieldItems([$entity]);
    $this->resetCache([$entity->id()]);
    CivicrmEntity::postDelete($this, [$entity]);
    $this->invokeHook('delete', $entity);
  }

  /**
   * Whether a CiviCRM hook for an ID reports an update or delete by Drupal.
   *
   * Drupal fires the hooks of its own write, so the hook is not forwarded and
   * nothing needs loading for it.
   *
   * @param int|string $id
   *   The ID CiviCRM's hook names.
   *
   * @see self::$drupalWrites
   */
  public function isDrupalWritingId(int|string $id): bool {
    return isset(self::$drupalWrites[$this->entityTypeId]['ids'][(string) $id]);
  }

  /**
   * Holds the post hook of a new entity while Drupal has a create open.
   *
   * Only the ID is held, with the token of the entity presaved for it, if
   * any. The entity is taken once the API call returns, and only if its hook
   * is then forwarded: Drupal's own create never is.
   *
   * @param int|string $id
   *   The ID of the new entity.
   * @param mixed $params
   *   The params CiviCRM's post hook passes, if any.
   *
   * @return bool
   *   TRUE if the hook is held, and so not to be forwarded now.
   *
   * @see self::duringDrupalCreate()
   */
  public function holdCreatedId(int|string $id, mixed $params = NULL): bool {
    $open = array_key_last(self::$drupalWrites[$this->entityTypeId]['creates'] ?? []);
    if ($open === NULL) {
      return FALSE;
    }
    self::$drupalWrites[$this->entityTypeId]['creates'][$open]['held'][] = (string) $id;
    if (is_array($params) && is_string($params[self::WRITE_TOKEN] ?? NULL)) {
      self::$drupalWrites[$this->entityTypeId]['creates'][$open]['tokens'][(string) $id] = $params[self::WRITE_TOKEN];
    }
    return TRUE;
  }

  /**
   * Whether Drupal is itself saving or deleting a record of this group.
   *
   * The drupal_crud flag is on the entity being written, and a CiviCRM hook
   * forwarded while it is written loads the record afresh, without it. A
   * record's hooks would then fire twice.
   *
   * @see \Drupal\civicrm_entity\Entity\CivicrmCustomRecord::isDrupalWriting()
   */
  private function isDrupalWritingRecord(EntityInterface $entity): bool {
    return $entity instanceof CivicrmCustomRecord && CivicrmCustomRecord::isDrupalWriting();
  }

  /**
   * Runs Drupal's update or delete of one entity in CiviCRM.
   *
   * CiviCRM's hooks for that ID are Drupal's own write while it runs, a
   * contact's move to the trash included.
   *
   * @see self::$drupalWrites
   */
  private function duringDrupalWrite(string $id, callable $write): mixed {
    self::$drupalWrites[$this->entityTypeId]['ids'][$id] = (self::$drupalWrites[$this->entityTypeId]['ids'][$id] ?? 0) + 1;
    try {
      return $write();
    }
    finally {
      if (--self::$drupalWrites[$this->entityTypeId]['ids'][$id] === 0) {
        unset(self::$drupalWrites[$this->entityTypeId]['ids'][$id]);
      }
    }
  }

  /**
   * Runs Drupal's create of an entity in CiviCRM.
   *
   * The first pre hook for a new entity of the type is Drupal's own: CiviCRM
   * fires it before anything the write does. The post hooks of new entities
   * are held until the API call returns the new ID, because CiviCRM may create
   * another entity of the same type inside the write -- an individual's
   * current employer is created as an organization -- and its hooks are
   * forwarded. If the write fails, the held entities that still exist are
   * forwarded: the failure may have come after one was kept.
   *
   * @see self::$drupalWrites
   */
  private function duringDrupalCreate(callable $create): mixed {
    self::$drupalWrites[$this->entityTypeId]['creates'][] = ['pre' => FALSE, 'held' => [], 'tokens' => []];
    $created = NULL;
    try {
      $result = $create();
      $created = (string) ($result['id'] ?? '');
      return $result;
    }
    finally {
      $open = array_pop(self::$drupalWrites[$this->entityTypeId]['creates']);
      foreach ($open['held'] as $id) {
        $token = $open['tokens'][$id] ?? NULL;
        if ($created !== NULL) {
          if ($id !== $created && ($entity = $this->takeHeld($id, $token))) {
            $this->doPostSave($entity, FALSE);
          }
          continue;
        }
        try {
          if ($entity = $this->takeHeld($id, $token)) {
            $this->doPostSave($entity, FALSE);
          }
        }
        catch (\Throwable $exception) {
          // The write's own exception is the one to report.
          $this->logger?->error('Could not forward the insert of @type @id after a failed create: @message', [
            '@type' => $this->entityTypeId,
            '@id' => $id,
            '@message' => $exception->getMessage(),
          ]);
        }
      }
    }
  }

  /**
   * The new entity whose post hook was held: the one presaved, or loaded.
   *
   * A create CiviCRM rolled back is not found.
   */
  private function takeHeld(string $id, ?string $token): ?EntityInterface {
    return ($token !== NULL ? $this->claimCiviWrite($id, FALSE, [self::WRITE_TOKEN => $token]) : NULL) ?? $this->loadHeld($id);
  }

  /**
   * Loads a new entity whose post hook was held, as CiviCRM now holds it.
   *
   * A create CiviCRM rolled back is not found.
   */
  private function loadHeld(string $id): ?EntityInterface {
    $this->resetCache([$id]);
    return $this->load($id);
  }

  /**
   * Whether a CiviCRM hook reports an update or delete Drupal is making.
   */
  private function isDrupalWriting(EntityInterface $entity): bool {
    return !$entity->isNew() && $this->isDrupalWritingId($entity->id());
  }

  /**
   * Whether a CiviCRM pre hook for a new entity is Drupal's own create.
   */
  private function claimDrupalCreate(EntityInterface $entity): bool {
    $open = array_key_last(self::$drupalWrites[$this->entityTypeId]['creates'] ?? []);
    if (!$entity->isNew() || $open === NULL || self::$drupalWrites[$this->entityTypeId]['creates'][$open]['pre']) {
      return FALSE;
    }
    self::$drupalWrites[$this->entityTypeId]['creates'][$open]['pre'] = TRUE;
    return TRUE;
  }

  /**
   * Copies the saved values back from CiviCRM onto the entity Drupal saved.
   *
   * CiviCRM computes some values as it saves, such as a contact's display and
   * sort names, and normalises others. Drupal's post-save hooks then see the
   * entity as CiviCRM holds it, as the copy CiviCRM's own hooks loaded did.
   * A value CiviCRM does not return is left as Drupal set it, since a field
   * the read cannot see must not be emptied.
   *
   * @return bool
   *   FALSE if CiviCRM, read, does not hold the entity, as after a rollback.
   */
  private function refreshFromCivicrm(EntityInterface $entity): bool {
    try {
      $saved = $this->loadFromCivicrm([$entity->id()])[$entity->id()] ?? NULL;
    }
    catch (\Throwable $exception) {
      $this->logger?->warning('Could not read back @type @id after saving it: @message', [
        '@type' => $this->entityTypeId,
        '@id' => $entity->id(),
        '@message' => $exception->getMessage(),
      ]);
      return TRUE;
    }
    if (!$saved instanceof ContentEntityInterface || !$entity instanceof ContentEntityInterface) {
      return $saved !== NULL;
    }
    foreach ($this->entityFieldManager->getBaseFieldDefinitions($this->entityTypeId) as $name => $definition) {
      if ($definition->isComputed() || !$saved->hasField($name) || $saved->get($name)->isEmpty()) {
        continue;
      }
      $entity->set($name, $saved->get($name)->getValue());
    }
    if ($entity instanceof CivicrmEntity) {
      $entity->markLoadedFromCivicrm();
    }
    return TRUE;
  }

  /**
   * Loads the EntityTag ID.
   *
   * When saving EntityTag objects, the 'id' that's passed to CiviCRM hooks is
   * not the ID of the EntityTag, but rather the object to which the EntityTag
   * applies. This provides the lookup to determing the ID of the EntityTag
   * object itself.
   *
   * @param int $entityId
   *   The entity ID.
   * @param string $entityTable
   *   The entity table.
   *
   * @return int|null
   *   The EntityTag object's ID, or NULL if not found.
   */
  public function getEntityTagEntityId($entityId, $entityTable) {
    $api_params = [
      'sequential' => 1,
      'entity_id' => $entityId,
      'entity_table' => $entityTable,
    ];
    $api_results = $this->getCiviCrmApi()->get('EntityTag', $api_params);
    if ($api_results) {
      foreach ($api_results as $result) {
        if ($result['entity_id'] == $entityId) {
          return $result['id'];
        }
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function onEntityTypeDelete(EntityTypeInterface $entity_type) {
    // Don't do anything.
  }

}
