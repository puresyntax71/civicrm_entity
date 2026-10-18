<?php

/**
 * @file
 * Generates the canonical CiviCRM Entity configuration set.
 *
 * Usage (civicrm_entity 4.0.8 ONLY):
 * @code
 * drush php:script generate.php
 * drush php:script generate.php -- --layout-builder
 * drush php:script generate.php -- --only=civicrm_contact
 * @endcode
 *
 * The script builds a broad, deliberately awkward body of Drupal configuration
 * on top of civicrm_entity 4.0.8, so that the 4.0.8 -> 5.0.x configuration
 * rewriter has something realistic to chew on. Every object is created through
 * the real Drupal APIs (Views executable, entity displays, Rules expression
 * manager, Search API fields helper) so the exported YAML carries the same full
 * option arrays a UI-authored object would.
 *
 * Run export.php afterwards to write the result to a portable set directory.
 *
 * Only core Drupal APIs, the contrib modules listed in the preconditions and
 * the two branch-stable civicrm_entity APIs are used. Nothing from
 * \Drupal\civicrm_entity\Api\* (5.0.x only) is referenced.
 */

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Field\Entity\BaseFieldOverride;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\rules\Context\ContextConfig;
use Drupal\rules\Entity\ReactionRuleConfig;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\views\Entity\View;
use Drupal\views\ViewExecutable;

require_once __DIR__ . '/lib.php';

// -----------------------------------------------------------------------------
// Arguments.
// -----------------------------------------------------------------------------
$args = $extra ?? [];
$use_layout_builder = in_array('--layout-builder', $args, TRUE);
$only = NULL;
foreach ($args as $arg) {
  if (str_starts_with($arg, '--only=')) {
    $only = substr($arg, strlen('--only='));
  }
}

// -----------------------------------------------------------------------------
// Refuse to run on civicrm_entity 5.x: the set is defined as "what 4.0.8
// produces", and regenerating it on 5.0.x would silently redefine the baseline.
// -----------------------------------------------------------------------------
$module_info = \Drupal::service('extension.list.module')->getExtensionInfo('civicrm_entity');
$version = (string) ($module_info['version'] ?? '');
$module_path = \Drupal::service('extension.list.module')->getPath('civicrm_entity');
$has_api_dir = is_dir(DRUPAL_ROOT . '/' . $module_path . '/src/Api');
$major = $version !== '' ? (int) strtok($version, '.') : 0;

if ($major >= 5 || $has_api_dir) {
  printf("ERROR: civicrm_entity looks like 5.x (version '%s', src/Api present: %s).\n", $version ?: '(dev)', $has_api_dir ? 'yes' : 'no');
  print "generate.php only runs on 4.0.8: the api3 set is the *input* to the rewriter,\n";
  print "not something to regenerate on the target branch. Use export.php on 5.0.x.\n";
  return 1;
}

printf("civicrm_entity version: %s\n", $version ?: '(unknown)');
printf("layout builder objects: %s\n", $use_layout_builder ? 'yes (--layout-builder)' : 'no');
if ($only !== NULL) {
  printf("restricted to: %s\n", $only);
}

// -----------------------------------------------------------------------------
// Preconditions.
// -----------------------------------------------------------------------------
$module_handler = \Drupal::moduleHandler();
$required_modules = ['rules', 'typed_data', 'search_api', 'search_api_db', 'views_bulk_operations'];
$module_state = [];
foreach ($required_modules as $module) {
  $module_state[$module] = $module_handler->moduleExists($module);
}

$types = ce_civicrm_types();
$settings = \Drupal::config('civicrm_entity.settings');
$exposed = $settings->get('enabled_entity_types') ?: [];
$not_exposed = array_values(array_diff($types, array_values($exposed)));

$components = [];
try {
  \Drupal::service('civicrm_entity.api')->civicrmInitialize();
  foreach (['CiviCase', 'CiviCampaign', 'CiviContribute', 'CiviEvent', 'CiviMember', 'CiviPledge'] as $component) {
    $components[$component] = \CRM_Core_Component::isEnabled($component);
  }
}
catch (\Throwable $e) {
  printf("WARNING: could not query CiviCRM components: %s\n", $e->getMessage());
}

print "\nPreconditions\n";
print str_repeat('-', 78) . "\n";
printf("%-42s %s\n", 'check', 'state');
print str_repeat('-', 78) . "\n";
foreach ($module_state as $module => $enabled) {
  printf("%-42s %s\n", 'module ' . $module, $enabled ? 'enabled' : 'MISSING (objects skipped)');
}
printf("%-42s %d of %d\n", 'civicrm_* entity types exposed', count($types) - count($not_exposed), count($types));
if ($not_exposed) {
  printf("%-42s %s\n", '  not exposed', implode(', ', array_slice($not_exposed, 0, 6)) . (count($not_exposed) > 6 ? ' ...' : ''));
}
foreach ($components as $component => $enabled) {
  printf("%-42s %s\n", 'CiviCRM component ' . $component, $enabled ? 'enabled' : 'disabled (objects skipped)');
}
print str_repeat('-', 78) . "\n\n";

if (!$types) {
  print "ERROR: no civicrm_* entity types are registered. Nothing to generate.\n";
  return 1;
}
if (count($not_exposed) === count($types)) {
  print "ERROR: no civicrm_* entity type is exposed in civicrm_entity.settings.\n";
  print "Run apply-settings.php -- --all followed by `drush cr` first.\n";
  return 1;
}

// -----------------------------------------------------------------------------
// Helpers.
// -----------------------------------------------------------------------------

/**
 * Deletes a configuration entity if it exists, so the run is idempotent.
 *
 * @param string $entity_type_id
 *   The configuration entity type ID.
 * @param string $id
 *   The configuration entity ID.
 */
function ce_gen_reset(string $entity_type_id, string $id): void {
  try {
    $storage = \Drupal::entityTypeManager()->getStorage($entity_type_id);
  }
  catch (\Throwable $e) {
    return;
  }
  $entity = $storage->load($id);
  if ($entity !== NULL) {
    $entity->delete();
  }
}

/**
 * The Views data of a table, with a stable ordering.
 *
 * @param string $table
 *   The Views table name (== the entity type ID for CiviCRM entities).
 *
 * @return array
 *   The Views data.
 */
function ce_gen_views_data(string $table): array {
  $data = \Drupal::service('views.views_data')->get($table);
  return is_array($data) ? $data : [];
}

/**
 * Starts a new view, deleting any previous incarnation.
 *
 * @param string $id
 *   The view ID.
 * @param string $label
 *   The human label.
 * @param string $base_table
 *   The base table.
 * @param string $description
 *   The view description.
 *
 * @return array
 *   A [View, ViewExecutable] pair.
 */
function ce_gen_view_new(string $id, string $label, string $base_table, string $description): array {
  ce_gen_reset('view', $id);
  $view = View::create([
    'id' => $id,
    'label' => $label,
    'module' => 'views',
    'description' => $description,
    'tag' => 'civicrm_entity_config_set',
    'base_table' => $base_table,
    'base_field' => 'id',
    'display' => [
      'default' => [
        'id' => 'default',
        'display_title' => 'Default',
        'display_plugin' => 'default',
        'position' => 0,
        'display_options' => [],
      ],
    ],
  ]);
  $executable = $view->getExecutable();
  $executable->initDisplay();
  return [$view, $executable];
}

/**
 * Round-trips a display plugin so its stored options carry every default.
 *
 * @param \Drupal\views\ViewExecutable $executable
 *   The view executable.
 * @param string $display_id
 *   The display ID.
 * @param string $type
 *   The plugin type: style, row, access, cache, pager, exposed_form, query.
 * @param string $plugin_id
 *   The plugin ID.
 * @param array $options
 *   The plugin options to seed.
 */
function ce_gen_set_plugin(ViewExecutable $executable, string $display_id, string $type, string $plugin_id, array $options = []): void {
  $display = $executable->displayHandlers->get($display_id);
  $display->setOption($type, ['type' => $plugin_id, 'options' => $options]);
  $plugin = $display->getPlugin($type);
  if ($plugin !== NULL) {
    $display->setOption($type, ['type' => $plugin_id, 'options' => $plugin->options]);
  }
}

