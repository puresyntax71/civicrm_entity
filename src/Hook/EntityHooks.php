<?php

namespace Drupal\civicrm_entity\Hook;

use Drupal\civicrm_entity\CivicrmEntityAccessHandler;
use Drupal\civicrm_entity\CivicrmEntityListBuilder;
use Drupal\civicrm_entity\CiviCrmEntityViewBuilder;
use Drupal\civicrm_entity\CivicrmEntityViewsData;
use Drupal\civicrm_entity\CiviEntityStorage;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\civicrm_entity\Cache\CacheInvalidatorInterface;
use Drupal\civicrm_entity\CustomRecord\CustomRecordAccessHandler;
use Drupal\civicrm_entity\CustomRecord\CustomRecordDeleteForm;
use Drupal\civicrm_entity\CustomRecord\CustomRecordForm;
use Drupal\civicrm_entity\CustomRecord\CustomRecordListBuilder;
use Drupal\civicrm_entity\CustomRecord\CustomRecordTypeSynchronizer;
use Drupal\civicrm_entity\Entity\CivicrmCustomRecord;
use Drupal\civicrm_entity\Entity\CivicrmEntity;
use Drupal\civicrm_entity\Entity\Sql\CivicrmEntityStorageSchema;
use Drupal\civicrm_entity\Form\CivicrmEntityForm;
use Drupal\civicrm_entity\Routing\CiviCrmEntityRouteProvider;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\ContentEntityType;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * Hook implementations for entities.
 */
class EntityHooks implements LoggerAwareInterface {

  use LoggerAwareTrait;

  /**
   * Whether hook_entity_type_build() is being processed by this module.
   *
   * @var bool
   */
  protected static bool $buildingEntityTypes = FALSE;

  /**
   * Constructor for EntityHooks.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityLastInstalledSchemaRepositoryInterface $entityLastInstalledSchemaRepository,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected ?CiviEntityCapabilityRegistryInterface $capabilityRegistry = NULL,
    protected ?CiviEntityFieldMapper $fieldMapper = NULL,
    protected ?CustomRecordTypeSynchronizer $customRecordTypeSynchronizer = NULL,
    protected ?CacheInvalidatorInterface $cacheInvalidator = NULL,
  ) {
  }

  /**
   * Implements hook_entity_type_build().
   *
   * Populates supported CiviCRM Entity definitions.
   */
  #[Hook('entity_type_build')]
  public function entityTypeBuild(array &$entity_types): void {
    // Building the definitions boots CiviCRM. While CiviCRM resolves its
    // paths it reads Drupal config, and a config override can look up entity
    // types, which rebuilds the definitions and re-enters this hook before the
    // CiviCRM boot has loaded its extensions. Calling the CiviCRM API from that
    // nested build reaches a half-initialized CiviCRM (for example dispatcher
    // listeners of extensions whose files are not loaded yet). Skip the nested
    // build: the outer build adds the CiviCRM entity types and its definitions
    // are the ones that end up cached.
    if (static::$buildingEntityTypes) {
      return;
    }
    static::$buildingEntityTypes = TRUE;
    try {
      $this->buildCivicrmEntityTypes($entity_types);
    }
    catch (\Throwable $e) {
      // A skipped nested build has already cached definitions without the
      // CiviCRM entity types, and this build will not replace them. Clear them
      // so that the next build adds the CiviCRM entity types again.
      $this->entityTypeManager->clearCachedDefinitions();
      throw $e;
    }
    finally {
      static::$buildingEntityTypes = FALSE;
    }
  }

