<?php

namespace Drupal\civicrm_entity;

use Drupal\civicrm_entity\Views\ListColumnCondition;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\views\EntityViewsData;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * CiviCRM Entity Views data class.
 */
class CivicrmEntityViewsData extends EntityViewsData {

  /**
   * The CiviCRM API.
   *
   * @var \Drupal\civicrm_entity\CiviCrmApiInterface
   */
  protected $civicrmApi;

  /**
   * The entity type's DAO columns, once read.
   *
   * @var string[]|null
   */
  protected ?array $daoColumns = NULL;

  /**
   * {@inheritdoc}
   */
  public function __construct(EntityTypeInterface $entity_type, SqlEntityStorageInterface $storage_controller, EntityTypeManagerInterface $entity_type_manager, ModuleHandlerInterface $module_handler, TranslationInterface $translation_manager, EntityFieldManagerInterface $entity_field_manager, CiviCrmApiInterface $civicrm_api) {
    parent::__construct($entity_type, $storage_controller, $entity_type_manager, $module_handler, $translation_manager, $entity_field_manager);
    $this->civicrmApi = $civicrm_api;
    $this->civicrmApi->civicrmInitialize();
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('entity_type.manager'),
      $container->get('module_handler'),
      $container->get('string_translation'),
      $container->get('entity_field.manager'),
      $container->get('civicrm_entity.api')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getViewsData(): array {
    $data = [];
    // A multi-record group's records have a Views table of their own: their
    // base table, named after the entity type, which CivicrmSql maps to the
    // group's table. The group's table keeps the description its parent gives
    // it. Views gives a handler its own table's entity type, so making that
    // table the records' would point every handler of a 4.0.x contact View at
    // the records.
    // @see \Drupal\views\Plugin\ViewsHandlerManager::getHandler()
    // @see \Drupal\civicrm_entity\Plugin\views\query\CivicrmSql::query()
    $custom_record = $this->entityType->get('civicrm_custom_record');
    $base_table = $this->entityType->getBaseTable() ?: $this->entityType->id();
    $base_field = $this->entityType->getKey('id');

    // Setup base information of the views data.
    $data[$base_table]['table']['group'] = sprintf('%s (CiviCRM Entity)', $this->entityType->getLabel());
    $data[$base_table]['table']['provider'] = $this->entityType->getProvider();
    $data[$base_table]['table']['entity type'] = $this->entityType->id();

    $views_base_table = $base_table;
    $data[$views_base_table]['table']['base'] = [
      'field' => $base_field,
      'title' => $this->entityType->getLabel(),
      'cache_contexts' => $this->entityType->getListCacheContexts(),
      // If we're in a test site, use the civicrm_test database connection.
      'database' => drupal_valid_test_ua() ? 'civicrm_test' : 'civicrm',
      // Specify our own views query plugin, to support ensuring the CiviCRM
      // database connection exists in Drupal.
      // @see \Drupal\views\Plugin\views\display\DisplayPluginBase::getPlugin
      'query_id' => 'civicrm_views_query',
    ];
    $data[$base_table]['table']['entity revision'] = FALSE;
    if ($label_key = $this->entityType->getKey('label')) {
      $data[$views_base_table]['table']['base']['defaults'] = [
        'field' => $label_key,
      ];
    }

    // Entity types must implement a list_builder in order to use Views'
    // entity operations field.
    if ($this->entityType->hasListBuilderClass()) {
      $data[$base_table]['operations'] = [
        'field' => [
          'title' => $this->t('Operations links'),
          'help' => $this->t('Provides links to perform entity operations.'),
          'id' => 'entity_operations',
        ],
      ];
    }

    if ($this->entityType->hasViewBuilderClass()) {
      $data[$base_table]['rendered_entity'] = [
        'field' => [
          'title' => $this->t('Rendered entity'),
          'help' => $this->t('Renders an entity in a view mode.'),
          'id' => 'rendered_entity',
        ],
      ];
    }

    $this->addEntityLinks($data[$base_table]);

    // Load all typed data definitions of all fields. This should cover each of
    // the entity base, revision, data tables.
    $field_definitions = $this->entityFieldManager->getBaseFieldDefinitions($this->entityType->id());
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $this->storage->getTableMapping();
    if ($table_mapping) {
      foreach ($field_definitions as $field_definition) {
        if ($table_mapping->allowsSharedTableStorage($field_definition->getFieldStorageDefinition())) {
          $this->mapFieldDefinition($views_base_table, $field_definition->getName(), $field_definition, $table_mapping, $data[$views_base_table]);

          // Provide a reverse relationship for the entity type,
          // that is referenced by the field.
          if ($field_definition->getType() === 'entity_reference') {
            $target_entity_type_id = $field_definition->getFieldStorageDefinition()->getSetting('target_type');
            $target_entity_type = $this->entityTypeManager->getDefinition($target_entity_type_id);
            assert($target_entity_type !== NULL);
            $target_base_table = $target_entity_type->getDataTable() ?: $target_entity_type->getBaseTable();

            $field_name = $field_definition->getName();
            $pseudo_field_name = 'reverse__' . $this->entityType->id() . '__' . $field_name;
            $args = [
              '@label' => $target_entity_type->getSingularLabel(),
              '@field_name' => $field_name,
              '@entity' => $this->entityType->getLabel(),
            ];
            $data[$target_base_table][$pseudo_field_name]['relationship'] = [
              'title' => $this->t('@entity using @field_name', $args),
              'label' => $this->t('@field_name', ['@field_name' => $field_name]),
              'group' => $target_entity_type->getLabel(),
              'help' => $this->t('Relate each @entity with a @field_name set to the @label.', $args),
              'id' => 'civicrm_entity_reverse',
              'base' => $this->entityType->getDataTable() ?: $this->entityType->getBaseTable(),
              'entity_type' => $this->entityType->id(),
              'base field' => $this->entityType->getKey('id'),
              'field_name' => $field_name,
              'field table' => $target_base_table,
              'field field' => $field_name,
            ];
          }
          elseif ($field_definition->getType() === 'datetime') {
            $arguments = [
              'year' => $this->t('Date in the form of YYYY.'),
              'month' => $this->t('Date in the form of MM (01 - 12).'),
              'day' => $this->t('Date in the form of DD (01 - 31).'),
              'week' => $this->t('Date in the form of WW (01 - 53).'),
              'year_month' => $this->t('Date in the form of YYYYMM.'),
              'full_date' => $this->t('Date in the form of CCYYMMDD.'),
            ];

            foreach ($arguments as $argument_type => $help_text) {
              $data[$base_table][$field_definition->getName() . '_' . $argument_type] = [
                'title' => t('@label (@argument)', [
                  '@label' => $field_definition->getLabel(),
                  '@argument' => $argument_type,
                ]),
                'help' => $help_text,
                'argument' => [
                  'field' => $field_definition->getName(),
                  'id' => 'datetime_' . $argument_type,
                  'entity_type' => $field_definition->getTargetEntityTypeId(),
                  'field_name' => $field_definition->getName(),
                ],
              ];
            }
          }
        }
        elseif ($table_mapping->requiresDedicatedTableStorage($field_definition->getFieldStorageDefinition())) {
          $table = $table_mapping->getDedicatedDataTableName($field_definition->getFieldStorageDefinition());

          $data[$table]['table']['group'] = $this->entityType->getLabel();
          $data[$table]['table']['provider'] = $this->entityType->getProvider();
          $data[$table]['table']['join'][$views_base_table] = [
            'left_field' => $base_field,
            'field' => 'entity_id',
            'extra' => [
              ['field' => 'deleted', 'value' => 0, 'numeric' => TRUE],
            ],
          ];
        }
        elseif ($column = $this->getListColumn($field_definition, (bool) $custom_record)) {
          // A list CiviCRM keeps in one column. API4's shape makes it a
          // multi-value field with custom storage, which core describes
          // neither way: every list field in api4_native, and a record's in
          // auto too (punch list J2, F-UT28).
          $data[$views_base_table][$column] = $this->getListFieldViewsData($field_definition, (bool) $custom_record);
        }

        // A record's own custom fields are columns of its Views table already;
        // the group's table is described by the parent.
        if (!$custom_record && ($field_metadata = $field_definition->getSetting('civicrm_entity_field_metadata')) && isset($field_metadata['custom_group_id'])) {
          $this->processViewsDataForCustomFields($data, $field_metadata);

          // Remove the predefined custom field property if we are able to
          // retrieve metadata for the field.
          unset($data[$base_table][$field_definition->getName()]);
        }
      }
    }

    $this->processViewsDataForSpecialFields($data, $base_table);

    return $data;
  }

  /**
   * {@inheritdoc}
   */
  public function getViewsTableForEntityType(EntityTypeInterface $entity_type): string {
    // CiviCRM Entity tables are `civicrm_*`.
    return $entity_type->id();
  }

  /**
   * Provides Views integration for any datetime-based fields.
   *
   * This does not provide arguments, as that required an alter against the
   * entire Views data array, which is not possible here.
   *
   * @param string $table
   *   The table the language field is added to.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param array $views_field
   *   The views field data.
   * @param string $field_column_name
   *   The field column being processed.
   *
   * @see datetime_type_field_views_data_helper()
   */
  protected function processViewsDataForDatetime($table, FieldDefinitionInterface $field_definition, array &$views_field, $field_column_name) {
    // Set the 'datetime' filter type.
    $views_field['filter']['id'] = 'datetime';
    $views_field['filter']['field_name'] = $field_definition->getName();

    // Set the 'datetime' argument type.
    $views_field['argument']['id'] = 'datetime';
    $views_field['argument']['field_name'] = $field_definition->getName();

    // Set the 'datetime' sort handler.
    $views_field['sort']['id'] = 'datetime';
    $views_field['sort']['field_name'] = $field_definition->getName();
  }

  /**
   * Provides Views integration for list_string fields.
   *
   * This does not provide arguments, as that required an alter against the
   * entire Views data array, which is not possible here.
   *
   * @param string $table
   *   The table the language field is added to.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param array $views_field
   *   The views field data.
   * @param string $field_column_name
   *   The field column being processed.
   *
   * @see options_field_views_data()
   */
  protected function processViewsDataForListString($table, FieldDefinitionInterface $field_definition, array &$views_field, $field_column_name) {
    $views_field['filter']['id'] = 'list_field';
    $views_field['filter']['field_name'] = $field_definition->getName();
    $views_field['argument']['id'] = 'string_list_field';
    $views_field['argument']['field_name'] = $field_definition->getName();
  }

  /**
   * Provides Views integration for list_integer fields.
   *
   * This does not provide arguments, as that required an alter against the
   * entire Views data array, which is not possible here.
   *
   * @param string $table
   *   The table the language field is added to.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param array $views_field
   *   The views field data.
   * @param string $field_column_name
   *   The field column being processed.
   *
   * @see options_field_views_data()
   */
  protected function processViewsDataForListInteger($table, FieldDefinitionInterface $field_definition, array &$views_field, $field_column_name) {
    $views_field['filter']['id'] = 'list_field';
    $views_field['filter']['field_name'] = $field_definition->getName();
    $views_field['argument']['id'] = 'number_list_field';
    $views_field['argument']['field_name'] = $field_definition->getName();
  }

  /**
   * {@inheritdoc}
   */
  protected function processViewsDataForEntityReference($table, FieldDefinitionInterface $field_definition, array &$views_field, $field_column_name) {
    parent::processViewsDataForEntityReference($table, $field_definition, $views_field, $field_column_name);
    if (!empty($field_definition->getItemDefinition()->getSetting('allowed_values_function'))) {
      $this->processViewsDataForListString($table, $field_definition, $views_field, $field_column_name);
    }
  }

  /**
   * Add views integration for custom fields.
   *
   * @param array $views_field
   *   Array of fields from ::getViewsData().
   * @param array $field_metadata
   *   An array of field metadata.
   */
  protected function processViewsDataForCustomFields(array &$views_field, array $field_metadata) {
    $field_metadata = [
      'pseudoconstant' => $field_metadata['option_group_id'] ?? NULL,
      'entity_type' => SupportedEntities::getEntityType($field_metadata['extends']),
      'name' => "custom_{$field_metadata['id']}",
    ] + $field_metadata;

    $views_field[$field_metadata['table_name']]['table'] = [
      'group' => $this->t('CiviCRM custom: @title', ['@title' => $field_metadata['title']]),
      'entity type' => $field_metadata['entity_type'],
      'entity revision' => FALSE,
      // Add automatic relationships so that custom fields from CiviCRM entities
      // are included when they are the base tables.
      'join' => [
        $field_metadata['entity_type'] => [
          'left_field' => 'id',
          'field' => 'entity_id',
        ],
      ],
    ];

    // Offers "Is empty (NULL)" and "Is not empty (NOT NULL)". Every custom
    // value column is nullable, and a contact with no row in the group's
    // table reads as NULL through the LEFT join, required field or not, so
    // this does not follow is_required as core's does for base fields.
    // Without it a saved empty operator adds no condition at all, unless the
    // display has a relationship: FilterPluginBase::init() then sets it.
    // @see docs/outstanding-punch-list.md J4
    $filter = ['allow empty' => TRUE] + $this->getViewsFilterPlugin($field_metadata);

    $views_field[$field_metadata['table_name']][$field_metadata['column_name']] = [
      'title' => $field_metadata['label'],
      'help' => $this->t('@message', ['@message' => empty($field_metadata['help_post']) ? 'Custom data field.' : $field_metadata['help_post']]),
      'field' => $this->getViewsFieldPlugin($field_metadata),
      // A list is matched item by item, as its filter matches it; the string
      // and numeric arguments compared the whole column (punch list J32).
      'argument' => empty($filter['multi']) ? $this->getViewsArgumentPlugin($field_metadata) : [
        'id' => 'civicrm_entity_list',
      ] + array_intersect_key($filter, array_flip(['options callback', 'options arguments'])),
      'filter' => $filter,
      'sort' => $this->getViewsSortPlugin($field_metadata),
      'relationship' => $this->getViewsRelationshipPlugin($field_metadata),
      'entity field' => $field_metadata['name'],
    ];
  }

  /**
   * Returns the column of a field CiviCRM keeps as a list in one column.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param bool $custom_record
   *   Whether the entity type is a multi-record group's records.
   *
   * @return string|null
   *   The column, or NULL when the field is not such a list: it is computed,
   *   stored by Drupal, single-valued, not list-serialized, a parent's custom
   *   field (described on its group's table), or not a column at all, as
   *   Activity's assignee and target are.
   */
  protected function getListColumn(FieldDefinitionInterface $field_definition, bool $custom_record): ?string {
    $storage = $field_definition->getFieldStorageDefinition();
    if ($field_definition->isComputed() || !$storage->hasCustomStorage() || !$storage->isMultiple() || !ListColumnCondition::isList($storage->getSetting('civicrm_entity_serialize'))) {
      return NULL;
    }
    $metadata = $field_definition->getSetting('civicrm_entity_field_metadata') ?: [];
    if ($custom_record) {
      return $metadata['column_name'] ?? NULL;
    }
    if (isset($metadata['custom_group_id'])) {
      return NULL;
    }
    $dao = SupportedEntities::getEntityTypeDaoClass($this->entityType->id());
    if (!$dao) {
      return NULL;
    }
    $this->daoColumns ??= array_column($dao::fields(), 'name');
    return in_array($field_definition->getName(), $this->daoColumns, TRUE) ? $field_definition->getName() : NULL;
  }

  /**
   * Describes a field CiviCRM keeps as a list in one column.
   *
   * The display renders every value in one row, the filter and contextual
   * filter match the list item by item, and the sort orders by the stored
   * list. The keys a saved View may hold for these handlers are read by them.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param bool $custom_record
   *   Whether the entity type is a multi-record group's records.
   *
   * @return array
   *   The field's Views data.
   *
   * @see docs/list-fields-in-views-plan.md
   */
  protected function getListFieldViewsData(FieldDefinitionInterface $field_definition, bool $custom_record): array {
    $serialize = (int) $field_definition->getFieldStorageDefinition()->getSetting('civicrm_entity_serialize');
    $options = $this->getListOptions($field_definition, $custom_record);
    return [
      'title' => $field_definition->getLabel(),
      'help' => $field_definition->getDescription() ?: $this->t('A list of values.'),
      'entity field' => $field_definition->getName(),
      'field' => ['id' => 'civicrm_entity_list_field'],
      'filter' => [
        'id' => 'civicrm_entity_in_operator',
        'multi' => TRUE,
        'serialize' => $serialize,
        'allow empty' => TRUE,
      ] + $options,
      'argument' => [
        'id' => 'civicrm_entity_list',
        'serialize' => $serialize,
      ] + array_diff_key($options, ['free values' => TRUE]),
      'sort' => ['id' => 'standard'],
    ];
  }

  /**
   * Returns where a list field's items get their labels.
   *
   * A record's field takes them from its parent's DAO, as the parent's
   * description of the group's table does; a core field from its own DAO.
   * Without an option list the items are typed (`free values`).
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param bool $custom_record
   *   Whether the entity type is a multi-record group's records.
   *
   * @return array
   *   `options callback` and `options arguments`, or `free values`.
   */
  protected function getListOptions(FieldDefinitionInterface $field_definition, bool $custom_record): array {
    $entity_type_id = $custom_record
      ? SupportedEntities::getEntityType($field_definition->getSetting('civicrm_entity_field_metadata')['extends'] ?? '')
      : $this->entityType->id();
    $dao = $entity_type_id ? SupportedEntities::getEntityTypeDaoClass($entity_type_id) : NULL;
    if ($dao && !empty($dao::buildOptions($field_definition->getName()))) {
      return [
        'options callback' => "$dao::buildOptions",
        'options arguments' => $field_definition->getName(),
      ];
    }
    return ['free values' => TRUE];
  }

  /**
   * Add views integration for fields that require special handling.
   *
   * @param array $views_field
   *   Array of fields from ::getViewsData().
   * @param string $base_table
   *   The base table, most likely the CiviCRM entity type.
   */
  protected function processViewsDataForSpecialFields(array &$views_field, $base_table) {
    switch ($base_table) {
      case 'civicrm_activity':
        $views_field[$base_table]['source_contact_id']['filter'] = [
          'id' => 'civicrm_entity_civicrm_activity_contact_record',
        ];

        // These carried the keys 'assignee_id' and 'target_id' until
        // 2026-08-30, which are base fields in no backend mode. That produced
        // two Views entries holding a filter and nothing else -- no title, so
        // the UI listed them blank -- under names nothing else in the module
        // used. The base fields are assignee_contact_id and target_contact_id.
        //
        // Whether EntityViewsData has already described them depends on the
        // mode. Both are serialized, and only `api4_native` passes `serialize`
        // through to the field definition, so there they are unlimited
        // cardinality with custom storage and allowsSharedTableStorage() is
        // false -- EntityViewsData skips them and this is their whole entry.
        // In every other mode they are ordinary single-cardinality entity
        // references with a full set of handlers already built, and only the
        // filter is replaced.
        //
        // Hence merge rather than assign: overwriting cost the field, sort and
        // argument handlers in two of the three modes.
        //
        // @see docs/outstanding-punch-list.md B1
        $contact_record_fields = [
          'assignee_contact_id' => [
            'title' => $this->t('Assignee Contact'),
            'help' => $this->t('Filter activities by the contact they are assigned to.'),
          ],
          'target_contact_id' => [
            'title' => $this->t('Target Contact'),
            'help' => $this->t('Filter activities by the contact they are about.'),
          ],
        ];
        foreach ($contact_record_fields as $field_name => $defaults) {
          $views_field[$base_table][$field_name] ??= [];
          // Only fills what is absent; an existing title or handler stands.
          $views_field[$base_table][$field_name] += $defaults;
          // The filter is always this module's: the values are in
          // civicrm_activity_contact, not in a column on civicrm_activity.
          $views_field[$base_table][$field_name]['filter'] = [
            'id' => 'civicrm_entity_civicrm_activity_contact_record',
          ];
        }

        $views_field[$base_table]['attachments'] = [
          'title' => $this->t('Attachments'),
          'help' => $this->t('Attachments for the CiviCRM activity.'),
          'field' => [
            'id' => 'civicrm_entity_activity_attachments',
            'field' => 'id',
            'click sortable' => FALSE,
          ],
        ];
        $views_field[$base_table]['activity_end_datetime'] = [
          'title' => $this->t('Activity End Date'),
          'help' => $this->t('The calculated end date and time, for calendar integrations.'),
          'field' => [
            'id' => 'civicrm_entity_activity_end_datetime',
            'field_name' => 'activity_end_datetime',
            'click sortable' => FALSE,
          ],
        ];

        $views_field[$base_table]['contact'] = [
          'title' => $this->t('Contact'),
          'help' => $this->t('Relate CiviCRM contact to CiviCRM activity.'),
          'relationship' => [
            'id' => 'civicrm_entity_activity_contact',
            'base' => 'civicrm_contact',
            'base field' => 'id',
            'first field' => 'activity_id',
            'second field' => 'contact_id',
            'label' => $this->t('Contact'),
          ],
        ];

        $views_field['civicrm_contact']['activity'] = [
          'title' => $this->t('Activity'),
          'help' => $this->t('Relate CiviCRM activity to CiviCRM contact.'),
          'relationship' => [
            'id' => 'civicrm_entity_activity_contact',
            'base' => 'civicrm_activity',
            'base field' => 'id',
            'first field' => 'contact_id',
            'second field' => 'activity_id',
            'label' => $this->t('Activity'),
          ],
        ];

        // The generic reverse relationship would join on the activity column
        // directly; 'contact' and 'activity' above go through
        // civicrm_activity_contact, which is where the association actually
        // lives. Only source_contact_id has a generic pair to remove:
        // assignee_contact_id and target_contact_id are never mapped, so
        // EntityViewsData built neither a relationship nor a reverse for them.
        unset(
          $views_field['civicrm_contact']['reverse__civicrm_activity__source_contact_id'],
          $views_field[$base_table]['source_contact_id']['relationship']
        );

        break;

      case 'civicrm_contact':
        $views_field['civicrm_contact']['user'] = [
          'title' => $this->t('User related to the CiviCRM contact'),
          'help' => $this->t('Relate user to the CiviCRM contact.'),
          'relationship' => [
            'base' => 'users_field_data',
            'base field' => 'uid',
            'table' => 'civicrm_uf_match',
            'first field' => 'contact_id',
            'second field' => 'uf_id',
            'id' => 'civicrm_entity_civicrm_contact_user',
            'label' => $this->t('User'),
          ],
        ];

        $views_field['users_field_data']['civicrm_contact'] = [
          'title' => $this->t('CiviCRM contact related to the user'),
          'help' => $this->t('Relate CiviCRM contact to the user.'),
          'relationship' => [
            'base' => 'civicrm_contact',
            'base field' => 'id',
            'table' => 'civicrm_uf_match',
            'first field' => 'uf_id',
            'second field' => 'contact_id',
            'id' => 'civicrm_entity_civicrm_contact_user',
            'label' => $this->t('CiviCRM contact'),
          ],
        ];

        $views_field['civicrm_contact']['civicrm_tag'] = [
          'title' => $this->t('CiviCRM tag related to the CiviCRM contact'),
          'help' => $this->t('Relate CiviCRM tag to the CiviCRM contact.'),
          'relationship' => [
            'base' => 'civicrm_tag',
            'base field' => 'id',
            'table' => 'civicrm_entity_tag',
            'first field' => 'entity_id',
            'second field' => 'tag_id',
            'id' => 'civicrm_entity_civicrm_bridge',
            'label' => $this->t('CiviCRM tag'),
            'extra' => [
              ['field' => 'entity_table', 'value' => 'civicrm_contact'],
            ],
          ],
        ];

        $views_field['civicrm_tag']['civicrm_contact'] = [
          'title' => $this->t('CiviCRM contact related to the CiviCRM tag'),
          'help' => $this->t('Relate CiviCRM contact to the CiviCRM tag.'),
          'relationship' => [
            'base' => 'civicrm_contact',
            'base field' => 'id',
            'table' => 'civicrm_entity_tag',
            'first field' => 'tag_id',
            'second field' => 'entity_id',
            'id' => 'civicrm_entity_civicrm_bridge',
            'label' => $this->t('CiviCRM contact'),
            'extra' => [
              ['field' => 'entity_table', 'value' => 'civicrm_contact'],
            ],
          ],
        ];

        if (isset($views_field['civicrm_contact']['contact_sub_type'])) {
          $views_field['civicrm_contact']['contact_sub_type']['filter']['id'] = 'civicrm_entity_in_operator';
          $views_field['civicrm_contact']['contact_sub_type']['filter']['options callback'] = '\CRM_Contact_DAO_Contact::buildOptions';
          $views_field['civicrm_contact']['contact_sub_type']['filter']['options arguments'] = 'contact_sub_type';
          $views_field['civicrm_contact']['contact_sub_type']['filter']['multi'] = TRUE;
          // A list in every mode, and a string field in api3 (punch list J32).
          $views_field['civicrm_contact']['contact_sub_type']['argument'] = [
            'id' => 'civicrm_entity_list',
            'options callback' => '\CRM_Contact_DAO_Contact::buildOptions',
            'options arguments' => 'contact_sub_type',
          ] + ($views_field['civicrm_contact']['contact_sub_type']['argument'] ?? []);
        }

        break;

      case 'civicrm_phone':
        if (isset($views_field['civicrm_contact']['reverse__civicrm_phone__contact_id']['relationship'])) {
          $views_field['civicrm_contact']['reverse__civicrm_phone__contact_id']['relationship']['id'] = 'civicrm_entity_reverse_location_phone';
          $views_field['civicrm_contact']['reverse__civicrm_phone__contact_id']['relationship']['label'] = $this->t('Phone');
        }

        break;

      case 'civicrm_website':
        if (isset($views_field['civicrm_contact']['reverse__civicrm_website__contact_id']['relationship'])) {
          $views_field['civicrm_contact']['reverse__civicrm_website__contact_id']['relationship']['id'] = 'civicrm_entity_reverse_website_type';
          $views_field['civicrm_contact']['reverse__civicrm_website__contact_id']['relationship']['label'] = $this->t('Website');
        }

        break;

      case 'civicrm_address':
        if (isset($views_field['civicrm_contact']['reverse__civicrm_address__contact_id']['relationship'])) {
          $views_field['civicrm_contact']['reverse__civicrm_address__contact_id']['relationship']['id'] = 'civicrm_entity_reverse_location';
          $views_field['civicrm_contact']['reverse__civicrm_address__contact_id']['relationship']['label'] = $this->t('Address');
        }

        $views_field[$base_table]['proximity'] = [
          'title' => $this->t('Proximity'),
          'help' => $this->t('Search for addresses by proxmity.'),
          'filter' => ['id' => 'civicrm_entity_civicrm_address_proximity'],
        ];

        break;

      case 'civicrm_email':
        if (isset($views_field['civicrm_contact']['reverse__civicrm_email__contact_id']['relationship'])) {
          $views_field['civicrm_contact']['reverse__civicrm_email__contact_id']['relationship']['id'] = 'civicrm_entity_reverse_location';
          $views_field['civicrm_contact']['reverse__civicrm_email__contact_id']['relationship']['label'] = $this->t('Email');
        }

        break;

      case 'civicrm_group':
        $views_field['civicrm_group']['civicrm_contact'] = [
          'title' => $this->t('CiviCRM contact related to the CiviCRM group'),
          'help' => $this->t('Relate CiviCRM contact to the CiviCRM group.'),
          'relationship' => [
            'base' => 'civicrm_contact',
            'base field' => 'id',
            'table' => 'civicrm_group_contact',
            'first field' => 'group_id',
            'second field' => 'contact_id',
            'id' => 'civicrm_entity_civicrm_group_contact',
            'label' => $this->t('CiviCRM contact'),
            'extra' => [
              ['field' => 'status', 'value' => 'Added'],
            ],
          ],
        ];

        $views_field['civicrm_contact']['civicrm_group'] = [
          'title' => $this->t('CiviCRM group related to the CiviCRM contact'),
          'help' => $this->t('Relate CiviCRM group to the CiviCRM contact.'),
          'relationship' => [
            'base' => 'civicrm_group',
            'base field' => 'id',
            'table' => 'civicrm_group_contact',
            'first field' => 'contact_id',
            'second field' => 'group_id',
            'id' => 'civicrm_entity_civicrm_group_contact',
            'label' => $this->t('CiviCRM group'),
            'extra' => [
              ['field' => 'status', 'value' => 'Added'],
            ],
          ],
        ];

        break;

      case 'civicrm_relationship':
        if (isset($views_field['civicrm_contact']['reverse__civicrm_relationship__contact_id_a']['relationship'])) {
          $views_field['civicrm_contact']['reverse__civicrm_relationship__contact_id_a']['relationship']['id'] = 'civicrm_entity_civicrm_relationship';
        }
        if (isset($views_field['civicrm_contact']['reverse__civicrm_relationship__contact_id_b']['relationship'])) {
          $views_field['civicrm_contact']['reverse__civicrm_relationship__contact_id_b']['relationship']['id'] = 'civicrm_entity_civicrm_relationship';
        }
        break;

      case 'civicrm_case':
        $views_field['civicrm_case']['civicrm_activity'] = [
          'title' => $this->t('CiviCRM activity related to the CiviCRM case'),
          'help' => $this->t('Relate CiviCRM activity to the CiviCRM case.'),
          'relationship' => [
            'base' => 'civicrm_activity',
            'base field' => 'id',
            'table' => 'civicrm_case_activity',
            'first field' => 'case_id',
            'second field' => 'activity_id',
            'id' => 'civicrm_entity_civicrm_case_activity',
            'label' => $this->t('CiviCRM activity'),
          ],
        ];

        $views_field['civicrm_activity']['civicrm_case'] = [
          'title' => $this->t('CiviCRM case related to the CiviCRM activity'),
          'help' => $this->t('Relate CiviCRM case to the CiviCRM activity.'),
          'relationship' => [
            'base' => 'civicrm_case',
            'base field' => 'id',
            'table' => 'civicrm_case_activity',
            'first field' => 'activity_id',
            'second field' => 'case_id',
            'id' => 'civicrm_entity_civicrm_case_activity',
            'label' => $this->t('CiviCRM case'),
          ],
        ];

        $views_field['civicrm_case']['civicrm_contact'] = [
          'title' => $this->t('CiviCRM contact related to the CiviCRM case'),
          'help' => $this->t('Relate CiviCRM contact to the CiviCRM case.'),
          'relationship' => [
            'base' => 'civicrm_contact',
            'base field' => 'id',
            'table' => 'civicrm_case_contact',
            'first field' => 'case_id',
            'second field' => 'contact_id',
            'id' => 'civicrm_entity_civicrm_case_contact',
            'label' => $this->t('CiviCRM contact'),
          ],
        ];

        $views_field['civicrm_contact']['civicrm_case'] = [
          'title' => $this->t('CiviCRM case related to the CiviCRM contact'),
          'help' => $this->t('Relate CiviCRM case to the CiviCRM contact.'),
          'relationship' => [
            'base' => 'civicrm_case',
            'base field' => 'id',
            'table' => 'civicrm_case_contact',
            'first field' => 'contact_id',
            'second field' => 'case_id',
            'id' => 'civicrm_entity_civicrm_case_contact',
            'label' => $this->t('CiviCRM case'),
          ],
        ];

        unset($views_field['civicrm_case']['medium_id']);
        unset($views_field['civicrm_case']['contact_id']['relationship']);

        break;

      case 'civicrm_line_item':
        $views_field['civicrm_line_item']['entity_id'] = [
          'title' => $this->t('CiviCRM membership'),
          'help' => $this->t('Relate CiviCRM entity to the line item entity for membership.'),
          'relationship' => [
            'id' => 'standard',
            'base field' => 'id',
            'base' => 'civicrm_membership',
            'label' => $this->t('Membership'),
          ],
        ];
        break;

      case 'civicrm_price_set':
        $views_field['civicrm_price_set_entity']['table'] = [
          'group' => $this->t('CiviCRM price set entity'),
          'base' => [
            'field' => 'id',
            'title' => $this->t('CiviCRM price set entity'),
            'help'  => $this->t('View displays CiviCRM Price Set to Entity mapping info.'),
          ],
        ];

        $views_field['civicrm_price_set_entity']['price_set_id'] = [
          'title' => $this->t('Price set'),
          'help' => $this->t('Price set for this entity.'),
          'relationship' => [
            'id' => 'standard',
            'base' => 'civicrm_price_set',
            'base field' => 'id',
            'label' => $this->t('Price set'),
          ],
        ];

        $views_field['civicrm_event']['table']['join']['civicrm_price_set_entity'] = [
          'left_field' => 'entity_id',
          'field' => 'id',
        ];

        $views_field['civicrm_price_set_entity']['table']['join']['civicrm_event'] = [
          'left_field' => 'id',
          'field' => 'entity_id',
        ];
        $views_field['civicrm_contribution_page']['table']['join']['civicrm_price_set_entity'] = [
          'left_field' => 'entity_id',
          'field' => 'id',
        ];

        $views_field['civicrm_price_set_entity']['table']['join']['civicrm_contribution_page'] = [
          'left_field' => 'id',
          'field' => 'entity_id',
        ];
        break;

      case 'civicrm_participant':
        $views_field[$base_table]['transferred_to_contact_id']['help'] = $this->t('FK to "Transferred to" Contact ID');
        break;
    }
  }

  /**
   * Get the views field handler.
   *
   * @param array $field_metadata
   *   An array of field metadata.
   *
   * @return array
   *   An array containing the corresponding values for the 'field' key.
   */
  protected function getViewsFieldPlugin(array $field_metadata) {
    switch ($field_metadata['data_type']) {
      case 'File':
        return ['id' => 'civicrm_entity_custom_file'];
    }

    return ['id' => 'civicrm_entity_custom_field'];
  }

  /**
   * Get the views sort handler.
   *
   * @param array $field_metadata
   *   An array of field metadata.
   *
   * @return array
   *   An array containing the corresponding values for the 'sort' key.
   */
  protected function getViewsSortPlugin(array $field_metadata) {
    $type = \CRM_Utils_Array::value($field_metadata['data_type'], \CRM_Core_BAO_CustomField::dataToType());

    switch ($type) {
      case \CRM_Utils_Type::T_DATE:
      case \CRM_Utils_Type::T_TIMESTAMP:
        return ['id' => 'date'];

      default:
        return ['id' => 'standard'];
    }
  }

  /**
   * Get the views filter handler.
   *
   * @param array $field_metadata
   *   An array of field metadata.
   *
   * @return array
   *   An array containing the corresponding values for the 'filter' key.
   */
  protected function getViewsFilterPlugin(array $field_metadata) {
    switch ($field_metadata['data_type']) {
      case 'Country':
        $filter = [
          'id' => 'civicrm_entity_in_operator',
          'options callback' => 'CRM_Core_PseudoConstant::country',
        ];

        // Since CiviCRM 5.27 a multi-select is `Select` with `serialize`;
        // isSerialized() also knows API3's legacy names, such as "Multi-Select
        // Country". Without `multi`, the filter compares the whole stored
        // value, which matches only a row holding that one value.
        if (\CRM_Core_BAO_CustomField::isSerialized($field_metadata)) {
          $filter['multi'] = TRUE;
        }

        return $filter;

      case 'StateProvince':
        $filter = [
          'id' => 'civicrm_entity_in_operator',
          'options callback' => 'CRM_Core_PseudoConstant::stateProvince',
        ];

        if (\CRM_Core_BAO_CustomField::isSerialized($field_metadata)) {
          $filter['multi'] = TRUE;
        }

        return $filter;

      case 'ContactReference':
        $filter = [
          'id' => 'civicrm_entity_contact_reference',
        ];
        if (!empty($field_metadata['serialize'])) {
          $filter['multi'] = TRUE;
        }
        return $filter;
    }

    $type = !empty($field_metadata['pseudoconstant']) ? 'pseudoconstant' :
      \CRM_Utils_Array::value($field_metadata['data_type'], \CRM_Core_BAO_CustomField::dataToType());

    switch ($type) {
      case \CRM_Utils_Type::T_BOOLEAN:
        return ['id' => 'boolean', 'accept_null' => TRUE];

      case \CRM_Utils_Type::T_INT:
      case \CRM_Utils_Type::T_FLOAT:
      case \CRM_Utils_Type::T_MONEY:
        return ['id' => 'numeric'];

      case \CRM_Utils_Type::T_ENUM:
      case \CRM_Utils_Type::T_STRING:
      case \CRM_Utils_Type::T_TEXT:
      case \CRM_Utils_Type::T_LONGTEXT:
      case \CRM_Utils_Type::T_URL:
      case \CRM_Utils_Type::T_EMAIL:
        return ['id' => 'string'];

      case \CRM_Utils_Type::T_DATE:
      case \CRM_Utils_Type::T_TIMESTAMP:
        return ['id' => 'civicrm_entity_date'];

      case 'pseudoconstant':
        if ($class_name = SupportedEntities::getEntityTypeDaoClass($field_metadata['entity_type'])) {
          $filter = [
            'id' => 'civicrm_entity_in_operator',
            'options callback' => "{$class_name}::buildOptions",
            'options arguments' => $field_metadata['name'],
          ];
          if (\CRM_Core_BAO_CustomField::isSerialized($field_metadata)) {
            $filter['multi'] = TRUE;
          }

          return $filter;
        }
        else {
          return ['id' => 'standard'];
        }
        break;

      default:
        return ['id' => 'standard'];
    }
  }

  /**
   * Get the views argument handler.
   *
   * @param array $field_metadata
   *   An array of field metadata.
   *
   * @return array
   *   An array containing the corresponding values for the 'argument' key.
   */
  protected function getViewsArgumentPlugin(array $field_metadata) {
    $type = \CRM_Utils_Array::value($field_metadata['data_type'], \CRM_Core_BAO_CustomField::dataToType());

    switch ($type) {
      case \CRM_Utils_Type::T_INT:
      case \CRM_Utils_Type::T_FLOAT:
      case \CRM_Utils_Type::T_MONEY:
        return ['id' => 'numeric'];

      case \CRM_Utils_Type::T_ENUM:
      case \CRM_Utils_Type::T_STRING:
      case \CRM_Utils_Type::T_TEXT:
      case \CRM_Utils_Type::T_LONGTEXT:
      case \CRM_Utils_Type::T_URL:
      case \CRM_Utils_Type::T_EMAIL:
        return ['id' => 'string'];

      case \CRM_Utils_Type::T_DATE:
      case \CRM_Utils_Type::T_TIMESTAMP:
        return ['id' => 'civicrm_entity_date'];

      default:
        return ['id' => 'standard'];
    }
  }

  /**
   * Get the views argument handler.
   *
   * @param array $field_metadata
   *   An array of field metadata.
   *
   * @return array
   *   An array containing the corresponding values for the 'argument' key.
   */
  protected function getViewsRelationshipPlugin(array $field_metadata) {
    switch ($field_metadata['data_type']) {
      case 'ContactReference':
        return [
          'id' => 'standard',
          'base' => 'civicrm_contact',
          'base field' => 'id',
          'label' => $this->t('@label', ['@label' => $field_metadata['label']]),
          'join_id' => isset($field_metadata['serialize']) && $field_metadata['serialize'] ? 'civicrm_entity_contact_reference' : 'standard',
        ];

      default:
        return [];
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function processViewsDataForTextLong($table, FieldDefinitionInterface $field_definition, array &$views_field, $field_column_name) {
    if ($field_column_name === 'value') {
      $views_field['real field'] = $field_definition->getName();
    }

    if ($field_column_name === 'format') {
      $views_field = [];
    }
  }

}
