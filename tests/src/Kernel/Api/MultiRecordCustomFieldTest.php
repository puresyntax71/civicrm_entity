<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\civicrm_entity\Plugin\Field\MultiRecordCustomFieldItemList;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests multi-record custom fields on the entity their group extends.
 *
 * API4 leaves a multi-record group off the entity it extends, so in
 * `api4_native` these fields were not base fields at all, and in `auto` they
 * were declared from API3 metadata but loaded empty. Both modes now list every
 * record's value, read-only. `api3` keeps 4.0.x's single value.
 *
 * @see docs/multi-record-custom-groups.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class MultiRecordCustomFieldTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The multi-record group's name.
   */
  private string $group = 'CeTestAwards';

  /**
   * The group's table.
   */
  private string $table;

  /**
   * Custom field IDs, keyed by field name within the group.
   *
   * @var array<string, int>
   */
  private array $fieldIds = [];

  /**
   * A contact with three records.
   */
  private int $contactId;

  /**
   * A contact with one record.
   */
  private int $otherContactId;

  /**
   * Record IDs of the first contact, in creation order.
   *
   * @var int[]
   */
  private array $recordIds = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->save();

    // Extends Individual rather than Contact: the group must still reach
    // civicrm_contact, as API4 folds the contact types into Contact.
    $group = CustomGroup::create(FALSE)
      ->addValue('name', $this->group)
      ->addValue('title', 'CE Test Awards')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->addValue('style', 'Tab')
      ->execute()
      ->first();
    $this->table = $group['table_name'];
    $fields = [
      'award' => ['data_type' => 'String', 'html_type' => 'Text'],
      'amount' => ['data_type' => 'Money', 'html_type' => 'Text'],
      'awarded_on' => ['data_type' => 'Date', 'html_type' => 'Select Date', 'date_format' => 'yy-mm-dd'],
      'level' => [
        'data_type' => 'String',
        'html_type' => 'Select',
        'option_values' => ['gold' => 'Gold', 'silver' => 'Silver'],
      ],
    ];
    foreach ($fields as $name => $values) {
      $this->fieldIds[$name] = (int) CustomField::create(FALSE)
        ->setValues($values + [
          'custom_group_id' => $group['id'],
          'name' => $name,
          'label' => ucfirst(str_replace('_', ' ', $name)),
        ])
        ->execute()
        ->first()['id'];
    }

    $this->contactId = $this->createContact('Three');
    $this->otherContactId = $this->createContact('One');
    // The second record has no amount and the third no award or date: an
    // empty value takes no delta. Left out rather than passed as NULL, which
    // CiviCRM stores as 0 for a Money field.
    foreach ([
      ['award' => 'First', 'amount' => 10.5, 'awarded_on' => '2026-01-02', 'level' => 'gold'],
      ['award' => 'Second', 'awarded_on' => '2026-02-03', 'level' => 'silver'],
      ['amount' => 30, 'level' => 'gold'],
    ] as $record) {
      $this->recordIds[] = $this->createRecord($this->contactId, $record);
    }
    $this->createRecord($this->otherContactId, [
      'award' => 'Only',
      'amount' => 5,
      'awarded_on' => '2026-05-06',
      'level' => 'silver',
    ]);

    $this->switchMode('auto');
  }

  /**
   * The definitions follow the mode, and native keeps the 4.0.x names.
   */
  public function testDefinitionsFollowTheMode(): void {
    foreach (['api3', 'auto', 'api4_native'] as $mode) {
      $this->switchMode($mode);
      $definitions = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('civicrm_contact');
      $viewsData = $this->container->get('views.views_data')->get($this->table);

      foreach ($this->fieldIds as $key => $id) {
        $name = 'custom_' . $id;
        $label = "$mode: $key";
        $this->assertArrayHasKey($name, $definitions, $label);
        $definition = $definitions[$name];
        $this->assertNotEmpty($definition->getSetting('civicrm_entity_field_metadata'), $label);
        // The Views handler on the group's table names the base field, so a
        // View built on 4.0.x resolves in every mode.
        $this->assertSame($name, $viewsData[$definition->getSetting('civicrm_entity_field_metadata')['column_name']]['entity field'] ?? NULL, $label);

        if ($mode === 'api3') {
          $this->assertSame(1, $definition->getCardinality(), $label);
          $this->assertFalse($definition->isComputed(), $label);
          $this->assertNull($definition->getSetting('civicrm_entity_multi_record_group'), $label);
          continue;
        }
        $this->assertTrue($definition->isComputed(), $label);
        $this->assertTrue($definition->hasCustomStorage(), $label);
        $this->assertTrue($definition->isReadOnly(), $label);
        $this->assertFalse($definition->isRequired(), $label);
        $this->assertSame(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED, $definition->getCardinality(), $label);
        $this->assertSame([], $definition->getDisplayOptions('form'), $label);
        $this->assertFalse($definition->isDisplayConfigurable('form'), $label);
        $this->assertTrue($definition->isDisplayConfigurable('view'), $label);
        $this->assertSame(MultiRecordCustomFieldItemList::class, $definition->getClass(), $label);
        $this->assertSame($this->group, $definition->getSetting('civicrm_entity_multi_record_group'), $label);
      }
    }

    // Native lists them as fields of its own, so a switch from a
    // compatibility mode renames nothing and orphans nothing.
    $names = $this->container->get('civicrm_entity.api4_client')->getNativeFieldNames('contact');
    $renames = $this->container->get('civicrm_entity.config_rewriter')->getRenameMap('auto', 'api4_native')['civicrm_contact'] ?? [];
    $levelName = 'custom_' . $this->fieldIds['level'];
    foreach ($this->fieldIds as $id) {
      $this->assertContains('custom_' . $id, $names);
      $this->assertArrayNotHasKey('custom_' . $id, $renames);
    }

    // Options come from the group's own API4 entity in native.
    $this->assertSame('list_string', $definitions[$levelName]->getType());
    $options = $this->container->get('civicrm_entity.api')->getOptions('contact', $levelName);
    $this->assertSame('Gold', $options['gold'] ?? NULL);
    $this->assertSame('Silver', $options['silver'] ?? NULL);
  }

  /**
   * Every record's value is listed, in record order, in auto and native.
   */
  public function testValuesListEveryRecordInOrder(): void {
    foreach (['auto', 'api4_native'] as $mode) {
      $this->switchMode($mode);
      $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
      $contacts = $storage->loadMultiple([$this->contactId, $this->otherContactId]);

      $contact = $contacts[$this->contactId];
      $this->assertSame(['First', 'Second'], $this->values($contact, 'award'), $mode);
      $this->assertEquals([10.5, 30.0], array_map('floatval', $this->values($contact, 'amount')), $mode);
      // A date without a time is not moved between timezones.
      $this->assertSame(['2026-01-02', '2026-02-03'], $this->values($contact, 'awarded_on'), $mode);
      $this->assertSame(['gold', 'silver', 'gold'], $this->values($contact, 'level'), $mode);
      $this->assertSame(['Only'], $this->values($contacts[$this->otherContactId], 'award'), $mode);

      // An entity that did not come through the storage's load computes its
      // own values.
      $detached = $storage->create(['id' => $this->contactId, 'contact_type' => 'Individual']);
      $this->assertSame([], $this->values($detached, 'award'), "$mode: a new entity has no records");
      $detached = $storage->create(['id' => $this->contactId, 'contact_type' => 'Individual']);
      $detached->enforceIsNew(FALSE);
      $this->assertSame(['First', 'Second'], $this->values($detached, 'award'), $mode);

      // The API4 join used to return one contact row per record, and
      // getSingle() then found none.
      $single = $this->container->get('civicrm_entity.api')->getSingle('Contact', [
        'id' => $this->contactId,
        'return' => ['id', 'custom_' . $this->fieldIds['award']],
      ]);
      $this->assertEquals($this->contactId, $single['id'] ?? NULL, $mode);
    }
  }

  /**
   * A record written in CiviCRM reaches a cached entity.
   */
  public function testRecordChangesReachCachedEntities(): void {
    $this->switchMode('api4_native');
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
    $this->assertSame(['First', 'Second'], $this->values($storage->load($this->contactId), 'award'));
    $this->assertNotFalse($this->container->get('cache.civicrm_entity')->get('values:civicrm_contact:' . $this->contactId));

    $this->createRecord($this->contactId, ['award' => 'Fourth']);
    $this->clearStaticEntityCache();
    $this->assertSame(['First', 'Second', 'Fourth'], $this->values($storage->load($this->contactId), 'award'), 'create');

    CustomValue::update($this->group, FALSE)
      ->addWhere('id', '=', $this->recordIds[0])
      ->addValue('award', 'First, revised')
      ->execute();
    $this->clearStaticEntityCache();
    $this->assertSame(['First, revised', 'Second', 'Fourth'], $this->values($storage->load($this->contactId), 'award'), 'update');

    CustomValue::delete($this->group, FALSE)
      ->addWhere('id', '=', $this->recordIds[1])
      ->execute();
    $this->clearStaticEntityCache();
    $this->assertSame(['First, revised', 'Fourth'], $this->values($storage->load($this->contactId), 'award'), 'delete');
  }

  /**
   * Saving the entity never writes its records, in auto and native.
   */
  public function testSavingTheEntityLeavesRecordsAlone(): void {
    foreach (['auto', 'api4_native'] as $mode) {
      $this->switchMode($mode);
      $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
      $before = $this->recordsOf($this->contactId);

      $contact = $storage->load($this->contactId);
      $contact->set('first_name', 'Saved in ' . $mode);
      $contact->save();

      $contact = $storage->loadUnchanged($this->contactId);
      $contact->set('custom_' . $this->fieldIds['award'], ['Injected']);
      $contact->save();

      $this->assertSame($before, $this->recordsOf($this->contactId), $mode);
      $this->assertSame('Saved in ' . $mode, $storage->loadUnchanged($this->contactId)->get('first_name')->value, $mode);
    }
  }

  /**
   * CustomValue reads come back in API3's shape in every mode.
   *
   * Values are keyed by record ID, with `latest` and `entity_id` beside them.
   * The Views field handler finds a joined row's record by that key; the API4
   * adapter used to number the values from 0.
   */
  public function testCustomValueShapeMatchesApi3(): void {
    $params = [
      'entity_id' => $this->contactId,
      'return' => ['custom_' . $this->fieldIds['award']],
      'entity_table' => 'civicrm_contact',
    ];
    $baseline = NULL;
    foreach (['api3', 'auto', 'api4_native'] as $mode) {
      $this->switchMode($mode);
      $api = $this->container->get('civicrm_entity.api');
      $result = [
        'keyed' => $api->get('CustomValue', $params),
        'sequential' => $api->get('CustomValue', ['sequential' => 1] + $params),
      ];
      if ($baseline === NULL) {
        $baseline = $result;
        $row = $baseline['keyed'][$this->fieldIds['award']];
        $this->assertEquals('First', $row[$this->recordIds[0]]);
        continue;
      }
      // API3 spells IDs as strings and an empty value as NULL or ''.
      $this->assertEquals($baseline, $result, $mode);
    }
  }

  /**
   * In api3 a save still adds a record, as it did on 4.0.x.
   *
   * API3 loads one record's values, and the save sends them back as plain
   * custom_N, which CiviCRM stores as a new record for a multi-record group.
   * Kept by decision: api3 stays 4.0.x. This test records the behaviour so a
   * change to it is noticed, not because it is wanted.
   *
   * @see docs/multi-record-custom-groups.md
   */
  public function testApi3SaveStillAddsRecord(): void {
    $this->switchMode('api3');
    $before = count($this->recordsOf($this->contactId));

    $this->container->get('entity_type.manager')->getStorage('civicrm_contact')
      ->load($this->contactId)
      ->save();

    $this->assertSame($before + 1, count($this->recordsOf($this->contactId)));
  }

  /**
   * Switches the backend mode and drops everything derived from it.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    // The storage handlers keep a table mapping built from the previous
    // mode's fields; a real mode switch rebuilds them with the container.
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('views.views_data')->clear();
    $this->clearStaticEntityCache();
  }

  /**
   * Empties the static entity cache, leaving the persistent one in place.
   */
  private function clearStaticEntityCache(): void {
    $this->container->get('entity.memory_cache')->deleteAll();
  }

  /**
   * The main property of each item of a multi-record field.
   */
  private function values(object $entity, string $field): array {
    return array_column($entity->get('custom_' . $this->fieldIds[$field])->getValue(), 'value');
  }

  /**
   * The records of a contact, as CiviCRM stores them.
   */
  private function recordsOf(int $contactId): array {
    return CustomValue::get($this->group, FALSE)
      ->addWhere('entity_id', '=', $contactId)
      ->addOrderBy('id')
      ->execute()
      ->getArrayCopy();
  }

  /**
   * Creates one record of the group.
   */
  private function createRecord(int $contactId, array $values): int {
    return (int) CustomValue::create($this->group, FALSE)
      ->setValues(['entity_id' => $contactId] + $values)
      ->execute()
      ->first()['id'];
  }

  /**
   * Creates an Individual through API4.
   */
  private function createContact(string $firstName): int {
    return (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', $firstName)
      ->addValue('last_name', 'Awardee')
      ->execute()
      ->first()['id'];
  }

}
