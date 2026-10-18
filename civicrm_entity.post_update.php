<?php

/**
 * @file
 * Post update functions for CiviCRM Entity.
 *
 * The 5.0.x post-updates carry a numeric prefix because Drupal runs a module's
 * post-updates in alphabetical order of their function names, and these three
 * have to run in a particular one: entity types have to be installed before the
 * Activity filters are renamed, and both before the audit reads the result. Two
 * of them were named without a prefix during development, when
 * `api4_upgrade_audit` sorted ahead of `install_entity_types` and reported the
 * renamed fields it should have been reading after the fact.
 *
 * There is no hook_removed_post_updates() for the old names. 5.0.x has not been
 * released, so no site has run them: an entry declaring them removed would only
 * assert something untrue about a version that never existed.
 *
 * `entity_bundles` and `views_data` keep their names. They shipped in 4.0.x and
 * every upgraded site has already run them, so where they now sort is moot.
 */

use Drupal\civicrm_entity\Hook\RequirementsHooks;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\civicrm_entity\Update\CiviEntityTypeInstaller;
use Drupal\Core\Utility\UpdateException;

/**
 * Enable bundle support for CiviCRM Entity entity types.
 */
function civicrm_entity_post_update_entity_bundles(&$sandbox) {
  // An empty post_update hook triggers a cache rebuild, which ensures that
  // our new hooks and route changes are discovered.
}

/**
 * Rebuild Views cache for improved support.
 */
function civicrm_entity_post_update_views_data() {
  // Discover the new civicrm_views_query plugin.
  \Drupal::service('plugin.manager.views.query')->clearCachedDefinitions();
  // Rebuild CiviCRM Entity views data (database and query_id keys.)
  \Drupal::service('views.views_data')->clear();
}

/**
 * Installs CiviCRM Entity entity types Drupal has not yet installed.
 *
 * Entity types are now registered for every CiviCRM entity this module knows
 * about, whether or not the component or extension behind it is enabled (see
 * SupportedEntities::getInfo()). Earlier releases removed the types CiviCRM did
 * not report, so a site upgraded from one of them has never installed, for
 * example, civicrm_case without CiviCase or civicrm_grant without civigrant.
 * Drupal reports those as "needs to be installed" until something installs
 * them; this is the same call core's module installer makes for the types
 * present at install time.
 *
 * The storage schema handler creates no tables for these types, so installing
 * one records its definition and nothing more.
 */
function civicrm_entity_post_update_5000_install_entity_types(): ?string {
  /** @var \Drupal\civicrm_entity\Update\CiviEntityTypeInstaller $installer */
  $installer = \Drupal::service(CiviEntityTypeInstaller::class);
  $result = $installer->installMissing();
  $installed = $result['installed'];
  $failed = $result['failed'];
  if (!$installed && !$failed) {
    return NULL;
  }
  $message = $installed
    ? 'Installed CiviCRM Entity entity types: ' . implode(', ', $installed) . '.'
    : '';
  if ($failed) {
    $message .= ' Could not install: ' . implode('; ', array_map(
      static fn(string $id, string $error): string => "$id ($error)",
      array_keys($failed),
      $failed,
    )) . '.';
    throw new UpdateException(trim($message));
  }
  return trim($message);
}

/**
 * Renames Activity's contact filters to the names 5.0.x publishes.
 *
 * 4.0.8's Views data gave Activity two filter-only entries, `assignee_id` and
 * `target_id`, carrying the contact-record filter plugin. 5.0.x publishes that
 * plugin on `assignee_contact_id` and `target_contact_id` instead, which is
 * what the base fields have always been called, and drops the old pair. Every
 * View authored on 4.0.x that filtered on an Activity's assignee or target
 * therefore has a broken handler the moment this update runs, in every backend
 * mode, and nothing else repairs it.
 *
 * Uses the same traversal `drush civicrm-entity:config-rewrite --static` runs,
 * which is Views-only and consults no CiviCRM metadata, so it works on a site
 * whose CiviCRM cannot boot during the update.
 *
 * @see \Drupal\civicrm_entity\Api\CiviEntityConfigRewriter::STATIC_RENAMES
 */
function civicrm_entity_post_update_5001_rename_activity_contact_views_filters(): ?string {
  /** @var \Drupal\civicrm_entity\Api\CiviEntityConfigRewriter $rewriter */
  $rewriter = \Drupal::service('civicrm_entity.config_rewriter');
  $rows = $rewriter->applyStatic();

  $views = array_values(array_unique(array_column(
    array_filter(
      $rows,
      static fn(array $row): bool => $row['location'] !== 'error' && $row['to'] !== NULL,
    ),
    'config',
  )));
  $errors = $rewriter->getErrors();

  $message = $views
    ? 'Renamed the Activity assignee and target Views filters in: ' . implode(', ', $views) . '.'
    : NULL;
  if ($errors) {
    // A View that will not save is worth naming, but not worth failing the
    // update over: everything else has already been rewritten.
    $message = trim(($message ?? '') . ' Could not rewrite: ' . implode('; ', array_map(
      static fn(array $row): string => $row['config'] . ' (' . $row['error'] . ')',
      $errors,
    )) . '. Re-run `drush civicrm-entity:config-rewrite --static --apply` once fixed.');
  }

  return $message;
}

