<?php

/**
 * @file
 * Seeds the local CiviCRM development fixture.
 *
 * `sql/civicrm_generated.mysql` from CiviCRM core populates most entity types,
 * but leaves nine of the fifty-three that CiviCRM Entity registers empty, and
 * it creates custom groups without ever writing a custom value. Parity checks
 * run against those entity types compare empty result sets to empty result
 * sets, which is what `docs/outstanding-punch-list.md` A2, A3 and A4 record as
 * the gap in the evidence.
 *
 * This script fills them in through API4 so the fixture can be rebuilt from
 * scratch. It is idempotent: every step looks for its own marker first and
 * skips if the data is already there, so re-running it does not duplicate.
 *
 * Usage, from the project root:
 *   ./vendor/bin/drush php:script \
 *     web/modules/contrib/civicrm_entity/tests/fixtures/seed-civicrm-fixture.php
 *
 * It ships with the module, beside the base-field baseline, because it is the
 * fixture the module's parity gate is measured against; it is not a site tool.
 * Run it only on a development database, after loading CiviCRM's sample data.
 *
 * Nothing here targets the test database. The PHPUnit suites install their own
 * CiviCRM into SIMPLETEST_DB and are unaffected.
 */

use Civi\Api4\Activity;
use Civi\Api4\Event;
use Civi\Api4\CaseType;
use Civi\Api4\ActionSchedule;
use Civi\Api4\Campaign;
use Civi\Api4\CiviCase;
use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\Grant;
use Civi\Api4\IM;
use Civi\Api4\Mailing;
use Civi\Api4\MailingJob;
use Civi\Api4\OptionValue;
use Civi\Api4\Survey;

\Drupal::service('civicrm')->initialize();

/**
 * Reports one seeding step.
 */
$report = static function (string $label, int $created, int $existing = 0): void {
  printf(
    "  %-34s %s\n",
    $label,
    $created > 0 ? sprintf('created %d', $created) : sprintf('present (%d), skipped', $existing)
  );
};

/**
 * Returns contact IDs to hang sample records off, oldest first.
 */
$contacts = static function (int $limit, string $type = 'Individual'): array {
  return Contact::get(FALSE)
    ->addSelect('id')
    ->addWhere('contact_type', '=', $type)
    ->addWhere('is_deleted', '=', FALSE)
    ->addOrderBy('id', 'ASC')
    ->setLimit($limit)
    ->execute()
    ->column('id');
};

/**
 * Returns the option values of a group as name => value.
 */
$options = static function (string $group): array {
  $rows = OptionValue::get(FALSE)
    ->addSelect('name', 'value')
    ->addWhere('option_group_id:name', '=', $group)
    ->addWhere('is_active', '=', TRUE)
    ->execute();
  return array_column((array) $rows, 'value', 'name');
};

echo "Seeding CiviCRM fixture\n";

/**
 * Reports a step skipped because its component or extension is unavailable.
 */
$skip = static function (string $label, string $reason): void {
  printf("  %-34s skipped (%s)\n", $label, $reason);
};

/**
 * TRUE when a CiviCRM component (CiviCase, CiviCampaign, ...) is enabled.
 */
$componentOn = static fn(string $component): bool => \CRM_Core_Component::isEnabled($component);

/**
 * TRUE when a CiviCRM extension is installed and active, by key.
 */
$extensionOn = static fn(string $key): bool => \CRM_Extension_System::singleton()->getMapper()->isActiveModule($key);


