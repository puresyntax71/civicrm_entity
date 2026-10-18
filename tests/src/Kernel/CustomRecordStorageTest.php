<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\ContactType;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests records of multi-record custom groups through Drupal's entity API.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordStorageTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type with one field of each kind.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * Custom field names of the Honours group, `custom_N` keyed by name.
   *
   * @var array<string, string>
   */
  private array $fields = [];

  /**
   * An Individual.
   */
  private int $contactId;

  /**
   * Another Individual.
   */
  private int $otherContactId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // West of UTC, where a date-only value used to move back a day on save.
    date_default_timezone_set('America/Denver');
    $this->config('system.date')->set('timezone.default', 'America/Denver')->save();
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->save();

    ContactType::create(FALSE)
      ->addValue('name', 'Student')
      ->addValue('label', 'Student')
      ->addValue('parent_id:name', 'Individual')
      ->execute();

    $honours = $this->createGroup('CeTestHonours', 'Individual');
    foreach ([
      'title' => ['data_type' => 'String', 'html_type' => 'Text'],
      'amount' => ['data_type' => 'Money', 'html_type' => 'Text'],
      'awarded_on' => ['data_type' => 'Date', 'html_type' => 'Select Date', 'date_format' => 'yy-mm-dd'],
      'level' => [
        'data_type' => 'String',
        'html_type' => 'Select',
        'option_values' => ['gold' => 'Gold', 'silver' => 'Silver'],
      ],
      'sponsor' => ['data_type' => 'ContactReference', 'html_type' => 'Autocomplete-Select'],
    ] as $name => $values) {
      $this->fields[$name] = 'custom_' . $this->createField($honours, $name, $values);
    }
    $limited = $this->createGroup('CeTestLimited', 'Contact', ['max_multiple' => 2]);
    $this->createField($limited, 'note', ['data_type' => 'String', 'html_type' => 'Text']);
    $students = $this->createGroup('CeTestStudents', 'Individual', ['extends_entity_column_value' => ['Student']]);
    $this->createField($students, 'school', ['data_type' => 'String', 'html_type' => 'Text']);

    $this->contactId = $this->createContact('Individual', 'Honoured');
    $this->otherContactId = $this->createContact('Individual', 'Other');

    // Validation runs as the current user, and a record's parent must be a
    // contact they may view, as in the record's form.
    $this->installEntitySchema('user');
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser(['view all contacts']));
  }

  /**
   * The modes that have record types.
   */
  public static function modeProvider(): array {
    return [
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * A record is created, read, updated and deleted with its values intact.
   */
  #[DataProvider('modeProvider')]
  public function testRecordRoundTrip(string $mode): void {
    $this->switchMode($mode);
    $storage = $this->storage(self::TYPE);
    $record = $storage->create([
      'entity_id' => $this->contactId,
      $this->fields['title'] => 'Medal',
      $this->fields['amount'] => '12.50',
      $this->fields['awarded_on'] => '2026-07-04',
      $this->fields['level'] => 'gold',
      $this->fields['sponsor'] => $this->otherContactId,
    ]);
    $this->assertCount(0, $record->validate());
    $record->save();
    $id = (int) $record->id();
    $this->assertGreaterThan(0, $id);

    $stored = $this->recordOf('CeTestHonours', $id);
    $this->assertSame($this->contactId, (int) $stored['entity_id']);
    $this->assertSame('Medal', $stored['title']);
    $this->assertEquals(12.5, $stored['amount']);
    $this->assertSame('2026-07-04', $stored['awarded_on']);
    $this->assertSame('gold', $stored['level']);
    $this->assertSame($this->otherContactId, (int) $stored['sponsor']);

    $this->clearStaticCache();
    $loaded = $storage->load($id);
    $this->assertSame('CE Test Honours #' . $id, (string) $loaded->label());
    $this->assertSame('Medal', $loaded->get($this->fields['title'])->value);
    $this->assertSame('2026-07-04', $loaded->get($this->fields['awarded_on'])->value);
    $this->assertSame('gold', $loaded->get($this->fields['level'])->value);
    $this->assertSame($this->otherContactId, (int) $loaded->get($this->fields['sponsor'])->target_id);
    $this->assertSame($this->contactId, (int) $loaded->get('entity_id')->target_id);

    // An unchanged save leaves the record as it was, the date included.
    $loaded->save();
    $this->assertSame('2026-07-04', $this->recordOf('CeTestHonours', $id)['awarded_on']);

    $loaded->set($this->fields['title'], 'Gold medal');
    $loaded->save();
    $this->assertSame('Gold medal', $this->recordOf('CeTestHonours', $id)['title']);

    $loaded->delete();
    $this->assertNull($this->recordOf('CeTestHonours', $id));
    $this->clearStaticCache();
    $this->assertNull($storage->load($id));
  }

  /**
   * A parent cannot take more records than the group allows.
   */
  public function testRecordLimit(): void {
    $this->switchMode('api4_native');
    $storage = $this->storage('civicrm_cv_cetestlimited');
    foreach ([1, 2] as $n) {
      $record = $storage->create(['entity_id' => $this->contactId]);
      $record->set($this->customName('CeTestLimited', 'note'), "Note $n");
      $this->assertCount(0, $record->validate(), "Record $n");
      $record->save();
    }
    $third = $storage->create(['entity_id' => $this->contactId]);
    $violations = $third->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('entity_id', $violations[0]->getPropertyPath());
    $this->assertStringContainsString('the most the group allows', (string) $violations[0]->getMessage());

    // Another parent has room.
    $this->assertCount(0, $storage->create(['entity_id' => $this->otherContactId])->validate());
  }

  /**
   * A record's parent must be of the kind and sub-type its group extends.
   */
  public function testParentMustMatchTheGroup(): void {
    $this->switchMode('auto');
    $student = $this->createContact('Individual', 'Studious', ['Student']);
    $organization = $this->createContact('Organization', 'Acme');
    $storage = $this->storage('civicrm_cv_ceteststudents');

    $this->assertCount(0, $storage->create(['entity_id' => $student])->validate());
    foreach (['a plain individual' => $this->contactId, 'an organization' => $organization] as $label => $parent) {
      $violations = $storage->create(['entity_id' => $parent])->validate();
      $this->assertCount(1, $violations, $label);
      $this->assertStringContainsString('does not apply to', (string) $violations[0]->getMessage(), $label);
    }

    // A group extending Individual refuses an organization too.
    $violations = $this->storage(self::TYPE)->create(['entity_id' => $organization])->validate();
    $this->assertCount(1, $violations);
  }

  /**
   * A record stays with the parent it was created for.
   */
  public function testParentCannotChange(): void {
    $this->switchMode('api4_native');
    $record = $this->storage(self::TYPE)->create(['entity_id' => $this->contactId, $this->fields['title'] => 'Kept']);
    $record->save();

    $record->set('entity_id', $this->otherContactId);
    $violations = $record->validate();
    $this->assertCount(1, $violations);
    $this->assertStringContainsString('cannot be moved', (string) $violations[0]->getMessage());
  }

  /**
   * Changes made in CiviCRM reach records Drupal has cached.
   */
  #[DataProvider('modeProvider')]
  public function testCiviCrmChangesReachCachedRecords(string $mode): void {
    $this->switchMode($mode);
    $storage = $this->storage(self::TYPE);
    $first = $this->createRecord($this->contactId, 'First');
    $second = $this->createRecord($this->contactId, 'Second');
    // Stays, so the parent always has a record left.
    $this->createRecord($this->contactId, 'Third');
    $this->assertSame('First', $storage->load($first)->get($this->fields['title'])->value);
    $this->assertSame('Second', $storage->load($second)->get($this->fields['title'])->value);

    CustomValue::update('CeTestHonours', FALSE)->addWhere('id', '=', $first)->addValue('title', 'Edited')->execute();
    $this->clearStaticCache();
    $this->assertSame('Edited', $storage->load($first)->get($this->fields['title'])->value, 'An API4 update');

    CustomValue::delete('CeTestHonours', FALSE)->addWhere('id', '=', $first)->execute();
    $this->clearStaticCache();
    $this->assertNull($storage->load($first), 'An API4 delete');

    // CiviCRM's own screens delete without naming the record to any hook but
    // hook_civicrm_custom, after the row is gone. Cached again first: the
    // writes above have discarded it.
    $this->clearStaticCache();
    $this->assertSame('Second', $storage->load($second)->get($this->fields['title'])->value);
    $groupId = (int) CustomGroup::get(FALSE)->addWhere('name', '=', 'CeTestHonours')->execute()->first()['id'];
    \CRM_Core_BAO_CustomValue::deleteCustomValue($second, $groupId);
    $this->clearStaticCache();
    $this->assertNull($storage->load($second), 'A delete from CiviCRM\'s screens');
  }

  /**
   * Records are found by their parent and their fields.
   */
  public function testEntityQueries(): void {
    $this->switchMode('api4_native');
    $first = $this->createRecord($this->contactId, 'Bronze');
    $second = $this->createRecord($this->contactId, 'Amber');
    $other = $this->createRecord($this->otherContactId, 'Amber');

    $query = fn() => $this->storage(self::TYPE)->getQuery()->accessCheck(FALSE);
    $this->assertSame([$first, $second], array_map('intval', array_values($query()->condition('entity_id', $this->contactId)->sort('id')->execute())));
    $this->assertSame([$second, $other], array_map('intval', array_values($query()->condition($this->fields['title'], 'Amber')->sort('id')->execute())));
    $this->assertSame(3, (int) $query()->count()->execute());
  }

  /**
   * An entity storage.
   */
  private function storage(string $entityTypeId): object {
    return $this->container->get('entity_type.manager')->getStorage($entityTypeId);
  }

  /**
   * A group's field as `custom_N`.
   */
  private function customName(string $group, string $field): string {
    return 'custom_' . CustomField::get(FALSE)
      ->addWhere('custom_group_id.name', '=', $group)
      ->addWhere('name', '=', $field)
      ->execute()
      ->first()['id'];
  }

  /**
   * A record as CiviCRM stores it, or NULL.
   */
  private function recordOf(string $group, int $id): ?array {
    return CustomValue::get($group, FALSE)->addWhere('id', '=', $id)->execute()->first();
  }

  /**
   * Creates an Honours record through API4.
   */
  private function createRecord(int $contactId, string $title): int {
    return (int) CustomValue::create('CeTestHonours', FALSE)
      ->setValues(['entity_id' => $contactId, 'title' => $title])
      ->execute()
      ->first()['id'];
  }

  /**
   * Empties the static entity cache, leaving the persistent one in place.
   */
  private function clearStaticCache(): void {
    $this->container->get('entity.memory_cache')->deleteAll();
  }

  /**
   * Selects a backend mode and forgets the definitions the last one built.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->clearStaticCache();
  }

  /**
   * Creates a multi-record custom group.
   */
  private function createGroup(string $name, string $extends, array $values = []): int {
    return (int) CustomGroup::create(FALSE)
      ->setValues($values + [
        'name' => $name,
        'title' => str_replace('CeTest', 'CE Test ', $name),
        'extends' => $extends,
        'is_multiple' => TRUE,
        'style' => 'Tab',
      ])
      ->execute()
      ->first()['id'];
  }

  /**
   * Creates a field of a custom group.
   */
  private function createField(int $groupId, string $name, array $values): int {
    return (int) CustomField::create(FALSE)
      ->setValues($values + [
        'custom_group_id' => $groupId,
        'name' => $name,
        'label' => ucfirst(str_replace('_', ' ', $name)),
      ])
      ->execute()
      ->first()['id'];
  }

  /**
   * Creates a contact through API4.
   */
  private function createContact(string $type, string $name, array $subTypes = []): int {
    $values = ['contact_type' => $type];
    $values += $type === 'Organization'
      ? ['organization_name' => $name]
      : ['first_name' => $name, 'last_name' => 'Tester'];
    if ($subTypes) {
      $values['contact_sub_type'] = $subTypes;
    }
    return (int) Contact::create(FALSE)->setValues($values)->execute()->first()['id'];
  }

}
