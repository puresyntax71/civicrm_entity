<?php

/**
 * @file
 * Shared helpers for the CiviCRM Entity configuration-set scripts.
 *
 * Loaded by apply-settings.php, generate.php and export.php via:
 * @code
 * require_once __DIR__ . '/lib.php';
 * @endcode
 *
 * These helpers must run on BOTH civicrm_entity 4.0.8 (where the canonical set
 * is generated) and 5.0.x (where the set is imported and re-exported). They may
 * therefore use only core Drupal APIs plus the two civicrm_entity APIs that are
 * identical in both branches:
 * - \Drupal\civicrm_entity\SupportedEntities (guarded with class_exists())
 * - the civicrm_entity.api service (getOptions(), get(), civicrmInitialize())
 *
 * Never reference \Drupal\civicrm_entity\Api\* here: that namespace exists only
 * on 5.0.x.
 */

use Drupal\Component\Serialization\Yaml;

/**
 * The configuration name prefixes that make up the set.
 *
 * Anything a generate.php run creates has to start with one of these, and
 * export.php exports nothing else.
 *
 * @return string[]
 *   A list of configuration object name prefixes.
 */
function ce_set_prefixes(): array {
  return [
    'core.entity_form_display.civicrm_',
    'core.entity_view_display.civicrm_',
    'core.base_field_override.civicrm_',
    'field.storage.civicrm_',
    'field.field.civicrm_',
    'views.view.ce_',
    'rules.reaction.ce_',
    'search_api.server.ce_',
    'search_api.index.ce_',
  ];
}

/**
 * Whether a configuration object belongs to the set.
 *
 * @param string $name
 *   The configuration object name.
 *
 * @return bool
 *   TRUE when the name matches one of ce_set_prefixes().
 */
function ce_set_is_member(string $name): bool {
  foreach (ce_set_prefixes() as $prefix) {
    if (str_starts_with($name, $prefix)) {
      return TRUE;
    }
  }
  return FALSE;
}

/**
 * The Views handler sections that may reference a table/field pair.
 *
 * @return string[]
 *   A list of display option keys holding handler arrays.
 */
function ce_set_handler_sections(): array {
  return [
    'fields',
    'filters',
    'sorts',
    'arguments',
    'relationships',
    'header',
    'footer',
    'empty',
  ];
}

/**
 * Whether a configuration object is site specific rather than portable.
 *
 * Site specific means: the object cannot be imported onto a different CiviCRM
 * install unchanged, because it names a CiviCRM custom field by its numeric id.
 * Custom field ids are allocated per install, so `custom_7` on the generating
 * site is a different field (or no field at all) elsewhere.
 *
 * An object is site specific when any of the following hold:
 * - a Views handler's `field` or `table` value matches /^custom_\d+/ in any
 *   display and any handler section (including relationship keys, which are
 *   derived from the custom field name);
 * - a search_api index has a `field_settings.*.property_path` starting with
 *   `custom_`;
 * - the view id ends in `_custom` (the generator's naming convention for the
 *   per-type custom field views).
 *
 * Deliberately NOT site specific: an entity form/view display whose `content`
 * or `hidden` map happens to contain a `custom_N` key. A display component
 * naming a field that does not exist on the target site is simply ignored by
 * the display builder, so such a display still imports and renders correctly.
 * export.php records those in MANIFEST.json under `tolerated_custom_components`
 * so the tolerance is visible rather than silent.
 *
 * @param string $name
 *   The configuration object name.
 * @param array $data
 *   The configuration data.
 *
 * @return bool
 *   TRUE when the object must go to site/ rather than portable/.
 */
