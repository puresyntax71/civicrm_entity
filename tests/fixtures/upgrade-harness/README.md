# Upgrade harness: checkpoint and compare

Two scripts that turn "does the configuration still work?" into a file that can
be diffed. Both are version-neutral — they run unchanged on civicrm_entity
4.0.8 and 5.0.x, on Drupal 11 and 12 — and `checkpoint.php` is strictly
read-only: it renders and inspects, it never saves, rebuilds or writes to
CiviCRM.

```bash
drush -l URL php:script checkpoint.php -- <name> <out.json> [--rows=5] [--since-wid=N] [--only=a,b] [--views=id,id]
php compare.php <a.json> <b.json> [--allow=<allow.json>] [--no-fail] [--format=text|json]
```

`scripts/upgrade-test/verify.sh` calls them as
`checkpoint.php -- <checkpoint> out/<run>/<checkpoint>.json --since-wid=<previous meta.max_wid>`
and `compare.php <previous>.json <checkpoint>.json --allow=config-set/expected-diffs/<checkpoint>.json --no-fail`.

## checkpoint.php

Runs as uid 1 (`account_switcher`, restored in `finally`). Every unit of work
— one view display, one form display, one index — is wrapped in `try/catch` and
its own error handler, so warnings are collected per unit, deprecations are
only counted, and nothing aborts the run. A shutdown handler writes whatever
was collected if PHP dies. One progress line per unit goes to stdout.

| Section | Holds |
| --- | --- |
| `meta` | checkpoint name, timestamps, Drupal/PHP/CiviCRM/civicrm_entity versions, `line` (`4.0.x`/`5.0.x`), enabled subset of modules, CiviCRM components, raw `api_backend` (null on 4.0.8), `max_wid` |
| `settings` | `civicrm_entity.settings` raw |
| `state` | `civicrm_entity.api4_upgrade_audit`, `civicrm_entity.api4_forced_api3_entities` |
| `entity_definitions` | `needs_updates`, change summary; per civicrm_* type: installed, bundle key, bundle count, base-field count, form/view handlers, UI exposure |
| `custom_fields` | per type: label → `custom_N` |
| `views_data` | for the probe tables, each probe name (`assignee_id`, `target_id`, `assignee_contact_id`, `target_contact_id`, `source_contact_id`, `contribution_source`, `source`, `current_employer`, `employer_id`, `world_region`, `proximity`, `distance`, `state_province_id`, `bundle`) → null or `{handlers, filter_plugin, field_plugin}` |
| `views` | per `ce_*` view and display: `executed`, `exception`, `warnings`, `deprecations`, `broken_handlers` (`type:id` for every handler whose `broken()` is true), `row_count`, `total_rows`, `sample_ids`, `query` (default display), `rendered_excerpt`, `rendered_broken_text`, `component_count` |
| `form_displays` | per `core.entity_form_display.civicrm_*`: stub entity built for the bundle, form built and rendered → `ok`, `exception`, `warnings`, `rendered_length`, or `skipped` |
| `view_displays` | per `core.entity_view_display.civicrm_*`: a sample entity of the bundle rendered → same keys, `sample_id` |
| `fields` | per `field.field.civicrm_*`: `definition_visible`, `dedicated_table_exists`, `storage_type` |
| `base_field_overrides` | per override: `base_field_exists`, `label` |
| `rules` | module state; typed-data filters and, per `rules.reaction.ce_*`, `loads`, `expression_ok`, each condition/action plugin's `exists` + `provider` |
| `search_api` | per `search_api.index.ce_*`: `server_ok`, per datasource `class`, `item_ids_ok`, `item_ids_count`, `fields_ok` + `unresolved_fields`, tracker totals |
| `vbo` | the `civicrm_contact_add_to_group` action: `exists`, `provider` |
| `requirements` | `civicrm_entity_*` status-report entries (title, value, description, severity) when the site exposes them |
| `watchdog` | `count_since` (severity ≤ warning, wid > `--since-wid`), `messages_since`, `during_run` |

## compare.php

Plain PHP, no bootstrap. Every difference is one row, classified:

- **regression** — worked in A, not in B: new exception, new broken handler,
  rows > 0 → 0, `rendered "Broken/missing handler"` count up, display ok → FAIL,
  field definition or table gone, base field behind an override gone, Views
  data probe gone, plugin gone, reaction/index/datasource ok → false, entity
  type uninstalled or gone;
- **change** — worth reading, not a failure: row counts, providers, component
  counts, settings and state keys, entity-definition status, requirement
  entries, objects added or removed;
- **info** — version lines, warning counts, watchdog counts and a sample of the
  messages written during the run.

Exit 1 when a regression is not allowlisted, unless `--no-fail`. The last line
is always `regressions=N expected=M changes=K info=I`.

### The allowlist

A regression that is documented (a finding in `docs/upgrade-test-d11-4x-to-5x.md`)
is listed once per checkpoint in `config-set/expected-diffs/<checkpoint>.json`
and prints as **expected** instead:

```json
{
  "views": {
    "ce_address": {"default": ["broken_handlers"], "*": ["rows"]},
    "ce_activity_contacts": {"*": ["broken_handlers", "exception", "rendered_broken_text"]}
  },
  "form_displays": ["civicrm_activity.meeting.default"],
  "view_displays": ["civicrm_event.conference.default"],
  "fields": ["civicrm_activity.meeting.field_ce_meeting_note"],
  "base_field_overrides": ["civicrm_contribution.civicrm_contribution.contribution_source"],
  "views_data": {"civicrm_activity": ["assignee_id", "target_id"]},
  "rules": {"reactions": ["ce_contact_linked_user"], "plugins": ["civicrm_entity_user_create"]},
  "search_api": {"ce_civicrm": ["fields_ok", "item_ids_ok", "server_ok"]},
  "vbo": ["civicrm_contact_add_to_group"],
  "entity_definitions": ["civicrm_pledge"]
}
```

A view display entry lists which regression kinds are expected
(`broken_handlers`, `exception`, `rows`, `rendered_broken_text`, or `*`); `*`
as the display id covers every display of that view.