if ($extensionOn('civigrant')) {
  // -- Grant types -----------------------------------------------------------
  // The civigrant extension ships the grant_type option group with no values, so
  // a live Grant could never be created on this site. Punch list A4.
  echo "\ngrant_type options\n";
  $grantTypes = $options('grant_type');
  if (!$grantTypes) {
    $weight = 0;
    foreach (['Emergency Assistance', 'Youth Program', 'Capital Improvement'] as $label) {
      OptionValue::create(FALSE)
        ->addValue('option_group_id:name', 'grant_type')
        ->addValue('label', $label)
        ->addValue('name', str_replace(' ', '_', $label))
        ->addValue('value', ++$weight)
        ->addValue('weight', $weight)
        ->addValue('is_active', TRUE)
        ->execute();
    }
    $grantTypes = $options('grant_type');
    $report('grant_type option values', count($grantTypes));
  }
  else {
    $report('grant_type option values', 0, count($grantTypes));
  }

  // -- Grants ----------------------------------------------------------------
  echo "\ncivicrm_grant\n";
  $existing = (int) Grant::get(FALSE)->selectRowCount()->execute()->countMatched();
  if ($existing === 0) {
    $grantStatus = $options('grant_status');
    $typeValues = array_values($grantTypes);
    $statusValues = array_values($grantStatus);
    $created = 0;
    foreach ($contacts(6) as $i => $cid) {
      Grant::create(FALSE)
        ->addValue('contact_id', $cid)
        ->addValue('grant_type_id', $typeValues[$i % count($typeValues)])
        ->addValue('status_id', $statusValues[$i % count($statusValues)])
        ->addValue('amount_total', 1000 * ($i + 1))
        ->addValue('amount_requested', 1000 * ($i + 1))
        ->addValue('currency', 'USD')
        ->addValue('application_received_date', sprintf('2026-0%d-14', ($i % 9) + 1))
        ->addValue('rationale', sprintf('Sample grant application %d.', $i + 1))
        ->execute();
      $created++;
    }
    $report('grants', $created);
  }
  else {
    $report('grants', 0, $existing);
  }

}
else {
  $skip('grant_type option values', 'civigrant extension is not installed');
  $skip('grants', 'civigrant extension is not installed');
}

if ($componentOn('CiviCampaign')) {
  // -- Campaigns -------------------------------------------------------------
  echo "\ncivicrm_campaign\n";
  $existing = (int) Campaign::get(FALSE)->selectRowCount()->execute()->countMatched();
  if ($existing === 0) {
    $types = array_values($options('campaign_type'));
    $statuses = array_values($options('campaign_status'));
    $created = 0;
    foreach (['Spring Appeal', 'Member Drive', 'Capital Campaign'] as $i => $title) {
      Campaign::create(FALSE)
        ->addValue('title', $title)
        ->addValue('name', strtolower(str_replace(' ', '_', $title)))
        ->addValue('description', sprintf('%s, seeded fixture data.', $title))
        ->addValue('campaign_type_id', $types[$i % count($types)])
        ->addValue('status_id', $statuses[$i % count($statuses)])
        ->addValue('start_date', sprintf('2026-0%d-01', $i + 1))
        ->addValue('end_date', sprintf('2026-1%d-01', $i))
        ->addValue('is_active', TRUE)
        ->execute();
      $created++;
    }
    $report('campaigns', $created);
  }
  else {
    $report('campaigns', 0, $existing);
  }

  // -- Surveys ---------------------------------------------------------------
  echo "\ncivicrm_survey\n";
  $existing = (int) Survey::get(FALSE)->selectRowCount()->execute()->countMatched();
  if ($existing === 0) {
    $activityTypes = $options('activity_type');
    $campaignIds = Campaign::get(FALSE)->addSelect('id')->execute()->column('id');
    $created = 0;
    $surveys = [
      ['Donor Satisfaction Survey', 'Survey'],
      ['Neighbourhood Petition', 'Petition'],
    ];
    foreach ($surveys as $i => [$title, $activityType]) {
      if (!isset($activityTypes[$activityType])) {
        continue;
      }
      Survey::create(FALSE)
        ->addValue('title', $title)
        ->addValue('activity_type_id', $activityTypes[$activityType])
        ->addValue('campaign_id', $campaignIds[$i] ?? NULL)
        ->addValue('instructions', 'Seeded fixture survey.')
        ->addValue('is_active', TRUE)
        ->addValue('is_default', $i === 0)
        ->execute();
      $created++;
    }
    $report('surveys', $created);
  }
  else {
    $report('surveys', 0, $existing);
  }

}
else {
  $skip('campaigns', 'CiviCampaign component is disabled');
  $skip('surveys', 'CiviCampaign component is disabled');
}

