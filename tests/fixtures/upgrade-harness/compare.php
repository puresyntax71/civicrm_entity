<?php

/**
 * @file
 * Compares two checkpoint JSON files written by checkpoint.php.
 *
 * Usage (plain PHP, no Drupal bootstrap):
 *   php compare.php <a.json> <b.json> [--allow=<allow.json>] [--no-fail]
 *     [--format=text|json]
 *
 * Every difference is classified:
 *   regression  something that worked in A and does not in B: a new exception,
 *               a new broken handler, rows > 0 becoming 0, a display or field
 *               that stopped rendering or resolving, a plugin or probe that
 *               disappeared, a datasource that stopped answering;
 *   change      a difference worth reading but not a failure on its own: row
 *               counts, providers, component counts, settings, state, entity
 *               definition status, requirement entries;
 *   info        version lines and watchdog counts.
 *
 * An allowlist turns a documented regression into `expected`. Its shape mirrors
 * the report:
 *   {
 *     "views": {"ce_address": {"default": ["broken_handlers"], "*": ["rows"]}},
 *     "form_displays": ["civicrm_activity.meeting.default"],
 *     "view_displays": ["..."],
 *     "fields": ["civicrm_activity.meeting.field_ce_meeting_note"],
 *     "base_field_overrides": [
 *       "civicrm_contribution.civicrm_contribution.contribution_source"
 *     ],
 *     "views_data": {"civicrm_activity": ["assignee_id", "target_id"]},
 *     "rules": {
 *       "reactions": ["ce_contact_linked_user"],
 *       "plugins": ["civicrm_entity_user_create"]
 *     },
 *     "search_api": {"ce_civicrm": ["fields_ok", "item_ids_ok", "server_ok"]},
 *     "vbo": ["civicrm_contact_add_to_group"],
 *     "entity_definitions": ["civicrm_pledge"]
 *   }
 * A view display entry may list "broken_handlers", "exception", "rows",
 * "rendered_broken_text" or "*"; "*" as the display id applies to every
 * display.
 *
 * Exit code 1 when any regression is not allowlisted, unless --no-fail. The
 * last line is always `regressions=N expected=M changes=K info=I`.
 */

declare(strict_types=1);

// A standalone CLI script: the class is not autoloaded, so it need not be
// named after the file.
// phpcs:disable Drupal.Classes.ClassFileName.NoMatch, Squiz.Classes.ClassFileName.NoMatch

/**
 * Classifies the differences between two checkpoint reports.
 */
final class CheckpointCompare {

  /**
   * The earlier checkpoint report, A.
   */
  private array $a;

  /**
   * The later checkpoint report, B.
   */
  private array $b;

  /**
   * The allowlist, shaped like the report.
   */
  private array $allow;

  /**
   * The classified differences found so far.
   */
  private array $rows = [];

  /**
   * Constructs the comparison.
   *
   * @param array $a
   *   The earlier checkpoint report.
   * @param array $b
   *   The later checkpoint report.
   * @param array $allow
   *   The allowlist, shaped like the report.
   */
  public function __construct(array $a, array $b, array $allow) {
    $this->a = $a;
    $this->b = $b;
    $this->allow = $allow;
  }

  /**
   * Compares every section and returns the classified rows.
   */
  public function run(): array {
    $this->meta();
    $this->views();
    $this->displays('form_displays');
    $this->displays('view_displays');
    $this->fields();
    $this->baseFieldOverrides();
    $this->viewsData();
    $this->rules();
    $this->searchApi();
    $this->vbo();
    $this->entityDefinitions();
    $this->keyed('settings', 'settings');
    $this->keyed('state', 'state');
    $this->requirements();
    $this->watchdog();
    return $this->rows;
  }

  /**
   * Records one difference; an allowlisted regression becomes expected.
   */
  private function add(string $severity, string $section, string $subject, string $detail, bool $allowed = FALSE): void {
    if ($severity === 'regression' && $allowed) {
      $severity = 'expected';
    }
    $this->rows[] = ['severity' => $severity, 'section' => $section, 'subject' => $subject, 'detail' => $detail];
  }

