<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the records of a multi-record custom group through the API gateway.
 *
 * API4 serves each multi-record group as an entity of its own,
 * `Custom_<Group>`, with fields named without their group. The gateway
 * presents them as `custom_N`, the name they have everywhere else, and
 * routes every operation to API4 in both modes that have record types.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordApiTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The multi-record group's name.
   */
  private string $group = 'CeTestHonours';

  /**
   * Custom field IDs, keyed by field name within the group.
   *
   * @var array<string, int>
   */
  private array $fieldIds = [];

  /**
   * A contact the records belong to.
   */
  private int $contactId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->save();

    $groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', $this->group)
      ->addValue('title', 'CE Test Honours')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->addValue('style', 'Tab')
      ->execute()
      ->first()['id'];
    // `title` is also the name of a field on Event, Campaign and others.
    $fields = [
      'title' => ['data_type' => 'String', 'html_type' => 'Text'],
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
          'custom_group_id' => $groupId,
          'name' => $name,
          'label' => ucfirst(str_replace('_', ' ', $name)),
        ])
        ->execute()
        ->first()['id'];
    }

    $this->contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Honoured')
      ->addValue('last_name', 'Person')
      ->execute()
      ->first()['id'];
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
   * Record metadata names custom fields `custom_N`, and only for the record.
   */
  #[DataProvider('modeProvider')]
  public function testMetadataUsesCustomNames(string $mode): void {
    $this->switchMode($mode);
    $gateway = $this->gateway();

    $fields = $gateway->getFields('Custom_' . $this->group);
    $customNames = array_map(static fn(int $id): string => 'custom_' . $id, array_values($this->fieldIds));
    $expected = ['id', 'entity_id', ...$customNames];
    sort($expected);
    $actual = array_keys($fields);
    sort($actual);
    $this->assertSame($expected, $actual);
    $this->assertSame('CRM_Contact_DAO_Contact', $fields['entity_id']['FKClassName'] ?? NULL);
    $this->assertSame((string) $this->fieldIds['amount'], (string) $fields['custom_' . $this->fieldIds['amount']]['custom_field_id']);

    // Reading the record's metadata must not rename Event's own title.
    $eventFields = $gateway->getFields('Event');
    $this->assertArrayHasKey('title', $eventFields);
    $this->assertArrayNotHasKey('custom_' . $this->fieldIds['title'], $eventFields);
  }

  /**
   * Records are created, read, counted, updated and deleted by `custom_N`.
   */
  #[DataProvider('modeProvider')]
  public function testCrudThroughTheGateway(string $mode): void {
    $this->switchMode($mode);
    $gateway = $this->gateway();
    $entity = 'Custom_' . $this->group;
    $title = 'custom_' . $this->fieldIds['title'];
    $amount = 'custom_' . $this->fieldIds['amount'];
    $level = 'custom_' . $this->fieldIds['level'];

    $created = $gateway->save($entity, [
      'entity_id' => $this->contactId,
      $title => 'Medal',
      $amount => 12.5,
      $level => 'gold',
    ]);
    $id = (int) $created['id'];
    $this->assertGreaterThan(0, $id);
    $this->assertSame('Medal', $created['values'][$id][$title] ?? NULL);

    $second = (int) $gateway->save($entity, ['entity_id' => $this->contactId, $title => 'Ribbon'])['id'];

    $records = $gateway->get($entity, ['entity_id' => $this->contactId, 'options' => ['sort' => 'id ASC']]);
    $this->assertSame([$id, $second], array_map('intval', array_keys($records)));
    $this->assertSame('Medal', $records[$id][$title]);
    $this->assertEquals(12.5, $records[$id][$amount]);
    $this->assertSame('gold', $records[$id][$level]);
    $this->assertSame($this->contactId, (int) $records[$id]['entity_id']);
    $this->assertArrayNotHasKey('title', $records[$id]);

    $selected = $gateway->get($entity, ['id' => $second, 'return' => ['id', $title]]);
    $this->assertSame(['id', $title], array_keys($selected[$second]));
    $this->assertSame(2, $gateway->getCount($entity, ['entity_id' => $this->contactId]));
    $this->assertSame(1, $gateway->getCount($entity, [$title => 'Ribbon']));

    $gateway->save($entity, ['id' => $second, $title => 'Rosette']);
    $this->assertSame(['Medal', 'Rosette'], array_column($this->recordsOf($this->contactId), 'title'));

    $gateway->delete($entity, ['id' => $id]);
    $this->assertSame([$second], array_map('intval', array_column($this->recordsOf($this->contactId), 'id')));
  }

  /**
   * A record field's options come from its group.
   */
  #[DataProvider('modeProvider')]
  public function testOptionsResolve(string $mode): void {
    $this->switchMode($mode);
    $this->assertSame(
      ['gold' => 'Gold', 'silver' => 'Silver'],
      $this->gateway()->getOptions('Custom_' . $this->group, 'custom_' . $this->fieldIds['level']),
    );
  }

  /**
   * A group named Value is its own records, not the CustomValue adapter.
   *
   * `Custom_Value` compacts to the same letters as CustomValue, which the
   * gateway answers in API3's shape, one field at a time.
   */
  public function testGroupNamedValueKeepsItsRecords(): void {
    $groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'Value')
      ->addValue('title', 'Value')
      ->addValue('extends', 'Contact')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first()['id'];
    $fieldId = (int) CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $groupId,
        'name' => 'note',
        'label' => 'Note',
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute()
      ->first()['id'];
    $recordId = (int) CustomValue::create('Value', FALSE)
      ->setValues(['entity_id' => $this->contactId, 'note' => 'Kept'])
      ->execute()
      ->first()['id'];
    $this->switchMode('api4_native');

    $records = $this->gateway()->get('Custom_Value', ['entity_id' => $this->contactId]);
    $this->assertSame([$recordId], array_map('intval', array_keys($records)));
    $this->assertSame('Kept', $records[$recordId]['custom_' . $fieldId]);
  }

  /**
   * The API gateway.
   */
  private function gateway(): CiviEntityApiGatewayInterface {
    return $this->container->get('civicrm_entity.gateway');
  }

  /**
   * Selects a backend mode and forgets what the previous one built.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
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

}