if ($componentOn('CiviCase')) {
  // -- Cases -----------------------------------------------------------------
  echo "\ncivicrm_case\n";
  $existing = (int) CiviCase::get(FALSE)->selectRowCount()->execute()->countMatched();
  if ($existing === 0) {
    $caseTypes = CaseType::get(FALSE)
      ->addSelect('id')
      ->addWhere('is_active', '=', TRUE)
      ->execute()
      ->column('id');
    $statuses = array_values($options('case_status'));
    $created = 0;
    foreach ($contacts(4) as $i => $cid) {
      CiviCase::create(FALSE)
        ->addValue('case_type_id', $caseTypes[$i % count($caseTypes)])
        ->addValue('contact_id', $cid)
        ->addValue('creator_id', $cid)
        ->addValue('subject', sprintf('Sample case %d', $i + 1))
        ->addValue('status_id', $statuses[$i % count($statuses)])
        ->addValue('start_date', sprintf('2026-0%d-05', $i + 1))
        ->execute();
      $created++;
    }
    $report('cases', $created);
  }
  else {
    $report('cases', 0, $existing);
  }

}
else {
  $skip('cases', 'CiviCase component is disabled');
}

// -- Instant messenger addresses -------------------------------------------
echo "\ncivicrm_im\n";
$existing = (int) IM::get(FALSE)->selectRowCount()->execute()->countMatched();
if ($existing === 0) {
  $providers = array_values($options('instant_messenger_service'));
  $created = 0;
  foreach ($contacts(8) as $i => $cid) {
    IM::create(FALSE)
      ->addValue('contact_id', $cid)
      ->addValue('name', sprintf('sample.user.%d', $i + 1))
      ->addValue('provider_id', $providers[$i % count($providers)])
      ->addValue('location_type_id', 1)
      ->addValue('is_primary', TRUE)
      ->execute();
    $created++;
  }
  $report('instant messenger records', $created);
}
else {
  $report('instant messenger records', 0, $existing);
}

// -- Mailings and mailing jobs ---------------------------------------------
echo "\ncivicrm_mailing / civicrm_mailing_job\n";
$existing = (int) Mailing::get(FALSE)->selectRowCount()->execute()->countMatched();
if ($existing === 0) {
  $author = $contacts(1)[0] ?? NULL;
  $mailingIds = [];
  foreach (['Spring Newsletter', 'Event Reminder', 'Annual Report'] as $i => $name) {
    $mailingIds[] = Mailing::create(FALSE)
      ->addValue('name', $name)
      ->addValue('subject', sprintf('%s - {contact.first_name}', $name))
      ->addValue('body_text', sprintf("%s\n\nSeeded fixture mailing.", $name))
      ->addValue('body_html', sprintf('<p>%s</p><p>Seeded fixture mailing.</p>', $name))
      ->addValue('created_id', $author)
      ->addValue('created_date', sprintf('2026-0%d-20 09:00:00', $i + 1))
      ->addValue('is_completed', $i === 0)
      ->execute()
      ->first()['id'];
  }
  $report('mailings', count($mailingIds));

  $jobs = 0;
  foreach ($mailingIds as $i => $mailingId) {
    MailingJob::create(FALSE)
      ->addValue('mailing_id', $mailingId)
      ->addValue('scheduled_date', sprintf('2026-0%d-21 09:00:00', $i + 1))
      ->addValue('start_date', $i === 0 ? '2026-01-21 09:05:00' : NULL)
      ->addValue('end_date', $i === 0 ? '2026-01-21 09:20:00' : NULL)
      ->addValue('status', $i === 0 ? 'Complete' : 'Scheduled')
      ->addValue('job_type', NULL)
      ->execute();
    $jobs++;
  }
  $report('mailing jobs', $jobs);
}
else {
  $report('mailings', 0, $existing);
  $report('mailing jobs', 0, (int) MailingJob::get(FALSE)->selectRowCount()->execute()->countMatched());
}