function ce_set_is_site_specific(string $name, array $data): bool {
  // Naming convention: the per-type custom field views.
  if (str_starts_with($name, 'views.view.') && str_ends_with($name, '_custom')) {
    return TRUE;
  }

  // Search API indexes indexing a CiviCRM custom field.
  if (str_starts_with($name, 'search_api.index.') && !empty($data['field_settings'])) {
    foreach ($data['field_settings'] as $field) {
      if (isset($field['property_path']) && str_starts_with((string) $field['property_path'], 'custom_')) {
        return TRUE;
      }
    }
  }

  // Views handlers naming a custom field.
  if (!empty($data['display']) && is_array($data['display'])) {
    foreach ($data['display'] as $display) {
      if (empty($display['display_options']) || !is_array($display['display_options'])) {
        continue;
      }
      foreach (ce_set_handler_sections() as $section) {
        if (empty($display['display_options'][$section]) || !is_array($display['display_options'][$section])) {
          continue;
        }
        foreach ($display['display_options'][$section] as $key => $handler) {
          if (ce_set_value_is_custom((string) $key)) {
            return TRUE;
          }
          if (!is_array($handler)) {
            continue;
          }
          // Custom fields reach Views through their value table, whose name
          // carries the group name and id: site-specific by construction.
          if (isset($handler['table']) && str_starts_with((string) $handler['table'], 'civicrm_value_')) {
            return TRUE;
          }
          foreach (['field', 'table'] as $property) {
            if (isset($handler[$property]) && ce_set_value_is_custom((string) $handler[$property])) {
              return TRUE;
            }
          }
        }
      }
    }
  }

  return FALSE;
}

/**
 * Whether a Views handler key or value names a CiviCRM custom field.
 *
 * Matches `custom_12`, `custom_12_2` (multi-record delta) and the relationship
 * keys the module derives from them, but not a Drupal field named
 * `field_custom_thing`.
 *
 * @param string $value
 *   The value to test.
 *
 * @return bool
 *   TRUE when the value names a custom field.
 */
function ce_set_value_is_custom(string $value): bool {
  return (bool) preg_match('/^custom_\d+/', $value);
}

/**
 * Writes one configuration object to a YAML file.
 *
 * The `_core` key (a per-site default config hash) is stripped so the file is
 * portable. The `uuid` is deliberately kept: re-importing the set onto the
 * generating site then updates the existing objects in place instead of
 * failing on a uuid mismatch.
 *
 * @param string $dir
 *   The destination directory. Created when missing.
 * @param string $name
 *   The configuration object name, used as the file name.
 * @param array $data
 *   The configuration data.
 */
function ce_set_write(string $dir, string $name, array $data): void {
  unset($data['_core']);
  if (!is_dir($dir) && !@mkdir($dir, 0777, TRUE) && !is_dir($dir)) {
    throw new \RuntimeException(sprintf('Unable to create directory %s.', $dir));
  }
  file_put_contents($dir . '/' . $name . '.yml', Yaml::encode($data));
}

/**
 * All CiviCRM entity type IDs registered on this site.
 *
 * @return string[]
 *   Sorted entity type IDs whose provider is civicrm_entity.
 */
function ce_civicrm_types(): array {
  $types = [];
  foreach (\Drupal::entityTypeManager()->getDefinitions() as $id => $definition) {
    if ($definition->getProvider() === 'civicrm_entity') {
      $types[] = $id;
    }
  }
  sort($types);
  return $types;
}

/**
 * The short name of a CiviCRM entity type.
 *
 * Used to build view ids and paths: civicrm_contact => contact.
 *
 * @param string $type
 *   The entity type ID.
 *
 * @return string
 *   The type ID without the civicrm_ prefix.
 */
function ce_short(string $type): string {
  return str_starts_with($type, 'civicrm_') ? substr($type, strlen('civicrm_')) : $type;
}

/**
 * The bundles of a CiviCRM entity type.
 *
 * Returns an empty array for the (majority of) types that have no bundle key,
 * and for types whose bundle list cannot be built because the CiviCRM
 * component is disabled.
 *
 * @param string $type
 *   The entity type ID.
 *
 * @return array
 *   Bundle machine name => bundle label.
 */
function ce_bundle_names(string $type): array {
  $definition = \Drupal::entityTypeManager()->getDefinition($type, FALSE);
  if ($definition === NULL || !$definition->hasKey('bundle')) {
    return [];
  }
  try {
    $info = \Drupal::service('entity_type.bundle.info')->getBundleInfo($type);
  }
  catch (\Throwable $e) {
    return [];
  }
  $bundles = [];
  foreach ($info as $bundle => $bundle_info) {
    // A type with a bundle key but no real bundles reports itself as its own
    // single bundle; that is not a CiviCRM option and has nothing to configure.
    if ($bundle === $type) {
      continue;
    }
    $bundles[$bundle] = (string) ($bundle_info['label'] ?? $bundle);
  }
  ksort($bundles);
  return $bundles;
}