/**
 * Records the API3/API4 compatibility audit that update_11001() used to run.
 *
 * Until 2026-09-01, civicrm_entity_update_11001() ran the full capability and
 * configuration audit inside the update runner. That bootstraps CiviCRM and
 * reads every entity's metadata during `drush updb`, and a CiviCRM that cannot
 * boot answers by ending the process, which no catch block contains. The update
 * hook now only pins the backend mode; the audit runs here, where a CiviCRM
 * that is not configured is recorded rather than fatal.
 *
 * Writes the same two state keys the update hook wrote:
 * `civicrm_entity.api4_upgrade_audit` and
 * `civicrm_entity.api4_forced_api3_entities`. The latter is read by
 * CiviEntityCapabilityRegistry::getBackend() in `auto` to keep an entity whose
 * installed configuration names uncertified fields on API3. Sites that already
 * ran the audit from update_11001() get a refreshed result rather than a skip.
 */
function civicrm_entity_post_update_5002_api4_upgrade_audit(): string {
  $state = \Drupal::state();
  $time = \Drupal::time()->getRequestTime();
  try {
    \Drupal::service('civicrm')->initialize();
    if (!defined('CIVICRM_DSN')) {
      throw new \RuntimeException('CIVICRM_DSN is not defined.');
    }
  }
  catch (\Throwable $throwable) {
    $state->set('civicrm_entity.api4_upgrade_audit', ['timestamp' => $time, 'error' => $throwable->getMessage()]);
    return 'The CiviCRM Entity API compatibility audit was skipped because CiviCRM could not be initialised: ' . $throwable->getMessage() . ' Run `drush civicrm-entity:api-audit` once CiviCRM is available.';
  }
  try {
    /** @var \Drupal\civicrm_entity\Api\CiviEntityAudit $audit */
    $audit = \Drupal::service('civicrm_entity.audit');
    $rows = $audit->getRows(TRUE);
    $unknownFields = $audit->getUnknownConfigurationFields();
    $forcedApi3 = array_keys($unknownFields);
    $state->set('civicrm_entity.api4_forced_api3_entities', $forcedApi3);
    $unknownReferences = [];
    foreach ($rows as $row) {
      if (!$row['registered'] && $row['configuration_references']) {
        $unknownReferences[$row['entity_type']] = $row['configuration_references'];
      }
    }
    $state->set('civicrm_entity.api4_upgrade_audit', [
      'timestamp' => $time,
      'schema_manifest' => CiviEntitySchemaManifest::VERSION,
      'entity_count' => count($rows),
      'unregistered' => array_keys(array_filter($rows, static fn(array $row): bool => !$row['registered'])),
      'unknown_configuration_references' => $unknownReferences,
      'unknown_configuration_fields' => $unknownFields,
      'forced_api3_entities' => $forcedApi3,
    ]);
  }
  catch (\Throwable $throwable) {
    $state->set('civicrm_entity.api4_upgrade_audit', ['timestamp' => $time, 'error' => $throwable->getMessage()]);
    return 'The CiviCRM Entity API compatibility audit failed: ' . $throwable->getMessage() . ' Run `drush civicrm-entity:api-audit` for the report.';
  }
  return $forcedApi3
    ? 'Recorded the CiviCRM Entity API compatibility audit. Installed configuration names uncertified fields on: ' . implode(', ', $forcedApi3) . '. These entity types stay on API3 under automatic routing until reviewed with `drush civicrm-entity:api-audit`.'
    : 'Recorded the CiviCRM Entity API compatibility audit; no installed configuration names uncertified fields.';
}

/**
 * Reports integration submodules which the site may want to enable.
 *
 * Deliberately does not install anything. Enabling a module changes what the
 * site does and rebuilds the container mid-update, which is not a decision an
 * update hook should make on the administrator's behalf. The available
 * integrations are reported here and in the module's status report instead.
 *
 * civicrm_entity_bundles is reported separately and more firmly than the rest.
 * The others are optional extras; that one is load-bearing when the site has
 * bundle-scoped displays or fields, which do not load at all without it.
 */