// -- Scheduled reminders ---------------------------------------------------
echo "\ncivicrm_action_schedule\n";
$existing = (int) ActionSchedule::get(FALSE)->selectRowCount()->execute()->countMatched();
if ($existing === 0) {
  $activityTypes = $options('activity_type');
  $created = 0;
  // mapping_id must be the key CRM_Core_BAO_ActionSchedule::getMappings() uses
  // -- a legacy integer for core's mappings -- not the mapping's name. API4
  // stores the name verbatim and CiviCRM then cannot resolve the mapping, so
  // the reminder never fires. This goes through Civi's API directly rather
  // than CE's gateway, so it does not get CE's adapter for that.
  //
  // @see docs/outstanding-punch-list.md B10
  $activityMapping = 1;
  foreach (\CRM_Core_BAO_ActionSchedule::getMappings() as $key => $mapping) {
    if ($mapping->getName() === 'activity_type') {
      $activityMapping = $key;
      break;
    }
  }
  $schedules = [
    ['Meeting reminder', $activityMapping, $activityTypes['Meeting'] ?? 1],
    ['Phone call follow up', $activityMapping, $activityTypes['Phone Call'] ?? 2],
  ];
  foreach ($schedules as $i => [$title, $mapping, $entityValue]) {
    ActionSchedule::create(FALSE)
      ->addValue('name', strtolower(str_replace(' ', '_', $title)))
      ->addValue('title', $title)
      ->addValue('mapping_id', $mapping)
      ->addValue('entity_value', $entityValue)
      ->addValue('start_action_offset', $i + 1)
      ->addValue('start_action_unit', 'day')
      ->addValue('start_action_condition', 'before')
      ->addValue('start_action_date', 'activity_date_time')
      ->addValue('subject', sprintf('%s: {activity.subject}', $title))
      ->addValue('body_html', sprintf('<p>%s</p>', $title))
      ->addValue('is_active', TRUE)
      ->execute();
    $created++;
  }
  $report('action schedules', $created);
}
else {
  $report('action schedules', 0, $existing);
}

// -- Recurring entities ----------------------------------------------------
// civicrm_recurring_entity records the link between a repeating parent and its
// generated children. API4 has no entity for it, so this goes through API3,
// which is what CiviCRM Entity itself falls back to for this type.
echo "\ncivicrm_recurring_entity\n";
$existing = (int) \CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_recurring_entity');
if ($existing === 0) {
  $eventIds = Event::get(FALSE)
    ->addSelect('id')
    ->addOrderBy('id', 'ASC')
    ->setLimit(4)
    ->execute()
    ->column('id');
  $created = 0;
  $parent = array_shift($eventIds);
  foreach ($eventIds as $childId) {
    civicrm_api3('RecurringEntity', 'create', [
      'parent_id' => $parent,
      'entity_id' => $childId,
      'entity_table' => 'civicrm_event',
      'mode' => 1,
    ]);
    $created++;
  }
  $report('recurring entity links', $created);
}
else {
  $report('recurring entity links', 0, $existing);
}

// -- Serialized fields -----------------------------------------------------
// Twenty-eight fields across thirteen entity types are stored serialized. The
// generated data leaves almost all of them single-valued or empty, and a
// single value hides the difference between the two APIs' shapes: a read
// parity pass over that data compares 'x' with 'x' and reports a match.
// Giving them real multi-values is what makes the comparison mean something.
echo "\nserialized fields\n";
$serialized = [
  ['Tag', ['id' => 1], ['used_for' => ['civicrm_contact', 'civicrm_activity']]],
  ['Group', ['id' => 2], ['group_type' => [1, 2]]],
  ['MembershipType', ['id' => 1], ['relationship_type_id' => [1, 2], 'relationship_direction' => ['a_b', 'b_a']]],
  ['ContributionPage', ['id' => 1], ['recur_frequency_unit' => ['month', 'year']]],
  ['Participant', ['id' => 1], ['role_id' => [1, 2]]],
  ['PaymentProcessor', ['id' => 1], ['accepted_credit_cards' => ['visa' => 'Visa', 'mc' => 'MasterCard']]],
  ['Mailing', ['id' => 1], ['template_options' => ['nonce' => 1]]],
];
$touched = 0;
foreach ($serialized as [$entity, $where, $values]) {
  try {
    $update = civicrm_api4($entity, 'update', [
      'checkPermissions' => FALSE,
      'where' => [['id', '=', $where['id']]],
      'values' => $values,
    ]);
    $touched += count((array) $update);
  }
  catch (\Throwable $throwable) {
    printf("  %-34s skipped: %s\n", $entity, $throwable->getMessage());
  }
}
$report('multi-valued serialized fields', $touched);

