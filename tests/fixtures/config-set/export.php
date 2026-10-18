<?php

/**
 * @file
 * Exports the CiviCRM Entity configuration set from the active configuration.
 *
 * Usage, as a drush php:script against the site holding the configuration:
 *   drush php:script export.php -- <set-root> [--clean]
 *
 * Writes only the objects ce_set_is_member() recognises (see lib.php), split by
 * ce_set_is_site_specific():
 *   <set-root>/portable/<name>.yml   imports on any site
 *   <set-root>/site/<name>.yml       names custom value tables or custom_N ids
 *   <set-root>/settings/civicrm_entity.settings.yml
 *   <set-root>/MANIFEST.json
 *
 * The settings object is written whole for apply-settings.php to merge; it is
 * never meant to be imported as-is, because a partial import would replace the
 * object and, on a 5.0.x site, erase api_backend. --clean empties portable/,
 * site/ and settings/ first, so a re-export never leaves stale files behind.
 *
 * Runs on 4.0.8 and 5.0.x alike: only core services are used.
 */

declare(strict_types=1);

use Drupal\Core\Serialization\Yaml;

require_once __DIR__ . '/lib.php';

/**
 * Drops display dependencies and components on field configs that are gone.
 *
 * @param string $name
 *   The display's configuration name.
 * @param array $data
 *   The display's raw configuration.
 * @param \Drupal\Core\Config\StorageInterface $storage
 *   The active configuration storage.
 * @param array $phantoms
 *   Collector: display name => the phantom field.field.* names dropped.
 *
 * @return array
 *   The configuration with the phantoms removed.
 */
function ce_export_strip_phantom_fields(string $name, array $data, $storage, array &$phantoms): array {
  $dropped = [];
  foreach (($data['dependencies']['config'] ?? []) as $index => $dependency) {
    if (!str_starts_with((string) $dependency, 'field.field.') || $storage->exists((string) $dependency)) {
      continue;
    }
    $dropped[] = $dependency;
    unset($data['dependencies']['config'][$index]);
    $field_name = substr((string) $dependency, strrpos((string) $dependency, '.') + 1);
    unset($data['content'][$field_name], $data['hidden'][$field_name]);
  }
  if ($dropped) {
    $data['dependencies']['config'] = array_values($data['dependencies']['config']);
    if (!$data['dependencies']['config']) {
      unset($data['dependencies']['config']);
    }
    $phantoms[$name] = $dropped;
  }
  return $data;
}

$civicrm_entity_export_args = isset($extra) && is_array($extra) ? $extra : [];
$set_root = NULL;
$clean = FALSE;
foreach ($civicrm_entity_export_args as $arg) {
  if ($arg === '--clean') {
    $clean = TRUE;
  }
  elseif (str_starts_with((string) $arg, '-')) {
    fwrite(STDERR, "export.php: unknown option $arg\n");
    return 2;
  }
  else {
    $set_root = rtrim((string) $arg, '/');
  }
}
if ($set_root === NULL || $set_root === '') {
  fwrite(STDERR, "usage: drush php:script export.php -- <set-root> [--clean]\n");
  return 2;
}

$portable_dir = $set_root . '/portable';
$site_dir = $set_root . '/site';
$settings_dir = $set_root . '/settings';

if ($clean) {
  foreach ([$portable_dir, $site_dir, $settings_dir] as $dir) {
    if (is_dir($dir)) {
      foreach (glob($dir . '/*.yml') ?: [] as $file) {
        unlink($file);
      }
    }
  }
}
foreach ([$portable_dir, $site_dir, $settings_dir] as $dir) {
  if (!is_dir($dir) && !@mkdir($dir, 0777, TRUE) && !is_dir($dir)) {
    fwrite(STDERR, "export.php: cannot create $dir\n");
    return 1;
  }
}

$storage = \Drupal::service('config.storage');
$counts = ['portable' => [], 'site' => []];
$phantoms = [];
$custom_value_tables = [];
$custom_field_ids = [];
$tolerated = [];
$bundles_used = [];