/**
 * Instantiates every handler and writes the complete option arrays back.
 *
 * Views' YAML normally comes out of the UI, where every handler has been
 * through PluginBase::init() and therefore carries the full defineOptions()
 * default set. addHandler() alone stores only the keys it was given, which
 * makes the export unrepresentative. This runs the same init pass and copies
 * the resulting option arrays back into the display, so the exported YAML looks
 * exactly like a UI-authored view.
 *
 * @param \Drupal\views\ViewExecutable $executable
 *   The view executable.
 * @param string $display_id
 *   The display whose handlers are expanded.
 */
function ce_gen_expand_handlers(ViewExecutable $executable, string $display_id = 'default'): void {
  $executable->setDisplay($display_id);
  $display = $executable->displayHandlers->get($display_id);

  // Remember the stored option arrays first: initHandlers() drops handlers the
  // running account cannot access, and we do not want that to silently prune
  // the generated configuration.
  $stored = [];
  foreach (ViewExecutable::getHandlerTypes() as $type => $info) {
    $stored[$type] = (array) ($display->getOption($info['plural']) ?: []);
  }

  $executable->initHandlers();

  foreach (ViewExecutable::getHandlerTypes() as $type => $info) {
    if (!$stored[$type]) {
      continue;
    }
    $handlers = $display->getHandlers($type);
    $full = [];
    foreach ($stored[$type] as $handler_id => $handler_options) {
      $full[$handler_id] = isset($handlers[$handler_id])
        ? $handlers[$handler_id]->options
        : $handler_options;
    }
    $display->setOption($info['plural'], $full);
  }
}

/**
 * Marks a filter handler exposed, following FilterPluginBase semantics.
 *
 * @param string $id
 *   The handler ID (also the exposed identifier).
 * @param string $label
 *   The exposed label.
 *
 * @return array
 *   Handler options to merge into an addHandler() call.
 */
function ce_gen_expose(string $id, string $label): array {
  return [
    'exposed' => TRUE,
    'expose' => [
      'operator_id' => $id . '_op',
      'label' => $label,
      'description' => NULL,
      'use_operator' => FALSE,
      'operator' => $id . '_op',
      'operator_limit_selection' => FALSE,
      'operator_list' => [],
      'identifier' => $id,
      'required' => FALSE,
      'remember' => FALSE,
      'multiple' => FALSE,
      'remember_roles' => ['authenticated' => 'authenticated'],
    ],
  ];
}

/**
 * Stored values an exposed filter needs so its form validates untouched.
 *
 * Views UI stores `All` as the value of an exposed boolean filter; the plugin's
 * own default is an empty string, which is not one of the widget's options and
 * fails the exposed form's validation, and a view whose exposed form fails
 * builds no query at all.
 *
 * @param array $filter_definition
 *   The `filter` entry of the Views data.
 *
 * @return array
 *   Handler options to merge in.
 */
function ce_gen_filter_defaults(array $filter_definition): array {
  return (($filter_definition['id'] ?? '') === 'boolean') ? ['value' => 'All'] : [];
}

/**
 * Builds the table style options for a set of field handler IDs.
 *
 * @param array $field_ids
 *   The field handler IDs, in display order.
 * @param string $default_sort
 *   The field handler ID the table sorts on by default.
 * @param array $views_data
 *   The base table's Views data, used to decide click-sortability.
 * @param string $base_table
 *   The base table name.
 *
 * @return array
 *   The style plugin options.
 */
function ce_gen_table_style(array $field_ids, string $default_sort, array $views_data, string $base_table): array {
  $columns = [];
  $info = [];
  foreach ($field_ids as $field_id) {
    $columns[$field_id] = $field_id;
    $sortable = FALSE;
    $definition = $views_data[$field_id]['field'] ?? NULL;
    if (is_array($definition)) {
      // Views data marks a field click-sortable either explicitly or by
      // providing a sort handler for the same key.
      $sortable = !empty($definition['click sortable']) || (!array_key_exists('click sortable', $definition) && isset($views_data[$field_id]['sort']));
    }
    $info[$field_id] = [
      'sortable' => $sortable,
      'default_sort_order' => 'asc',
      'align' => '',
      'separator' => '',
      'empty_column' => FALSE,
      'responsive' => '',
    ];
  }
  return [
    'grouping' => [],
    'row_class' => '',
    'default_row_class' => TRUE,
    'columns' => $columns,
    'default' => $default_sort,
    'info' => $info,
    'override' => TRUE,
    'sticky' => FALSE,
    'summary' => '',
    'empty_table' => TRUE,
    'caption' => '',
    'description' => '',
  ];
}

/**
 * Adds the standard header, footer and empty areas to a display.
 *
 * @param \Drupal\views\ViewExecutable $executable
 *   The view executable.
 */
function ce_gen_add_areas(ViewExecutable $executable): void {
  $executable->addHandler('default', 'header', 'views', 'result', [
    'content' => 'Displaying @start - @end of @total',
    'empty' => TRUE,
  ]);
  $executable->addHandler('default', 'footer', 'views', 'result', [
    'content' => 'Displaying @start - @end of @total',
    'empty' => TRUE,
  ]);
  $executable->addHandler('default', 'empty', 'views', 'area_text_custom', [
    'content' => 'No results',
    'empty' => TRUE,
  ]);
}

/**
 * The label-ish field of a CiviCRM entity type, for sorting and table default.
 *
 * @param string $type
 *   The entity type ID.
 * @param array $views_data
 *   The base table Views data.
 *
 * @return string|null
 *   A field name usable as a sort, or NULL.
 */
function ce_gen_label_field(string $type, array $views_data): ?string {
  $definition = \Drupal::entityTypeManager()->getDefinition($type, FALSE);
  $candidates = [];
  if ($definition !== NULL && $definition->hasKey('label')) {
    $candidates[] = $definition->getKey('label');
  }
  $candidates = array_merge($candidates, ['display_name', 'title', 'label', 'name', 'subject']);
  foreach ($candidates as $candidate) {
    if ($candidate && isset($views_data[$candidate]['sort'], $views_data[$candidate]['field'])) {
      return $candidate;
    }
  }
  return NULL;
}

/**
 * Names the Views data key an exception message blames, if any.
 *
 * A handler that cannot initialise (a filter whose option list CiviCRM cannot
 * provide, for example) aborts the whole view build. The message names the
 * field in quotes; when that name is a key of the base table's Views data the
 * caller excludes it and rebuilds without it, so one bad field does not cost
 * the whole listing.
 *
 * @param string $message
 *   The exception message.
 * @param array $views_data
 *   The base table's Views data.
 * @param array $excluded
 *   Keys already excluded, so the same culprit is never returned twice.
 *
 * @return string|null
 *   The Views data key to exclude, or NULL when none can be identified.
 */
function ce_gen_culprit(string $message, array $views_data, array $excluded): ?string {
  // MySQL names a missing column as 'table.column'; 4.0.8 exposes several
  // API-only pseudo-fields (activity contacts, contribution honoree and
  // payment processor fields, ...) to Views as if they were columns.
  if (preg_match("/Unknown column '(?:[a-z0-9_]+\\.)?([A-Za-z0-9_]+)'/", $message, $column)
    && isset($views_data[$column[1]]) && !isset($excluded[$column[1]])) {
    return $column[1];
  }
  if (!preg_match_all("/'([A-Za-z0-9_]+)'/", $message, $matches)) {
    return NULL;
  }
  foreach ($matches[1] as $candidate) {
    if (isset($views_data[$candidate]) && !isset($excluded[$candidate])) {
      return $candidate;
    }
  }
  return NULL;
}

/**
 * The custom value tables Views knows for an entity type.
 *
 * CivicrmEntityViewsData::processViewsDataForCustomFields() exposes a custom
 * field not on the base table but on its civicrm_value_* table, joined to the
 * entity on entity_id, and removes the base table's custom_N entry. So the
 * custom fields of an entity type are the value tables whose join targets it.
 *
 * @param string $type
 *   The entity type ID, which is also the base table name.
 *
 * @return array<string, array>
 *   Value table name => its Views data, sorted by name.
 */
