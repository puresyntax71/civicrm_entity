<?php

/**
 * @file
 * Version-neutral, read-only checkpoint of a CiviCRM Entity site.
 *
 * Collects everything an upgrade test needs to compare a Drupal 11 site running
 * civicrm_entity 4.0.8 against a Drupal 12 site running the 5.0.x branch:
 * Views, entity displays, fields, base field overrides, Rules reactions, Search
 * API indexes, VBO actions, status report entries and recent watchdog rows.
 *
 * It runs unchanged on both sites. Nothing outside core is imported; every
 * contributed integration is reached through a feature test
 * (\Drupal::hasService(), moduleHandler()->moduleExists(), class_exists()), and
 * no class from Drupal\civicrm_entity\Api is referenced, because that namespace
 * exists only on 5.0.x.
 *
 * READ-ONLY GUARANTEE. This script performs no config save, no state save, no
 * entity save, no cache rebuild and no CiviCRM write. It renders Views, entity
 * forms and entity view displays, reads configuration, reads state, reads the
 * watchdog table and calls CiviCRM read APIs. The only requirement hooks it
 * invokes are civicrm_entity's own, precisely so that update.module's runtime
 * requirements -- which queue release fetch tasks -- are never triggered; pass
 * --full-requirements to opt into the whole status report instead.
 *
 * Usage, from the site root of whichever site is being measured:
 *   vendor/bin/drush -l <uri> php:script <path>/checkpoint.php -- \
 *     <name> <out.json> [--rows=5] [--since-wid=N] [--only=a,b] [--views=id,id]
 *
 * @see compare.php
 * @see README.md
 */

use Drupal\Core\Database\Database;

/**
 * Collects one checkpoint.
 *
 * Every unit of work -- a single view display, a single form display -- runs
 * inside its own try/catch and its own error handler, so a fatal-free failure
 * anywhere is recorded as data rather than ending the run. A shutdown handler
 * writes whatever was collected if the process dies anyway.
 */
final class CivicrmEntityUpgradeCheckpoint {

  /**
   * Sections collected when --only is not given.
   */
  const SECTIONS = [
    'meta',
    'settings',
    'state',
    'entity_definitions',
    'views_data',
    'views',
    'form_displays',
    'view_displays',
    'fields',
    'base_field_overrides',
    'rules',
    'search_api',
    'vbo',
    'requirements',
    'watchdog',
    'custom_fields',
  ];

  /**
   * Views data column names probed on every table in self::VIEWS_DATA_TABLES.
   *
   * These are the names that moved, were renamed or were dropped between the
   * API3 views integration and the API4 one, plus the ones that are expected to
   * survive untouched and act as a control.
   */
  const VIEWS_DATA_PROBES = [
    'assignee_id',
    'target_id',
    'assignee_contact_id',
    'target_contact_id',
    'source_contact_id',
    'contribution_source',
    'source',
    'current_employer',
    'employer_id',
    'world_region',
    'proximity',
    'distance',
    'state_province_id',
    'bundle',
  ];

  /**
   * Tables probed for views data.
   */
  const VIEWS_DATA_TABLES = [
    'civicrm_activity',
    'civicrm_contribution',
    'civicrm_contact',
    'civicrm_address',
    'civicrm_event',
  ];

  /**
   * Views handler collections walked when looking for broken handlers.
   */
  const HANDLER_TYPES = [
    'field',
    'filter',
    'sort',
    'argument',
    'relationship',
    'header',
    'footer',
    'empty',
  ];

  /**
   * Typed data filter plugin ids the Rules integration ships.
   */
  const TYPED_DATA_FILTERS = ['firstdotlast', 'FirstLast', 'initialdotlast'];

  /**
   * VBO action plugin ids the module ships.
   */
  const VBO_ACTIONS = ['civicrm_contact_add_to_group'];

  /**
   * Modules whose presence changes how a checkpoint should be read.
   */
  const TRACKED_MODULES = [
    'civicrm',
    'config',
    'dblog',
    'field_ui',
    'layout_builder',
    'rules',
    'search_api',
    'search_api_db',
    'typed_data',
    'views',
    'views_bulk_operations',
  ];

  /**
   * Checkpoint name, from the first positional argument.
   *
   * @var string
   */
  private $name;

  /**
   * Absolute path the JSON report is written to.
   *
   * @var string
   */
  private $outFile;

  /**
   * Parsed --key=value options.
   *
   * @var array
   */
  private $options;

  /**
   * Sections to collect.
   *
   * @var string[]
   */
  private $sections;

  /**
   * The report being built.
   *
   * @var array
   */
  private $report = [];

  /**
   * Warnings collected by the active per-unit error handler, keyed by identity.
   *
   * @var array
   */
  private $warnings = [];

  /**
   * Deprecations counted by the active per-unit error handler.
   *
   * @var int
   */
  private $deprecations = 0;

  /**
   * Whether an error handler is currently installed.
   *
   * @var bool
   */
  private $unitOpen = FALSE;

  /**
   * Start of the run, as a UNIX timestamp.
   *
   * @var int
   */
  private $startedAt = 0;

  /**
   * Start of the run, as a float, for the duration.
   *
   * @var float
   */
  private $startedMicro = 0.0;

  /**
   * Whether the report has already been written to disk.
   *
   * @var bool
   */
  private $written = FALSE;

  /**
   * Base field definitions per entity type, so they are derived only once.
   *
   * @var array
   */
  private $baseFieldCache = [];

  /**
   * Constructs the checkpoint runner.
   *
   * @param array $argv
   *   Arguments after the script name, as Drush hands them over in $extra.
   *
   * @throws \InvalidArgumentException
   *   When the two positional arguments are missing.
   */
  public function __construct(array $argv) {
    $positional = [];
    $this->options = [];
    foreach ($argv as $arg) {
      if (strpos($arg, '--') === 0) {
        $pair = explode('=', substr($arg, 2), 2);
        $this->options[$pair[0]] = isset($pair[1]) ? $pair[1] : TRUE;
      }
      else {
        $positional[] = $arg;
      }
    }
    if (count($positional) < 2) {
      throw new \InvalidArgumentException('Usage: checkpoint.php -- <name> <out.json> [--rows=5] [--since-wid=N] [--only=…] [--views=…] [--full-requirements]');
    }
    $this->name = $positional[0];
    $this->outFile = $positional[1];

    $only = $this->option('only', '');
    $this->sections = $only === '' ? self::SECTIONS : array_values(array_intersect(self::SECTIONS, array_map('trim', explode(',', $only))));
    // meta is never optional: without it a report cannot be interpreted.
    if (!in_array('meta', $this->sections, TRUE)) {
      array_unshift($this->sections, 'meta');
    }

    // Pre-seed every section so a report is structurally complete even when the
    // run dies half way through, and so compare.php never has to guess whether
    // an absent section means "not collected" or "nothing found".
    foreach (self::SECTIONS as $section) {
      $this->report[$section] = [];
    }
    $this->report['meta'] = ['checkpoint' => $this->name];
  }

  /**
   * Returns an option value.
   *
   * @param string $key
   *   Option name, without the leading dashes.
   * @param mixed $default
   *   Value returned when the option was not given.
   *
   * @return mixed
   *   The option value.
   */
  private function option($key, $default = NULL) {
    return array_key_exists($key, $this->options) ? $this->options[$key] : $default;
  }

  /**
   * Whether a section should be collected.
   *
   * @param string $section
   *   Section name.
   *
   * @return bool
   *   TRUE when the section is in scope.
   */
  private function wants($section) {
    return in_array($section, $this->sections, TRUE);
  }

  /**
   * Writes one progress line to stdout.
   *
   * @param string $line
   *   The line, without a trailing newline.
   */
  private function progress($line) {
    fwrite(STDOUT, $line . PHP_EOL);
    if (function_exists('flush')) {
      @flush();
    }
  }

