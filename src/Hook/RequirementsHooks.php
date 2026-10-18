<?php

namespace Drupal\civicrm_entity\Hook;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\CustomRecord\CustomRecordTypeSynchronizer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\filter\FilterFormatRepositoryInterface;

/**
 * Status report entries for the API3/API4 compatibility layer.
 *
 * Implemented as hook_runtime_requirements() rather than hook_requirements().
 * The latter is deprecated as of Drupal 11.3 in favour of separate runtime,
 * update and install-time checks, and everything here is runtime status: it
 * neither blocks installation nor gates an update.
 *
 * @see https://www.drupal.org/node/3549685
 */
class RequirementsHooks {

  use StringTranslationTrait;

  /**
   * Optional integrations and the contributed modules they need.
   */
  private const array INTEGRATIONS = [
    'civicrm_entity_vbo' => ['views_bulk_operations'],
    'civicrm_entity_rules' => ['rules', 'typed_data'],
    'civicrm_entity_search_api' => ['search_api'],
    'civicrm_entity_field_group' => ['civicrm_entity_bundles', 'field_group'],
    'civicrm_entity_ds' => ['civicrm_entity_bundles', 'ds'],
  ];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected ModuleHandlerInterface $moduleHandler,
    protected ModuleExtensionList $moduleExtensionList,
    protected UrlGeneratorInterface $urlGenerator,
    protected ?CustomRecordTypeSynchronizer $customRecordTypeSynchronizer = NULL,
    protected ?FilterFormatRepositoryInterface $filterFormatRepository = NULL,
  ) {
  }

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $config = $this->configFactory->get('civicrm_entity.settings');
    // Mirrors CiviEntityCapabilityRegistry::getMode(): an absent or unknown
    // value runs as the fallback mode, so the status report has to say so too
    // rather than name whatever the config object happens to hold.
    $backend = $config->get('api_backend');
    if (!in_array($backend, CiviEntityCapabilityRegistryInterface::MODES, TRUE)) {
      $backend = CiviEntityCapabilityRegistryInterface::MODE_FALLBACK;
    }
    $native = $backend === CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE;

    $requirements['civicrm_entity_api_backend'] = [
      'title' => $this->t('CiviCRM Entity API backend'),
      'value' => match ($backend) {
        CiviEntityCapabilityRegistryInterface::MODE_API3 => $this->t('API3 compatibility mode'),
        CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE => $this->t('API4 native mode'),
        default => $this->t('Automatic compatibility routing'),
      },
      'description' => $native
        ? $this->t('Field names and types come from API4 getFields. Run <code>drush civicrm-entity:api-audit</code> for the per-entity report.')
        : $this->t('Field names and types come from API3 getfields. Run <code>drush civicrm-entity:api-audit</code> for the per-entity report.'),
      'severity' => RequirementSeverity::Info,
    ];

    // Native mode presents a different live schema from the API3-compatible
    // modes, and the status report explains the implications.
    //
    // Info rather than Warning: this is what config/install ships, so every
    // fresh site would otherwise raise a standing warning about its own
    // default with no action that clears it, which is how administrators
    // learn to stop reading the status report. The unfrozen identity is a
    // property of the mode, not a fault. A site that *switches* into native
    // is warned at the moment it does so, by the settings form.
    if ($native) {
      $requirements['civicrm_entity_api4_native'] = [
        'title' => $this->t('CiviCRM Entity schema identity'),
        'value' => $this->t('Not frozen'),
        'description' => $this->t('API4 native mode presents API4 field names and types directly, using API4 metadata as the live schema. This is what a new installation of CiviCRM Entity is configured with; a site upgraded from an earlier release runs <code>api3</code> instead unless an administrator changed it. The cost of the mode is that a CiviCRM upgrade which changes API4 metadata can change Drupal base field types, and can add or remove base fields, so run <code>drush civicrm-entity:api-audit</code> after every CiviCRM upgrade. Configuration authored under one of the API3-compatible modes refers to fields this mode does not have, such as <code>world_region</code>, <code>current_employer</code> or Contribution&#039;s <code>soft_credit_to</code>; <code>drush civicrm-entity:config-rewrite --from=api3</code> lists what is affected. The <a href=":url">settings form</a> has the other two modes.', [
          ':url' => $this->urlGenerator->generateFromRoute('civicrm_entity.settings'),
        ]),
        'severity' => RequirementSeverity::Info,
      ];
    }

    // Enforcing CiviCRM permissions is off by default because API3 never
    // checked them. Turning it on denies anonymous and cron requests, so say
    // so rather than leaving an administrator to discover it from a broken
    // View.
    if ($backend !== CiviEntityCapabilityRegistryInterface::MODE_API3 && $config->get('check_permissions')) {
      $requirements['civicrm_entity_check_permissions'] = [
        'title' => $this->t('CiviCRM Entity permission enforcement'),
        'value' => $this->t('Enabled'),
        'description' => $this->t('API4 operations enforce CiviCRM permissions. Anonymous requests, cron, and users without a linked CiviCRM contact will be denied, which can break public Views of CiviCRM data. Disable this on the <a href=":url">settings form</a> to restore the historical API3 behaviour.', [
          ':url' => $this->urlGenerator->generateFromRoute('civicrm_entity.settings'),
        ]),
        'severity' => RequirementSeverity::Warning,
      ];
    }

    // Bundle-scoped configuration is not merely unused without the bundles
    // module: the entity types have no bundles for it to attach to, so the
    // displays and fields it names never load. A 4.0.x site that used bundles
    // and upgraded without enabling the submodule loses them silently.
    if ($message = $this->getBundleScopedConfigurationMessage()) {
      $requirements['civicrm_entity_bundles_required'] = [
        'title' => $this->t('CiviCRM Entity bundles'),
        'value' => $this->t('Required by installed configuration'),
        'description' => $message,
        'severity' => RequirementSeverity::Warning,
      ];
    }

    // Configuration naming a multi-record group's record type which no longer
    // exists is kept rather than deleted (decision 4 in
    // docs/multi-record-custom-groups.md), so it has to be pointed out.
    if ($orphaned = $this->customRecordTypeSynchronizer?->getOrphanedConfiguration()) {
      $requirements['civicrm_entity_custom_record_orphans'] = [
        'title' => $this->t('CiviCRM Entity custom record types'),
        'value' => $this->formatPlural(
          count($orphaned),
          '1 configuration item names a missing record type',
          '@count configuration items name missing record types',
        ),
        'description' => $this->t('These name the records of a multi-record custom group that is disabled, deleted or has no fields, or whose records have no entity type in the selected API backend mode: record types exist in <code>auto</code> and <code>api4_native</code> only. They are kept, and work again when the group or the mode returns: @names', [
          '@names' => implode(', ', $orphaned),
        ]),
        'severity' => RequirementSeverity::Warning,
      ];
    }

    // A new site renders rich text through Basic HTML where there is one (punch
    // list J6). One upgraded from 4.0.x keeps the setting it had, and the
    // fallback format may show the HTML as tags.
    if (!$config->get('filter_format') && ($fallback = $this->getEscapingFallbackFormat())) {
      $requirements['civicrm_entity_filter_format'] = [
        'title' => $this->t('CiviCRM Entity text format'),
        'value' => $this->t('Not chosen'),
        'description' => $this->t('Rich text from CiviCRM, such as event descriptions, is shown with its HTML tags: no text format is chosen for it, and the fallback format, %format, escapes HTML. Choose one on the <a href=":url">settings form</a>.', [
          '%format' => $fallback,
          ':url' => $this->urlGenerator->generateFromRoute('civicrm_entity.settings'),
        ]),
        'severity' => RequirementSeverity::Warning,
      ];
    }

    if ($available = $this->getAvailableIntegrations()) {
      $requirements['civicrm_entity_integrations'] = [
        'title' => $this->t('CiviCRM Entity integrations'),
        'value' => $this->formatPlural(
          count($available),
          '1 available but not enabled',
          '@count available but not enabled',
        ),
        'description' => $this->t('The dependencies for these integrations are installed: @modules.', [
          '@modules' => implode(', ', $available),
        ]),
        'severity' => RequirementSeverity::Info,
      ];
    }

    return $requirements;
  }

  /**
   * Gets the fallback format's label if it escapes HTML and has an alternative.
   *
   * Without an alternative there is nothing to choose, and nothing that would
   * clear the warning.
   */
  protected function getEscapingFallbackFormat(): ?string {
    $fallbackId = $this->filterFormatRepository?->getFallbackFormatId();
    if ($fallbackId === NULL) {
      return NULL;
    }
    $formats = $this->filterFormatRepository->getAllFormats();
    $restrictions = isset($formats[$fallbackId]) ? $formats[$fallbackId]->getHtmlRestrictions() : FALSE;
    // Escaping allows no element at all.
    if (count($formats) < 2 || !is_array($restrictions) || ($restrictions['allowed'] ?? NULL) !== []) {
      return NULL;
    }
    return $formats[$fallbackId]->label();
  }

  /**
   * Warns when installed configuration needs the bundles submodule.
   *
   * A TranslatableMarkup rather than two strings, because the status report and
   * the post-update reporter have to say the same thing and a sentence written
   * twice becomes two sentences. It carries no markup for that reason: the
   * post-update prints its return value as text.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The warning, or NULL when the module is enabled or nothing needs it.
   */
  public function getBundleScopedConfigurationMessage(): ?TranslatableMarkup {
    if ($this->moduleHandler->moduleExists('civicrm_entity_bundles')) {
      return NULL;
    }
    $scoped = $this->getBundleScopedConfiguration();
    if (!$scoped) {
      return NULL;
    }
    $types = [];
    foreach ($scoped as $entityTypeId => $bundles) {
      $types[] = $entityTypeId . ' (' . implode(', ', $bundles) . ')';
    }
    return $this->t('Installed configuration is scoped to CiviCRM Entity bundles which do not exist while the civicrm_entity_bundles module is disabled, so those displays and fields never load: @types. Enable it with: drush en civicrm_entity_bundles', [
      '@types' => implode(', ', $types),
    ]);
  }

  /**
   * Finds configuration scoped to a bundle other than the entity type itself.
   *
   * Without civicrm_entity_bundles every CiviCRM Entity type has exactly one
   * bundle, named after the type, so a display or field whose bundle segment is
   * anything else was authored against the submodule. That is the whole test:
   * `core.entity_form_display.civicrm_activity.meeting.default` names a bundle,
   * `core.entity_form_display.civicrm_activity.civicrm_activity.default` does
   * not.
   *
   * Reads configuration names rather than loading the objects. A display whose
   * bundle does not exist may not load at all, which is exactly the case this
   * has to detect.
   *
   * @return array<string, string[]>
   *   Drupal entity type ID => the bundles named by installed configuration.
   */
  public function getBundleScopedConfiguration(): array {
    $prefixes = [
      'core.entity_form_display.civicrm_',
      'core.entity_view_display.civicrm_',
      'field.field.civicrm_',
    ];
    $found = [];
    foreach ($prefixes as $prefix) {
      foreach ($this->configFactory->listAll($prefix) as $name) {
        // Both shapes are `<prefix>.<entity type>.<bundle>.<rest>`, and an
        // entity type ID never contains a dot, so the positions are fixed.
        $parts = explode('.', $name);
        if (count($parts) < 5 || $parts[3] === $parts[2]) {
          continue;
        }
        $found[$parts[2]][$parts[3]] = $parts[3];
      }
    }
    ksort($found);
    return array_map(
      static function (array $bundles): array {
        ksort($bundles);
        return array_values($bundles);
      },
      $found,
    );
  }

  /**
   * Lists integrations whose dependencies are installed but which are not.
   *
   * Public because the post-update reporter needs the same answer, and one
   * implementation is better than two lists drifting apart.
   *
   * @return string[]
   *   Machine names of installable, not-yet-enabled integration submodules.
   */
  public function getAvailableIntegrations(): array {
    $available = [];
    foreach (self::INTEGRATIONS as $integration => $dependencies) {
      if ($this->moduleHandler->moduleExists($integration)) {
        continue;
      }
      foreach ($dependencies as $dependency) {
        if (!$this->moduleHandler->moduleExists($dependency)) {
          continue 2;
        }
      }
      // An integration that core cannot install is not worth suggesting.
      if (!$this->moduleExtensionList->exists($integration)) {
        continue;
      }
      $available[] = $integration;
    }
    return $available;
  }

}
