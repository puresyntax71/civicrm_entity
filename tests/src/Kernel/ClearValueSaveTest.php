<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Civi\Api4\OptionValue;
use Drupal\civicrm_entity\CustomRecord\CustomRecordTypeRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that emptying a field and saving clears it in CiviCRM.
 *
 * An empty field was left out of the request, so CiviCRM kept the old value:
 * emptying a text, number or date field, unchecking every checkbox or
 * deselecting every option of a multi-select changed nothing (punch list
 * J13). A field emptied since the entity was loaded is now sent as a clear;
 * one that was empty already is still left out. CiviCRM stores an empty
 * multi-value Country or StateProvince field as the list [0] (CRM-3415), so
 * through API4 those are cleared with a list of one empty item. API3 has no
 * value that clears them: it stores [0] for an empty one, then refuses the 0
 * on the next save. There they keep their values, as in 4.0.x.
 *
 * A value its form could not have shown is not cleared either: here an
 * option disabled since it was stored. A form submits it empty although
 * nobody emptied it.
 *
 * An Autocomplete-Select field with an option list is a list field in `api3`
 * and `auto`. API4 loads no options for it, so `auto` offered none and could
 * not clear it (punch list J33); its options now come from its option group.
 *
 * @see \Drupal\civicrm_entity\Entity\CivicrmEntity::civicrmApiNormalize()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ClearValueSaveTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The single-record group's fields: data type, HTML type, serialize.
   */
  private const FIELDS = [
    'text' => ['String', 'Text', 0],
    'number' => ['Int', 'Text', 0],
    'day' => ['Date', 'Select Date', 0],
    'boxes' => ['String', 'CheckBox', 1],
    'picks' => ['String', 'Select', 1],
    'country' => ['Country', 'Select', 0],
    'countries' => ['Country', 'Select', 1],
    'states' => ['StateProvince', 'Select', 1],
    'person' => ['ContactReference', 'Autocomplete-Select', 0],
    'cause' => ['String', 'Autocomplete-Select', 0],
    'keep' => ['String', 'Text', 0],
    'retired' => ['String', 'Select', 0],
  ];

  /**
   * Each custom field's `custom_N`, keyed by group and field name.
   *
   * @var array<string, array<string, string>>
   */
  private array $custom = [];

  /**
   * The contact under test.
   */
  private int $contactId;

  /**
   * Another contact, the contact reference's target.
   */
  private int $otherId;

  /**
   * The contact's education record.
   */
  private int $recordId;

  /**
   * Every backend mode.
   */
  public static function modeProvider(): array {
    return [
      'api3' => ['api3'],
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();

    $this->createGroup('CeClears', FALSE, self::FIELDS);
    $this->createGroup('CeClearRecords', TRUE, [
      'school' => ['String', 'Text', 0],
      'honors' => ['String', 'CheckBox', 1],
      'finished' => ['Date', 'Select Date', 0],
    ]);

    $this->otherId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Other')
      ->execute()
      ->first()['id'];
    $this->contactId = (int) Contact::create(FALSE)
      ->setValues([
        'contact_type' => 'Individual',
        'first_name' => 'Clear',
        'middle_name' => 'Middle',
        'last_name' => 'Me',
        'job_title' => 'Tester',
        'birth_date' => '1990-05-15',
        'preferred_communication_method' => [1, 2],
        'CeClears.text' => 'Words',
        'CeClears.number' => 7,
        'CeClears.day' => '2026-01-15',
        'CeClears.boxes' => ['gold', 'silver'],
        'CeClears.picks' => ['gold'],
        'CeClears.country' => 1228,
        'CeClears.countries' => [1228, 1039],
        'CeClears.states' => [1004, 1031],
        'CeClears.person' => $this->otherId,
        'CeClears.cause' => 'silver',
        'CeClears.keep' => 'Kept',
        'CeClears.retired' => 'gold',
      ])
      ->execute()
      ->first()['id'];
    // The contact holds an option no longer offered, which no form can show.
    OptionValue::update(FALSE)
      ->addWhere('option_group_id', '=', CustomField::get(FALSE)->addSelect('option_group_id')->addWhere('name', '=', 'retired')->execute()->first()['option_group_id'])
      ->addWhere('value', '=', 'gold')
      ->addValue('is_active', FALSE)
      ->execute();
    $this->recordId = (int) CustomValue::create('CeClearRecords', FALSE)
      ->setValues([
        'entity_id' => $this->contactId,
        'school' => 'Academy',
        'honors' => ['gold'],
        'finished' => '2020-06-01',
      ])
      ->execute()
      ->first()['id'];
  }

  /**
   * Emptied core and custom fields are cleared; untouched ones are kept.
   */
  #[DataProvider('modeProvider')]
  public function testContactFieldsClear(string $mode): void {
    $this->switchMode($mode);
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');

    // An entity built with the ID of an existing one and marked as existing,
    // so saved as an update, holds only what its caller set: it updates those
    // fields and clears nothing, as in 4.0.x.
    $partial = $storage->create([
      'id' => $this->contactId,
      'contact_type' => 'Individual',
      'job_title' => 'Partial',
    ]);
    $partial->enforceIsNew(FALSE);
    $partial->save();
    $partial = Contact::get(FALSE)
      ->addSelect('job_title', 'middle_name', 'birth_date', 'CeClears.text')
      ->addWhere('id', '=', $this->contactId)
      ->execute()
      ->first();
    $this->assertSame(
      ['Partial', 'Middle', '1990-05-15', 'Words'],
      [$partial['job_title'], $partial['middle_name'], $partial['birth_date'], $partial['CeClears.text']],
      "A partial entity updates its own fields in $mode",
    );
    $storage->resetCache([$this->contactId]);

    $contact = $storage->load($this->contactId);
    foreach (['middle_name', 'job_title', 'birth_date', 'preferred_communication_method'] as $field) {
      $this->assertFalse($contact->get($field)->isEmpty(), "$field is loaded in $mode");
      $contact->set($field, NULL);
    }
    foreach (array_keys(self::FIELDS) as $name) {
      if ($name !== 'keep') {
        $this->assertFalse($contact->get($this->custom['CeClears'][$name])->isEmpty(), "CeClears.$name is loaded in $mode");
        $contact->set($this->custom['CeClears'][$name], NULL);
      }
    }
    $contact->save();

    $stored = Contact::get(FALSE)
      ->addSelect('first_name', 'last_name', 'middle_name', 'job_title', 'birth_date', 'preferred_communication_method', 'CeClears.*')
      ->addWhere('id', '=', $this->contactId)
      ->execute()
      ->first();
    foreach (['middle_name', 'job_title', 'birth_date', 'preferred_communication_method'] as $field) {
      $this->assertEmpty($stored[$field], "$field is cleared in $mode: " . var_export($stored[$field], TRUE));
    }
    foreach (array_keys(self::FIELDS) as $name) {
      if ($name === 'retired') {
        $this->assertSame('gold', $stored['CeClears.retired'], "CeClears.retired keeps a value no form could show in $mode");
      }
      elseif ($mode === 'api3' && in_array($name, ['countries', 'states'], TRUE)) {
        $this->assertSame($name === 'countries' ? [1228, 1039] : [1004, 1031], $stored["CeClears.$name"], "CeClears.$name keeps its value in api3, which cannot clear it");
      }
      elseif ($name !== 'keep') {
        $this->assertEmpty($stored["CeClears.$name"], "CeClears.$name is cleared in $mode: " . var_export($stored["CeClears.$name"], TRUE));
      }
    }
    $this->assertSame(['Clear', 'Me', 'Kept'], [$stored['first_name'], $stored['last_name'], $stored['CeClears.keep']], "Untouched fields are kept in $mode");

    // Saved again, nothing changes: an empty field that was empty is left out.
    $storage->resetCache([$this->contactId]);
    $storage->load($this->contactId)->save();
    $again = Contact::get(FALSE)->addSelect('first_name', 'CeClears.keep')->addWhere('id', '=', $this->contactId)->execute()->first();
    $this->assertSame(['Clear', 'Kept'], [$again['first_name'], $again['CeClears.keep']]);
  }

  /**
   * An Autocomplete-Select field offers its option group's active values.
   */
  #[DataProvider('modeProvider')]
  public function testAutocompleteSelectOptions(string $mode): void {
    $this->switchMode($mode);
    $options = $this->container->get('civicrm_entity.api')->getOptions('Contact', $this->custom['CeClears']['cause']);
    $this->assertSame(['gold' => 'Gold', 'silver' => 'Silver'], $options, "Options in $mode");
  }

  /**
   * A record's emptied fields are cleared.
   */
  #[DataProvider('recordModeProvider')]
  public function testRecordFieldsClear(string $mode): void {
    $this->switchMode($mode);
    $type = CustomRecordTypeRegistry::typeIdForName('CeClearRecords');
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $record = $storage->load($this->recordId);
    $this->assertNotNull($record, "The record loads in $mode");
    foreach (['school', 'honors', 'finished'] as $name) {
      $this->assertFalse($record->get($this->custom['CeClearRecords'][$name])->isEmpty(), "$name is loaded in $mode");
      if ($name !== 'school') {
        $record->set($this->custom['CeClearRecords'][$name], NULL);
      }
    }
    $record->save();

    $stored = CustomValue::get('CeClearRecords', FALSE)->addWhere('id', '=', $record->id())->execute()->first();
    $this->assertSame('Academy', $stored['school'], "The untouched field is kept in $mode");
    $this->assertEmpty($stored['honors'], "honors is cleared in $mode: " . var_export($stored['honors'], TRUE));
    $this->assertEmpty($stored['finished'], "finished is cleared in $mode: " . var_export($stored['finished'], TRUE));
  }

  /**
   * The modes that have record types.
   */
  public static function recordModeProvider(): array {
    return [
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * In api3 an emptied multi-record field changes no record.
   *
   * There a multi-record field holds one record's value, and a save sends it
   * back as a new record (punch list I3, kept). Clears sent the same way
   * would add an empty one. Every field of the group is emptied, so that I3
   * itself sends nothing.
   */
  public function testApi3MultiRecordFieldIsNotCleared(): void {
    $this->switchMode('api3');
    $records = fn () => CustomValue::get('CeClearRecords', FALSE)->addSelect('school')->addWhere('entity_id', '=', $this->contactId)->execute()->column('school');
    $this->assertSame(['Academy'], $records());
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
    $contact = $storage->load($this->contactId);
    foreach ($this->custom['CeClearRecords'] as $name => $field) {
      $this->assertFalse($contact->get($field)->isEmpty(), "The multi-record field $name is loaded in api3.");
      $contact->set($field, NULL);
    }
    $contact->save();
    $this->assertSame(['Academy'], $records());
  }

  /**
   * Creates a custom group extending individuals, and its fields.
   */
  private function createGroup(string $name, bool $multiple, array $fields): void {
    $groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', $name)
      ->addValue('title', $name)
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', $multiple)
      ->execute()
      ->first()['id'];
    foreach ($fields as $field => [$dataType, $htmlType, $serialize]) {
      $values = [
        'custom_group_id' => $groupId,
        'name' => $field,
        'label' => ucfirst($field),
        'data_type' => $dataType,
        'html_type' => $htmlType,
        'serialize' => $serialize,
      ];
      if ($dataType === 'String' && in_array($htmlType, ['Select', 'CheckBox', 'Autocomplete-Select'], TRUE)) {
        $values['option_values'] = ['gold' => 'Gold', 'silver' => 'Silver'];
      }
      $this->custom[$name][$field] = 'custom_' . CustomField::create(FALSE)->setValues($values)->execute()->first()['id'];
    }
  }

  /**
   * Selects a backend mode and forgets what the previous one built.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity.memory_cache')->deleteAll();
  }

}