  /**
   * Adds the supported CiviCRM entity types to the entity type definitions.
   *
   * @param array $entity_types
   *   The entity type definitions, keyed by entity type ID.
   */
  protected function buildCivicrmEntityTypes(array &$entity_types): void {
    $supported_entities = SupportedEntities::getInfo();
    $config = \Drupal::config('civicrm_entity.settings');
    $enabled_entity_types = $config->get('enabled_entity_types') ?: [];
    $enable_links_per_type = $config->get('enable_links_per_type') ?: [];
    foreach ($supported_entities as $entity_type_id => $civicrm_entity_info) {
      $clean_entity_type_id = str_replace('_', '-', $entity_type_id);
      $civicrm_entity_name = $civicrm_entity_info['civicrm entity name'];

      if (empty($civicrm_entity_info['label property'])) {
        $this->logger->debug(sprintf('Missing label property: %s', $entity_type_id));
        continue;
      }

      // A multi-record group's records are enabled with the type the group
      // extends, and offer the pages it offers (decision 6).
      // @see docs/multi-record-custom-groups.md
      $custom_record = $civicrm_entity_info['custom record'] ?? NULL;
      $settings_type_id = $custom_record['parent'] ?? $entity_type_id;
      $entity_class = $custom_record ? CivicrmCustomRecord::class : CivicrmEntity::class;

      $entity_type_info = [
        'provider' => 'civicrm_entity',
        'class' => $entity_class,
        'originalClass' => $entity_class,
        'id' => $entity_type_id,
        'component' => $civicrm_entity_info['component'] ?? NULL,
        'civicrm_entity' => $civicrm_entity_name,
        'civicrm_custom_record' => $custom_record,
        'civicrm_entity_ui_exposed' => in_array($settings_type_id, $enabled_entity_types),
        'label' => new TranslatableMarkup('CiviCRM :name', [':name' => $civicrm_entity_info['civicrm entity label']]),
        // @todo add label_singular
        // @todo add label_plural
        // @todo add label_count
        'entity_keys' => [
          'id' => 'id',
          'label' => $this->labelKey($civicrm_entity_name, $civicrm_entity_info['label property']),
        ],
        'base_table' => $civicrm_entity_info['base table'] ?? $entity_type_id,
        'admin_permission' => 'administer civicrm entity',
        'permission_granularity' => 'entity_type',
        'handlers' => [
          'storage' => CiviEntityStorage::class,
          'access' => CivicrmEntityAccessHandler::class,
          'views_data' => CivicrmEntityViewsData::class,
          'storage_schema' => CivicrmEntityStorageSchema::class,
        ],
      ];

      if ($custom_record) {
        $entity_type_info['handlers']['access'] = CustomRecordAccessHandler::class;
        $entity_type_info['constraints'] = ['CivicrmCustomRecord' => []];
      }

      if (in_array($settings_type_id, $enabled_entity_types)) {
        $entity_type_info = array_merge_recursive($entity_type_info, [
          'handlers' => [
            'list_builder' => CivicrmEntityListBuilder::class,
            'view_builder' => CiviCrmEntityViewBuilder::class,
            'route_provider' => [
              'default' => CiviCrmEntityRouteProvider::class,
            ],
            'form' => [
              'default' => CivicrmEntityForm::class,
              'add' => CivicrmEntityForm::class,
              'edit' => CivicrmEntityForm::class,
              'delete' => ContentEntityDeleteForm::class,
            ],
          ],
          // Generate route paths.
          'links' => [
            'canonical' => sprintf('/%s/{%s}', $clean_entity_type_id, $entity_type_id),
            'delete-form' => sprintf('/%s/{%s}/delete', $clean_entity_type_id, $entity_type_id),
            'edit-form' => sprintf('/%s/{%s}/edit', $clean_entity_type_id, $entity_type_id),
            'add-form' => sprintf('/%s/add', $clean_entity_type_id),
            'collection' => sprintf('/admin/structure/civicrm-entity/%s', $clean_entity_type_id),
          ],
          'field_ui_base_route' => "entity.$entity_type_id.collection",
        ]);
        // A record's forms keep it with its parent and return to it.
        if ($custom_record) {
          $entity_type_info['handlers']['list_builder'] = CustomRecordListBuilder::class;
          $entity_type_info['handlers']['form'] = [
            'default' => CustomRecordForm::class,
            'add' => CustomRecordForm::class,
            'edit' => CustomRecordForm::class,
            'delete' => CustomRecordDeleteForm::class,
          ];
        }

        if (!empty($enable_links_per_type) && in_array($settings_type_id, array_keys($enable_links_per_type))) {
          $enable_links = array_filter($enable_links_per_type[$settings_type_id]['values']);

          if (!in_array('view', $enable_links)) {
            unset($entity_type_info['links']['canonical']);
          }

          if (!in_array('delete', $enable_links)) {
            unset($entity_type_info['links']['delete-form']);
          }

          if (!in_array('edit', $enable_links)) {
            unset($entity_type_info['links']['edit-form']);
          }

          if (!in_array('add', $enable_links)) {
            unset($entity_type_info['links']['add-form']);
          }
        }

        if ($config->get('disable_links')) {
          unset(
            $entity_type_info['links']['canonical'],
            $entity_type_info['links']['delete-form'],
            $entity_type_info['links']['edit-form'],
            $entity_type_info['links']['add-form'],
          );
        }
      }

      // Add inline_form handler when inline_entity_form module is enabled.
      if ($this->moduleHandler->moduleExists('inline_entity_form')) {
        $entity_type_info['handlers']['inline_form'] = '\Drupal\inline_entity_form\Form\EntityInlineForm';
      }

      $entity_types[$entity_type_id] = new ContentEntityType($entity_type_info);
    }
  }

