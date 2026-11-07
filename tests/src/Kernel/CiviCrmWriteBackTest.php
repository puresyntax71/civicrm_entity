<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\Event;
use Civi\Core\Event\PostEvent;
use Drupal\civicrm_entity\CiviEntityStorage;
use Drupal\civicrm_entity_write_back_test\Hook\WriteBackHooks;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that writes CiviCRM makes keep what Drupal's presave hooks change.
 *
 * CiviCRM's pre hook is forwarded as hook_entity_presave on an entity holding
 * the values being written. What presave changes goes back into CiviCRM's
 * params, so CiviCRM saves it in the same write, and the Drupal fields are
 * saved once the post hook names the record. The insert and update hooks see
 * the entity presave changed, with the original from before the write.
 *
 * @see \Drupal\civicrm_entity\CiviEntityStorage::civiPreSave()
 * @see \Drupal\civicrm_entity\CiviEntityStorage::claimCiviWrite()
 */
#[Group('civicrm_entity')]
#[RunTestsInSeparateProcesses]
final class CiviCrmWriteBackTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'civicrm_entity_write_back_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The values every test event is created with.
   */
  private const array EVENT = [
    'title' => 'Lecture',
    'event_type_id' => 1,
    'start_date' => '2026-11-01 10:00:00',
  ];

  /**
   * The `custom_N` of the event's custom field.
   */
  private string $custom;

  /**
   * The backends Drupal reads CiviCRM through.
   */
  public static function modes(): array {
    return [
      'api4_native' => ['api4_native'],
      'api3' => ['api3'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();

    $group_id = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'CeWriteBack')
      ->addValue('title', 'Write back')
      ->addValue('extends', 'Event')
      ->execute()
      ->first()['id'];
    $this->custom = 'custom_' . CustomField::create(FALSE)
      ->addValue('custom_group_id', $group_id)
      ->addValue('name', 'note')
      ->addValue('label', 'Note')
      ->addValue('data_type', 'String')
      ->addValue('html_type', 'Text')
      ->execute()
      ->first()['id'];
    $this->switchMode('api4_native');

    foreach (['civicrm_event', 'civicrm_contact'] as $entity_type_id) {
      $field_storage = FieldStorageConfig::create([
        'field_name' => WriteBackHooks::FIELD,
        'entity_type' => $entity_type_id,
        'type' => 'string',
      ]);
      $field_storage->save();
      foreach (array_keys($this->container->get('entity_type.bundle.info')->getBundleInfo($entity_type_id)) as $bundle) {
        FieldConfig::create([
          'field_storage' => $field_storage,
          'bundle' => $bundle,
          'label' => 'Write back',
        ])->save();
      }
    }

    $this->container->get('state')->set(WriteBackHooks::TARGETS, [
      'civicrm_event' => ['source' => 'title', 'base' => 'summary', 'custom' => $this->custom],
      'civicrm_contact' => ['source' => 'organization_name', 'base' => 'nick_name'],
    ]);
  }

  /**
   * An API4 create saves what presave set, and gives the API no token.
   */
  #[DataProvider('modes')]
  public function testApi4Create(string $mode): void {
    $this->switchMode($mode);

    $result = Event::create(FALSE)->setValues(self::EVENT)->execute()->first();
    $id = (int) $result['id'];

    $this->assertArrayNotHasKey(CiviEntityStorage::WRITE_TOKEN, $result);
    $this->assertLog(['presave:new[Lecture]', "insert:{$id}[Lecture]"]);
    $this->assertSaved($id, 'Lecture');
  }

  /**
   * An API4 update is presaved with its new values and the old as original.
   */
  #[DataProvider('modes')]
  public function testApi4Update(string $mode): void {
    $this->switchMode($mode);
    $id = (int) Event::create(FALSE)->setValues(self::EVENT)->execute()->first()['id'];
    $this->resetLog();

    Event::update(FALSE)
      ->addWhere('id', '=', $id)
      ->addValue('title', 'Seminar')
      ->addValue('start_date', '2026-12-01 09:30:00')
      ->execute();

    $this->assertLog(["presave:{$id}[Seminar<Lecture]", "update:{$id}[Seminar<Lecture]"]);
    $this->assertSaved($id, 'Seminar');
    $this->assertPresavedDate($id);
  }

  /**
   * API3's writes, whose dates CiviCRM formats as YmdHis, are presaved too.
   */
  public function testApi3Writes(): void {
    $id = (int) civicrm_api3('Event', 'create', self::EVENT)['id'];
    $this->assertLog(['presave:new[Lecture]', "insert:{$id}[Lecture]"]);
    $this->assertSaved($id, 'Lecture');

    civicrm_api3('Event', 'create', [
      'id' => $id,
      'title' => 'Seminar',
      'start_date' => '2026-12-01 09:30:00',
    ]);
    $this->assertLog(["presave:{$id}[Seminar<Lecture]", "update:{$id}[Seminar<Lecture]"]);
    $this->assertSaved($id, 'Seminar');
    $this->assertPresavedDate($id);
  }

  /**
   * An event CiviCRM creates inside Drupal's create keeps its presave values.
   *
   * Its post hook is held until Drupal's create returns, then forwarded with
   * the entity presaved for it.
   */
  public function testNestedCreate(): void {
    $inner = (object) ['id' => NULL, 'started' => FALSE];
    // Before CiviCrmEventSubscriber, so inside the outer event's write.
    \Civi::dispatcher()->addListener('hook_civicrm_post', function (PostEvent $event) use ($inner): void {
      if ($event->action !== 'create' || $event->entity !== 'Event' || $inner->started) {
        return;
      }
      // The inner event's own post hook comes before its ID is returned.
      $inner->started = TRUE;
      $inner->id = (int) Event::create(FALSE)
        ->setValues(['title' => 'Inner'] + self::EVENT)
        ->execute()
        ->first()['id'];
    }, 100);

    $outer = $this->container->get('entity_type.manager')->getStorage('civicrm_event')->create(['title' => 'Outer'] + self::EVENT);
    $outer->save();

    $this->assertNotNull($inner->id);
    $this->assertLog([
      'presave:new[Outer]',
      'presave:new[Inner]',
      "insert:{$inner->id}[Inner]",
      "insert:{$outer->id()}[Outer]",
    ]);
    $this->assertSaved($inner->id, 'Inner');
    $this->assertSaved((int) $outer->id(), 'Outer');
  }

  /**
   * A create CiviCRM rolls back saves no Drupal fields and fires no insert.
   */
  public function testFailedNestedCreate(): void {
    $organization = (object) ['id' => NULL];
    \Civi::dispatcher()->addListener('hook_civicrm_post', function (PostEvent $event) use ($organization): void {
      if ($event->action !== 'create' || $event->entity !== 'Individual' || $organization->id) {
        return;
      }
      $organization->id = (int) Contact::create(FALSE)
        ->addValue('contact_type', 'Organization')
        ->addValue('organization_name', 'Analytical Engines')
        ->execute()
        ->first()['id'];
      throw new \RuntimeException('After the organization, the individual fails.');
    }, 100);

    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
    $contact = $storage->create(['contact_type' => 'Individual', 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    try {
      $contact->save();
      $this->fail('The save did not fail.');
    }
    catch (\Exception) {
    }

    $this->assertNotNull($organization->id);
    $this->assertCount(0, Contact::get(FALSE)->addWhere('id', '=', $organization->id)->execute());
    $this->assertLog(['presave:new[]', 'presave:new[Analytical Engines]']);
    /** @var \Drupal\Core\Entity\Sql\DefaultTableMapping $table_mapping */
    $table_mapping = $storage->getTableMapping();
    $table = $table_mapping->getDedicatedDataTableName(FieldStorageConfig::loadByName('civicrm_contact', WriteBackHooks::FIELD));
    $this->assertSame(0, (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField());
  }

  /**
   * Asserts what presave set is stored, in Drupal and in CiviCRM.
   */
  private function assertSaved(int $id, string $title): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_event');
    $storage->resetCache([$id]);
    $this->assertSame('Drupal: ' . $title, $storage->load($id)->get(WriteBackHooks::FIELD)->value);
    $event = Event::get(FALSE)
      ->addWhere('id', '=', $id)
      ->addSelect('title', 'summary', 'CeWriteBack.note')
      ->execute()
      ->first();
    $this->assertSame($title, $event['title']);
    $this->assertSame('Base: ' . $title, $event['summary']);
    $this->assertSame('Custom: ' . $title, $event['CeWriteBack.note']);
  }

  /**
   * Asserts presave saw the event's start date as a load reads it.
   */
  private function assertPresavedDate(int $id): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_event');
    $storage->resetCache([$id]);
    $this->assertSame($storage->load($id)->get('start_date')->value, $this->container->get('state')->get(WriteBackHooks::DATES)[$id] ?? NULL);
  }

  /**
   * Asserts the hooks fired since the last check, and starts a new log.
   *
   * @param string[] $expected
   *   Each hook, entity ID and source value, in order.
   */
  private function assertLog(array $expected): void {
    $this->assertSame($expected, $this->container->get('state')->get(WriteBackHooks::LOG, []));
    $this->resetLog();
  }

  /**
   * Empties the hook log.
   */
  private function resetLog(): void {
    $this->container->get('state')->set(WriteBackHooks::LOG, []);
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
