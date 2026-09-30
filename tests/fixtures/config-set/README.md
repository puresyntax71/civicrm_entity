# The CiviCRM Entity configuration set

A reusable, CiviCRM-Entity-specific set of Drupal configuration — Views, form
and view displays, bundle-scoped displays and fields, base-field overrides, two
Rules reactions, a Search API index — generated on a **4.0.8** site and used to
measure what a 5.0.x upgrade and an `api_backend` change do to configuration a
real site already has. The methodology it belongs to is
`docs/upgrade-test-d11-4x-to-5x.md` in the project's docs repository; the
orchestration that drives it is `scripts/upgrade-test/`.

It is not a site export. Only objects whose names start with one of these
prefixes belong to it (`lib.php`, `ce_set_prefixes()`):

```
core.entity_form_display.civicrm_   core.entity_view_display.civicrm_
core.base_field_override.civicrm_   field.storage.civicrm_   field.field.civicrm_
views.view.ce_   rules.reaction.ce_   search_api.server.ce_   search_api.index.ce_
```

## Layout

```
config-set/
  lib.php              shared helpers: membership, site-specificity, YAML writer
  apply-settings.php   merges a settings snapshot; never touches api_backend
  generate.php         builds the set (refuses on civicrm_entity >= 5)
  export.php           active configuration -> a set root
  api3/                the canonical set, generated on 4.0.8
    portable/          imports on any site
    site/              names custom value tables (civicrm_value_*), so per site
    settings/civicrm_entity.settings.yml   whole 4.0.8 snapshot, merged not imported
    MANIFEST.json
  expected/<from>-to-<to>/   what config-rewrite produced for a transition, same layout
  expected-diffs/<checkpoint>.json   documented regressions the harness tolerates
```

A *set root* always has the same shape, so `import-config-set.sh --set=DIR`
works on `api3/` and on any `expected/…/` directory alike.

## What is in it, and why

The mechanical part covers every one of the 53 entity types: a default form
display and view display carrying **every** configurable base field (custom
fields included), and a View `ce_<type>` with a page (`/ce/<type>`) and a block
display, table style with `columns`/`info`/`default` sort, every base-field
handler, exposed filters (capped at 30, module-provided filter plugins first),
sorts, an `id` contextual filter with a default, forward relationships (capped
at 8), header/footer/empty areas. `ce_<type>_custom` (in `site/`) does the same
for the entity type's custom fields through their value tables.

The targeted part exists to probe specific 5.0.x changes and rewriter gaps:

| Object | Probes |
| --- | --- |
| `views.view.ce_activity_contacts` | 4.0.8's `assignee_id` / `target_id` filters (plugin `civicrm_entity_civicrm_activity_contact_record`), which 5.0.x renames to `assignee_contact_id` / `target_contact_id`; `field: details__value` + `entity_field: details`; `filter_groups`; a table `default` sort keyed by field name. Works on 4.0.8, breaks on 5.0.x. |
| `views.view.ce_activity_contact_numeric` | A plain numeric filter on `assignee_contact_id`, which 4.0.8 exposes although the column does not exist (the query fails) and 5.0.x turns into the contact-record filter with no configuration change. Broken on 4.0.8, works on 5.0.x. |
| `views.view.ce_contribution_source` | The one field `api4_native` renames (`contribution_source` → `source`): field, exposed filter (`expose.identifier`), sort, argument, table `columns`/`info`/`default`, a duplicate `contribution_source_1` handler key, `current_employer` through the contact relationship (no counterpart in native). |
| `views.view.ce_contact_vbo` | The VBO action `civicrm_contact_add_to_group`, whose provider moves to `civicrm_entity_vbo`. |
| `views.view.ce_address` | `world_region` (no counterpart in native), the proximity and state/province filter plugins (exposed, so the view executes without a geocoder), `distance`. |
| `views.view.ce_<type>_custom` | Custom fields through `civicrm_value_*` tables; ContactReference / EntityReference relationships when present. |
| `core.entity_*_display.civicrm_activity.meeting.default`, `…civicrm_event.conference.default`, `field.field.civicrm_activity.meeting.field_ce_meeting_note`, `field.field.civicrm_event.conference.field_ce_venue_notes`, `…field_ce_host_contact` | Bundles, which 5.0.x moves to `civicrm_entity_bundles`; the `default:civicrm_contact` selection handler. |
| `core.base_field_override.civicrm_contact.civicrm_contact.display_name`, `…civicrm_contribution.civicrm_contribution.contribution_source` | The rewriter does not traverse overrides; the second names a field native renames. |
| `rules.reaction.ce_contact_in_group_create_user`, `ce_contact_linked_user` | Rules conditions/actions and typed-data filters whose provider moves to `civicrm_entity_rules`. |
| `search_api.server.ce_db`, `search_api.index.ce_civicrm` | The `entity:civicrm_*` datasource whose CiviCRM-connection swap moves to `civicrm_entity_search_api`; `contribution_source` as an indexed property path. |

## Generating (4.0.8 only)