  /**
   * Whether the allowlist covers the given report path.
   */
  private function allowed(string ...$path): bool {
    $node = $this->allow;
    foreach ($path as $i => $segment) {
      if (!is_array($node)) {
        return FALSE;
      }
      $last = $i === count($path) - 1;
      // A list at this level: membership is the whole test.
      if (array_is_list($node)) {
        return in_array($segment, $node, TRUE) || in_array('*', $node, TRUE);
      }
      if (isset($node[$segment])) {
        $node = $node[$segment];
      }
      elseif (isset($node['*'])) {
        $node = $node['*'];
      }
      else {
        return FALSE;
      }
      if ($last) {
        return is_array($node) ? (in_array('*', $node, TRUE) || $node === []) : (bool) $node;
      }
    }
    return FALSE;
  }

  /**
   * Formats a value for a one-line report, clipped to 160 characters.
   */
  private static function fmt(mixed $v): string {
    if ($v === NULL) {
      return 'null';
    }
    if (is_bool($v)) {
      return $v ? 'true' : 'false';
    }
    if (is_scalar($v)) {
      $s = (string) $v;
      return strlen($s) > 160 ? substr($s, 0, 157) . '...' : $s;
    }
    $s = json_encode($v, JSON_UNESCAPED_SLASHES);
    return strlen($s) > 160 ? substr($s, 0, 157) . '...' : $s;
  }

  // --- sections -------------------------------------------------------------

  /**
   * Compares the version and environment lines.
   */
  private function meta(): void {
    $a = $this->a['meta'] ?? [];
    $b = $this->b['meta'] ?? [];
    foreach ([
      'drupal_version',
      'php_version',
      'civicrm_version',
      'civicrm_entity_version',
      'line',
      'api_backend',
      'modules',
      'civicrm_components',
    ] as $key) {
      if (($a[$key] ?? NULL) !== ($b[$key] ?? NULL)) {
        $this->add('info', 'meta', $key, self::fmt($a[$key] ?? NULL) . ' -> ' . self::fmt($b[$key] ?? NULL));
      }
    }
    $this->add('info', 'meta', 'checkpoints', self::fmt($a['checkpoint'] ?? '?') . ' -> ' . self::fmt($b['checkpoint'] ?? '?'));
  }

