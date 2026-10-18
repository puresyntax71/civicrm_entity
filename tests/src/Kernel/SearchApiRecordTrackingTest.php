<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;

/**
 * Tests that Search API tracks records and their parents (punch list J18).
 *
 * A record type's base table is a name Views maps to its group's table, so
 * Search API's direct SQL found no table to list its IDs from. And a parent's
 * multi-record fields list its records' values, so a record's change has to
 * queue the parent again. A datasource limited to some bundles of a bundled
 * type selected by a `bundle` column that does not exist (punch list J19).
 *
 * Search API is an optional dependency, and the run skips without it. Its
 * test backend keeps what it indexes in state; its database backend is not
 * yet marked compatible with Drupal 12.
 *
 * @see \Drupal\civicrm_entity_search_api\Plugin\search_api\datasource\CivicrmEntity
 * @see \Drupal\civicrm_entity_search_api\Hook\RecordTrackingHooks
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[RequiresMethod(Index::class, 'create')]
final class SearchApiRecordTrackingTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   *
   * Enabled with the kernel: CiviCRM's hooks reach the services of the
   * container it started with, which a module install would replace.
   */
  protected static $modules = [
    'search_api',
    'search_api_test',
    'civicrm_entity_search_api',
  ];

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type under test.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The group's field, as `custom_N`.
   */
  private string $title;

  /**
   * The parent of most records.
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
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['search_api']);
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->save();

    $groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestHonours')
      ->addValue('title', 'CE Test Honours')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first()['id'];
    $this->title = 'custom_' . CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $groupId,
        'name' => 'title',
        'label' => 'Title',
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute()
      ->first()['id'];
    $this->contactId = $this->createContact('Honoured');
    $this->otherContactId = $this->createContact('Other');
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
   * Every record is listed for tracking, a page at a time too.
   */
  #[DataProvider('modeProvider')]
  public function testRecordsAreTracked(string $mode): void {
    $this->switchMode($mode);
    $records = [
      $this->createRecord($this->contactId, 'Medal'),
      $this->createRecord($this->contactId, 'Ribbon'),
      $this->createRecord($this->otherContactId, 'Cup'),
    ];
    $index = $this->createIndex();
    $datasource = $index->getDatasource('entity:' . self::TYPE);

    $this->assertSame($records, $this->recordIds($datasource->getItemIds()));

    $this->config('search_api.settings')->set('tracking_page_size', 2)->save();
    $this->assertSame(array_slice($records, 0, 2), $this->recordIds($datasource->getItemIds(0)));
    $this->assertSame(array_slice($records, 2), $this->recordIds($datasource->getItemIds(1)));
    $this->assertNull($datasource->getItemIds(2));

    $this->container->get('search_api.index_task_manager')->addItemsAll($index);
    $tracker = $index->getTrackerInstance();
    $this->assertSame(3, $tracker->getTotalItemsCount('entity:' . self::TYPE));
    $contacts = (int) Contact::get(FALSE)->selectRowCount()->execute()->countMatched();
    $this->assertSame($contacts, $tracker->getTotalItemsCount('entity:civicrm_contact'));
  }

  /**
   * A record's insert, update and delete queue its parent for reindexing.
   *
   * Through Drupal and through API4, whose writes reach Drupal's entity hooks
   * by forwarding; the parent's indexed list of the records' values follows.
   */
  #[DataProvider('modeProvider')]
  public function testParentIsQueuedWhenItsRecordsChange(string $mode): void {
    $this->switchMode($mode);
    $index = $this->createIndex();
    $this->container->get('search_api.index_task_manager')->addItemsAll($index);
    $index->indexItems(-1);
    $this->assertSame([], $this->remainingContacts($index));
    $storage = $this->container->get('entity_type.manager')->getStorage(self::TYPE);

    $record = $storage->create(['entity_id' => $this->contactId, $this->title => 'Medal']);
    $record->save();
    $this->assertSame([$this->contactId], $this->remainingContacts($index));
    $index->indexItems(-1);
    $this->assertSame([$this->contactId], $this->contactsHolding('Medal'));

    $storage->loadUnchanged($record->id())->set($this->title, 'Trophy')->save();
    $this->assertSame([$this->contactId], $this->remainingContacts($index));
    $index->indexItems(-1);
    $this->assertSame([], $this->contactsHolding('Medal'));
    $this->assertSame([$this->contactId], $this->contactsHolding('Trophy'));

    $storage->loadUnchanged($record->id())->delete();
    $this->assertSame([$this->contactId], $this->remainingContacts($index));
    $index->indexItems(-1);
    $this->assertSame([], $this->contactsHolding('Trophy'));

    $id = $this->createRecord($this->otherContactId, 'Cup');
    $this->assertSame([$this->otherContactId], $this->remainingContacts($index));
    $index->indexItems(-1);
    $this->assertSame([$this->otherContactId], $this->contactsHolding('Cup'));

    CustomValue::update('CeTestHonours', FALSE)->addWhere('id', '=', $id)->addValue('title', 'Plate')->execute();
    $this->assertSame([$this->otherContactId], $this->remainingContacts($index));
    $index->indexItems(-1);

    CustomValue::delete('CeTestHonours', FALSE)->addWhere('id', '=', $id)->execute();
    $this->assertSame([$this->otherContactId], $this->remainingContacts($index));
    $index->indexItems(-1);
    $this->assertSame([], $this->contactsHolding('Plate'));
  }

  /**
   * A parent's change queues the records that index its values.
   *
   * Search API's own reference tracking, through an entity query on the
   * record type.
   */
  public function testRecordsAreQueuedWhenTheirParentChanges(): void {
    $this->switchMode('api4_native');
    $records = [
      $this->createRecord($this->contactId, 'Medal'),
      $this->createRecord($this->contactId, 'Ribbon'),
    ];
    $this->createRecord($this->otherContactId, 'Cup');
    $index = $this->createIndex();
    $this->container->get('search_api.index_task_manager')->addItemsAll($index);
    $index->indexItems(-1);

    $this->container->get('entity_type.manager')->getStorage('civicrm_contact')
      ->loadUnchanged($this->contactId)
      ->set('first_name', 'Renamed')
      ->save();
    $remaining = $index->getTrackerInstance()->getRemainingItems(-1, 'entity:' . self::TYPE);
    $this->assertSame($records, $this->recordIds(array_map(static fn(string $id) => explode('/', $id, 2)[1], $remaining)));
  }

  /**
   * A datasource limited to some activity bundles tracks those activities.
   */
  #[DataProvider('everyModeProvider')]
  public function testBundleLimitedDatasource(string $mode): void {
    $this->switchMode($mode);
    $activities = [];
    foreach (['Meeting', 'Meeting', 'Phone Call'] as $n => $type) {
      $activities[$type][] = (int) Activity::create(FALSE)
        ->setValues(['activity_type_id:name' => $type, 'source_contact_id' => $this->contactId, 'subject' => "$type $n"])
        ->execute()
        ->first()['id'];
    }
    Server::create(['id' => 'ce_test_server', 'name' => 'CE test server', 'backend' => 'search_api_test'])->save();
    $index = Index::create([
      'id' => 'ce_test_meetings',
      'name' => 'CE test meetings',
      'server' => 'ce_test_server',
      'status' => TRUE,
      'datasource_settings' => [
        'entity:civicrm_activity' => ['bundles' => ['default' => FALSE, 'selected' => ['meeting']]],
      ],
      'tracker_settings' => ['default' => []],
      'options' => ['index_directly' => FALSE],
    ]);
    $index->save();
    $datasource = $index->getDatasource('entity:civicrm_activity');

    $this->assertSame($activities['Meeting'], $this->recordIds($datasource->getItemIds()));
    $this->assertSame($activities['Phone Call'], $this->recordIds($datasource->getPartialItemIds(NULL, ['phone_call'])));
    $this->container->get('search_api.index_task_manager')->addItemsAll($index);
    $this->assertSame(2, $index->getTrackerInstance()->getTotalItemsCount());
  }

  /**
   * Every backend mode.
   */
  public static function everyModeProvider(): array {
    return ['api3' => ['api3']] + self::modeProvider();
  }

  /**
   * An index over contacts and the record type, on Search API's test backend.
   *
   * Contacts index their list of the records' titles; records index their
   * title and their parent's name.
   */
  private function createIndex(): IndexInterface {
    Server::create([
      'id' => 'ce_test_server',
      'name' => 'CE test server',
      'backend' => 'search_api_test',
    ])->save();
    $index = Index::create([
      'id' => 'ce_test_index',
      'name' => 'CE test index',
      'server' => 'ce_test_server',
      'status' => TRUE,
      'datasource_settings' => ['entity:civicrm_contact' => [], 'entity:' . self::TYPE => []],
      'tracker_settings' => ['default' => []],
      'options' => ['index_directly' => FALSE],
    ]);
    $helper = $this->container->get('search_api.fields_helper');
    foreach ([
      'contact_titles' => ['entity:civicrm_contact', $this->title, 'string'],
      'record_title' => ['entity:' . self::TYPE, $this->title, 'string'],
      'record_parent_name' => ['entity:' . self::TYPE, 'entity_id:entity:display_name', 'string'],
    ] as $id => [$datasource, $path, $type]) {
      $index->addField($helper->createField($index, $id, [
        'label' => $id,
        'type' => $type,
        'datasource_id' => $datasource,
        'property_path' => $path,
      ]));
    }
    $index->save();
    return $index;
  }

  /**
   * The contacts the index has queued, by contact ID.
   */
  private function remainingContacts(IndexInterface $index): array {
    $remaining = $index->getTrackerInstance()->getRemainingItems(-1, 'entity:civicrm_contact');
    return $this->recordIds(array_map(static fn(string $id) => explode('/', $id, 2)[1], $remaining));
  }

  /**
   * The contacts whose indexed record titles hold a title, by contact ID.
   *
   * @see \Drupal\search_api_test\Plugin\search_api\backend\TestBackend::indexItems()
   */
  private function contactsHolding(string $title): array {
    $indexed = $this->container->get('state')->get('search_api_test.backend.indexed.ce_test_index', []);
    $holding = array_filter($indexed, static fn(array $fields, string $id) => str_starts_with($id, 'entity:civicrm_contact/') && in_array($title, $fields['contact_titles'] ?? [], TRUE), ARRAY_FILTER_USE_BOTH);
    return $this->recordIds(array_map(static fn(string $id) => explode('/', $id, 2)[1], array_keys($holding)));
  }

  /**
   * Entity IDs from datasource item IDs (`<id>:<langcode>`), sorted.
   */
  private function recordIds(?array $itemIds): array {
    $ids = array_map(static fn(string $id) => (int) explode(':', $id)[0], $itemIds ?? []);
    sort($ids);
    return $ids;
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
   * Creates an Individual through API4.
   */
  private function createContact(string $name): int {
    return (int) Contact::create(FALSE)
      ->setValues(['contact_type' => 'Individual', 'first_name' => $name, 'last_name' => 'Tester'])
      ->execute()
      ->first()['id'];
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
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('plugin.manager.search_api.datasource')->clearCachedDefinitions();
  }

}