```bash
cd /path/to/site
drush -l URL en -y config rules typed_data search_api search_api_db views_bulk_operations
drush -l URL php:script /path/to/config-set/apply-settings.php -- --all
drush -l URL cr
drush -l URL php:script /path/to/config-set/generate.php        # [-- --layout-builder] [-- --only=civicrm_contact]
drush -l URL cr
drush -l URL php:script /path/to/config-set/export.php -- /path/to/config-set/api3 --clean
```

`generate.php` is idempotent (each object is deleted and recreated), reports
every object as created or skipped with a reason, and never aborts on one bad
field: a handler that cannot initialise (on CiviCRM 6.16.5,
`civicrm_payment_processor.financial_account_id` has no option list) is
excluded and the view is built without it. Objects that need CiviCase or
CiviCampaign are skipped when the component is off.

## Importing on another site

```bash
scripts/upgrade-test/import-config-set.sh [--set=DIR] [--site]
```

which is: enable the dependencies (and, on 5.0.x, the split submodules),
`apply-settings.php -- <set>/settings/civicrm_entity.settings.yml`, `drush cr`
(exposing entity types rebuilds the container), `drush config:import --partial
--source=<set>/portable -y`, optionally `--source=<set>/site`, `drush cr`.

`civicrm_entity.settings` is deliberately **not** in `portable/`. A partial
import replaces a simple-config object whole, which on a 5.0.x site would erase
`api_backend`; `apply-settings.php` merges the keys the set needs
(`enabled_entity_types`, `enable_links_per_type`, `filter_format`,
`disable_*`) and leaves `api_backend` and `check_permissions` alone.

Files keep their `uuid` (so re-importing onto the generating site updates in
place) and drop `_core`. Kernel tests can load `portable/*.yml` with
`FileStorage` and `createFromStorageRecord()` — the pattern
`KernelHandlerTestBase` already uses for test views — which is why `portable/`
must stay free of site-specific ids.

## Site-specific objects

Custom fields do not reach Views as `custom_N` handlers on the base table.
`CivicrmEntityViewsData::processViewsDataForCustomFields()` exposes each one on
its own `civicrm_value_<group>_<id>` table, joined to the entity on
`entity_id`, and removes the base table's `custom_N` entry. The table name
carries the group name and id, so any View touching one is site-specific and
lands in `site/`. `MANIFEST.json` lists the value tables (`custom_value_tables`)
and a label → `custom_N` map per entity type (`custom_field_map`) so another
site can translate.

Displays whose `content` names `custom_N` components stay in `portable/`: a
component for a field that does not exist is ignored by the display builder.
They are listed under `tolerated_custom_components` in the manifest.

## Known 4.0.8 behaviour the set makes visible

- **Displays on a bundled type record phantom field dependencies.** 4.0.8's
  `hook_entity_bundle_field_info` clones every `field.field.*` onto every bundle
  of the type, so `core.entity_view_display.civicrm_event.civicrm_event.default`
  ends up depending on `field.field.civicrm_event.civicrm_event.field_ce_venue_notes`,
  which exists only as a clone and never as configuration. A partial import
  validates dependencies and refuses the entire set over it. `export.php` drops
  those dependencies and their components and lists them under
  `phantom_field_dependencies` in the manifest.
- **The same cloning logs an error per bundle on every Views-data rebuild.**
  *"A non-existent config entity name returned by
  FieldStorageConfigInterface::getBundles(): field name: field_ce_venue_notes,
  bundle: workshop"*, once per event type, from core's
  `views_field_default_views_data()`, which loads a `field.field.*` entity for
  every bundle in the field map. Noise, at error level, after each cache rebuild.
- **Click-sorting a `real field` column breaks the query.** The table style's
  `default` sort on `contribution_source` produces `ORDER BY
  civicrm_contribution.contribution_source`, which is not a column:
  `EntityField::clickSort()` uses the Drupal field's column name, not the
  Views data's `real field` (`source`). The same applies to
  `civicrm_contact.current_employer` (`organization_name`). In `api4_native`
  the field really is `source`, so the query works there.
- **`civicrm_activity.assignee_contact_id` has a numeric filter but no column.**
  4.0.8's Views data gives it the full handler set; filtering on it fails with
  *Unknown column 'civicrm_activity.assignee_contact_id'*. 5.0.x puts the
  contact-record filter plugin on it.
- **`civicrm_membership_payment` exposes fields that are not columns**, so the
  generated listing fails at query time on 4.0.8.
- **Six view displays fail to render a sample entity** (`contribution_page`,
  `line_item`, `loc_block`, `membership_type`, `price_field_value`,
  `relationship`) with `Html::escape(): Argument #1 must be of type string,
  null given`.
- **The payment-processor form cannot be built on CiviCRM 6.16.5**:
  `financial_account_id` has no option list.
- **Boolean widgets log "The submitted value // in the /do_not_email/ element is
  not allowed"** (and `is_active`, `is_reserved`, `is_default`, …) when a stub
  entity is rendered through a default form display: the widget receives an
  empty default that is not one of its options.