  /**
   * Compares each view display: rows, exceptions and broken handlers.
   */
  private function views(): void {
    $av = $this->a['views'] ?? [];
    $bv = $this->b['views'] ?? [];
    foreach (array_diff(array_keys($av), array_keys($bv)) as $view) {
      $this->add('change', 'views', $view, 'view removed');
    }
    foreach (array_diff(array_keys($bv), array_keys($av)) as $view) {
      $this->add('change', 'views', $view, 'view added');
    }
    foreach (array_intersect(array_keys($av), array_keys($bv)) as $view) {
      $ad = $av[$view]['displays'] ?? [];
      $bd = $bv[$view]['displays'] ?? [];
      foreach ($bd as $display => $r) {
        $subject = "$view.$display";
        $p = $ad[$display] ?? NULL;
        if ($p === NULL) {
          $this->add('change', 'views', $subject, 'display added');
          continue;
        }
        // Exceptions.
        if (!empty($r['exception']) && empty($p['exception'])) {
          $this->add('regression', 'views', $subject, 'new exception: ' . self::fmt($r['exception']), $this->allowed('views', $view, $display, 'exception'));
        }
        elseif (empty($r['exception']) && !empty($p['exception'])) {
          $this->add('change', 'views', $subject, 'exception gone: ' . self::fmt($p['exception']));
        }
        elseif (!empty($r['exception']) && $r['exception'] !== $p['exception']) {
          $this->add('change', 'views', $subject, 'exception changed: ' . self::fmt($r['exception']));
        }
        // Broken handlers.
        $newBroken = array_values(array_diff($r['broken_handlers'] ?? [], $p['broken_handlers'] ?? []));
        $goneBroken = array_values(array_diff($p['broken_handlers'] ?? [], $r['broken_handlers'] ?? []));
        if ($newBroken) {
          $this->add('regression', 'views', $subject, 'new broken handler(s): ' . implode(', ', $newBroken), $this->allowed('views', $view, $display, 'broken_handlers'));
        }
        if ($goneBroken) {
          $this->add('change', 'views', $subject, 'broken handler(s) resolved: ' . implode(', ', $goneBroken));
        }
        // Rows.
        $pr = $p['row_count'] ?? NULL;
        $rr = $r['row_count'] ?? NULL;
        if (($p['executed'] ?? FALSE) && ($r['executed'] ?? FALSE) && $pr !== $rr) {
          if ((int) $pr > 0 && (int) $rr === 0) {
            $this->add('regression', 'views', $subject, "rows $pr -> $rr", $this->allowed('views', $view, $display, 'rows'));
          }
          else {
            $this->add('change', 'views', $subject, "rows $pr -> $rr");
          }
        }
        if (($p['total_rows'] ?? NULL) !== ($r['total_rows'] ?? NULL) && ($r['total_rows'] ?? NULL) !== NULL && ($p['total_rows'] ?? NULL) !== NULL) {
          $this->add('info', 'views', $subject, 'total_rows ' . self::fmt($p['total_rows']) . ' -> ' . self::fmt($r['total_rows']));
        }
        // Rendered broken text.
        if ((int) ($r['rendered_broken_text'] ?? 0) > (int) ($p['rendered_broken_text'] ?? 0)) {
          $this->add('regression', 'views', $subject, 'rendered "Broken/missing handler" ' . (int) ($p['rendered_broken_text'] ?? 0) . ' -> ' . (int) $r['rendered_broken_text'], $this->allowed('views', $view, $display, 'rendered_broken_text'));
        }
        if (($p['component_count'] ?? NULL) !== ($r['component_count'] ?? NULL)) {
          $this->add('change', 'views', $subject, 'field handlers ' . self::fmt($p['component_count'] ?? NULL) . ' -> ' . self::fmt($r['component_count'] ?? NULL));
        }
        $pw = count($p['warnings'] ?? []);
        $rw = count($r['warnings'] ?? []);
        if ($pw !== $rw) {
          $sample = $rw > $pw ? ' e.g. ' . self::fmt(array_values(array_diff($r['warnings'], $p['warnings'] ?? []))[0] ?? '') : '';
          $this->add('info', 'views', $subject, "warnings $pw -> $rw$sample");
        }
      }
      foreach (array_diff(array_keys($ad), array_keys($bd)) as $display) {
        $this->add('change', 'views', "$view.$display", 'display removed');
      }
    }
  }

  /**
   * Compares the form or view displays named by the section.
   */
  private function displays(string $section): void {
    $a = $this->a[$section] ?? [];
    $b = $this->b[$section] ?? [];
    foreach (array_diff(array_keys($a), array_keys($b)) as $name) {
      $this->add('change', $section, $name, 'removed');
    }
    foreach (array_diff(array_keys($b), array_keys($a)) as $name) {
      $this->add('change', $section, $name, 'added (' . (!empty($b[$name]['ok']) ? 'ok' : (!empty($b[$name]['skipped']) ? 'skipped: ' . $b[$name]['skipped'] : 'FAIL ' . self::fmt($b[$name]['exception'] ?? ''))) . ')');
    }
    foreach (array_intersect(array_keys($a), array_keys($b)) as $name) {
      $p = $a[$name];
      $r = $b[$name];
      $pOk = !empty($p['ok']);
      $rOk = !empty($r['ok']);
      $pSkip = $p['skipped'] ?? NULL;
      $rSkip = $r['skipped'] ?? NULL;
      if ($pOk && !$rOk && !$rSkip) {
        $this->add('regression', $section, $name, 'ok -> FAIL: ' . self::fmt($r['exception'] ?? ($r['warnings'][0] ?? 'no exception recorded')), $this->allowed($section, $name));
      }
      elseif (!$pOk && $rOk) {
        $this->add('change', $section, $name, 'FAIL/skipped -> ok');
      }
      elseif ($pSkip !== $rSkip) {
        $this->add('info', $section, $name, 'skipped: ' . self::fmt($pSkip) . ' -> ' . self::fmt($rSkip));
      }
      if (($p['component_count'] ?? NULL) !== ($r['component_count'] ?? NULL)) {
        $this->add('change', $section, $name, 'components ' . self::fmt($p['component_count'] ?? NULL) . ' -> ' . self::fmt($r['component_count'] ?? NULL));
      }
    }
  }