// Contact sub-types and communication preferences, which the generated data
// leaves unset on every contact.
$subTyped = (int) Contact::get(FALSE)
  ->selectRowCount()
  ->addWhere('contact_sub_type', 'IS NOT EMPTY')
  ->execute()
  ->countMatched();
if ($subTyped === 0) {
  $written = 0;
  foreach ($contacts(6) as $i => $cid) {
    Contact::update(FALSE)
      ->addWhere('id', '=', $cid)
      ->addValue('contact_sub_type', $i % 2 ? ['Student'] : ['Student', 'Staff'])
      ->addValue('preferred_communication_method', $i % 2 ? [1] : [1, 2])
      ->execute();
    $written++;
  }
  $report('contact sub-types', $written);
}
else {
  $report('contact sub-types', 0, $subTyped);
}

// Scheduled reminders with more than one entity value.
$multiSchedule = (int) \CRM_Core_DAO::singleValueQuery(
  "SELECT COUNT(*) FROM civicrm_action_schedule WHERE entity_value LIKE '%,%' OR entity_value LIKE '%\x01%'"
);
if ($multiSchedule === 0) {
  $scheduleId = (int) \CRM_Core_DAO::singleValueQuery('SELECT MIN(id) FROM civicrm_action_schedule');
  if ($scheduleId) {
    ActionSchedule::update(FALSE)
      ->addWhere('id', '=', $scheduleId)
      ->addValue('entity_value', [1, 2])
      ->addValue('entity_status', [1, 2])
      ->execute();
    $report('multi-value action schedule', 1);
  }
}
else {
  $report('multi-value action schedule', 0, $multiSchedule);
}

// -- Custom data -----------------------------------------------------------
// Two shapes matter to CiviCRM Entity and neither exists in the generated
// data: a multi-record group (punch list A3) and the reference/rich-text
// field types the Drupal field widgets special-case.
echo "\ncustom data\n";

$ensureGroup = static function (string $name, array $values, array $fields) use ($report): int {
  $group = CustomGroup::get(FALSE)
    ->addSelect('id')
    ->addWhere('name', '=', $name)
    ->execute()
    ->first();
  if ($group) {
    $report("custom group $name", 0, 1);
    return (int) $group['id'];
  }
  $id = (int) CustomGroup::create(FALSE)
    ->setValues(['name' => $name] + $values)
    ->execute()
    ->first()['id'];
  foreach ($fields as $field) {
    CustomField::create(FALSE)
      ->setValues(['custom_group_id' => $id] + $field)
      ->execute();
  }
  $report("custom group $name", 1 + count($fields));
  return $id;
};

// The multi-record group. CustomValue reads and writes route through
// Custom_<name> in API4 and through a repeated-record shape in API3, which is
// the divergence A3 asks to exercise against real rows.
$ensureGroup(
  'CeSampleMulti',
  [
    'title' => 'CE Sample Multi',
    'extends' => 'Contact',
    'is_multiple' => TRUE,
    'is_active' => TRUE,
    'style' => 'Tab',
  ],
  [
    [
      'name' => 'ce_multi_label',
      'label' => 'Label',
      'data_type' => 'String',
      'html_type' => 'Text',
      'is_active' => TRUE,
    ],
    [
      'name' => 'ce_multi_amount',
      'label' => 'Amount',
      'data_type' => 'Money',
      'html_type' => 'Text',
      'is_active' => TRUE,
    ],
    [
      'name' => 'ce_multi_when',
      'label' => 'When',
      'data_type' => 'Date',
      'html_type' => 'Select Date',
      'is_active' => TRUE,
    ],
  ]
);

// The single-record group the previous fixture carried, restored by name so
// the Drupal form and view displays have real fields to bind to again.
$ensureGroup(
  'CeSampleSingle',
  [
    'title' => 'CE Sample Single',
    'extends' => 'Contact',
    'is_multiple' => FALSE,
    'is_active' => TRUE,
    'style' => 'Inline',
  ],
  [
    [
      'name' => 'ce_text',
      'label' => 'Sample Text',
      'data_type' => 'String',
      'html_type' => 'Text',
      'is_active' => TRUE,
    ],
    [
      'name' => 'ce_rich_text',
      'label' => 'Sample Rich Text',
      'data_type' => 'Memo',
      'html_type' => 'RichTextEditor',
      'is_active' => TRUE,
    ],
    [
      'name' => 'ce_contact_ref',
      'label' => 'Sample Contact Reference',
      'data_type' => 'ContactReference',
      'html_type' => 'Autocomplete-Select',
      'is_active' => TRUE,
    ],
    [
      'name' => 'ce_entity_ref',
      'label' => 'Sample Entity Reference',
      'data_type' => 'EntityReference',
      'html_type' => 'Autocomplete-Select',
      'fk_entity' => 'Activity',
      'is_active' => TRUE,
    ],
  ]
);

