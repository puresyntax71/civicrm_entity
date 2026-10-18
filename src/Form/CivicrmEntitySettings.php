<?php

namespace Drupal\civicrm_entity\Form;

use Drupal\civicrm_entity\Api\CiviEntityAudit;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Menu\LocalActionManager;
use Drupal\Core\Menu\LocalTaskManager;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\Routing\RouteBuilderInterface;
use Drupal\filter\FilterFormatInterface;
use Drupal\filter\FilterFormatRepositoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Form for CiviCRM entity settings.
 */
class CivicrmEntitySettings extends ConfigFormBase {

  use AutowireTrait;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The route builder.
   *
   * @var \Drupal\Core\Routing\RouteBuilderInterface
   */
  protected $routeBuilder;

  /**
   * The local action manager.
   *
   * @var \Drupal\Core\Menu\LocalActionManager
   */
  protected $localActionManager;

  /**
   * The local task manager.
   *
   * @var \Drupal\Core\Menu\LocalTaskManager
   */
  protected $localTaskManager;

  /**
   * The menu link manager.
   *
   * @var \Drupal\Core\Menu\MenuLinkManagerInterface
   */
  protected $menuLinkManager;

  /**
   * The render cache manager.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected $cacheRender;

  /**
   * Constructs a \Drupal\system\ConfigFormBase object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The factory for configuration objects.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typedConfigManager
   *   The typed config manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Routing\RouteBuilderInterface $route_builder
   *   The route builder.
   * @param \Drupal\Core\Menu\LocalActionManager $local_action_manager
   *   The local action manager.
   * @param \Drupal\Core\Menu\LocalTaskManager $local_task_manager
   *   The local task manager.
   * @param \Drupal\Core\Menu\MenuLinkManagerInterface $menu_link_manager
   *   The menu link manager.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_render
   *   The render cache manager.
   * @param \Drupal\filter\FilterFormatRepositoryInterface $filterFormatRepository
   *   The filter format repository.
   * @param \Drupal\civicrm_entity\Api\CiviEntityAudit $apiAudit
   *   The API3/API4 capability audit.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    EntityTypeManagerInterface $entity_type_manager,
    RouteBuilderInterface $route_builder,
    #[Autowire(service: 'plugin.manager.menu.local_action')] LocalActionManager $local_action_manager,
    #[Autowire(service: 'plugin.manager.menu.local_task')] LocalTaskManager $local_task_manager,
    MenuLinkManagerInterface $menu_link_manager,
    #[Autowire(service: 'cache.render')] CacheBackendInterface $cache_render,
    protected FilterFormatRepositoryInterface $filterFormatRepository,
    protected CiviEntityAudit $apiAudit,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
    $this->entityTypeManager = $entity_type_manager;
    $this->routeBuilder = $route_builder;
    $this->localActionManager = $local_action_manager;
    $this->localTaskManager = $local_task_manager;
    $this->menuLinkManager = $menu_link_manager;
    $this->cacheRender = $cache_render;
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['civicrm_entity.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'civicrm_entity_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $config = $this->config('civicrm_entity.settings');

    $formats = $this->filterFormatRepository->getAllFormats();
    $form['filter_format'] = [
      '#type' => 'select',
      '#title' => $this->t('Text format'),
      '#description' => $this->t("Rich text from CiviCRM, such as event descriptions, is shown and edited in this format. A value with markup the format's text editor would remove is edited as HTML."),
      '#options' => array_map(function (FilterFormatInterface $filter) {
        return $filter->label();
      }, $formats),
      '#default_value' => $config->get('filter_format') ?: $this->filterFormatRepository->getFallbackFormatId(),
      '#access' => count($formats) > 1 && $this->currentUser()->hasPermission('administer filters'),
      '#attributes' => ['class' => ['filter-list']],
    ];

    // A multi-record group's records follow the type the group extends, so
    // they are neither enabled nor have hooks switched off on their own.
    $civicrm_entity_types = array_filter(
      SupportedEntities::getInfo(),
      static fn(array $info): bool => empty($info['custom record']),
    );
    $record_titles = [];
    foreach (SupportedEntities::getInfo() as $info) {
      if (isset($info['custom record'])) {
        $record_titles[$info['custom record']['parent']][] = $info['custom record']['title'];
      }
    }

    $form['enabled_entity_types'] = [
      '#tree' => TRUE,
      '#type' => 'fieldset',
      '#title' => $this->t('Enabled entity types'),
      '#collapsible' => FALSE,
    ];

    $enabled_entity_types = $config->get('enabled_entity_types') ?? [];
    $enable_links_per_type = $config->get('enable_links_per_type') ?? [];
    $disable_hooks_per_type = $config->get('disable_hooks_per_type') ?? [];
    foreach ($civicrm_entity_types as $key => $entity_info) {
      $form['enabled_entity_types'][$key]['#type'] = 'fieldset';

      $form['enabled_entity_types'][$key]['enabled'] = [
        '#type' => 'checkbox',
        '#title' => $entity_info['civicrm entity label'],
        '#default_value' => in_array($key, $enabled_entity_types),
      ];
      $records = $record_titles[$key] ?? [];
      if ($records) {
        $form['enabled_entity_types'][$key]['enabled']['#description'] = $this->formatPlural(
          count($records),
          'Also the records of the multi-record custom group @groups, with the same pages.',
          'Also the records of the multi-record custom groups @groups, with the same pages.',
          ['@groups' => implode(', ', $records)],
        );
      }

      $form['enabled_entity_types'][$key]['enable_links'] = [
        '#states' => [
          'visible' => [
            ':input[name="enabled_entity_types[' . $key . '][enabled]"]' => ['checked' => TRUE],
          ],
        ],
        '#type' => 'checkboxes',
        '#title' => $this->t('Enable Drupal pages'),
        // @todo Should this be a list of dynamic operations?
        '#options' => [
          'view' => $this->t('View'),
          'add' => $this->t('Add'),
          'edit' => $this->t('Edit'),
          'delete' => $this->t('Delete'),
        ],
        '#default_value' => $enable_links_per_type[$key]['values'] ?? [
          'view',
          'add',
          'edit',
          'delete',
        ],
      ];
    }

    $form['advanced_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Advanced settings'),
      '#open' => FALSE,
    ];

    // Radios rather than a select: this is the only element that renders a
    // description per option, and each of these three needs one. The setting
    // controls two things people conflate -- which API runs an operation, and
    // which field names Drupal ends up with -- and only the third option
    // changes the second.
    $form['advanced_settings']['api_backend'] = [
      '#type' => 'radios',
      '#title' => $this->t('CiviCRM API backend'),
      '#options' => [
        CiviEntityCapabilityRegistryInterface::MODE_AUTO => $this->t('Automatic compatibility routing'),
        CiviEntityCapabilityRegistryInterface::MODE_API3 => $this->t('API3 compatibility mode'),
        CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE => $this->t('API4 native mode'),
      ],
      '#default_value' => $config->get('api_backend') ?: CiviEntityCapabilityRegistryInterface::MODE_FALLBACK,
      '#description' => $this->t('This setting decides two separate things: which CiviCRM API runs each operation, and which field names and types Drupal sees. The first two options all keep the historical Drupal field names, so you can move between them freely. API4 native mode does not, and changing into or out of it changes this site&#039;s entity schema.'),
    ];
    $form['advanced_settings']['api_backend'][CiviEntityCapabilityRegistryInterface::MODE_AUTO]['#description'] = $this->t('Routes each operation to API4 or API3 before it runs, using the compatibility table below and live API4 discovery. Drupal field names and types are unchanged, except that a multi-record custom group&#039;s fields list every record&#039;s value and are read-only. An operation is never retried on the other API once it has started.');
    $form['advanced_settings']['api_backend'][CiviEntityCapabilityRegistryInterface::MODE_API3]['#description'] = $this->t('Runs every record operation through the API3 compatibility client. This is the historical behaviour, the mode to fall back to if an API4 route misbehaves, and what a site upgraded from a release before this setting existed runs until an administrator chooses otherwise. Drupal field names and types are unchanged. Field metadata and CiviCRM settings are still read through API4 and the DAO layer, which every supported CiviCRM provides.');
    $form['advanced_settings']['api_backend'][CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE]['#description'] = $this->t('API4 only, with no API3 compatibility at all. Field names, types and option lists come straight from API4 getFields. One base field is renamed: Contribution&#039;s <code>contribution_source</code> becomes <code>source</code>. The API3-only fields disappear — Contribution loses <code>soft_credit_to</code>, <code>note</code>, <code>batch_id</code>, <code>honor_contact_id</code> and seven more; Contact loses <code>current_employer</code>; Address loses <code>world_region</code>, <code>street_parsing</code>, <code>skip_geocode</code> and <code>fix_address</code>. API4 fields this module has never exposed appear in their place, such as Contact&#039;s primary and billing address, email and phone. Custom fields keep their <code>custom_N</code> names; a multi-record custom group&#039;s fields list every record&#039;s value and are read-only. API3 input spellings such as <code>client_id</code> and <code>contribution_test</code> are no longer accepted. Operations are routed by live API4 discovery instead of the compatibility table below, so anything API4 does not implement is unsupported rather than handled by API3. <strong>Existing field configuration, displays, Views and custom code will need updating.</strong> This is the mode a new installation of CiviCRM Entity starts in, where there is nothing yet to update. Moving an existing site into it, or back out of it, is a deliberate migration rather than a routine setting.');

    $form['advanced_settings']['check_permissions'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enforce CiviCRM permissions'),
      '#default_value' => (bool) $config->get('check_permissions'),
      '#description' => $this->t('CiviCRM API3 does not check CiviCRM permissions unless a caller asks it to, and CiviCRM Entity has always relied on Drupal permissions instead. Enabling this makes API4 operations enforce CiviCRM permissions and access control lists as well. Be aware that anonymous requests, cron, and any user without a linked CiviCRM contact will then be denied, which can break public Views of CiviCRM data.'),
      '#states' => [
        'invisible' => [':input[name="api_backend"]' => ['value' => CiviEntityCapabilityRegistryInterface::MODE_API3]],
      ],
    ];

    try {
      $auditRows = $this->apiAudit->getRows(FALSE);
      $api4Count = count(array_filter($auditRows, static fn(array $row): bool => $row['api4_available']));
      $api3OnlyCount = count(array_filter($auditRows, static fn(array $row): bool => !$row['api4_available']));
      $unregisteredCount = count(array_filter($auditRows, static fn(array $row): bool => !$row['registered']));
      $summary = $this->t('@entities entity types; @api4 with API4; @api3 API3-only; @missing unregistered. Run drush civicrm-entity:api-audit for the field-level report.', [
        '@entities' => count($auditRows),
        '@api4' => $api4Count,
        '@api3' => $api3OnlyCount,
        '@missing' => $unregisteredCount,
      ]);
      // The certification columns describe the compatibility matrix, which
      // API4 native mode does not consult. Say so, rather than leave the table
      // to be read as the routing authority in a mode it does not govern.
      if (($config->get('api_backend') ?: CiviEntityCapabilityRegistryInterface::MODE_FALLBACK) === CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE) {
        $summary = $this->t('@summary The API4 certified and CE adapters columns describe the compatibility matrix, which API4 native mode ignores: it routes on live API4 discovery alone.', ['@summary' => $summary]);
      }
      $form['advanced_settings']['api_status'] = [
        '#type' => 'details',
        '#title' => $this->t('API compatibility status'),
        '#description' => $summary,
        '#open' => FALSE,
      ];
      $form['advanced_settings']['api_status']['table'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Entity'),
          $this->t('API4'),
          $this->t('API4 certified'),
          $this->t('CE adapters'),
          $this->t('Provider'),
          $this->t('Registered'),
          $this->t('Read'),
          $this->t('Create'),
          $this->t('Update'),
          $this->t('Delete'),
        ],
      ];
      foreach ($auditRows as $api3 => $row) {
        $form['advanced_settings']['api_status']['table'][$api3] = [
          'entity' => ['#plain_text' => $row['entity_type']],
          'api4' => ['#plain_text' => $row['api4']],
          'certified' => ['#plain_text' => implode(', ', $row['certified_api4_actions']) ?: $this->t('None')],
          'adapters' => ['#plain_text' => implode(', ', $row['api4_adapter_fields']) ?: $this->t('None')],
          'provider' => ['#plain_text' => $row['provider'] . ' (' . $row['provider_status'] . ')'],
          'registered' => ['#plain_text' => $row['registered'] ? $this->t('Yes') : $this->t('No')],
          'get' => ['#plain_text' => $row['backends']['get']],
          'create' => ['#plain_text' => $row['backends']['create']],
          'update' => ['#plain_text' => $row['backends']['update']],
          'delete' => ['#plain_text' => $row['backends']['delete']],
        ];
      }
    }
    catch (\Throwable $throwable) {
      $form['advanced_settings']['api_status_error'] = [
        '#type' => 'item',
        '#title' => $this->t('API compatibility status'),
        '#markup' => $this->t('The API compatibility audit could not run: @message', ['@message' => $throwable->getMessage()]),
      ];
    }

    $form['advanced_settings']['disable_links'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Disable Drupal pages'),
      '#default_value' => $config->get('disable_links'),
      '#description' => $this->t('Globally disables Drupal versions of view page and, add, edit, and delete forms for all enabled entity types. This option overrides the "per type" Drupal pages.'),
    ];

    $form['advanced_settings']['disable_hooks'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Disable pre/post hooks'),
      '#default_value' => $config->get('disable_hooks'),
      '#description' => $this->t('Not intended for normal use. Provided to temporarily disable Drupal entity hooks for CiviCRM Entity types for special cases, such as migrations. Only disable if you know you need to.'),
    ];

    $form['advanced_settings']['disable_hooks_per_type'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Disable pre/post hooks per entity type'),
      '#description' => $this->t('Pre/post hooks are used by Rules integration, or anytime Drupal CRUD hooks are required for an entity type. They have a performance cost though. Disable pre/post hooks per entity type here.'),
      '#open' => FALSE,
      '#tree' => TRUE,
    ];
    foreach ($civicrm_entity_types as $key => $entity_info) {
      $form['advanced_settings']['disable_hooks_per_type'][$key] = [
        '#type' => 'checkbox',
        '#title' => $entity_info['civicrm entity label'],
        '#default_value' => !empty($disable_hooks_per_type[$key]) ?? 0,
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    parent::submitForm($form, $form_state);
    $enabled_entity_types = [];
    $enable_links_per_type = [];
    foreach ($form_state->getValue('enabled_entity_types') as $entity_type => $value) {
      if ($value['enabled']) {
        $enabled_entity_types[] = $entity_type;
        $enable_links_per_type[$entity_type]['values'] = $value['enable_links'];
      }
    }

    $this->warnOnBackendChange(
      (string) ($this->config('civicrm_entity.settings')->get('api_backend') ?: CiviEntityCapabilityRegistryInterface::MODE_FALLBACK),
      (string) $form_state->getValue('api_backend'),
    );

    // A multi-record group's records follow their parent's hook switch.
    // CustomRecordHookSubscriber asks the parent; CiviCrmEventSubscriber,
    // which forwards an API4 delete of a record, asks the record type.
    $disable_hooks_per_type = $form_state->getValue('disable_hooks_per_type') ?: [];
    foreach (SupportedEntities::getInfo() as $entity_type_id => $info) {
      if (isset($info['custom record'])) {
        $disable_hooks_per_type[$entity_type_id] = $disable_hooks_per_type[$info['custom record']['parent']] ?? 0;
      }
    }
    $form_state->setValue('disable_hooks_per_type', $disable_hooks_per_type);

    $this->config('civicrm_entity.settings')
      ->set('filter_format', $form_state->getValue('filter_format'))
      ->set('api_backend', $form_state->getValue('api_backend'))
      ->set('check_permissions', (bool) $form_state->getValue('check_permissions'))
      ->set('enabled_entity_types', $enabled_entity_types)
      ->set('disable_hooks', $form_state->getValue('disable_hooks'))
      ->set('disable_links', $form_state->getValue('disable_links'))
      ->set('enable_links_per_type', $enable_links_per_type)
      ->set('disable_hooks_per_type', $form_state->getValue('disable_hooks_per_type'))
      ->save();

    // Need to rebuild derivative routes.
    $this->entityTypeManager->clearCachedDefinitions();
    $this->routeBuilder->rebuild();
    $this->localActionManager->clearCachedDefinitions();
    $this->localTaskManager->clearCachedDefinitions();
    $this->cacheRender->deleteAll();
    // Base fields feed Views data: enabling an entity type, or crossing the
    // api4_native boundary, changes both, and clearing entity definitions does
    // not reach the Views data cache. The tag is harmless without Views.
    Cache::invalidateTags(['views_data']);
  }

  /**
   * Warns when a save crosses the API4-native boundary.
   *
   * Moving between `auto` and `api3` changes which API runs an
   * operation and nothing else. Moving into or out of `api4_native` renames
   * base fields, and the cache rebuild this form already performs cannot
   * rewrite configuration which refers to a field by its old name.
   *
   * Deliberately a warning rather than a form error: the choice is a
   * legitimate one, it just should not be made by accident.
   *
   * @see docs/api4-native-mode.md
   */
  private function warnOnBackendChange(string $previous, string $selected): void {
    $native = CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE;
    if ($previous === $selected || ($previous !== $native && $selected !== $native)) {
      return;
    }
    $this->messenger()->addWarning($selected === $native
      ? $this->t('API4 native mode presents API4 field names and types. Contribution&#039;s <code>contribution_source</code> is now <code>source</code>, and the API3-only fields are gone: Contribution&#039;s <code>soft_credit_to</code>, <code>note</code>, <code>batch_id</code> and others, Contact&#039;s <code>current_employer</code>, Address&#039;s <code>world_region</code>. Review any field configuration, displays, Views or custom code that used them, then run <code>drush civicrm-entity:config-rewrite --from=api3</code> (naming whichever backend the configuration was authored under) to rewrite what can be rewritten and list what cannot. <code>drush civicrm-entity:api-audit</code> shows what this mode routes and what it leaves unsupported.')
      : $this->t('Leaving API4 native mode restores the API3-compatible field names and the API3-only fields. Any configuration created while API4 native mode was active still refers to the API4 names; run <code>drush civicrm-entity:config-rewrite --from=api4_native</code> to rewrite it.'));
  }

}