  /**
   * Compares field definitions, dedicated tables and storage types.
   */
  private function fields(): void {
    $a = $this->a['fields'] ?? [];
    $b = $this->b['fields'] ?? [];
    foreach (array_diff(array_keys($a), array_keys($b)) as $name) {
      $this->add('change', 'fields', $name, 'removed');
    }
    foreach (array_diff(array_keys($b), array_keys($a)) as $name) {
      $this->add('change', 'fields', $name, 'added');
    }
    foreach (array_intersect(array_keys($a), array_keys($b)) as $name) {
      foreach (['definition_visible', 'dedicated_table_exists'] as $flag) {
        $pv = $a[$name][$flag] ?? NULL;
        $rv = $b[$name][$flag] ?? NULL;
        if ($pv === TRUE && $rv !== TRUE) {
          $this->add('regression', 'fields', $name, "$flag true -> " . self::fmt($rv), $this->allowed('fields', $name));
        }
        elseif ($pv !== TRUE && $rv === TRUE) {
          $this->add('change', 'fields', $name, "$flag " . self::fmt($pv) . ' -> true');
        }
      }
      if (($a[$name]['storage_type'] ?? NULL) !== ($b[$name]['storage_type'] ?? NULL)) {
        $this->add('change', 'fields', $name, 'storage_type ' . self::fmt($a[$name]['storage_type'] ?? NULL) . ' -> ' . self::fmt($b[$name]['storage_type'] ?? NULL));
      }
    }
  }

  /**
   * Compares the base field overrides.
   */
  private function baseFieldOverrides(): void {
    $a = $this->a['base_field_overrides'] ?? [];
    $b = $this->b['base_field_overrides'] ?? [];
    foreach (array_diff(array_keys($a), array_keys($b)) as $name) {
      $this->add('change', 'base_field_overrides', $name, 'removed');
    }
    foreach (array_diff(array_keys($b), array_keys($a)) as $name) {
      $this->add('change', 'base_field_overrides', $name, 'added');
    }
    foreach (array_intersect(array_keys($a), array_keys($b)) as $name) {
      $pv = $a[$name]['base_field_exists'] ?? NULL;
      $rv = $b[$name]['base_field_exists'] ?? NULL;
      if ($pv === TRUE && $rv !== TRUE) {
        $this->add('regression', 'base_field_overrides', $name, 'base field no longer exists (override is orphaned)', $this->allowed('base_field_overrides', $name));
      }
      elseif ($pv !== TRUE && $rv === TRUE) {
        $this->add('change', 'base_field_overrides', $name, 'base field exists again');
      }
      if (($a[$name]['label'] ?? NULL) !== ($b[$name]['label'] ?? NULL)) {
        $this->add('change', 'base_field_overrides', $name, 'label ' . self::fmt($a[$name]['label'] ?? NULL) . ' -> ' . self::fmt($b[$name]['label'] ?? NULL));
      }
    }
  }

  /**
   * Compares the Views data probes for each table.
   */
  private function viewsData(): void {
    $a = $this->a['views_data'] ?? [];
    $b = $this->b['views_data'] ?? [];
    foreach ($b as $table => $probes) {
      if (!is_array($probes)) {
        continue;
      }
      foreach ($probes as $probe => $r) {
        $p = $a[$table][$probe] ?? NULL;
        $subject = "$table.$probe";
        if ($p !== NULL && $r === NULL) {
          $this->add('regression', 'views_data', $subject, 'handler entry disappeared (was ' . self::fmt($p['handlers'] ?? []) . ')', $this->allowed('views_data', $table, $probe));
        }
        elseif ($p === NULL && $r !== NULL) {
          $this->add('change', 'views_data', $subject, 'handler entry appeared: ' . self::fmt($r['handlers'] ?? []));
        }
        elseif ($p !== NULL && $r !== NULL) {
          foreach (['handlers', 'filter_plugin', 'field_plugin', 'custom_value_tables'] as $key) {
            if (($p[$key] ?? NULL) !== ($r[$key] ?? NULL)) {
              $this->add('change', 'views_data', $subject, "$key " . self::fmt($p[$key] ?? NULL) . ' -> ' . self::fmt($r[$key] ?? NULL));
            }
          }
        }
      }
    }
  }