function civicrm_entity_post_update_5003_report_integration_submodules(): ?string {
  // Reuses the status report's own lookups rather than repeating the lists.
  $requirements = \Drupal::service(RequirementsHooks::class);
  $available = $requirements->getAvailableIntegrations();

  $messages = [];
  if ($available) {
    $messages[] = 'The dependencies for these CiviCRM Entity integrations are installed but the integrations are not enabled: '
      . implode(', ', $available)
      . '. Enable the ones you need, for example with `drush en ' . implode(' ', $available) . '`.';
  }
  if ($bundles = $requirements->getBundleScopedConfigurationMessage()) {
    $messages[] = (string) $bundles;
  }

  return $messages ? implode(' ', $messages) : NULL;
}

/**
 * Fixes the text area settings of saved CiviCRM form displays.
 *
 * FieldDefinitionProvider put CiviCRM's row count for a long text field at the
 * top of its default form display component, where no widget reads it and no
 * configuration schema allows it, and a form display saved from those defaults
 * kept it. The count now goes into the widget's settings, and the
 * `civicrm_entity_textarea` widget has a schema for them. A display saved
 * before that holds the widget's row count as a string.
 *
 * Removes the misplaced key and saves each display it touches, or that has
 * such a widget, which casts the settings to the schema. Their values are
 * left as they are: they are what the forms already show.
 *
 * Edits the stored configuration rather than saving the displays as entities,
 * which would build their field definitions from CiviCRM's metadata for a
 * change that needs none.
 */
function civicrm_entity_post_update_5004_text_area_widget_settings(): ?string {
  $configFactory = \Drupal::configFactory();
  $updated = [];
  foreach ($configFactory->listAll('core.entity_form_display.civicrm_') as $name) {
    $config = $configFactory->getEditable($name);
    $save = FALSE;
    foreach ($config->get('content') ?? [] as $field => $component) {
      if (!is_array($component)) {
        continue;
      }
      if (array_key_exists('rows', $component)) {
        $config->clear("content.$field.rows");
        $save = TRUE;
      }
      if (($component['type'] ?? NULL) === 'civicrm_entity_textarea' && !is_int($component['settings']['rows'] ?? 0)) {
        $save = TRUE;
      }
    }
    if ($save) {
      // Untrusted, so that the settings are cast to their schema.
      $config->save();
      $updated[] = $name;
    }
  }
  return $updated ? 'Updated the text area settings of: ' . implode(', ', $updated) . '.' : NULL;
}

/**
 * Casts the options of saved Views to the schema their plugins now have.
 *
 * Several Views plugins had no configuration schema for their options, so a
 * View saved with them kept the options as the form sent them: numbers and
 * flags as strings, flags as integers. Each View that uses one is saved again,
 * untrusted, which casts the options to the schema; their values stay.
 *
 * A View that will not save is named rather than failing the update.
 */
function civicrm_entity_post_update_5005_cast_views_plugin_options(): ?string {
  $plugins = [
    'civicrm_entity_custom_field',
    'civicrm_entity_activity_end_datetime',
    'civicrm_entity_mailing_event',
    'civicrm_entity_mailing_event_opened_rate',
    'civicrm_entity_distance',
    'civicrm_entity_civicrm_activity_contact_record',
    'civicrm_entity_civicrm_address_proximity',
    'civicrm_entity_activity_contact',
    'civicrm_entity_civicrm_contact_user',
    'civicrm_entity_civicrm_relationship',
    'civicrm_entity_reverse_location',
    'civicrm_entity_reverse_location_phone',
    'civicrm_entity_reverse_website_type',
    'civicrm_entity_contact_checksum',
    'civicrm_views_query',
    'current_user_contact_subtype',
    'entity:civicrm_contact',
    // The formatters a custom field's Views handler defaults to.
    'civicrm_entity_custom_multi_value',
    'civicrm_entity_contact_reference',
  ];
  $uses = static function (array $options) use (&$uses, $plugins): bool {
    foreach ($options as $key => $value) {
      if (is_array($value) ? $uses($value) : in_array($key, ['plugin_id', 'type', 'default_argument_type'], TRUE) && in_array($value, $plugins, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  };

  $configFactory = \Drupal::configFactory();
  $updated = [];
  $failed = [];
  foreach ($configFactory->listAll('views.view.') as $name) {
    $config = $configFactory->getEditable($name);
    if (!$uses($config->get('display') ?? [])) {
      continue;
    }
    $before = $config->getRawData();
    try {
      $config->save();
    }
    catch (\Throwable $throwable) {
      $failed[] = "$name ({$throwable->getMessage()})";
      continue;
    }
    if ($config->getRawData() !== $before) {
      $updated[] = $name;
    }
  }

  $messages = [];
  if ($updated) {
    $messages[] = 'Cast the CiviCRM Entity plugin options of: ' . implode(', ', $updated) . '.';
  }
  if ($failed) {
    $messages[] = 'Could not save: ' . implode('; ', $failed) . '.';
  }
  return $messages ? implode(' ', $messages) : NULL;
}