// Custom values. API4 exposes a custom group as its own entity, so the writes
// go through Custom_CeSampleMulti and Custom_CeSampleSingle.
$targets = $contacts(10);
$multiRows = (int) civicrm_api4('Custom_CeSampleMulti', 'get', ['checkPermissions' => FALSE, 'select' => ['row_count']])->countMatched();
if ($multiRows === 0) {
  $written = 0;
  foreach (array_slice($targets, 0, 5) as $i => $cid) {
    // Three records per contact: the point of a multi-record group.
    foreach (range(1, 3) as $n) {
      civicrm_api4('Custom_CeSampleMulti', 'create', [
        'checkPermissions' => FALSE,
        'values' => [
          'entity_id' => $cid,
          'ce_multi_label' => sprintf('Contact %d record %d', $cid, $n),
          'ce_multi_amount' => 100 * $n,
          'ce_multi_when' => sprintf('2026-0%d-1%d', $n, $n),
        ],
      ]);
      $written++;
    }
  }
  $report('multi-record custom values', $written);
}
else {
  $report('multi-record custom values', 0, $multiRows);
}

// A single-record group is not its own API4 entity: its fields hang off the
// entity it extends, addressed as <group>.<field>. Only multi-record groups
// get a Custom_<name> entity of their own, which is the shape difference A3
// is about.
$singleRows = (int) Contact::get(FALSE)
  ->selectRowCount()
  ->addWhere('CeSampleSingle.ce_text', 'IS NOT EMPTY')
  ->execute()
  ->countMatched();
if ($singleRows === 0) {
  $activityId = Activity::get(FALSE)->addSelect('id')->setLimit(1)->execute()->first()['id'] ?? NULL;
  $written = 0;
  foreach (array_slice($targets, 0, 6) as $i => $cid) {
    Contact::update(FALSE)
      ->addWhere('id', '=', $cid)
      ->addValue('CeSampleSingle.ce_text', sprintf('Sample text for contact %d', $cid))
      ->addValue('CeSampleSingle.ce_rich_text', sprintf('<p>Rich text for contact <strong>%d</strong>.</p>', $cid))
      ->addValue('CeSampleSingle.ce_contact_ref', $targets[($i + 1) % count($targets)])
      ->addValue('CeSampleSingle.ce_entity_ref', $activityId)
      ->execute();
    $written++;
  }
  $report('single-record custom values', $written);
}
else {
  $report('single-record custom values', 0, $singleRows);
}

// The constituent group the generated data creates but never populates. Also
// single-record, so it too is written through Contact.
$constituentRows = (int) Contact::get(FALSE)
  ->selectRowCount()
  ->addWhere('constituent_information.Most_Important_Issue', 'IS NOT EMPTY')
  ->execute()
  ->countMatched();
if ($constituentRows === 0) {
  $issues = array_values($options('custom_most_important_issue'));
  $marital = array_values($options('custom_marital_status'));
  $written = 0;
  foreach ($contacts(20) as $i => $cid) {
    Contact::update(FALSE)
      ->addWhere('id', '=', $cid)
      ->addValue('constituent_information.Most_Important_Issue', $issues[$i % max(1, count($issues))] ?? NULL)
      ->addValue('constituent_information.Marital_Status', $marital[$i % max(1, count($marital))] ?? NULL)
      ->addValue('constituent_information.Marriage_Date', sprintf('19%d-06-15', 70 + ($i % 30)))
      ->execute();
    $written++;
  }
  $report('constituent custom values', $written);
}
else {
  $report('constituent custom values', 0, $constituentRows);
}

echo "\nDone.\n";