  /**
   * Compares plugin probes, flagging a plugin that no longer exists.
   */
  private function plugins(string $section, string $subjectPrefix, array $a, array $b, string $allowKey): void {
    foreach ($b as $id => $r) {
      $p = $a[$id] ?? NULL;
      $subject = $subjectPrefix . $id;
      if (($p['exists'] ?? NULL) === TRUE && ($r['exists'] ?? NULL) !== TRUE) {
        $this->add('regression', $section, $subject, 'plugin no longer exists', $this->allowed($section, $allowKey, (string) $id));
      }
      elseif (($p['exists'] ?? NULL) !== TRUE && ($r['exists'] ?? NULL) === TRUE) {
        $this->add('change', $section, $subject, 'plugin exists again (provider ' . self::fmt($r['provider'] ?? NULL) . ')');
      }
      elseif (($p['provider'] ?? NULL) !== ($r['provider'] ?? NULL)) {
        $this->add('change', $section, $subject, 'provider ' . self::fmt($p['provider'] ?? NULL) . ' -> ' . self::fmt($r['provider'] ?? NULL));
      }
    }
  }

  /**
   * Compares the Rules module state, reactions and plugins.
   */
  private function rules(): void {
    $a = $this->a['rules'] ?? [];
    $b = $this->b['rules'] ?? [];
    if (($a['enabled'] ?? NULL) !== ($b['enabled'] ?? NULL)) {
      $this->add('change', 'rules', 'module', 'enabled ' . self::fmt($a['enabled'] ?? NULL) . ' -> ' . self::fmt($b['enabled'] ?? NULL));
    }
    $this->plugins('rules', 'filter:', $a['typed_data_filters'] ?? [], $b['typed_data_filters'] ?? [], 'plugins');
    foreach (($b['reactions'] ?? []) as $id => $r) {
      $p = ($a['reactions'] ?? [])[$id] ?? NULL;
      if ($p === NULL) {
        $this->add('change', 'rules', $id, 'reaction added');
        continue;
      }
      foreach (['loads', 'expression_ok'] as $flag) {
        if (($p[$flag] ?? NULL) === TRUE && ($r[$flag] ?? NULL) !== TRUE) {
          $this->add('regression', 'rules', $id, "$flag true -> false: " . self::fmt($r['exception'] ?? ''), $this->allowed('rules', 'reactions', (string) $id));
        }
      }
      $this->plugins('rules', "$id condition:", $p['conditions'] ?? [], $r['conditions'] ?? [], 'plugins');
      $this->plugins('rules', "$id action:", $p['actions'] ?? [], $r['actions'] ?? [], 'plugins');
    }
    foreach (array_diff(array_keys($a['reactions'] ?? []), array_keys($b['reactions'] ?? [])) as $id) {
      $this->add('change', 'rules', $id, 'reaction removed');
    }
  }

