# Documented regressions per checkpoint

`compare.php --allow=<checkpoint>.json` turns a regression listed here into
`expected`. A file exists only for checkpoints where a regression is
*documented and deliberate*; everything else must compare clean. The findings
these refer to are in `docs/upgrade-test-d11-4x-to-5x.md`, section 7.

| File | Why each entry is expected |
| --- | --- |
| `28-updb-only.json` | Taken right after `drush updb`, before the split submodules are enabled: the Rules and VBO plugins and the Search API CiviCRM datasource are provided by `civicrm_entity_rules`, `civicrm_entity_vbo` and `civicrm_entity_search_api` (F-UT11); the `bundle` Views-data entries and the `bundle` handlers in `ce_activity` / `ce_event` are gone by design, the field being computed with no column to query (F-UT13, corrected 2026-09-08); the Activity `assignee_id` / `target_id` Views-data entries are gone by design (renamed to `assignee_contact_id` / `target_contact_id`, applied to configuration by the post-update — F-UT14); Pledge displays are refused while CiviPledge is off (F-UT15, review F23). All of these recover at `30-upgraded-api3` except the `bundle` entries, which stay gone, and the Pledge refusal, which recovers at `70-pledge-enabled`. |
| `50-api4_native.json` | Derived from Run 4's `compare.php` output (`scripts/upgrade-test/out/run4`, the final pass). Broken handlers on the fields `api4_native` has no counterpart for (F-UT21: `world_region`, `current_employer`, `dupe_check`, the Contribution pseudo-fields, `num_terms`, `skipStatusCal`, `is_current_employer`, the multi-record custom fields) and on every list-serialized field, which has unlimited cardinality with custom storage in native and therefore no Views handlers (F-UT28: `used_for`, `group_type`, `extends`, `role_id`, `fee_level`, `payment_processor`, `recur_frequency_unit`, `relationship_type_id`, `contact_sub_type`, …); the `membership_payment`, `participant_payment` and `recurring_entity` displays, which native does not support; the Pledge forms and Views while CiviPledge is off. |
| `60-reverse-api3.json` | Derived from Run 4. Back in a compatibility mode the two 4.0.8 defects return: the Payment Processor form (F-UT8) and the `contribution_source` click-sort (F-UT2); and the native-only `civicrm_contribution.source` Views-data entry is gone by design. |