/**
 * The raw CiviCRM option key behind a bundle machine name.
 *
 * civicrm_entity derives bundle machine names from option *labels* through
 * SupportedEntities::optionToMachineName(). This maps back to the numeric
 * option value, which is what a CiviCRM API call needs.
 *
 * @param string $type
 *   The entity type ID.
 * @param string $bundle
 *   The bundle machine name.
 *
 * @return string|null
 *   The raw option key, or NULL when it cannot be resolved.
 */
function ce_bundle_raw_value(string $type, string $bundle): ?string {
  if (!class_exists('\Drupal\civicrm_entity\SupportedEntities')) {
    return NULL;
  }
  $info = \Drupal\civicrm_entity\SupportedEntities::getInfo();
  if (empty($info[$type]['civicrm entity name']) || empty($info[$type]['bundle property'])) {
    return NULL;
  }
  try {
    $options = \Drupal::service('civicrm_entity.api')->getOptions(
      $info[$type]['civicrm entity name'],
      $info[$type]['bundle property']
    );
  }
  catch (\Throwable $e) {
    return NULL;
  }
  if (!is_array($options)) {
    return NULL;
  }
  $transliteration = \Drupal::service('transliteration');
  foreach ($options as $key => $label) {
    $machine = \Drupal\civicrm_entity\SupportedEntities::optionToMachineName((string) $label, $transliteration);
    if ($machine === $bundle) {
      return (string) $key;
    }
  }
  return NULL;
}

/**
 * Records and prints one generated / skipped object.
 *
 * @param string $kind
 *   The object kind, e.g. 'view' or 'form_display'.
 * @param string $name
 *   The object name.
 * @param string $status
 *   Either 'created', or 'skipped: <reason>'.
 */
function ce_report(string $kind, string $name, string $status): void {
  $counters = &ce_counters();
  $bucket = str_starts_with($status, 'skipped') ? 'skipped' : 'created';
  $counters[$kind][$bucket] = ($counters[$kind][$bucket] ?? 0) + 1;
  if ($bucket === 'skipped') {
    $counters['_reasons'][] = sprintf('%s %s -- %s', $kind, $name, $status);
  }
  printf("  %-22s %-62s %s\n", $kind, $name, $status);
}

/**
 * The static counter store behind ce_report() and ce_summary().
 *
 * @return array
 *   The counters, by reference.
 */
function &ce_counters(): array {
  static $counters = ['_reasons' => []];
  return $counters;
}

/**
 * Prints the run summary table.
 *
 * @return array
 *   The counters, so a caller can decide on an exit code.
 */
function ce_summary(): array {
  $counters = &ce_counters();
  $reasons = $counters['_reasons'];
  $kinds = $counters;
  unset($kinds['_reasons']);
  ksort($kinds);

  print "\n";
  print str_repeat('=', 78) . "\n";
  printf("%-30s %10s %10s\n", 'KIND', 'CREATED', 'SKIPPED');
  print str_repeat('-', 78) . "\n";
  $total_created = 0;
  $total_skipped = 0;
  foreach ($kinds as $kind => $bucket) {
    $created = $bucket['created'] ?? 0;
    $skipped = $bucket['skipped'] ?? 0;
    $total_created += $created;
    $total_skipped += $skipped;
    printf("%-30s %10d %10d\n", $kind, $created, $skipped);
  }
  print str_repeat('-', 78) . "\n";
  printf("%-30s %10d %10d\n", 'TOTAL', $total_created, $total_skipped);
  print str_repeat('=', 78) . "\n";

  if ($reasons) {
    print "\nSkip reasons:\n";
    foreach ($reasons as $reason) {
      print '  - ' . $reason . "\n";
    }
  }

  return ['created' => $total_created, 'skipped' => $total_skipped, 'kinds' => $kinds];
}