  /**
   * Compares the Search API module state and indexes.
   */
  private function searchApi(): void {
    $a = $this->a['search_api'] ?? [];
    $b = $this->b['search_api'] ?? [];
    if (($a['enabled'] ?? NULL) !== ($b['enabled'] ?? NULL)) {
      $this->add('change', 'search_api', 'module', 'enabled ' . self::fmt($a['enabled'] ?? NULL) . ' -> ' . self::fmt($b['enabled'] ?? NULL));
    }
    foreach (($b['indexes'] ?? []) as $id => $r) {
      $p = ($a['indexes'] ?? [])[$id] ?? NULL;
      if ($p === NULL) {
        $this->add('change', 'search_api', $id, 'index added');
        continue;
      }
      foreach (['loads', 'server_ok', 'fields_ok'] as $flag) {
        if (($p[$flag] ?? NULL) === TRUE && ($r[$flag] ?? NULL) !== TRUE) {
          $detail = "$flag true -> false";
          if ($flag === 'fields_ok') {
            $detail .= ': unresolved ' . self::fmt($r['unresolved_fields'] ?? []);
          }
          $this->add('regression', 'search_api', $id, $detail, $this->allowed('search_api', (string) $id, $flag));
        }
        elseif (($p[$flag] ?? NULL) !== TRUE && ($r[$flag] ?? NULL) === TRUE) {
          $this->add('change', 'search_api', $id, "$flag -> true");
        }
      }
      foreach (($r['datasources'] ?? []) as $ds => $rd) {
        $pd = ($p['datasources'] ?? [])[$ds] ?? NULL;
        if (($pd['item_ids_ok'] ?? NULL) === TRUE && ($rd['item_ids_ok'] ?? NULL) !== TRUE) {
          $this->add('regression', 'search_api', "$id $ds", 'item_ids_ok true -> false: ' . self::fmt($rd['exception'] ?? ''), $this->allowed('search_api', (string) $id, 'item_ids_ok'));
        }
        elseif (($pd['item_ids_ok'] ?? NULL) !== TRUE && ($rd['item_ids_ok'] ?? NULL) === TRUE) {
          $this->add('change', 'search_api', "$id $ds", 'item_ids_ok -> true');
        }
        if (($pd['class'] ?? NULL) !== ($rd['class'] ?? NULL)) {
          $this->add('change', 'search_api', "$id $ds", 'datasource class ' . self::fmt($pd['class'] ?? NULL) . ' -> ' . self::fmt($rd['class'] ?? NULL));
        }
        if (($pd['item_ids_count'] ?? NULL) !== ($rd['item_ids_count'] ?? NULL)) {
          $this->add('info', 'search_api', "$id $ds", 'items ' . self::fmt($pd['item_ids_count'] ?? NULL) . ' -> ' . self::fmt($rd['item_ids_count'] ?? NULL));
        }
      }
      foreach (['total_items', 'indexed_items', 'field_count'] as $key) {
        if (($p[$key] ?? NULL) !== ($r[$key] ?? NULL)) {
          $this->add('info', 'search_api', $id, "$key " . self::fmt($p[$key] ?? NULL) . ' -> ' . self::fmt($r[$key] ?? NULL));
        }
      }
    }
  }

  /**
   * Compares the Views Bulk Operations module state and actions.
   */
  private function vbo(): void {
    $a = $this->a['vbo'] ?? [];
    $b = $this->b['vbo'] ?? [];
    if (($a['enabled'] ?? NULL) !== ($b['enabled'] ?? NULL)) {
      $this->add('change', 'vbo', 'module', 'enabled ' . self::fmt($a['enabled'] ?? NULL) . ' -> ' . self::fmt($b['enabled'] ?? NULL));
    }
    foreach (($b['actions'] ?? []) as $id => $r) {
      $p = ($a['actions'] ?? [])[$id] ?? NULL;
      if (($p['exists'] ?? NULL) === TRUE && ($r['exists'] ?? NULL) !== TRUE) {
        $this->add('regression', 'vbo', $id, 'action plugin no longer exists', $this->allowed('vbo', (string) $id));
      }
      elseif (($p['provider'] ?? NULL) !== ($r['provider'] ?? NULL)) {
        $this->add('change', 'vbo', $id, 'provider ' . self::fmt($p['provider'] ?? NULL) . ' -> ' . self::fmt($r['provider'] ?? NULL));
      }
    }
  }