function ce_gen_custom_value_tables(string $type): array {
  $tables = [];
  foreach (\Drupal::service('views.views_data')->getAll() as $table => $data) {
    if (!is_array($data) || !str_starts_with((string) $table, 'civicrm_value_')) {
      continue;
    }
    $join = $data['table']['join'] ?? [];
    if (isset($join[$type]) || (($data['table']['entity type'] ?? NULL) === $type)) {
      $tables[$table] = $data;
    }
  }
  ksort($tables);
  return $tables;
}

// -----------------------------------------------------------------------------
// Per entity type: form display, view display, listing view, custom-field view.
// -----------------------------------------------------------------------------
$field_manager = \Drupal::service('entity_field.manager');
$widget_manager = \Drupal::service('plugin.manager.field.widget');
$formatter_manager = \Drupal::service('plugin.manager.field.formatter');

$custom_view_types = [];

print "Per entity type\n";
print str_repeat('-', 78) . "\n";

foreach ($types as $type) {
  if ($only !== NULL && $type !== $only) {
    continue;
  }
  if (!in_array($type, array_values($exposed), TRUE)) {
    ce_report('type', $type, 'skipped: not in enabled_entity_types');
    continue;
  }

  try {
    $base_fields = $field_manager->getBaseFieldDefinitions($type);
  }
  catch (\Throwable $e) {
    ce_report('type', $type, 'skipped: base fields threw ' . get_class($e) . ': ' . $e->getMessage());
    continue;
  }

  // -- Form display. --
  $name = $type . '.' . $type . '.default';
  try {
    ce_gen_reset('entity_form_display', $name);
    $form_display = EntityFormDisplay::create([
      'targetEntityType' => $type,
      'bundle' => $type,
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $weight = 0;
    foreach ($base_fields as $field_name => $field_definition) {
      if (!$field_definition->isDisplayConfigurable('form')) {
        continue;
      }
      $field_type = $field_definition->getType();
      if (!$widget_manager->getOptions($field_type)) {
        // No widget applies to this field type on this site.
        $form_display->removeComponent($field_name);
        continue;
      }
      $configuration = $widget_manager->prepareConfiguration($field_type, []);
      if (empty($configuration['type'])) {
        $form_display->removeComponent($field_name);
        continue;
      }
      // CiviCRM base fields mostly carry no display options, so
      // EntityDisplayBase::init() never auto-adds them: every component has to
      // be set explicitly. Passing only 'type' lets prepareConfiguration() fill
      // in the widget's default settings.
      $form_display->setComponent($field_name, [
        'type' => $configuration['type'],
        'weight' => $weight++,
        'region' => 'content',
      ]);
    }
    $form_display->save();
    ce_report('form_display', 'core.entity_form_display.' . $name, 'created');
  }
  catch (\Throwable $e) {
    ce_report('form_display', 'core.entity_form_display.' . $name, 'skipped: ' . $e->getMessage());
  }

  // -- View display. --
  try {
    ce_gen_reset('entity_view_display', $name);
    $view_display = EntityViewDisplay::create([
      'targetEntityType' => $type,
      'bundle' => $type,
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $weight = 0;
    foreach ($base_fields as $field_name => $field_definition) {
      if (!$field_definition->isDisplayConfigurable('view')) {
        continue;
      }
      $field_type = $field_definition->getType();
      if (!$formatter_manager->getOptions($field_type)) {
        $view_display->removeComponent($field_name);
        continue;
      }
      $configuration = $formatter_manager->prepareConfiguration($field_type, ['label' => 'above']);
      if (empty($configuration['type'])) {
        $view_display->removeComponent($field_name);
        continue;
      }
      $view_display->setComponent($field_name, [
        'type' => $configuration['type'],
        'label' => 'above',
        'weight' => $weight++,
        'region' => 'content',
      ]);
    }
    $view_display->save();
    ce_report('view_display', 'core.entity_view_display.' . $name, 'created');
  }
  catch (\Throwable $e) {
    ce_report('view_display', 'core.entity_view_display.' . $name, 'skipped: ' . $e->getMessage());
  }

  // -- Listing view. --
  $short = ce_short($type);
  $view_id = 'ce_' . $short;
  $views_data = ce_gen_views_data($type);
  if (!$views_data) {
    ce_report('view', 'views.view.' . $view_id, 'skipped: no Views data for table ' . $type);
    continue;
  }

  $excluded = [];
  for ($attempt = 0; $attempt < 8; $attempt++) {
    try {
      $vd = array_diff_key($views_data, $excluded);
      [$view, $executable] = ce_gen_view_new(
        $view_id,
        'CE ' . ucfirst(str_replace('_', ' ', $short)),
        $type,
        'Generated listing of ' . $type . ' for the civicrm_entity configuration set.'
      );

      $label_field = ce_gen_label_field($type, $vd);

      // Fields: every Views data entry exposing both a field handler and an
      // entity field, plus the entity operations links.
      $field_ids = [];
      foreach ($vd as $key => $definition) {
        if (!is_array($definition) || $key === 'table') {
          continue;
        }
        if (!isset($definition['field']) || !isset($definition['entity field'])) {
          continue;
        }
        if (ce_set_value_is_custom((string) $key) || $key === 'rendered_entity') {
          continue;
        }
        $field_ids[] = $executable->addHandler('default', 'field', $type, $key, []);
      }
      if (isset($vd['operations'])) {
        $field_ids[] = $executable->addHandler('default', 'field', $type, 'operations', []);
      }

      // Filters: every base field filter, exposed, capped at 30 with the
      // civicrm_entity-provided plugins first so they always make the cut.
      $filter_candidates = [];
      foreach ($vd as $key => $definition) {
        if (!is_array($definition) || $key === 'table' || !isset($definition['filter'])) {
          continue;
        }
        if (ce_set_value_is_custom((string) $key)) {
          continue;
        }
        $plugin_id = (string) ($definition['filter']['id'] ?? '');
        $filter_candidates[$key] = [
          'special' => str_starts_with($plugin_id, 'civicrm_entity_'),
          'title' => (string) ($definition['title'] ?? $key),
        ];
      }
      uksort($filter_candidates, static function ($a, $b) use ($filter_candidates) {
        $sa = $filter_candidates[$a]['special'] ? 0 : 1;
        $sb = $filter_candidates[$b]['special'] ? 0 : 1;
        return $sa === $sb ? strcmp($a, $b) : $sa <=> $sb;
      });
      $filter_candidates = array_slice($filter_candidates, 0, 30, TRUE);
      foreach ($filter_candidates as $key => $meta) {
        $executable->addHandler('default', 'filter', $type, $key, ce_gen_expose($key, $meta['title']) + ce_gen_filter_defaults($vd[$key]['filter'] ?? []));
      }

      // Sorts.
      if (isset($vd['id']['sort'])) {
        $executable->addHandler('default', 'sort', $type, 'id', ['order' => 'DESC']);
      }
      if ($label_field !== NULL) {
        $executable->addHandler('default', 'sort', $type, $label_field, ['order' => 'ASC']);
      }

      // Contextual filter on the entity id.
      if (isset($vd['id']['argument'])) {
        $argument_options = [
          'default_action' => 'default',
          'exception' => [
            'value' => 'all',
            'title_enable' => FALSE,
            'title' => 'All',
          ],
          'break_phrase' => FALSE,
          'not' => FALSE,
        ];
        if ($type === 'civicrm_contact') {
          $argument_options['default_argument_type'] = 'current_user_contact_id';
          $argument_options['default_argument_options'] = [];
        }
        else {
          // Present in the configuration (default_argument_options is a shape
          // the rewriter does not traverse) but ignored when absent, so the
          // listing returns rows rather than pinning every type to id 1.
          $argument_options['default_action'] = 'ignore';
          $argument_options['default_argument_type'] = 'fixed';
          $argument_options['default_argument_options'] = ['argument' => '1'];
        }
        $executable->addHandler('default', 'argument', $type, 'id', $argument_options);
      }

      // Relationships: forward entity reference relationships only. The
      // reverse__* entries and the bridge / multi-hop plugins need extra
      // configuration that a generated view cannot guess.
      $relationship_count = 0;
      foreach ($vd as $key => $definition) {
        if ($relationship_count >= 8) {
          break;
        }
        if (!is_array($definition) || !isset($definition['relationship'])) {
          continue;
        }
        if (str_starts_with((string) $key, 'reverse__') || ce_set_value_is_custom((string) $key)) {
          continue;
        }
        if (($definition['relationship']['id'] ?? '') !== 'standard') {
          continue;
        }
        $executable->addHandler('default', 'relationship', $type, $key, ['required' => FALSE]);
        $relationship_count++;
      }

      ce_gen_add_areas($executable);

      // Displays.
      $executable->newDisplay('page', 'Page', 'page_1');
      $executable->displayHandlers->get('page_1')->setOption('path', 'ce/' . str_replace('_', '-', $short));
      $executable->newDisplay('block', 'Block', 'block_1');

      ce_gen_set_plugin($executable, 'default', 'access', 'perm', ['perm' => 'access content']);
      ce_gen_set_plugin($executable, 'default', 'cache', 'tag', []);
      ce_gen_set_plugin($executable, 'default', 'pager', 'full', ['items_per_page' => 20, 'offset' => 0]);
      ce_gen_set_plugin($executable, 'default', 'exposed_form', 'basic', []);
      ce_gen_set_plugin($executable, 'default', 'row', 'fields', []);
      ce_gen_set_plugin($executable, 'default', 'style', 'table', ce_gen_table_style($field_ids, $label_field ?? 'id', $vd, $type));

      ce_gen_expand_handlers($executable);

      // The block display ignores the contextual filter instead of defaulting
      // it.
      if ($type === 'civicrm_contact') {
        $block = $executable->displayHandlers->get('block_1');
        $block->setOverride('arguments', FALSE);
        $arguments = (array) $block->getOption('arguments');
        foreach ($arguments as $argument_id => $argument) {
          $arguments[$argument_id]['default_action'] = 'ignore';
        }
        $block->setOption('arguments', $arguments);
      }
      // Prove the query runs before saving: a field 4.0.8 exposes to Views
      // without a column behind it fails here, is excluded, and the build is
      // retried. A real site would not keep a listing that errors, and the
      // excluded names are themselves a measurement.
      (new FormState())->clearErrors();
      $executable->setExposedInput([]);
      $executable->execute('default');
      $executable->destroy();

      $view->save();
      ce_report('view', 'views.view.' . $view_id, 'created' . ($excluded ? ' (excluded: ' . implode(', ', array_keys($excluded)) . ')' : ''));
      break;
    }
    catch (\Throwable $e) {
      $culprit = ce_gen_culprit($e->getMessage(), $views_data, $excluded);
      if ($culprit === NULL) {
        ce_report('view', 'views.view.' . $view_id, 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
        break;
      }
      // A handler that cannot initialise aborts the build; leave that field
      // out and build the rest. Nothing was saved yet, so no cleanup is needed.
      $excluded[$culprit] = TRUE;
    }
  }

  // -- Site specific custom field view. --
  // Custom fields reach Views through their value table (civicrm_value_*),
  // joined to the entity table on entity_id; the base table's custom_N entry
  // is removed by CivicrmEntityViewsData::processViewsDataForCustomFields().
  // The table name carries the group name and id, so this view is site
  // specific and exported to site/ rather than portable/.
  $value_tables = ce_gen_custom_value_tables($type);
  if (!$value_tables) {
    $custom_view_types[$type] = FALSE;
    continue;
  }
  $custom_view_types[$type] = TRUE;

  $custom_view_id = 'ce_' . $short . '_custom';
  try {
    [$custom_view, $custom_executable] = ce_gen_view_new(
      $custom_view_id,
      'CE ' . ucfirst(str_replace('_', ' ', $short)) . ' custom fields',
      $type,
      'Site specific: references CiviCRM custom value tables by name.'
    );
    $custom_field_ids = [];
    if (isset($views_data['id'])) {
      $custom_field_ids[] = $custom_executable->addHandler('default', 'field', $type, 'id', []);
    }
    $custom_views_data = [];
    foreach ($value_tables as $table => $table_data) {
      foreach ($table_data as $column => $definition) {
        if ($column === 'table' || !is_array($definition)) {
          continue;
        }
        $custom_views_data[$column] = $definition;
        if (isset($definition['field'])) {
          $custom_field_ids[] = $custom_executable->addHandler('default', 'field', $table, $column, []);
        }
        if (isset($definition['filter'])) {
          $custom_executable->addHandler('default', 'filter', $table, $column, ce_gen_expose($column, (string) ($definition['title'] ?? $column)) + ce_gen_filter_defaults($definition['filter']));
        }
        if (isset($definition['sort'])) {
          $custom_executable->addHandler('default', 'sort', $table, $column, ['order' => 'ASC']);
        }
        // Every custom column carries a relationship stub; only one that names
        // a base table (ContactReference, EntityReference) is a real
        // relationship.
        if (!empty($definition['relationship']['base'])) {
          $custom_executable->addHandler('default', 'relationship', $table, $column, ['required' => FALSE]);
        }
      }
    }
    ce_gen_add_areas($custom_executable);
    $custom_executable->newDisplay('page', 'Page', 'page_1');
    $custom_executable->displayHandlers->get('page_1')->setOption('path', 'ce/' . str_replace('_', '-', $short) . '/custom');
    ce_gen_set_plugin($custom_executable, 'default', 'access', 'perm', ['perm' => 'access content']);
    ce_gen_set_plugin($custom_executable, 'default', 'row', 'fields', []);
    ce_gen_set_plugin($custom_executable, 'default', 'style', 'table', ce_gen_table_style($custom_field_ids, $custom_field_ids[0] ?? 'id', $custom_views_data + $views_data, $type));
    ce_gen_expand_handlers($custom_executable);
    $custom_view->save();
    ce_report('view_custom', 'views.view.' . $custom_view_id, sprintf('created (%d value table(s): %s)', count($value_tables), implode(', ', array_keys($value_tables))));
  }
  catch (\Throwable $e) {
    ce_report('view_custom', 'views.view.' . $custom_view_id, 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
  }
}

if (!array_filter($custom_view_types)) {
  ce_report('view_custom', '(all entity types)', 'skipped: no CiviCRM custom fields exist in Views data on this site');
}

// -----------------------------------------------------------------------------
// Bundle scoped objects: Drupal fields on CiviCRM bundles.
// -----------------------------------------------------------------------------
print "\nBundle scoped objects\n";
print str_repeat('-', 78) . "\n";

$field_specs = [
  [
    'entity_type' => 'civicrm_activity',
    'bundle' => 'meeting',
    'field_name' => 'field_ce_meeting_note',
    'type' => 'string',
    'label' => 'Meeting note',
    'storage_settings' => ['max_length' => 255],
    'field_settings' => [],
  ],
  [
    'entity_type' => 'civicrm_event',
    'bundle' => 'conference',
    'field_name' => 'field_ce_venue_notes',
    'type' => 'text_long',
    'label' => 'Venue notes',
    'storage_settings' => [],
    'field_settings' => [],
  ],
  [
    'entity_type' => 'civicrm_event',
    'bundle' => 'conference',
    'field_name' => 'field_ce_host_contact',
    'type' => 'entity_reference',
    'label' => 'Host contact',
    'storage_settings' => ['target_type' => 'civicrm_contact'],
    'field_settings' => [
      'handler' => 'default:civicrm_contact',
      'handler_settings' => [],
    ],
  ],
];

$bundle_cache = [];
foreach (['civicrm_activity', 'civicrm_event'] as $bundle_type) {
  $bundle_cache[$bundle_type] = ce_bundle_names($bundle_type);
}

$created_bundle_fields = [];
foreach ($field_specs as $spec) {
  $storage_name = 'field.storage.' . $spec['entity_type'] . '.' . $spec['field_name'];
  $field_name = 'field.field.' . $spec['entity_type'] . '.' . $spec['bundle'] . '.' . $spec['field_name'];

  if (!isset($bundle_cache[$spec['entity_type']][$spec['bundle']])) {
    ce_report('field_storage', $storage_name, sprintf('skipped: bundle %s.%s does not exist', $spec['entity_type'], $spec['bundle']));
    ce_report('field_config', $field_name, sprintf('skipped: bundle %s.%s does not exist', $spec['entity_type'], $spec['bundle']));
    continue;
  }

  try {
    ce_gen_reset('field_config', $spec['entity_type'] . '.' . $spec['bundle'] . '.' . $spec['field_name']);
    ce_gen_reset('field_storage_config', $spec['entity_type'] . '.' . $spec['field_name']);
    if (function_exists('field_purge_batch')) {
      try {
        field_purge_batch(100);
      }
      catch (\Throwable $e) {
        // Purging CiviCRM-backed fields is a no-op we can live without.
      }
    }
    FieldStorageConfig::create([
      'field_name' => $spec['field_name'],
      'entity_type' => $spec['entity_type'],
      'type' => $spec['type'],
      'cardinality' => 1,
      'settings' => $spec['storage_settings'],
    ])->save();
    ce_report('field_storage', $storage_name, 'created');
  }
  catch (\Throwable $e) {
    ce_report('field_storage', $storage_name, 'skipped: ' . $e->getMessage());
    ce_report('field_config', $field_name, 'skipped: storage missing');
    continue;
  }

  try {
    FieldConfig::create([
      'field_name' => $spec['field_name'],
      'entity_type' => $spec['entity_type'],
      'bundle' => $spec['bundle'],
      'label' => $spec['label'],
      'required' => FALSE,
      'settings' => $spec['field_settings'],
    ])->save();
    $created_bundle_fields[$spec['entity_type']][$spec['bundle']][] = $spec['field_name'];
    ce_report('field_config', $field_name, 'created');
  }
  catch (\Throwable $e) {
    ce_report('field_config', $field_name, 'skipped: ' . $e->getMessage());
  }
}

// Bundle displays.
$bundle_displays = [
  ['civicrm_activity', 'meeting'],
  ['civicrm_event', 'conference'],
];
foreach ($bundle_displays as [$bundle_type, $bundle]) {
  $name = $bundle_type . '.' . $bundle . '.default';
  if (!isset($bundle_cache[$bundle_type][$bundle])) {
    ce_report('bundle_form_display', 'core.entity_form_display.' . $name, sprintf('skipped: bundle %s.%s does not exist', $bundle_type, $bundle));
    ce_report('bundle_view_display', 'core.entity_view_display.' . $name, sprintf('skipped: bundle %s.%s does not exist', $bundle_type, $bundle));
    continue;
  }

  try {
    $bundle_fields = $field_manager->getFieldDefinitions($bundle_type, $bundle);
  }
  catch (\Throwable $e) {
    ce_report('bundle_form_display', 'core.entity_form_display.' . $name, 'skipped: ' . $e->getMessage());
    ce_report('bundle_view_display', 'core.entity_view_display.' . $name, 'skipped: ' . $e->getMessage());
    continue;
  }

  try {
    ce_gen_reset('entity_form_display', $name);
    $display = EntityFormDisplay::create([
      'targetEntityType' => $bundle_type,
      'bundle' => $bundle,
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $weight = 0;
    foreach ($bundle_fields as $field_name => $field_definition) {
      if (!$field_definition->isDisplayConfigurable('form')) {
        continue;
      }
      $field_type = $field_definition->getType();
      if (!$widget_manager->getOptions($field_type)) {
        $display->removeComponent($field_name);
        continue;
      }
      $configuration = $widget_manager->prepareConfiguration($field_type, []);
      if (empty($configuration['type'])) {
        $display->removeComponent($field_name);
        continue;
      }
      $display->setComponent($field_name, [
        'type' => $configuration['type'],
        'weight' => $weight++,
        'region' => 'content',
      ]);
    }
    $display->save();
    ce_report('bundle_form_display', 'core.entity_form_display.' . $name, 'created');
  }
  catch (\Throwable $e) {
    ce_report('bundle_form_display', 'core.entity_form_display.' . $name, 'skipped: ' . $e->getMessage());
  }

  try {
    ce_gen_reset('entity_view_display', $name);
    $display = EntityViewDisplay::create([
      'targetEntityType' => $bundle_type,
      'bundle' => $bundle,
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $weight = 0;
    foreach ($bundle_fields as $field_name => $field_definition) {
      if (!$field_definition->isDisplayConfigurable('view')) {
        continue;
      }
      $field_type = $field_definition->getType();
      if (!$formatter_manager->getOptions($field_type)) {
        $display->removeComponent($field_name);
        continue;
      }
      $configuration = $formatter_manager->prepareConfiguration($field_type, ['label' => 'above']);
      if (empty($configuration['type'])) {
        $display->removeComponent($field_name);
        continue;
      }
      $display->setComponent($field_name, [
        'type' => $configuration['type'],
        'label' => 'above',
        'weight' => $weight++,
        'region' => 'content',
      ]);
    }

    if ($use_layout_builder && $bundle_type === 'civicrm_event' && $bundle === 'conference') {
      ce_gen_enable_layout_builder($display);
    }

    $display->save();
    ce_report('bundle_view_display', 'core.entity_view_display.' . $name, 'created');
  }
  catch (\Throwable $e) {
    ce_report('bundle_view_display', 'core.entity_view_display.' . $name, 'skipped: ' . $e->getMessage());
  }
}

/**
 * Turns on Layout Builder for a view display and seeds one section.
 *
 * Uses the LayoutBuilderEntityViewDisplay API when layout_builder has swapped
 * the entity class, and falls back to writing the third party settings by hand
 * otherwise, so the object still exercises the section storage rewrite path.
 *
 * @param \Drupal\Core\Entity\Entity\EntityViewDisplay $display
 *   The view display.
 */
function ce_gen_enable_layout_builder(EntityViewDisplay $display): void {
  $component_uuid = \Drupal::service('uuid')->generate();
  $component_configuration = [
    'id' => 'field_block:civicrm_event:conference:title',
    'label' => 'Title',
    'provider' => 'layout_builder',
    'label_display' => 'visible',
    'formatter' => [
      'type' => 'string',
      'label' => 'hidden',
      'settings' => ['link_to_entity' => FALSE],
      'third_party_settings' => [],
    ],
    'context_mapping' => ['entity' => 'layout_builder.entity'],
  ];

  if ($display instanceof LayoutBuilderEntityViewDisplay) {
    $display->enableLayoutBuilder();
    $display->setOverridable(FALSE);
    $section = new Section('layout_onecol', [], [
      $component_uuid => new SectionComponent($component_uuid, 'content', $component_configuration),
    ]);
    $display->removeAllSections();
    $display->insertSection(0, $section);
    return;
  }

  $display->setThirdPartySetting('layout_builder', 'enabled', TRUE);
  $display->setThirdPartySetting('layout_builder', 'allow_custom', FALSE);
  $display->setThirdPartySetting('layout_builder', 'sections', [
    [
      'layout_id' => 'layout_onecol',
      'layout_settings' => ['label' => ''],
      'components' => [
        $component_uuid => [
          'uuid' => $component_uuid,
          'region' => 'content',
          'configuration' => $component_configuration,
          'weight' => 0,
          'additional' => [],
        ],
      ],
      'third_party_settings' => [],
    ],
  ]);
}

// -----------------------------------------------------------------------------
// Base field overrides.
// -----------------------------------------------------------------------------
print "\nBase field overrides\n";
print str_repeat('-', 78) . "\n";

$overrides = [
  ['civicrm_contact', 'display_name', 'Full name'],
  ['civicrm_contribution', 'contribution_source', 'Source (overridden)'],
];
foreach ($overrides as [$type, $field_name, $label]) {
  $name = 'core.base_field_override.' . $type . '.' . $type . '.' . $field_name;
  try {
    $base_fields = $field_manager->getBaseFieldDefinitions($type);
    if (!isset($base_fields[$field_name])) {
      ce_report('base_field_override', $name, 'skipped: base field ' . $field_name . ' not found on ' . $type);
      continue;
    }
    ce_gen_reset('base_field_override', $type . '.' . $type . '.' . $field_name);
    BaseFieldOverride::createFromBaseFieldDefinition($base_fields[$field_name], $type)
      ->setLabel($label)
      ->save();
    ce_report('base_field_override', $name, 'created');
  }
  catch (\Throwable $e) {
    ce_report('base_field_override', $name, 'skipped: ' . $e->getMessage());
  }
}

// -----------------------------------------------------------------------------
// Targeted views: the objects that probe specific 5.0.x changes.
// -----------------------------------------------------------------------------
print "\nTargeted views\n";
print str_repeat('-', 78) . "\n";

// ce_activity_contacts: activity contact record filters + the bridge
// relationship. The assignee_id / target_id filter-only Views data entries are
// the known break case for the api4 rewrite.
try {
  $activity_data = ce_gen_views_data('civicrm_activity');
  if (!$activity_data) {
    throw new \RuntimeException('no Views data for civicrm_activity');
  }

  // A contact that is genuinely an assignee or target of some activity, so the
  // view returns rows rather than silently matching nothing.
  $seed_contact = 1;
  try {
    $api = \Drupal::service('civicrm_entity.api');
    foreach ([1, 3] as $record_type) {
      $records = $api->get('ActivityContact', [
        'record_type_id' => $record_type,
        'options' => ['limit' => 1],
      ]);
      if ($records) {
        $record = reset($records);
        if (!empty($record['contact_id'])) {
          $seed_contact = (int) $record['contact_id'];
          break;
        }
      }
    }
    if ($seed_contact === 1) {
      $records = $api->get('ActivityContact', ['options' => ['limit' => 1]]);
      if ($records) {
        $record = reset($records);
        if (!empty($record['contact_id'])) {
          $seed_contact = (int) $record['contact_id'];
        }
      }
    }
  }
  catch (\Throwable $e) {
    // Keep contact 1.
  }

  [$view, $executable] = ce_gen_view_new(
    'ce_activity_contacts',
    'CE activity contacts',
    'civicrm_activity',
    'Probes the activity contact record filters and the activity/contact bridge relationship.'
  );

  $numeric_value = ['min' => '', 'max' => '', 'value' => (string) $seed_contact];

  $executable->addHandler('default', 'filter', 'civicrm_activity', 'assignee_id', [
    'operator' => '=',
    'value' => $numeric_value,
    'exposed' => FALSE,
    'group' => 2,
  ]);
  $executable->addHandler('default', 'filter', 'civicrm_activity', 'target_id', [
    'operator' => '=',
    'value' => $numeric_value,
    'exposed' => FALSE,
    'group' => 2,
  ]);
  $relationship_id = $executable->addHandler('default', 'relationship', 'civicrm_activity', 'contact', [
    'required' => FALSE,
  ]);

  $field_ids = [];
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_activity', 'subject', []);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_activity', 'activity_date_time', []);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_activity', 'activity_end_datetime', []);
  // The module's own test view stores the text field's column handler with an
  // explicit entity_field pointing back at the base field.
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_activity', 'details__value', [
    'entity_type' => 'civicrm_activity',
    'entity_field' => 'details',
    'plugin_id' => 'field',
    'click_sort_column' => 'value',
    'type' => 'text_default',
  ]);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contact', 'display_name', [
    'relationship' => $relationship_id,
  ]);

  $executable->addHandler('default', 'sort', 'civicrm_activity', 'activity_date_time', ['order' => 'DESC']);
  ce_gen_add_areas($executable);

  $executable->newDisplay('page', 'Page', 'page_1');
  $executable->displayHandlers->get('page_1')->setOption('path', 'ce/activity-contacts');

  ce_gen_set_plugin($executable, 'default', 'access', 'perm', ['perm' => 'access content']);
  ce_gen_set_plugin($executable, 'default', 'row', 'fields', []);
  ce_gen_set_plugin($executable, 'default', 'style', 'table', ce_gen_table_style($field_ids, 'activity_date_time', $activity_data, 'civicrm_activity'));
  ce_gen_expand_handlers($executable);

  // Group 2 holds the two contact record filters, OR'd together.
  $executable->displayHandlers->get('default')->setOption('filter_groups', [
    'operator' => 'AND',
    'groups' => [
      1 => 'AND',
      2 => 'OR',
    ],
  ]);

  $view->save();
  ce_report('targeted_view', 'views.view.ce_activity_contacts', 'created (seed contact ' . $seed_contact . ')');
}
catch (\Throwable $e) {
  ce_report('targeted_view', 'views.view.ce_activity_contacts', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
}

// ce_activity_contact_numeric: the plain numeric filter 4.0.8 exposes on
// assignee_contact_id although civicrm_activity has no such column (the query
// fails), and which 5.0.x turns into the contact-record filter plugin with no
// configuration change. The inverse of ce_activity_contacts: broken before the
// upgrade, working after it.
try {
  [$view, $executable] = ce_gen_view_new(
    'ce_activity_contact_numeric',
    'CE activity contact numeric',
    'civicrm_activity',
    'Probes the numeric assignee_contact_id filter whose plugin changes between 4.0.8 and 5.0.x.'
  );
  $executable->addHandler('default', 'filter', 'civicrm_activity', 'assignee_contact_id', [
    'operator' => '=',
    'value' => ['min' => '', 'max' => '', 'value' => (string) $seed_contact],
    'exposed' => FALSE,
  ]);
  $field_ids = [];
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_activity', 'id', []);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_activity', 'subject', []);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_activity', 'activity_date_time', []);
  $executable->addHandler('default', 'sort', 'civicrm_activity', 'id', ['order' => 'DESC']);
  ce_gen_add_areas($executable);
  $executable->newDisplay('page', 'Page', 'page_1');
  $executable->displayHandlers->get('page_1')->setOption('path', 'ce/activity-contact-numeric');
  ce_gen_set_plugin($executable, 'default', 'access', 'perm', ['perm' => 'access content']);
  ce_gen_set_plugin($executable, 'default', 'row', 'fields', []);
  ce_gen_set_plugin($executable, 'default', 'style', 'table', ce_gen_table_style($field_ids, 'id', $activity_data, 'civicrm_activity'));
  ce_gen_expand_handlers($executable);
  $view->save();
  ce_report('targeted_view', 'views.view.ce_activity_contact_numeric', 'created (seed contact ' . $seed_contact . ')');
}
catch (\Throwable $e) {
  ce_report('targeted_view', 'views.view.ce_activity_contact_numeric', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
}

// ce_contribution_source: every place the contribution_source -> source rename
// can leak, in one object.
try {
  $contribution_data = ce_gen_views_data('civicrm_contribution');
  if (!$contribution_data) {
    throw new \RuntimeException('no Views data for civicrm_contribution');
  }
  [$view, $executable] = ce_gen_view_new(
    'ce_contribution_source',
    'CE contribution source',
    'civicrm_contribution',
    'Probes the contribution_source -> source rename across handler keys, entity_field, exposed identifiers and table columns.'
  );

  $field_ids = [];
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contribution', 'contribution_source', []);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contribution', 'total_amount', []);
  // A second handler on the same field, so the rewriter has to cope with the
  // generated `_1` suffix as well as the plain key.
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contribution', 'contribution_source', [
    'label' => 'Source (duplicate handler)',
  ], 'contribution_source_1');

  $executable->addHandler('default', 'filter', 'civicrm_contribution', 'contribution_source', ce_gen_expose('contribution_source', 'Contribution Source'));
  $executable->addHandler('default', 'sort', 'civicrm_contribution', 'contribution_source', ['order' => 'ASC']);
  $executable->addHandler('default', 'argument', 'civicrm_contribution', 'contribution_source', [
    'default_action' => 'default',
    'default_argument_type' => 'fixed',
    'default_argument_options' => ['argument' => 'Donation'],
    'exception' => ['value' => 'all', 'title_enable' => FALSE, 'title' => 'All'],
  ]);

  $relationship_id = $executable->addHandler('default', 'relationship', 'civicrm_contribution', 'contact_id', ['required' => FALSE]);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contact', 'display_name', ['relationship' => $relationship_id]);
  // current_employer has no api4 counterpart: a no-op field for the rewriter.
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contact', 'current_employer', ['relationship' => $relationship_id]);

  ce_gen_add_areas($executable);
  $executable->newDisplay('page', 'Page', 'page_1');
  $executable->displayHandlers->get('page_1')->setOption('path', 'ce/contribution-source');

  ce_gen_set_plugin($executable, 'default', 'access', 'perm', ['perm' => 'access content']);
  ce_gen_set_plugin($executable, 'default', 'row', 'fields', []);
  ce_gen_set_plugin($executable, 'default', 'style', 'table', ce_gen_table_style($field_ids, 'total_amount', $contribution_data, 'civicrm_contribution'));
  ce_gen_expand_handlers($executable);
  $view->save();
  ce_report('targeted_view', 'views.view.ce_contribution_source', 'created');
}
catch (\Throwable $e) {
  ce_report('targeted_view', 'views.view.ce_contribution_source', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
}

// ce_contribution_source_sort: the table style's default click-sort keyed on
// contribution_source. EntityField::clickSort() orders by the Drupal field's
// column name rather than the Views data's `real field` (source), so the query
// fails in every compatibility mode and only works in api4_native, where the
// field really is `source`. Kept apart so ce_contribution_source has a working
// baseline.
try {
  [$view, $executable] = ce_gen_view_new(
    'ce_contribution_source_sort',
    'CE contribution source sort',
    'civicrm_contribution',
    'Probes a table default sort keyed on contribution_source, a real-field column.'
  );
  $field_ids = [];
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contribution', 'id', []);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contribution', 'contribution_source', []);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contribution', 'total_amount', []);
  ce_gen_add_areas($executable);
  $executable->newDisplay('page', 'Page', 'page_1');
  $executable->displayHandlers->get('page_1')->setOption('path', 'ce/contribution-source-sort');
  ce_gen_set_plugin($executable, 'default', 'access', 'perm', ['perm' => 'access content']);
  ce_gen_set_plugin($executable, 'default', 'row', 'fields', []);
  ce_gen_set_plugin($executable, 'default', 'style', 'table', ce_gen_table_style($field_ids, 'contribution_source', $contribution_data, 'civicrm_contribution'));
  ce_gen_expand_handlers($executable);
  $view->save();
  ce_report('targeted_view', 'views.view.ce_contribution_source_sort', 'created');
}
catch (\Throwable $e) {
  ce_report('targeted_view', 'views.view.ce_contribution_source_sort', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
}

// ce_contact_vbo: the VBO bulk form plus the module's VBO action.
try {
  $contact_data = ce_gen_views_data('civicrm_contact');
  if (!$contact_data) {
    throw new \RuntimeException('no Views data for civicrm_contact');
  }
  if (!$module_handler->moduleExists('views_bulk_operations')) {
    throw new \RuntimeException('views_bulk_operations is not enabled');
  }
  [$view, $executable] = ce_gen_view_new(
    'ce_contact_vbo',
    'CE contact bulk operations',
    'civicrm_contact',
    'Probes the Views Bulk Operations integration and the civicrm_contact_add_to_group action.'
  );

  $field_ids = [];
  $field_ids[] = $executable->addHandler('default', 'field', 'views', 'views_bulk_operations_bulk_form', [
    'label' => 'Bulk operations',
    'batch' => TRUE,
    'batch_size' => 10,
    'form_step' => TRUE,
    'buttons' => FALSE,
    'action_title' => 'Action',
    'clear_on_exposed' => TRUE,
    'selected_actions' => [
      ['action_id' => 'civicrm_contact_add_to_group', 'preconfiguration' => []],
    ],
  ]);
  $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_contact', 'display_name', []);

  $executable->addHandler('default', 'filter', 'civicrm_contact', 'contact_type', ce_gen_expose('contact_type', 'Contact Type'));
  $executable->addHandler('default', 'argument', 'civicrm_contact', 'id', [
    'default_action' => 'default',
    'default_argument_type' => 'current_user_contact_id',
    'default_argument_options' => [],
    'exception' => ['value' => 'all', 'title_enable' => FALSE, 'title' => 'All'],
  ]);

  ce_gen_add_areas($executable);
  $executable->newDisplay('page', 'Page', 'page_1');
  $executable->displayHandlers->get('page_1')->setOption('path', 'ce/contact-vbo');

  ce_gen_set_plugin($executable, 'default', 'access', 'perm', ['perm' => 'access content']);
  ce_gen_set_plugin($executable, 'default', 'row', 'fields', []);
  ce_gen_set_plugin($executable, 'default', 'style', 'table', ce_gen_table_style($field_ids, 'display_name', $contact_data, 'civicrm_contact'));
  ce_gen_expand_handlers($executable);
  $view->save();
  ce_report('targeted_view', 'views.view.ce_contact_vbo', 'created');
}
catch (\Throwable $e) {
  ce_report('targeted_view', 'views.view.ce_contact_vbo', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
}

// ce_address: the address-only handlers -- proximity (filter only), distance
// (field + sort), world_region (no api4 counterpart), state province filter.
try {
  $address_data = ce_gen_views_data('civicrm_address');
  if (!$address_data) {
    throw new \RuntimeException('no Views data for civicrm_address');
  }

  $seed_city = '';
  $seed_state = '';
  try {
    $addresses = \Drupal::service('civicrm_entity.api')->get('Address', [
      'options' => ['limit' => 1],
      'return' => ['city', 'state_province_id'],
    ]);
    if ($addresses) {
      $address = reset($addresses);
      $seed_city = (string) ($address['city'] ?? '');
      $seed_state = (string) ($address['state_province_id'] ?? '');
    }
  }
  catch (\Throwable $e) {
    // Leave the proximity filter centred on nothing but structurally valid.
  }

  [$view, $executable] = ce_gen_view_new(
    'ce_address',
    'CE address',
    'civicrm_address',
    'Probes the address proximity filter, the calculated distance field/sort and the world_region no-counterpart field.'
  );

  $field_ids = [];
  foreach (['street_address', 'city', 'world_region', 'distance'] as $field_name) {
    if (isset($address_data[$field_name]['field'])) {
      $field_ids[] = $executable->addHandler('default', 'field', 'civicrm_address', $field_name, []);
    }
  }

  // Proximity is a filter-only entry; its value is a nested array, per
  // Proximity::defineOptions().
  // Exposed without a default: a fixed centre would make every execution
  // geocode, which needs a provider the test site does not have. The handler
  // shape (and the plugin id) is what the set needs to carry.
  $executable->addHandler('default', 'filter', 'civicrm_address', 'proximity', ce_gen_expose('proximity', 'Proximity') + [
    'value' => [
      'value' => '',
      'city' => '',
      'state_province_id' => '',
      'distance' => '',
      'distance_unit' => 'miles',
    ],
  ]);
  $executable->addHandler('default', 'filter', 'civicrm_address', 'state_province_id', ce_gen_expose('state_province_id', 'State/Province ID'));
  $executable->addHandler('default', 'filter', 'civicrm_address', 'world_region', ce_gen_expose('world_region', 'World Region'));

  if (isset($address_data['distance']['sort'])) {
    $executable->addHandler('default', 'sort', 'civicrm_address', 'distance', ['order' => 'ASC']);
  }
  $executable->addHandler('default', 'relationship', 'civicrm_address', 'contact_id', ['required' => FALSE]);

  ce_gen_add_areas($executable);
  $executable->newDisplay('page', 'Page', 'page_1');
  $executable->displayHandlers->get('page_1')->setOption('path', 'ce/address');

  ce_gen_set_plugin($executable, 'default', 'access', 'perm', ['perm' => 'access content']);
  ce_gen_set_plugin($executable, 'default', 'row', 'fields', []);
  ce_gen_set_plugin($executable, 'default', 'style', 'table', ce_gen_table_style($field_ids, 'city', $address_data, 'civicrm_address'));
  ce_gen_expand_handlers($executable);
  $view->save();
  ce_report('targeted_view', 'views.view.ce_address', 'created (seed city ' . ($seed_city ?: 'none') . ')');
}
catch (\Throwable $e) {
  ce_report('targeted_view', 'views.view.ce_address', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
}

// -----------------------------------------------------------------------------
// Rules reactions.
// -----------------------------------------------------------------------------
print "\nRules reactions\n";
print str_repeat('-', 78) . "\n";

if (!$module_handler->moduleExists('rules')) {
  ce_report('rules_reaction', 'rules.reaction.ce_contact_in_group_create_user', 'skipped: rules is not enabled');
  ce_report('rules_reaction', 'rules.reaction.ce_contact_linked_user', 'skipped: rules is not enabled');
}
else {
  $expression_manager = \Drupal::service('plugin.manager.rules_expression');

  // First CiviCRM group id, for the contact_in_group condition's `group`
  // context (a string context backed by CivicrmGroupOptions).
  $group_id = NULL;
  try {
    $groups = \Drupal::service('civicrm_entity.api')->get('Group', ['options' => ['limit' => 1]]);
    if ($groups) {
      $group = reset($groups);
      $group_id = (string) ($group['id'] ?? '');
    }
  }
  catch (\Throwable $e) {
    // Reported below.
  }

  if ($group_id === NULL || $group_id === '') {
    ce_report('rules_reaction', 'rules.reaction.ce_contact_in_group_create_user', 'skipped: no CiviCRM group available for the condition');
  }
  else {
    try {
      ce_gen_reset('rules_reaction_rule', 'ce_contact_in_group_create_user');
      $rule = $expression_manager->createRule();
      $rule->addCondition('civicrm_entity_contact_in_group',
        ContextConfig::create()
          ->map('civicrm_contact', 'civicrm_contact')
          ->setValue('group', $group_id)
      );
      $rule->addAction('civicrm_entity_user_create',
        ContextConfig::create()
          ->map('contact_id', 'civicrm_contact.id.value')
          ->setValue('is_active', TRUE)
          ->setValue('notify', FALSE)
          ->setValue('signin', FALSE)
          ->setValue('format', '{{ civicrm_contact.first_name.value }}.{{ civicrm_contact.last_name.value }}')
          ->process('format', 'rules_tokens')
      );
      ReactionRuleConfig::create([
        'id' => 'ce_contact_in_group_create_user',
        'label' => 'CE: create a Drupal user for a new contact in a group',
        'description' => 'Reacts to a new CiviCRM contact, checks group membership, then creates the linked Drupal user.',
        'tags' => ['civicrm_entity_config_set'],
        'events' => [['event_name' => 'rules_entity_insert:civicrm_contact']],
      ])->setExpression($rule)->save();
      ce_report('rules_reaction', 'rules.reaction.ce_contact_in_group_create_user', 'created (group ' . $group_id . ')');
    }
    catch (\Throwable $e) {
      ce_report('rules_reaction', 'rules.reaction.ce_contact_in_group_create_user', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
    }
  }

  try {
    ce_gen_reset('rules_reaction_rule', 'ce_contact_linked_user');
    $rule = $expression_manager->createRule();
    $rule->addCondition('civicrm_entity_drupal_user_exists',
      ContextConfig::create()->map('civicrm_contact', 'civicrm_contact')
    );
    // civicrm_entity_load_linked_user takes an integer contact_id, not the
    // entity, and provides `user_fetched`.
    $rule->addAction('civicrm_entity_load_linked_user',
      ContextConfig::create()
        ->map('contact_id', 'civicrm_contact.id.value')
        ->provideAs('user_fetched', 'ce_linked_user')
    );
    ReactionRuleConfig::create([
      'id' => 'ce_contact_linked_user',
      'label' => 'CE: load the Drupal user linked to a contact',
      'description' => 'Reacts to a new CiviCRM contact and loads the already linked Drupal user.',
      'tags' => ['civicrm_entity_config_set'],
      'events' => [['event_name' => 'rules_entity_insert:civicrm_contact']],
    ])->setExpression($rule)->save();
    ce_report('rules_reaction', 'rules.reaction.ce_contact_linked_user', 'created');
  }
  catch (\Throwable $e) {
    ce_report('rules_reaction', 'rules.reaction.ce_contact_linked_user', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
  }
}

// -----------------------------------------------------------------------------
// Search API server and index.
// -----------------------------------------------------------------------------
print "\nSearch API\n";
print str_repeat('-', 78) . "\n";

if (!$module_handler->moduleExists('search_api') || !$module_handler->moduleExists('search_api_db')) {
  ce_report('search_api_server', 'search_api.server.ce_db', 'skipped: search_api / search_api_db not enabled');
  ce_report('search_api_index', 'search_api.index.ce_civicrm', 'skipped: search_api / search_api_db not enabled');
}
else {
  try {
    ce_gen_reset('search_api_index', 'ce_civicrm');
    ce_gen_reset('search_api_server', 'ce_db');
    Server::create([
      'id' => 'ce_db',
      'name' => 'CE database server',
      'description' => 'Database backed server for the civicrm_entity configuration set.',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => [
        'database' => 'default:default',
        'min_chars' => 3,
        'matching' => 'words',
        'phrase' => 'bigram',
        'autocomplete' => [
          'suggest_suffix' => TRUE,
          'suggest_words' => TRUE,
        ],
      ],
    ])->save();
    ce_report('search_api_server', 'search_api.server.ce_db', 'created');
  }
  catch (\Throwable $e) {
    ce_report('search_api_server', 'search_api.server.ce_db', 'skipped: ' . $e->getMessage());
  }

  try {
    $index_fields = [
      'entity:civicrm_contact' => [
        'display_name' => 'text',
        'contact_type' => 'string',
        'current_employer' => 'string',
      ],
      'entity:civicrm_contribution' => [
        'contribution_source' => 'string',
        'total_amount' => 'decimal',
      ],
    ];
    $datasources = [];
    foreach (array_keys($index_fields) as $datasource_id) {
      $datasources[$datasource_id] = [];
    }

    $index = Index::create([
      'id' => 'ce_civicrm',
      'name' => 'CE CiviCRM index',
      'description' => 'Indexes CiviCRM contacts and contributions for the configuration set.',
      'status' => TRUE,
      'read_only' => FALSE,
      'server' => 'ce_db',
      'datasource_settings' => $datasources,
      'tracker_settings' => ['default' => ['indexing_order' => 'fifo']],
      'options' => [
        'index_directly' => FALSE,
        'cron_limit' => 50,
        'delete_on_fail' => TRUE,
        'track_changes_in_references' => TRUE,
      ],
    ]);
    $index->save();

    $fields_helper = \Drupal::service('search_api.fields_helper');
    $dropped = [];
    foreach ($index_fields as $datasource_id => $fields) {
      foreach ($fields as $property_path => $field_type) {
        $field = $fields_helper->createField($index, $property_path, [
          'label' => ucwords(str_replace('_', ' ', $property_path)),
          'datasource_id' => $datasource_id,
          'property_path' => $property_path,
          'type' => $field_type,
        ]);
        $index->addField($field);
      }
    }
    // Index::preSave() silently drops fields whose property path does not
    // resolve, so re-load and compare after saving.
    $index->save();
    $saved = Index::load('ce_civicrm');
    $expected = 0;
    foreach ($index_fields as $fields) {
      $expected += count($fields);
    }
    $actual = count($saved->getFields());
    foreach ($index_fields as $datasource_id => $fields) {
      foreach (array_keys($fields) as $property_path) {
        if (!$saved->getField($property_path)) {
          $dropped[] = $datasource_id . '/' . $property_path;
        }
      }
    }
    $status = $dropped
      ? sprintf('created (%d of %d fields; dropped: %s)', $actual, $expected, implode(', ', $dropped))
      : sprintf('created (%d fields)', $actual);
    ce_report('search_api_index', 'search_api.index.ce_civicrm', $status);
  }
  catch (\Throwable $e) {
    ce_report('search_api_index', 'search_api.index.ce_civicrm', 'skipped: ' . get_class($e) . ': ' . $e->getMessage());
  }
}

// -----------------------------------------------------------------------------
// Summary.
// -----------------------------------------------------------------------------
$summary = ce_summary();
printf("\nDone. %d objects created, %d skipped.\n", $summary['created'], $summary['skipped']);
print "Next: drush php:script export.php -- <set-root> --clean\n";

return 0;