foreach ($storage->listAll() as $name) {
  if (!ce_set_is_member($name)) {
    continue;
  }
  $data = $storage->read($name);
  if (!is_array($data)) {
    continue;
  }
  $kind = preg_replace('/^(views\.view|core\.entity_form_display|core\.entity_view_display|core\.base_field_override|field\.storage|field\.field|rules\.reaction|search_api\.server|search_api\.index)\..*$/', '$1', $name);
  // 4.0.8 (and the 5.0.x bundles submodule) clone every field.field.* onto
  // every bundle of the type through hook_entity_bundle_field_info(), so a
  // display saved on such a type records a dependency on -- and a component
  // for -- field configs that exist only as clones and never as configuration.
  // A partial import validates dependencies and refuses the whole set over
  // them, so the phantoms are dropped here and recorded in the manifest.
  if (str_starts_with($name, 'core.entity_form_display.') || str_starts_with($name, 'core.entity_view_display.')) {
    $data = ce_export_strip_phantom_fields($name, $data, $storage, $phantoms);
  }
  $site_specific = ce_set_is_site_specific($name, $data);
  $bucket = $site_specific ? 'site' : 'portable';
  ce_set_write($site_specific ? $site_dir : $portable_dir, $name, $data);
  $counts[$bucket][$kind] = ($counts[$bucket][$kind] ?? 0) + 1;

  // Bookkeeping for the manifest.
  if (str_starts_with($name, 'views.view.')) {
    foreach (($data['display'] ?? []) as $display) {
      foreach (ce_set_handler_sections() as $section) {
        foreach (($display['display_options'][$section] ?? []) as $handler) {
          if (is_array($handler) && isset($handler['table']) && str_starts_with((string) $handler['table'], 'civicrm_value_')) {
            $custom_value_tables[(string) $handler['table']] = TRUE;
          }
        }
      }
    }
  }
  if (preg_match('/^core\.entity_(form|view)_display\.(civicrm_[a-z_]+)\.([a-z0-9_]+)\./', $name, $m)) {
    if ($m[3] !== $m[2]) {
      $bundles_used[$m[2]][$m[3]] = TRUE;
    }
    $custom = array_filter(array_keys(($data['content'] ?? []) + ($data['hidden'] ?? [])), static fn($k): bool => ce_set_value_is_custom((string) $k));
    if ($custom) {
      $tolerated[$name] = array_values($custom);
    }
  }
  if (preg_match('/^field\.field\.(civicrm_[a-z_]+)\.([a-z0-9_]+)\./', $name, $m) && $m[2] !== $m[1]) {
    $bundles_used[$m[1]][$m[2]] = TRUE;
  }
}

// The settings snapshot, whole; apply-settings.php picks the keys it merges.
$settings = \Drupal::config('civicrm_entity.settings')->getRawData();
unset($settings['_core']);
file_put_contents($settings_dir . '/civicrm_entity.settings.yml', Yaml::encode($settings));

// Custom field name => id, for translating site/ objects onto another site.
try {
  $field_manager = \Drupal::service('entity_field.manager');
  foreach (ce_civicrm_types() as $type) {
    foreach ($field_manager->getBaseFieldDefinitions($type) as $field_name => $definition) {
      if (ce_set_value_is_custom($field_name)) {
        $custom_field_ids[$type][(string) $definition->getLabel()] = $field_name;
      }
    }
  }
}
catch (\Throwable $e) {
  $custom_field_ids['_error'] = $e->getMessage();
}

$civicrm_version = NULL;
$components = [];
try {
  \Drupal::service('civicrm')->initialize();
  $civicrm_version = \CRM_Utils_System::version();
  $components = array_keys(\CRM_Core_Component::getEnabledComponents());
}
catch (\Throwable $e) {
  $civicrm_version = 'unavailable: ' . $e->getMessage();
}
$module_info = \Drupal::service('extension.list.module')->getExtensionInfo('civicrm_entity');
$module_path = \Drupal::service('extension.list.module')->getPath('civicrm_entity');

$manifest = [
  'generated_on' => date('c'),
  'site_uri' => \Drupal::request()->getSchemeAndHttpHost(),
  'drupal_version' => \Drupal::VERSION,
  'civicrm_version' => $civicrm_version,
  'civicrm_entity_version' => $module_info['version'] ?? 'dev',
  'civicrm_entity_line' => is_dir(DRUPAL_ROOT . '/' . $module_path . '/src/Api') ? '5.0.x' : '4.0.x',
  'api_backend' => $settings['api_backend'] ?? NULL,
  'enabled_components' => $components,
  'counts' => $counts,
  'bundles_used' => array_map('array_keys', $bundles_used),
  'custom_value_tables' => array_keys($custom_value_tables),
  'custom_field_map' => $custom_field_ids,
  'tolerated_custom_components' => $tolerated,
  'phantom_field_dependencies' => $phantoms,
];
sort($manifest['custom_value_tables']);
file_put_contents($set_root . '/MANIFEST.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$portable_total = array_sum($counts['portable']);
$site_total = array_sum($counts['site']);
printf("Exported to %s\n", $set_root);
printf("  portable/  %3d object(s)\n", $portable_total);
foreach ($counts['portable'] as $kind => $count) {
  printf("    %-32s %3d\n", $kind, $count);
}
printf("  site/      %3d object(s)\n", $site_total);
foreach ($counts['site'] as $kind => $count) {
  printf("    %-32s %3d\n", $kind, $count);
}
printf("  settings/civicrm_entity.settings.yml (api_backend=%s)\n", $settings['api_backend'] ?? 'absent');
printf("  MANIFEST.json (%d custom value table(s), %d bundle-scoped type(s))\n", count($custom_value_tables), count($bundles_used));
if ($phantoms) {
  printf("  %d display(s) had phantom field.field.* dependencies stripped (see MANIFEST phantom_field_dependencies)\n", count($phantoms));
}
return 0;