  /**
   * Compares the entity definition update status.
   */
  private function entityDefinitions(): void {
    $a = $this->a['entity_definitions'] ?? [];
    $b = $this->b['entity_definitions'] ?? [];
    if (($a['needs_updates'] ?? NULL) !== ($b['needs_updates'] ?? NULL)) {
      $this->add('change', 'entity_definitions', 'needs_updates', self::fmt($a['needs_updates'] ?? NULL) . ' -> ' . self::fmt($b['needs_updates'] ?? NULL) . ' ' . self::fmt($b['change_summary'] ?? []));
    }
    foreach (($b['types'] ?? []) as $type => $r) {
      $p = ($a['types'] ?? [])[$type] ?? NULL;
      if ($p === NULL) {
        $this->add('change', 'entity_definitions', $type, 'entity type appeared');
        continue;
      }
      if (($p['installed'] ?? NULL) === TRUE && ($r['installed'] ?? NULL) !== TRUE) {
        $this->add('regression', 'entity_definitions', $type, 'installed true -> false', $this->allowed('entity_definitions', $type));
      }
      elseif (($p['installed'] ?? NULL) !== TRUE && ($r['installed'] ?? NULL) === TRUE) {
        $this->add('change', 'entity_definitions', $type, 'installed -> true');
      }
      foreach (['bundle_key', 'bundles', 'base_fields', 'has_form_handler', 'has_view_builder', 'ui_exposed'] as $key) {
        if (($p[$key] ?? NULL) !== ($r[$key] ?? NULL)) {
          $this->add('change', 'entity_definitions', $type, "$key " . self::fmt($p[$key] ?? NULL) . ' -> ' . self::fmt($r[$key] ?? NULL));
        }
      }
      if (!empty($r['error']) && empty($p['error'])) {
        $this->add('regression', 'entity_definitions', $type, 'base fields cannot be derived: ' . self::fmt($r['error']), $this->allowed('entity_definitions', $type));
      }
    }
    foreach (array_diff(array_keys($a['types'] ?? []), array_keys($b['types'] ?? [])) as $type) {
      $this->add('regression', 'entity_definitions', $type, 'entity type disappeared', $this->allowed('entity_definitions', $type));
    }
  }

  /**
   * Compares a keyed section, such as settings or state, value by value.
   */
  private function keyed(string $section, string $label): void {
    $a = $this->a[$section] ?? [];
    $b = $this->b[$section] ?? [];
    $this->diffRecursive($label, is_array($a) ? $a : [], is_array($b) ? $b : [], '');
  }

  /**
   * Reports every key added, removed or changed below a prefix.
   */
  private function diffRecursive(string $section, array $a, array $b, string $prefix): void {
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $key) {
      $path = $prefix === '' ? (string) $key : "$prefix.$key";
      $pa = array_key_exists($key, $a);
      $pb = array_key_exists($key, $b);
      if ($pa && !$pb) {
        $this->add('change', $section, $path, 'removed (was ' . self::fmt($a[$key]) . ')');
      }
      elseif (!$pa && $pb) {
        $this->add('change', $section, $path, 'added: ' . self::fmt($b[$key]));
      }
      elseif (is_array($a[$key]) && is_array($b[$key]) && !array_is_list($a[$key]) && !array_is_list($b[$key]) && strlen(json_encode($a[$key])) > 200) {
        $this->diffRecursive($section, $a[$key], $b[$key], $path);
      }
      elseif ($a[$key] !== $b[$key]) {
        $this->add('change', $section, $path, self::fmt($a[$key]) . ' -> ' . self::fmt($b[$key]));
      }
    }
  }

  /**
   * Compares the status report requirement entries.
   */
  private function requirements(): void {
    $a = $this->a['requirements']['entries'] ?? [];
    $b = $this->b['requirements']['entries'] ?? [];
    $a = is_array($a) ? $a : [];
    $b = is_array($b) ? $b : [];
    foreach (array_diff(array_keys($a), array_keys($b)) as $key) {
      $this->add('change', 'requirements', (string) $key, 'entry gone (was severity ' . self::fmt($a[$key]['severity'] ?? NULL) . ': ' . self::fmt($a[$key]['value'] ?? '') . ')');
    }
    foreach (array_diff(array_keys($b), array_keys($a)) as $key) {
      $this->add('change', 'requirements', (string) $key, 'new entry severity ' . self::fmt($b[$key]['severity'] ?? NULL) . ': ' . self::fmt($b[$key]['title'] ?? '') . ' / ' . self::fmt($b[$key]['value'] ?? ''));
    }
    foreach (array_intersect(array_keys($a), array_keys($b)) as $key) {
      foreach (['severity', 'value'] as $f) {
        if (($a[$key][$f] ?? NULL) !== ($b[$key][$f] ?? NULL)) {
          $this->add('change', 'requirements', (string) $key, "$f " . self::fmt($a[$key][$f] ?? NULL) . ' -> ' . self::fmt($b[$key][$f] ?? NULL));
        }
      }
    }
  }

  /**
   * Reports the errors and warnings logged since the A checkpoint.
   */
  private function watchdog(): void {
    $b = $this->b['watchdog'] ?? [];
    if (!empty($b['enabled'])) {
      $this->add('info', 'watchdog', 'count_since', 'errors/warnings since wid ' . self::fmt($b['since_wid'] ?? 0) . ': ' . self::fmt($b['count_since'] ?? 0) . '; written during the checkpoint run: ' . count($b['during_run'] ?? []));
      $seen = [];
      foreach (array_slice($b['during_run'] ?? [], 0, 8) as $m) {
        $text = self::fmt($m['message'] ?? '');
        if (isset($seen[$text])) {
          continue;
        }
        $seen[$text] = TRUE;
        $this->add('info', 'watchdog', self::fmt($m['type'] ?? ''), $text);
      }
    }
  }

}