  /**
   * Installs the per-unit error handler.
   *
   * Warnings and notices are collected and deduplicated; deprecations are only
   * counted, because PHP 8.5 plus contributed code produces them in volume and
   * listing them would drown the diff.
   */
  private function beginUnit() {
    $this->warnings = [];
    $this->deprecations = 0;
    $this->unitOpen = TRUE;
    // FormState keeps a static "any errors" flag. A form built by an earlier
    // unit that failed validation (an exposed filter whose default is not one
    // of its options, say) leaves it set, and ViewExecutable::build() then
    // refuses to process the next view's exposed form -- at which point
    // _build('filter') applies every exposed filter with its stored default
    // instead of skipping it. Each unit starts with a clean slate, and the
    // messages those forms queued are dropped so they cannot pile up.
    (new \Drupal\Core\Form\FormState())->clearErrors();
    \Drupal::messenger()->deleteAll();
    set_error_handler(function ($errno, $errstr, $errfile = '', $errline = 0) {
      if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
        $this->deprecations++;
        return TRUE;
      }
      if (in_array($errno, [E_WARNING, E_NOTICE, E_USER_WARNING, E_USER_NOTICE, E_USER_ERROR], TRUE)) {
        $key = $errstr . '@' . $errfile . ':' . $errline;
        if (!isset($this->warnings[$key])) {
          $this->warnings[$key] = [
            'message' => $this->clip((string) $errstr, 500),
            'at' => $this->relativePath((string) $errfile) . ':' . $errline,
            'count' => 0,
          ];
        }
        $this->warnings[$key]['count']++;
        return TRUE;
      }
      // Anything else falls through to Drupal's handler.
      return FALSE;
    });
  }

  /**
   * Removes the per-unit error handler and returns what it collected.
   *
   * @return array
   *   An array with 'warnings' and 'deprecations' keys.
   */
  private function endUnit() {
    if ($this->unitOpen) {
      restore_error_handler();
      $this->unitOpen = FALSE;
    }
    return [
      'warnings' => array_values($this->warnings),
      'deprecations' => $this->deprecations,
    ];
  }

  /**
   * Formats a throwable for the report.
   *
   * @param \Throwable $e
   *   The throwable.
   *
   * @return string
   *   "Class: message", clipped.
   */
  private function formatException(\Throwable $e) {
    return $this->clip(get_class($e) . ': ' . $e->getMessage(), 800);
  }

  /**
   * Truncates a string, marking that it was truncated.
   *
   * @param string $value
   *   The string.
   * @param int $length
   *   Maximum length.
   *
   * @return string
   *   The clipped string.
   */
  private function clip($value, $length) {
    $value = (string) $value;
    return strlen($value) > $length ? substr($value, 0, $length) . '…' : $value;
  }

  /**
   * Strips the site root from a path so two sites produce comparable output.
   *
   * @param string $path
   *   An absolute path.
   *
   * @return string
   *   The path relative to the Drupal root where possible.
   */
  private function relativePath($path) {
    $roots = [];
    if (defined('DRUPAL_ROOT')) {
      $roots[] = DRUPAL_ROOT;
      $roots[] = dirname(DRUPAL_ROOT);
    }
    foreach ($roots as $root) {
      if ($root && strpos($path, $root . '/') === 0) {
        return substr($path, strlen($root) + 1);
      }
    }
    return $path;
  }

  /**
   * Reduces a render array, markup object or string to plain text.
   *
   * @param mixed $value
   *   The value.
   * @param int $length
   *   Maximum length of the result.
   *
   * @return string|null
   *   Plain text, or NULL when there was nothing to render.
   */
  private function toPlainText($value, $length = 600) {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    try {
      if (is_array($value)) {
        $value = $this->renderIsolated($value);
      }
      $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)));
      return $text === '' ? NULL : $this->clip($text, $length);
    }
    catch (\Throwable $e) {
      return $this->clip('RENDER ERROR: ' . $this->formatException($e), $length);
    }
  }

  /**
   * Renders a render array without leaking cache metadata into the caller.
   *
   * renderInIsolation() is the Drupal 10.3+ name; renderPlain() is kept as the
   * fallback so the script also runs on older sites.
   *
   * @param array $build
   *   The render array, passed by reference as the renderer requires.
   *
   * @return string
   *   The rendered markup.
   */
  private function renderIsolated(array $build) {
    $renderer = \Drupal::service('renderer');
    if (method_exists($renderer, 'renderInIsolation')) {
      return (string) $renderer->renderInIsolation($build);
    }
    return (string) $renderer->renderPlain($build);
  }

  /**
   * Collapses rendered markup to a comparable excerpt.
   *
   * @param string $html
   *   The markup.
   * @param int $length
   *   Excerpt length.
   *
   * @return string
   *   Whitespace-collapsed plain text.
   */
  private function excerpt($html, $length = 2000) {
    $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $html)));
    return $this->clip($text, $length);
  }

  /**
   * Lists configuration object names with a given prefix.
   *
   * @param string $prefix
   *   The prefix.
   *
   * @return string[]
   *   Sorted names.
   */
  private function listConfig($prefix) {
    $names = \Drupal::configFactory()->listAll($prefix);
    sort($names);
    return $names;
  }

  /**
   * Runs the checkpoint.
   */
  public function run() {
    $this->startedAt = time();
    $this->startedMicro = microtime(TRUE);
    $this->report['meta']['started'] = gmdate('c', $this->startedAt);

    $switcher = \Drupal::hasService('account_switcher') ? \Drupal::service('account_switcher') : NULL;
    $switched = FALSE;
    try {
      if ($switcher) {
        $account = \Drupal::entityTypeManager()->getStorage('user')->load(1);
        if ($account) {
          $switcher->switchTo($account);
          $switched = TRUE;
        }
      }
      $this->collect();
    }
    catch (\Throwable $e) {
      $this->report['meta']['fatal'] = $this->formatException($e);
      $this->progress('FATAL ' . $this->formatException($e));
    }
    finally {
      if ($switched) {
        try {
          $switcher->switchBack();
        }
        catch (\Throwable $e) {
          // A failed switch-back must not lose the report.
          $this->report['meta']['switch_back_error'] = $this->formatException($e);
        }
      }
      $this->write();
    }
  }

  /**
   * Runs each requested section, isolating failures to that section.
   */
  private function collect() {
    $order = [
      'meta' => 'collectMeta',
      'settings' => 'collectSettings',
      'state' => 'collectState',
      'entity_definitions' => 'collectEntityDefinitions',
      'custom_fields' => 'collectCustomFields',
      'views_data' => 'collectViewsData',
      'views' => 'collectViews',
      'form_displays' => 'collectFormDisplays',
      'view_displays' => 'collectViewDisplays',
      'fields' => 'collectFields',
      'base_field_overrides' => 'collectBaseFieldOverrides',
      'rules' => 'collectRules',
      'search_api' => 'collectSearchApi',
      'vbo' => 'collectVbo',
      'requirements' => 'collectRequirements',
      'watchdog' => 'collectWatchdog',
    ];
    foreach ($order as $section => $method) {
      if (!$this->wants($section)) {
        continue;
      }
      try {
        $this->{$method}();
      }
      catch (\Throwable $e) {
        $this->report[$section] = ['_error' => $this->formatException($e)];
        $this->progress(sprintf('[%s] SECTION FAILED %s', $section, $this->formatException($e)));
      }
    }
  }

  /**
   * Collects the meta section.
   */
  private function collectMeta() {
    $meta = $this->report['meta'];
    $meta['drupal_version'] = \Drupal::VERSION;
    $meta['php_version'] = PHP_VERSION;

    $this->beginUnit();
    $meta['civicrm_version'] = NULL;
    try {
      if (\Drupal::hasService('civicrm')) {
        \Drupal::service('civicrm')->initialize();
        if (class_exists('CRM_Utils_System')) {
          $meta['civicrm_version'] = (string) \CRM_Utils_System::version();
        }
      }
    }
    catch (\Throwable $e) {
      $meta['civicrm_version_error'] = $this->formatException($e);
    }
    $unit = $this->endUnit();
    if ($unit['warnings']) {
      $meta['civicrm_init_warnings'] = $unit['warnings'];
    }

    $module_list = \Drupal::service('extension.list.module');
    $version = NULL;
    try {
      $info = $module_list->getExtensionInfo('civicrm_entity');
      $version = isset($info['version']) ? $info['version'] : NULL;
    }
    catch (\Throwable $e) {
      $meta['civicrm_entity_version_error'] = $this->formatException($e);
    }
    $meta['civicrm_entity_version'] = $version === NULL ? 'dev' : $version;

    // The 5.0.x branch is the one that introduced src/Api. That directory is
    // the only version marker that works on a dev checkout, where the .info.yml
    // carries no version at all.
    $line = 'unknown';
    try {
      $path = $module_list->getPath('civicrm_entity');
      $absolute = (defined('DRUPAL_ROOT') ? DRUPAL_ROOT . '/' : '') . $path;
      $line = is_dir($absolute . '/src/Api') ? '5.0.x' : '4.0.x';
    }
    catch (\Throwable $e) {
      $meta['civicrm_entity_line_error'] = $this->formatException($e);
    }
    $meta['line'] = $line;

    $handler = \Drupal::moduleHandler();
    $candidates = self::TRACKED_MODULES;
    foreach (array_keys($handler->getModuleList()) as $module) {
      if (strpos($module, 'civicrm_entity') === 0) {
        $candidates[] = $module;
      }
    }
    $candidates = array_unique($candidates);
    sort($candidates);
    $meta['modules'] = array_values(array_filter($candidates, function ($module) use ($handler) {
      return $handler->moduleExists($module);
    }));

    $meta['civicrm_components'] = [];
    try {
      if (class_exists('CRM_Core_Component')) {
        $components = \CRM_Core_Component::getEnabledComponents();
        $meta['civicrm_components'] = array_values(array_keys($components));
        sort($meta['civicrm_components']);
      }
    }
    catch (\Throwable $e) {
      $meta['civicrm_components_error'] = $this->formatException($e);
    }

    $settings = \Drupal::config('civicrm_entity.settings');
    $meta['api_backend'] = $settings->get('api_backend');

    $meta['max_wid'] = 0;
    try {
      if (\Drupal::moduleHandler()->moduleExists('dblog')) {
        $max = Database::getConnection()->query('SELECT MAX(wid) FROM {watchdog}')->fetchField();
        $meta['max_wid'] = $max === NULL || $max === FALSE ? 0 : (int) $max;
      }
    }
    catch (\Throwable $e) {
      $meta['max_wid_error'] = $this->formatException($e);
    }

    $meta['since_wid'] = (int) $this->option('since-wid', 0);
    $meta['rows'] = (int) $this->option('rows', 5);
    $meta['sections'] = $this->sections;
    $this->report['meta'] = $meta;
    $this->progress(sprintf(
      '[meta] %s | Drupal %s | PHP %s | CiviCRM %s | civicrm_entity %s (%s) | api_backend=%s | max_wid=%d',
      $this->name,
      $meta['drupal_version'],
      $meta['php_version'],
      $meta['civicrm_version'] === NULL ? 'n/a' : $meta['civicrm_version'],
      $meta['civicrm_entity_version'],
      $meta['line'],
      $meta['api_backend'] === NULL ? 'null' : $meta['api_backend'],
      $meta['max_wid']
    ));
  }

  /**
   * Collects civicrm_entity.settings.
   *
   * _core is dropped: its default_config_hash differs between any two sites
   * that were installed separately and would swamp the diff with noise.
   */
  private function collectSettings() {
    $data = \Drupal::config('civicrm_entity.settings')->getRawData();
    unset($data['_core']);
    $this->report['settings'] = $data;
    $this->progress(sprintf('[settings] %d keys', count($data)));
  }

  /**
   * Collects the two 5.0.x state keys, which are NULL on 4.0.8.
   */
  private function collectState() {
    $state = \Drupal::state();
    $keys = [
      'civicrm_entity.api4_upgrade_audit',
      'civicrm_entity.api4_forced_api3_entities',
    ];
    $out = [];
    foreach ($keys as $key) {
      $value = $state->get($key);
      // A large audit is summarised rather than embedded, so the report stays
      // readable and diffable.
      $encoded = json_encode($value);
      if (is_array($value) && $encoded !== FALSE && strlen($encoded) > 200000) {
        $out[$key] = [
          '_truncated' => TRUE,
          '_bytes' => strlen($encoded),
          '_keys' => array_keys($value),
        ];
      }
      else {
        $out[$key] = $value;
      }
    }
    $this->report['state'] = $out;
    $this->progress(sprintf(
      '[state] api4_upgrade_audit=%s api4_forced_api3_entities=%s',
      $out['civicrm_entity.api4_upgrade_audit'] === NULL ? 'null' : 'set',
      $out['civicrm_entity.api4_forced_api3_entities'] === NULL ? 'null' : 'set'
    ));
  }

  /**
   * Returns base field definitions for an entity type, cached.
   *
   * @param string $entity_type_id
   *   The entity type id.
   *
   * @return array
   *   Base field definitions, or an empty array when deriving them threw.
   */
  private function baseFields($entity_type_id) {
    if (!array_key_exists($entity_type_id, $this->baseFieldCache)) {
      try {
        $this->baseFieldCache[$entity_type_id] = \Drupal::service('entity_field.manager')->getBaseFieldDefinitions($entity_type_id);
      }
      catch (\Throwable $e) {
        $this->baseFieldCache[$entity_type_id] = ['_error' => $this->formatException($e)];
      }
    }
    return $this->baseFieldCache[$entity_type_id];
  }

  /**
   * Returns the civicrm_* entity type definitions, sorted by id.
   *
   * @return \Drupal\Core\Entity\EntityTypeInterface[]
   *   Definitions keyed by id.
   */
  private function civicrmEntityTypes() {
    $types = [];
    foreach (\Drupal::entityTypeManager()->getDefinitions() as $id => $type) {
      if (strpos($id, 'civicrm_') === 0) {
        $types[$id] = $type;
      }
    }
    ksort($types);
    return $types;
  }

  /**
   * Collects entity definition state.
   */
  private function collectEntityDefinitions() {
    $manager = \Drupal::service('entity.definition_update_manager');
    $out = [
      'needs_updates' => NULL,
      'change_summary' => [],
      'types' => [],
    ];
    try {
      $out['needs_updates'] = (bool) $manager->needsUpdates();
    }
    catch (\Throwable $e) {
      $out['needs_updates_error'] = $this->formatException($e);
    }
    try {
      foreach ($manager->getChangeSummary() as $entity_type_id => $changes) {
        foreach ((array) $changes as $change) {
          $out['change_summary'][] = $entity_type_id . ': ' . $this->toPlainText($change, 300);
        }
      }
      sort($out['change_summary']);
    }
    catch (\Throwable $e) {
      $out['change_summary_error'] = $this->formatException($e);
    }

    $bundle_info = \Drupal::service('entity_type.bundle.info');
    foreach ($this->civicrmEntityTypes() as $id => $type) {
      $this->beginUnit();
      $record = [];
      try {
        $installed = NULL;
        try {
          $installed = $manager->getEntityType($id) !== NULL;
        }
        catch (\Throwable $e) {
          $installed = FALSE;
        }
        $record['installed'] = $installed;
        $record['bundle_key'] = $type->hasKey('bundle');
        $record['bundles'] = count($bundle_info->getBundleInfo($id));
        $base = $this->baseFields($id);
        if (isset($base['_error'])) {
          $record['base_fields'] = NULL;
          $record['error'] = $base['_error'];
        }
        else {
          $record['base_fields'] = count($base);
        }
        $record['has_form_handler'] = $type->hasHandlerClass('form', 'default');
        $record['has_view_builder'] = $type->hasViewBuilderClass();
        $record['ui_exposed'] = $type->get('civicrm_entity_ui_exposed');
      }
      catch (\Throwable $e) {
        $record['error'] = $this->formatException($e);
      }
      $unit = $this->endUnit();
      $record['warnings'] = $unit['warnings'];
      $record['deprecations'] = $unit['deprecations'];
      $out['types'][$id] = $record;
    }
    $this->report['entity_definitions'] = $out;
    $this->progress(sprintf(
      '[entity_definitions] needs_updates=%s changes=%d types=%d',
      var_export($out['needs_updates'], TRUE),
      count($out['change_summary']),
      count($out['types'])
    ));
  }

  /**
   * Maps custom field labels to the site's custom_N ids.
   *
   * Custom field ids are allocated per site, so a raw custom_7 on one site is
   * not the custom_7 on another. The label is the stable identifier, which lets
   * compare.php translate between the two.
   */
  private function collectCustomFields() {
    $api = \Drupal::hasService('civicrm_entity.api') ? \Drupal::service('civicrm_entity.api') : NULL;
    $out = [];
    foreach ($this->civicrmEntityTypes() as $id => $type) {
      $base = $this->baseFields($id);
      if (isset($base['_error'])) {
        continue;
      }
      $map = [];
      foreach ($base as $name => $definition) {
        if (!preg_match('/^custom_\d+$/', $name)) {
          continue;
        }
        $label = NULL;
        if ($api && method_exists($api, 'getCustomFieldMetadata')) {
          try {
            $metadata = $api->getCustomFieldMetadata($name);
            if (is_array($metadata)) {
              $group = isset($metadata['title']) ? (string) $metadata['title'] : '';
              $field = isset($metadata['label']) ? (string) $metadata['label'] : (isset($metadata['name']) ? (string) $metadata['name'] : '');
              $label = trim($group === '' ? $field : $group . ': ' . $field);
            }
          }
          catch (\Throwable $e) {
            $label = NULL;
          }
        }
        if ($label === NULL || $label === '') {
          try {
            $label = (string) $definition->getLabel();
          }
          catch (\Throwable $e) {
            $label = $name;
          }
        }
        // Two custom fields can share a label; keep both by suffixing.
        $key = $label;
        $n = 2;
        while (isset($map[$key])) {
          $key = $label . ' #' . $n;
          $n++;
        }
        $map[$key] = $name;
      }
      if ($map) {
        ksort($map);
        $out[$id] = $map;
      }
    }
    $this->report['custom_fields'] = $out;
    $total = 0;
    foreach ($out as $map) {
      $total += count($map);
    }
    $this->progress(sprintf('[custom_fields] %d fields across %d entity types', $total, count($out)));
  }

  /**
   * Probes views data for the columns that the API4 rewrite moves or drops.
   */
  private function collectViewsData() {
    if (!\Drupal::moduleHandler()->moduleExists('views')) {
      $this->report['views_data'] = ['_skipped' => 'views not enabled'];
      return;
    }
    $views_data = \Drupal::service('views.views_data');
    $out = [];
    foreach (self::VIEWS_DATA_TABLES as $table) {
      $this->beginUnit();
      $entry = [];
      try {
        $data = $views_data->get($table);
        foreach (self::VIEWS_DATA_PROBES as $probe) {
          if (!isset($data[$probe]) || !is_array($data[$probe])) {
            $entry[$probe] = NULL;
            continue;
          }
          $handlers = [];
          foreach (['field', 'filter', 'sort', 'argument', 'relationship'] as $kind) {
            if (isset($data[$probe][$kind])) {
              $handlers[] = $kind;
            }
          }
          $entry[$probe] = [
            'handlers' => $handlers,
            'filter_plugin' => isset($data[$probe]['filter']['id']) ? $data[$probe]['filter']['id'] : NULL,
            'field_plugin' => isset($data[$probe]['field']['id']) ? $data[$probe]['field']['id'] : NULL,
          ];
        }
      }
      catch (\Throwable $e) {
        $entry['_error'] = $this->formatException($e);
      }
      $unit = $this->endUnit();
      if ($unit['warnings']) {
        $entry['_warnings'] = $unit['warnings'];
      }
      $out[$table] = $entry;
      $present = 0;
      foreach ($entry as $key => $value) {
        if (strpos($key, '_') !== 0 && $value !== NULL) {
          $present++;
        }
      }
      $this->progress(sprintf('[views_data] %s: %d/%d probes present', $table, $present, count(self::VIEWS_DATA_PROBES)));
    }
    $this->report['views_data'] = $out;
  }

  /**
   * Returns the view ids to examine.
   *
   * @return string[]
   *   View ids.
   */
  private function targetViewIds() {
    $explicit = $this->option('views', '');
    if ($explicit !== '' && $explicit !== TRUE) {
      return array_values(array_filter(array_map('trim', explode(',', $explicit))));
    }
    $ids = [];
    foreach ($this->listConfig('views.view.ce_') as $name) {
      $ids[] = substr($name, strlen('views.view.'));
    }
    return $ids;
  }

  /**
   * Executes and renders every display of every targeted view.
   */
  private function collectViews() {
    if (!\Drupal::moduleHandler()->moduleExists('views') || !class_exists('Drupal\views\Views')) {
      $this->report['views'] = ['_skipped' => 'views not enabled'];
      return;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('view');
    $rows_sample = (int) $this->option('rows', 5);
    $out = [];
    foreach ($this->targetViewIds() as $view_id) {
      $config = $storage->load($view_id);
      if (!$config) {
        $out[$view_id] = ['_error' => 'view config not found'];
        $this->progress(sprintf('[views] %s: MISSING', $view_id));
        continue;
      }
      $view_record = [
        '_base_table' => $config->get('base_table'),
        '_status' => (bool) $config->status(),
        'displays' => [],
      ];
      $display_ids = array_keys((array) $config->get('display'));
      sort($display_ids);
      foreach ($display_ids as $display_id) {
        $view_record['displays'][$display_id] = $this->probeViewDisplay($view_id, $display_id, $rows_sample);
        $d = $view_record['displays'][$display_id];
        $this->progress(sprintf(
          '[views] %s:%s rows=%s total=%s broken=%d warn=%d dep=%d%s',
          $view_id,
          $display_id,
          $d['row_count'] === NULL ? 'n/a' : $d['row_count'],
          $d['total_rows'] === NULL ? 'n/a' : $d['total_rows'],
          count($d['broken_handlers']),
          count($d['warnings']),
          $d['deprecations'],
          $d['exception'] === NULL ? '' : ' EXCEPTION ' . $d['exception']
        ));
      }
      $out[$view_id] = $view_record;
    }
    $this->report['views'] = $out;
  }

  /**
   * Probes one view display.
   *
   * @param string $view_id
   *   The view id.
   * @param string $display_id
   *   The display id.
   * @param int $rows_sample
   *   How many result ids to record.
   *
   * @return array
   *   The display record.
   */
  private function probeViewDisplay($view_id, $display_id, $rows_sample) {
    $record = [
      'executed' => FALSE,
      'exception' => NULL,
      'warnings' => [],
      'deprecations' => 0,
      'broken_handlers' => [],
      'row_count' => NULL,
      'total_rows' => NULL,
      'sample_ids' => [],
      'query' => NULL,
      'rendered_excerpt' => NULL,
      'rendered_length' => NULL,
      'rendered_broken_text' => 0,
      'component_count' => NULL,
    ];
    $this->beginUnit();
    $view = NULL;
    // Every view runs against a fresh request. An exposed form processed for
    // one view leaves its input in the shared request, and the next view's
    // exposed filters then read that input as their own (an empty string that
    // is applied as `LIKE ''`), so views executed after a listing with many
    // exposed filters failed with columns that were never theirs.
    $request_stack = \Drupal::requestStack();
    // A duplicate keeps the session and attributes the exposed form needs and
    // starts with an empty query bag.
    $request_stack->push($request_stack->getCurrentRequest()->duplicate([]));
    try {
      $view = \Drupal\views\Views::getView($view_id);
      if (!$view) {
        $record['exception'] = 'Views::getView() returned NULL';
      }
      else {
        $view->setDisplay($display_id);
        $view->setExposedInput([]);
        $view->initHandlers();
        $record['broken_handlers'] = $this->brokenHandlers($view);
        $record['component_count'] = isset($view->field) ? count($view->field) : 0;

        $view->execute($display_id);
        $record['executed'] = TRUE;
        $record['row_count'] = is_array($view->result) ? count($view->result) : 0;
        $record['total_rows'] = $this->totalRows($view);
        $record['sample_ids'] = $this->sampleIds($view, $rows_sample);

        if ($display_id === 'default' && isset($view->build_info['query'])) {
          $query = $view->build_info['query'];
          if ($query instanceof \Drupal\Core\Database\Query\SelectInterface) {
            $record['query'] = $this->clip((string) $query, 4000);
          }
        }

        $build = $view->render($display_id);
        $html = is_array($build) ? $this->renderIsolated($build) : (string) $build;
        $record['rendered_length'] = strlen($html);
        $record['rendered_broken_text'] = substr_count($html, 'Broken/missing handler');
        $record['rendered_excerpt'] = $this->excerpt($html);
      }
    }
    catch (\Throwable $e) {
      $record['exception'] = $this->formatException($e);
    }
    finally {
      $request_stack->pop();
      if ($view) {
        try {
          $view->destroy();
        }
        catch (\Throwable $e) {
          // Nothing useful to do; the report already has what it needs.
        }
      }
      $unit = $this->endUnit();
      $record['warnings'] = $unit['warnings'];
      $record['deprecations'] = $unit['deprecations'];
    }
    return $record;
  }

  /**
   * Lists the broken handlers of an initialised view.
   *
   * @param object $view
   *   The executable view, after initHandlers().
   *
   * @return string[]
   *   Entries shaped "<type>:<id>".
   */
  private function brokenHandlers($view) {
    $broken = [];
    foreach (self::HANDLER_TYPES as $type) {
      if (!isset($view->{$type}) || !is_array($view->{$type})) {
        continue;
      }
      foreach ($view->{$type} as $id => $handler) {
        $is_broken = FALSE;
        try {
          if (is_object($handler) && method_exists($handler, 'broken')) {
            $is_broken = (bool) $handler->broken();
          }
        }
        catch (\Throwable $e) {
          $is_broken = TRUE;
        }
        if (!$is_broken && is_object($handler)) {
          $short = substr(strrchr('\\' . get_class($handler), '\\'), 1);
          $is_broken = $short === 'Broken';
        }
        if ($is_broken) {
          $broken[] = $type . ':' . $id;
        }
      }
    }
    sort($broken);
    return $broken;
  }

  /**
   * Reads the total row count of an executed view.
   *
   * @param object $view
   *   The executable view.
   *
   * @return int|null
   *   The total, or NULL when the pager does not provide one.
   */
  private function totalRows($view) {
    if (!empty($view->total_rows)) {
      return (int) $view->total_rows;
    }
    try {
      if (isset($view->pager) && is_object($view->pager) && method_exists($view->pager, 'getTotalItems')) {
        $total = $view->pager->getTotalItems();
        if ($total !== NULL && $total !== '') {
          return (int) $total;
        }
      }
    }
    catch (\Throwable $e) {
      return NULL;
    }
    return NULL;
  }

  /**
   * Records the identifiers of the first result rows.
   *
   * @param object $view
   *   The executed view.
   * @param int $limit
   *   How many to record; 0 disables sampling.
   *
   * @return array
   *   Row identifiers.
   */
  private function sampleIds($view, $limit) {
    if ($limit <= 0 || !is_array($view->result)) {
      return [];
    }
    $ids = [];
    foreach (array_slice($view->result, 0, $limit) as $row) {
      try {
        if (isset($row->_entity) && is_object($row->_entity) && method_exists($row->_entity, 'id')) {
          $ids[] = (string) $row->_entity->id();
          continue;
        }
        $vars = get_object_vars($row);
        unset($vars['index'], $vars['_relationship_entities'], $vars['_entity']);
        $ids[] = $vars ? (string) reset($vars) : '';
      }
      catch (\Throwable $e) {
        $ids[] = '?';
      }
    }
    return $ids;
  }

  /**
   * Splits an entity display config name into its three parts.
   *
   * @param string $name
   *   The config object name.
   * @param string $prefix
   *   The config prefix, with the trailing dot.
   *
   * @return array|null
   *   [target_type, bundle, mode], or NULL when the name does not parse.
   */
  private function parseDisplayName($name, $prefix) {
    $rest = substr($name, strlen($prefix));
    $parts = explode('.', $rest);
    if (count($parts) !== 3) {
      return NULL;
    }
    return $parts;
  }

  /**
   * Builds an unsaved stub entity for a bundle.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $type
   *   The entity type.
   * @param string $bundle
   *   The bundle id.
   *
   * @return \Drupal\Core\Entity\EntityInterface
   *   The stub. Never saved.
   */
  private function stubEntity($type, $bundle) {
    $storage = \Drupal::entityTypeManager()->getStorage($type->id());
    $values = [];
    if ($type->hasKey('bundle') && $bundle !== $type->id()) {
      $values[$type->getKey('bundle')] = $bundle;
    }
    return $storage->create($values);
  }

  /**
   * Builds and renders every civicrm_* entity form display.
   */
  private function collectFormDisplays() {
    $prefix = 'core.entity_form_display.civicrm_';
    $etm = \Drupal::entityTypeManager();
    $form_builder = \Drupal::service('entity.form_builder');
    $out = [];
    foreach ($this->listConfig($prefix) as $name) {
      $key = substr($name, strlen('core.entity_form_display.'));
      $parts = $this->parseDisplayName($name, 'core.entity_form_display.');
      if (!$parts) {
        $out[$key] = ['_error' => 'unparsable config name'];
        continue;
      }
      list($target, $bundle, $mode) = $parts;
      $record = [
        'target_type' => $target,
        'bundle' => $bundle,
        'mode' => $mode,
        'component_count' => NULL,
        'ok' => FALSE,
        'exception' => NULL,
        'warnings' => [],
        'deprecations' => 0,
        'rendered_length' => NULL,
        'skipped' => NULL,
      ];
      $this->beginUnit();
      try {
        $display = $etm->getStorage('entity_form_display')->load($target . '.' . $bundle . '.' . $mode);
        $record['component_count'] = $display ? count($display->getComponents()) : NULL;
        if (!$etm->hasDefinition($target)) {
          $record['skipped'] = 'entity type not defined';
        }
        else {
          $type = $etm->getDefinition($target);
          if (!$type->hasHandlerClass('form', 'default') && !$type->hasHandlerClass('form', $mode)) {
            // 4.0.8 leaves unexposed types without a form handler at all.
            $record['skipped'] = 'no form handler';
          }
          else {
            $entity = $this->stubEntity($type, $bundle);
            $form = $form_builder->getForm($entity, $mode);
            $html = $this->renderIsolated($form);
            $record['rendered_length'] = strlen($html);
            $record['ok'] = TRUE;
          }
        }
      }
      catch (\Throwable $e) {
        $record['exception'] = $this->formatException($e);
      }
      finally {
        $unit = $this->endUnit();
        $record['warnings'] = $unit['warnings'];
        $record['deprecations'] = $unit['deprecations'];
      }
      $out[$key] = $record;
      $this->progress(sprintf(
        '[form_displays] %s: %s warn=%d dep=%d',
        $key,
        $record['skipped'] !== NULL ? 'SKIPPED (' . $record['skipped'] . ')' : ($record['ok'] ? 'ok len=' . $record['rendered_length'] : 'FAIL ' . $record['exception']),
        count($record['warnings']),
        $record['deprecations']
      ));
    }
    $this->report['form_displays'] = $out;
  }

  /**
   * Finds the raw CiviCRM option value behind a Drupal bundle machine name.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $type
   *   The entity type.
   * @param string $bundle
   *   The bundle machine name.
   *
   * @return string|int|null
   *   The raw option value, or NULL when it cannot be resolved.
   */
  private function rawBundleValue($type, $bundle) {
    $property = $type->get('civicrm_bundle_property');
    $civicrm_entity = $type->get('civicrm_entity');
    if (!$property || !$civicrm_entity || !\Drupal::hasService('civicrm_entity.api')) {
      return NULL;
    }
    if (!class_exists('Drupal\civicrm_entity\SupportedEntities') || !\Drupal::hasService('transliteration')) {
      return NULL;
    }
    $options = \Drupal::service('civicrm_entity.api')->getOptions($civicrm_entity, $property);
    if (!is_array($options)) {
      return NULL;
    }
    $transliteration = \Drupal::service('transliteration');
    foreach ($options as $value => $label) {
      $machine = \Drupal\civicrm_entity\SupportedEntities::optionToMachineName($label, $transliteration);
      if ($machine === $bundle) {
        return $value;
      }
    }
    return NULL;
  }

  /**
   * Renders every civicrm_* entity view display against a real entity.
   */
  private function collectViewDisplays() {
    $prefix = 'core.entity_view_display.civicrm_';
    $etm = \Drupal::entityTypeManager();
    $out = [];
    foreach ($this->listConfig($prefix) as $name) {
      $key = substr($name, strlen('core.entity_view_display.'));
      $parts = $this->parseDisplayName($name, 'core.entity_view_display.');
      if (!$parts) {
        $out[$key] = ['_error' => 'unparsable config name'];
        continue;
      }
      list($target, $bundle, $mode) = $parts;
      $record = [
        'target_type' => $target,
        'bundle' => $bundle,
        'mode' => $mode,
        'component_count' => NULL,
        'ok' => FALSE,
        'exception' => NULL,
        'warnings' => [],
        'deprecations' => 0,
        'rendered_length' => NULL,
        'sample_id' => NULL,
        'skipped' => NULL,
      ];
      $this->beginUnit();
      try {
        $display = $etm->getStorage('entity_view_display')->load($target . '.' . $bundle . '.' . $mode);
        $record['component_count'] = $display ? count($display->getComponents()) : NULL;
        if (!$etm->hasDefinition($target)) {
          $record['skipped'] = 'entity type not defined';
        }
        else {
          $type = $etm->getDefinition($target);
          if (!$type->hasViewBuilderClass()) {
            $record['skipped'] = 'no view builder';
          }
          else {
            $query = $etm->getStorage($target)->getQuery()->accessCheck(FALSE)->range(0, 1);
            if ($type->hasKey('bundle') && $bundle !== $target) {
              $property = $type->get('civicrm_bundle_property');
              $raw = $this->rawBundleValue($type, $bundle);
              if ($property && $raw !== NULL) {
                $query->condition($property, $raw);
              }
              elseif ($property) {
                $record['skipped'] = 'bundle value not resolvable';
              }
            }
            if ($record['skipped'] === NULL) {
              $ids = $query->execute();
              if (!$ids) {
                $record['skipped'] = 'no rows';
              }
              else {
                $id = reset($ids);
                $record['sample_id'] = (string) $id;
                $entity = $etm->getStorage($target)->load($id);
                if (!$entity) {
                  $record['skipped'] = 'sample entity failed to load';
                }
                else {
                  $build = $etm->getViewBuilder($target)->view($entity, $mode);
                  $html = $this->renderIsolated($build);
                  $record['rendered_length'] = strlen($html);
                  $record['ok'] = TRUE;
                }
              }
            }
          }
        }
      }
      catch (\Throwable $e) {
        $record['exception'] = $this->formatException($e);
      }
      finally {
        $unit = $this->endUnit();
        $record['warnings'] = $unit['warnings'];
        $record['deprecations'] = $unit['deprecations'];
      }
      $out[$key] = $record;
      $this->progress(sprintf(
        '[view_displays] %s: %s warn=%d dep=%d',
        $key,
        $record['skipped'] !== NULL ? 'SKIPPED (' . $record['skipped'] . ')' : ($record['ok'] ? 'ok len=' . $record['rendered_length'] : 'FAIL ' . $record['exception']),
        count($record['warnings']),
        $record['deprecations']
      ));
    }
    $this->report['view_displays'] = $out;
  }

  /**
   * Checks every configured field on a civicrm_* entity type.
   */
  private function collectFields() {
    $prefix = 'field.field.civicrm_';
    $etm = \Drupal::entityTypeManager();
    $efm = \Drupal::service('entity_field.manager');
    $schema = Database::getConnection()->schema();
    $out = [];
    foreach ($this->listConfig($prefix) as $name) {
      $key = substr($name, strlen('field.field.'));
      $parts = $this->parseDisplayName($name, 'field.field.');
      if (!$parts) {
        $out[$key] = ['_error' => 'unparsable config name'];
        continue;
      }
      list($target, $bundle, $field_name) = $parts;
      $record = [
        'target_type' => $target,
        'bundle' => $bundle,
        'field_name' => $field_name,
        'definition_visible' => NULL,
        'dedicated_table' => $target . '__' . $field_name,
        'dedicated_table_exists' => NULL,
        'storage_type' => NULL,
        'exception' => NULL,
      ];
      $this->beginUnit();
      try {
        $field = $etm->getStorage('field_config')->load($target . '.' . $bundle . '.' . $field_name);
        $record['storage_type'] = $field ? $field->getType() : \Drupal::config('field.storage.' . $target . '.' . $field_name)->get('type');
        $definitions = $efm->getFieldDefinitions($target, $bundle);
        $record['definition_visible'] = isset($definitions[$field_name]);
        $record['dedicated_table_exists'] = $schema->tableExists($record['dedicated_table']);
      }
      catch (\Throwable $e) {
        $record['exception'] = $this->formatException($e);
      }
      finally {
        $unit = $this->endUnit();
        $record['warnings'] = $unit['warnings'];
        $record['deprecations'] = $unit['deprecations'];
      }
      $out[$key] = $record;
      $this->progress(sprintf(
        '[fields] %s: visible=%s table=%s type=%s',
        $key,
        var_export($record['definition_visible'], TRUE),
        var_export($record['dedicated_table_exists'], TRUE),
        $record['storage_type'] === NULL ? 'n/a' : $record['storage_type']
      ));
    }
    $this->report['fields'] = $out;
  }

  /**
   * Checks that every base field override still points at a real base field.
   */
  private function collectBaseFieldOverrides() {
    $prefix = 'core.base_field_override.civicrm_';
    $etm = \Drupal::entityTypeManager();
    $out = [];
    foreach ($this->listConfig($prefix) as $name) {
      $key = substr($name, strlen('core.base_field_override.'));
      $parts = $this->parseDisplayName($name, 'core.base_field_override.');
      if (!$parts) {
        $out[$key] = ['_error' => 'unparsable config name'];
        continue;
      }
      list($target, $bundle, $field_name) = $parts;
      $record = [
        'target_type' => $target,
        'bundle' => $bundle,
        'field_name' => $field_name,
        'base_field_exists' => NULL,
        'label' => NULL,
        'exception' => NULL,
      ];
      $this->beginUnit();
      try {
        $base = $this->baseFields($target);
        $record['base_field_exists'] = !isset($base['_error']) && isset($base[$field_name]);
        $override = $etm->getStorage('base_field_override')->load($target . '.' . $bundle . '.' . $field_name);
        $record['label'] = $override ? $this->toPlainText($override->getLabel(), 200) : \Drupal::config($name)->get('label');
      }
      catch (\Throwable $e) {
        $record['exception'] = $this->formatException($e);
      }
      finally {
        $unit = $this->endUnit();
        $record['warnings'] = $unit['warnings'];
        $record['deprecations'] = $unit['deprecations'];
      }
      $out[$key] = $record;
      $this->progress(sprintf(
        '[base_field_overrides] %s: base_field_exists=%s label=%s',
        $key,
        var_export($record['base_field_exists'], TRUE),
        $record['label'] === NULL ? 'n/a' : $record['label']
      ));
    }
    $this->report['base_field_overrides'] = $out;
  }

  /**
   * Resolves a plugin id against a plugin manager service.
   *
   * @param string|array $service_ids
   *   Candidate service ids, tried in order.
   * @param string $plugin_id
   *   The plugin id.
   *
   * @return array
   *   ['exists' => bool, 'provider' => string|null, 'manager' => string|null].
   */
  private function probePlugin($service_ids, $plugin_id) {
    foreach ((array) $service_ids as $service_id) {
      if (!\Drupal::hasService($service_id)) {
        continue;
      }
      try {
        $manager = \Drupal::service($service_id);
        if (!method_exists($manager, 'hasDefinition')) {
          continue;
        }
        if (!$manager->hasDefinition($plugin_id)) {
          // Keep looking; another manager may own it.
          $miss = ['exists' => FALSE, 'provider' => NULL, 'manager' => $service_id];
          continue;
        }
        $definition = $manager->getDefinition($plugin_id);
        $provider = NULL;
        if (is_array($definition)) {
          $provider = isset($definition['provider']) ? $definition['provider'] : NULL;
        }
        elseif (is_object($definition) && method_exists($definition, 'getProvider')) {
          $provider = $definition->getProvider();
        }
        return ['exists' => TRUE, 'provider' => $provider, 'manager' => $service_id];
      }
      catch (\Throwable $e) {
        return ['exists' => FALSE, 'provider' => NULL, 'manager' => $service_id, 'error' => $this->formatException($e)];
      }
    }
    return isset($miss) ? $miss : ['exists' => FALSE, 'provider' => NULL, 'manager' => NULL];
  }

  /**
   * Recursively harvests condition and action plugin ids from a raw expression.
   *
   * @param mixed $node
   *   A node of the raw rules expression config.
   * @param array $found
   *   Accumulator, passed by reference.
   */
  private function harvestRulesPlugins($node, array &$found) {
    if (!is_array($node)) {
      return;
    }
    if (isset($node['condition_id']) && is_string($node['condition_id'])) {
      $found['conditions'][$node['condition_id']] = TRUE;
    }
    if (isset($node['action_id']) && is_string($node['action_id'])) {
      $found['actions'][$node['action_id']] = TRUE;
    }
    foreach ($node as $child) {
      $this->harvestRulesPlugins($child, $found);
    }
  }

  /**
   * Checks the Rules integration and every ce_* reaction rule.
   */
  private function collectRules() {
    $enabled = \Drupal::moduleHandler()->moduleExists('rules');
    $out = [
      'enabled' => $enabled,
      'typed_data_enabled' => \Drupal::moduleHandler()->moduleExists('typed_data'),
      'typed_data_filters' => [],
      'reactions' => [],
    ];
    foreach (self::TYPED_DATA_FILTERS as $filter_id) {
      $out['typed_data_filters'][$filter_id] = $this->probePlugin('plugin.manager.typed_data_filter', $filter_id);
    }
    if (!$enabled) {
      $this->report['rules'] = $out;
      $this->progress('[rules] module not enabled');
      return;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('rules_reaction_rule');
    foreach ($this->listConfig('rules.reaction.ce_') as $name) {
      $id = substr($name, strlen('rules.reaction.'));
      $record = [
        'loads' => FALSE,
        'status' => NULL,
        'events' => [],
        'expression_ok' => FALSE,
        'exception' => NULL,
        'conditions' => [],
        'actions' => [],
        'warnings' => [],
        'deprecations' => 0,
      ];
      $this->beginUnit();
      try {
        $raw = \Drupal::config($name)->getRawData();
        $found = ['conditions' => [], 'actions' => []];
        $this->harvestRulesPlugins(isset($raw['expression']) ? $raw['expression'] : [], $found);
        foreach (array_keys($found['conditions']) as $plugin_id) {
          $record['conditions'][$plugin_id] = $this->probePlugin(['plugin.manager.rules_condition', 'plugin.manager.condition'], $plugin_id);
        }
        foreach (array_keys($found['actions']) as $plugin_id) {
          $record['actions'][$plugin_id] = $this->probePlugin(['plugin.manager.rules_action', 'plugin.manager.action'], $plugin_id);
        }
        $entity = $storage->load($id);
        $record['loads'] = (bool) $entity;
        if ($entity) {
          $record['status'] = (bool) $entity->status();
          if (method_exists($entity, 'getEventNames')) {
            $record['events'] = array_values($entity->getEventNames());
          }
          if (method_exists($entity, 'getExpression')) {
            $entity->getExpression();
            $record['expression_ok'] = TRUE;
          }
        }
      }
      catch (\Throwable $e) {
        $record['exception'] = $this->formatException($e);
      }
      finally {
        $unit = $this->endUnit();
        $record['warnings'] = $unit['warnings'];
        $record['deprecations'] = $unit['deprecations'];
      }
      $out['reactions'][$id] = $record;
      $this->progress(sprintf(
        '[rules] %s: loads=%s expression_ok=%s conditions=%d actions=%d%s',
        $id,
        var_export($record['loads'], TRUE),
        var_export($record['expression_ok'], TRUE),
        count($record['conditions']),
        count($record['actions']),
        $record['exception'] === NULL ? '' : ' EXCEPTION ' . $record['exception']
      ));
    }
    $this->report['rules'] = $out;
  }

  /**
   * Checks every ce_* Search API index without indexing anything.
   */
  private function collectSearchApi() {
    $enabled = \Drupal::moduleHandler()->moduleExists('search_api');
    $out = ['enabled' => $enabled, 'indexes' => []];
    if (!$enabled) {
      $this->report['search_api'] = $out;
      $this->progress('[search_api] module not enabled');
      return;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('search_api_index');
    foreach ($this->listConfig('search_api.index.ce_') as $name) {
      $id = substr($name, strlen('search_api.index.'));
      $record = [
        'loads' => FALSE,
        'status' => NULL,
        'server' => NULL,
        'server_ok' => FALSE,
        'datasources' => [],
        'fields_ok' => NULL,
        'unresolved_fields' => [],
        'field_count' => NULL,
        'total_items' => NULL,
        'indexed_items' => NULL,
        'exception' => NULL,
        'warnings' => [],
        'deprecations' => 0,
      ];
      $this->beginUnit();
      try {
        $index = $storage->load($id);
        $record['loads'] = (bool) $index;
        if ($index) {
          $record['status'] = (bool) $index->status();
          $record['server'] = method_exists($index, 'getServerId') ? $index->getServerId() : NULL;
          try {
            $server = method_exists($index, 'getServerInstance') ? $index->getServerInstance() : NULL;
            $record['server_ok'] = $server !== NULL && (!method_exists($server, 'hasValidBackend') || $server->hasValidBackend());
          }
          catch (\Throwable $e) {
            $record['server_ok'] = FALSE;
            $record['server_error'] = $this->formatException($e);
          }

          foreach ($index->getDatasources() as $datasource_id => $datasource) {
            $entry = [
              'class' => get_class($datasource),
              'item_ids_ok' => FALSE,
              'item_ids_count' => NULL,
              'exception' => NULL,
            ];
            try {
              // Reads the first page of trackable ids. Never indexes.
              $ids = $datasource->getItemIds(0);
              $entry['item_ids_ok'] = TRUE;
              $entry['item_ids_count'] = $ids === NULL ? 0 : count($ids);
            }
            catch (\Throwable $e) {
              $entry['exception'] = $this->formatException($e);
            }
            $record['datasources'][$datasource_id] = $entry;
          }

          $unresolved = [];
          $fields = $index->getFields();
          $record['field_count'] = count($fields);
          foreach ($fields as $field_id => $field) {
            try {
              $field->getDataDefinition();
            }
            catch (\Throwable $e) {
              $unresolved[] = $field_id . ' (' . (method_exists($field, 'getPropertyPath') ? $field->getPropertyPath() : '?') . '): ' . $this->formatException($e);
            }
          }
          sort($unresolved);
          $record['unresolved_fields'] = $unresolved;
          $record['fields_ok'] = $unresolved === [];

          try {
            $tracker = method_exists($index, 'getTrackerInstanceIfAvailable') ? $index->getTrackerInstanceIfAvailable() : $index->getTrackerInstance();
            if ($tracker) {
              $record['total_items'] = (int) $tracker->getTotalItemsCount();
              $record['indexed_items'] = (int) $tracker->getIndexedItemsCount();
            }
          }
          catch (\Throwable $e) {
            $record['tracker_error'] = $this->formatException($e);
          }
        }
      }
      catch (\Throwable $e) {
        $record['exception'] = $this->formatException($e);
      }
      finally {
        $unit = $this->endUnit();
        $record['warnings'] = $unit['warnings'];
        $record['deprecations'] = $unit['deprecations'];
      }
      $out['indexes'][$id] = $record;
      $this->progress(sprintf(
        '[search_api] %s: status=%s server_ok=%s datasources=%d fields_ok=%s unresolved=%d',
        $id,
        var_export($record['status'], TRUE),
        var_export($record['server_ok'], TRUE),
        count($record['datasources']),
        var_export($record['fields_ok'], TRUE),
        count($record['unresolved_fields'])
      ));
    }
    $this->report['search_api'] = $out;
  }

  /**
   * Checks the Views Bulk Operations actions the module ships.
   */
  private function collectVbo() {
    $out = [
      'enabled' => \Drupal::moduleHandler()->moduleExists('views_bulk_operations'),
      'actions' => [],
    ];
    foreach (self::VBO_ACTIONS as $action_id) {
      $out['actions'][$action_id] = $this->probePlugin('plugin.manager.action', $action_id);
    }
    $this->report['vbo'] = $out;
    $this->progress(sprintf('[vbo] enabled=%s actions=%d', var_export($out['enabled'], TRUE), count($out['actions'])));
  }

  /**
   * Collects the civicrm_entity* status report entries.
   *
   * Only civicrm_entity's own requirement hooks are invoked. Calling
   * system.manager's listRequirements() would run update.module's runtime
   * requirements, which queue release-fetch tasks -- a write. Pass
   * --full-requirements when the whole status report is wanted anyway.
   */
  private function collectRequirements() {
    $out = ['method' => NULL, 'entries' => []];
    $this->beginUnit();
    $requirements = [];
    try {
      if ($this->option('full-requirements')) {
        $out['method'] = 'system.manager::listRequirements';
        $requirements = \Drupal::service('system.manager')->listRequirements();
      }
      else {
        $out['method'] = 'civicrm_entity hooks only';
        $handler = \Drupal::moduleHandler();
        foreach (array_keys($handler->getModuleList()) as $module) {
          if (strpos($module, 'civicrm_entity') !== 0) {
            continue;
          }
          $handler->loadInclude($module, 'install');
          $legacy = $module . '_requirements';
          if (function_exists($legacy)) {
            $result = $legacy('runtime');
            if (is_array($result)) {
              $requirements = array_merge($requirements, $result);
            }
          }
          foreach (['requirements', 'runtime_requirements'] as $hook) {
            try {
              if ($hook === 'requirements' && function_exists($legacy)) {
                // Already called directly; invoking again would duplicate.
                continue;
              }
              $result = $handler->invoke($module, $hook, $hook === 'requirements' ? ['runtime'] : []);
              if (is_array($result)) {
                $requirements = array_merge($requirements, $result);
              }
            }
            catch (\Throwable $e) {
              $out['invoke_errors'][$module . ':' . $hook] = $this->formatException($e);
            }
          }
        }
      }
    }
    catch (\Throwable $e) {
      $out['error'] = $this->formatException($e);
    }
    $unit = $this->endUnit();
    $out['warnings'] = $unit['warnings'];
    $out['deprecations'] = $unit['deprecations'];

    foreach ($requirements as $key => $requirement) {
      if (strpos((string) $key, 'civicrm_entity') !== 0) {
        continue;
      }
      $out['entries'][$key] = [
        'title' => $this->toPlainText(isset($requirement['title']) ? $requirement['title'] : NULL, 200),
        'value' => $this->toPlainText(isset($requirement['value']) ? $requirement['value'] : NULL, 400),
        'description' => $this->toPlainText(isset($requirement['description']) ? $requirement['description'] : NULL, 1200),
        'severity' => isset($requirement['severity']) ? (int) $requirement['severity'] : NULL,
      ];
    }
    ksort($out['entries']);
    $this->report['requirements'] = $out;
    $this->progress(sprintf('[requirements] %s: %d civicrm_entity entries', $out['method'], count($out['entries'])));
  }

  /**
   * Reads recent watchdog rows.
   */
  private function collectWatchdog() {
    $out = [
      'enabled' => \Drupal::moduleHandler()->moduleExists('dblog'),
      'since_wid' => (int) $this->option('since-wid', 0),
      'count_since' => NULL,
      'messages_since' => [],
      'during_run' => [],
    ];
    if (!$out['enabled']) {
      $this->report['watchdog'] = $out;
      $this->progress('[watchdog] dblog not enabled');
      return;
    }
    $connection = Database::getConnection();
    $since = $out['since_wid'];
    $out['count_since'] = (int) $connection->query(
      'SELECT COUNT(*) FROM {watchdog} WHERE severity <= :severity AND wid > :wid',
      [':severity' => 4, ':wid' => $since]
    )->fetchField();

    $rows = $connection->queryRange(
      'SELECT wid, type, severity, message, variables, timestamp FROM {watchdog} WHERE severity <= :severity AND wid > :wid ORDER BY wid DESC',
      0,
      30,
      [':severity' => 4, ':wid' => $since]
    )->fetchAll();
    foreach (array_reverse($rows) as $row) {
      $out['messages_since'][] = $this->formatWatchdogRow($row);
    }

    $during = $connection->queryRange(
      'SELECT wid, type, severity, message, variables, timestamp FROM {watchdog} WHERE severity <= :severity AND timestamp >= :ts ORDER BY wid DESC',
      0,
      30,
      [':severity' => 4, ':ts' => $this->startedAt]
    )->fetchAll();
    foreach (array_reverse($during) as $row) {
      $out['during_run'][] = $this->formatWatchdogRow($row);
    }
    $this->report['watchdog'] = $out;
    $this->progress(sprintf(
      '[watchdog] count_since(wid>%d)=%d messages=%d during_run=%d',
      $since,
      $out['count_since'],
      count($out['messages_since']),
      count($out['during_run'])
    ));
  }

  /**
   * Turns one watchdog row into a comparable record.
   *
   * @param object $row
   *   The database row.
   *
   * @return array
   *   The record.
   */
  private function formatWatchdogRow($row) {
    $message = (string) $row->message;
    try {
      $variables = @unserialize((string) $row->variables, ['allowed_classes' => FALSE]);
      if (is_array($variables)) {
        $replace = [];
        foreach ($variables as $placeholder => $value) {
          if (is_scalar($value) || $value === NULL) {
            $replace[$placeholder] = (string) $value;
          }
        }
        $message = strtr($message, $replace);
      }
    }
    catch (\Throwable $e) {
      // Leave the raw message in place.
    }
    return [
      'wid' => (int) $row->wid,
      'type' => (string) $row->type,
      'severity' => (int) $row->severity,
      'message' => $this->clip(trim(preg_replace('/\s+/', ' ', strip_tags($message))), 500),
    ];
  }

  /**
   * Writes the report, once.
   *
   * @param array|null $fatal
   *   A fatal error description from the shutdown handler.
   */
  public function write(?array $fatal = NULL) {
    if ($this->written && $fatal === NULL) {
      return;
    }
    if ($fatal !== NULL) {
      $this->report['meta']['fatal_error'] = [
        'type' => isset($fatal['type']) ? $fatal['type'] : NULL,
        'message' => $this->clip(isset($fatal['message']) ? $fatal['message'] : '', 1000),
        'at' => $this->relativePath(isset($fatal['file']) ? $fatal['file'] : '') . ':' . (isset($fatal['line']) ? $fatal['line'] : 0),
      ];
    }
    $finished = time();
    $this->report['meta']['finished'] = gmdate('c', $finished);
    $this->report['meta']['duration_s'] = round(microtime(TRUE) - $this->startedMicro, 2);

    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
      $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($this->report, $flags);
    if ($json === FALSE) {
      $json = json_encode([
        'meta' => $this->report['meta'],
        '_encode_error' => json_last_error_msg(),
      ], $flags);
    }
    $directory = dirname($this->outFile);
    if ($directory !== '' && !is_dir($directory)) {
      @mkdir($directory, 0777, TRUE);
    }
    file_put_contents($this->outFile, $json . PHP_EOL);
    $this->written = TRUE;
    $this->progress(sprintf('[done] %s -> %s (%d bytes, %.2fs)', $this->name, $this->outFile, strlen($json), $this->report['meta']['duration_s']));
  }

  /**
   * Writes whatever was collected when the process dies unexpectedly.
   */
  public function shutdown() {
    if ($this->written) {
      return;
    }
    $error = error_get_last();
    if ($error !== NULL && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], TRUE)) {
      $this->write($error);
      return;
    }
    $this->write();
  }

}

$civicrm_entity_checkpoint_args = isset($extra) && is_array($extra) ? $extra : [];
$civicrm_entity_checkpoint = new CivicrmEntityUpgradeCheckpoint($civicrm_entity_checkpoint_args);
register_shutdown_function([$civicrm_entity_checkpoint, 'shutdown']);
$civicrm_entity_checkpoint->run();
