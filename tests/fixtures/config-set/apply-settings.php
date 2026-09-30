<?php

/**
 * @file
 * Applies civicrm_entity.settings for the configuration set.
 *
 * Usage:
 * @code
 * drush php:script apply-settings.php -- --all
 * drush php:script apply-settings.php -- /path/to/civicrm_entity.settings.yml
 * @endcode
 *
 * `--all` exposes every civicrm_* entity type registered on the site. Passing a
 * file instead applies the `enabled_entity_types` recorded in an exported set
 * (`<set-root>/settings/civicrm_entity.settings.yml`).
 *
 * The settings object is MERGED, never replaced. `api_backend` and
 * `check_permissions` are never read, written or copied: they select the
 * CiviCRM API layer and the permission mode, which are properties of the target
 * site, not of the configuration set.
 *
 * A container rebuild (drush cr) is required afterwards, because civicrm_entity
 * declares container_rebuild_required and its entity type definitions change
 * with enabled_entity_types.
 *
 * Runs on civicrm_entity 4.0.8 and 5.0.x.
 */

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\Cache;

require_once __DIR__ . '/lib.php';

/**
 * Keys copied verbatim from a settings file when present.
 */
const CE_SETTINGS_OPTIONAL_KEYS = [
  'filter_format',
  'disable_hooks',
  'disable_links',
  'disable_hooks_per_type',
];

/**
 * Keys that are never set, unset or copied.
 */
const CE_SETTINGS_FORBIDDEN_KEYS = ['api_backend', 'check_permissions'];

$args = $extra ?? [];
if (!$args) {
  print "ERROR: pass --all or a path to a civicrm_entity.settings.yml file.\n";
  print "  drush php:script apply-settings.php -- --all\n";
  print "  drush php:script apply-settings.php -- <set-root>/settings/civicrm_entity.settings.yml\n";
  return 1;
}

$all = in_array('--all', $args, TRUE);
$source = [];
$source_label = '--all';

if (!$all) {
  $path = NULL;
  foreach ($args as $arg) {
    if (!str_starts_with($arg, '-')) {
      $path = $arg;
      break;
    }
  }
  if ($path === NULL || !is_file($path)) {
    printf("ERROR: settings file not found: %s\n", $path ?? '(none given)');
    return 1;
  }
  $source = Yaml::decode(file_get_contents($path)) ?: [];
  $source_label = $path;
}

$config = \Drupal::configFactory()->getEditable('civicrm_entity.settings');
$before = $config->getRawData();

// Resolve the entity types to expose.
if ($all) {
  $types = ce_civicrm_types();
  $enabled = array_combine($types, $types);
}
else {
  $enabled = $source['enabled_entity_types'] ?? [];
  if (!is_array($enabled)) {
    $enabled = [];
  }
}

$changes = [];

$old_enabled = $before['enabled_entity_types'] ?? [];
if ($old_enabled != $enabled) {
  $changes[] = sprintf(
    'enabled_entity_types: %d -> %d types',
    count(is_array($old_enabled) ? $old_enabled : []),
    count($enabled)
  );
}
$config->set('enabled_entity_types', $enabled);

// Every enabled type gets the full set of entity links, so the generated views
// can carry an `operations` field and the canonical routes exist.
$links = [];
foreach ($enabled as $type) {
  $links[$type] = [
    'values' => [
      'view' => 'view',
      'add' => 'add',
      'edit' => 'edit',
      'delete' => 'delete',
    ],
  ];
}
$old_links = $before['enable_links_per_type'] ?? [];
if ($old_links != $links) {
  $changes[] = sprintf(
    'enable_links_per_type: %d -> %d types',
    count(is_array($old_links) ? $old_links : []),
    count($links)
  );
}
$config->set('enable_links_per_type', $links);

foreach (CE_SETTINGS_OPTIONAL_KEYS as $key) {
  if (!array_key_exists($key, $source)) {
    continue;
  }
  if (($before[$key] ?? NULL) != $source[$key]) {
    $changes[] = sprintf('%s: %s -> %s', $key, ce_settings_scalar($before[$key] ?? NULL), ce_settings_scalar($source[$key]));
  }
  $config->set($key, $source[$key]);
}

foreach (CE_SETTINGS_FORBIDDEN_KEYS as $key) {
  if (array_key_exists($key, $source)) {
    printf("NOTE: ignoring %s from %s (never applied by this script).\n", $key, $source_label);
  }
}

$config->save();

// civicrm_entity builds entity type definitions, field definitions, routes and
// Views data from enabled_entity_types, so all four have to be invalidated.
\Drupal::entityTypeManager()->clearCachedDefinitions();
\Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
\Drupal::service('router.builder')->rebuild();
Cache::invalidateTags(['views_data']);

printf("Applied civicrm_entity.settings from %s\n", $source_label);
if ($changes) {
  foreach ($changes as $change) {
    print '  changed: ' . $change . "\n";
  }
}
else {
  print "  (no changes: settings already matched)\n";
}
printf("  enabled_entity_types now holds %d types.\n", count($enabled));
printf("  api_backend left as-is: %s\n", ce_settings_scalar($config->get('api_backend')));
print "\nIMPORTANT: run `drush cr` now. civicrm_entity sets container_rebuild_required,\n";
print "and the entity type / route / Views definitions only settle after a full\n";
print "container rebuild.\n";

/**
 * Formats a settings value for the change log.
 *
 * @param mixed $value
 *   The value.
 *
 * @return string
 *   A short printable representation.
 */
function ce_settings_scalar($value): string {
  if ($value === NULL) {
    return '(unset)';
  }
  if (is_bool($value)) {
    return $value ? 'true' : 'false';
  }
  if (is_array($value)) {
    return sprintf('(%d items)', count($value));
  }
  return (string) $value;
}