// --- CLI ---------------------------------------------------------------------
$args = array_slice($argv, 1);
$files = [];
$allowFile = NULL;
$noFail = FALSE;
$format = 'text';
foreach ($args as $arg) {
  if (str_starts_with($arg, '--allow=')) {
    $allowFile = substr($arg, 8);
  }
  elseif ($arg === '--no-fail') {
    $noFail = TRUE;
  }
  elseif (str_starts_with($arg, '--format=')) {
    $format = substr($arg, 9);
  }
  elseif (str_starts_with($arg, '-')) {
    fwrite(STDERR, "unknown option $arg\n");
    exit(2);
  }
  else {
    $files[] = $arg;
  }
}
if (count($files) !== 2) {
  fwrite(STDERR, "usage: php compare.php <a.json> <b.json> [--allow=<allow.json>] [--no-fail] [--format=text|json]\n");
  exit(2);
}
$load = static function (string $file): array {
  if (!is_file($file)) {
    fwrite(STDERR, "not a file: $file\n");
    exit(2);
  }
  $data = json_decode((string) file_get_contents($file), TRUE);
  if (!is_array($data)) {
    fwrite(STDERR, "not valid JSON: $file\n");
    exit(2);
  }
  return $data;
};
$a = $load($files[0]);
$b = $load($files[1]);
$allow = [];
if ($allowFile !== NULL) {
  $allow = $load($allowFile);
}

$rows = (new CheckpointCompare($a, $b, $allow))->run();
$counts = ['regression' => 0, 'expected' => 0, 'change' => 0, 'info' => 0];
foreach ($rows as $row) {
  $counts[$row['severity']]++;
}

if ($format === 'json') {
  echo json_encode(['a' => $files[0], 'b' => $files[1], 'counts' => $counts, 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
}
else {
  printf("compare  %s  ->  %s\n", basename($files[0]), basename($files[1]));
  printf("         A: %s | B: %s\n\n", ($a['meta']['checkpoint'] ?? '?') . ' (' . ($a['meta']['civicrm_entity_version'] ?? '?') . ', api_backend=' . ($a['meta']['api_backend'] ?? 'null') . ')', ($b['meta']['checkpoint'] ?? '?') . ' (' . ($b['meta']['civicrm_entity_version'] ?? '?') . ', api_backend=' . ($b['meta']['api_backend'] ?? 'null') . ')');
  $order = ['regression' => 0, 'expected' => 1, 'change' => 2, 'info' => 3];
  $sortKey = static fn(array $row): array => [$order[$row['severity']], $row['section'], $row['subject']];
  usort($rows, static fn(array $x, array $y): int => $sortKey($x) <=> $sortKey($y));
  $lastSeverity = NULL;
  foreach ($rows as $row) {
    if ($row['severity'] !== $lastSeverity) {
      printf("%s%s (%d)\n", $lastSeverity === NULL ? '' : "\n", strtoupper($row['severity']), $counts[$row['severity']]);
      $lastSeverity = $row['severity'];
    }
    printf("  %-22s %-58s %s\n", $row['section'], mb_strimwidth($row['subject'], 0, 58, '…'), $row['detail']);
  }
  echo "\n";
}
printf("regressions=%d expected=%d changes=%d info=%d\n", $counts['regression'], $counts['expected'], $counts['change'], $counts['info']);
exit(($counts['regression'] > 0 && !$noFail) ? 1 : 0);