  /**
   * The entity label key as the active backend mode spells it.
   *
   * `api4_native` presents API4's field names, and one label key changes
   * spelling with them: Contribution's `contribution_source` is `source`.
   * Left as the API3 spelling, the entity type's label key named a field that
   * no longer existed, and ContentEntityBase::label() fatalled on the missing
   * definition whenever a contribution's label was rendered -- every Views
   * field or display that referenced one (upgrade-test finding F-UT29).
   */
  protected function labelKey(string $civicrm_entity_name, string $label_property): string {
    if ($this->capabilityRegistry === NULL || $this->fieldMapper === NULL || !$this->capabilityRegistry->isApi4Native()) {
      return $label_property;
    }
    $renames = $this->fieldMapper->getLegacyRenames($civicrm_entity_name, [$label_property]);
    return $renames[$label_property] ?? $label_property;
  }

  /**
   * Implements hook_rebuild().
   *
   * Resets the field storage and entity type definitions for civicrm_entity to
   * the active ones. CiviCRM is the authority on these entities' shape and it
   * can change underneath the site, so a mismatch here is normal rather than a
   * pending update, and re-syncing on rebuild is what keeps the entity update
   * manager from reporting one on every cache clear.
   *
   * Only for types Drupal has already installed. Writing a last-installed
   * definition for a type that has none *is* the installation, by the back
   * door: it records the definition without the entity type's own install
   * path -- no hook_entity_type_insert, no storage handler notified, no schema
   * created for anything that needs one. Drush rebuilds caches before it runs
   * post-updates, so an unconditional loop here reached every uninstalled type
   * first and left civicrm_entity_post_update_5000_install_entity_types() with
   * nothing to do on the run that was meant to do it, and left
   * CiviEntityAudit::getFieldTypeDrift() -- which compares last-installed
   * against active -- unable to report drift at all, because any `drush cr`
   * had already overwritten the record it measures against.
   *
   * @see civicrm_entity_post_update_5000_install_entity_types()
   * @see \Drupal\Core\Entity\EntityDefinitionUpdateManager::installEntityType()
   */
  #[Hook('rebuild')]
  public function rebuild(): void {
    // What follows reads CiviCRM's groups and fields, which CiviCRM may still
    // hold in its cache from before a change made to its tables directly: a
    // database restore or import, an SQL edit. A group brought back that way
    // would be read as gone, and its type forgotten. CiviCRM is booted here in
    // any case, and may already have been read earlier in this rebuild.
    $this->cacheInvalidator?->refreshMetadata();

    // Record types follow CiviCRM's groups after a cache rebuild (decision 4
    // in docs/multi-record-custom-groups.md): install the new, forget the
    // vanished. Here rather than in a hook class of its own: Drupal 11.4
    // refuses to invoke() a hook a module implements twice.
    $this->customRecordTypeSynchronizer?->synchronize();

    $supported_entities = SupportedEntities::getInfo();

    foreach (array_keys($supported_entities) as $entity_type_id) {
      if ($this->entityLastInstalledSchemaRepository->getLastInstalledDefinition($entity_type_id) === NULL) {
        continue;
      }

      // Reset field storage definitions.
      $field_storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
      $this->entityLastInstalledSchemaRepository->setLastInstalledFieldStorageDefinitions($entity_type_id, $field_storage_definitions);

      // Reset entity type definition.
      $definition = $this->entityTypeManager->getDefinition($entity_type_id);
      $this->entityLastInstalledSchemaRepository->setLastInstalledDefinition($definition);
    }
  }

}
